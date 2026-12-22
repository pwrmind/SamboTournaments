Ниже — практическая схема перевода прототипа на API: что поправить в бэкенде (CORS, live-эндпоинт, обогащение имён), скрипт миграции SQLite с тестовыми данными и полностью переработанный `index.html`, где все экраны читают и пишут данные через `fetch` к вашему PHP API.

---

## 1. Что важно понимать

- `index.html` больше не хранит турниры/схватки в памяти как источник истины — он **загружает их с API** и после каждого мутирующего запроса перечитывает нужные списки.
- Авторизация: JWT в `localStorage`, заголовок `Authorization: Bearer ...`. Для судей — вход по PIN турнира.
- Все запросы идут на `API_BASE` (по умолчанию `http://localhost:8080/api/v1`), его можно поменять на экране входа.
- Для работы с `index.html`, открытым не с того же origin, нужен CORS.
- Для экрана судьи нужен `GET /bouts/{id}/live` (в прошлой версии его не было).
- Для отображения имён в публичных сетках/табло бэкенд должен отдавать `redName/blueName` в схватках и `athleteName/clubName` в заявках.
- Для staff-PIN логина `Auth::userId()` должен возвращать `null`, иначе `created_by`/`weighed_in_by` попадут на id PIN-записи и упадут по FK.

---

## 2. Патчи бэкенда

### 2.1. `public/index.php` — CORS + отдача статики встроенным сервером

В самое начало файла (после `declare(strict_types=1);`):

```php
$uriPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (is_string($uriPath) && $uriPath !== '/' && is_file(__DIR__ . $uriPath)) {
    return false; // PHP built-in server: отдать статический файл (uploads, index.html)
}

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, Authorization, Idempotency-Key');
header('Access-Control-Allow-Methods: GET, POST, PATCH, DELETE, OPTIONS');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}
```

### 2.2. `src/Auth.php` — `userId()` для staff-PIN

Замените метод:

```php
public static function userId(): ?string
{
    $c = self::$claims;
    if (!$c) return null;
    if (!empty($c['staff'])) return null; // staff PIN — не пользователь из users
    return $c['sub'] ?? null;
}
```

### 2.3. `src/Controllers/BoutController.php` — live + обогащение имён

Добавьте метод:

```php
public static function live(Request $req): JsonResponse
{
    $pdo = Database::pdo();
    $live = ScoringEngine::liveState($pdo, $req->params['boutId']);
    $live['bout'] = self::enrichBouts($pdo, [$live['bout']])[0];
    return new JsonResponse($live);
}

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
        $r = $map[$b['red_reg_id']] ?? null;
        $bl = $map[$b['blue_reg_id']] ?? null;
        $b['red_name'] = $r['athlete_name'] ?? null;
        $b['red_club'] = $r['club_name'] ?? null;
        $b['blue_name'] = $bl['athlete_name'] ?? null;
        $b['blue_club'] = $bl['club_name'] ?? null;
    }
    return $bouts;
}
```

В `listByTournament` замените возврат:

```php
$items = self::enrichBouts($pdo, $st->fetchAll());
return new JsonResponse(['items' => $items]);
```

В `get`:

```php
$row = self::enrichBouts($pdo, [$row])[0];
return new JsonResponse($row);
```

В `matQueue`:

```php
$current = $current ? self::enrichBouts($pdo, [$current])[0] : null;
$next = self::enrichBouts($pdo, $next);
return new JsonResponse(['current' => $current, 'next' => $next]);
```

### 2.4. `src/routes.php` — маршрут live

Добавьте рядом с другими маршрутами bouts:

```php
$add('GET', '/bouts/{boutId}/live', [BoutController::class, 'live'], [], true);
```

### 2.5. `CategoryController::getBracket` — обогащение bouts

Перед `return`:

```php
$bouts = BoutController::enrichBouts($pdo, $bouts);
return new JsonResponse(['nodes' => $nodes, 'bouts' => $bouts]);
```

### 2.6. `RegistrationController` — имена и клуб в списке/карточке

В `listByTournament` замените запрос:

```php
$where = ['r.tournament_id = ?'];
$params = [$tid];
if ($cat = $req->query('category_id')) { $where[] = 'r.category_id = ?'; $params[] = $cat; }
if ($status = $req->query('status')) { $where[] = 'r.status = ?'; $params[] = $status; }

$sql = "SELECT r.*, a.full_name AS athlete_name, a.birth_date, a.gender, c.name AS club_name
        FROM registrations r
        JOIN athletes a ON a.id = r.athlete_id
        LEFT JOIN clubs c ON c.id = a.club_id
        WHERE " . implode(' AND ', $where) . " ORDER BY r.created_at DESC";
$st = $pdo->prepare($sql);
$st->execute($params);
$items = $st->fetchAll();
return new JsonResponse(['items' => $items, 'total' => count($items), 'page' => 1, 'page_size' => count($items)]);
```

В `get` аналогично:

```php
$st = $pdo->prepare("
    SELECT r.*, a.full_name AS athlete_name, a.birth_date, a.gender, c.name AS club_name
    FROM registrations r
    JOIN athletes a ON a.id = r.athlete_id
    LEFT JOIN clubs c ON c.id = a.club_id
    WHERE r.id = ?
");
```

### 2.7. `TournamentController::list/get` — счётчики участников и категорий

В `list`:

```php
$sql = "SELECT t.*,
          (SELECT COUNT(*) FROM registrations r WHERE r.tournament_id = t.id) AS participants_count,
          (SELECT COUNT(*) FROM categories c WHERE c.tournament_id = t.id) AS categories_count
        FROM tournaments t $sqlWhere
        ORDER BY t.event_date DESC, t.created_at DESC
        LIMIT ? OFFSET ?";
```

Условия `$where` замените на `t.status = ?`, `(LOWER(t.title) LIKE ? OR LOWER(t.location) LIKE ?)`.

В `get` аналогичный `SELECT t.*, (subselects) FROM tournaments t WHERE t.id = ?`.

### 2.8. `PublicController::liveMat` — обогащение

```php
$live = $activeId ? ScoringEngine::liveState($pdo, $activeId) : null;
if ($live) $live['bout'] = BoutController::enrichBouts($pdo, [$live['bout']])[0];
$queue = BoutController::enrichBouts($pdo, $queue);
return new JsonResponse(['current' => $live, 'queue' => $queue]);
```

---

## 3. `migrate.php` — SQLite-схема и тестовые данные

Положите в корень проекта (рядом с `sambo.sqlite`) и запустите `php migrate.php`.

```php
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
```

---

## 4. Переработанный `index.html`

Положите рядом с проектом и откройте через локальный статический сервер или напрямую (CORS уже включён). По умолчанию API — `http://localhost:8080/api/v1`; его можно поменять на экране входа.

