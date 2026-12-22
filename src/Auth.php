<?php
declare(strict_types=1);
namespace App;

use App\Http\HttpException;
use App\Http\Request;

final class Auth
{
    private static string $secret = '';
    private static int $ttl = 43200;
    private static int $refreshTtl = 2592000;
    private static ?array $claims = null;
    private static bool $parsed = false;

    public static function init(string $secret, int $ttl, int $refreshTtl): void
    {
        self::$secret = $secret;
        self::$ttl = $ttl;
        self::$refreshTtl = $refreshTtl;
    }

    private static function b64u(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    private static function b64uDecode(string $s): string
    {
        $pad = (4 - strlen($s) % 4) % 4;
        return base64_decode(strtr($s, '-_', '+/') . str_repeat('=', $pad)) ?: '';
    }

    public static function issue(array $claims, string $type = 'access'): string
    {
        $now = time();
        $payload = $claims + [
            'iat' => $now,
            'exp' => $now + ($type === 'refresh' ? self::$refreshTtl : self::$ttl),
            'typ' => $type,
            'jti' => Uuid::v4(),
        ];
        $h = self::b64u(json_encode(['alg' => 'HS256', 'typ' => 'JWT'], JSON_UNESCAPED_UNICODE));
        $p = self::b64u(json_encode($payload, JSON_UNESCAPED_UNICODE));
        $sig = self::b64u(hash_hmac('sha256', "$h.$p", self::$secret, true));
        return "$h.$p.$sig";
    }

    public static function verify(string $token): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) throw new HttpException(401, 'Unauthorized', 'Malformed token');
        [$h, $p, $s] = $parts;

        $expected = self::b64u(hash_hmac('sha256', "$h.$p", self::$secret, true));
        if (!hash_equals($expected, $s)) throw new HttpException(401, 'Unauthorized', 'Invalid signature');

        $payload = json_decode(self::b64uDecode($p), true);
        if (!is_array($payload)) throw new HttpException(401, 'Unauthorized', 'Invalid payload');
        if (($payload['exp'] ?? 0) < time()) throw new HttpException(401, 'Unauthorized', 'Token expired');
        return $payload;
    }

    public static function parse(Request $req): ?array
    {
        if (self::$parsed) return self::$claims;
        self::$parsed = true;

        $header = $req->header('Authorization');
        if ($header && preg_match('/^Bearer\s+(.+)$/i', $header, $m)) {
            try {
                self::$claims = self::verify($m[1]);
            } catch (HttpException) {
                self::$claims = null;
            }
        }
        return self::$claims;
    }

    public static function require(array $roles, bool $public, Request $req): void
    {
        $claims = self::parse($req);
        if ($public) return;
        if (!$claims) throw new HttpException(401, 'Unauthorized', 'Authentication required');

        $role = $claims['role'] ?? 'participant';
        if ($roles && $role !== 'admin' && !in_array($role, $roles, true)) {
            throw new HttpException(403, 'Forbidden', 'Role not allowed');
        }
    }

    public static function claims(): ?array { return self::$claims; }
    public static function userId(): ?string
    {
        $c = self::$claims;
        if (!$c) return null;
        if (!empty($c['staff'])) return null; // staff PIN — не пользователь из users
        return $c['sub'] ?? null;
    }
    public static function staffContext(): ?array { return self::$claims['staff'] ?? null; }
}