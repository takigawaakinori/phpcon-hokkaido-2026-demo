<?php

declare(strict_types=1);

/**
 * nginx-modoki (ワンショット版)
 *
 * server.php のように常駐せず、CLI から実行されたときに 1 回だけ
 * FastCgiClient を立ち上げて php-fpm にリクエストを投げ、返ってきた
 * レスポンスをそのままターミナルに表示して終了する。
 *
 *   php nginx-modoki.php
 *
 * 接続先などは環境変数で上書きできる:
 *   FCGI_HOST       接続先ホスト           (default 127.0.0.1)
 *   FCGI_PORT       接続先ポート           (default 9000)
 *   SCRIPT_FILENAME php-fpm から見た実行スクリプトの絶対パス
 *                                          (default /var/www/html/index.php)
 *   REQUEST_URI     リクエスト URI         (default /)
 *   LOG_PATH        ログ出力先             (default ../logs/nginx-modoki.log)
 *
 * 注: SCRIPT_FILENAME は「php-fpm 側のファイルシステム」から見たパス。
 *     docker の php-fpm サービス越しなら /var/www/html/index.php、
 *     ローカル php-fpm 直叩きなら実ファイル (例: このリポジトリの public/index.php)
 *     を指定する。
 */

require __DIR__ . '/Logger.php';
require __DIR__ . '/FastCgiClient.php';

use App\FastCgiClient;
use App\Logger;

$fcgiHost       = getenv('FCGI_HOST') ?: '127.0.0.1';
$fcgiPort       = (int)(getenv('FCGI_PORT') ?: 9000);
$scriptFilename = getenv('SCRIPT_FILENAME') ?: '/var/www/html/index.php';
$requestUri     = getenv('REQUEST_URI') ?: '/';
$logPath        = getenv('LOG_PATH') ?: __DIR__ . '/../logs/nginx-modoki.log';

// ログディレクトリが無ければ作っておく
$logDir = dirname($logPath);
if (!is_dir($logDir)) {
    @mkdir($logDir, 0777, true);
}

$logger = new Logger($logPath);

$client = new FastCgiClient($fcgiHost, $fcgiPort, $logger);

// URI を path / query に分解して CGI パラメータを組み立てる
$parts        = parse_url($requestUri) ?: [];
$query        = $parts['query'] ?? '';
$documentRoot = dirname($scriptFilename);
$scriptName   = '/' . basename($scriptFilename);

$params = [
    'GATEWAY_INTERFACE' => 'CGI/1.1',
    'SERVER_PROTOCOL'   => 'HTTP/1.1',
    'SERVER_SOFTWARE'   => 'nginx-modoki/0.1',
    'REQUEST_METHOD'    => 'GET',
    'REQUEST_URI'       => $requestUri,
    'QUERY_STRING'      => $query,
    'DOCUMENT_ROOT'     => $documentRoot,
    'DOCUMENT_URI'      => $scriptName,
    'SCRIPT_NAME'       => $scriptName,
    'SCRIPT_FILENAME'   => $scriptFilename,
    'CONTENT_TYPE'      => '',
    'CONTENT_LENGTH'    => '',
];

fwrite(
    STDERR,
    "[nginx-modoki] GET {$requestUri} -> {$fcgiHost}:{$fcgiPort} "
    . "(SCRIPT_FILENAME={$scriptFilename})\n"
);

try {
    $result = $client->request($params);
} catch (\RuntimeException $e) {
    fwrite(STDERR, "[nginx-modoki] エラー: {$e->getMessage()}\n");
    fwrite(STDERR, "  php-fpm が {$fcgiHost}:{$fcgiPort} で起動しているか確認してください。\n");
    fwrite(STDERR, "  (例: docker compose up -d)\n");
    exit(1);
}

if ($result['stderr'] !== '') {
    fwrite(STDERR, "[php-fpm stderr] {$result['stderr']}\n");
}

// php-fpm が返す CGI レスポンス (ヘッダ + 空行 + ボディ) をそのまま表示
echo $result['stdout'];

// ボディ末尾に改行が無ければ補ってプロンプトが行頭に来るようにする
if ($result['stdout'] !== '' && !str_ends_with($result['stdout'], "\n")) {
    echo "\n";
}
