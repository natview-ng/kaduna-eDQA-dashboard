<?php

declare(strict_types=1);

namespace App\Domain\Ingestion\Exceptions;

use RuntimeException;

/**
 * Anything that stopped a request to a field-collection source (ODK Central, KoboToolbox). The
 * message is for an administrator: it never holds a password, a token or a payload (SECURITY.md
 * §6). status() is the machine-readable kind ("not_configured", "auth_failed", …) for
 * edqa:source:check --json and the pull run; it means the same on every source.
 *
 * sourceCode and sourceMessage are the server's own error, when it sent one (ODK Central's JSON
 * "code" and "message", e.g. 401.2 "Could not authenticate with the provided credentials."), kept
 * apart from the message so the Data sources panel can show them as the server's words. The
 * client redacts any echo of a secret before setting them.
 */
abstract class SourceException extends RuntimeException
{
    /** The longest server message kept: enough to read, short enough for the pull run's error. */
    public const SOURCE_MESSAGE_MAX = 200;

    private ?string $sourceCode = null;

    private ?string $sourceMessage = null;

    public function __construct(string $message, public readonly ?int $httpStatus = null)
    {
        parent::__construct($message);
    }

    abstract public function status(): string;

    /** Attaches the server's own code and message before the failure is thrown (empty values are dropped). */
    public function withSourceError(?string $code, ?string $message): static
    {
        $this->sourceCode = $code === null || trim($code) === '' ? null : trim($code);
        $this->sourceMessage = $message === null || trim($message) === '' ? null : mb_substr(trim($message), 0, self::SOURCE_MESSAGE_MAX);

        return $this;
    }

    public function sourceCode(): ?string
    {
        return $this->sourceCode;
    }

    public function sourceMessage(): ?string
    {
        return $this->sourceMessage;
    }

    /**
     * How the server's error is written at the end of a pull run's error (PullSubmissions::describe):
     * " [source error 401.2: Could not authenticate …]", "-" for a missing code. Empty when there is
     * none. splitStored() reads it back.
     */
    public function storedSuffix(): string
    {
        if ($this->sourceCode === null && $this->sourceMessage === null) {
            return '';
        }

        return ' [source error '.($this->sourceCode ?? '-').': '.($this->sourceMessage ?? '').']';
    }

    /**
     * A stored pull run error split into the portal's own text and the server's code and message.
     *
     * @return array{error: string, code: ?string, message: ?string}
     */
    public static function splitStored(string $error): array
    {
        if (preg_match('/^(.*) \[source error ([^:\]\s]+): (.*)\]$/s', $error, $m) !== 1) {
            return ['error' => $error, 'code' => null, 'message' => null];
        }

        return ['error' => $m[1], 'code' => $m[2] === '-' ? null : $m[2], 'message' => $m[3] === '' ? null : $m[3]];
    }

    /** "401.2: Could not authenticate …", "401.2" or the message alone; null when the server sent neither. */
    public function sourceError(): ?string
    {
        return match (true) {
            $this->sourceCode !== null && $this->sourceMessage !== null => "{$this->sourceCode}: {$this->sourceMessage}",
            default => $this->sourceCode ?? $this->sourceMessage,
        };
    }
}
