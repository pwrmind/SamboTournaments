<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Auth;
use App\Database;
use App\Http\HttpException;
use App\Http\JsonResponse;
use App\Http\Request;
use App\Uuid;

final class RegistrationController
{
    public static function listByTournament(Request $req): JsonResponse
    {
        $pdo = Database::pdo();
        $tid = $req->params['tournamentId'];
        $where = ['tournament_id = ?'];
        $params = [$tid];

        if ($cat = $req->query('category_id')) { $where[] = 'category_id = ?'; $params[] = $cat; }
        if ($status = $req->query('status')) { $where[] = 'status = ?'; $params[] = $status; }

        $sql = "SELECT r.*, a.full_name AS athlete_name, a.birth_date, a.gender, c.name AS club_name
                FROM registrations r
                JOIN athletes a ON a.id = r.athlete_id
                LEFT JOIN clubs c ON c.id = a.club_id
                WHERE " . implode(' AND ', array_map(static fn ($w) => 'r.' . $w, $where)) . ' ORDER BY r.created_at DESC';
        $st = $pdo->prepare($sql);
        $st->execute($params);
        $items = $st->fetchAll();

        return new JsonResponse(['items' => $items, 'total' => count($items), 'page' => 1, 'page_size' => count($items)]);
    }

    public static function create(Request $req): JsonResponse
    {
        $tid = $req->params['tournamentId'];
        $athleteId = (string)$req->input('athlete_id');
        $categoryId = (string)$req->input('category_id');
        if ($athleteId === '' || $categoryId === '') {
            throw new HttpException(422, 'Validation Error', 'athleteId and categoryId are required');
        }

        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT tournament_id FROM categories WHERE id = ?');
        $st->execute([$categoryId]);
        $cat = $st->fetch();
        if (!$cat) throw new HttpException(422, 'Validation Error', 'Category not found');
        if ($cat['tournament_id'] !== $tid) throw new HttpException(422, 'Validation Error', 'Category belongs to another tournament');

        $st = $pdo->prepare('SELECT id FROM athletes WHERE id = ?');
        $st->execute([$athleteId]);
        if (!$st->fetch()) throw new HttpException(422, 'Validation Error', 'Athlete not found');

        $st = $pdo->prepare('SELECT id FROM registrations WHERE tournament_id = ? AND athlete_id = ? AND category_id = ?');
        $st->execute([$tid, $athleteId, $categoryId]);
        if ($st->fetch()) throw new HttpException(409, 'Conflict', 'Registration already exists');

        $role = Auth::claims()['role'] ?? 'participant';
        $status = in_array($role, ['admin', 'weigh_in'], true) ? 'registered' : 'pending';

        $id = Uuid::v4();
        $pdo->prepare('
            INSERT INTO registrations (id, tournament_id, athlete_id, category_id, status, region_subject)
            VALUES (?, ?, ?, ?, ?, ?)
        ')->execute([$id, $tid, $athleteId, $categoryId, $status, $req->input('region_subject')]);

        $st = $pdo->prepare('SELECT * FROM registrations WHERE id = ?');
        $st->execute([$id]);
        return new JsonResponse($st->fetch(), 201);
    }

    public static function get(Request $req): JsonResponse
    {
        $st = Database::pdo()->prepare("
            SELECT r.*, a.full_name AS athlete_name, a.birth_date, a.gender, c.name AS club_name
            FROM registrations r
            JOIN athletes a ON a.id = r.athlete_id
            LEFT JOIN clubs c ON c.id = a.club_id
            WHERE r.id = ?
        ");
        $st->execute([$req->params['registrationId']]);
        $row = $st->fetch();
        if (!$row) throw new HttpException(404, 'Not Found', 'Registration not found');
        return new JsonResponse($row);
    }

    public static function update(Request $req): JsonResponse
    {
        $id = $req->params['registrationId'];
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT * FROM registrations WHERE id = ?');
        $st->execute([$id]);
        if (!$st->fetch()) throw new HttpException(404, 'Not Found', 'Registration not found');

        $fields = [];
        $params = [];
        foreach (['category_id','exact_weight_kg','medical_clearance','insurance_valid','antidoping_cert_number','region_subject'] as $f) {
            if ($req->input($f) !== null) { $fields[] = "$f = ?"; $params[] = $req->input($f); }
        }
        if ($fields) {
            $params[] = $id;
            $pdo->prepare('UPDATE registrations SET ' . implode(', ', $fields) . ' WHERE id = ?')->execute($params);
        }

        $st = $pdo->prepare('SELECT * FROM registrations WHERE id = ?');
        $st->execute([$id]);
        return new JsonResponse($st->fetch());
    }

    public static function delete(Request $req): JsonResponse
    {
        $id = $req->params['registrationId'];
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT status FROM registrations WHERE id = ?');
        $st->execute([$id]);
        $row = $st->fetch();
        if (!$row) throw new HttpException(404, 'Not Found', 'Registration not found');
        if (!in_array($row['status'], ['pending', 'registered'], true)) {
            throw new HttpException(409, 'Conflict', 'Cannot delete registration in current status');
        }
        $pdo->prepare('DELETE FROM registrations WHERE id = ?')->execute([$id]);
        return new JsonResponse(null, 204);
    }

    public static function transitionStatus(Request $req): JsonResponse
    {
        $id = $req->params['registrationId'];
        $target = (string)$req->input('status');
        $pdo = Database::pdo();

        $st = $pdo->prepare('SELECT * FROM registrations WHERE id = ?');
        $st->execute([$id]);
        $reg = $st->fetch();
        if (!$reg) throw new HttpException(404, 'Not Found', 'Registration not found');

        $map = [
            'pending' => ['registered', 'rejected'],
            'registered' => ['disqualified', 'no_show'],
            'weighed_in' => ['disqualified', 'no_show'],
            'rejected' => [],
            'disqualified' => [],
            'no_show' => [],
        ];
        if (!in_array($target, $map[$reg['status']] ?? [], true)) {
            throw new HttpException(409, 'Conflict', "Transition {$reg['status']} → {$target} is not allowed");
        }

        $pdo->prepare('UPDATE registrations SET status = ? WHERE id = ?')->execute([$target, $id]);
        $st = $pdo->prepare('SELECT * FROM registrations WHERE id = ?');
        $st->execute([$id]);
        return new JsonResponse($st->fetch());
    }

    public static function weighIn(Request $req): JsonResponse
    {
        $id = $req->params['registrationId'];
        $weight = $req->input('exact_weight_kg');
        if ($weight === null || (float)$weight <= 0) {
            throw new HttpException(422, 'Validation Error', 'exactWeightKg is required');
        }

        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT * FROM registrations WHERE id = ?');
        $st->execute([$id]);
        $reg = $st->fetch();
        if (!$reg) throw new HttpException(404, 'Not Found', 'Registration not found');

        $st = $pdo->prepare('SELECT * FROM categories WHERE id = ?');
        $st->execute([$reg['category_id']]);
        $cat = $st->fetch();
        if (!$cat) throw new HttpException(404, 'Not Found', 'Category not found');

        $limit = (float)$cat['weight_limit_kg'];
        if ((float)$weight > $limit) {
            throw new HttpException(422, 'Unprocessable', "Weight {$weight} exceeds category limit {$limit}");
        }

        $now = gmdate('Y-m-d\TH:i:s\Z');
        $pdo->prepare('
            UPDATE registrations SET
                exact_weight_kg = ?,
                weighed_in_at = ?,
                weighed_in_by = ?,
                medical_clearance = ?,
                insurance_valid = ?,
                antidoping_cert_number = ?,
                status = ?
            WHERE id = ?
        ')->execute([
            (float)$weight,
            $now,
            Auth::userId(),
            $req->input('medical_clearance', true) ? 1 : 0,
            $req->input('insurance_valid', true) ? 1 : 0,
            $req->input('antidoping_cert_number'),
            'weighed_in',
            $id,
        ]);

        $st = $pdo->prepare('SELECT * FROM registrations WHERE id = ?');
        $st->execute([$id]);
        return new JsonResponse($st->fetch());
    }

    public static function moveCategory(Request $req): JsonResponse
    {
        $id = $req->params['registrationId'];
        $newCatId = (string)$req->input('category_id');
        if ($newCatId === '') throw new HttpException(422, 'Validation Error', 'categoryId is required');

        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT * FROM registrations WHERE id = ?');
        $st->execute([$id]);
        $reg = $st->fetch();
        if (!$reg) throw new HttpException(404, 'Not Found', 'Registration not found');

        $st = $pdo->prepare('SELECT * FROM categories WHERE id = ?');
        $st->execute([$newCatId]);
        $cat = $st->fetch();
        if (!$cat) throw new HttpException(404, 'Not Found', 'Category not found');
        if ($cat['tournament_id'] !== $reg['tournament_id']) {
            throw new HttpException(422, 'Validation Error', 'Category belongs to another tournament');
        }
        if ($reg['exact_weight_kg'] !== null && (float)$reg['exact_weight_kg'] > (float)$cat['weight_limit_kg']) {
            throw new HttpException(422, 'Unprocessable', 'Weight exceeds new category limit');
        }

        $pdo->prepare('UPDATE registrations SET category_id = ? WHERE id = ?')->execute([$newCatId, $id]);
        $st = $pdo->prepare('SELECT * FROM registrations WHERE id = ?');
        $st->execute([$id]);
        return new JsonResponse($st->fetch());
    }
}