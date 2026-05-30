<?php

declare(strict_types=1);

namespace App\Tests;

use App\Logger;
use PHPUnit\Framework\TestCase;

final class LoggerTest extends TestCase
{
    private string $path = '';

    protected function setUp(): void
    {
        $this->path = (string)tempnam(sys_get_temp_dir(), 'fcgi-log-');
    }

    protected function tearDown(): void
    {
        if ($this->path !== '' && is_file($this->path)) {
            unlink($this->path);
        }
    }

    public function test_log_writes_timestamped_line_with_json_context(): void
    {
        $logger = new Logger($this->path);
        $logger->log('FCGI', 'connected', ['host' => '127.0.0.1', 'port' => 9000]);

        $content = (string)file_get_contents($this->path);

        // [2026-05-24 09:30:00.123] [FCGI] connected {"host":"127.0.0.1","port":9000}
        $this->assertMatchesRegularExpression(
            '/^\[\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{3}\] \[FCGI\] connected '
            . '\{"host":"127\.0\.0\.1","port":9000\}\n$/',
            $content,
        );
    }

    public function test_log_without_context_omits_json_part(): void
    {
        $logger = new Logger($this->path);
        $logger->log('HTTP', 'listening');

        $content = (string)file_get_contents($this->path);

        $this->assertStringEndsWith("] [HTTP] listening\n", $content);
        $this->assertStringNotContainsString('{', $content);
    }

    public function test_log_appends_each_call_on_its_own_line(): void
    {
        $logger = new Logger($this->path);
        $logger->log('HTTP', 'accept');
        $logger->log('HTTP', 'response');

        $lines = array_values(array_filter(explode("\n", (string)file_get_contents($this->path))));

        $this->assertCount(2, $lines);
        $this->assertStringContainsString('accept', $lines[0]);
        $this->assertStringContainsString('response', $lines[1]);
    }
}
