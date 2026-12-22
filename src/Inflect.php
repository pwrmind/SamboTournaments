<?php
declare(strict_types=1);
namespace App;

final class Inflect
{
    public static function camel(string $s): string
    {
        return preg_replace_callback('/_([a-z0-9])/', fn($m) => strtoupper($m[1]), $s);
    }

    public static function snake(string $s): string
    {
        return strtolower(preg_replace('/[A-Z]/', '_$0', $s));
    }

    public static function camelize(mixed $data): mixed
    {
        if (!is_array($data)) return $data;
        $out = [];
        foreach ($data as $k => $v) {
            $nk = is_string($k) ? self::camel($k) : $k;
            $out[$nk] = self::camelize($v);
        }
        return array_is_list($data) ? array_values($out) : $out;
    }

    public static function snakeKeys(mixed $data): mixed
    {
        if (!is_array($data)) return $data;
        $out = [];
        foreach ($data as $k => $v) {
            $nk = is_string($k) ? self::snake($k) : $k;
            $out[$nk] = is_array($v) ? self::snakeKeys($v) : $v;
        }
        return $out;
    }
}