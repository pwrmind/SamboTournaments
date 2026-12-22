<?php
declare(strict_types=1);

use App\Router;
use App\Controllers\AuthController;
use App\Controllers\UserController;
use App\Controllers\ClubController;
use App\Controllers\AthleteController;
use App\Controllers\TournamentController;
use App\Controllers\CategoryController;
use App\Controllers\RegistrationController;
use App\Controllers\BoutController;
use App\Controllers\PublicController;

/** @var Router $router */
$base = '/api/v1';
$add = function (string $m, string $p, callable $h, array $roles = [], bool $public = false) use ($router, $base): void {
    $router->add($m, $base . $p, $h, $roles, $public);
};

// --- Auth ---
$add('POST', '/auth/otp/send', [AuthController::class, 'sendOtp'], [], true);
$add('POST', '/auth/otp/verify', [AuthController::class, 'verifyOtp'], [], true);
$add('POST', '/auth/staff/pin', [AuthController::class, 'staffPin'], [], true);
$add('POST', '/auth/refresh', [AuthController::class, 'refresh'], [], true);
$add('POST', '/auth/logout', [AuthController::class, 'logout']);
$add('GET', '/auth/me', [AuthController::class, 'me']);

// --- Users (admin) ---
$add('GET', '/users', [UserController::class, 'list'], ['admin']);
$add('POST', '/users', [UserController::class, 'create'], ['admin']);
$add('GET', '/users/{userId}', [UserController::class, 'get'], ['admin']);
$add('PATCH', '/users/{userId}', [UserController::class, 'update'], ['admin']);
$add('DELETE', '/users/{userId}', [UserController::class, 'delete'], ['admin']);

// --- Clubs ---
$add('GET', '/clubs', [ClubController::class, 'list'], [], true);
$add('POST', '/clubs', [ClubController::class, 'create'], ['admin', 'weigh_in']);
$add('GET', '/clubs/{clubId}', [ClubController::class, 'get'], [], true);
$add('PATCH', '/clubs/{clubId}', [ClubController::class, 'update'], ['admin']);
$add('DELETE', '/clubs/{clubId}', [ClubController::class, 'delete'], ['admin']);

// --- Athletes ---
$add('GET', '/athletes', [AthleteController::class, 'list'], ['participant', 'coach', 'admin', 'weigh_in']);
$add('POST', '/athletes', [AthleteController::class, 'create'], ['participant', 'coach', 'admin', 'weigh_in']);
$add('GET', '/athletes/{athleteId}', [AthleteController::class, 'get'], ['participant', 'coach', 'admin', 'weigh_in', 'mat_secretary']);
$add('PATCH', '/athletes/{athleteId}', [AthleteController::class, 'update'], ['participant', 'coach', 'admin', 'weigh_in']);
$add('DELETE', '/athletes/{athleteId}', [AthleteController::class, 'delete'], ['admin']);
$add('GET', '/athletes/{athleteId}/qr', [AthleteController::class, 'qr'], ['participant', 'coach', 'admin', 'weigh_in']);

// --- Tournaments ---
$add('GET', '/tournaments', [TournamentController::class, 'list'], [], true);
$add('POST', '/tournaments', [TournamentController::class, 'create'], ['admin']);
$add('GET', '/tournaments/{tournamentId}', [TournamentController::class, 'get'], [], true);
$add('PATCH', '/tournaments/{tournamentId}', [TournamentController::class, 'update'], ['admin']);
$add('DELETE', '/tournaments/{tournamentId}', [TournamentController::class, 'delete'], ['admin']);
$add('POST', '/tournaments/{tournamentId}/status', [TournamentController::class, 'transitionStatus'], ['admin']);
$add('POST', '/tournaments/{tournamentId}/cover', [TournamentController::class, 'uploadCover'], ['admin']);
$add('GET', '/tournaments/{tournamentId}/staff-pins', [TournamentController::class, 'listStaffPins'], ['admin']);
$add('POST', '/tournaments/{tournamentId}/staff-pins', [TournamentController::class, 'generateStaffPin'], ['admin']);
$add('DELETE', '/tournaments/{tournamentId}/staff-pins/{pinId}', [TournamentController::class, 'revokeStaffPin'], ['admin']);
$add('GET', '/tournaments/{tournamentId}/search', [TournamentController::class, 'search'], [], true);
$add('GET', '/tournaments/{tournamentId}/export', [TournamentController::class, 'export'], ['admin']);

