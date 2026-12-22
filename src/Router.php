<?php
declare(strict_types=1);
namespace App;

use App\Http\HttpException;
use App\Http\JsonResponse;
use App\Http\Request;
use App\Http\Response;

final class Router
{
    private array $routes = [];

    public function add(string $method, string $pattern, callable $handler, array $roles = [], bool $public = false): void
    {
        $regex = preg_replace_callback(
            '#\{([a-zA-Z_][a-zA-Z0-9_]*)\}#',
            fn($m) => '(?P<' . $m[1] . '>[^/]+)',
            $pattern
        );
        $this->routes[] = [
            'method' => strtoupper($method),
            'regex' => '#^' . $regex . '$#',
            'handler' => $handler,
            'roles' => $roles,
            'public' => $public,
        ];
    }

    public function dispatch(Request $req): void
    {
        try {
            foreach ($this->routes as $r) {
                if ($r['method'] !== $req->method) continue;
                if (!preg_match($r['regex'], $req->path, $m)) continue;

                foreach ($m as $k => $v) {
                    if (is_string($k)) $req->params[$k] = $v;
                }

                Auth::require($r['roles'], $r['public'], $req);

                $out = ($r['handler'])($req);
                if ($out instanceof JsonResponse) {
                    Response::json($out->data, $out->status);
                } else {
                    Response::json($out);
                }
                return;
            }
            throw new HttpException(404, 'Not Found', 'Route not found: ' . $req->path);
        } catch (HttpException $e) {
            Response::problem($e->status, $e->title, $e->detail, $e->errors);
        } catch (\Throwable $e) {
            error_log((string)$e);
            Response::problem(500, 'Internal Server Error', 'Unexpected error');
        }
    }
}