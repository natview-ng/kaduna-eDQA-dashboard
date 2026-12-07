<?php

declare(strict_types=1);

namespace App\Domain\Ingestion\Odk;

use App\Domain\Ingestion\Exceptions\OdkAuthFailed;
use App\Domain\Ingestion\Exceptions\OdkNotConfigured;
use App\Domain\Ingestion\Exceptions\OdkUnexpectedResponse;
use App\Domain\Ingestion\Exceptions\OdkUnreachable;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * HTTP to ODK Central (ARCHITECTURE.md §5.2, SECURITY.md §6). Read-only: GETs, plus the session
 * POST.
 *
 * - https only, TLS verified (fail closed); connect timeout 10 s, 60 s a request.
 * - A session token from SessionTokenCache; on a 401 the token is dropped, a new session made and
 *   the request sent once more; a second 401 is OdkAuthFailed.
 * - 429, 5xx and connection errors are retried (3 attempts), waiting base × 2^n ms or the server's
 *   Retry-After, at most max_ms; any other 4xx is not retried. Waits go through Sleep, so tests
 *   fake the clock.
 * - Failures are typed: OdkNotConfigured, OdkAuthFailed, OdkUnreachable, OdkUnexpectedResponse.
 *   One thrown from an ODK response carries ODK's own code and message (sourceCode(),
 *   sourceMessage()), redacted, for the Data sources panel.
 * - Logs on the edqa channel: method, endpoint (no query values), status, attempt, time. A failure
 *   adds what debugging a live server needs: odk.failure (any non-2xx: source, method, path, query,
 *   status, ODK's JSON code and message or else the body cut to 500 characters, Retry-After) and
 *   odk.connection_failed (source, path, message). Never the password, the token, request
 *   headers, the session request body, a successful response or a payload; any echo of the
 *   password or the token in a logged string is redacted. No Guzzle debug option.
 */
final class OdkCentralClient
{
    /** The session token in use, kept only so a logged string can be redacted of it. */
    private ?string $sessionToken = null;

    public function __construct(
        private readonly OdkConfig $config,
        private readonly SessionTokenCache $tokens,
    ) {}

    public function config(): OdkConfig
    {
        return $this->config;
    }

    public function isConfigured(): bool
    {
        return $this->config->isConfigured();
    }

    /**
     * An authenticated GET. $path is under the server ("/v1/projects/7/forms/dqa.svc/Submissions");
     * $query is encoded here (RFC 3986). With $sink the body is streamed to that file.
     *
     * @param  array<string, string|int>  $query
     *
     * @throws OdkNotConfigured|OdkAuthFailed|OdkUnreachable|OdkUnexpectedResponse
     */
    public function get(string $path, array $query = [], ?string $sink = null): Response
    {
        $this->assertConfigured();
        $url = $this->config->url.$path.self::queryString($query);
        $send = function (string $token) use ($url, $sink, $path, $query): Response {
            return $this->send('GET', $path, $query, function () use ($url, $sink, $token): Response {
                $request = $this->http()->withToken($token);

                return ($sink === null ? $request : $request->sink($sink))->get($url);
            });
        };

        logger()->info("GET URL: $url ---- PATH: $path ---- QUERY: ".json_encode($query));

        $response = $send($this->token());
        if ($response->status() === 401) {
            // The cached session ended early (a restart, a revoked token): one fresh session.
            $this->tokens->forget();
            $response = $send($this->token());
            if ($response->status() === 401) {
                throw OdkAuthFailed::credentials(401)->withSourceError(...$this->sourceError($response));
            }
        }
        if ($response->status() === 403) {
            throw OdkAuthFailed::forbidden(403)->withSourceError(...$this->sourceError($response));
        }
        if (! $response->successful()) {
            throw OdkUnexpectedResponse::forStatus($response->status(), self::endpoint($path))->withSourceError(...$this->sourceError($response));
        }

        return $response;
    }

    /**
     * A decoded JSON body, or OdkUnexpectedResponse when it is not JSON.
     *
     * @return array<array-key, mixed>
     */
    public static function json(Response $response, string $path): array
    {
        try {
            $body = json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw OdkUnexpectedResponse::malformed($response->status(), self::endpoint($path));
        }

        return is_array($body) ? $body : throw OdkUnexpectedResponse::malformed($response->status(), self::endpoint($path));
    }

    private function assertConfigured(): void
    {
        if (! $this->config->isConfigured()) {
            throw new OdkNotConfigured($this->config->problems());
        }
    }

    private function token(): string
    {
        return $this->sessionToken = $this->tokens->get(function (): array {
            $response = $this->send('POST', '/v1/sessions', [], fn (): Response => $this->http()->post($this->config->url.'/v1/sessions', [
                'email' => $this->config->email,
                'password' => $this->config->password,
            ]));
            if (in_array($response->status(), [400, 401, 403], true)) {
                throw OdkAuthFailed::credentials($response->status())->withSourceError(...$this->sourceError($response));
            }
            if (! $response->successful()) {
                throw OdkUnexpectedResponse::forStatus($response->status(), 'sessions')->withSourceError(...$this->sourceError($response));
            }
            $body = self::json($response, '/v1/sessions');
            $token = $body['token'] ?? null;
            try {
                $expiresAt = is_string($body['expiresAt'] ?? null) ? CarbonImmutable::parse($body['expiresAt']) : null;
            } catch (Throwable) {
                $expiresAt = null;
            }
            if (! is_string($token) || $token === '' || $expiresAt === null) {
                throw OdkUnexpectedResponse::malformed($response->status(), 'sessions');
            }
            Log::channel('edqa')->info('odk.session', ['expires_at' => $expiresAt->toIso8601String()]);

            return ['token' => $token, 'expires_at' => $expiresAt];
        });
    }

    /**
     * Sends with retries on 429, 5xx and connection errors; returns any other response. Every
     * non-2xx response and connection error is logged (odk.failure, odk.connection_failed).
     *
     * @param  array<string, string|int>  $query
     * @param  Closure(): Response  $request
     */
    private function send(string $method, string $path, array $query, Closure $request): Response
    {
        $endpoint = self::endpoint($path);
        $attempts = $this->config->attempts;
        for ($attempt = 1; ; $attempt++) {
            $started = hrtime(true);
            try {
                $response = $request();
            } catch (ConnectionException $e) {
                Log::channel('edqa')->warning('odk.request', ['method' => $method, 'endpoint' => $endpoint, 'error' => 'connection', 'attempt' => $attempt]);
                Log::channel('edqa')->warning('odk.connection_failed', ['source' => 'odk', 'path' => $path, 'message' => $this->redact($e->getMessage())]);
                if ($attempt >= $attempts) {
                    throw OdkUnreachable::connection($attempts, $endpoint, self::connectionDetail($this->redact($e->getMessage())));
                }
                $this->wait($attempt, null, $endpoint, 'connection');

                continue;
            }

            $status = $response->status();
            Log::channel('edqa')->info('odk.request', [
                'method' => $method, 'endpoint' => $endpoint, 'status' => $status, 'attempt' => $attempt,
                'ms' => (int) ((hrtime(true) - $started) / 1e6),
            ]);
            if (! $response->successful()) {
                $this->logFailure($method, $path, $query, $response);
            }
            if ($status !== 429 && $status < 500) {
                return $response;
            }
            if ($attempt >= $attempts) {
                throw OdkUnreachable::server($status, $attempts, $endpoint)->withSourceError(...$this->sourceError($response, describePage: true));
            }
            $this->wait($attempt, $response->header('Retry-After'), $endpoint, (string) $status);
        }
    }

    /**
     * A non-2xx response, for debugging: ODK's JSON error code and message, or else the body cut to
     * 500 characters. Only failures reach here, so never a session token or a payload.
     *
     * @param  array<string, string|int>  $query
     */
    private function logFailure(string $method, string $path, array $query, Response $response): void
    {
        $body = $response->body();
        $json = json_decode($body, true);
        $code = is_array($json) && (is_int($json['code'] ?? null) || is_float($json['code'] ?? null) || is_string($json['code'] ?? null)) ? $json['code'] : null;
        $message = is_array($json) && is_string($json['message'] ?? null) ? $this->redact($json['message']) : null;
        $retryAfter = $response->header('Retry-After');

        Log::channel('edqa')->warning('odk.failure', [
            'source' => 'odk', 'method' => $method, 'path' => $path, 'query' => $query, 'status' => $response->status(),
            'odk_code' => $code, 'odk_message' => $message, 'retry_after' => $retryAfter === '' ? null : $retryAfter,
            ...($code === null && $message === null ? ['body' => mb_substr($this->redact($body), 0, 500)] : []),
        ]);
    }

    /**
     * ODK's own error from a failed response, for the exception and so the Data sources panel: the
     * JSON "code" as ODK wrote it (read from the body, so 400.10 stays 400.10, not the float 400.1)
     * and the "message", redacted. When the body is not ODK's JSON error: [null, null], or with
     * $describePage (a 5xx after every retry, where the answer is often a proxy's error page) the
     * page's visible text, redacted and cut short, so the panel shows what answered instead.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function sourceError(Response $response, bool $describePage = false): array
    {
        $body = $response->body();
        $json = json_decode($body, true);
        if (! is_array($json)) {
            $text = $describePage ? self::pageText($this->redact($body)) : '';

            return [null, $text === '' ? null : (string) __('odk.errors.non_json_reply', ['text' => $text])];
        }
        $code = (is_int($json['code'] ?? null) || is_float($json['code'] ?? null) || is_string($json['code'] ?? null)) && preg_match('/"code"\s*:\s*"?([0-9]{3}(?:\.[0-9]+)?)"?/', $body, $m) === 1 ? $m[1] : null;
        $message = is_string($json['message'] ?? null) ? $this->redact($json['message']) : null;

        return [$code, $message];
    }

    /** A page's visible text: no scripts, styles or tags, whitespace collapsed, at most 120 characters. */
    private static function pageText(string $body): string
    {
        $visible = (string) preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $body);
        $text = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $visible)), ENT_QUOTES | ENT_HTML5)));

        return mb_strlen($text) > 120 ? rtrim(mb_substr($text, 0, 119)).'…' : $text;
    }

    /**
     * The network error, short: cURL's "(see https://curl.haxx.se/…)" pointer and the trailing
     * "for <url>" (the URL and its query) dropped, at most 200 characters.
     */
    private static function connectionDetail(string $message): string
    {
        $short = (string) preg_replace(['# \(see https?://[^)]*\)#', '# for https?://\S+$#'], '', trim($message));

        return mb_substr(trim($short), 0, 200);
    }

    /** Removes the password and the cached session token, should a server or library echo them. */
    private function redact(string $text): string
    {
        $secrets = array_values(array_filter([(string) $this->config->password, (string) $this->sessionToken], fn (string $secret): bool => mb_strlen($secret) >= 4));

        return $secrets === [] ? $text : str_replace($secrets, '[redacted]', $text);
    }

    /** Exponential backoff, or the server's Retry-After (seconds or an HTTP date), capped at max_ms. */
    private function wait(int $attempt, ?string $retryAfter, string $endpoint, string $reason): void
    {
        $ms = $this->config->baseMs * 2 ** ($attempt - 1);
        if ($retryAfter !== null && $retryAfter !== '') {
            if (ctype_digit($retryAfter)) {
                $ms = (int) $retryAfter * 1000;
            } else {
                try {
                    $ms = max(0, (int) CarbonImmutable::now()->diffInMilliseconds(CarbonImmutable::parse($retryAfter), false));
                } catch (Throwable) {
                    // An unreadable Retry-After: keep the backoff.
                }
            }
        }
        $ms = min($ms, $this->config->maxMs);
        Log::channel('edqa')->warning('odk.retry', ['endpoint' => $endpoint, 'reason' => $reason, 'attempt' => $attempt, 'wait_ms' => $ms]);
        Sleep::for($ms)->milliseconds();
    }

    private function http(): PendingRequest
    {
        return Http::withOptions(['verify' => true])
            ->connectTimeout($this->config->connectTimeout)
            ->timeout($this->config->timeout)
            ->acceptJson()
            ->withUserAgent('kaduna-edqa');
    }

    /** @param  array<string, string|int>  $query */
    private static function queryString(array $query): string
    {
        if ($query === []) {
            return '';
        }

        return '?'.implode('&', array_map(fn (string $key, string|int $value): string => rawurlencode($key).'='.rawurlencode((string) $value), array_keys($query), $query));
    }

    /** The endpoint without project, form or instance IDs' values, for logs and messages. */
    private static function endpoint(string $path): string
    {
        return (string) preg_replace(
            ['#/projects/[^/]+#', '#/forms/[^/.]+#', '#/submissions/[^/]+#', '#/attachments/[^/]+#'],
            ['/projects/{project}', '/forms/{form}', '/submissions/{instance}', '/attachments/{name}'],
            $path,
        );
    }
}
