<?php
declare(strict_types=1);
namespace App;

use PDO;

final class Database
{
    private static ?PDO $pdo = null;

    public static function init(string $dsn, ?string $user, ?string $pass): void
    {
        self::$pdo = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        if (str_starts_with($dsn, 'sqlite:')) {
            self::$pdo->exec('PRAGMA journal_mode = WAL;');
            self::$pdo->exec('PRAGMA foreign_keys = ON;');
            self::$pdo->exec('PRAGMA synchronous = NORMAL;');
        }
    }

    public static function pdo(): PDO
    {
        if (!self::$pdo) throw new \RuntimeException('DB is not initialized');
        return self::$pdo;
    }
}