<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Database;
use App\Http\HttpException;
use App\Http\JsonResponse;
use App\Http\Request;
use App\Uuid;

final class ClubController
{
    public static function list(Request $req): JsonResponse
    {
        $pdo = Database::pdo();
        $page = max(1, (int)$req->query('page', 1));
        $ps = min(200, max(1, (int)$req->query('page_size', 50)));
        $where = [];
        $params = [];

        if ($q = trim((string)$req->query('q', ''))) {
            $where[] = '(LOWER(name) LIKE ? OR LOWER(city) LIKE ?)';
            $like = '%' . strtolower($q) . '%';
            $params[] = $like;
            $params[] = $like;
        }
        if ($city = trim((string)$req->query('city', ''))) {
            $where[] = 'LOWER(city) = ?';
            $params[] = strtolower($city);
        }

        $sqlWhere = $where ? 'WHERE ' . implode(' AND ', $where) : '';
        $st = $pdo->prepare("SELECT * FROM clubs $sqlWhere ORDER BY name LIMIT ? OFFSET ?");
        $idx = 1;
        foreach ($params as $p) $st->bindValue($idx++, $p);
        $st->bindValue($idx++, $ps, \PDO::PARAM_INT);
        $st->bindValue($idx++, ($page - 1) * $ps, \PDO::PARAM_INT);
        $st->execute();
        $items = $st->fetchAll();

        $cnt = $pdo->prepare("SELECT COUNT(*) FROM clubs $sqlWhere");
        $cnt->execute($params);
        $total = (int)$cnt->fetchColumn();

        return new JsonResponse(['items' => $items, 'total' => $total, 'page' => $page, 'page_size' => $ps]);
    }

    public static function create(Request $req): JsonResponse
    {
        $name = trim((string)$req->input('name'));
        $city = trim((string)$req->input('city'));
        if ($name === '' || $city === '') throw new HttpException(422, 'Validation Error', 'name and city are required');

        $id = Uuid::v4();
        Database::pdo()->prepare('INSERT INTO clubs (id, name, city, region_subject) VALUES (?, ?, ?, ?)')
            ->execute([$id, $name, $city, $req->input('region_subject')]);

        $st = Database::pdo()->prepare('SELECT * FROM clubs WHERE id = ?');
        $st->execute([$id]);
        return new JsonResponse($st->fetch(), 201);
    }

    public static function get(Request $req): JsonResponse
    {
        $st = Database::pdo()->prepare('SELECT * FROM clubs WHERE id = ?');
        $st->execute([$req->params['clubId']]);
        $row = $st->fetch();
        if (!$row) throw new HttpException(404, 'Not Found', 'Club not found');
        return new JsonResponse($row);
    }

    public static function update(Request $req): JsonResponse
    {
        $id = $req->params['clubId'];
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT * FROM clubs WHERE id = ?');
        $st->execute([$id]);
        if (!$st->fetch()) throw new HttpException(404, 'Not Found', 'Club not found');

        $fields = [];
        $params = [];
        foreach (['name', 'city', 'region_subject'] as $f) {
            if ($req->input($f) !== null) { $fields[] = "$f = ?"; $params[] = $req->input($f); }
        }
        if ($fields) {
            $params[] = $id;
            $pdo->prepare('UPDATE clubs SET ' . implode(', ', $fields) . ' WHERE id = ?')->execute($params);
        }

        $st = $pdo->prepare('SELECT * FROM clubs WHERE id = ?');
        $st->execute([$id]);
        return new JsonResponse($st->fetch());
    }

    public static function delete(Request $req): JsonResponse
    {
        $st = Database::pdo()->prepare('DELETE FROM clubs WHERE id = ?');
        $st->execute([$req->params['clubId']]);
        if ($st->rowCount() === 0) throw new HttpException(404, 'Not Found', 'Club not found');
        return new JsonResponse(null, 204);
    }
}