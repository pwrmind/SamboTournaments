<?php
declare(strict_types=1);
namespace App\Http;

use App\Inflect;

final class Request
{
    public array $params = [];

    public function __construct(
        public string $method,
        public string $path,
        public array $query,
        public array $headers,
        public array $body,
    ) {}

    public static function fromGlobals(): self
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        $query = Inflect::snakeKeys($_GET);

        $all = function_exists('getallheaders') ? getallheaders() : [];
        if (!$all) {
            foreach ($_SERVER as $k => $v) {
                if (str_starts_with($k, 'HTTP_')) {
                    $name = strtolower(str_replace('_', '-', substr($k, 5)));
                    $all[$name] = $v;
                }
            }
            if (isset($_SERVER['CONTENT_TYPE'])) $all['content-type'] = $_SERVER['CONTENT_TYPE'];
        }
        $headers = [];
        foreach ($all as $k => $v) $headers[strtolower($k)] = $v;

        $raw = file_get_contents('php://input') ?: '';
        $body = [];
        if ($raw !== '' && str_contains(strtolower($headers['content-type'] ?? ''), 'application/json')) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) $body = Inflect::snakeKeys($decoded);
        }

        return new self($method, $path, $query, $headers, $body);
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function input(string $key, mixed $default = null): mixed
    {
        return $this->body[$key] ?? $default;
    }

    public function query(string $key, mixed $default = null): mixed
    {
        return $this->query[$key] ?? $default;
    }
}