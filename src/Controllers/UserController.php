<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Database;
use App\Http\HttpException;
use App\Http\JsonResponse;
use App\Http\Request;
use App\Uuid;

final class UserController
{
    public static function list(Request $req): JsonResponse
    {
        $pdo = Database::pdo();
        $page = max(1, (int)$req->query('page', 1));
        $ps = min(200, max(1, (int)$req->query('page_size', 50)));
        $where = [];
        $params = [];

        if ($role = $req->query('role')) { $where[] = 'global_role = ?'; $params[] = $role; }

        $sqlWhere = $where ? 'WHERE ' . implode(' AND ', $where) : '';
        $st = $pdo->prepare("SELECT * FROM users $sqlWhere ORDER BY created_at DESC LIMIT ? OFFSET ?");
        $idx = 1;
        foreach ($params as $p) $st->bindValue($idx++, $p);
        $st->bindValue($idx++, $ps, \PDO::PARAM_INT);
        $st->bindValue($idx++, ($page - 1) * $ps, \PDO::PARAM_INT);
        $st->execute();
        $items = $st->fetchAll();

        $cnt = $pdo->prepare("SELECT COUNT(*) FROM users $sqlWhere");
        $cnt->execute($params);
        $total = (int)$cnt->fetchColumn();

        return new JsonResponse(['items' => $items, 'total' => $total, 'page' => $page, 'page_size' => $ps]);
    }

    public static function create(Request $req): JsonResponse
    {
        $full = trim((string)$req->input('full_name'));
        if ($full === '') throw new HttpException(422, 'Validation Error', 'fullName is required');

        $id = Uuid::v4();
        $pdo = Database::pdo();
        $pdo->prepare('INSERT INTO users (id, phone, telegram_id, full_name, global_role) VALUES (?, ?, ?, ?, ?)')
            ->execute([
                $id,
                $req->input('phone'),
                $req->input('telegram_id'),
                $full,
                $req->input('global_role', 'participant'),
            ]);

        $st = $pdo->prepare('SELECT * FROM users WHERE id = ?');
        $st->execute([$id]);
        return new JsonResponse($st->fetch(), 201);
    }

    public static function get(Request $req): JsonResponse
    {
        $st = Database::pdo()->prepare('SELECT * FROM users WHERE id = ?');
        $st->execute([$req->params['userId']]);
        $row = $st->fetch();
        if (!$row) throw new HttpException(404, 'Not Found', 'User not found');
        return new JsonResponse($row);
    }

    public static function update(Request $req): JsonResponse
    {
        $id = $req->params['userId'];
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT * FROM users WHERE id = ?');
        $st->execute([$id]);
        if (!$st->fetch()) throw new HttpException(404, 'Not Found', 'User not found');

        $fields = [];
        $params = [];
        foreach (['full_name', 'phone', 'telegram_id', 'global_role', 'status'] as $f) {
            if ($req->input($f) !== null) { $fields[] = "$f = ?"; $params[] = $req->input($f); }
        }
        if ($fields) {
            $params[] = $id;
            $pdo->prepare('UPDATE users SET ' . implode(', ', $fields) . ' WHERE id = ?')->execute($params);
        }

        $st = $pdo->prepare('SELECT * FROM users WHERE id = ?');
        $st->execute([$id]);
        return new JsonResponse($st->fetch());
    }

    public static function delete(Request $req): JsonResponse
    {
        $st = Database::pdo()->prepare('DELETE FROM users WHERE id = ?');
        $st->execute([$req->params['userId']]);
        if ($st->rowCount() === 0) throw new HttpException(404, 'Not Found', 'User not found');
        return new JsonResponse(null, 204);
    }
}