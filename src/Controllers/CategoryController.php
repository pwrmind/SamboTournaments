<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Database;
use App\Http\HttpException;
use App\Http\JsonResponse;
use App\Http\Request;
use App\Services\BracketEngine;
use App\Uuid;

final class CategoryController
{
    public static function titleFor(array $c): string
    {
        $g = $c['gender'] === 'M' ? 'Юноши' : 'Девушки';
        $w = rtrim(rtrim((string)$c['weight_limit_kg'], '0'), '.');
        return "{$g} {$c['birth_year_min']}–{$c['birth_year_max']}, до {$w} кг";
    }

    private static function withTitle(array $c): array
    {
        $c['title'] = self::titleFor($c);
        return $c;
    }

    public static function listByTournament(Request $req): JsonResponse
    {
        $st = Database::pdo()->prepare('SELECT * FROM categories WHERE tournament_id = ? ORDER BY created_at');
        $st->execute([$req->params['tournamentId']]);
        $items = array_map([self::class, 'withTitle'], $st->fetchAll());
        return new JsonResponse(['items' => $items]);
    }

    public static function create(Request $req): JsonResponse
    {
        $tid = $req->params['tournamentId'];
        $gender = (string)$req->input('gender');
        $min = (int)$req->input('birth_year_min');
        $max = (int)$req->input('birth_year_max');
        $limit = (float)$req->input('weight_limit_kg');
        $system = (string)$req->input('system_type', 'olympic_repechage_finalists');

        if (!in_array($gender, ['M', 'F'], true) || $min <= 0 || $max <= 0 || $limit <= 0) {
            throw new HttpException(422, 'Validation Error', 'Invalid category fields');
        }

        $id = Uuid::v4();
        Database::pdo()->prepare('
            INSERT INTO categories
                (id, tournament_id, gender, birth_year_min, birth_year_max, weight_limit_kg,
                 system_type, assigned_mat, bout_duration_sec)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ')->execute([
            $id, $tid, $gender, $min, $max, $limit, $system,
            $req->input('assigned_mat'),
            $req->input('bout_duration_sec'),
        ]);

