<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Database;
use App\Http\HttpException;
use App\Http\JsonResponse;
use App\Http\Request;
use App\Services\BracketEngine;
use App\Services\ScoringEngine;
use App\Uuid;

final class BoutController
{
    public static function listByTournament(Request $req): JsonResponse
    {
        $pdo = Database::pdo();
        $tid = $req->params['tournamentId'];
        $where = ['tournament_id = ?'];
        $params = [$tid];

        if ($cat = $req->query('category_id')) { $where[] = 'category_id = ?'; $params[] = $cat; }
        if ($mat = $req->query('mat_number')) { $where[] = 'mat_number = ?'; $params[] = (int)$mat; }
        if ($status = $req->query('status')) { $where[] = 'status = ?'; $params[] = $status; }

        $st = $pdo->prepare('SELECT * FROM bouts WHERE ' . implode(' AND ', $where) . ' ORDER BY mat_number, queue_order, id');
        $st->execute($params);
        $items = self::enrichBouts($pdo, $st->fetchAll());
        return new JsonResponse(['items' => $items]);
    }

    public static function create(Request $req): JsonResponse
    {
        $tid = $req->params['tournamentId'];
        $catId = (string)$req->input('category_id');
        $red = (string)$req->input('red_reg_id');
        $blue = (string)$req->input('blue_reg_id');
        $mat = (int)$req->input('mat_number', 1);
        $queue = (int)$req->input('queue_order', 1);
        $round = (string)$req->input('round_name', '1/4');

        if ($catId === '' || $red === '' || $blue === '') {
            throw new HttpException(422, 'Validation Error', 'categoryId, redRegId and blueRegId are required');
        }
        if ($red === $blue) throw new HttpException(422, 'Validation Error', 'Red and blue participants must differ');

        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT tournament_id FROM categories WHERE id = ?');
        $st->execute([$catId]);
        $cat = $st->fetch();
        if (!$cat) throw new HttpException(422, 'Validation Error', 'Category not found');
        if ($cat['tournament_id'] !== $tid) throw new HttpException(422, 'Validation Error', 'Category belongs to another tournament');

        foreach ([$red, $blue] as $rid) {
            $st = $pdo->prepare('SELECT category_id, status FROM registrations WHERE id = ?');
            $st->execute([$rid]);
            $r = $st->fetch();
            if (!$r) throw new HttpException(422, 'Validation Error', "Registration {$rid} not found");
            if ($r['category_id'] !== $catId) throw new HttpException(422, 'Validation Error', 'Registration belongs to another category');
            if ($r['status'] !== 'weighed_in') throw new HttpException(422, 'Unprocessable', 'Participant is not weighed_in');
        }

        $st = $pdo->prepare('SELECT bout_duration_sec FROM categories WHERE id = ?');
        $st->execute([$catId]);
        $dur = (int)($st->fetchColumn() ?: 300);

        $id = Uuid::v4();
        $pdo->prepare('
            INSERT INTO bouts
                (id, tournament_id, category_id, mat_number, queue_order, round_name,
                 red_reg_id, blue_reg_id, status, remaining_seconds)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ')->execute([$id, $tid, $catId, $mat, $queue, $round, $red, $blue, 'scheduled', $dur]);

        $st = $pdo->prepare('SELECT * FROM bouts WHERE id = ?');
        $st->execute([$id]);
        return new JsonResponse($st->fetch(), 201);
    }

    public static function get(Request $req): JsonResponse
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT * FROM bouts WHERE id = ?');
        $st->execute([$req->params['boutId']]);
        $row = $st->fetch();
        if (!$row) throw new HttpException(404, 'Not Found', 'Bout not found');
        $row = self::enrichBouts($pdo, [$row])[0];
        return new JsonResponse($row);
    }

    public static function live(Request $req): JsonResponse
    {
        $pdo = Database::pdo();
        $live = ScoringEngine::liveState($pdo, $req->params['boutId']);
        $live['bout'] = self::enrichBouts($pdo, [$live['bout']])[0];
        return new JsonResponse($live);
    }

