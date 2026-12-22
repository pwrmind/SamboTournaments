<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Database;
use App\Http\HttpException;
use App\Http\JsonResponse;
use App\Http\Request;
use App\Services\ScoringEngine;

final class PublicController
{
    public static function tracker(Request $req): JsonResponse
    {
        $tid = $req->params['tournamentId'];
        $rid = $req->params['registrationId'];
        $pdo = Database::pdo();

        $st = $pdo->prepare('
            SELECT r.*, a.full_name AS athlete_name, c.title_placeholder
            FROM registrations r
            JOIN athletes a ON a.id = r.athlete_id
            LEFT JOIN categories c ON c.id = r.category_id
            WHERE r.id = ? AND r.tournament_id = ?
        ');
        // title_placeholder не существует — заменим запрос ниже
        $st = $pdo->prepare('
            SELECT r.*, a.full_name AS athlete_name
            FROM registrations r
            JOIN athletes a ON a.id = r.athlete_id
            WHERE r.id = ? AND r.tournament_id = ?
        ');
        $st->execute([$rid, $tid]);
        $reg = $st->fetch();
        if (!$reg) throw new HttpException(404, 'Not Found', 'Registration not found');

        $catSt = $pdo->prepare('SELECT * FROM categories WHERE id = ?');
        $catSt->execute([$reg['category_id']]);
        $cat = $catSt->fetch();

        $boutSt = $pdo->prepare("
            SELECT * FROM bouts
            WHERE tournament_id = ? AND (red_reg_id = ? OR blue_reg_id = ?)
              AND status IN ('scheduled','warming_up','on_deck','active')
            ORDER BY CASE status WHEN 'active' THEN 0 WHEN 'on_deck' THEN 1 WHEN 'warming_up' THEN 2 ELSE 3 END,
                     queue_order ASC
            LIMIT 1
        ");
        $boutSt->execute([$tid, $rid, $rid]);
        $bout = $boutSt->fetch();

        if (!$bout) {
            $lastSt = $pdo->prepare("SELECT * FROM bouts WHERE (red_reg_id = ? OR blue_reg_id = ?) AND status = 'finished' ORDER BY finished_at DESC LIMIT 1");
            $lastSt->execute([$rid, $rid]);
            $last = $lastSt->fetch() ?: null;
            return new JsonResponse([
                'registration_id' => $rid,
                'athlete_name' => $reg['athlete_name'],
                'category_title' => $cat ? CategoryController::titleFor($cat) : '',
                'mat_number' => $last['mat_number'] ?? null,
                'queue_offset' => 0,
                'status' => 'finished',
                'corner' => null,
                'opponent_name' => null,
                'bout_id' => $last['id'] ?? null,
                'updated_at' => gmdate('Y-m-d\TH:i:s\Z'),
            ]);
        }

        $corner = $bout['red_reg_id'] === $rid ? 'red' : 'blue';
        $oppId = $corner === 'red' ? $bout['blue_reg_id'] : $bout['red_reg_id'];
        $oppName = null;
        if ($oppId) {
            $stOpp = $pdo->prepare('SELECT a.full_name FROM registrations r JOIN athletes a ON a.id = r.athlete_id WHERE r.id = ?');
            $stOpp->execute([$oppId]);
            $oppName = $stOpp->fetchColumn() ?: null;
        }

        if ($bout['status'] === 'active') {
            $status = 'active';
            $offset = 0;
        } else {
            $cntSt = $pdo->prepare("
                SELECT COUNT(*) FROM bouts
                WHERE tournament_id = ? AND mat_number = ? AND status IN ('scheduled','warming_up','on_deck')
                  AND queue_order < ?
            ");
            $cntSt->execute([$tid, $bout['mat_number'], $bout['queue_order']]);
            $offset = (int)$cntSt->fetchColumn();
            $status = $offset === 0 ? 'on_deck' : ($offset <= 2 ? 'warming_up' : 'scheduled');
        }

        return new JsonResponse([
            'registration_id' => $rid,
            'athlete_name' => $reg['athlete_name'],
            'category_title' => $cat ? CategoryController::titleFor($cat) : '',
            'mat_number' => (int)$bout['mat_number'],
            'queue_offset' => $offset,
            'status' => $status,
            'corner' => $corner,
            'opponent_name' => $oppName,
            'bout_id' => $bout['id'],
            'updated_at' => gmdate('Y-m-d\TH:i:s\Z'),
        ]);
    }

    public static function liveMat(Request $req): JsonResponse
    {
        $tid = $req->params['tournamentId'];
        $mat = (int)$req->params['matNumber'];
        $pdo = Database::pdo();

        $st = $pdo->prepare("SELECT id FROM bouts WHERE tournament_id = ? AND mat_number = ? AND status = 'active' ORDER BY queue_order LIMIT 1");
        $st->execute([$tid, $mat]);
        $activeId = $st->fetchColumn();

        $live = $activeId ? ScoringEngine::liveState($pdo, $activeId) : null;
        if ($live) $live['bout'] = BoutController::enrichBouts($pdo, [$live['bout']])[0];

        $st = $pdo->prepare("SELECT * FROM bouts WHERE tournament_id = ? AND mat_number = ? AND status IN ('scheduled','warming_up','on_deck') ORDER BY queue_order, id LIMIT 5");
        $st->execute([$tid, $mat]);
        $queue = $st->fetchAll();

        $queue = BoutController::enrichBouts($pdo, $queue);
        return new JsonResponse(['current' => $live, 'queue' => $queue]);
    }

    public static function results(Request $req): JsonResponse
    {
        $tid = $req->params['tournamentId'];
        $pdo = Database::pdo();

        $catSt = $pdo->prepare('SELECT * FROM categories WHERE tournament_id = ? ORDER BY birth_year_min, weight_limit_kg');
        $catSt->execute([$tid]);
        $categories = $catSt->fetchAll();

        $podium = [];
        $standingSt = $pdo->prepare('
            SELECT cs.place, cs.registration_id, a.full_name AS athlete_name, c.name AS club_name
            FROM category_standings cs
            JOIN registrations r ON r.id = cs.registration_id
            JOIN athletes a ON a.id = r.athlete_id
            LEFT JOIN clubs c ON c.id = a.club_id
            WHERE cs.category_id = ? AND cs.place <= 3
            ORDER BY cs.place
        ');

        foreach ($categories as $cat) {
            $standingSt->execute([$cat['id']]);
            $podium[] = [
                'category_id' => $cat['id'],
                'title' => CategoryController::titleFor($cat),
                'places' => $standingSt->fetchAll(),
            ];
        }

        $clubSt = $pdo->prepare('
            SELECT c.id AS club_id, c.name AS club_name, SUM(cs.class_points) AS points
            FROM category_standings cs
            JOIN registrations r ON r.id = cs.registration_id
            JOIN athletes a ON a.id = r.athlete_id
            JOIN clubs c ON c.id = a.club_id
            JOIN categories cat ON cat.id = cs.category_id
            WHERE cat.tournament_id = ?
            GROUP BY c.id, c.name
            ORDER BY points DESC, c.name
        ');
        $clubSt->execute([$tid]);
        $clubs = [];
        foreach ($clubSt->fetchAll() as $i => $row) {
            $row['place'] = $i + 1;
            $clubs[] = $row;
        }

        return new JsonResponse(['podium' => $podium, 'club_standings' => $clubs]);
    }
}