        $st = Database::pdo()->prepare('SELECT * FROM categories WHERE id = ?');
        $st->execute([$id]);
        return new JsonResponse(self::withTitle($st->fetch()), 201);
    }

    public static function get(Request $req): JsonResponse
    {
        $st = Database::pdo()->prepare('SELECT * FROM categories WHERE id = ?');
        $st->execute([$req->params['categoryId']]);
        $row = $st->fetch();
        if (!$row) throw new HttpException(404, 'Not Found', 'Category not found');
        return new JsonResponse(self::withTitle($row));
    }

    public static function update(Request $req): JsonResponse
    {
        $id = $req->params['categoryId'];
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT * FROM categories WHERE id = ?');
        $st->execute([$id]);
        if (!$st->fetch()) throw new HttpException(404, 'Not Found', 'Category not found');

        $fields = [];
        $params = [];
        foreach (['birth_year_min','birth_year_max','weight_limit_kg','system_type','assigned_mat','bout_duration_sec'] as $f) {
            if ($req->input($f) !== null) { $fields[] = "$f = ?"; $params[] = $req->input($f); }
        }
        if ($fields) {
            $params[] = $id;
            $pdo->prepare('UPDATE categories SET ' . implode(', ', $fields) . ' WHERE id = ?')->execute($params);
        }

        $st = $pdo->prepare('SELECT * FROM categories WHERE id = ?');
        $st->execute([$id]);
        return new JsonResponse(self::withTitle($st->fetch()));
    }

    public static function delete(Request $req): JsonResponse
    {
        $id = $req->params['categoryId'];
        $pdo = Database::pdo();

        $st = $pdo->prepare('SELECT COUNT(*) FROM registrations WHERE category_id = ?');
        $st->execute([$id]);
        if ((int)$st->fetchColumn() > 0) throw new HttpException(409, 'Conflict', 'Category has registrations');

        $st = $pdo->prepare('SELECT COUNT(*) FROM bouts WHERE category_id = ?');
        $st->execute([$id]);
        if ((int)$st->fetchColumn() > 0) throw new HttpException(409, 'Conflict', 'Category has bouts');

        $pdo->prepare('DELETE FROM categories WHERE id = ?')->execute([$id]);
        return new JsonResponse(null, 204);
    }

    public static function transitionStatus(Request $req): JsonResponse
    {
        $id = $req->params['categoryId'];
        $target = (string)$req->input('status');
        $pdo = Database::pdo();

        $st = $pdo->prepare('SELECT * FROM categories WHERE id = ?');
        $st->execute([$id]);
        $c = $st->fetch();
        if (!$c) throw new HttpException(404, 'Not Found', 'Category not found');

        $map = [
            'open' => ['weigh_in'],
            'weigh_in' => ['drawn'],
            'drawn' => ['active'],
            'active' => ['finished'],
            'finished' => [],
        ];
        if (!in_array($target, $map[$c['status']] ?? [], true)) {
            throw new HttpException(409, 'Conflict', "Transition {$c['status']} → {$target} is not allowed");
        }

        $pdo->prepare('UPDATE categories SET status = ? WHERE id = ?')->execute([$target, $id]);
        $st = $pdo->prepare('SELECT * FROM categories WHERE id = ?');
        $st->execute([$id]);
        return new JsonResponse(self::withTitle($st->fetch()));
    }

    public static function draw(Request $req): JsonResponse
    {
        $id = $req->params['categoryId'];
        $pdo = Database::pdo();

        $st = $pdo->prepare('SELECT * FROM categories WHERE id = ?');
        $st->execute([$id]);
        $c = $st->fetch();
        if (!$c) throw new HttpException(404, 'Not Found', 'Category not found');
        if ((int)$c['is_drawn'] === 1) throw new HttpException(409, 'Conflict', 'Category already drawn');

        $st = $pdo->prepare("SELECT id FROM registrations WHERE category_id = ? AND status = 'weighed_in' ORDER BY id");
        $st->execute([$id]);
        $regs = $st->fetchAll(\PDO::FETCH_COLUMN);
        if (count($regs) < 2) throw new HttpException(422, 'Unprocessable', 'At least 2 weighed-in participants required');

        $seed = $req->input('seed');
        if ($seed !== null && $seed !== '') {
            mt_srand(crc32((string)$seed));
        } else {
            mt_srand();
        }

        for ($i = count($regs) - 1; $i > 0; $i--) {
            $j = mt_rand(0, $i);
            [$regs[$i], $regs[$j]] = [$regs[$j], $regs[$i]];
        }

        $pdo->beginTransaction();
        try {
            $upd = $pdo->prepare('UPDATE registrations SET draw_number = ? WHERE id = ?');
            foreach ($regs as $idx => $rid) {
                $upd->execute([$idx + 1, $rid]);
            }
            $pdo->prepare("UPDATE categories SET is_drawn = true, status = 'drawn' WHERE id = ?")->execute([$id]);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        $st = $pdo->prepare('SELECT * FROM categories WHERE id = ?');
        $st->execute([$id]);
        return new JsonResponse(self::withTitle($st->fetch()));
    }

    public static function getBracket(Request $req): JsonResponse
    {
        $id = $req->params['categoryId'];
        $pdo = Database::pdo();

        $st = $pdo->prepare('SELECT * FROM bracket_nodes WHERE category_id = ? ORDER BY round_index, slot_index');
        $st->execute([$id]);
        $nodes = $st->fetchAll();

        $st = $pdo->prepare('SELECT * FROM bouts WHERE category_id = ? ORDER BY queue_order, id');
        $st->execute([$id]);
        $bouts = $st->fetchAll();

        $bouts = BoutController::enrichBouts($pdo, $bouts);
        return new JsonResponse(['nodes' => $nodes, 'bouts' => $bouts]);
    }

    public static function buildBracket(Request $req): JsonResponse
    {
        $id = $req->params['categoryId'];
        $pdo = Database::pdo();

        $st = $pdo->prepare('SELECT * FROM categories WHERE id = ?');
        $st->execute([$id]);
        $cat = $st->fetch();
        if (!$cat) throw new HttpException(404, 'Not Found', 'Category not found');

        $out = BracketEngine::build($pdo, $cat);
        return new JsonResponse($out);
    }

    public static function swapBracket(Request $req): JsonResponse
    {
        $id = $req->params['categoryId'];
        $boutId = (string)$req->input('bout_id');
        $corner = (string)$req->input('corner');
        $toReg = (string)$req->input('to_reg_id');
        if ($boutId === '' || !in_array($corner, ['red', 'blue'], true) || $toReg === '') {
            throw new HttpException(422, 'Validation Error', 'boutId, corner and toRegId are required');
        }
        return new JsonResponse(BracketEngine::swap(Database::pdo(), $id, $boutId, $corner, $toReg));
    }

    public static function standings(Request $req): JsonResponse
    {
        $id = $req->params['categoryId'];
        $pdo = Database::pdo();
        BracketEngine::refreshStandings($pdo, $id);

        $st = $pdo->prepare('
            SELECT cs.*, r.athlete_id, a.full_name AS athlete_name, c.name AS club_name
            FROM category_standings cs
            JOIN registrations r ON r.id = cs.registration_id
            JOIN athletes a ON a.id = r.athlete_id
            LEFT JOIN clubs c ON c.id = a.club_id
            WHERE cs.category_id = ?
            ORDER BY cs.place
        ');
        $st->execute([$id]);
        return new JsonResponse(['items' => $st->fetchAll()]);
    }
}