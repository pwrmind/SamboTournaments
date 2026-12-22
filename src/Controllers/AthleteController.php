<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Auth;
use App\Database;
use App\Http\HttpException;
use App\Http\JsonResponse;
use App\Http\Request;
use App\Uuid;

final class AthleteController
{
    public static function list(Request $req): JsonResponse
    {
        $pdo = Database::pdo();
        $page = max(1, (int)$req->query('page', 1));
        $ps = min(200, max(1, (int)$req->query('page_size', 50)));
        $where = [];
        $params = [];

        if ($clubId = $req->query('club_id')) { $where[] = 'club_id = ?'; $params[] = $clubId; }
        if ($q = trim((string)$req->query('q', ''))) { $where[] = 'LOWER(full_name) LIKE ?'; $params[] = '%' . strtolower($q) . '%'; }

        $sqlWhere = $where ? 'WHERE ' . implode(' AND ', $where) : '';
        $st = $pdo->prepare("SELECT * FROM athletes $sqlWhere ORDER BY full_name LIMIT ? OFFSET ?");
        $idx = 1;
        foreach ($params as $p) $st->bindValue($idx++, $p);
        $st->bindValue($idx++, $ps, \PDO::PARAM_INT);
        $st->bindValue($idx++, ($page - 1) * $ps, \PDO::PARAM_INT);
        $st->execute();
        $items = $st->fetchAll();

        $cnt = $pdo->prepare("SELECT COUNT(*) FROM athletes $sqlWhere");
        $cnt->execute($params);
        $total = (int)$cnt->fetchColumn();

        return new JsonResponse(['items' => $items, 'total' => $total, 'page' => $page, 'page_size' => $ps]);
    }

    public static function create(Request $req): JsonResponse
    {
        $full = trim((string)$req->input('full_name'));
        $birth = (string)$req->input('birth_date');
        $gender = (string)$req->input('gender');
        if ($full === '' || $birth === '' || !in_array($gender, ['M', 'F'], true)) {
            throw new HttpException(422, 'Validation Error', 'fullName, birthDate and gender are required');
        }

        $owner = $req->input('owner_user_id') ?: Auth::userId();
        if (!$owner) throw new HttpException(422, 'Validation Error', 'ownerUserId is required');

        $id = Uuid::v4();
        Database::pdo()->prepare('
            INSERT INTO athletes (id, owner_user_id, club_id, full_name, birth_date, gender, sport_rank, photo_url, region_subject)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ')->execute([
            $id, $owner, $req->input('club_id'), $full, $birth, $gender,
            $req->input('sport_rank'), $req->input('photo_url'), $req->input('region_subject'),
        ]);

        $st = Database::pdo()->prepare('SELECT * FROM athletes WHERE id = ?');
        $st->execute([$id]);
        return new JsonResponse($st->fetch(), 201);
    }

    public static function get(Request $req): JsonResponse
    {
        $st = Database::pdo()->prepare('SELECT * FROM athletes WHERE id = ?');
        $st->execute([$req->params['athleteId']]);
        $row = $st->fetch();
        if (!$row) throw new HttpException(404, 'Not Found', 'Athlete not found');
        return new JsonResponse($row);
    }

    public static function update(Request $req): JsonResponse
    {
        $id = $req->params['athleteId'];
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT * FROM athletes WHERE id = ?');
        $st->execute([$id]);
        if (!$st->fetch()) throw new HttpException(404, 'Not Found', 'Athlete not found');

        $fields = [];
        $params = [];
        foreach (['club_id','full_name','birth_date','gender','sport_rank','photo_url','region_subject'] as $f) {
            if ($req->input($f) !== null) { $fields[] = "$f = ?"; $params[] = $req->input($f); }
        }
        if ($fields) {
            $params[] = $id;
            $pdo->prepare('UPDATE athletes SET ' . implode(', ', $fields) . ' WHERE id = ?')->execute($params);
        }

        $st = $pdo->prepare('SELECT * FROM athletes WHERE id = ?');
        $st->execute([$id]);
        return new JsonResponse($st->fetch());
    }

    public static function delete(Request $req): JsonResponse
    {
        $st = Database::pdo()->prepare('DELETE FROM athletes WHERE id = ?');
        $st->execute([$req->params['athleteId']]);
        if ($st->rowCount() === 0) throw new HttpException(404, 'Not Found', 'Athlete not found');
        return new JsonResponse(null, 204);
    }

    public static function qr(Request $req): JsonResponse
    {
        $st = Database::pdo()->prepare('SELECT id, qr_secret_token, full_name FROM athletes WHERE id = ?');
        $st->execute([$req->params['athleteId']]);
        $row = $st->fetch();
        if (!$row) throw new HttpException(404, 'Not Found', 'Athlete not found');

        $token = $row['qr_secret_token'];
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="240" height="240">'
             . '<rect width="240" height="240" fill="#fff"/>'
             . '<rect x="10" y="10" width="220" height="220" fill="none" stroke="#0f172a" stroke-width="4"/>'
             . '<text x="120" y="115" text-anchor="middle" font-size="12" fill="#0f172a">QR TOKEN</text>'
             . '<text x="120" y="135" text-anchor="middle" font-size="9" fill="#0f172a">' . htmlspecialchars(substr($token, 0, 18), ENT_QUOTES) . '</text>'
             . '</svg>';

        return new JsonResponse([
            'token' => $token,
            'svg_data_uri' => 'data:image/svg+xml;base64,' . base64_encode($svg),
        ]);
    }
}