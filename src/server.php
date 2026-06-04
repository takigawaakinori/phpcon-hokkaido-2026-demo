<?php

declare(strict_types=1);

require __DIR__ . '/Logger.php';
require __DIR__ . '/FastCgiClient.php';
require __DIR__ . '/HttpServer.php';

use App\FastCgiClient;
use App\HttpServer;
use App\Logger;

$listenHost   = getenv('LISTEN_HOST')   ?: '0.0.0.0';
$listenPort   = (int)(getenv('LISTEN_PORT') ?: 80);
$documentRoot = getenv('DOCUMENT_ROOT') ?: '/var/www/html';
$fcgiHost     = getenv('FCGI_HOST')     ?: 'php-fpm';
$fcgiPort     = (int)(getenv('FCGI_PORT') ?: 9000);
$logPath      = getenv('LOG_PATH')      ?: '/var/log/app/server.log';
$readTimeout  = (int)(getenv('READ_TIMEOUT_SEC') ?: 5);

// ログディレクトリを作っておく (バインドマウント先が無いとき用)
$logDir = dirname($logPath);
if (!is_dir($logDir)) {
    @mkdir($logDir, 0777, true);
}

$logger = new Logger($logPath);
$logger->log('BOOT', 'starting', [
    'listen' => "{$listenHost}:{$listenPort}",
    'docRoot' => $documentRoot,
    'fcgi' => "{$fcgiHost}:{$fcgiPort}",
]);

$client = new FastCgiClient($fcgiHost, $fcgiPort, $logger);
$server = new HttpServer($listenHost, $listenPort, $documentRoot, $client, $logger, $readTimeout);
$server->run();