    /** @param array<int, array<string, mixed>> $bouts */
    public static function enrichBouts(\PDO $pdo, array $bouts): array
    {
        if (!$bouts) return $bouts;
        $ids = [];
        foreach ($bouts as $b) {
            if (!empty($b['red_reg_id'])) $ids[$b['red_reg_id']] = true;
            if (!empty($b['blue_reg_id'])) $ids[$b['blue_reg_id']] = true;
        }
        if (!$ids) return $bouts;

        $in = implode(',', array_fill(0, count($ids), '?'));
        $st = $pdo->prepare("
            SELECT r.id, a.full_name AS athlete_name, c.name AS club_name
            FROM registrations r
            JOIN athletes a ON a.id = r.athlete_id
            LEFT JOIN clubs c ON c.id = a.club_id
            WHERE r.id IN ($in)
        ");
        $st->execute(array_keys($ids));
        $map = [];
        foreach ($st as $row) $map[$row['id']] = $row;

        foreach ($bouts as &$b) {
            $redId = $b['red_reg_id'] ?? null;
            $blueId = $b['blue_reg_id'] ?? null;
            $r = $redId !== null ? ($map[$redId] ?? null) : null;
            $bl = $blueId !== null ? ($map[$blueId] ?? null) : null;
            $b['red_name'] = $r['athlete_name'] ?? null;
            $b['red_club'] = $r['club_name'] ?? null;
            $b['blue_name'] = $bl['athlete_name'] ?? null;
            $b['blue_club'] = $bl['club_name'] ?? null;
        }
        return $bouts;
    }

    public static function update(Request $req): JsonResponse
    {
        $id = $req->params['boutId'];
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT * FROM bouts WHERE id = ?');
        $st->execute([$id]);
        $bout = $st->fetch();
        if (!$bout) throw new HttpException(404, 'Not Found', 'Bout not found');
        if ($bout['status'] !== 'scheduled') throw new HttpException(409, 'Conflict', 'Only scheduled bout can be edited');

        $fields = [];
        $params = [];
        foreach (['mat_number','queue_order','round_name','red_reg_id','blue_reg_id'] as $f) {
            if ($req->input($f) !== null) { $fields[] = "$f = ?"; $params[] = $req->input($f); }
        }
        if ($fields) {
            $params[] = $id;
            $pdo->prepare('UPDATE bouts SET ' . implode(', ', $fields) . ' WHERE id = ?')->execute($params);
        }

        $st = $pdo->prepare('SELECT * FROM bouts WHERE id = ?');
        $st->execute([$id]);
        return new JsonResponse($st->fetch());
    }

    public static function delete(Request $req): JsonResponse
    {
        $id = $req->params['boutId'];
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT status FROM bouts WHERE id = ?');
        $st->execute([$id]);
        $row = $st->fetch();
        if (!$row) throw new HttpException(404, 'Not Found', 'Bout not found');
        if ($row['status'] !== 'scheduled') throw new HttpException(409, 'Conflict', 'Only scheduled bout can be deleted');

        $pdo->prepare('DELETE FROM bouts WHERE id = ?')->execute([$id]);
        return new JsonResponse(null, 204);
    }

    public static function transitionStatus(Request $req): JsonResponse
    {
        $id = $req->params['boutId'];
        $target = (string)$req->input('status');
        $pdo = Database::pdo();

        $st = $pdo->prepare('SELECT * FROM bouts WHERE id = ?');
        $st->execute([$id]);
        $b = $st->fetch();
        if (!$b) throw new HttpException(404, 'Not Found', 'Bout not found');

        $map = [
            'scheduled' => ['warming_up', 'on_deck', 'active', 'cancelled'],
            'warming_up' => ['on_deck', 'cancelled'],
            'on_deck' => ['active', 'cancelled'],
            'active' => ['paused', 'cancelled'],
            'paused' => ['active', 'cancelled'],
            'finished' => [],
            'cancelled' => [],
        ];
        if (!in_array($target, $map[$b['status']] ?? [], true)) {
            throw new HttpException(409, 'Conflict', "Transition {$b['status']} → {$target} is not allowed");
        }

        $fields = ['status = ?'];
        $params = [$target];

        if ($target === 'active') {
            if ((int)$b['remaining_seconds'] <= 0) {
                $stCat = $pdo->prepare('SELECT bout_duration_sec FROM categories WHERE id = ?');
                $stCat->execute([$b['category_id']]);
                $dur = (int)($stCat->fetchColumn() ?: 300);
                $fields[] = 'remaining_seconds = ?';
                $params[] = $dur;
            }
            if (!$b['started_at']) {
                $fields[] = 'started_at = ?';
                $params[] = gmdate('Y-m-d\TH:i:s\Z');
            }
        }

        $params[] = $id;
        $pdo->prepare('UPDATE bouts SET ' . implode(', ', $fields) . ' WHERE id = ?')->execute($params);

        return new JsonResponse(ScoringEngine::liveState($pdo, $id));
    }

    public static function timer(Request $req): JsonResponse
    {
        $id = $req->params['boutId'];
        $action = (string)$req->input('action');
        $pdo = Database::pdo();

        $st = $pdo->prepare('SELECT * FROM bouts WHERE id = ?');
        $st->execute([$id]);
        $b = $st->fetch();
        if (!$b) throw new HttpException(404, 'Not Found', 'Bout not found');

        if ($action === 'start') {
            $pdo->prepare('UPDATE bouts SET timer_started_at = ? WHERE id = ?')
                ->execute([gmdate('Y-m-d\TH:i:s\Z'), $id]);
        } elseif ($action === 'pause') {
            $remaining = (int)$b['remaining_seconds'];
            if ($b['timer_started_at']) {
                $elapsed = time() - strtotime($b['timer_started_at']);
                $remaining = max(0, $remaining - $elapsed);
            }
            $pdo->prepare('UPDATE bouts SET remaining_seconds = ?, timer_started_at = NULL WHERE id = ?')
                ->execute([$remaining, $id]);
        } elseif ($action !== 'sync') {
            throw new HttpException(422, 'Validation Error', 'Unknown timer action');
        }

        return new JsonResponse(ScoringEngine::liveState($pdo, $id));
    }

    public static function hold(Request $req): JsonResponse
    {
        $id = $req->params['boutId'];
        $action = (string)$req->input('action');
        $corner = (string)$req->input('corner');
        if (!in_array($corner, ['red', 'blue'], true)) throw new HttpException(422, 'Validation Error', 'corner must be red or blue');

        $pdo = Database::pdo();
        if ($action === 'start') {
            $pdo->prepare('UPDATE bouts SET hold_running = true, hold_corner = ?, hold_seconds = 0 WHERE id = ?')
                ->execute([$corner, $id]);
        } elseif ($action === 'stop') {
            $pdo->prepare('UPDATE bouts SET hold_running = false WHERE id = ?')->execute([$id]);
        } else {
            throw new HttpException(422, 'Validation Error', 'Unknown hold action');
        }
        return new JsonResponse(ScoringEngine::liveState($pdo, $id));
    }

    public static function submission(Request $req): JsonResponse
    {
        $id = $req->params['boutId'];
        $action = (string)$req->input('action');
        $corner = (string)$req->input('corner');
        if (!in_array($corner, ['red', 'blue'], true)) throw new HttpException(422, 'Validation Error', 'corner must be red or blue');

        $pdo = Database::pdo();
        if ($action === 'start') {
            $pdo->prepare('UPDATE bouts SET submission_seconds = 60, submission_corner = ? WHERE id = ?')
                ->execute([$corner, $id]);
        } elseif ($action === 'stop') {
            $pdo->prepare('UPDATE bouts SET submission_seconds = 0, submission_corner = NULL WHERE id = ?')
                ->execute([$id]);
        } else {
            throw new HttpException(422, 'Validation Error', 'Unknown submission action');
        }
        return new JsonResponse(ScoringEngine::liveState($pdo, $id));
    }

    public static function medical(Request $req): JsonResponse
    {
        $id = $req->params['boutId'];
        $action = (string)$req->input('action');
        $corner = (string)$req->input('corner');
        $seconds = (int)$req->input('seconds', 15);
        if (!in_array($corner, ['red', 'blue'], true)) throw new HttpException(422, 'Validation Error', 'corner must be red or blue');

        $pdo = Database::pdo();
        if ($action === 'deduct') {
            $col = $corner === 'red' ? 'medical_red_seconds' : 'medical_blue_seconds';
            $st = $pdo->prepare("SELECT $col FROM bouts WHERE id = ?");
            $st->execute([$id]);
            $cur = (int)$st->fetchColumn();
            $pdo->prepare("UPDATE bouts SET $col = ? WHERE id = ?")->execute([max(0, $cur - $seconds), $id]);
        } else {
            throw new HttpException(422, 'Validation Error', 'Unsupported medical action');
        }
        return new JsonResponse(ScoringEngine::liveState($pdo, $id));
    }

    public static function listEvents(Request $req): JsonResponse
    {
        $st = Database::pdo()->prepare('SELECT * FROM bout_events WHERE bout_id = ? AND is_reverted = false ORDER BY created_at ASC, id ASC');
        $st->execute([$req->params['boutId']]);
        return new JsonResponse(['items' => $st->fetchAll()]);
    }

    public static function createEvent(Request $req): JsonResponse
    {
        $id = $req->params['boutId'];
        $key = $req->header('Idempotency-Key') ?: $req->input('idempotency_key');
        $corner = (string)$req->input('corner');
        $type = (string)$req->input('event_type');
        $second = (int)$req->input('bout_second', 0);

        if (!$key) throw new HttpException(422, 'Validation Error', 'Idempotency-Key header is required');
        if (!in_array($corner, ['red', 'blue'], true)) throw new HttpException(422, 'Validation Error', 'Invalid corner');
        if ($type === '') throw new HttpException(422, 'Validation Error', 'eventType is required');

        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT id FROM bout_events WHERE idempotency_key = ?');
        $st->execute([$key]);
        if (!$st->fetch()) {
            $meta = $req->input('meta');
            $pdo->prepare('
                INSERT INTO bout_events
                    (id, bout_id, idempotency_key, corner, event_type, bout_second, points, meta, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ')->execute([
                Uuid::v4(), $id, $key, $corner, $type, $second,
                $req->input('points'),
                $meta !== null ? json_encode($meta, JSON_UNESCAPED_UNICODE) : null,
                \App\Auth::userId(),
            ]);

            ScoringEngine::recalculate($pdo, $id);
        }

        return new JsonResponse(ScoringEngine::liveState($pdo, $id), 201);
    }

    public static function revertEvent(Request $req): JsonResponse
    {
        $id = $req->params['boutId'];
        $eventId = $req->params['eventId'];
        $pdo = Database::pdo();

        $pdo->prepare('UPDATE bout_events SET is_reverted = true WHERE id = ? AND bout_id = ?')
            ->execute([$eventId, $id]);
        ScoringEngine::recalculate($pdo, $id);

        return new JsonResponse(ScoringEngine::liveState($pdo, $id));
    }

    public static function finish(Request $req): JsonResponse
    {
        $id = $req->params['boutId'];
        $winnerSide = (string)$req->input('winner_side');
        $method = (string)$req->input('win_method', 'points');
        if (!in_array($winnerSide, ['red', 'blue'], true)) {
            throw new HttpException(422, 'Validation Error', 'winnerSide must be red or blue');
        }

        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT * FROM bouts WHERE id = ?');
        $st->execute([$id]);
        $b = $st->fetch();
        if (!$b) throw new HttpException(404, 'Not Found', 'Bout not found');

        $winnerId = $winnerSide === 'red' ? $b['red_reg_id'] : $b['blue_reg_id'];
        if (!$winnerId) throw new HttpException(422, 'Unprocessable', 'Winner corner is empty');

        $cp = ScoringEngine::classPointsForFinish(
            (int)$b['red_score'],
            (int)$b['blue_score'],
            $winnerSide,
            $method
        );

        $duration = (int)($req->input('duration_sec') ?? max(1, 300 - (int)$b['remaining_seconds']));
        $now = gmdate('Y-m-d\TH:i:s\Z');

        $pdo->prepare('
            UPDATE bouts SET
                status = ?,
                winner_reg_id = ?,
                win_method = ?,
                class_pts_red = ?,
                class_pts_blue = ?,
                duration_sec = ?,
                finished_at = ?,
                timer_started_at = NULL,
                hold_running = false
            WHERE id = ?
        ')->execute([
            'finished', $winnerId, $method,
            $cp['red'], $cp['blue'],
            $duration, $now, $id,
        ]);

        BracketEngine::advanceOnFinish($pdo, $id);
        BracketEngine::refreshStandings($pdo, $b['category_id']);

        return new JsonResponse(ScoringEngine::liveState($pdo, $id));
    }

