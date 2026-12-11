<?php

declare(strict_types=1);

use App\Kernel;
use Symfony\Component\HttpFoundation\Request;

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (PHP_SAPI === 'cli-server' && in_array($path, ['/wiki.css', '/wiki-editor.js'], true)
    && is_file(__DIR__ . $path)) {
    return false;
}

require dirname(__DIR__) . '/vendor/autoload.php';

$environment = getenv('APP_ENV') ?: 'prod';
$kernel = new Kernel($environment, $environment !== 'prod');
$request = Request::createFromGlobals();
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);
