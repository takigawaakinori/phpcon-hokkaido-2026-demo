<?php

declare(strict_types=1);

namespace App\Tests;

use App\FastCgiClient;
use App\Logger;
use PHPUnit\Framework\TestCase;

/**
 * 偽の php-fpm を fork した子プロセスで立て、実際の TCP 越しに
 * FastCGI のリクエスト送信〜レスポンス受信の往復を検証する。
 *
 * 子プロセス側では PHPUnit の shutdown 処理を走らせたくないため、
 * サーバ仕事を終えたら SIGKILL で即終了する。
 */
final class FastCgiClientTest extends TestCase
{
    // FastCGI レコードタイプ
    private const TYPE_END_REQUEST = 3;
    private const TYPE_PARAMS      = 4;
    private const TYPE_STDIN       = 5;
    private const TYPE_STDOUT      = 6;
    private const TYPE_STDERR      = 7;

    private string $logPath = '';

    protected function setUp(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->markTestSkipped('pcntl / posix 拡張が必要です');
        }
        $this->logPath = (string)tempnam(sys_get_temp_dir(), 'fcgi-cli-');
    }

    protected function tearDown(): void
    {
        if ($this->logPath !== '' && is_file($this->logPath)) {
            unlink($this->logPath);
        }
    }

    public function test_request_sends_params_and_assembles_stdout_and_stderr(): void
    {
        $cgiResponse = "Status: 201 Created\r\nContent-Type: text/plain\r\n\r\nDICE=4";

        $received = $this->roundTrip(
            params: [
                'REQUEST_METHOD'  => 'GET',
                'SCRIPT_FILENAME' => '/var/www/html/index.php',
                'QUERY_STRING'    => 'a=1',
            ],
            stdin: '',
            // 子が返すレスポンス: STDOUT を 2 つに分割し、STDERR も混ぜる
            respond: function ($conn) use ($cgiResponse): void {
                $half = (int)ceil(strlen($cgiResponse) / 2);
                fwrite($conn, $this->record(self::TYPE_STDOUT, substr($cgiResponse, 0, $half)));
                fwrite($conn, $this->record(self::TYPE_STDOUT, substr($cgiResponse, $half)));
                fwrite($conn, $this->record(self::TYPE_STDERR, 'a warning'));
                fwrite($conn, $this->record(self::TYPE_END_REQUEST, pack('NCx3', 0, 0)));
            },
            result: $result,
        );

        // クライアントが分割 STDOUT を正しく結合し、STDERR を分離できている
        $this->assertSame($cgiResponse, $result['stdout']);
        $this->assertSame('a warning', $result['stderr']);

        // クライアントが送った PARAMS が仕様どおりにエンコードされている
        $params = $this->extractParams($received);
        $this->assertSame('GET', $params['REQUEST_METHOD'] ?? null);
        $this->assertSame('/var/www/html/index.php', $params['SCRIPT_FILENAME'] ?? null);
        $this->assertSame('a=1', $params['QUERY_STRING'] ?? null);
    }

    public function test_request_encodes_long_values_and_request_body(): void
    {
        $longValue = str_repeat('x', 300); // 128 バイト以上 → 4 バイト長エンコード
        $body      = 'name=taro&age=20';

        $received = $this->roundTrip(
            params: ['HTTP_X_LONG' => $longValue, 'REQUEST_METHOD' => 'POST'],
            stdin: $body,
            respond: function ($conn): void {
                fwrite($conn, $this->record(self::TYPE_STDOUT, "Content-Type: text/plain\r\n\r\nok"));
                fwrite($conn, $this->record(self::TYPE_END_REQUEST, pack('NCx3', 0, 0)));
            },
            result: $result,
        );

        $this->assertSame("Content-Type: text/plain\r\n\r\nok", $result['stdout']);

        $params = $this->extractParams($received);
        $this->assertSame($longValue, $params['HTTP_X_LONG'] ?? null);
        $this->assertSame('POST', $params['REQUEST_METHOD'] ?? null);
        $this->assertSame($body, $this->extractStdin($received));
    }

    /**
     * 偽 php-fpm を子プロセスで立て、FastCgiClient::request を実行する。
     * 子が受信した生バイト列を返し、$result に request の戻り値を入れる。
     *
     * @param array<string, string> $params
     * @param callable(resource):void $respond 子がクライアントへ返す処理
     * @param array{stdout:string,stderr:string}|null $result
     */
    private function roundTrip(array $params, string $stdin, callable $respond, ?array &$result): string
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->assertNotFalse($server, "listen 失敗: {$errstr} ({$errno})");
        $addr = (string)stream_socket_get_name($server, false);
        $port = (int)substr($addr, strrpos($addr, ':') + 1);

        // 子(偽 php-fpm) が受信した生バイトを親へ渡すための IPC
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $this->assertNotFalse($pair);
        [$childIpc, $parentIpc] = $pair;

        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid, 'fork 失敗');

        if ($pid === 0) {
            // ---- 子プロセス: 偽 php-fpm ----
            fclose($parentIpc);
            // 万一ハングしても 10 秒で自爆する保険
            pcntl_async_signals(true);
            pcntl_signal(SIGALRM, static function (): void {
                posix_kill(posix_getpid(), SIGKILL);
            });
            pcntl_alarm(10);

            $conn = stream_socket_accept($server, 5);
            if ($conn !== false) {
                $raw = $this->readUntilStdinEnd($conn);
                fwrite($childIpc, $raw);
                $respond($conn);
                fflush($conn);
            }
            // PHPUnit の shutdown を走らせず即終了
            posix_kill(posix_getpid(), SIGKILL);
        }

        // ---- 親プロセス ----
        fclose($childIpc);
        fclose($server);

        $client = new FastCgiClient('127.0.0.1', $port, new Logger($this->logPath), 5.0);
        $result = $client->request($params, $stdin);

        $received = (string)stream_get_contents($parentIpc);
        fclose($parentIpc);
        pcntl_waitpid($pid, $status);

        return $received;
    }

    // ---- FastCGI レコードの符号化／復号ヘルパ ----

    private function record(int $type, string $content): string
    {
        $len     = strlen($content);
        $padding = (8 - ($len % 8)) % 8;
        $header  = pack('CCnnCC', 1, $type, 1, $len, $padding, 0);

        return $header . $content . str_repeat("\0", $padding);
    }

    /** @param resource $conn */
    private function readUntilStdinEnd($conn): string
    {
        $received = '';
        while (true) {
            $header = $this->readExact($conn, 8);
            if (strlen($header) < 8) {
                break;
            }
            $received .= $header;
            $h = unpack('Cversion/Ctype/nrequestId/ncontentLength/CpaddingLength/Creserved', $header);
            $toRead = $h['contentLength'] + $h['paddingLength'];
            if ($toRead > 0) {
                $received .= $this->readExact($conn, $toRead);
            }
            // STDIN の空レコード = リクエスト終端
            if ($h['type'] === self::TYPE_STDIN && $h['contentLength'] === 0) {
                break;
            }
        }

        return $received;
    }

    /** @param resource $conn */
    private function readExact($conn, int $length): string
    {
        $buf = '';
        while (strlen($buf) < $length) {
            $chunk = fread($conn, $length - strlen($buf));
            if ($chunk === false || $chunk === '') {
                if (feof($conn)) {
                    break;
                }
                continue;
            }
            $buf .= $chunk;
        }

        return $buf;
    }

    /**
     * 受信した生レコード列から指定タイプの content を連結して取り出す。
     */
    private function collect(string $raw, int $wantType): string
    {
        $out    = '';
        $offset = 0;
        $len    = strlen($raw);
        while ($offset + 8 <= $len) {
            $h = unpack(
                'Cversion/Ctype/nrequestId/ncontentLength/CpaddingLength/Creserved',
                substr($raw, $offset, 8),
            );
            $offset += 8;
            if ($h['type'] === $wantType) {
                $out .= substr($raw, $offset, $h['contentLength']);
            }
            $offset += $h['contentLength'] + $h['paddingLength'];
        }

        return $out;
    }

    private function extractStdin(string $raw): string
    {
        return $this->collect($raw, self::TYPE_STDIN);
    }

    /**
     * @return array<string, string>
     */
    private function extractParams(string $raw): array
    {
        $body   = $this->collect($raw, self::TYPE_PARAMS);
        $params = [];
        $i      = 0;
        $len    = strlen($body);
        while ($i < $len) {
            $nLen = $this->readLength($body, $i);
            $vLen = $this->readLength($body, $i);
            $name = substr($body, $i, $nLen);
            $i += $nLen;
            $value = substr($body, $i, $vLen);
            $i += $vLen;
            $params[$name] = $value;
        }

        return $params;
    }

    private function readLength(string $body, int &$i): int
    {
        $first = ord($body[$i]);
        if ($first < 128) {
            $i += 1;

            return $first;
        }
        /** @var array{1:int} $u */
        $u = unpack('N', substr($body, $i, 4));
        $i += 4;

        return $u[1] & 0x7fffffff;
    }
}
