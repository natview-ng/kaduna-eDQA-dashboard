<?php

declare(strict_types=1);

namespace App\Domain\Ingestion\Exceptions;

/**
 * No usable answer after every retry: the connection failed (TLS included), or the server kept
 * answering 429 or 5xx. With $what (the endpoint, IDs replaced) the message names the failing call,
 * and a connection failure adds the network error ($detail, already redacted by the client), so
 * the Data sources panel says what went wrong without anyone reading the server's logs.
 */
final class OdkUnreachable extends OdkException
{
    public static function connection(int $attempts, ?string $what = null, ?string $detail = null): self
    {
        if ($what === null || $detail === null || trim($detail) === '') {
            return new self((string) __('odk.errors.unreachable_connection', ['attempts' => $attempts]));
        }

        return new self((string) __('odk.errors.unreachable_connection_call', ['attempts' => $attempts, 'what' => $what, 'detail' => $detail]));
    }

    public static function server(int $status, int $attempts, ?string $what = null): self
    {
        $key = $what === null ? 'odk.errors.unreachable_server' : 'odk.errors.unreachable_server_call';

        return new self((string) __($key, ['status' => $status, 'attempts' => $attempts, 'what' => $what]), $status);
    }

    public function status(): string
    {
        return 'unreachable';
    }
}
