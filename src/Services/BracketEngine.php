<?php
declare(strict_types=1);
namespace App\Services;

use App\Http\HttpException;
use App\Uuid;
use PDO;

final class BracketEngine
{
    public static function build(PDO $pdo, array $category): array
    {
        $catId = $category['id'];
        $pdo->beginTransaction();
        try {
            $cntSt = $pdo->prepare("SELECT COUNT(*) FROM bouts WHERE category_id = ? AND status = 'finished'");
            $cntSt->execute([$catId]);
            if ((int)$cntSt->fetchColumn() > 0) {
                throw new HttpException(409, 'Conflict', 'Cannot rebuild bracket: finished bouts exist');
            }

            $pdo->prepare('DELETE FROM bracket_nodes WHERE category_id = ?')->execute([$catId]);
            $pdo->prepare('DELETE FROM bouts WHERE category_id = ?')->execute([$catId]);

            $regSt = $pdo->prepare("
                SELECT id FROM registrations
                WHERE category_id = ? AND status = 'weighed_in'
                ORDER BY CASE WHEN draw_number IS NULL THEN 1 ELSE 0 END, draw_number, id
            ");
            $regSt->execute([$catId]);
            $regs = $regSt->fetchAll(PDO::FETCH_COLUMN);

            $n = count($regs);
            if ($n < 2) {
                throw new HttpException(422, 'Unprocessable', 'At least 2 weighed-in participants required');
            }

            $mat = (int)($category['assigned_mat'] ?: 1);
            $duration = (int)($category['bout_duration_sec'] ?: 300);
            $queue = self::maxQueue($pdo, $category['tournament_id'], $mat);

            if (in_array($category['system_type'], ['round_robin', 'round_robin_groups'], true)) {
                for ($i = 0; $i < $n; $i++) {
                    for ($j = $i + 1; $j < $n; $j++) {
                        self::insertBout($pdo, [
                            'id' => Uuid::v4(),
                            'tournament_id' => $category['tournament_id'],
                            'category_id' => $catId,
                            'mat_number' => $mat,
                            'queue_order' => ++$queue,
                            'round_name' => 'Круговая',
                            'red_reg_id' => $regs[$i],
                            'blue_reg_id' => $regs[$j],
                            'remaining_seconds' => $duration,
                        ]);
                    }
                }
                $pdo->commit();
                return ['nodes' => [], 'bouts' => self::fetchBouts($pdo, $catId)];
            }

            // Олимпийская сетка (single elimination) с заглушками BYE
            $size = 1;
            $rounds = 0;
            while ($size < $n) { $size *= 2; $rounds++; }

            $boutsByRound = [];
            for ($r = 0; $r < $rounds; $r++) {
                $matches = intdiv($size, 2 ** ($r + 1));
                $roundName = self::roundName($rounds, $r);
                for ($s = 0; $s < $matches; $s++) {
                    $red = null;
                    $blue = null;
                    if ($r === 0) {
                        $red = $regs[$s * 2] ?? null;
                        $blue = $regs[$s * 2 + 1] ?? null;
                    }
                    $bid = Uuid::v4();
                    self::insertBout($pdo, [
                        'id' => $bid,
                        'tournament_id' => $category['tournament_id'],
                        'category_id' => $catId,
                        'mat_number' => $mat,
                        'queue_order' => ++$queue,
                        'round_name' => $roundName,
                        'red_reg_id' => $red,
                        'blue_reg_id' => $blue,
                        'remaining_seconds' => $duration,
                    ]);
                    $boutsByRound[$r][$s] = $bid;
                }
            }

            for ($r = 0; $r < $rounds; $r++) {
                foreach ($boutsByRound[$r] as $s => $bid) {
                    $nextWinId = $boutsByRound[$r + 1][intdiv($s, 2)] ?? null;
                    $nextWinCorner = $s % 2 === 0 ? 'red' : 'blue';

                    $pdo->prepare('
                        INSERT INTO bracket_nodes
                            (id, category_id, bout_id, round_index, slot_index, next_win_bout_id, next_win_corner)
                        VALUES (?, ?, ?, ?, ?, ?, ?)
                    ')->execute([
                        Uuid::v4(), $catId, $bid, $r + 1, $s + 1,
                        $nextWinId, $nextWinId ? $nextWinCorner : null,
                    ]);
                }
            }

            $pdo->commit();
            return [
                'nodes' => self::fetchNodes($pdo, $catId),
                'bouts' => self::fetchBouts($pdo, $catId),
            ];
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    public static function swap(PDO $pdo, string $categoryId, string $boutId, string $corner, string $toRegId): array
    {
        $st = $pdo->prepare('SELECT * FROM bouts WHERE id = ? AND category_id = ?');
        $st->execute([$boutId, $categoryId]);
        $bout = $st->fetch();
        if (!$bout) throw new HttpException(404, 'Not Found', 'Bout not found');
        if ($bout['status'] !== 'scheduled') throw new HttpException(409, 'Conflict', 'Bout is not scheduled');

        $col = $corner === 'red' ? 'red_reg_id' : 'blue_reg_id';
        $pdo->prepare("UPDATE bouts SET $col = ? WHERE id = ?")->execute([$toRegId, $boutId]);

        return ['bouts' => self::fetchBouts($pdo, $categoryId)];
    }

    public static function advanceOnFinish(PDO $pdo, string $boutId): void
    {
        $st = $pdo->prepare('SELECT * FROM bracket_nodes WHERE bout_id = ?');
        $st->execute([$boutId]);
        $node = $st->fetch();
        if (!$node) return;

        $bSt = $pdo->prepare('SELECT * FROM bouts WHERE id = ?');
        $bSt->execute([$boutId]);
        $bout = $bSt->fetch();
        if (!$bout || !$bout['winner_reg_id']) return;

        $loser = $bout['winner_reg_id'] === $bout['red_reg_id']
            ? $bout['blue_reg_id']
            : $bout['red_reg_id'];

        if ($node['next_win_bout_id']) {
            $col = $node['next_win_corner'] === 'red' ? 'red_reg_id' : 'blue_reg_id';
            $pdo->prepare("UPDATE bouts SET $col = ? WHERE id = ?")
                ->execute([$bout['winner_reg_id'], $node['next_win_bout_id']]);
        }
        if ($node['next_lose_bout_id'] && $loser) {
            $col = $node['next_lose_corner'] === 'red' ? 'red_reg_id' : 'blue_reg_id';
            $pdo->prepare("UPDATE bouts SET $col = ? WHERE id = ?")
                ->execute([$loser, $node['next_lose_bout_id']]);
        }
    }

    public static function refreshStandings(PDO $pdo, string $categoryId): void
    {
        $st = $pdo->prepare("SELECT id FROM registrations WHERE category_id = ? AND status = 'weighed_in'");
        $st->execute([$categoryId]);
        $regs = $st->fetchAll(PDO::FETCH_COLUMN);

        $st = $pdo->prepare("SELECT * FROM bouts WHERE category_id = ? AND status = 'finished'");
        $st->execute([$categoryId]);
        $bouts = $st->fetchAll();

        $rows = [];
        foreach ($regs as $rid) {
            $rows[$rid] = [
                'registration_id' => $rid,
                'fights' => 0,
                'wins' => 0,
                'clean_wins' => 0,
                'win_time_total_sec' => 0,
                'class_points' => 0.0,
                'tech_diff' => 0,
            ];
        }

        foreach ($bouts as $b) {
            $r = $b['red_reg_id'];
            $bl = $b['blue_reg_id'];

            if (isset($rows[$r])) {
                $rows[$r]['fights']++;
                $rows[$r]['class_points'] += (float)$b['class_pts_red'];
                $rows[$r]['tech_diff'] += (int)$b['red_score'] - (int)$b['blue_score'];
            }
            if (isset($rows[$bl])) {
                $rows[$bl]['fights']++;
                $rows[$bl]['class_points'] += (float)$b['class_pts_blue'];
                $rows[$bl]['tech_diff'] += (int)$b['blue_score'] - (int)$b['red_score'];
            }

            if ($b['winner_reg_id'] === $r && isset($rows[$r])) {
                $rows[$r]['wins']++;
                if ((float)$b['class_pts_red'] === 4.0) {
                    $rows[$r]['clean_wins']++;
                    $rows[$r]['win_time_total_sec'] += (int)$b['duration_sec'];
                }
            } elseif ($b['winner_reg_id'] === $bl && isset($rows[$bl])) {
                $rows[$bl]['wins']++;
                if ((float)$b['class_pts_blue'] === 4.0) {
                    $rows[$bl]['clean_wins']++;
                    $rows[$bl]['win_time_total_sec'] += (int)$b['duration_sec'];
                }
            }
        }

        $list = array_values($rows);
        usort($list, function (array $a, array $b): int {
            if ($b['class_points'] != $a['class_points']) return $b['class_points'] <=> $a['class_points'];
            if ($b['wins'] != $a['wins']) return $b['wins'] <=> $a['wins'];
            if ($b['clean_wins'] != $a['clean_wins']) return $b['clean_wins'] <=> $a['clean_wins'];
            if ($a['win_time_total_sec'] != $b['win_time_total_sec']) return $a['win_time_total_sec'] <=> $b['win_time_total_sec'];
            return $b['tech_diff'] <=> $a['tech_diff'];
        });

        $pdo->prepare('DELETE FROM category_standings WHERE category_id = ?')->execute([$categoryId]);

        $ins = $pdo->prepare('
            INSERT INTO category_standings
                (category_id, registration_id, fights, wins, clean_wins,
                 win_time_total_sec, class_points, tech_diff, place)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ');
        foreach ($list as $i => $row) {
            $ins->execute([
                $categoryId,
                $row['registration_id'],
                $row['fights'],
                $row['wins'],
                $row['clean_wins'],
                $row['win_time_total_sec'],
                $row['class_points'],
                $row['tech_diff'],
                $i + 1,
            ]);
        }
    }

    private static function insertBout(PDO $pdo, array $b): void
    {
        $pdo->prepare('
            INSERT INTO bouts
                (id, tournament_id, category_id, mat_number, queue_order, round_name,
                 red_reg_id, blue_reg_id, status, remaining_seconds)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ')->execute([
            $b['id'], $b['tournament_id'], $b['category_id'], $b['mat_number'],
            $b['queue_order'], $b['round_name'], $b['red_reg_id'], $b['blue_reg_id'],
            'scheduled', $b['remaining_seconds'],
        ]);
    }

    private static function maxQueue(PDO $pdo, string $tournamentId, int $mat): int
    {
        $st = $pdo->prepare('SELECT COALESCE(MAX(queue_order), 0) FROM bouts WHERE tournament_id = ? AND mat_number = ?');
        $st->execute([$tournamentId, $mat]);
        return (int)$st->fetchColumn();
    }

    private static function roundName(int $rounds, int $r): string
    {
        $remaining = $rounds - $r;
        return match ($remaining) {
            1 => 'Финал',
            2 => '1/2',
            3 => '1/4',
            4 => '1/8',
            default => '1/' . (2 ** ($remaining - 1)),
        };
    }

    private static function fetchNodes(PDO $pdo, string $categoryId): array
    {
        $st = $pdo->prepare('SELECT * FROM bracket_nodes WHERE category_id = ? ORDER BY round_index, slot_index');
        $st->execute([$categoryId]);
        return $st->fetchAll();
    }

    private static function fetchBouts(PDO $pdo, string $categoryId): array
    {
        $st = $pdo->prepare('SELECT * FROM bouts WHERE category_id = ? ORDER BY round_name, queue_order, id');
        $st->execute([$categoryId]);
        return $st->fetchAll();
    }
}