    public static function reorder(Request $req): JsonResponse
    {
        $id = $req->params['boutId'];
        $queue = (int)$req->input('queue_order');
        if ($queue < 1) throw new HttpException(422, 'Validation Error', 'queueOrder must be >= 1');

        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT tournament_id, mat_number FROM bouts WHERE id = ?');
        $st->execute([$id]);
        $b = $st->fetch();
        if (!$b) throw new HttpException(404, 'Not Found', 'Bout not found');

        $pdo->prepare('UPDATE bouts SET queue_order = ? WHERE id = ?')->execute([$queue, $id]);

        $st = $pdo->prepare('SELECT * FROM bouts WHERE tournament_id = ? AND mat_number = ? ORDER BY queue_order, id');
        $st->execute([$b['tournament_id'], $b['mat_number']]);
        return new JsonResponse(['items' => $st->fetchAll()]);
    }

    public static function matQueue(Request $req): JsonResponse
    {
        $tid = $req->params['tournamentId'];
        $mat = (int)$req->params['matNumber'];
        $pdo = Database::pdo();

        $st = $pdo->prepare("SELECT * FROM bouts WHERE tournament_id = ? AND mat_number = ? AND status = 'active' ORDER BY queue_order LIMIT 1");
        $st->execute([$tid, $mat]);
        $current = $st->fetch() ?: null;

        $st = $pdo->prepare("SELECT * FROM bouts WHERE tournament_id = ? AND mat_number = ? AND status IN ('scheduled','warming_up','on_deck') ORDER BY queue_order, id LIMIT 5");
        $st->execute([$tid, $mat]);
        $next = $st->fetchAll();

        $current = $current ? self::enrichBouts($pdo, [$current])[0] : null;
        $next = self::enrichBouts($pdo, $next);
        return new JsonResponse(['current' => $current, 'next' => $next]);
    }
}