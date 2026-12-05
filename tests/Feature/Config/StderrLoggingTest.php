<?php

declare(strict_types=1);

use Illuminate\Log\LogManager;
use Monolog\Handler\StreamHandler;
use Monolog\Logger;

// Containers log to stderr (hard rule 13). An empty LOG_STDERR_FORMATTER, as .env.example ships,
// once made Laravel look for a formatter class named "", fail, and fall back to its emergency
// logger: every edqa log line went to storage/logs/laravel.log inside the container instead.

it('builds the stderr channel with the default formatter when LOG_STDERR_FORMATTER is empty', function (): void {
    // As on a server: an empty formatter, and no LOG_STDERR_STREAM (the suite sets php://memory).
    $saved = ['LOG_STDERR_STREAM' => getenv('LOG_STDERR_STREAM')];
    foreach (['LOG_STDERR_FORMATTER', 'LOG_STDERR_STREAM'] as $key) {
        $_ENV[$key] = $_SERVER[$key] = '';
        putenv("{$key}=");
    }
    try {
        $channels = (require config_path('logging.php'))['channels'];
    } finally {
        unset($_ENV['LOG_STDERR_FORMATTER'], $_SERVER['LOG_STDERR_FORMATTER']);
        putenv('LOG_STDERR_FORMATTER');
        $stream = is_string($saved['LOG_STDERR_STREAM']) ? $saved['LOG_STDERR_STREAM'] : '';
        $_ENV['LOG_STDERR_STREAM'] = $_SERVER['LOG_STDERR_STREAM'] = $stream;
        putenv("LOG_STDERR_STREAM={$stream}");
    }

    expect($channels['stderr']['formatter'])->toBeNull();

    config(['logging.channels.stderr' => $channels['stderr'], 'logging.channels.edqa' => $channels['edqa']]);
    $logger = app(LogManager::class)->channel('edqa')->getLogger();
    expect($logger)->toBeInstanceOf(Logger::class)
        ->and($logger->getHandlers()[0])->toBeInstanceOf(StreamHandler::class)
        ->and($logger->getHandlers()[0]->getUrl())->toBe('php://stderr');
});