```html
<!DOCTYPE html>
<html lang="ru">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover" />
  <title>Самбо ФИАС — API-клиент</title>
  <script src="https://cdn.tailwindcss.com"></script>
  <script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3.x.x/dist/cdn.min.js"></script>
  <style>
    [x-cloak] { display: none !important; }
    html, body {
      height: 100%;
      background: #f8fafc;
      color: #0f172a;
      font-variant-numeric: tabular-nums;
      font-family: Inter, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
    }
    .no-scrollbar { -ms-overflow-style: none; scrollbar-width: none; }
    .no-scrollbar::-webkit-scrollbar { display: none; }
    .card {
      background: #fff;
      border: 1px solid rgba(226,232,240,.95);
      border-radius: 16px;
      box-shadow: 0 1px 2px rgba(15,23,42,.03);
    }
  </style>
</head>
<body class="md:bg-slate-200/70 md:p-6 md:flex md:items-center md:justify-center" x-data="samboApp()" x-cloak>

  <div class="w-full h-dvh md:h-[92dvh] md:max-h-[920px] md:max-w-3xl lg:max-w-4xl bg-[#F8FAFC] md:border md:border-slate-200 md:rounded-3xl md:shadow-xl overflow-hidden flex flex-col relative">

    <!-- Индикатор загрузки и ошибки -->
    <div x-show="loading" class="absolute top-0 inset-x-0 h-1 bg-blue-600 animate-pulse z-50"></div>
    <div x-show="errorMsg" class="fixed top-3 left-1/2 -translate-x-1/2 z-50 max-w-md w-[92%] bg-rose-50 border border-rose-200 text-rose-700 text-xs rounded-2xl px-4 py-2.5 shadow-lg flex justify-between gap-2">
      <span x-text="errorMsg"></span>
      <button @click="errorMsg = ''" class="font-bold">✕</button>
    </div>
    <div x-show="toastMsg" class="fixed bottom-24 left-1/2 -translate-x-1/2 z-50 bg-slate-900 text-white text-xs rounded-full px-4 py-2 shadow-lg" x-text="toastMsg"></div>

    <!-- ========================================================= -->
    <!-- 1. ГЛАВНЫЙ ЭКРАН: СПИСОК ТУРНИРОВ                         -->
    <!-- ========================================================= -->
    <template x-if="screen === 'home'">
      <div class="flex-1 min-h-0 flex flex-col">
        <header class="shrink-0 bg-white border-b border-slate-200 px-3 sm:px-4 py-3 flex items-center gap-2">
          <input x-model="search" type="text" placeholder="Поиск турнира, города..."
                 class="flex-1 min-w-0 bg-slate-50 border border-slate-200 rounded-2xl px-3.5 py-2.5 text-sm focus:outline-none focus:border-blue-500" />
          <button @click="screen = 'login'" class="w-11 h-11 rounded-full bg-white border border-slate-200 flex items-center justify-center shrink-0 text-[11px] font-bold text-blue-600"
                  x-text="user ? '👤' : 'Вход'"></button>
        </header>

        <main class="flex-1 min-h-0 overflow-y-auto overscroll-contain px-3 sm:px-4 py-3 space-y-3">
          <div class="flex gap-2 overflow-x-auto no-scrollbar -mx-3 sm:-mx-4 px-3 sm:px-4 py-0.5">
            <template x-for="st in ['Все', 'Идут схватки', 'Взвешивание', 'Регистрация']" :key="st">
              <button @click="filterStatus = st"
                      :class="filterStatus === st ? 'bg-blue-600 text-white border-blue-600' : 'bg-white text-slate-600 border-slate-200'"
                      class="px-3.5 py-1.5 rounded-full border text-xs font-medium whitespace-nowrap shrink-0 transition"
                      x-text="st"></button>
            </template>
          </div>

          <div class="flex justify-between items-center">
            <span class="text-xs text-slate-500" x-text="`Турниров: ${filteredTournaments.length}`"></span>
            <button @click="openCreateTournament()" class="px-3.5 py-1.5 rounded-full bg-white border border-slate-200 text-xs font-semibold text-slate-800">
              + Создать турнир
            </button>
          </div>

          <div class="space-y-2.5">
            <template x-for="t in filteredTournaments" :key="t.id">
              <article @click="openTournament(t)" class="card relative overflow-hidden p-3.5 sm:p-4 cursor-pointer hover:border-blue-300 transition">
                <div class="absolute inset-0 bg-cover bg-center pointer-events-none"
                     :style="{ backgroundImage: 'url(' + JSON.stringify(getTournamentCover(t)) + ')' }"></div>
                <div class="absolute inset-0 pointer-events-none bg-gradient-to-r from-white/95 via-white/85 to-white/55"></div>
                <div class="relative z-10 space-y-2">
                  <div class="flex justify-between items-start gap-2">
                    <div class="min-w-0">
                      <div class="text-[11px] font-bold tracking-wider text-rose-500 uppercase" x-text="dateLabel(t)"></div>
                      <h3 class="text-base sm:text-lg font-bold text-slate-900 truncate" x-text="t.title"></h3>
                    </div>
                    <span class="px-2.5 py-0.5 rounded-full text-[11px] font-semibold border shrink-0 bg-white/80 backdrop-blur"
                          :class="statusClass(t.status)" x-text="statusLabel(t.status)"></span>
                  </div>
                  <div class="flex justify-between items-center text-xs text-slate-600 pt-2 border-t border-slate-200/70 gap-2">
                    <span class="truncate" x-text="`${t.location} • ${t.matsCount} ковра`"></span>
                    <span class="tabular-nums shrink-0" x-text="`${t.participantsCount ?? '—'} участн.`"></span>
                  </div>
                </div>
              </article>
            </template>
            <div x-show="filteredTournaments.length === 0" class="card p-4 text-center text-xs text-slate-400">
              Турниров нет. Нажмите «Создать турнир».
            </div>
          </div>
        </main>
      </div>
    </template>

    <!-- ========================================================= -->
    <!-- 2. ДЕТАЛИ ТУРНИРА                                         -->
    <!-- ========================================================= -->
    <template x-if="screen === 'tournament' && current">
      <div class="flex-1 min-h-0 flex flex-col">
        <header class="shrink-0 bg-white border-b border-slate-200 px-3 sm:px-4 py-3 flex items-center justify-between gap-2">
          <button @click="screen = 'home'" class="text-xs text-slate-500 hover:text-slate-900 font-medium">← Все турниры</button>
          <span class="px-2.5 py-0.5 rounded-full text-[11px] font-semibold border" :class="statusClass(current.status)" x-text="statusLabel(current.status)"></span>
        </header>

        <main class="flex-1 min-h-0 overflow-y-auto overscroll-contain p-3 sm:p-4 space-y-3">
          <div class="card relative overflow-hidden p-4 sm:p-5 min-h-[130px] flex flex-col justify-end">
            <div class="absolute inset-0 bg-cover bg-center pointer-events-none"
                 :style="{ backgroundImage: 'url(' + JSON.stringify(getTournamentCover(current)) + ')' }"></div>
            <div class="absolute inset-0 pointer-events-none bg-gradient-to-r from-white/95 via-white/85 to-white/55"></div>
            <div class="relative z-10 space-y-1">
              <div class="text-xs font-bold text-rose-500 uppercase" x-text="dateLabel(current)"></div>
              <h2 class="text-lg sm:text-xl font-bold text-slate-900" x-text="current.title"></h2>
              <p class="text-xs text-slate-500" x-text="`${current.location} • Ковров: ${current.matsCount} • Участников: ${registrations.length}`"></p>
            </div>
          </div>

          <div class="card p-3.5 sm:p-4 space-y-2.5">
            <div class="flex justify-between items-center">
              <span class="text-xs text-slate-500 font-medium">Статус турнира</span>
              <span class="px-2.5 py-0.5 rounded-full text-xs font-semibold border" :class="statusClass(current.status)" x-text="statusLabel(current.status)"></span>
            </div>
            <div class="flex flex-wrap gap-2">
              <template x-for="tr in transitions(current.status)" :key="tr.to">
                <button @click="changeTournamentStatus(tr.to)"
                        class="px-4 py-2 rounded-full text-xs font-semibold transition"
                        :class="tr.to === 'draft' || tr.label.startsWith('↩') ? 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-50' : 'bg-blue-600 text-white hover:bg-blue-700'"
                        x-text="tr.label"></button>
              </template>
            </div>
          </div>

          <div class="grid grid-cols-4 gap-1.5 text-xs">
            <template x-for="tabItem in [['info','Обзор'], ['categories','Категории'], ['bouts','Схватки'], ['live','Live']]" :key="tabItem[0]">
              <button @click="tournamentTab = tabItem[0]"
                      :class="tournamentTab === tabItem[0] ? 'bg-blue-600 text-white font-semibold' : 'bg-white text-slate-600 border border-slate-200'"
                      class="py-2 rounded-full transition" x-text="tabItem[1]"></button>
            </template>
          </div>

          <!-- Обзор -->
          <div x-show="tournamentTab === 'info'" class="card p-3.5 sm:p-4 space-y-3 text-sm">
            <div class="grid grid-cols-2 gap-2 text-xs">
              <div class="p-2.5 rounded-xl bg-slate-50 border border-slate-200">
                <div class="text-slate-500">Категорий</div>
                <div class="text-lg font-bold text-slate-900 tabular-nums" x-text="categories.length"></div>
              </div>
              <div class="p-2.5 rounded-xl bg-slate-50 border border-slate-200">
                <div class="text-slate-500">Схваток</div>
                <div class="text-lg font-bold text-slate-900 tabular-nums" x-text="bouts.length"></div>
              </div>
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
              <button @click="tournamentTab = 'categories'" class="px-4 py-2.5 rounded-full bg-blue-600 hover:bg-blue-700 text-white font-semibold text-xs">Категории и участники</button>
              <button @click="openBracket()" class="px-4 py-2.5 rounded-full bg-white hover:bg-slate-50 border border-slate-200 text-slate-800 font-semibold text-xs">Открыть сетки</button>
            </div>
          </div>

          <!-- Категории -->
          <div x-show="tournamentTab === 'categories'" class="space-y-2.5">
            <div class="flex justify-between items-center">
              <span class="text-xs text-slate-500" x-text="`Категорий: ${categories.length}`"></span>
              <button @click="openCreateCategory()" class="px-3.5 py-1.5 rounded-full bg-white border border-slate-200 text-xs font-semibold">+ Создать категорию</button>
            </div>
            <template x-for="cat in categories" :key="cat.id">
              <div class="card p-3.5 space-y-2 cursor-pointer hover:border-blue-300 transition" @click="openCategory(cat)">
                <div class="flex justify-between items-start gap-2">
                  <div class="min-w-0">
                    <div class="text-sm font-bold text-slate-900 truncate" x-text="cat.title || categoryTitle(cat)"></div>
                    <div class="text-xs text-slate-500" x-text="`${systemLabel(cat.systemType)} • Ковёр №${cat.assignedMat || '—'}`"></div>
                  </div>
                  <span class="px-2.5 py-0.5 rounded-full text-[11px] font-semibold border shrink-0"
                        :class="catStatusClass(cat.status)" x-text="catStatusLabel(cat.status)"></span>
                </div>
                <div class="flex justify-between items-center text-xs text-slate-500 pt-2 border-t border-slate-100">
                  <span x-text="`Взвешено: ${categoryRegs(cat.id).filter(r => r.status === 'weighed_in').length} / ${categoryRegs(cat.id).length}`"></span>
                  <span x-text="`Схваток: ${categoryBouts(cat.id).length}`"></span>
                </div>
              </div>
            </template>
          </div>

          <!-- Схватки -->
          <div x-show="tournamentTab === 'bouts'" class="space-y-2.5">
            <div class="flex justify-between items-center">
              <span class="text-xs text-slate-500" x-text="`Схваток: ${bouts.length}`"></span>
              <button @click="openCreateBout(null, 'tournament')" class="px-3.5 py-1.5 rounded-full bg-white border border-slate-200 text-xs font-semibold">+ Создать схватку</button>
            </div>
            <template x-for="b in bouts" :key="b.id">
              <div class="card p-3.5 space-y-2 cursor-pointer hover:border-blue-300 transition" @click="openJudge(b, 'tournament')">
                <div class="flex justify-between items-center text-xs">
                  <span class="text-slate-500" x-text="`${b.roundName} • №${b.queueOrder} • Ковёр ${b.matNumber}`"></span>
                  <span class="px-2.5 py-0.5 rounded-full text-[11px] font-semibold border" :class="boutStatusClass(b.status)" x-text="boutStatusLabel(b.status)"></span>
                </div>
                <div class="flex items-center justify-between gap-2 text-sm">
                  <div class="flex items-center gap-2 min-w-0">
                    <span class="w-1 h-7 rounded-full bg-rose-500 shrink-0"></span>
                    <span class="font-semibold text-slate-900 truncate" x-text="boutName(b, 'red')"></span>
                  </div>
                  <span class="tabular-nums font-bold text-slate-900" x-text="`${b.redScore} : ${b.blueScore}`"></span>
                  <div class="flex items-center gap-2 min-w-0 justify-end">
                    <span class="font-semibold text-slate-900 truncate" x-text="boutName(b, 'blue')"></span>
                    <span class="w-1 h-7 rounded-full bg-blue-600 shrink-0"></span>
                  </div>
                </div>
              </div>
            </template>
          </div>

          <!-- Live -->
          <div x-show="tournamentTab === 'live'" class="card p-3.5 sm:p-4 space-y-3">
            <div class="flex justify-between items-center">
              <span class="text-xs text-slate-500">Активные схватки</span>
              <span class="px-2.5 py-0.5 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200 text-xs font-semibold">На ковре</span>
            </div>
            <template x-for="b in activeBouts()" :key="b.id">
              <div class="p-3 rounded-2xl bg-slate-50 border border-slate-200 flex justify-between items-center gap-2 cursor-pointer" @click="openJudge(b, 'tournament')">
                <div class="min-w-0">
                  <div class="text-rose-600 font-semibold text-sm truncate" x-text="`Красный: ${boutName(b, 'red')}`"></div>
                  <div class="text-blue-600 font-semibold text-sm truncate" x-text="`Синий: ${boutName(b, 'blue')}`"></div>
                </div>
                <div class="text-right shrink-0">
                  <div class="text-2xl font-bold text-slate-900 tabular-nums" x-text="`${b.redScore} : ${b.blueScore}`"></div>
                  <div class="text-xs text-slate-500 tabular-nums" x-text="formatTime(b.remainingSeconds)"></div>
                </div>
              </div>
            </template>
            <div x-show="activeBouts().length === 0" class="text-xs text-slate-400 text-center py-3">Нет активных схваток</div>
          </div>
        </main>
      </div>
    </template>

    <!-- ========================================================= -->
    <!-- 3. СЕТКИ / КРУГОВАЯ                                       -->
    <!-- ========================================================= -->
    <template x-if="screen === 'bracket'">
      <div class="flex-1 min-h-0 flex flex-col">
        <header class="shrink-0 bg-white border-b border-slate-200 px-3 sm:px-4 py-2.5 flex items-center justify-between gap-2">
          <button @click="screen = current ? 'tournament' : 'home'" class="text-xs text-slate-500 hover:text-slate-900 font-medium shrink-0">← Назад</button>
          <div class="flex gap-1.5">
            <button @click="bracketMode = 'olympic'"
                    :class="bracketMode === 'olympic' ? 'bg-blue-600 text-white' : 'bg-white border border-slate-200 text-slate-700'"
                    class="px-3 py-1.5 rounded-full text-[11px] sm:text-xs font-semibold whitespace-nowrap">Сетка + утешение</button>
            <button @click="bracketMode = 'round'"
                    :class="bracketMode === 'round' ? 'bg-blue-600 text-white' : 'bg-white border border-slate-200 text-slate-700'"
                    class="px-3 py-1.5 rounded-full text-[11px] sm:text-xs font-semibold whitespace-nowrap">Круговая</button>
          </div>
        </header>

        <main class="flex-1 min-h-0 overflow-y-auto overscroll-contain p-3 sm:p-4 space-y-3">
          <div x-show="!current || categories.length === 0" class="card p-4 text-center space-y-3 text-sm">
            <div class="text-slate-600">Не выбрано турнир или в нём нет категорий.</div>
            <button @click="screen = 'home'" class="px-5 py-2.5 rounded-full bg-blue-600 text-white font-semibold text-xs">К турнирам</button>
          </div>

          <template x-if="current && categories.length > 0">
            <div class="space-y-3">
              <div class="card p-3.5 space-y-2 text-xs">
                <label class="block text-slate-500 font-medium">Категория</label>
                <select x-model="bracketCategoryId" @change="loadBracket()"
                        class="w-full bg-slate-50 border border-slate-200 rounded-full px-4 py-2.5 text-sm font-semibold text-slate-900">
                  <template x-for="cat in categories" :key="cat.id">
                    <option :value="cat.id" x-text="`${cat.title || categoryTitle(cat)} (${catStatusLabel(cat.status)})`"></option>
                  </template>
                </select>
                <div class="flex flex-wrap gap-2 pt-1">
                  <button @click="drawCategory()" class="px-3.5 py-1.5 rounded-full bg-white border border-slate-200 font-semibold">Жеребьёвка</button>
                  <button @click="buildBracket()" class="px-3.5 py-1.5 rounded-full bg-blue-600 text-white font-semibold">Построить сетку</button>
                  <button @click="loadBracket()" class="px-3.5 py-1.5 rounded-full bg-white border border-slate-200 font-semibold">Обновить</button>
                </div>
              </div>

              <!-- Олимпийская -->
              <div x-show="bracketMode === 'olympic'" class="space-y-3">
                <div class="card p-3 sm:p-4 space-y-3">
                  <div class="flex justify-between items-center">
                    <span class="text-xs font-semibold text-slate-700">Олимпийская сетка с утешением</span>
                    <button @click="openCreateBout(bracketCategoryId, 'bracket')" class="px-3 py-1.5 rounded-full bg-white border border-slate-200 text-[11px] font-semibold">+ Схватка</button>
                  </div>
                  <div x-show="bracketBoutsList.length === 0" class="p-4 rounded-2xl bg-slate-50 border border-slate-200 text-center text-xs text-slate-500 space-y-2">
                    <div>Схватки ещё не созданы.</div>
                    <button @click="buildBracket()" class="px-4 py-2 rounded-full bg-blue-600 text-white font-semibold">Построить сетку</button>
                  </div>

                  <div x-show="bracketBoutsList.length > 0" class="grid grid-cols-1 md:grid-cols-3 gap-3 text-xs items-start">
                    <div class="space-y-2">
                      <div class="text-[11px] text-slate-400 font-semibold uppercase">1/4 финала</div>
                      <template x-for="b in olympicRoundBouts('1/4')" :key="b.id">
                        <div class="p-2.5 rounded-xl bg-slate-50 border border-slate-200 space-y-1.5 cursor-pointer hover:border-blue-300" @click="openJudge(b, 'bracket')">
                          <div class="flex justify-between text-[10px] text-slate-400"><span x-text="`${b.roundName} • №${b.queueOrder}`"></span><span x-text="boutStatusLabel(b.status)"></span></div>
                          <div class="flex justify-between gap-2"><span class="font-semibold text-slate-900 truncate" x-text="boutName(b, 'red')"></span><span class="font-bold tabular-nums" x-text="b.redScore"></span></div>
                          <div class="flex justify-between gap-2"><span class="font-semibold text-slate-700 truncate" x-text="boutName(b, 'blue')"></span><span class="font-bold tabular-nums" x-text="b.blueScore"></span></div>
                        </div>
                      </template>
                    </div>
                    <div class="space-y-2">
                      <div class="text-[11px] text-slate-400 font-semibold uppercase">1/2 финала</div>
                      <template x-for="b in olympicRoundBouts('1/2')" :key="b.id">
                        <div class="p-2.5 rounded-xl bg-slate-50 border border-slate-200 space-y-1.5 cursor-pointer hover:border-blue-300" @click="openJudge(b, 'bracket')">
                          <div class="flex justify-between text-[10px] text-slate-400"><span x-text="`${b.roundName} • №${b.queueOrder}`"></span><span x-text="boutStatusLabel(b.status)"></span></div>
                          <div class="flex justify-between gap-2"><span class="font-semibold text-slate-900 truncate" x-text="boutName(b, 'red')"></span><span class="font-bold tabular-nums" x-text="b.redScore"></span></div>
                          <div class="flex justify-between gap-2"><span class="font-semibold text-slate-700 truncate" x-text="boutName(b, 'blue')"></span><span class="font-bold tabular-nums" x-text="b.blueScore"></span></div>
                        </div>
                      </template>
                      <div x-show="olympicRoundBouts('1/2').length === 0" class="p-2.5 rounded-xl bg-slate-50 border border-dashed border-slate-200 text-slate-400 text-center">Ожидает победителей 1/4</div>
                    </div>
                    <div class="space-y-2">
                      <div class="text-[11px] text-blue-600 font-semibold uppercase">Финал</div>
                      <template x-for="b in olympicRoundBouts('Финал')" :key="b.id">
                        <div class="p-3 rounded-2xl bg-blue-50/50 border-2 border-blue-500 space-y-2 cursor-pointer" @click="openJudge(b, 'bracket')">
                          <div class="flex justify-between text-[10px] text-blue-600 font-semibold"><span x-text="`${b.roundName} • №${b.queueOrder}`"></span><span x-text="boutStatusLabel(b.status)"></span></div>
                          <div class="p-2 rounded-xl bg-white border border-blue-200 flex justify-between items-center"><span class="font-semibold text-slate-900 truncate" x-text="boutName(b, 'red')"></span><span class="font-bold tabular-nums" x-text="b.redScore"></span></div>
                          <div class="p-2 rounded-xl bg-white border border-slate-200 flex justify-between items-center"><span class="font-semibold text-slate-700 truncate" x-text="boutName(b, 'blue')"></span><span class="font-bold tabular-nums" x-text="b.blueScore"></span></div>
                        </div>
                      </template>
                      <div x-show="olympicRoundBouts('Финал').length === 0" class="p-3 rounded-2xl bg-blue-50/30 border border-dashed border-blue-300 text-blue-500 text-center">Ожидает победителей 1/2</div>
                    </div>
                  </div>

                  <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5 pt-3 border-t border-slate-100 text-xs">
                    <div class="p-2.5 rounded-xl bg-slate-50 border border-slate-200">
                      <div class="text-slate-400 mb-1">Бронза А</div>
                      <div class="font-medium text-slate-700" x-text="bronzeText('Бронза А')"></div>
                    </div>
                    <div class="p-2.5 rounded-xl bg-slate-50 border border-slate-200">
                      <div class="text-slate-400 mb-1">Бронза Б</div>
                      <div class="font-medium text-slate-700" x-text="bronzeText('Бронза Б')"></div>
                    </div>
                  </div>
                </div>
              </div>

              <!-- Круговая -->
              <div x-show="bracketMode === 'round'" class="card p-3 sm:p-4 space-y-3 text-xs">
                <div class="flex justify-between items-center">
                  <span class="font-semibold text-slate-700">Круговая система</span>
                  <button @click="openCreateBout(bracketCategoryId, 'bracket')" class="px-3 py-1.5 rounded-full bg-white border border-slate-200 text-[11px] font-semibold">+ Схватка</button>
                </div>

                <div class="overflow-x-auto no-scrollbar -mx-1 px-1">
                  <table class="w-full min-w-[460px] text-left border-collapse">
                    <thead>
                      <tr class="text-slate-400 border-b border-slate-100">
                        <th class="py-2 pr-2 font-medium">Участник</th>
                        <th class="py-2 px-2 font-medium text-center">Схваток</th>
                        <th class="py-2 px-2 font-medium text-center">Побед</th>
                        <th class="py-2 px-2 font-medium text-center">4:0</th>
                        <th class="py-2 px-2 font-medium text-center">Очки</th>
                        <th class="py-2 pl-2 font-medium text-right">Место</th>
                      </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                      <template x-for="row in standings" :key="row.registrationId">
                        <tr>
                          <td class="py-2.5 pr-2 font-semibold text-slate-900 whitespace-nowrap">
                            <span x-text="row.athleteName || regName(row.registrationId)"></span>
                            <div class="text-[10px] text-slate-400 font-normal" x-text="row.clubName || ''"></div>
                          </td>
                          <td class="py-2.5 px-2 text-center tabular-nums" x-text="row.fights"></td>
                          <td class="py-2.5 px-2 text-center tabular-nums" x-text="row.wins"></td>
                          <td class="py-2.5 px-2 text-center tabular-nums" x-text="row.cleanWins"></td>
                          <td class="py-2.5 px-2 text-center font-bold tabular-nums" x-text="formatPts(row.classPoints)"></td>
                          <td class="py-2.5 pl-2 text-right">
                            <span class="px-2.5 py-0.5 rounded-full font-bold whitespace-nowrap"
                                  :class="row.place === 1 ? 'bg-blue-600 text-white' : 'bg-slate-100 text-slate-700'"
                                  x-text="`${row.place} место`"></span>
                          </td>
                        </tr>
                      </template>
                    </tbody>
                  </table>
                </div>

                <div x-show="standings.length === 0" class="p-4 text-center text-slate-400">Нет данных для таблицы.</div>

                <div class="pt-3 border-t border-slate-100 space-y-2">
                  <div class="text-slate-500 font-medium">Встречи категории</div>
                  <template x-for="b in bracketBoutsList" :key="b.id">
                    <div class="p-2.5 rounded-xl bg-slate-50 border border-slate-200 flex items-center justify-between gap-2 cursor-pointer hover:border-blue-300" @click="openJudge(b, 'bracket')">
                      <div class="min-w-0">
                        <div class="text-[10px] text-slate-400" x-text="`${b.roundName} • №${b.queueOrder}`"></div>
                        <div class="font-semibold text-slate-900 truncate" x-text="`${boutName(b, 'red')} — ${boutName(b, 'blue')}`"></div>
                      </div>
                      <div class="text-right shrink-0">
                        <div class="font-bold tabular-nums text-slate-900" x-text="`${b.redScore}:${b.blueScore}`"></div>
                        <div class="text-[10px] text-slate-400" x-text="boutStatusLabel(b.status)"></div>
                      </div>
                    </div>
                  </template>
                </div>
              </div>
            </div>
          </template>
        </main>
      </div>
    </template>

    <!-- ========================================================= -->
    <!-- 4. СОЗДАНИЕ КАТЕГОРИИ                                     -->
    <!-- ========================================================= -->
    <template x-if="screen === 'create_category'">
      <div class="flex-1 min-h-0 flex flex-col">
        <header class="shrink-0 bg-white border-b border-slate-200 px-3 sm:px-4 py-2.5 flex items-center justify-between">
          <button @click="screen = 'tournament'; tournamentTab = 'categories'" class="text-xs text-slate-500 hover:text-slate-900">← К категориям</button>
          <span class="text-xs font-semibold text-slate-700">Новая категория</span>
        </header>
        <main class="flex-1 min-h-0 overflow-y-auto overscroll-contain p-3 sm:p-4 space-y-3">
          <div class="card p-3.5 sm:p-4 space-y-3 text-sm">
            <div>
              <label class="block text-xs text-slate-500 mb-1">Пол</label>
              <div class="grid grid-cols-2 gap-2">
                <button @click="newCat.gender = 'M'" :class="newCat.gender === 'M' ? 'bg-blue-600 text-white' : 'bg-slate-100 text-slate-600'" class="py-2 rounded-full text-xs font-semibold">Юноши</button>
                <button @click="newCat.gender = 'F'" :class="newCat.gender === 'F' ? 'bg-blue-600 text-white' : 'bg-slate-100 text-slate-600'" class="py-2 rounded-full text-xs font-semibold">Девушки</button>
              </div>
            </div>
            <div class="grid grid-cols-2 gap-3">
              <div><label class="block text-xs text-slate-500 mb-1">Год рождения от</label><input x-model.number="newCat.birthYearMin" type="number" class="w-full bg-slate-50 border border-slate-200 rounded-full px-4 py-2.5 tabular-nums" /></div>
              <div><label class="block text-xs text-slate-500 mb-1">до</label><input x-model.number="newCat.birthYearMax" type="number" class="w-full bg-slate-50 border border-slate-200 rounded-full px-4 py-2.5 tabular-nums" /></div>
            </div>
            <div><label class="block text-xs text-slate-500 mb-1">Лимит веса (кг)</label><input x-model.number="newCat.weightLimitKg" type="number" step="0.5" class="w-full bg-slate-50 border border-slate-200 rounded-full px-4 py-2.5 tabular-nums" /></div>
            <div>
              <label class="block text-xs text-slate-500 mb-1">Система</label>
              <select x-model="newCat.systemType" class="w-full bg-slate-50 border border-slate-200 rounded-full px-4 py-2.5 text-sm">
                <option value="round_robin">Круговая</option>
                <option value="olympic_repechage_finalists">Олимпийская с утешением от финалистов</option>
                <option value="olympic_repechage_semifinalists">Олимпийская с утешением от полуфиналистов</option>
                <option value="double_elimination">С выбыванием после 2 поражений</option>
              </select>
            </div>
            <div><label class="block text-xs text-slate-500 mb-1">Ковёр</label><input x-model.number="newCat.assignedMat" type="number" min="1" class="w-full bg-slate-50 border border-slate-200 rounded-full px-4 py-2.5 tabular-nums" /></div>
            <div class="text-xs bg-slate-50 border border-slate-200 rounded-2xl p-3 text-slate-600">
              Заголовок: <span class="font-semibold text-slate-900" x-text="categoryTitle(newCat)"></span>
            </div>
            <button @click="createCategory()" class="w-full px-6 py-2.5 rounded-full bg-blue-600 hover:bg-blue-700 text-white font-semibold text-sm">Создать категорию</button>
          </div>
        </main>
      </div>
    </template>

    <!-- ========================================================= -->
    <!-- 5. ДЕТАЛИ КАТЕГОРИИ                                       -->
    <!-- ========================================================= -->
    <template x-if="screen === 'category' && currentCat">
      <div class="flex-1 min-h-0 flex flex-col">
        <header class="shrink-0 bg-white border-b border-slate-200 px-3 sm:px-4 py-2.5 flex items-center justify-between">
          <button @click="screen = 'tournament'; tournamentTab = 'categories'" class="text-xs text-slate-500 hover:text-slate-900">← К категориям</button>
          <span class="text-xs font-semibold text-slate-700 truncate max-w-[60%]" x-text="currentCat.title || categoryTitle(currentCat)"></span>
        </header>
        <main class="flex-1 min-h-0 overflow-y-auto overscroll-contain p-3 sm:p-4 space-y-3">
          <div class="card p-3.5 space-y-2 text-xs">
            <div class="flex justify-between"><span class="text-slate-500">Пол</span><span class="font-semibold text-slate-900" x-text="currentCat.gender === 'M' ? 'Юноши' : 'Девушки'"></span></div>
            <div class="flex justify-between"><span class="text-slate-500">Годы рождения</span><span class="font-semibold text-slate-900 tabular-nums" x-text="`${currentCat.birthYearMin}–${currentCat.birthYearMax}`"></span></div>
            <div class="flex justify-between"><span class="text-slate-500">Лимит веса</span><span class="font-semibold text-slate-900 tabular-nums" x-text="`до ${currentCat.weightLimitKg} кг`"></span></div>
            <div class="flex justify-between"><span class="text-slate-500">Система</span><span class="font-semibold text-slate-900" x-text="systemLabel(currentCat.systemType)"></span></div>
            <div class="flex justify-between"><span class="text-slate-500">Ковёр</span><span class="font-semibold text-slate-900 tabular-nums" x-text="`№${currentCat.assignedMat || '—'}`"></span></div>
          </div>

          <div class="flex justify-between items-center">
            <span class="text-xs text-slate-500" x-text="`Взвешено: ${categoryRegs(currentCat.id).filter(r => r.status === 'weighed_in').length} из ${categoryRegs(currentCat.id).length}`"></span>
            <div class="flex gap-2">
              <button @click="openWeighIn(currentCat.id)" class="px-3.5 py-1.5 rounded-full bg-white border border-slate-200 text-xs font-semibold">+ Взвесить</button>
              <button @click="openCreateBout(currentCat.id, 'category')" class="px-3.5 py-1.5 rounded-full bg-blue-600 text-white text-xs font-semibold">+ Схватка</button>
            </div>
          </div>

          <div class="space-y-2">
            <template x-for="r in categoryRegs(currentCat.id)" :key="r.id">
              <div class="card p-3 flex justify-between items-center text-xs gap-2">
                <div class="flex items-center gap-2.5 min-w-0">
                  <span class="w-1 h-8 rounded-full bg-rose-500 shrink-0"></span>
                  <div class="min-w-0">
                    <div class="font-semibold text-slate-900 text-sm truncate" x-text="r.athleteName || regName(r.id)"></div>
                    <div class="text-slate-500 truncate" x-text="`${r.clubName || '—'} • ${r.exactWeightKg ?? '—'} кг`"></div>
                  </div>
                </div>
                <span class="px-2.5 py-0.5 rounded-full text-[11px] font-semibold border shrink-0" :class="regStatusClass(r.status)" x-text="regStatusLabel(r.status)"></span>
              </div>
            </template>
          </div>

          <div class="space-y-2 pt-2 border-t border-slate-100">
            <div class="text-xs text-slate-500 font-medium">Схватки категории</div>
            <template x-for="b in categoryBouts(currentCat.id)" :key="b.id">
              <div class="card p-3 space-y-1.5 cursor-pointer hover:border-blue-300" @click="openJudge(b, 'category')">
                <div class="flex justify-between text-xs text-slate-500"><span x-text="`${b.roundName} • №${b.queueOrder}`"></span><span x-text="boutStatusLabel(b.status)"></span></div>
                <div class="flex justify-between text-sm">
                  <span class="font-semibold text-slate-900 truncate" x-text="boutName(b, 'red')"></span>
                  <span class="tabular-nums font-bold" x-text="`${b.redScore} : ${b.blueScore}`"></span>
                  <span class="font-semibold text-slate-900 truncate" x-text="boutName(b, 'blue')"></span>
                </div>
              </div>
            </template>
          </div>
        </main>
      </div>
    </template>

    <!-- ========================================================= -->
    <!-- 6. СОЗДАНИЕ СХВАТКИ                                       -->
    <!-- ========================================================= -->
    <template x-if="screen === 'create_bout'">
      <div class="flex-1 min-h-0 flex flex-col">
        <header class="shrink-0 bg-white border-b border-slate-200 px-3 sm:px-4 py-2.5 flex items-center justify-between">
          <button @click="cancelCreateBout()" class="text-xs text-slate-500 hover:text-slate-900">← Назад</button>
          <span class="text-xs font-semibold text-slate-700">Новая схватка</span>
        </header>
        <main class="flex-1 min-h-0 overflow-y-auto overscroll-contain p-3 sm:p-4 space-y-3">
          <div x-show="categories.length === 0" class="card p-4 text-center space-y-3 text-sm">
            <div class="text-slate-600">В турнире ещё нет категорий.</div>
            <button @click="openCreateCategory()" class="px-5 py-2.5 rounded-full bg-blue-600 text-white font-semibold text-xs">Создать категорию</button>
          </div>

          <template x-if="categories.length > 0">
            <div class="card p-3.5 sm:p-4 space-y-3 text-sm">
              <div>
                <label class="block text-xs text-slate-500 mb-1">Категория</label>
                <select x-model="newBout.categoryId" @change="onBoutCategoryChange()" class="w-full bg-slate-50 border border-slate-200 rounded-full px-4 py-2.5 text-sm">
                  <template x-for="cat in categories" :key="cat.id">
                    <option :value="cat.id" x-text="`${cat.title || categoryTitle(cat)} (взвешено: ${categoryRegs(cat.id).filter(r => r.status === 'weighed_in').length})`"></option>
                  </template>
                </select>
              </div>

              <div x-show="eligibleRegsForBout().length === 0" class="p-3 rounded-2xl bg-amber-50 border border-amber-200 text-xs text-amber-800 space-y-2">
                <div>В выбранной категории нет взвешенных участников.</div>
                <button @click="openWeighIn(newBout.categoryId)" class="px-3.5 py-1.5 rounded-full bg-white border border-amber-300 font-semibold text-amber-900">Перейти к взвешиванию</button>
              </div>

              <template x-if="eligibleRegsForBout().length > 0">
                <div class="space-y-3">
                  <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                      <label class="block text-xs text-rose-600 font-semibold mb-1">Красный угол</label>
                      <select x-model="newBout.redRegId" class="w-full bg-rose-50/50 border border-rose-200 rounded-full px-4 py-2.5 text-sm">
                        <option :value="null">— выберите участника —</option>
                        <template x-for="r in eligibleForCorner('red')" :key="r.id">
                          <option :value="r.id" x-text="`${r.athleteName || regName(r.id)} (${r.clubName || '—'}, ${r.exactWeightKg} кг)`"></option>
                        </template>
                      </select>
                    </div>
                    <div>
                      <label class="block text-xs text-blue-600 font-semibold mb-1">Синий угол</label>
                      <select x-model="newBout.blueRegId" class="w-full bg-blue-50/50 border border-blue-200 rounded-full px-4 py-2.5 text-sm">
                        <option :value="null">— выберите участника —</option>
                        <template x-for="r in eligibleForCorner('blue')" :key="r.id">
                          <option :value="r.id" x-text="`${r.athleteName || regName(r.id)} (${r.clubName || '—'}, ${r.exactWeightKg} кг)`"></option>
                        </template>
                      </select>
                    </div>
                  </div>

                  <div class="space-y-2">
                    <div class="text-xs text-slate-500">Быстрое назначение:</div>
                    <template x-for="r in eligibleRegsForBout()" :key="r.id">
                      <div class="p-2.5 rounded-2xl bg-slate-50 border border-slate-200 flex items-center justify-between gap-2 text-xs">
                        <div class="min-w-0">
                          <div class="font-semibold text-slate-900 text-sm truncate" x-text="r.athleteName || regName(r.id)"></div>
                          <div class="text-slate-500 truncate" x-text="`${r.clubName || '—'} • ${r.exactWeightKg} кг`"></div>
                        </div>
                        <div class="flex gap-1.5 shrink-0">
                          <button type="button" @click="assignCorner('red', r.id)" :class="newBout.redRegId === r.id ? 'bg-rose-600 text-white border-rose-600' : 'bg-white text-rose-600 border-rose-200 hover:bg-rose-50'" class="px-3 py-1.5 rounded-full border font-semibold transition">Красный</button>
                          <button type="button" @click="assignCorner('blue', r.id)" :class="newBout.blueRegId === r.id ? 'bg-blue-600 text-white border-blue-600' : 'bg-white text-blue-600 border-blue-200 hover:bg-blue-50'" class="px-3 py-1.5 rounded-full border font-semibold transition">Синий</button>
                        </div>
                      </div>
                    </template>
                  </div>
                </div>
              </template>

              <div class="grid grid-cols-2 gap-3">
                <div>
                  <label class="block text-xs text-slate-500 mb-1">Раунд</label>
                  <select x-model="newBout.roundName" class="w-full bg-slate-50 border border-slate-200 rounded-full px-4 py-2.5 text-sm">
                    <option value="1/4">1/4</option><option value="1/2">1/2</option><option value="Финал">Финал</option>
                    <option value="Круг 1">Круг 1</option><option value="Круг 2">Круг 2</option><option value="Круг 3">Круг 3</option>
                  </select>
                </div>
                <div>
                  <label class="block text-xs text-slate-500 mb-1">Ковёр</label>
                  <input x-model.number="newBout.matNumber" type="number" min="1" class="w-full bg-slate-50 border border-slate-200 rounded-full px-4 py-2.5 tabular-nums" />
                </div>
              </div>
              <div>
                <label class="block text-xs text-slate-500 mb-1">Номер в очереди</label>
                <input x-model.number="newBout.queueOrder" type="number" min="1" class="w-full bg-slate-50 border border-slate-200 rounded-full px-4 py-2.5 tabular-nums" />
              </div>

              <div x-show="boutError" class="p-3 rounded-2xl bg-rose-50 border border-rose-200 text-xs text-rose-700" x-text="boutError"></div>

              <button @click="createBout()" class="w-full px-6 py-2.5 rounded-full bg-blue-600 hover:bg-blue-700 text-white font-semibold text-sm">Создать схватку</button>
            </div>
          </template>
        </main>
      </div>
    </template>

    <!-- ========================================================= -->
    <!-- 7. ПУЛЬТ СУДЬИ                                            -->
    <!-- ========================================================= -->
    <template x-if="screen === 'judge' && judgeBout">
      <div class="flex-1 min-h-0 flex flex-col">
        <header class="shrink-0 bg-white border-b border-slate-200 px-3 sm:px-4 py-2.5 flex items-center justify-between gap-2">
          <div class="flex items-center gap-2 min-w-0">
            <button @click="closeJudge()" class="w-8 h-8 rounded-full bg-slate-100 flex items-center justify-center text-slate-600 shrink-0">←</button>
            <span class="px-2.5 py-1 rounded-full bg-slate-100 border border-slate-200 text-[11px] font-bold text-slate-800 shrink-0">ФИАС</span>
            <span class="text-xs text-slate-500 truncate hidden sm:inline" x-text="`${judgeBout.roundName} • №${judgeBout.queueOrder}`"></span>
          </div>
          <div class="flex items-center gap-2 shrink-0">
            <span class="px-2.5 py-1 rounded-xl bg-slate-100 border border-slate-200 text-[11px] font-semibold text-slate-800" x-text="boutStatusLabel(judgeBout.status)"></span>
            <button @click="resetJudge()" class="px-3 py-1.5 rounded-full bg-white hover:bg-slate-50 border border-slate-200 text-[11px] font-semibold text-slate-700">Сброс</button>
          </div>
        </header>

        <main class="flex-1 min-h-0 overflow-y-auto overscroll-contain p-3 sm:p-4 space-y-3">
          <!-- Табло -->
          <div class="card p-3 sm:p-4 space-y-2.5">
            <div class="grid grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)] items-center gap-2 sm:gap-4">
              <div class="flex items-start gap-2 min-w-0">
                <span class="w-1 h-16 sm:h-20 rounded-full bg-rose-500 mt-0.5 shrink-0"></span>
                <div class="min-w-0 space-y-0.5">
                  <div class="flex items-center gap-1.5 flex-wrap">
                    <span class="text-[11px] font-semibold text-rose-500">Красный</span>
                    <span class="px-1.5 py-0.5 rounded-full bg-slate-100 text-slate-700 text-[10px] font-medium" x-text="`КО: ${koCount('red')}`"></span>
                  </div>
                  <div class="text-xs font-medium text-slate-600 truncate" x-text="judgeRedName"></div>
                  <div class="text-2xl sm:text-3xl font-bold text-slate-900 tabular-nums leading-none" x-text="judgeBout.redScore"></div>
                  <div class="text-[10px] text-slate-500 flex flex-wrap gap-x-1.5 leading-tight">
                    <span x-text="`П:${judgeBout.redWarnings}`"></span>
                    <span x-text="`О:${judgeBout.redRemarks}`"></span>
                    <span x-text="`А:${judgeBout.redActivity}`"></span>
                    <span x-text="`Уд:${judgeBout.redHoldPoints}`"></span>
                  </div>
                </div>
              </div>

              <div class="text-center space-y-1">
                <div class="text-[10px] text-slate-500 font-medium">Основное время</div>
                <div class="text-3xl sm:text-4xl font-bold text-slate-900 tabular-nums leading-none" x-text="formatTime(remainingSec)"></div>
                <button @click="toggleTimer()"
                        class="px-4 sm:px-5 py-1.5 rounded-full bg-blue-600 hover:bg-blue-700 text-white font-semibold text-[11px] shadow-sm">
                  <span x-text="timerRunning ? '❚❚ Пауза' : '▶ Время'"></span>
                </button>
              </div>

              <div class="flex items-start justify-end gap-2 min-w-0 text-right">
                <div class="min-w-0 space-y-0.5">
                  <div class="flex items-center justify-end gap-1.5 flex-wrap">
                    <span class="px-1.5 py-0.5 rounded-full bg-slate-100 text-slate-700 text-[10px] font-medium" x-text="`КО: ${koCount('blue')}`"></span>
                    <span class="text-[11px] font-semibold text-blue-600">Синий</span>
                  </div>
                  <div class="text-xs font-medium text-slate-600 truncate" x-text="judgeBlueName"></div>
                  <div class="text-2xl sm:text-3xl font-bold text-slate-900 tabular-nums leading-none" x-text="judgeBout.blueScore"></div>
                  <div class="text-[10px] text-slate-500 flex justify-end flex-wrap gap-x-1.5 leading-tight">
                    <span x-text="`Уд:${judgeBout.blueHoldPoints}`"></span>
                    <span x-text="`А:${judgeBout.blueActivity}`"></span>
                    <span x-text="`О:${judgeBout.blueRemarks}`"></span>
                    <span x-text="`П:${judgeBout.blueWarnings}`"></span>
                  </div>
                </div>
                <span class="w-1 h-16 sm:h-20 rounded-full bg-blue-600 mt-0.5 shrink-0"></span>
              </div>
            </div>
          </div>

          <div class="card px-3 sm:px-4 py-2.5 flex flex-wrap items-center justify-between gap-1.5 text-xs sm:text-sm">
            <span class="text-slate-600">Вердикт: <span class="font-semibold text-slate-900" x-text="judgeState?.verdict?.text || '—'"></span></span>
            <span class="font-semibold text-slate-900 tabular-nums" x-text="`Очки: ${judgeState?.classPoints?.red ?? 0} : ${judgeState?.classPoints?.blue ?? 0}`"></span>
          </div>

          <!-- 3 таймера -->
          <div class="grid grid-cols-1 sm:grid-cols-3 gap-2.5">
            <div class="card p-3 space-y-2">
              <div class="flex justify-between text-[11px]">
                <span class="text-slate-500 font-medium">Удержание (10/20 с)</span>
                <span class="font-bold text-slate-900 tabular-nums" x-text="holdSec.toFixed(1).replace('.', ',') + ' с'"></span>
              </div>
              <div class="w-full h-1.5 bg-slate-100 rounded-full overflow-hidden"><div class="h-full bg-blue-600 rounded-full" :style="`width: ${Math.min(100, (holdSec / 20) * 100)}%`"></div></div>
              <div class="grid grid-cols-2 gap-2">
                <button @click="startHold('red')" class="h-8 rounded-full bg-white hover:bg-rose-50 border border-slate-200 text-[11px] font-medium text-slate-800">Красн.</button>
                <button @click="startHold('blue')" class="h-8 rounded-full bg-white hover:bg-blue-50 border border-slate-200 text-[11px] font-medium text-slate-800">Синий</button>
              </div>
            </div>
            <div class="card p-3 space-y-2">
              <div class="flex justify-between text-[11px]">
                <span class="text-slate-500 font-medium">Болевой (60 с)</span>
                <span class="font-bold text-slate-900 tabular-nums" x-text="subSec.toFixed(1).replace('.', ',') + ' с'"></span>
              </div>
              <div class="w-full h-1.5 bg-slate-100 rounded-full overflow-hidden"><div class="h-full bg-rose-500 rounded-full" :style="`width: ${(subSec / 60) * 100}%`"></div></div>
              <div class="grid grid-cols-2 gap-2">
                <button @click="toggleSub('red')" class="h-8 rounded-full bg-white hover:bg-rose-50 border border-slate-200 text-[11px] font-medium text-slate-800">Красн.</button>
                <button @click="toggleSub('blue')" class="h-8 rounded-full bg-white hover:bg-blue-50 border border-slate-200 text-[11px] font-medium text-slate-800">Синий</button>
              </div>
            </div>
            <div class="card p-3 space-y-2">
              <div class="flex justify-between text-[11px]">
                <span class="text-slate-500 font-medium">Врач (2:00)</span>
                <span class="font-bold text-slate-900 tabular-nums" x-text="`${formatTime(judgeBout.medicalRedSeconds)} / ${formatTime(judgeBout.medicalBlueSeconds)}`"></span>
              </div>
              <div class="grid grid-cols-2 gap-2">
                <div class="w-full h-1.5 bg-slate-100 rounded-full overflow-hidden"><div class="h-full bg-rose-500 rounded-full" :style="`width: ${(judgeBout.medicalRedSeconds / 120) * 100}%`"></div></div>
                <div class="w-full h-1.5 bg-slate-100 rounded-full overflow-hidden"><div class="h-full bg-blue-600 rounded-full" :style="`width: ${(judgeBout.medicalBlueSeconds / 120) * 100}%`"></div></div>
              </div>
              <div class="grid grid-cols-2 gap-2">
                <button @click="deductMedical('red')" class="h-8 rounded-full bg-white hover:bg-rose-50 border border-slate-200 text-[11px] font-medium text-slate-800">Врач Кр.</button>
                <button @click="deductMedical('blue')" class="h-8 rounded-full bg-white hover:bg-blue-50 border border-slate-200 text-[11px] font-medium text-slate-800">Врач Син.</button>
              </div>
            </div>
          </div>

          <!-- Действия -->
          <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
            <div class="space-y-2">
              <div class="flex justify-between text-xs px-1">
                <span class="font-semibold text-rose-500">Действия: Красный угол</span>
                <span class="text-slate-500 tabular-nums" x-text="`Уд: ${judgeBout.redHoldPoints}/4`"></span>
              </div>
              <div class="grid grid-cols-3 gap-1.5">
                <button @click="addScore('red', 4)" class="min-h-[44px] px-2 rounded-full bg-white hover:border-rose-300 hover:bg-rose-50/50 border border-slate-200 text-slate-900 font-semibold text-xs whitespace-nowrap">+4 балла</button>
                <button @click="addScore('red', 2)" class="min-h-[44px] px-2 rounded-full bg-white hover:border-rose-300 hover:bg-rose-50/50 border border-slate-200 text-slate-900 font-semibold text-xs whitespace-nowrap">+2 балла</button>
                <button @click="addScore('red', 1)" class="min-h-[44px] px-2 rounded-full bg-white hover:border-rose-300 hover:bg-rose-50/50 border border-slate-200 text-slate-900 font-semibold text-xs whitespace-nowrap">+1 балл</button>
                <button @click="addWarning('red')" class="min-h-[40px] px-2 rounded-full bg-slate-100/80 text-slate-700 font-medium text-xs" x-text="`П (${judgeBout.redWarnings})`"></button>
                <button @click="addAux('red', 'o')" class="min-h-[40px] px-2 rounded-full bg-slate-100/80 text-slate-700 font-medium text-xs" x-text="`О (${judgeBout.redRemarks})`"></button>
                <button @click="addAux('red', 'a')" class="min-h-[40px] px-2 rounded-full bg-slate-100/80 text-slate-700 font-medium text-xs" x-text="`А (${judgeBout.redActivity})`"></button>
                <button @click="finishWin('red', 'Чистый')" class="min-h-[40px] px-2 rounded-full bg-slate-100/80 text-slate-700 font-medium text-xs">Чистый</button>
                <button @click="finishWin('red', 'Болевой')" class="min-h-[40px] px-2 rounded-full bg-slate-100/80 text-slate-700 font-medium text-xs">Болевой</button>
                <button @click="finishWin('red', 'Снятие')" class="min-h-[40px] px-2 rounded-full bg-slate-100/80 text-slate-700 font-medium text-xs">Снятие</button>
              </div>
            </div>
            <div class="space-y-2">
              <div class="flex justify-between text-xs px-1">
                <span class="font-semibold text-blue-600">Действия: Синий угол</span>
                <span class="text-slate-500 tabular-nums" x-text="`Уд: ${judgeBout.blueHoldPoints}/4`"></span>
              </div>
              <div class="grid grid-cols-3 gap-1.5">
                <button @click="addScore('blue', 4)" class="min-h-[44px] px-2 rounded-full bg-white hover:border-blue-300 hover:bg-blue-50/50 border border-slate-200 text-slate-900 font-semibold text-xs whitespace-nowrap">+4 балла</button>
                <button @click="addScore('blue', 2)" class="min-h-[44px] px-2 rounded-full bg-white hover:border-blue-300 hover:bg-blue-50/50 border border-slate-200 text-slate-900 font-semibold text-xs whitespace-nowrap">+2 балла</button>
                <button @click="addScore('blue', 1)" class="min-h-[44px] px-2 rounded-full bg-white hover:border-blue-300 hover:bg-blue-50/50 border border-slate-200 text-slate-900 font-semibold text-xs whitespace-nowrap">+1 балл</button>
                <button @click="addWarning('blue')" class="min-h-[40px] px-2 rounded-full bg-slate-100/80 text-slate-700 font-medium text-xs" x-text="`П (${judgeBout.blueWarnings})`"></button>
                <button @click="addAux('blue', 'o')" class="min-h-[40px] px-2 rounded-full bg-slate-100/80 text-slate-700 font-medium text-xs" x-text="`О (${judgeBout.blueRemarks})`"></button>
                <button @click="addAux('blue', 'a')" class="min-h-[40px] px-2 rounded-full bg-slate-100/80 text-slate-700 font-medium text-xs" x-text="`А (${judgeBout.blueActivity})`"></button>
                <button @click="finishWin('blue', 'Чистый')" class="min-h-[40px] px-2 rounded-full bg-slate-100/80 text-slate-700 font-medium text-xs">Чистый</button>
                <button @click="finishWin('blue', 'Болевой')" class="min-h-[40px] px-2 rounded-full bg-slate-100/80 text-slate-700 font-medium text-xs">Болевой</button>
                <button @click="finishWin('blue', 'Снятие')" class="min-h-[40px] px-2 rounded-full bg-slate-100/80 text-slate-700 font-medium text-xs">Снятие</button>
              </div>
            </div>
          </div>

          <!-- Журнал -->
          <div class="card p-3 sm:p-4 space-y-2.5">
            <div class="flex justify-between items-center gap-2 text-xs">
              <span class="text-slate-500 font-medium" x-text="`Журнал событий протокола (${(judgeState?.activeEvents || []).length})`"></span>
              <button @click="undoLast()" class="px-3 py-1 rounded-full bg-white hover:bg-slate-50 border border-slate-200 text-slate-700 font-semibold shrink-0">Отменить последнее</button>
            </div>
            <div class="divide-y divide-slate-100 text-xs">
              <template x-for="ev in (judgeState?.activeEvents || []).slice().reverse()" :key="ev.id">
                <div class="py-2 flex items-center justify-between gap-2">
                  <div class="flex items-center gap-2 min-w-0">
                    <span class="text-slate-400 tabular-nums shrink-0" x-text="formatTime(ev.boutSecond)"></span>
                    <span class="w-2 h-2 rounded-full shrink-0" :class="ev.corner === 'red' ? 'bg-rose-400' : 'bg-blue-500'"></span>
                    <span class="font-semibold shrink-0" :class="ev.corner === 'red' ? 'text-rose-600' : 'text-blue-700'" x-text="ev.corner === 'red' ? 'Красный' : 'Синий'"></span>
                    <span class="text-slate-600 truncate" x-text="eventLabel(ev)"></span>
                  </div>
                  <span class="px-2 py-0.5 rounded-full text-[11px] font-semibold shrink-0"
                        :class="ev.corner === 'red' ? 'bg-rose-50 text-rose-600 border border-rose-200/70' : 'bg-blue-50 text-blue-600 border border-blue-200/70'"
                        x-text="eventPill(ev)"></span>
                </div>
              </template>
            </div>
          </div>
        </main>
      </div>
    </template>

    <!-- ========================================================= -->
    <!-- 8. ВЗВЕШИВАНИЕ                                            -->
    <!-- ========================================================= -->
    <template x-if="screen === 'weigh_in'">
      <div class="flex-1 min-h-0 flex flex-col">
        <header class="shrink-0 bg-white border-b border-slate-200 px-3 sm:px-4 py-2.5 flex items-center justify-between">
          <button @click="screen = 'tournament'; tournamentTab = 'categories'" class="text-xs text-slate-500 hover:text-slate-900">← К турниру</button>
          <span class="text-xs font-semibold text-slate-700">Взвешивание</span>
        </header>
        <main class="flex-1 min-h-0 overflow-y-auto overscroll-contain p-3 sm:p-4 space-y-3">
          <div x-show="categories.length === 0" class="card p-4 text-center space-y-3 text-sm">
            <div class="text-slate-600">Сначала создайте категорию.</div>
            <button @click="openCreateCategory()" class="px-5 py-2.5 rounded-full bg-blue-600 text-white font-semibold text-xs">Создать категорию</button>
          </div>

          <template x-if="categories.length > 0">
            <div class="card p-3.5 space-y-3 text-sm">
              <div>
                <label class="block text-xs text-slate-500 mb-1">Категория</label>
                <select x-model="newReg.categoryId" class="w-full bg-slate-50 border border-slate-200 rounded-full px-4 py-2.5 text-sm">
                  <template x-for="cat in categories" :key="cat.id">
                    <option :value="cat.id" x-text="cat.title || categoryTitle(cat)"></option>
                  </template>
                </select>
              </div>
              <div>
                <label class="block text-xs text-slate-500 mb-1">ФИО спортсмена</label>
                <input x-model="newReg.name" type="text" placeholder="Иванов Артём" class="w-full bg-slate-50 border border-slate-200 rounded-full px-4 py-2.5" />
              </div>
              <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                  <label class="block text-xs text-slate-500 mb-1">Дата рождения</label>
                  <input x-model="newReg.birthDate" type="date" class="w-full bg-slate-50 border border-slate-200 rounded-full px-4 py-2.5" />
                </div>
                <div>
                  <label class="block text-xs text-slate-500 mb-1">Клуб</label>
                  <input x-model="newReg.club" type="text" placeholder="СК Самбо-70" class="w-full bg-slate-50 border border-slate-200 rounded-full px-4 py-2.5" />
                </div>
              </div>
              <div>
                <label class="block text-xs text-slate-500 mb-1">Вес (кг)</label>
                <input x-model.number="newReg.weight" type="number" step="0.05" placeholder="37.85" class="w-full bg-slate-50 border border-slate-200 rounded-full px-4 py-2.5 tabular-nums" />
              </div>
              <div class="text-xs p-3 rounded-2xl border"
                   :class="weightCheck().ok ? 'bg-emerald-50 border-emerald-200 text-emerald-800' : 'bg-amber-50 border-amber-200 text-amber-800'">
                <span x-text="weightCheck().message"></span>
              </div>
              <button @click="addRegistration()" class="w-full px-6 py-2.5 rounded-full bg-blue-600 hover:bg-blue-700 text-white font-semibold text-sm">Подтвердить взвешивание</button>
            </div>
          </template>
        </main>
      </div>
    </template>

    <!-- ========================================================= -->
    <!-- 9. СОЗДАНИЕ ТУРНИРА                                       -->
    <!-- ========================================================= -->
    <template x-if="screen === 'create'">
      <div class="flex-1 min-h-0 flex flex-col">
        <header class="shrink-0 bg-white border-b border-slate-200 px-3 sm:px-4 py-2.5 flex items-center justify-between">
          <button @click="screen = 'home'" class="text-xs text-slate-500 hover:text-slate-900">← Назад</button>
          <span class="text-xs font-semibold text-slate-700">Новый турнир</span>
        </header>
        <main class="flex-1 min-h-0 overflow-y-auto overscroll-contain p-3 sm:p-4 space-y-3">
          <div class="card p-3.5 sm:p-4 space-y-3 text-sm">
            <div><label class="block text-xs text-slate-500 mb-1">Название</label><input x-model="newT.title" type="text" placeholder="Кубок клуба по самбо" class="w-full bg-slate-50 border border-slate-200 rounded-full px-4 py-2.5" /></div>
            <div class="grid grid-cols-2 gap-3">
              <div><label class="block text-xs text-slate-500 mb-1">Дата</label><input x-model="newT.eventDate" type="date" class="w-full bg-slate-50 border border-slate-200 rounded-full px-4 py-2.5" /></div>
              <div><label class="block text-xs text-slate-500 mb-1">Ковров</label><input x-model.number="newT.mats" type="number" min="1" max="20" class="w-full bg-slate-50 border border-slate-200 rounded-full px-4 py-2.5 tabular-nums" /></div>
            </div>
            <div><label class="block text-xs text-slate-500 mb-1">Место проведения</label><input x-model="newT.location" type="text" placeholder="ФОК Борец, Москва" class="w-full bg-slate-50 border border-slate-200 rounded-full px-4 py-2.5" /></div>
            <div class="space-y-2 pt-1">
              <label class="block text-xs text-slate-500">Фон тайла и шапки</label>
              <div class="relative h-28 rounded-2xl overflow-hidden border border-slate-200 bg-slate-50">
                <div class="absolute inset-0 bg-cover bg-center" :style="{ backgroundImage: 'url(' + JSON.stringify(newCoverPreview) + ')' }"></div>
                <div class="absolute inset-0 bg-gradient-to-r from-white/95 via-white/85 to-white/55"></div>
                <div class="relative z-10 p-3 h-full flex flex-col justify-end">
                  <div class="text-[10px] font-bold text-rose-500 uppercase" x-text="newT.eventDate || 'Дата'"></div>
                  <div class="text-sm font-bold text-slate-900 truncate" x-text="newT.title || 'Название турнира'"></div>
                </div>
              </div>
              <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                <label class="inline-flex items-center justify-center px-3 py-2 rounded-full bg-white hover:bg-slate-50 border border-slate-200 text-xs font-semibold text-slate-800 cursor-pointer">
                  Загрузить изображение
                  <input type="file" accept="image/*" class="hidden" @change="onCoverFile($event)" />
                </label>
                <button type="button" @click="newT.patternSeed = randomSeed(); newT.preview = ''; newT.coverFile = null;" class="px-3 py-2 rounded-full bg-white hover:bg-slate-50 border border-slate-200 text-xs font-semibold text-slate-800">Другой SVG-паттерн</button>
              </div>
              <input x-model.trim="newT.coverUrl" type="url" placeholder="или ссылка на изображение (https://...)" class="w-full bg-slate-50 border border-slate-200 rounded-full px-4 py-2 text-xs" />
            </div>
            <button @click="createTournament()" class="w-full px-6 py-2.5 rounded-full bg-blue-600 hover:bg-blue-700 text-white font-semibold text-sm">Создать турнир</button>
          </div>
        </main>
      </div>
    </template>

    <!-- ========================================================= -->
    <!-- 10. ВХОД                                                   -->
    <!-- ========================================================= -->
    <template x-if="screen === 'login'">
      <div class="flex-1 min-h-0 flex flex-col">
        <header class="shrink-0 bg-white border-b border-slate-200 px-3 sm:px-4 py-2.5 flex items-center justify-between">
          <button @click="screen = 'home'" class="text-xs text-slate-500 hover:text-slate-900">← На главную</button>
          <span class="text-xs font-semibold text-slate-700">Вход</span>
        </header>
        <main class="flex-1 min-h-0 overflow-y-auto overscroll-contain p-3 sm:p-4 space-y-3">
          <div class="card p-3.5 space-y-2 text-xs">
            <label class="block text-slate-500">API Base URL</label>
            <input x-model="apiBase" @change="saveApiBase()" type="text" class="w-full bg-slate-50 border border-slate-200 rounded-full px-4 py-2 text-slate-900" />
          </div>

          <div x-show="user" class="card p-3.5 space-y-2 text-sm">
            <div class="font-semibold text-slate-900" x-text="user?.fullName || 'Пользователь'"></div>
            <div class="text-xs text-slate-500" x-text="`Роль: ${user?.globalRole || '—'}`"></div>
            <button @click="logout()" class="w-full py-2.5 rounded-full bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-medium">Выйти</button>
          </div>

          <div class="card p-3.5 space-y-3 text-sm">
            <div class="grid grid-cols-2 gap-2 text-xs">
              <button @click="loginMode = 'participant'" :class="loginMode === 'participant' ? 'bg-blue-600 text-white font-semibold' : 'bg-slate-100 text-slate-600'" class="py-2.5 rounded-full">Участник / Тренер</button>
              <button @click="loginMode = 'staff'" :class="loginMode === 'staff' ? 'bg-rose-600 text-white font-semibold' : 'bg-slate-100 text-slate-600'" class="py-2.5 rounded-full">Судья / PIN</button>
            </div>

            <div x-show="loginMode === 'participant'" class="space-y-3">
              <input x-model="loginPhone" type="text" placeholder="+7 999 123-45-67 или Telegram" class="w-full bg-slate-50 border border-slate-200 rounded-full px-4 py-2.5" />
              <button @click="sendOtp()" class="w-full px-6 py-2.5 rounded-full bg-blue-600 hover:bg-blue-700 text-white font-semibold text-sm">Получить код</button>
              <template x-if="otpSent">
                <div class="space-y-3">
                  <input x-model="otpCode" type="text" maxlength="6" placeholder="Код из лога сервера" class="w-full bg-slate-50 border border-slate-200 rounded-full px-4 py-2.5 text-center text-xl tracking-widest font-bold tabular-nums" />
                  <button @click="verifyOtp()" class="w-full px-6 py-2.5 rounded-full bg-blue-600 hover:bg-blue-700 text-white font-semibold text-sm">Войти</button>
                </div>
              </template>
            </div>

            <div x-show="loginMode === 'staff'" class="space-y-3">
              <select x-model="loginTournamentId" class="w-full bg-slate-50 border border-slate-200 rounded-full px-4 py-2.5 text-sm">
                <template x-for="t in tournaments" :key="t.id"><option :value="t.id" x-text="t.title"></option></template>
              </select>
              <input x-model="staffPin" type="text" maxlength="6" placeholder="PIN (1111)" class="w-full bg-slate-50 border border-slate-200 rounded-full px-4 py-2.5 text-center text-xl tracking-widest font-bold tabular-nums" />
              <button @click="staffLogin()" class="w-full px-6 py-2.5 rounded-full bg-rose-600 hover:bg-rose-700 text-white font-semibold text-sm">Войти на пульт ковра</button>
            </div>

            <button @click="screen = 'home'" class="w-full py-2.5 rounded-full bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-medium">Продолжить как гость</button>
          </div>
        </main>
      </div>
    </template>

    <!-- ========================================================= -->
    <!-- 11. МОЙ ТРЕКЕР                                            -->
    <!-- ========================================================= -->
    <template x-if="screen === 'tracker'">
      <div class="flex-1 min-h-0 flex flex-col">
        <header class="shrink-0 bg-white border-b border-slate-200 px-3 sm:px-4 py-2.5 flex items-center justify-between">
          <span class="text-sm font-bold text-slate-900">Мой трекер</span>
          <span class="px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-amber-50 text-amber-700 border border-amber-200" x-text="trackerData ? trackerStatusLabel(trackerData.status) : '—'"></span>
        </header>
        <main class="flex-1 min-h-0 overflow-y-auto overscroll-contain p-3 sm:p-4 space-y-3">
          <div class="card p-3.5 space-y-3 text-xs">
            <div>
              <label class="block text-slate-500 mb-1">Турнир</label>
              <select x-model="trackerTournamentId" class="w-full bg-slate-50 border border-slate-200 rounded-full px-4 py-2.5 text-sm">
                <template x-for="t in tournaments" :key="t.id"><option :value="t.id" x-text="t.title"></option></template>
              </select>
            </div>
            <div>
              <label class="block text-slate-500 mb-1">ID заявки (registrationId)</label>
              <input x-model="trackerRegId" type="text" placeholder="UUID" class="w-full bg-slate-50 border border-slate-200 rounded-full px-4 py-2.5" />
            </div>
            <button @click="loadTracker()" class="w-full px-6 py-2.5 rounded-full bg-blue-600 text-white font-semibold text-sm">Показать статус</button>
          </div>

          <div x-show="trackerData" class="card p-3.5 space-y-2 text-xs">
            <div class="text-slate-500" x-text="trackerData?.categoryTitle"></div>
            <div class="text-lg font-bold text-slate-900" x-text="trackerData?.athleteName"></div>
            <div class="flex justify-between">
              <span x-text="`Ковёр №${trackerData?.matNumber ?? '—'}`"></span>
              <span x-text="trackerData?.status"></span>
            </div>
            <div class="p-3 rounded-2xl bg-slate-50 border border-slate-200 flex justify-between">
              <div>
                <div class="text-slate-500">Ваш угол</div>
                <div class="font-bold text-sm" :class="trackerData?.corner === 'red' ? 'text-rose-600' : 'text-blue-600'" x-text="trackerData?.corner === 'red' ? 'КРАСНЫЙ' : (trackerData?.corner === 'blue' ? 'СИНИЙ' : '—')"></div>
              </div>
              <div class="text-right">
                <div class="text-slate-500">Соперник</div>
                <div class="font-bold text-sm text-slate-900" x-text="trackerData?.opponentName || '—'"></div>
              </div>
            </div>
            <div class="text-slate-500" x-text="trackerHint()"></div>
          </div>
        </main>
      </div>
    </template>

    <!-- НИЖНЯЯ ПАНЕЛЬ -->
    <nav class="shrink-0 mt-auto bg-white/95 backdrop-blur border-t border-slate-200 px-1 pt-2 pb-[max(0.5rem,env(safe-area-inset-bottom))] grid grid-cols-5">
      <button @click="screen = 'home'" class="flex flex-col items-center gap-1 text-[10px] py-0.5" :class="screen === 'home' || screen === 'tournament' ? 'text-blue-600 font-semibold' : 'text-slate-500'">
        <span class="w-8 h-8 rotate-45 rounded-lg border flex items-center justify-center" :class="screen === 'home' || screen === 'tournament' ? 'bg-blue-50 border-blue-300' : 'bg-slate-50 border-slate-200'"><span class="-rotate-45 text-xs">🏆</span></span>
        Турниры
      </button>
      <button @click="openJudgeFromNav()" class="flex flex-col items-center gap-1 text-[10px] py-0.5" :class="screen === 'judge' ? 'text-rose-600 font-semibold' : 'text-slate-500'">
        <span class="w-8 h-8 rotate-45 rounded-lg border flex items-center justify-center" :class="screen === 'judge' ? 'bg-rose-50 border-rose-300' : 'bg-slate-50 border-slate-200'"><span class="-rotate-45 text-xs">⏱</span></span>
        Судья
      </button>
      <button @click="openTracker()" class="flex flex-col items-center gap-1 text-[10px] py-0.5" :class="screen === 'tracker' ? 'text-emerald-600 font-semibold' : 'text-slate-500'">
        <span class="w-8 h-8 rotate-45 rounded-lg border flex items-center justify-center" :class="screen === 'tracker' ? 'bg-emerald-50 border-emerald-300' : 'bg-slate-50 border-slate-200'"><span class="-rotate-45 text-xs">🏅</span></span>
        Трекер
      </button>
      <button @click="openBracket()" class="flex flex-col items-center gap-1 text-[10px] py-0.5" :class="screen === 'bracket' ? 'text-blue-600 font-semibold' : 'text-slate-500'">
        <span class="w-8 h-8 rotate-45 rounded-lg border flex items-center justify-center" :class="screen === 'bracket' ? 'bg-blue-50 border-blue-300' : 'bg-slate-50 border-slate-200'"><span class="-rotate-45 text-xs">🌿</span></span>
        Сетки
      </button>
      <button @click="screen = 'login'" class="flex flex-col items-center gap-1 text-[10px] py-0.5" :class="screen === 'login' ? 'text-slate-900 font-semibold' : 'text-slate-500'">
        <span class="w-8 h-8 rotate-45 rounded-lg border flex items-center justify-center" :class="screen === 'login' ? 'bg-slate-100 border-slate-300' : 'bg-slate-50 border-slate-200'"><span class="-rotate-45 text-xs">👤</span></span>
        Вход
      </button>
    </nav>
  </div>

  <script>
    // ===== Генератор SVG-паттерна (как раньше) =====
    const patternCache = new Map();
    function hashStr(str) { let h = 2166136261 >>> 0; for (let i = 0; i < str.length; i++) { h ^= str.charCodeAt(i); h = Math.imul(h, 16777619); } return h >>> 0; }
    function mulberry32(seed) { let a = seed >>> 0; return function () { a |= 0; a = (a + 0x6D2B79F5) | 0; let t = Math.imul(a ^ (a >>> 15), 1 | a); t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t; return ((t ^ (t >>> 14)) >>> 0) / 4294967296; }; }
    function generatePatternDataUri(seedRaw) {
      const seed = String(seedRaw || 'sambo');
      if (patternCache.has(seed)) return patternCache.get(seed);
      const rand = mulberry32(hashStr(seed));
      const W = 420, H = 160;
      const palette = ['#2563eb', '#e11d48', '#059669', '#f59e0b', '#64748b'];
      const pick = () => palette[Math.floor(rand() * palette.length)];
      const parts = [`<rect width="${W}" height="${H}" fill="#f8fafc"/>`];
      for (let i = 0; i < 4; i++) { const cx = 40 + rand() * (W - 80), cy = 20 + rand() * (H - 40), r = 35 + rand() * 55, col = pick();
        parts.push(`<circle cx="${cx.toFixed(1)}" cy="${cy.toFixed(1)}" r="${r.toFixed(1)}" fill="${col}" fill-opacity="${(0.03 + rand() * 0.04).toFixed(3)}" stroke="${col}" stroke-opacity="${(0.08 + rand() * 0.06).toFixed(3)}" stroke-width="${(1 + rand() * 1.5).toFixed(2)}"/>`); }
      for (let i = 0; i < 11; i++) { const col = pick(), x1 = -20 + rand() * (W + 40), y1 = -10 + rand() * (H + 20);
        const angle = (rand() > 0.5 ? 1 : -1) * (Math.PI / 6 + rand() * (Math.PI / 3)), len = 80 + rand() * 180;
        parts.push(`<line x1="${x1.toFixed(1)}" y1="${y1.toFixed(1)}" x2="${(x1 + Math.cos(angle) * len).toFixed(1)}" y2="${(y1 + Math.sin(angle) * len).toFixed(1)}" stroke="${col}" stroke-opacity="${(0.08 + rand() * 0.12).toFixed(3)}" stroke-width="${(1 + rand() * 1.2).toFixed(2)}" stroke-linecap="round"/>`); }
      for (let i = 0; i < 13; i++) { const size = 14 + rand() * 34, x = 15 + rand() * (W - 30 - size), y = 12 + rand() * (H - 24 - size), col = pick();
        const isDiamond = rand() > 0.42, rot = isDiamond ? 45 : (rand() > 0.7 ? 90 : 0), cx = x + size / 2, cy = y + size / 2, fillOp = rand() > 0.45 ? (0.04 + rand() * 0.07).toFixed(3) : '0';
        parts.push(`<rect x="${(x - cx).toFixed(1)}" y="${(y - cy).toFixed(1)}" width="${size.toFixed(1)}" height="${size.toFixed(1)}" rx="${(isDiamond ? 2 : 4).toFixed(1)}" fill="${col}" fill-opacity="${fillOp}" stroke="${col}" stroke-opacity="${(0.12 + rand() * 0.16).toFixed(3)}" stroke-width="${(1.2 + rand() * 1.4).toFixed(2)}" transform="translate(${cx.toFixed(1)} ${cy.toFixed(1)}) rotate(${rot})"/>`); }
      for (let i = 0; i < 8; i++) { const cx = 20 + rand() * (W - 40), cy = 15 + rand() * (H - 30), r = 8 + rand() * 28, col = pick(), ring = rand() > 0.45;
        parts.push(`<circle cx="${cx.toFixed(1)}" cy="${cy.toFixed(1)}" r="${r.toFixed(1)}" fill="${ring ? 'none' : col}" fill-opacity="${ring ? '0' : (0.04 + rand() * 0.06).toFixed(3)}" stroke="${col}" stroke-opacity="${(0.14 + rand() * 0.16).toFixed(3)}" stroke-width="${(1.2 + rand() * 1.5).toFixed(2)}"/>`); }
      const svg = `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${W} ${H}" width="${W}" height="${H}">${parts.join('')}</svg>`;
      const uri = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(svg);
      patternCache.set(seed, uri);
      return uri;
    }

    // ===== Alpine App =====
    function samboApp() {
      return {
        apiBase: localStorage.getItem('sambo_api_base') || 'http://localhost:8080/api/v1',
        token: localStorage.getItem('sambo_token') || null,
        refreshToken: localStorage.getItem('sambo_refresh') || null,
        user: JSON.parse(localStorage.getItem('sambo_user') || 'null'),
        staffContext: JSON.parse(localStorage.getItem('sambo_staff') || 'null'),

        screen: 'home',
        loading: false,
        errorMsg: '',
        toastMsg: '',

        search: '',
        filterStatus: 'Все',
        tournamentTab: 'info',
        bracketMode: 'olympic',
        bracketCategoryId: null,
        loginMode: 'participant',
        loginPhone: '',
        otpSent: false,
        otpCode: '',
        staffPin: '',
        loginTournamentId: null,

        tournaments: [],
        current: null,
        categories: [],
        registrations: [],
        bouts: [],
        currentCat: null,
        bracketBoutsList: [],
        bracketNodes: [],
        standings: [],

        judgeBout: null,
        judgeState: null,
        judgeFrom: 'tournament',
        judgeRedName: '',
        judgeBlueName: '',
        judgeTotal: 300,
        remainingSec: 300,
        timerRunning: false,
        holdSec: 0,
        holdTimer: null,
        holdRunning: false,
        holdCorner: null,
        subSec: 0,
        subTimer: null,

        trackerTournamentId: null,
        trackerRegId: '',
        trackerData: null,

        newT: { title: '', eventDate: '', location: '', mats: 1, coverUrl: '', patternSeed: '', coverFile: null, preview: '' },
        newCat: { gender: 'M', birthYearMin: 2014, birthYearMax: 2015, weightLimitKg: 38, systemType: 'olympic_repechage_finalists', assignedMat: 1 },
        newReg: { categoryId: null, name: '', birthDate: '2014-01-01', club: '', weight: null },
        newBout: { categoryId: null, redRegId: null, blueRegId: null, roundName: '1/4', matNumber: 1, queueOrder: 1 },
        boutError: '',
        createBoutFrom: 'tournament',

        async init() {
          this.apiBase = (this.apiBase || 'http://localhost:8080/api/v1').replace(/\/+$/, '');
          this.newT.patternSeed = this.randomSeed();
          if (!this.newT.eventDate) this.newT.eventDate = new Date().toISOString().slice(0, 10);
          await this.loadTournaments();
          if (this.tournaments.length) {
            this.selectTournamentData(this.tournaments[0]).catch(() => {});
          }
          setInterval(() => { if (this.timerRunning && this.remainingSec > 0) this.remainingSec--; }, 1000);
        },

        randomSeed() { return Math.random().toString(36).slice(2, 10); },
        toast(msg) { this.toastMsg = msg; setTimeout(() => { if (this.toastMsg === msg) this.toastMsg = ''; }, 2500); },

        async run(fn) {
          this.errorMsg = '';
          this.loading = true;
          try { return await fn(); }
          catch (e) { this.errorMsg = e?.message || 'Ошибка'; console.error(e); }
          finally { this.loading = false; }
        },

        async request(path, opts = {}) {
          const method = opts.method || 'GET';
          const auth = opts.auth !== false;
          const headers = { ...(opts.headers || {}) };
          if (auth && this.token) headers['Authorization'] = 'Bearer ' + this.token;
          let body = opts.body;
          if (body !== null && body !== undefined && !(body instanceof FormData)) {
            headers['Content-Type'] = 'application/json';
            body = JSON.stringify(body);
          }
          const url = this.apiBase.replace(/\/+$/, '') + path;
          const res = await fetch(url, { method, headers, body: body ?? undefined });
          const ct = res.headers.get('content-type') || '';
          let data = null;
          if (res.status !== 204) {
            data = ct.includes('json') ? await res.json() : await res.text();
          }
          if (!res.ok) {
            if (res.status === 401 && auth && this.refreshToken && !path.startsWith('/auth/')) {
              const ok = await this.tryRefresh();
              if (ok) return this.request(path, opts);
            }
            const msg = (data && (data.detail || data.title)) || ('HTTP ' + res.status);
            const err = new Error(msg);
            err.status = res.status;
            err.data = data;
            throw err;
          }
          return data;
        },

        async tryRefresh() {
          try {
            const res = await fetch(this.apiBase.replace(/\/+$/, '') + '/auth/refresh', {
              method: 'POST',
              headers: { 'Content-Type': 'application/json' },
              body: JSON.stringify({ refreshToken: this.refreshToken }),
            });
            if (!res.ok) { this.clearAuth(); return false; }
            const data = await res.json();
            this.setAuth(data);
            return true;
          } catch { return false; }
        },

        setAuth(data) {
          this.token = data.accessToken;
          this.refreshToken = data.refreshToken;
          this.user = data.user;
          this.staffContext = data.staffContext || null;
          localStorage.setItem('sambo_token', this.token || '');
          localStorage.setItem('sambo_refresh', this.refreshToken || '');
          localStorage.setItem('sambo_user', JSON.stringify(this.user));
          localStorage.setItem('sambo_staff', JSON.stringify(this.staffContext));
        },
        clearAuth() {
          this.token = this.refreshToken = null; this.user = null; this.staffContext = null;
          localStorage.removeItem('sambo_token');
          localStorage.removeItem('sambo_refresh');
          localStorage.removeItem('sambo_user');
          localStorage.removeItem('sambo_staff');
        },
        saveApiBase() { this.apiBase = this.apiBase.replace(/\/+$/, ''); localStorage.setItem('sambo_api_base', this.apiBase); },

        async fetchTournaments() {
          const data = await this.request('/tournaments?pageSize=100', { auth: false });
          this.tournaments = data.items || [];
          if (!this.loginTournamentId) this.loginTournamentId = this.tournaments[0]?.id || null;
          if (!this.trackerTournamentId) this.trackerTournamentId = this.tournaments[0]?.id || null;
        },
        async loadTournaments() { await this.run(() => this.fetchTournaments()); },

        async selectTournamentData(t) {
          this.current = t;
          const [cats, regs, bouts] = await Promise.all([
            this.request(`/tournaments/${t.id}/categories`, { auth: false }),
            this.request(`/tournaments/${t.id}/registrations`).catch(() => ({ items: [] })),
            this.request(`/tournaments/${t.id}/bouts`, { auth: false }),
          ]);
          this.categories = cats.items || [];
          this.registrations = regs.items || [];
          this.bouts = bouts.items || [];
          if (!this.bracketCategoryId || !this.categories.some(c => c.id === this.bracketCategoryId)) {
            this.bracketCategoryId = this.categories[0]?.id || null;
          }
        },

        async refreshCurrentData() {
          if (!this.current) return;
          await this.selectTournamentData(this.current);
        },

        get filteredTournaments() {
          const map = { 'Идут схватки': 'active', 'Взвешивание': 'weigh_in', 'Регистрация': 'registration_open' };
          const q = this.search.toLowerCase().trim();
          return this.tournaments.filter(t => {
            const mq = !q || (t.title || '').toLowerCase().includes(q) || (t.location || '').toLowerCase().includes(q);
            const ms = this.filterStatus === 'Все' || t.status === map[this.filterStatus];
            return mq && ms;
          });
        },

        apiOrigin() { try { return new URL(this.apiBase).origin; } catch { return ''; } },
        getTournamentCover(t) {
          if (t && t.coverUrl) {
            const u = t.coverUrl;
            if (/^(data:|https?:)/i.test(u)) return u;
            try { return new URL(u, this.apiOrigin()).toString(); } catch { return u; }
          }
          return generatePatternDataUri(t && t.patternSeed ? t.patternSeed : ('t-' + (t ? t.id : '0')));
        },
        get newCoverPreview() {
          if (this.newT.preview) return this.newT.preview;
          if (this.newT.coverUrl && this.newT.coverUrl.trim()) return this.newT.coverUrl.trim();
          return generatePatternDataUri(this.newT.patternSeed || 'new-preview');
        },
        onCoverFile(e) {
          const f = e.target.files && e.target.files[0]; if (!f) return;
          this.newT.coverFile = f;
          const r = new FileReader();
          r.onload = ev => { this.newT.preview = String(ev.target.result || ''); };
          r.readAsDataURL(f);
          e.target.value = '';
        },

        dateLabel(t) {
          if (t?.dateLabel) return t.dateLabel;
          const d = new Date((t?.eventDate || '') + 'T00:00:00');
          if (isNaN(d)) return t?.eventDate || '';
          return d.toLocaleDateString('ru-RU', { day: 'numeric', month: 'long' }).toUpperCase();
        },

        statusLabel(s) { return { draft: 'Черновик', registration_open: 'Регистрация', weigh_in: 'Взвешивание', active: 'Идут схватки', finished: 'Завершён' }[s] || s; },
        statusClass(s) { return { draft: 'bg-slate-100 text-slate-600 border-slate-200', registration_open: 'bg-blue-50 text-blue-600 border-blue-200', weigh_in: 'bg-amber-50 text-amber-700 border-amber-200', active: 'bg-emerald-50 text-emerald-700 border-emerald-200', finished: 'bg-slate-100 text-slate-500 border-slate-200' }[s] || 'bg-slate-100 text-slate-600'; },
        transitions(s) {
          const map = {
            draft: [{ to: 'registration_open', label: 'Открыть регистрацию' }],
            registration_open: [{ to: 'weigh_in', label: 'Закрыть регистрацию → Взвешивание' }, { to: 'draft', label: '↩ В черновик' }],
            weigh_in: [{ to: 'active', label: 'Завершить взвешивание → Начать схватки' }, { to: 'registration_open', label: '↩ Регистрация' }],
            active: [{ to: 'finished', label: 'Завершить турнир' }, { to: 'weigh_in', label: '↩ Взвешивание' }],
            finished: [{ to: 'active', label: '↩ Переоткрыть' }],
          };
          return map[s] || [];
        },
        async changeTournamentStatus(target) {
          await this.run(async () => {
            const updated = await this.request(`/tournaments/${this.current.id}/status`, { method: 'POST', body: { status: target } });
            this.current = updated;
            const i = this.tournaments.findIndex(t => t.id === updated.id);
            if (i >= 0) this.tournaments[i] = { ...this.tournaments[i], ...updated };
            await this.refreshCurrentData();
          });
        },

        openCreateTournament() {
          this.newT = { title: '', eventDate: new Date().toISOString().slice(0, 10), location: '', mats: 1, coverUrl: '', patternSeed: this.randomSeed(), coverFile: null, preview: '' };
          this.screen = 'create';
        },
        async createTournament() {
          await this.run(async () => {
            const body = {
              title: this.newT.title || 'Новый турнир',
              eventDate: this.newT.eventDate || '2026-12-22',
              location: this.newT.location || 'Спортзал',
              matsCount: Number(this.newT.mats) || 1,
              defaultBoutDurationSec: 300,
              superiorityDiff: 12,
              holdPointsCap: 4,
              coverUrl: this.newT.coverUrl && this.newT.coverUrl.trim() ? this.newT.coverUrl.trim() : null,
              patternSeed: this.newT.patternSeed,
            };
            const created = await this.request('/tournaments', { method: 'POST', body });
            if (this.newT.coverFile) {
              try {
                const fd = new FormData(); fd.append('file', this.newT.coverFile);
                const up = await this.request(`/tournaments/${created.id}/cover`, { method: 'POST', body: fd });
                created.coverUrl = up.coverUrl;
              } catch (e) {}
            }
            this.tournaments.unshift(created);
            await this.selectTournamentData(created);
            this.screen = 'tournament';
            this.tournamentTab = 'categories';
            this.toast('Турнир создан');
          });
        },

        async openTournament(t) {
          await this.run(async () => {
            await this.selectTournamentData(t);
            this.tournamentTab = 'info';
            this.screen = 'tournament';
          });
        },

        // ===== Категории =====
        categoryTitle(c) {
          if (!c) return '';
          if (c.title) return c.title;
          const g = c.gender === 'M' ? 'Юноши' : 'Девушки';
          return `${g} ${c.birthYearMin}–${c.birthYearMax}, до ${c.weightLimitKg} кг`;
        },
        systemLabel(s) { return { round_robin: 'Круговая', round_robin_groups: 'Круговая (подгруппы)', olympic_repechage_finalists: 'Олимпийка (утешение от финалистов)', olympic_repechage_semifinalists: 'Олимпийка (утешение от полуфиналистов)', double_elimination: 'Выбывание после 2 поражений' }[s] || s; },
        catStatusLabel(s) { return { open: 'Приём заявок', weigh_in: 'Взвешивание', drawn: 'Жеребьёвка', active: 'Идут схватки', finished: 'Завершена' }[s] || s; },
        catStatusClass(s) { return { open: 'bg-blue-50 text-blue-600 border-blue-200', weigh_in: 'bg-amber-50 text-amber-700 border-amber-200', drawn: 'bg-slate-100 text-slate-600 border-slate-200', active: 'bg-emerald-50 text-emerald-700 border-emerald-200', finished: 'bg-slate-100 text-slate-500 border-slate-200' }[s] || 'bg-slate-100 text-slate-600'; },
        openCreateCategory() {
          this.newCat = { gender: 'M', birthYearMin: 2014, birthYearMax: 2015, weightLimitKg: 38, systemType: 'olympic_repechage_finalists', assignedMat: 1 };
          this.screen = 'create_category';
        },
        async createCategory() {
          await this.run(async () => {
            const body = {
              gender: this.newCat.gender,
              birthYearMin: Number(this.newCat.birthYearMin),
              birthYearMax: Number(this.newCat.birthYearMax),
              weightLimitKg: Number(this.newCat.weightLimitKg),
              systemType: this.newCat.systemType,
              assignedMat: this.newCat.assignedMat ? Number(this.newCat.assignedMat) : null,
            };
            const cat = await this.request(`/tournaments/${this.current.id}/categories`, { method: 'POST', body });
            this.categories.push(cat);
            this.bracketCategoryId = cat.id;
            this.screen = 'tournament';
            this.tournamentTab = 'categories';
            this.toast('Категория создана');
          });
        },
        openCategory(cat) { this.currentCat = cat; this.screen = 'category'; },
        categoryRegs(catId) { return this.registrations.filter(r => r.categoryId === catId); },
        categoryBouts(catId) { return this.bouts.filter(b => b.categoryId === catId); },

        // ===== Заявки / взвешивание =====
        regStatusLabel(s) { return { pending: 'Ожидает', registered: 'Заявлен', weighed_in: 'Допущен', disqualified: 'Снят', no_show: 'Неявка', rejected: 'Отклонён' }[s] || s; },
        regStatusClass(s) { return { pending: 'bg-slate-100 text-slate-600 border-slate-200', registered: 'bg-blue-50 text-blue-600 border-blue-200', weighed_in: 'bg-emerald-50 text-emerald-700 border-emerald-200', disqualified: 'bg-rose-50 text-rose-600 border-rose-200', no_show: 'bg-slate-100 text-slate-500 border-slate-200', rejected: 'bg-rose-50 text-rose-600 border-rose-200' }[s] || 'bg-slate-100 text-slate-600'; },
        openWeighIn(catId) {
          if (!this.categories.length) { this.openCreateCategory(); return; }
          const cat = this.categories.find(c => c.id === catId) || this.categories[0];
          this.newReg = { categoryId: cat.id, name: '', birthDate: '2014-01-01', club: '', weight: null };
          this.screen = 'weigh_in';
        },
        weightCheck() {
          const cat = this.categories.find(c => c.id === this.newReg.categoryId);
          if (!cat) return { ok: false, message: 'Выберите категорию' };
          if (!this.newReg.weight) return { ok: false, message: 'Введите вес' };
          const limit = Number(cat.weightLimitKg);
          const w = Number(this.newReg.weight);
          if (w <= limit) return { ok: true, message: `Вес в норме: ${w} кг → допуск разрешён (лимит ${limit} кг)` };
          return { ok: false, message: `Перевес ${(w - limit).toFixed(2)} кг — перевести в следующую категорию или снять` };
        },
        async ensureClub(name) {
          const q = (name || '').trim();
          if (!q) return null;
          try {
            const res = await this.request('/clubs?pageSize=100&q=' + encodeURIComponent(q), { auth: false });
            const found = (res.items || []).find(c => (c.name || '').toLowerCase() === q.toLowerCase());
            if (found) return found.id;
            const created = await this.request('/clubs', { method: 'POST', body: { name: q, city: '—' } });
            return created.id;
          } catch { return null; }
        },
        async addRegistration() {
          await this.run(async () => {
            if (!this.newReg.name) throw new Error('Введите ФИО');
            const cat = this.categories.find(c => c.id === this.newReg.categoryId);
            if (!cat) throw new Error('Выберите категорию');
            const clubId = await this.ensureClub(this.newReg.club);
            const athlete = await this.request('/athletes', { method: 'POST', body: {
              fullName: this.newReg.name,
              birthDate: this.newReg.birthDate || '2014-01-01',
              gender: cat.gender,
              clubId: clubId,
            }});
            const reg = await this.request(`/tournaments/${this.current.id}/registrations`, { method: 'POST', body: {
              athleteId: athlete.id,
              categoryId: cat.id,
            }});
            await this.request(`/registrations/${reg.id}/weigh-in`, { method: 'POST', body: {
              exactWeightKg: Number(this.newReg.weight),
              medicalClearance: true,
              insuranceValid: true,
            }});
            this.newReg = { categoryId: cat.id, name: '', birthDate: '2014-01-01', club: '', weight: null };
            await this.refreshCurrentData();
            this.toast('Спортсмен взвешен и допущен');
          });
        },

        // ===== Схватки =====
        boutStatusLabel(s) { return { scheduled: 'Запланирована', warming_up: 'Разминка', on_deck: 'К вызову', active: 'На ковре', paused: 'Пауза', finished: 'Завершена', cancelled: 'Отменена' }[s] || s; },
        boutStatusClass(s) { return { scheduled: 'bg-slate-100 text-slate-600 border-slate-200', warming_up: 'bg-blue-50 text-blue-600 border-blue-200', on_deck: 'bg-amber-50 text-amber-700 border-amber-200', active: 'bg-emerald-50 text-emerald-700 border-emerald-200', paused: 'bg-amber-50 text-amber-700 border-amber-200', finished: 'bg-slate-100 text-slate-500 border-slate-200', cancelled: 'bg-rose-50 text-rose-600 border-rose-200' }[s] || 'bg-slate-100 text-slate-600'; },
        regName(id) {
          if (!id) return '—';
          const r = this.registrations.find(x => x.id === id);
          return (r && (r.athleteName || r.name)) || id.slice(0, 8);
        },
        boutName(b, side) {
          if (!b) return '—';
          const name = side === 'red' ? b.redName : b.blueName;
          if (name) return name;
          const id = side === 'red' ? b.redRegId : b.blueRegId;
          return this.regName(id);
        },
        activeBouts() { return this.bouts.filter(b => b.status === 'active'); },

        openCreateBout(catId, from = 'tournament') {
          this.createBoutFrom = from;
          if (!this.categories.length) { this.openCreateCategory(); return; }
          const cat = this.categories.find(c => c.id === catId) || this.categories[0];
          const maxQueue = this.bouts.reduce((m, b) => Math.max(m, Number(b.queueOrder) || 0), 0);
          this.newBout = {
            categoryId: cat.id,
            redRegId: null,
            blueRegId: null,
            roundName: cat.systemType === 'round_robin' ? 'Круг 1' : '1/4',
            matNumber: Number(cat.assignedMat) || 1,
            queueOrder: maxQueue + 1,
          };
          this.boutError = '';
          this.screen = 'create_bout';
        },
        cancelCreateBout() {
          if (this.createBoutFrom === 'bracket') { this.screen = 'bracket'; }
          else if (this.createBoutFrom === 'category') { this.screen = 'category'; }
          else { this.screen = 'tournament'; this.tournamentTab = 'bouts'; }
        },
        onBoutCategoryChange() {
          const valid = this.eligibleRegsForBout().map(r => r.id);
          if (!valid.includes(this.newBout.redRegId)) this.newBout.redRegId = null;
          if (!valid.includes(this.newBout.blueRegId)) this.newBout.blueRegId = null;
          const cat = this.categories.find(c => c.id === this.newBout.categoryId);
          if (cat) {
            this.newBout.matNumber = Number(cat.assignedMat) || 1;
            if (cat.systemType === 'round_robin' && !String(this.newBout.roundName).startsWith('Круг')) this.newBout.roundName = 'Круг 1';
          }
          this.boutError = '';
        },
        eligibleRegsForBout() {
          if (!this.newBout.categoryId) return [];
          return this.registrations.filter(r => r.categoryId === this.newBout.categoryId && r.status === 'weighed_in');
        },
        eligibleForCorner(corner) {
          const all = this.eligibleRegsForBout();
          if (corner === 'red' && this.newBout.blueRegId) return all.filter(r => r.id !== this.newBout.blueRegId);
          if (corner === 'blue' && this.newBout.redRegId) return all.filter(r => r.id !== this.newBout.redRegId);
          return all;
        },
        assignCorner(corner, id) {
          if (corner === 'red') { if (this.newBout.blueRegId === id) this.newBout.blueRegId = null; this.newBout.redRegId = id; }
          else { if (this.newBout.redRegId === id) this.newBout.redRegId = null; this.newBout.blueRegId = id; }
          this.boutError = '';
        },
        async createBout() {
          this.boutError = '';
          if (!this.newBout.categoryId) { this.boutError = 'Выберите категорию'; return; }
          if (!this.newBout.redRegId || !this.newBout.blueRegId) { this.boutError = 'Выберите участников в оба угла'; return; }
          if (this.newBout.redRegId === this.newBout.blueRegId) { this.boutError = 'Нужны разные участники'; return; }
          await this.run(async () => {
            const body = {
              categoryId: this.newBout.categoryId,
              matNumber: Number(this.newBout.matNumber) || 1,
              queueOrder: Number(this.newBout.queueOrder) || 1,
              roundName: this.newBout.roundName,
              redRegId: this.newBout.redRegId,
              blueRegId: this.newBout.blueRegId,
            };
            await this.request(`/tournaments/${this.current.id}/bouts`, { method: 'POST', body });
            await this.refreshCurrentData();
            if (this.createBoutFrom === 'bracket') { this.screen = 'bracket'; await this.loadBracket(); }
            else if (this.createBoutFrom === 'category') {
              this.currentCat = this.categories.find(c => c.id === this.currentCat?.id) || this.currentCat;
              this.screen = 'category';
            } else {
              this.screen = 'tournament'; this.tournamentTab = 'bouts';
            }
            this.toast('Схватка создана');
          });
        },

        // ===== Сетка / круговая =====
        async openBracket() {
          await this.run(async () => {
            if (!this.current && this.tournaments.length) await this.selectTournamentData(this.tournaments[0]);
            if (!this.current) { this.screen = 'bracket'; return; }
            if (!this.categories.length) await this.selectTournamentData(this.current);
            this.screen = 'bracket';
            if (!this.bracketCategoryId) this.bracketCategoryId = this.categories[0]?.id || null;
            await this.loadBracket();
          });
        },
        async loadBracket() {
          await this.run(async () => {
            if (!this.bracketCategoryId) { this.bracketBoutsList = []; this.bracketNodes = []; this.standings = []; return; }
            const [br, st] = await Promise.all([
              this.request(`/categories/${this.bracketCategoryId}/bracket`, { auth: false }),
              this.request(`/categories/${this.bracketCategoryId}/standings`, { auth: false }).catch(() => ({ items: [] })),
            ]);
            this.bracketNodes = br.nodes || [];
            this.bracketBoutsList = br.bouts || [];
            this.standings = st.items || [];
          });
        },
        bracketBouts() { return this.bracketBoutsList; },
        olympicRoundBouts(roundName) { return this.bracketBoutsList.filter(b => b.roundName === roundName); },
        bronzeText(slot) {
          const bs = this.bracketBoutsList.filter(b => String(b.roundName || '').includes('Бронза'));
          if (!bs.length) return 'Ожидает участников';
          return bs.map(b => `${this.boutName(b, 'red')} — ${this.boutName(b, 'blue')}`).join('; ');
        },
        formatPts(v) { const n = Number(v) || 0; return n.toFixed(1).replace('.0', ''); },
        async drawCategory() {
          await this.run(async () => {
            await this.request(`/categories/${this.bracketCategoryId}/draw`, { method: 'POST', body: { splitByClub: true } });
            await this.refreshCurrentData();
            await this.loadBracket();
            this.toast('Жеребьёвка выполнена');
          });
        },
        async buildBracket() {
          await this.run(async () => {
            await this.request(`/categories/${this.bracketCategoryId}/bracket`, { method: 'POST', body: {} });
            await this.refreshCurrentData();
            await this.loadBracket();
            this.toast('Сетка построена');
          });
        },

        // ===== Судья =====
        async openJudgeFromNav() {
          if (!this.current) { this.screen = 'home'; return; }
          const b = this.bouts.find(x => x.status === 'active') || this.bouts.find(x => x.status === 'scheduled') || this.bouts[0];
          if (!b) { this.toast('Нет схваток'); return; }
          await this.openJudge(b, 'tournament');
        },
        async openJudge(b, from = 'tournament') {
          if (!b) return;
          await this.run(async () => {
            this.judgeFrom = from;
            this.judgeBout = b;
            const cat = this.categories.find(c => c.id === b.categoryId);
            this.judgeTotal = (cat && cat.boutDurationSec) || (this.current && this.current.defaultBoutDurationSec) || 300;
            const live = await this.request(`/bouts/${b.id}/live`, { auth: false });
            this.judgeRedName = live.bout?.redName || this.boutName(b, 'red');
            this.judgeBlueName = live.bout?.blueName || this.boutName(b, 'blue');
            this.applyJudgeState(live, { syncTimers: true });
            this.screen = 'judge';
          });
        },
        applyJudgeState(live, opts = {}) {
          const sync = opts.syncTimers !== false;
          this.judgeState = live;
          this.judgeBout = live.bout;
          if (!this.judgeRedName) this.judgeRedName = live.bout?.redName || '—';
          if (!this.judgeBlueName) this.judgeBlueName = live.bout?.blueName || '—';
          if (sync) {
            const b = live.bout;
            const started = b.timerStartedAt ? Date.parse(b.timerStartedAt) : null;
            let rem = Number(b.remainingSeconds) || 0;
            if (started && b.status === 'active') rem = Math.max(0, rem - Math.floor((Date.now() - started) / 1000));
            this.remainingSec = rem;
            this.timerRunning = !!started && b.status === 'active';
            this.holdSec = Number(b.holdSeconds) || 0;
            this.holdRunning = !!b.holdRunning;
            this.holdCorner = b.holdCorner || null;
            this.subSec = Number(b.submissionSeconds) || 0;
            if (this.holdRunning && this.holdCorner) this.startHoldTicker(this.holdCorner, true);
          }
        },
        closeJudge() {
          clearInterval(this.holdTimer); clearInterval(this.subTimer);
          this.holdRunning = false; this.holdCorner = null;
          if (this.judgeFrom === 'bracket') { this.screen = 'bracket'; this.loadBracket(); }
          else if (this.judgeFrom === 'category') { this.screen = 'category'; }
          else { this.screen = 'tournament'; this.tournamentTab = 'bouts'; }
        },
        formatTime(sec) { sec = Math.max(0, Number(sec) || 0); const m = String(Math.floor(sec / 60)).padStart(2, '0'); const s = String(Math.floor(sec % 60)).padStart(2, '0'); return `${m}:${s}`; },

        async toggleTimer() {
          if (!this.judgeBout) return;
          await this.run(async () => {
            const action = this.timerRunning ? 'pause' : 'start';
            const live = await this.request(`/bouts/${this.judgeBout.id}/timer`, { method: 'POST', body: { action } });
            this.applyJudgeState(live, { syncTimers: true });
          });
        },

        koCount(corner) {
          const evs = this.judgeState?.activeEvents || [];
          return evs.filter(e => e.corner === corner && (String(e.eventType).startsWith('score_') || String(e.eventType).startsWith('hold_'))).length;
        },

        async sendEvent(corner, eventType, points = null) {
          if (!this.judgeBout) return;
          const key = (crypto && crypto.randomUUID) ? crypto.randomUUID() : (Date.now() + '-' + Math.random());
          const elapsed = Math.max(0, (this.judgeTotal || 300) - this.remainingSec);
          const live = await this.request(`/bouts/${this.judgeBout.id}/events`, {
            method: 'POST',
            headers: { 'Idempotency-Key': key },
            body: { corner, eventType, boutSecond: elapsed, points },
          });
          this.applyJudgeState(live, { syncTimers: false });
        },
        async addScore(corner, pts) {
          await this.run(async () => { await this.sendEvent(corner, 'score_' + pts, pts); });
        },
        async addWarning(corner) {
          await this.run(async () => { await this.sendEvent(corner, 'warning', 0); });
        },
        async addAux(corner, key) {
          const type = key === 'a' ? 'activity' : (key === 'o' ? 'remark' : 'warning');
          await this.run(async () => { await this.sendEvent(corner, type, 0); });
        },
        async undoLast() {
          await this.run(async () => {
            const evs = this.judgeState?.activeEvents || [];
            if (!evs.length) return;
            const last = evs[evs.length - 1];
            const live = await this.request(`/bouts/${this.judgeBout.id}/events/${last.id}/revert`, { method: 'POST', body: {} });
            this.applyJudgeState(live, { syncTimers: false });
          });
        },
        async finishWin(corner, label) {
          const map = { 'Чистый': 'throw', 'Болевой': 'submission', 'Снятие': 'disqualification' };
          await this.run(async () => {
            const live = await this.request(`/bouts/${this.judgeBout.id}/finish`, { method: 'POST', body: {
              winnerSide: corner,
              winMethod: map[label] || 'points',
              durationSec: Math.max(1, (this.judgeTotal || 300) - this.remainingSec),
            }});
            this.timerRunning = false;
            clearInterval(this.holdTimer); clearInterval(this.subTimer);
            this.holdRunning = false; this.subSec = 0;
            this.applyJudgeState(live, { syncTimers: false });
            await this.refreshCurrentData();
            this.toast(`Победа: ${corner === 'red' ? 'Красный' : 'Синий'} (${label})`);
          });
        },
        async resetJudge() {
          await this.run(async () => {
            const evs = this.judgeState?.activeEvents || [];
            for (const ev of evs) {
              await this.request(`/bouts/${this.judgeBout.id}/events/${ev.id}/revert`, { method: 'POST', body: {} });
            }
            if (this.timerRunning) {
              await this.request(`/bouts/${this.judgeBout.id}/timer`, { method: 'POST', body: { action: 'pause' } });
            }
            clearInterval(this.holdTimer); clearInterval(this.subTimer);
            this.holdRunning = false; this.holdSec = 0; this.subSec = 0;
            const live = await this.request(`/bouts/${this.judgeBout.id}/live`, { auth: false });
            this.applyJudgeState(live, { syncTimers: true });
            this.toast('Схватка сброшена');
          });
        },
        async startHold(corner) {
          if (!this.judgeBout) return;
          await this.run(async () => {
            if (this.holdRunning && this.holdCorner === corner) { await this.stopHold(); return; }
            if (this.holdRunning) await this.stopHold();
            const live = await this.request(`/bouts/${this.judgeBout.id}/hold`, { method: 'POST', body: { action: 'start', corner } });
            this.applyJudgeState(live, { syncTimers: false });
            this.startHoldTicker(corner);
          });
        },
        startHoldTicker(corner, keepSeconds = false) {
          clearInterval(this.holdTimer);
          if (!keepSeconds) this.holdSec = 0;
          this.holdRunning = true;
          this.holdCorner = corner;
          this.holdTimer = setInterval(async () => {
            if (!this.holdRunning) return;
            this.holdSec = Math.min(20, +(this.holdSec + 0.5).toFixed(1));
            try {
              if (this.holdSec === 10) await this.sendEvent(corner, 'hold_10', 2);
              if (this.holdSec === 20) { await this.sendEvent(corner, 'hold_20', 4); await this.stopHold(); }
            } catch (e) { console.error(e); }
          }, 500);
        },
        async stopHold() {
          clearInterval(this.holdTimer); this.holdTimer = null;
          this.holdRunning = false; this.holdCorner = null;
          if (!this.judgeBout) return;
          try {
            const live = await this.request(`/bouts/${this.judgeBout.id}/hold`, { method: 'POST', body: { action: 'stop' } });
            this.applyJudgeState(live, { syncTimers: false });
          } catch (e) {}
        },
        async toggleSub(corner) {
          if (!this.judgeBout) return;
          await this.run(async () => {
            if (this.subSec > 0) {
              clearInterval(this.subTimer); this.subTimer = null; this.subSec = 0;
              const live = await this.request(`/bouts/${this.judgeBout.id}/submission`, { method: 'POST', body: { action: 'stop', corner } });
              this.applyJudgeState(live, { syncTimers: false });
              return;
            }
            const live = await this.request(`/bouts/${this.judgeBout.id}/submission`, { method: 'POST', body: { action: 'start', corner } });
            this.applyJudgeState(live, { syncTimers: false });
            this.subSec = 60;
            this.subTimer = setInterval(() => {
              this.subSec = Math.max(0, +(this.subSec - 0.5).toFixed(1));
              if (this.subSec <= 0) { clearInterval(this.subTimer); this.subTimer = null; }
            }, 500);
          });
        },
        async deductMedical(corner) {
          if (!this.judgeBout) return;
          await this.run(async () => {
            const live = await this.request(`/bouts/${this.judgeBout.id}/medical`, { method: 'POST', body: { action: 'deduct', corner, seconds: 15 } });
            this.applyJudgeState(live, { syncTimers: false });
          });
        },
        eventLabel(ev) {
          const map = {
            score_1: 'Бросок (+1)', score_2: 'Бросок (+2)', score_4: 'Бросок (+4)',
            hold_10: 'Удержание 10 с', hold_20: 'Удержание 20 с',
            activity: 'Активность (А)', remark: 'Замечание (О)', warning: 'Предупреждение',
            submission: 'Болевой приём', knockout: 'Нокаут', choke: 'Удушающий', medical: 'Медпомощь',
          };
          return map[ev.eventType] || ev.eventType;
        },
        eventPill(ev) {
          const side = ev.corner === 'red' ? 'Кр.' : 'Син.';
          let pts = Number(ev.points) || 0;
          if (!pts) {
            if (ev.eventType === 'score_1') pts = 1;
            if (ev.eventType === 'score_2') pts = 2;
            if (ev.eventType === 'score_4') pts = 4;
            if (ev.eventType === 'hold_10') pts = 2;
            if (ev.eventType === 'hold_20') pts = 4;
          }
          return pts > 0 ? `${side} +${pts}` : `${side} 0`;
        },

        // ===== Авторизация =====
        async sendOtp() {
          await this.run(async () => {
            if (!this.loginPhone.trim()) throw new Error('Введите телефон или Telegram');
            await this.request('/auth/otp/send', { method: 'POST', body: { phoneOrTelegram: this.loginPhone.trim() }, auth: false });
            this.otpSent = true;
            this.toast('Код отправлен (смотрите лог сервера)');
          });
        },
        async verifyOtp() {
          await this.run(async () => {
            if (!this.otpCode.trim()) throw new Error('Введите код');
            const data = await this.request('/auth/otp/verify', { method: 'POST', body: { phoneOrTelegram: this.loginPhone.trim(), code: this.otpCode.trim() }, auth: false });
            this.setAuth(data);
            this.otpSent = false; this.otpCode = '';
            this.screen = 'home';
            await this.fetchTournaments();
            if (this.tournaments.length) await this.selectTournamentData(this.tournaments[0]);
            this.toast('Вход выполнен');
          });
        },
        async staffLogin() {
          await this.run(async () => {
            if (!this.loginTournamentId) throw new Error('Выберите турнир');
            if (!this.staffPin.trim()) throw new Error('Введите PIN');
            const data = await this.request('/auth/staff/pin', { method: 'POST', body: { tournamentId: this.loginTournamentId, pinCode: this.staffPin.trim() }, auth: false });
            this.setAuth(data);
            this.staffPin = '';
            this.screen = 'home';
            await this.fetchTournaments();
            const stTour = data.staffContext?.tournamentId;
            const t = this.tournaments.find(x => x.id === stTour) || this.tournaments[0];
            if (t) await this.selectTournamentData(t);
            this.toast('Вход выполнен');
          });
        },
        async logout() {
          try { await this.request('/auth/logout', { method: 'POST', body: {} }); } catch (e) {}
          this.clearAuth();
          this.screen = 'home';
          this.toast('Вы вышли');
        },

        // ===== Трекер =====
        openTracker() {
          this.screen = 'tracker';
          if (this.trackerTournamentId && (this.trackerRegId || this.registrations.length)) {
            this.loadTracker();
          }
        },
        async loadTracker() {
          await this.run(async () => {
            const tid = this.trackerTournamentId || this.current?.id;
            let rid = (this.trackerRegId || '').trim();
            if (!rid && this.registrations.length) rid = this.registrations[0].id;
            if (!tid || !rid) { this.trackerData = null; throw new Error('Укажите турнир и registrationId'); }
            this.trackerData = await this.request(`/public/tournaments/${tid}/tracker/${rid}`, { auth: false });
          });
        },
        trackerStatusLabel(s) {
          return { scheduled: 'В плане', warming_up: 'Разминка', on_deck: 'К ковру', active: 'На ковре', finished: 'Завершена' }[s] || s || '—';
        },
        trackerHint() {
          const st = this.trackerData?.status;
          if (st === 'on_deck') return 'Подойдите к ковру.';
          if (st === 'warming_up') return 'Пора разминаться.';
          if (st === 'active') return 'Схватка идёт.';
          if (st === 'scheduled') return `До вашей схватки: ${this.trackerData?.queueOffset ?? 0} встреч.`;
          return '';
        },
      };
    }
  </script>
