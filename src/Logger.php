<?php

declare(strict_types=1);

namespace App;

/**
 * 学習用の最小ロガー。1 行 = 1 イベントで追記する。
 */
final class Logger
{
    public function __construct(
        private readonly string $path,
    ) {
    }

    /**
     * @param array<string, mixed> $context
     */
    public function log(string $tag, string $message, array $context = []): void
    {
        $now = microtime(true);
        $ts  = date('Y-m-d H:i:s', (int)$now)
            . sprintf('.%03d', (int)(($now - (int)$now) * 1000));

        $ctx = $context === []
            ? ''
            : ' ' . (json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '');

        $line = "[{$ts}] [{$tag}] {$message}{$ctx}\n";

        file_put_contents($this->path, $line, FILE_APPEND | LOCK_EX);
    }
}
