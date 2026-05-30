<?php

declare(strict_types=1);

namespace App\Tests;

use App\FastCgiClient;
use App\HttpServer;
use App\Logger;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class HttpServerTest extends TestCase
{
    private string $logPath = '';

    protected function setUp(): void
    {
        $this->logPath = (string)tempnam(sys_get_temp_dir(), 'fcgi-srv-');
    }

    protected function tearDown(): void
    {
        if ($this->logPath !== '' && is_file($this->logPath)) {
            unlink($this->logPath);
        }
    }

    private function makeServer(): HttpServer
    {
        $logger = new Logger($this->logPath);
        $fcgi   = new FastCgiClient('127.0.0.1', 9000, $logger);

        return new HttpServer('127.0.0.1', 8080, '/var/www/html', $fcgi, $logger);
    }

    /**
     * @param resource $stream
     */
    private function call(string $method, array $args): mixed
    {
        $ref = new ReflectionMethod(HttpServer::class, $method);

        return $ref->invokeArgs($this->makeServer(), $args);
    }

    /** @return resource */
    private function streamWith(string $contents)
    {
        $stream = fopen('php://temp', 'r+');
        self::assertNotFalse($stream);
        fwrite($stream, $contents);
        rewind($stream);

        return $stream;
    }

    // ---- readRequest ----

    public function test_read_request_parses_request_line_and_headers(): void
    {
        $raw = "GET /dice.php?n=2 HTTP/1.1\r\nHost: localhost\r\nAccept: */*\r\n\r\n";

        [$method, $uri, $version, $headers, $body] = $this->call('readRequest', [$this->streamWith($raw)]);

        $this->assertSame('GET', $method);
        $this->assertSame('/dice.php?n=2', $uri);
        $this->assertSame('HTTP/1.1', $version);
        $this->assertSame('localhost', $headers['host']);
        $this->assertSame('*/*', $headers['accept']);
        $this->assertSame('', $body);
    }

    public function test_read_request_reads_body_using_content_length(): void
    {
        $raw = "POST /submit HTTP/1.1\r\nHost: x\r\nContent-Length: 5\r\n\r\nhello-extra-ignored";

        [$method, , , $headers, $body] = $this->call('readRequest', [$this->streamWith($raw)]);

        $this->assertSame('POST', $method);
        $this->assertSame('5', $headers['content-length']);
        $this->assertSame('hello', $body);
    }

    public function test_read_request_returns_null_on_empty_input(): void
    {
        $this->assertNull($this->call('readRequest', [$this->streamWith('')]));
    }

    // ---- writeResponse ----

    public function test_write_response_defaults_to_200_and_sets_content_length(): void
    {
        $client = $this->streamWith('');
        $this->call('writeResponse', [$client, "Content-Type: text/html\r\n\r\n<h1>Hi</h1>"]);

        $out = stream_get_contents($client, offset: 0);

        $this->assertStringStartsWith("HTTP/1.1 200 OK\r\n", $out);
        $this->assertStringContainsString("Content-Type: text/html\r\n", $out);
        $this->assertStringContainsString("Content-Length: 11\r\n", $out);
        $this->assertStringEndsWith("\r\n\r\n<h1>Hi</h1>", $out);
    }

    public function test_write_response_translates_cgi_status_to_http_status_line(): void
    {
        $client = $this->streamWith('');
        $cgi = "Status: 404 Not Found\r\nContent-Type: text/plain\r\n\r\nNope";
        $this->call('writeResponse', [$client, $cgi]);

        $out = stream_get_contents($client, offset: 0);

        $this->assertStringStartsWith("HTTP/1.1 404 Not Found\r\n", $out);
        // Status 行は HTTP ヘッダとしては転送しない
        $this->assertStringNotContainsString('Status:', $out);
        $this->assertStringEndsWith("\r\n\r\nNope", $out);
    }

    public function test_write_response_handles_lf_only_separator(): void
    {
        $client = $this->streamWith('');
        $this->call('writeResponse', [$client, "Content-Type: text/plain\n\nHello"]);

        $out = stream_get_contents($client, offset: 0);

        $this->assertStringContainsString("Content-Length: 5\r\n", $out);
        $this->assertStringEndsWith("\r\n\r\nHello", $out);
    }

    // ---- splitPeer ----

    /**
     * @return array<string, array{0:string, 1:array{0:string,1:string}}>
     */
    public static function peerProvider(): array
    {
        return [
            'ipv4'         => ['127.0.0.1:54321', ['127.0.0.1', '54321']],
            'ipv6'         => ['[::1]:54321', ['::1', '54321']],
            'empty'        => ['', ['', '']],
            'no port'      => ['example.com', ['example.com', '']],
        ];
    }

    /**
     * @param array{0:string,1:string} $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('peerProvider')]
    public function test_split_peer(string $peer, array $expected): void
    {
        $this->assertSame($expected, $this->call('splitPeer', [$peer]));
    }
}
