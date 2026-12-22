<?php
declare(strict_types=1);
namespace App\Http;

use App\Inflect;

final class Response
{
    public static function json(mixed $data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        if ($status === 204 || $data === null) return;
        echo json_encode(Inflect::camelize($data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function problem(int $status, string $title, string $detail = '', array $errors = []): void
    {
        http_response_code($status);
        header('Content-Type: application/problem+json; charset=utf-8');
        echo json_encode([
            'type' => 'about:blank',
            'title' => $title,
            'status' => $status,
            'detail' => $detail,
            'errors' => $errors,
        ], JSON_UNESCAPED_UNICODE);
    }
}