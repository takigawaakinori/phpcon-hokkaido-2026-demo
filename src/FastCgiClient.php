<?php

declare(strict_types=1);

namespace App;

use RuntimeException;

/**
 * FastCGI レスポンダロールのクライアント実装。
 * 仕様: https://fastcgi-archives.github.io/FastCGI_Specification.html
 */
final class FastCgiClient
{
    private const VERSION = 1;

    // Record types
    private const TYPE_BEGIN_REQUEST = 1;
    private const TYPE_END_REQUEST   = 3;
    private const TYPE_PARAMS        = 4;
    private const TYPE_STDIN         = 5;
    private const TYPE_STDOUT        = 6;
    private const TYPE_STDERR        = 7;

    private const ROLE_RESPONDER = 1;

    // 1 レコードの content の上限 (contentLength は 2 バイトのため)
    private const MAX_CONTENT_SIZE = 65535;

    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly Logger $logger,
        private readonly float $timeoutSec = 5.0,
    ) {}

    private const TYPE_NAMES = [
        self::TYPE_BEGIN_REQUEST => 'BEGIN_REQUEST',
        self::TYPE_END_REQUEST   => 'END_REQUEST',
        self::TYPE_PARAMS        => 'PARAMS',
        self::TYPE_STDIN         => 'STDIN',
        self::TYPE_STDOUT        => 'STDOUT',
        self::TYPE_STDERR        => 'STDERR',
    ];

    /**
     * @param array<string, string> $params
     * @return array{stdout: string, stderr: string}
     */
    public function request(array $params, string $stdin = ''): array
    {
        $this->logger->log('FCGI', 'connecting', [
            'host' => $this->host,
            'port' => $this->port,
        ]);

        $socket = @stream_socket_client(
            "tcp://{$this->host}:{$this->port}",
            $errno,
            $errstr,
            $this->timeoutSec,
        );
        if ($socket === false) {
            $this->logger->log('FCGI', 'connect failed', ['errno' => $errno, 'errstr' => $errstr]);
            throw new RuntimeException("FastCGI への接続に失敗: {$errstr} ({$errno})");
        }
        $this->logger->log('FCGI', 'connected');

        try {
            $requestId = 1;

            // 1) BEGIN_REQUEST: role=RESPONDER, flags=0 (応答後に接続を閉じる)
            $beginBody = pack('nCx5', self::ROLE_RESPONDER, 0);
            $this->writeRecord($socket, self::TYPE_BEGIN_REQUEST, $requestId, $beginBody);

            // 2) PARAMS ストリーム
            $paramsBody = '';
            foreach ($params as $name => $value) {
                $paramsBody .= $this->encodeNameValuePair($name, $value);
            }
            $this->logger->log('FCGI', 'params encoded', [
                'count' => count($params),
                'bytes' => strlen($paramsBody),
            ]);
            $this->writeStream($socket, self::TYPE_PARAMS, $requestId, $paramsBody);

            // 3) STDIN ストリーム (リクエストボディ)
            $this->writeStream($socket, self::TYPE_STDIN, $requestId, $stdin);

            // 4) レスポンスを END_REQUEST まで読み続ける
            $response = $this->readResponse($socket);

            return $response;
        } finally {
            fclose($socket);
        }
    }

    /**
     * STDOUT / STDERR を END_REQUEST (または切断) まで読み集める。
     *
     * @return array{stdout: string, stderr: string}
     */
    private function readResponse($socket): array
    {
        $stdout = '';
        $stderr = '';
        while (true) {
            $header = $this->readExact($socket, 8);
            if ($header === '') {
                break;
            }
            $record  = $this->readRecordContent($socket, $header);

            switch ($record['type']) {
                case self::TYPE_STDOUT:
                    $stdout .= $record['content'];
                    break;
                case self::TYPE_STDERR:
                    $stderr .= $record['content'];
                    break;
                case self::TYPE_END_REQUEST:
                    $this->logger->log('FCGI', 'request complete', [
                        'stdout_bytes' => strlen($stdout),
                        'stderr_bytes' => strlen($stderr),
                    ]);
                    return ['stdout' => $stdout, 'stderr' => $stderr];
            }
        }

        return ['stdout' => $stdout, 'stderr' => $stderr];
    }

    /**
     * 8 バイトヘッダを解釈し、続く content (とパディング) をソケットから読み取る。
     * パディングは読み捨てる。
     *
     * @return array{type: int, content: string}
     */
    private function readRecordContent($socket, string $header): array
    {
        /** @var array{version:int,type:int,requestId:int,contentLength:int,paddingLength:int} $h */
        $h = unpack(
            'Cversion/Ctype/nrequestId/ncontentLength/CpaddingLength/Creserved',
            $header,
        );
        $content = $h['contentLength'] > 0
            ? $this->readExact($socket, $h['contentLength'])
            : '';
        if ($h['paddingLength'] > 0) {
            $this->readExact($socket, $h['paddingLength']);
        }

        $this->logger->log('FCGI', 'recv', [
            'type'      => self::TYPE_NAMES[$h['type']] ?? $h['type'],
            'requestId' => $h['requestId'],
            'contentLength' => $h['contentLength'],
            'paddingLength' => $h['paddingLength'],
        ]);

        return ['type' => $h['type'], 'content' => $content];
    }

    /**
     * ストリーム型レコード (PARAMS / STDIN / STDOUT / ...) を送信する。
     * 65535 バイトずつに分割し、終端として空レコードを 1 つ送る。
     */
    private function writeStream($socket, int $type, int $requestId, string $data): void
    {
        $offset = 0;
        $len = strlen($data);
        while ($offset < $len) {
            $chunk = substr($data, $offset, self::MAX_CONTENT_SIZE);
            $this->writeRecord($socket, $type, $requestId, $chunk);
            $offset += strlen($chunk);
        }
        // ストリーム終端
        $this->writeRecord($socket, $type, $requestId, '');
    }

    private function writeRecord($socket, int $type, int $requestId, string $content): void
    {
        $contentLength = strlen($content);
        // 8 バイト境界へパディング
        $paddingLength = (8 - ($contentLength % 8)) % 8;

        $header = pack(
            'CCnnCC',
            self::VERSION,
            $type,
            $requestId,
            $contentLength,
            $paddingLength,
            0,
        );
        $packet = $header . $content . str_repeat("\0", $paddingLength);

        $this->logger->log('FCGI', 'send', [
            'type'      => self::TYPE_NAMES[$type] ?? $type,
            'requestId' => $requestId,
            'contentLength' => $contentLength,
            'paddingLength' => $paddingLength,
        ]);

        $this->writeAll($socket, $packet);
    }

    /**
     * Name-Value Pair の符号化。
     * 長さが 127 以下なら 1 バイト、それ以上なら最上位ビットを立てた 4 バイト。
     */
    private function encodeNameValuePair(string $name, string $value): string
    {
        $nLen = strlen($name);
        $vLen = strlen($value);

        $out  = $nLen < 128 ? chr($nLen) : pack('N', $nLen | 0x80000000);
        $out .= $vLen < 128 ? chr($vLen) : pack('N', $vLen | 0x80000000);
        $out .= $name . $value;

        return $out;
    }

    private function writeAll($socket, string $data): void
    {
        $written = 0;
        $len = strlen($data);
        while ($written < $len) {
            $n = fwrite($socket, substr($data, $written));
            if ($n === false || $n === 0) {
                throw new RuntimeException('FastCGI への書き込みに失敗');
            }
            $written += $n;
        }
    }

    private function readExact($socket, int $length): string
    {
        $buf = '';
        while (strlen($buf) < $length) {
            $chunk = fread($socket, $length - strlen($buf));
            if ($chunk === false || $chunk === '') {
                if (feof($socket)) {
                    return $buf; // 切断
                }
                throw new RuntimeException('FastCGI からの読み出しに失敗');
            }
            $buf .= $chunk;
        }
        return $buf;
    }
}
