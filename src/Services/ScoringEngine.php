<?php
declare(strict_types=1);
namespace App\Services;

use App\Database;
use PDO;

final class ScoringEngine
{
    public static function recalculate(PDO $pdo, string $boutId): array
    {
        $st = $pdo->prepare('SELECT corner, event_type FROM bout_events WHERE bout_id = ? AND is_reverted = false ORDER BY created_at ASC, id ASC');
        $st->execute([$boutId]);

        $stats = [
            'red'  => ['score' => 0, 'hold_sum' => 0, 'warn' => 0, 'act' => 0, 'rem' => 0],
            'blue' => ['score' => 0, 'hold_sum' => 0, 'warn' => 0, 'act' => 0, 'rem' => 0],
        ];

        foreach ($st as $ev) {
            $c = $ev['corner'] === 'red' ? 'red' : 'blue';
            switch ($ev['event_type']) {
                case 'score_1': $stats[$c]['score'] += 1; break;
                case 'score_2': $stats[$c]['score'] += 2; break;
                case 'score_4': $stats[$c]['score'] += 4; break;
                case 'hold_10': $stats[$c]['hold_sum'] += 2; break;
                case 'hold_20': $stats[$c]['hold_sum'] += 4; break;
                case 'activity': $stats[$c]['act']++; break;
                case 'remark': $stats[$c]['rem']++; break;
                case 'warning': $stats[$c]['warn']++; break;
            }
        }

        $rHold = min(4, $stats['red']['hold_sum']);
        $bHold = min(4, $stats['blue']['hold_sum']);

        $rScore = $stats['red']['score'] + $rHold;
        $bScore = $stats['blue']['score'] + $bHold;

        if ($stats['red']['warn'] === 2) $bScore += 1;
        elseif ($stats['red']['warn'] === 3) $bScore += 2;

        if ($stats['blue']['warn'] === 2) $rScore += 1;
        elseif ($stats['blue']['warn'] === 3) $rScore += 2;

        $upd = $pdo->prepare('
            UPDATE bouts SET
                red_score = ?, blue_score = ?,
                red_warnings = ?, blue_warnings = ?,
                red_activity = ?, blue_activity = ?,
                red_remarks = ?, blue_remarks = ?,
                red_hold_points = ?, blue_hold_points = ?,
                updated_at = ?
            WHERE id = ?
        ');
        $upd->execute([
            $rScore, $bScore,
            $stats['red']['warn'], $stats['blue']['warn'],
            $stats['red']['act'], $stats['blue']['act'],
            $stats['red']['rem'], $stats['blue']['rem'],
            $rHold, $bHold,
            gmdate('Y-m-d\TH:i:s\Z'),
            $boutId,
        ]);

        return [
            'red_score' => $rScore,
            'blue_score' => $bScore,
            'red_warnings' => $stats['red']['warn'],
            'blue_warnings' => $stats['blue']['warn'],
            'red_activity' => $stats['red']['act'],
            'blue_activity' => $stats['blue']['act'],
            'red_remarks' => $stats['red']['rem'],
            'blue_remarks' => $stats['blue']['rem'],
            'red_hold_points' => $rHold,
            'blue_hold_points' => $bHold,
        ];
    }

    public static function verdict(int $red, int $blue): array
    {
        $diff = abs($red - $blue);
        $side = $red >= $blue ? 'Красного' : 'Синего';

        if ($diff === 0) {
            return ['code' => 'draw', 'text' => 'Равенство — тай-брейк по активности'];
        }
        if ($diff >= 12) {
            return ['code' => 'superiority', 'text' => "Победа {$side} — Явное преимущество 12+ (4:0)"];
        }
        if ($diff >= 8) {
            return ['code' => 'advantage', 'text' => "Победа {$side} — Преимущество 8–11"];
        }
        return ['code' => 'points', 'text' => "Победа {$side} — Разница {$diff} баллов (1–7)"];
    }

    public static function classPoints(int $red, int $blue, ?string $winnerSide = null): array
    {
        if ($red === $blue && $winnerSide === null) {
            return ['red' => 0, 'blue' => 0];
        }
        $side = $winnerSide ?? ($red > $blue ? 'red' : 'blue');
        $w = $side === 'red' ? $red : $blue;
        $l = $side === 'red' ? $blue : $red;
        $diff = $w - $l;

        if ($diff >= 12) { $cw = 4.0; $cl = 0.0; }
        elseif ($diff >= 8) { $cw = 3.5; $cl = $l > 0 ? 0.5 : 0.0; }
        else { $cw = 3.0; $cl = $l > 0 ? 1.0 : 0.0; }

        return $side === 'red'
            ? ['red' => $cw, 'blue' => $cl]
            : ['red' => $cl, 'blue' => $cw];
    }

    public static function classPointsForFinish(int $red, int $blue, string $winnerSide, string $method): array
    {
        $w = $winnerSide === 'red' ? $red : $blue;
        $l = $winnerSide === 'red' ? $blue : $red;
        $diff = $w - $l;

        $early = in_array($method, [
            'submission', 'throw', 'knockout', 'choke',
            'disqualification', 'walkover', 'superiority',
        ], true);

        if ($early || $diff >= 12) { $cw = 4.0; $cl = 0.0; }
        elseif ($diff >= 8) { $cw = 3.5; $cl = $l > 0 ? 0.5 : 0.0; }
        else { $cw = 3.0; $cl = $l > 0 ? 1.0 : 0.0; }

        return $winnerSide === 'red'
            ? ['red' => $cw, 'blue' => $cl]
            : ['red' => $cl, 'blue' => $cw];
    }

    public static function liveState(PDO $pdo, string $boutId): array
    {
        $st = $pdo->prepare('SELECT * FROM bouts WHERE id = ?');
        $st->execute([$boutId]);
        $bout = $st->fetch();
        if (!$bout) {
            throw new \App\Http\HttpException(404, 'Not Found', 'Bout not found');
        }

        $evSt = $pdo->prepare('SELECT * FROM bout_events WHERE bout_id = ? AND is_reverted = false ORDER BY created_at ASC, id ASC');
        $evSt->execute([$boutId]);
        $events = $evSt->fetchAll();

        $red = (int)$bout['red_score'];
        $blue = (int)$bout['blue_score'];

        return [
            'bout' => $bout,
            'active_events' => $events,
            'verdict' => self::verdict($red, $blue),
            'class_points' => self::classPoints($red, $blue),
        ];
    }
}