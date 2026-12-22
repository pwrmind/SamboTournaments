<?php
declare(strict_types=1);

$dbFile = __DIR__ . '/sambo.sqlite';
$pdo = new PDO('sqlite:' . $dbFile, null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec('PRAGMA journal_mode = WAL;');
$pdo->exec('PRAGMA foreign_keys = ON;');

$ddl = <<<SQL
CREATE TABLE IF NOT EXISTS users (
  id TEXT PRIMARY KEY,
  phone TEXT UNIQUE,
  telegram_id INTEGER UNIQUE,
  full_name TEXT NOT NULL,
  global_role TEXT NOT NULL DEFAULT 'participant',
  status TEXT NOT NULL DEFAULT 'active',
  created_at TEXT NOT NULL DEFAULT (datetime('now')),
  updated_at TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE TABLE IF NOT EXISTS clubs (
  id TEXT PRIMARY KEY,
  name TEXT NOT NULL,
  city TEXT NOT NULL,
  region_subject TEXT,
  created_at TEXT NOT NULL DEFAULT (datetime('now')),
  UNIQUE (name, city)
);
CREATE TABLE IF NOT EXISTS athletes (
  id TEXT PRIMARY KEY,
  owner_user_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  club_id TEXT REFERENCES clubs(id) ON DELETE SET NULL,
  full_name TEXT NOT NULL,
  birth_date TEXT NOT NULL,
  gender TEXT NOT NULL,
  sport_rank TEXT,
  photo_url TEXT,
  qr_secret_token TEXT NOT NULL UNIQUE,
  region_subject TEXT,
  created_at TEXT NOT NULL DEFAULT (datetime('now')),
  updated_at TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE TABLE IF NOT EXISTS tournaments (
  id TEXT PRIMARY KEY,
  title TEXT NOT NULL,
  event_date TEXT NOT NULL,
  location TEXT NOT NULL,
  mats_count INTEGER NOT NULL DEFAULT 1,
  status TEXT NOT NULL DEFAULT 'draft',
  default_bout_duration_sec INTEGER NOT NULL DEFAULT 300,
  superiority_diff INTEGER NOT NULL DEFAULT 12,
  hold_points_cap INTEGER NOT NULL DEFAULT 4,
  cover_url TEXT,
  pattern_seed TEXT,
  created_by TEXT REFERENCES users(id) ON DELETE SET NULL,
  created_at TEXT NOT NULL DEFAULT (datetime('now')),
  updated_at TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE TABLE IF NOT EXISTS tournament_staff_pins (
  id TEXT PRIMARY KEY,
  tournament_id TEXT NOT NULL REFERENCES tournaments(id) ON DELETE CASCADE,
  role TEXT NOT NULL,
  mat_number INTEGER,
  pin_code TEXT NOT NULL,
  is_active INTEGER NOT NULL DEFAULT 1,
  created_at TEXT NOT NULL DEFAULT (datetime('now')),
  UNIQUE (tournament_id, pin_code)
);
CREATE TABLE IF NOT EXISTS categories (
  id TEXT PRIMARY KEY,
  tournament_id TEXT NOT NULL REFERENCES tournaments(id) ON DELETE CASCADE,
  gender TEXT NOT NULL,
  birth_year_min INTEGER NOT NULL,
  birth_year_max INTEGER NOT NULL,
  weight_limit_kg REAL NOT NULL,
  system_type TEXT NOT NULL DEFAULT 'olympic_repechage_finalists',
  assigned_mat INTEGER,
  bout_duration_sec INTEGER,
  status TEXT NOT NULL DEFAULT 'open',
  is_drawn INTEGER NOT NULL DEFAULT 0,
  created_at TEXT NOT NULL DEFAULT (datetime('now')),
  updated_at TEXT NOT NULL DEFAULT (datetime('now')),
  UNIQUE (tournament_id, gender, birth_year_min, birth_year_max, weight_limit_kg)
);
CREATE TABLE IF NOT EXISTS registrations (
  id TEXT PRIMARY KEY,
  tournament_id TEXT NOT NULL REFERENCES tournaments(id) ON DELETE CASCADE,
  athlete_id TEXT NOT NULL REFERENCES athletes(id) ON DELETE CASCADE,
  category_id TEXT NOT NULL REFERENCES categories(id) ON DELETE RESTRICT,
  exact_weight_kg REAL,
  weighed_in_at TEXT,
  weighed_in_by TEXT REFERENCES users(id) ON DELETE SET NULL,
  draw_number INTEGER,
  final_place INTEGER,
  status TEXT NOT NULL DEFAULT 'pending',
  medical_clearance INTEGER NOT NULL DEFAULT 0,
  insurance_valid INTEGER NOT NULL DEFAULT 0,
  antidoping_cert_number TEXT,
  region_subject TEXT,
  created_at TEXT NOT NULL DEFAULT (datetime('now')),
  updated_at TEXT NOT NULL DEFAULT (datetime('now')),
  UNIQUE (tournament_id, athlete_id, category_id)
);
CREATE TABLE IF NOT EXISTS team_matches (
  id TEXT PRIMARY KEY,
  tournament_id TEXT NOT NULL REFERENCES tournaments(id) ON DELETE CASCADE,
  round_name TEXT NOT NULL,
  red_club_id TEXT NOT NULL REFERENCES clubs(id) ON DELETE RESTRICT,
  blue_club_id TEXT NOT NULL REFERENCES clubs(id) ON DELETE RESTRICT,
  red_points INTEGER NOT NULL DEFAULT 0,
  blue_points INTEGER NOT NULL DEFAULT 0,
  winner_club_id TEXT REFERENCES clubs(id) ON DELETE SET NULL,
  status TEXT NOT NULL DEFAULT 'scheduled',
  created_at TEXT NOT NULL DEFAULT (datetime('now')),
  updated_at TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE TABLE IF NOT EXISTS bouts (
  id TEXT PRIMARY KEY,
  tournament_id TEXT NOT NULL REFERENCES tournaments(id) ON DELETE CASCADE,
  category_id TEXT NOT NULL REFERENCES categories(id) ON DELETE CASCADE,
  team_match_id TEXT REFERENCES team_matches(id) ON DELETE SET NULL,
  mat_number INTEGER NOT NULL DEFAULT 1,
  queue_order INTEGER NOT NULL DEFAULT 1,
  round_name TEXT NOT NULL,
  red_reg_id TEXT REFERENCES registrations(id) ON DELETE SET NULL,
  blue_reg_id TEXT REFERENCES registrations(id) ON DELETE SET NULL,
  status TEXT NOT NULL DEFAULT 'scheduled',
  red_score INTEGER NOT NULL DEFAULT 0,
  blue_score INTEGER NOT NULL DEFAULT 0,
  red_warnings INTEGER NOT NULL DEFAULT 0,
  blue_warnings INTEGER NOT NULL DEFAULT 0,
  red_activity INTEGER NOT NULL DEFAULT 0,
  blue_activity INTEGER NOT NULL DEFAULT 0,
  red_remarks INTEGER NOT NULL DEFAULT 0,
  blue_remarks INTEGER NOT NULL DEFAULT 0,
  red_hold_points INTEGER NOT NULL DEFAULT 0,
  blue_hold_points INTEGER NOT NULL DEFAULT 0,
  remaining_seconds INTEGER NOT NULL DEFAULT 300,
  timer_started_at TEXT,
  hold_seconds REAL NOT NULL DEFAULT 0,
  hold_running INTEGER NOT NULL DEFAULT 0,
  hold_corner TEXT,
  submission_seconds REAL NOT NULL DEFAULT 0,
  submission_corner TEXT,
  medical_red_seconds INTEGER NOT NULL DEFAULT 120,
  medical_blue_seconds INTEGER NOT NULL DEFAULT 120,
  winner_reg_id TEXT REFERENCES registrations(id) ON DELETE SET NULL,
  win_method TEXT,
  class_pts_red REAL NOT NULL DEFAULT 0,
  class_pts_blue REAL NOT NULL DEFAULT 0,
  duration_sec INTEGER NOT NULL DEFAULT 0,
  started_at TEXT,
  finished_at TEXT,
  created_at TEXT NOT NULL DEFAULT (datetime('now')),
  updated_at TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE TABLE IF NOT EXISTS bracket_nodes (
  id TEXT PRIMARY KEY,
  category_id TEXT NOT NULL REFERENCES categories(id) ON DELETE CASCADE,
  bout_id TEXT NOT NULL UNIQUE REFERENCES bouts(id) ON DELETE CASCADE,
  round_index INTEGER NOT NULL,
  slot_index INTEGER NOT NULL,
  next_win_bout_id TEXT REFERENCES bouts(id) ON DELETE SET NULL,
  next_win_corner TEXT,
  next_lose_bout_id TEXT REFERENCES bouts(id) ON DELETE SET NULL,
  next_lose_corner TEXT,
  UNIQUE (category_id, round_index, slot_index)
);
CREATE TABLE IF NOT EXISTS bout_events (
  id TEXT PRIMARY KEY,
  bout_id TEXT NOT NULL REFERENCES bouts(id) ON DELETE CASCADE,
  idempotency_key TEXT NOT NULL UNIQUE,
  corner TEXT NOT NULL,
  event_type TEXT NOT NULL,
  bout_second INTEGER NOT NULL DEFAULT 0,
  points INTEGER,
  meta TEXT,
  is_reverted INTEGER NOT NULL DEFAULT 0,
  created_by TEXT REFERENCES users(id) ON DELETE SET NULL,
  created_at TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE TABLE IF NOT EXISTS category_standings (
  category_id TEXT NOT NULL REFERENCES categories(id) ON DELETE CASCADE,
  registration_id TEXT NOT NULL REFERENCES registrations(id) ON DELETE CASCADE,
  fights INTEGER NOT NULL DEFAULT 0,
  wins INTEGER NOT NULL DEFAULT 0,
  clean_wins INTEGER NOT NULL DEFAULT 0,
  win_time_total_sec INTEGER NOT NULL DEFAULT 0,
  class_points REAL NOT NULL DEFAULT 0,
  tech_diff INTEGER NOT NULL DEFAULT 0,
  place INTEGER NOT NULL,
  PRIMARY KEY (category_id, registration_id)
);
CREATE TABLE IF NOT EXISTS otp_codes (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  phone_or_telegram TEXT NOT NULL,
  code TEXT NOT NULL,
  expires_at TEXT NOT NULL,
  used_at TEXT,
  created_at TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE INDEX IF NOT EXISTS idx_bouts_tournament ON bouts(tournament_id);
CREATE INDEX IF NOT EXISTS idx_events_bout ON bout_events(bout_id);
CREATE INDEX IF NOT EXISTS idx_regs_tournament ON registrations(tournament_id);
SQL;

$pdo->exec($ddl);

// --- Seed ---
$adminId = '00000000-0000-4000-8000-000000000001';
$clubId  = '00000000-0000-4000-8000-000000000002';
$tourId  = '00000000-0000-4000-8000-000000000010';
$catId   = '00000000-0000-4000-8000-000000000020';

$pdo->exec("INSERT OR IGNORE INTO users (id, full_name, global_role) VALUES ('$adminId', 'Главный секретарь', 'admin')");
$pdo->exec("INSERT OR IGNORE INTO clubs (id, name, city) VALUES ('$clubId', 'СК Самбо-70', 'Москва')");

$pdo->exec("INSERT OR IGNORE INTO tournaments
  (id, title, event_date, location, mats_count, status, default_bout_duration_sec, superiority_diff, hold_points_cap, created_by)
  VALUES ('$tourId', 'Кубок клуба по самбо', '2026-12-22', 'ФОК Борец', 2, 'weigh_in', 300, 12, 4, '$adminId')");

$pdo->exec("INSERT OR IGNORE INTO categories
  (id, tournament_id, gender, birth_year_min, birth_year_max, weight_limit_kg, system_type, assigned_mat, bout_duration_sec, status, is_drawn)
  VALUES ('$catId', '$tourId', 'M', 2014, 2015, 38, 'olympic_repechage_finalists', 1, 300, 'weigh_in', 0)");

$pins = [
    ['00000000-0000-4000-8000-000000000030', 'admin', null, '1111'],
    ['00000000-0000-4000-8000-000000000031', 'mat_secretary', 1, '2222'],
    ['00000000-0000-4000-8000-000000000032', 'weigh_in', null, '3333'],
];
foreach ($pins as [$id, $role, $mat, $pin]) {
    $st = $pdo->prepare('INSERT OR IGNORE INTO tournament_staff_pins (id, tournament_id, role, mat_number, pin_code) VALUES (?, ?, ?, ?, ?)');
    $st->execute([$id, $tourId, $role, $mat, $pin]);
}

$athletes = [
    ['00000000-0000-4000-8000-000000000040', 'Иванов Артём', 37.85],
    ['00000000-0000-4000-8000-000000000041', 'Петров Максим', 37.50],
    ['00000000-0000-4000-8000-000000000042', 'Сидоров Кирилл', 37.90],
    ['00000000-0000-4000-8000-000000000043', 'Козлов Егор', 37.20],
];
$i = 0;
foreach ($athletes as [$aid, $name, $weight]) {
    $i++;
    $regId = sprintf('00000000-0000-4000-8000-00000000005%d', $i);
    $qr = 'qr_' . substr(md5($aid), 0, 24);

    $pdo->prepare("INSERT OR IGNORE INTO athletes
      (id, owner_user_id, club_id, full_name, birth_date, gender, qr_secret_token)
      VALUES (?, ?, ?, ?, '2014-05-01', 'M', ?)")->execute([$aid, $adminId, $clubId, $name, $qr]);

    $pdo->prepare("INSERT OR IGNORE INTO registrations
      (id, tournament_id, athlete_id, category_id, exact_weight_kg, weighed_in_at, status, medical_clearance, insurance_valid, draw_number)
      VALUES (?, ?, ?, ?, ?, datetime('now'), 'weighed_in', 1, 1, ?)")->execute([$regId, $tourId, $aid, $catId, $weight, $i]);
}

echo "OK: schema + seed ready\n";
echo "Admin PIN: 1111, mat_secretary PIN: 2222, weigh_in PIN: 3333\n";
echo "Tournament ID: $tourId\n";
