<?php

declare(strict_types=1);

namespace App;

use RuntimeException;
use Throwable;

/**
 * 学習用の最小 HTTP サーバ。
 * 受け取った HTTP リクエストを FastCGI に変換して php-fpm に転送する。
 */
final class HttpServer
{
    /**
     * preconnect (TCP は張られたがデータを送ってこない投機的接続) を弾くための
     * 最初の1バイトを待つ猶予秒数。この時間内に何も来なければ即クローズする。
     * 0 にすると本物のリクエストも誤って弾くため、ごく短い値にとどめる。
     */
    private const PRECONNECT_WAIT_SEC = 1;

    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $documentRoot,
        private readonly FastCgiClient $fcgi,
        private readonly Logger $logger,
        private readonly int $readTimeoutSec = 5,
    ) {
    }

    public function run(): void
    {
        $server = @stream_socket_server(
            "tcp://{$this->host}:{$this->port}",
            $errno,
            $errstr,
        );
        if ($server === false) {
            throw new RuntimeException("listen 失敗: {$errstr} ({$errno})");
        }

        echo "[fastcgi-server] listening on {$this->host}:{$this->port}\n";
        $this->logger->log('HTTP', 'listening', ['host' => $this->host, 'port' => $this->port]);

        while (true) {
            $client = @stream_socket_accept($server, -1, $peer);
            if ($client === false) {
                continue;
            }
            $this->logger->log('HTTP', 'accept', ['peer' => (string)$peer]);

            // preconnect 対策: 短い猶予内に1バイトも届かなければ投機的接続とみなして即クローズ。
            // これをしないと逐次処理のサーバが空接続1本に readTimeout 秒ぶんブロックされる。
            $read = [$client];
            $write = $except = [];
            if (@stream_select($read, $write, $except, self::PRECONNECT_WAIT_SEC) === 0) {
                $this->logger->log('HTTP', 'preconnect rejected', [
                    'peer' => (string)$peer,
                    'waited' => self::PRECONNECT_WAIT_SEC,
                ]);
                fclose($client);
                continue;
            }

            // ボディ読取りなど以降の read 用にタイムアウトを設定
            stream_set_timeout($client, $this->readTimeoutSec);
            try {
                $this->handle($client, (string)$peer);
            } catch (Throwable $e) {
                $this->logger->log('HTTP', 'error', ['message' => $e->getMessage()]);
                fwrite(STDERR, "[fastcgi-server] error: {$e->getMessage()}\n");
                @fwrite($client, "HTTP/1.1 500 Internal Server Error\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
            } finally {
                fclose($client);
            }
        }
    }

    /** @param resource $client */
    private function handle($client, string $peer): void
    {
        $request = $this->readRequest($client);
        if ($request === null) {
            $this->logger->log('HTTP', 'empty request, closing');
            return;
        }
        [$method, $uri, $version, $headers, $body] = $request;

        $this->logger->log('HTTP', 'request parsed', [
            'method'      => $method,
            'uri'         => $uri,
            'version'     => $version,
            'headerCount' => count($headers),
            'bodyBytes'   => strlen($body),
        ]);

        $parts  = parse_url($uri) ?: [];
        $path   = $parts['path'] ?? '/';
        $query  = $parts['query'] ?? '';

        // .php で終わるパスはそれを実行、それ以外は index.php に丸める (学習用の単純化)
        $scriptName = str_ends_with($path, '.php') ? $path : '/index.php';
        $scriptFilename = $this->documentRoot . $scriptName;

        [$remoteAddr, $remotePort] = $this->splitPeer($peer);

        $params = [
            'GATEWAY_INTERFACE' => 'CGI/1.1',
            'SERVER_PROTOCOL'   => $version,
            'SERVER_SOFTWARE'   => 'fastcgi-server-learn/0.1',
            'SERVER_ADDR'       => $this->host,
            'SERVER_PORT'       => (string)$this->port,
            'SERVER_NAME'       => $headers['host'] ?? 'localhost',
            'REMOTE_ADDR'       => $remoteAddr,
            'REMOTE_PORT'       => $remotePort,
            'REQUEST_METHOD'    => $method,
            'REQUEST_URI'       => $uri,
            'QUERY_STRING'      => $query,
            'DOCUMENT_ROOT'     => $this->documentRoot,
            'DOCUMENT_URI'      => $scriptName,
            'SCRIPT_NAME'       => $scriptName,
            'SCRIPT_FILENAME'   => $scriptFilename,
            'CONTENT_TYPE'      => $headers['content-type'] ?? '',
            'CONTENT_LENGTH'    => $headers['content-length'] ?? '',
        ];

        // HTTP_* として全リクエストヘッダを引き渡す
        foreach ($headers as $name => $value) {
            $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
            $params[$key] = $value;
        }

        $this->logger->log('HTTP', 'cgi-params (key ones)', [
            'SCRIPT_FILENAME' => $params['SCRIPT_FILENAME'],
            'REQUEST_METHOD'  => $params['REQUEST_METHOD'],
            'QUERY_STRING'    => $params['QUERY_STRING'],
            'CONTENT_LENGTH'  => $params['CONTENT_LENGTH'],
        ]);

        $result = $this->fcgi->request($params, $body);

        if ($result['stderr'] !== '') {
            fwrite(STDERR, "[php-fpm stderr] {$result['stderr']}\n");
        }

        $this->writeResponse($client, $result['stdout']);
    }

    /**
     * @param resource $client
     * @return array{0:string,1:string,2:string,3:array<string,string>,4:string}|null
     */
    private function readRequest($client): ?array
    {
        // ヘッダ部 (CRLF CRLF まで) を読む
        $raw = '';
        while (!feof($client)) {
            $line = fgets($client, 8192);
            if ($line === false) {
                if (stream_get_meta_data($client)['timed_out'] ?? false) {
                    $this->logger->log('HTTP', 'read timeout', [
                        'sec'      => $this->readTimeoutSec,
                        'partial'  => strlen($raw),
                    ]);
                }
                break;
            }
            $raw .= $line;
            if (str_ends_with($raw, "\r\n\r\n") || str_ends_with($raw, "\n\n")) {
                break;
            }
        }
        if ($raw === '') {
            return null;
        }

        $lines = preg_split("/\r\n|\n/", rtrim($raw)) ?: [];
        $requestLine = array_shift($lines) ?? '';
        if (!preg_match('#^(\S+)\s+(\S+)\s+(HTTP/\S+)$#', $requestLine, $m)) {
            return null;
        }
        [$method, $uri, $version] = [$m[1], $m[2], $m[3]];

        $headers = [];
        foreach ($lines as $line) {
            if ($line === '' || !str_contains($line, ':')) {
                continue;
            }
            [$name, $value] = explode(':', $line, 2);
            $headers[strtolower(trim($name))] = trim($value);
        }

        // ボディを Content-Length 分だけ読む (学習用: chunked は未対応)
        $body = '';
        $contentLength = (int)($headers['content-length'] ?? 0);
        while (strlen($body) < $contentLength) {
            $chunk = fread($client, $contentLength - strlen($body));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $body .= $chunk;
        }

        return [$method, $uri, $version, $headers, $body];
    }

    /**
     * FastCGI から戻ってきた CGI レスポンス (ヘッダ + 空行 + ボディ) を
     * HTTP レスポンスに整形して書き戻す。
     *
     * @param resource $client
     */
    private function writeResponse($client, string $cgi): void
    {
        // CRLF CRLF または LF LF でヘッダとボディを分離
        $sepCrlf = strpos($cgi, "\r\n\r\n");
        $sepLf   = strpos($cgi, "\n\n");
        if ($sepCrlf !== false && ($sepLf === false || $sepCrlf <= $sepLf)) {
            $rawHeaders = substr($cgi, 0, $sepCrlf);
            $body       = substr($cgi, $sepCrlf + 4);
        } elseif ($sepLf !== false) {
            $rawHeaders = substr($cgi, 0, $sepLf);
            $body       = substr($cgi, $sepLf + 2);
        } else {
            $rawHeaders = '';
            $body       = $cgi;
        }

        $statusLine = 'HTTP/1.1 200 OK';
        $headerLines = [];
        foreach (preg_split("/\r\n|\n/", $rawHeaders) ?: [] as $line) {
            if ($line === '') {
                continue;
            }
            // CGI の "Status: 404 Not Found" を HTTP ステータス行に変換
            if (stripos($line, 'Status:') === 0) {
                $statusLine = 'HTTP/1.1 ' . trim(substr($line, 7));
                continue;
            }
            $headerLines[] = $line;
        }
        $headerLines[] = 'Content-Length: ' . strlen($body);
        $headerLines[] = 'Connection: close';

        $this->logger->log('HTTP', 'response', [
            'status'    => $statusLine,
            'headers'   => $headerLines,
            'bodyBytes' => strlen($body),
        ]);

        $response = $statusLine . "\r\n"
            . implode("\r\n", $headerLines) . "\r\n\r\n"
            . $body;

        fwrite($client, $response);
    }

    /** @return array{0:string,1:string} */
    private function splitPeer(string $peer): array
    {
        // IPv6 ([::1]:1234) と IPv4 (127.0.0.1:1234) の両方に対応
        if ($peer === '') {
            return ['', ''];
        }
        if ($peer[0] === '[') {
            $end = strpos($peer, ']');
            if ($end !== false) {
                $addr = substr($peer, 1, $end - 1);
                $port = ltrim(substr($peer, $end + 1), ':');
                return [$addr, $port];
            }
        }
        $pos = strrpos($peer, ':');
        if ($pos === false) {
            return [$peer, ''];
        }
        return [substr($peer, 0, $pos), substr($peer, $pos + 1)];
    }
}
