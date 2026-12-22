<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Auth;
use App\Database;
use App\Http\HttpException;
use App\Http\JsonResponse;
use App\Http\Request;
use App\Uuid;

final class AuthController
{
    public static function sendOtp(Request $req): JsonResponse
    {
        $target = trim((string)$req->input('phone_or_telegram'));
        if ($target === '') throw new HttpException(422, 'Validation Error', 'phoneOrTelegram is required');

        $code = str_pad((string)random_int(0, 9999), 4, '0', STR_PAD_LEFT);
        $expires = gmdate('Y-m-d\TH:i:s\Z', time() + 300);

        Database::pdo()->prepare('INSERT INTO otp_codes (phone_or_telegram, code, expires_at) VALUES (?, ?, ?)')
            ->execute([$target, $code, $expires]);

        error_log("[OTP] $target => $code"); // TODO: SMS/Telegram

        return new JsonResponse(['sent' => true, 'channel' => (str_starts_with($target, '+') || ctype_digit($target)) ? 'sms' : 'telegram']);
    }

    public static function verifyOtp(Request $req): JsonResponse
    {
        $target = trim((string)$req->input('phone_or_telegram'));
        $code = trim((string)$req->input('code'));
        $pdo = Database::pdo();
        $now = gmdate('Y-m-d\TH:i:s\Z');

        $st = $pdo->prepare('SELECT * FROM otp_codes WHERE phone_or_telegram = ? AND code = ? AND used_at IS NULL AND expires_at > ? ORDER BY id DESC LIMIT 1');
        $st->execute([$target, $code, $now]);
        $otp = $st->fetch();
        if (!$otp) throw new HttpException(401, 'Unauthorized', 'Invalid or expired code');

        $pdo->prepare('UPDATE otp_codes SET used_at = ? WHERE id = ?')->execute([$now, $otp['id']]);

        $st = $pdo->prepare('SELECT * FROM users WHERE phone = ? OR CAST(telegram_id AS TEXT) = ? LIMIT 1');
        $st->execute([$target, $target]);
        $user = $st->fetch();

        if (!$user) {
            $id = Uuid::v4();
            $phone = (str_starts_with($target, '+') || ctype_digit($target)) ? $target : null;
            $tg = ctype_digit($target) ? (int)$target : null;
            $pdo->prepare('INSERT INTO users (id, phone, telegram_id, full_name, global_role) VALUES (?, ?, ?, ?, ?)')
                ->execute([$id, $phone, $tg, 'User ' . substr($target, -4), 'participant']);
            $st = $pdo->prepare('SELECT * FROM users WHERE id = ?');
            $st->execute([$id]);
            $user = $st->fetch();
        }

        $claims = ['sub' => $user['id'], 'role' => $user['global_role'], 'name' => $user['full_name']];
        return new JsonResponse(self::authResponse($user, $claims));
    }

    public static function staffPin(Request $req): JsonResponse
    {
        $tid = (string)$req->input('tournament_id');
        $pin = trim((string)$req->input('pin_code'));
        if ($tid === '' || $pin === '') throw new HttpException(422, 'Validation Error', 'tournamentId and pinCode are required');

        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT * FROM tournament_staff_pins WHERE tournament_id = ? AND pin_code = ? AND is_active = true LIMIT 1');
        $st->execute([$tid, $pin]);
        $row = $st->fetch();
        if (!$row) throw new HttpException(401, 'Unauthorized', 'Invalid PIN');

        $claims = [
            'sub' => $row['id'],
            'role' => $row['role'],
            'name' => 'Staff',
            'staff' => [
                'tournament_id' => $row['tournament_id'],
                'mat_number' => $row['mat_number'] !== null ? (int)$row['mat_number'] : null,
            ],
        ];
        $user = [
            'id' => $row['id'],
            'phone' => null,
            'telegram_id' => null,
            'full_name' => 'Staff',
            'global_role' => $row['role'],
            'status' => 'active',
            'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
        ];
        return new JsonResponse(self::authResponse($user, $claims));
    }

    public static function refresh(Request $req): JsonResponse
    {
        $rt = (string)$req->input('refresh_token');
        if ($rt === '') throw new HttpException(422, 'Validation Error', 'refreshToken is required');

        $claims = Auth::verify($rt);
        if (($claims['typ'] ?? '') !== 'refresh') throw new HttpException(401, 'Unauthorized', 'Invalid token type');

        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT * FROM users WHERE id = ?');
        $st->execute([$claims['sub']]);
        $user = $st->fetch();

        if (!$user) {
            $user = [
                'id' => $claims['sub'],
                'full_name' => $claims['name'] ?? 'Staff',
                'global_role' => $claims['role'] ?? 'participant',
                'status' => 'active',
            ];
        }
        $newClaims = [
            'sub' => $claims['sub'],
            'role' => $claims['role'] ?? $user['global_role'],
            'name' => $claims['name'] ?? $user['full_name'],
        ];
        if (isset($claims['staff'])) $newClaims['staff'] = $claims['staff'];

        return new JsonResponse(self::authResponse($user, $newClaims));
    }

    public static function logout(Request $req): JsonResponse
    {
        return new JsonResponse(null, 204);
    }

    public static function me(Request $req): JsonResponse
    {
        $claims = Auth::claims();
        if (!$claims) throw new HttpException(401, 'Unauthorized', 'Authentication required');

        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT * FROM users WHERE id = ?');
        $st->execute([$claims['sub']]);
        $user = $st->fetch();
        if (!$user) {
            $user = [
                'id' => $claims['sub'],
                'full_name' => $claims['name'] ?? 'Staff',
                'global_role' => $claims['role'] ?? 'participant',
            ];
        }

        $contexts = [];
        if (!empty($claims['staff'])) $contexts[] = $claims['staff'];

        return new JsonResponse(['user' => $user, 'staff_contexts' => $contexts]);
    }

    private static function authResponse(array $user, array $claims): array
    {
        $access = Auth::issue($claims, 'access');
        $refresh = Auth::issue($claims, 'refresh');
        return [
            'access_token' => $access,
            'refresh_token' => $refresh,
            'user' => $user,
            'staff_context' => $claims['staff'] ?? null,
        ];
    }
}