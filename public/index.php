<?php

declare(strict_types=1);

if (PHP_SAPI === 'cli-server') {
    $requestPath = rawurldecode((string) (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/'));
    $publicRoot = realpath(__DIR__);
    $staticFile = realpath(__DIR__ . $requestPath);

    if (
        $requestPath !== '/'
        && $publicRoot !== false
        && $staticFile !== false
        && is_file($staticFile)
        && str_starts_with($staticFile, $publicRoot . DIRECTORY_SEPARATOR)
    ) {
        return false;
    }
}

use formflow\AppFactory;
use formflow\AppRouter;
use formflow\HttpsDetector;
use formflow\HttpSecurity;
use formflow\OperationLock;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__) . '/vendor/autoload.php';

$root = dirname(__DIR__);
$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (trim((string) $requestPath, '/') !== 'health') {
    try {
        $operationLock = OperationLock::acquire($root, false, 10);
    } catch (\Throwable $exception) {
        error_log('Unable to acquire application operation lock: ' . $exception->getMessage());
        http_response_code(503);
        header('Retry-After: 30');
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Service temporarily unavailable. Please try again shortly.';
        return;
    }
}
$factory = new AppFactory($root);

if (is_file($root . '/.env')) {
    (new Dotenv())->usePutenv()->load($root . '/.env');
}

$security = $factory->security();
$trustedProxies = is_array($security['trusted_proxies'] ?? null)
    ? array_values(array_map('strval', $security['trusted_proxies']))
    : [];
$isHttps = (new HttpsDetector())->isHttps($_SERVER, $trustedProxies);

HttpSecurity::hardenSessionCookies($isHttps);
HttpSecurity::sendHeaders($isHttps);

(new AppRouter($factory, $security, $root))->dispatch();
