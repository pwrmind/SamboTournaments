<?php
declare(strict_types=1);

$uriPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (is_string($uriPath) && $uriPath !== '/' && is_file(__DIR__ . $uriPath)) {
    return false; // PHP built-in server: отдать статический файл (uploads, index.html)
}

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, Authorization, Idempotency-Key');
header('Access-Control-Allow-Methods: GET, POST, PATCH, DELETE, OPTIONS');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

spl_autoload_register(function (string $class): void {
    $prefix = 'App\\';
    if (!str_starts_with($class, $prefix)) return;
    $rel = substr($class, strlen($prefix));
    $file = __DIR__ . '/../src/' . str_replace('\\', '/', $rel) . '.php';
    if (is_file($file)) require $file;
});

use App\Database;
use App\Auth;
use App\Router;
use App\Http\Request;
use App\Http\Response;

date_default_timezone_set('UTC');

$config = [
    'db_dsn'      => getenv('DB_DSN') ?: 'sqlite:' . __DIR__ . '/../sambo.sqlite',
    'db_user'     => getenv('DB_USER') ?: null,
    'db_pass'     => getenv('DB_PASS') ?: null,
    'jwt_secret'  => getenv('JWT_SECRET') ?: 'dev-secret-change-me',
    'jwt_ttl'     => (int)(getenv('JWT_TTL') ?: 43200),
    'refresh_ttl' => (int)(getenv('REFRESH_TTL') ?: 2592000),
];

Database::init($config['db_dsn'], $config['db_user'], $config['db_pass']);
Auth::init($config['jwt_secret'], $config['jwt_ttl'], $config['refresh_ttl']);

$router = new Router();
require __DIR__ . '/../src/routes.php';

$router->dispatch(Request::fromGlobals());