// --- Categories ---
$add('GET', '/tournaments/{tournamentId}/categories', [CategoryController::class, 'listByTournament'], [], true);
$add('POST', '/tournaments/{tournamentId}/categories', [CategoryController::class, 'create'], ['admin']);
$add('GET', '/categories/{categoryId}', [CategoryController::class, 'get'], [], true);
$add('PATCH', '/categories/{categoryId}', [CategoryController::class, 'update'], ['admin']);
$add('DELETE', '/categories/{categoryId}', [CategoryController::class, 'delete'], ['admin']);
$add('POST', '/categories/{categoryId}/status', [CategoryController::class, 'transitionStatus'], ['admin']);
$add('POST', '/categories/{categoryId}/draw', [CategoryController::class, 'draw'], ['admin']);
$add('GET', '/categories/{categoryId}/bracket', [CategoryController::class, 'getBracket'], [], true);
$add('POST', '/categories/{categoryId}/bracket', [CategoryController::class, 'buildBracket'], ['admin']);
$add('POST', '/categories/{categoryId}/bracket/swap', [CategoryController::class, 'swapBracket'], ['admin']);
$add('GET', '/categories/{categoryId}/standings', [CategoryController::class, 'standings'], [], true);

// --- Registrations ---
$add('GET', '/tournaments/{tournamentId}/registrations', [RegistrationController::class, 'listByTournament'], ['admin', 'weigh_in', 'mat_secretary', 'announcer', 'participant', 'coach']);
$add('POST', '/tournaments/{tournamentId}/registrations', [RegistrationController::class, 'create'], ['participant', 'coach', 'admin', 'weigh_in']);
$add('GET', '/registrations/{registrationId}', [RegistrationController::class, 'get'], ['participant', 'coach', 'admin', 'weigh_in', 'mat_secretary']);
$add('PATCH', '/registrations/{registrationId}', [RegistrationController::class, 'update'], ['admin', 'weigh_in']);
$add('DELETE', '/registrations/{registrationId}', [RegistrationController::class, 'delete'], ['participant', 'coach', 'admin']);
$add('POST', '/registrations/{registrationId}/status', [RegistrationController::class, 'transitionStatus'], ['admin', 'weigh_in']);
$add('POST', '/registrations/{registrationId}/weigh-in', [RegistrationController::class, 'weighIn'], ['admin', 'weigh_in']);
$add('POST', '/registrations/{registrationId}/move-category', [RegistrationController::class, 'moveCategory'], ['admin', 'weigh_in']);

// --- Bouts ---
$add('GET', '/tournaments/{tournamentId}/bouts', [BoutController::class, 'listByTournament'], [], true);
$add('POST', '/tournaments/{tournamentId}/bouts', [BoutController::class, 'create'], ['admin', 'mat_secretary']);
$add('GET', '/bouts/{boutId}', [BoutController::class, 'get'], [], true);
$add('GET', '/bouts/{boutId}/live', [BoutController::class, 'live'], [], true);
$add('PATCH', '/bouts/{boutId}', [BoutController::class, 'update'], ['admin', 'mat_secretary']);
$add('DELETE', '/bouts/{boutId}', [BoutController::class, 'delete'], ['admin']);
$add('POST', '/bouts/{boutId}/status', [BoutController::class, 'transitionStatus'], ['mat_secretary', 'admin']);
$add('POST', '/bouts/{boutId}/timer', [BoutController::class, 'timer'], ['mat_secretary', 'admin']);
$add('POST', '/bouts/{boutId}/hold', [BoutController::class, 'hold'], ['mat_secretary', 'admin']);
$add('POST', '/bouts/{boutId}/submission', [BoutController::class, 'submission'], ['mat_secretary', 'admin']);
$add('POST', '/bouts/{boutId}/medical', [BoutController::class, 'medical'], ['mat_secretary', 'admin']);
$add('GET', '/bouts/{boutId}/events', [BoutController::class, 'listEvents'], ['admin', 'mat_secretary', 'announcer']);
$add('POST', '/bouts/{boutId}/events', [BoutController::class, 'createEvent'], ['mat_secretary', 'admin']);
$add('POST', '/bouts/{boutId}/events/{eventId}/revert', [BoutController::class, 'revertEvent'], ['mat_secretary', 'admin']);
$add('POST', '/bouts/{boutId}/finish', [BoutController::class, 'finish'], ['mat_secretary', 'admin']);
$add('POST', '/bouts/{boutId}/reorder', [BoutController::class, 'reorder'], ['mat_secretary', 'admin']);
$add('GET', '/tournaments/{tournamentId}/mats/{matNumber}/queue', [BoutController::class, 'matQueue'], [], true);

// --- Public ---
$add('GET', '/public/tournaments/{tournamentId}/tracker/{registrationId}', [PublicController::class, 'tracker'], [], true);
$add('GET', '/public/tournaments/{tournamentId}/mats/{matNumber}/live', [PublicController::class, 'liveMat'], [], true);
$add('GET', '/public/tournaments/{tournamentId}/results', [PublicController::class, 'results'], [], true);