</body>
</html>
```

---

## 5. Запуск и проверка

1. Примените патчи бэкенда (CORS, `live`, обогащение, `Auth::userId`).
2. Создайте БД и seed:
   ```bash
   php migrate.php
   ```
3. Запустите API:
   ```bash
   php -S 0.0.0.0:8080 -t public public/index.php
   ```
4. Откройте `index.html` (через любой статический сервер или напрямую).
5. На экране «Вход»:
   - API Base URL: `http://localhost:8080/api/v1`
   - Вкладка «Судья / PIN»:
     - выберите «Кубок клуба по самбо»,
     - PIN `1111` (admin), `2222` (судья ковра 1), `3333` (взвешивание).
6. Проверьте сценарий:
   - Главная → тайл турнира → «Категории» (уже есть 4 взвешенных участника) → «Открыть сетки» → «Построить сетку» → клик по схватке → пульт судьи.
   - На пульте: `▶ Время`, `+2` / `+4`, удержание (`Красн.`/`Синий` — на 10 и 20 с уйдут события `hold_10`/`hold_20`), «Отменить последнее», «Чистый/Болевой/Снятие».
   - После завершения схватки обновится сетка и таблица (для круговой).

Если какой-то из эндпоинтов вернёт ошибку — текст из `detail`/`title` покажется в красном баннере сверху; это сильно упрощает отладку.