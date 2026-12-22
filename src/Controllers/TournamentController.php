<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Auth;
use App\Database;
use App\Http\HttpException;
use App\Http\JsonResponse;
use App\Http\Request;
use App\Uuid;

final class TournamentController
{
    public static function list(Request $req): JsonResponse
    {
        $pdo = Database::pdo();
        $page = max(1, (int)$req->query('page', 1));
        $ps = min(200, max(1, (int)$req->query('page_size', 50)));
        $where = [];
        $params = [];

        if ($status = $req->query('status')) { $where[] = 't.status = ?'; $params[] = $status; }
        if ($q = trim((string)$req->query('q', ''))) {
            $where[] = '(LOWER(t.title) LIKE ? OR LOWER(t.location) LIKE ?)';
            $like = '%' . strtolower($q) . '%';
            $params[] = $like; $params[] = $like;
        }

        $sqlWhere = $where ? 'WHERE ' . implode(' AND ', $where) : '';
        $st = $pdo->prepare("SELECT t.*,
                    (SELECT COUNT(*) FROM registrations r WHERE r.tournament_id = t.id) AS participants_count,
                    (SELECT COUNT(*) FROM categories c WHERE c.tournament_id = t.id) AS categories_count
                  FROM tournaments t $sqlWhere ORDER BY t.event_date DESC, t.created_at DESC LIMIT ? OFFSET ?");
        $idx = 1;
        foreach ($params as $p) $st->bindValue($idx++, $p);
        $st->bindValue($idx++, $ps, \PDO::PARAM_INT);
        $st->bindValue($idx++, ($page - 1) * $ps, \PDO::PARAM_INT);
        $st->execute();
        $items = $st->fetchAll();

        $cnt = $pdo->prepare("SELECT COUNT(*) FROM tournaments t $sqlWhere");
        $cnt->execute($params);
        $total = (int)$cnt->fetchColumn();

        return new JsonResponse(['items' => $items, 'total' => $total, 'page' => $page, 'page_size' => $ps]);
    }

    public static function create(Request $req): JsonResponse
    {
        $title = trim((string)$req->input('title'));
        $date = (string)$req->input('event_date');
        $location = trim((string)$req->input('location'));
        $mats = (int)$req->input('mats_count', 1);
        if ($title === '' || $date === '' || $location === '' || $mats < 1) {
            throw new HttpException(422, 'Validation Error', 'title, eventDate, location and matsCount are required');
        }

        $id = Uuid::v4();
        Database::pdo()->prepare('
            INSERT INTO tournaments
                (id, title, event_date, location, mats_count, default_bout_duration_sec,
                 superiority_diff, hold_points_cap, cover_url, pattern_seed, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ')->execute([
            $id, $title, $date, $location, $mats,
            (int)$req->input('default_bout_duration_sec', 300),
            (int)$req->input('superiority_diff', 12),
            (int)$req->input('hold_points_cap', 4),
            $req->input('cover_url'),
            $req->input('pattern_seed'),
            Auth::userId(),
        ]);

        $st = Database::pdo()->prepare('SELECT * FROM tournaments WHERE id = ?');
        $st->execute([$id]);
        return new JsonResponse($st->fetch(), 201);
    }

    public static function get(Request $req): JsonResponse
    {
        $st = Database::pdo()->prepare("
            SELECT t.*,
                   (SELECT COUNT(*) FROM registrations r WHERE r.tournament_id = t.id) AS participants_count,
                   (SELECT COUNT(*) FROM categories c WHERE c.tournament_id = t.id) AS categories_count
            FROM tournaments t WHERE t.id = ?
        ");
        $st->execute([$req->params['tournamentId']]);
        $row = $st->fetch();
        if (!$row) throw new HttpException(404, 'Not Found', 'Tournament not found');
        return new JsonResponse($row);
    }

    public static function update(Request $req): JsonResponse
    {
        $id = $req->params['tournamentId'];
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT * FROM tournaments WHERE id = ?');
        $st->execute([$id]);
        if (!$st->fetch()) throw new HttpException(404, 'Not Found', 'Tournament not found');

        $fields = [];
        $params = [];
        foreach ([
            'title','event_date','location','mats_count','default_bout_duration_sec',
            'superiority_diff','hold_points_cap','cover_url','pattern_seed'
        ] as $f) {
            if ($req->input($f) !== null) { $fields[] = "$f = ?"; $params[] = $req->input($f); }
        }
        if ($fields) {
            $params[] = $id;
            $pdo->prepare('UPDATE tournaments SET ' . implode(', ', $fields) . ' WHERE id = ?')->execute($params);
        }

        $st = $pdo->prepare('SELECT * FROM tournaments WHERE id = ?');
        $st->execute([$id]);
        return new JsonResponse($st->fetch());
    }

    public static function delete(Request $req): JsonResponse
    {
        $id = $req->params['tournamentId'];
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT status FROM tournaments WHERE id = ?');
        $st->execute([$id]);
        $row = $st->fetch();
        if (!$row) throw new HttpException(404, 'Not Found', 'Tournament not found');
        if ($row['status'] !== 'draft') throw new HttpException(409, 'Conflict', 'Only draft tournament can be deleted');

        $pdo->prepare('DELETE FROM tournaments WHERE id = ?')->execute([$id]);
        return new JsonResponse(null, 204);
    }

    public static function transitionStatus(Request $req): JsonResponse
    {
        $id = $req->params['tournamentId'];
        $target = (string)$req->input('status');
        $pdo = Database::pdo();

        $st = $pdo->prepare('SELECT * FROM tournaments WHERE id = ?');
        $st->execute([$id]);
        $t = $st->fetch();
        if (!$t) throw new HttpException(404, 'Not Found', 'Tournament not found');

        $map = [
            'draft' => ['registration_open'],
            'registration_open' => ['weigh_in', 'draft'],
            'weigh_in' => ['active', 'registration_open'],
            'active' => ['finished', 'weigh_in'],
            'finished' => ['active'],
        ];
        if (!in_array($target, $map[$t['status']] ?? [], true)) {
            throw new HttpException(409, 'Conflict', "Transition {$t['status']} → {$target} is not allowed");
        }

        if ($target === 'active') {
            $cnt = $pdo->prepare("SELECT COUNT(*) FROM registrations WHERE tournament_id = ? AND status = 'weighed_in'");
            $cnt->execute([$id]);
            if ((int)$cnt->fetchColumn() === 0) {
                throw new HttpException(409, 'Conflict', 'No weighed-in participants to start tournament');
            }
        }

        $pdo->prepare('UPDATE tournaments SET status = ? WHERE id = ?')->execute([$target, $id]);

        if ($target === 'active') {
            $pdo->prepare("UPDATE categories SET status = 'active' WHERE tournament_id = ? AND status IN ('open','weigh_in')")->execute([$id]);
        }
        if ($target === 'finished') {
            $pdo->prepare("UPDATE categories SET status = 'finished' WHERE tournament_id = ?")->execute([$id]);
        }

        $st = $pdo->prepare('SELECT * FROM tournaments WHERE id = ?');
        $st->execute([$id]);
        return new JsonResponse($st->fetch());
    }

    public static function uploadCover(Request $req): JsonResponse
    {
        $id = $req->params['tournamentId'];
        if (empty($_FILES['file']) || !is_uploaded_file($_FILES['file']['tmp_name'])) {
            throw new HttpException(422, 'Validation Error', 'file is required');
        }
        $file = $_FILES['file'];
        if ($file['size'] > 8 * 1024 * 1024) throw new HttpException(413, 'Payload Too Large', 'File too large');

        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        $allowed = ['jpg','jpeg','png','webp','svg'];
        if (!in_array($ext, $allowed, true)) throw new HttpException(422, 'Validation Error', 'Unsupported image format');

        $dir = __DIR__ . '/../../public/uploads/covers';
        if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
            throw new HttpException(500, 'Internal Server Error', 'Cannot create upload dir');
        }
        $name = Uuid::v4() . '.' . $ext;
        $dest = $dir . '/' . $name;
        if (!move_uploaded_file($file['tmp_name'], $dest)) {
            throw new HttpException(500, 'Internal Server Error', 'Upload failed');
        }

        $url = '/uploads/covers/' . $name;
        Database::pdo()->prepare('UPDATE tournaments SET cover_url = ? WHERE id = ?')->execute([$url, $id]);
        return new JsonResponse(['cover_url' => $url]);
    }

    public static function listStaffPins(Request $req): JsonResponse
    {
        $st = Database::pdo()->prepare('SELECT * FROM tournament_staff_pins WHERE tournament_id = ? ORDER BY created_at DESC');
        $st->execute([$req->params['tournamentId']]);
        return new JsonResponse(['items' => $st->fetchAll()]);
    }

    public static function generateStaffPin(Request $req): JsonResponse
    {
        $tid = $req->params['tournamentId'];
        $role = (string)$req->input('role');
        if (!in_array($role, ['weigh_in','mat_secretary','announcer','admin'], true)) {
            throw new HttpException(422, 'Validation Error', 'Invalid role');
        }
        $mat = $req->input('mat_number');
        if ($role === 'mat_secretary' && $mat === null) {
            throw new HttpException(422, 'Validation Error', 'matNumber is required for mat_secretary');
        }

        $pin = $req->input('pin_code') ?: str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $id = Uuid::v4();
        try {
            Database::pdo()->prepare('
                INSERT INTO tournament_staff_pins (id, tournament_id, role, mat_number, pin_code)
                VALUES (?, ?, ?, ?, ?)
            ')->execute([$id, $tid, $role, $role === 'mat_secretary' ? (int)$mat : null, $pin]);
        } catch (\PDOException $e) {
            throw new HttpException(409, 'Conflict', 'PIN already exists for this tournament');
        }

        $st = Database::pdo()->prepare('SELECT * FROM tournament_staff_pins WHERE id = ?');
        $st->execute([$id]);
        return new JsonResponse($st->fetch(), 201);
    }

    public static function revokeStaffPin(Request $req): JsonResponse
    {
        Database::pdo()->prepare('DELETE FROM tournament_staff_pins WHERE id = ? AND tournament_id = ?')
            ->execute([$req->params['pinId'], $req->params['tournamentId']]);
        return new JsonResponse(null, 204);
    }

    public static function search(Request $req): JsonResponse
    {
        $tid = $req->params['tournamentId'];
        $q = trim((string)$req->query('q', ''));
        if ($q === '') return new JsonResponse(['registrations' => [], 'clubs' => []]);

        $like = '%' . strtolower($q) . '%';
        $pdo = Database::pdo();

        $st = $pdo->prepare('
            SELECT r.*
            FROM registrations r
            JOIN athletes a ON a.id = r.athlete_id
            LEFT JOIN clubs c ON c.id = a.club_id
            WHERE r.tournament_id = ? AND (LOWER(a.full_name) LIKE ? OR LOWER(COALESCE(c.name, \'\')) LIKE ?)
            ORDER BY a.full_name
            LIMIT 100
        ');
        $st->execute([$tid, $like, $like]);
        $regs = $st->fetchAll();

        $st2 = $pdo->prepare('
            SELECT DISTINCT c.*
            FROM clubs c
            JOIN athletes a ON a.club_id = c.id
            JOIN registrations r ON r.athlete_id = a.id
            WHERE r.tournament_id = ? AND LOWER(c.name) LIKE ?
            ORDER BY c.name
            LIMIT 50
        ');
        $st2->execute([$tid, $like]);

        return new JsonResponse(['registrations' => $regs, 'clubs' => $st2->fetchAll()]);
    }

    public static function export(Request $req): JsonResponse
    {
        $fmt = (string)$req->query('fmt', '');
        if (!in_array($fmt, ['pdf', 'xlsx'], true)) {
            throw new HttpException(422, 'Validation Error', 'fmt must be pdf or xlsx');
        }
        throw new HttpException(501, 'Not Implemented', 'Export is a stub; integrate dompdf / PhpSpreadsheet');
    }
}