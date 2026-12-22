-- =====================================================================
-- SAMBO TOURNAMENT — PostgreSQL DDL
-- =====================================================================
BEGIN;

CREATE EXTENSION IF NOT EXISTS pgcrypto;

-- ---------------------------------------------------------------------
-- ENUM
-- ---------------------------------------------------------------------
CREATE TYPE user_role AS ENUM ('participant','coach','weigh_in','mat_secretary','announcer','admin');
CREATE TYPE tournament_status AS ENUM ('draft','registration_open','weigh_in','active','finished');
CREATE TYPE category_status AS ENUM ('open','weigh_in','drawn','active','finished');
CREATE TYPE reg_status AS ENUM ('pending','registered','weighed_in','disqualified','no_show','rejected');
CREATE TYPE bracket_system AS ENUM (
  'round_robin','round_robin_groups',
  'olympic_repechage_finalists','olympic_repechage_semifinalists',
  'double_elimination'
);
CREATE TYPE bout_status AS ENUM ('scheduled','warming_up','on_deck','active','paused','finished','cancelled');
CREATE TYPE corner_color AS ENUM ('red','blue');
CREATE TYPE win_method AS ENUM (
  'points','superiority','submission','disqualification','walkover','decision',
  'throw','knockout','choke'
);
CREATE TYPE event_type AS ENUM (
  'score_1','score_2','score_4','hold_10','hold_20',
  'activity','remark','warning',
  'submission','knockout','choke','medical'
);
CREATE TYPE team_match_status AS ENUM ('scheduled','active','finished','cancelled');

-- ---------------------------------------------------------------------
-- Пользователи, клубы, спортсмены
-- ---------------------------------------------------------------------
CREATE TABLE users (
  id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
  phone VARCHAR(20) UNIQUE,
  telegram_id BIGINT UNIQUE,
  full_name VARCHAR(255) NOT NULL,
  global_role user_role NOT NULL DEFAULT 'participant',
  status VARCHAR(10) NOT NULL DEFAULT 'active' CHECK (status IN ('active','blocked')),
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE clubs (
  id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
  name VARCHAR(255) NOT NULL,
  city VARCHAR(100) NOT NULL,
  region_subject VARCHAR(100),
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (name, city)
);

CREATE TABLE athletes (
  id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
  owner_user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  club_id UUID REFERENCES clubs(id) ON DELETE SET NULL,
  full_name VARCHAR(255) NOT NULL,
  birth_date DATE NOT NULL,
  gender CHAR(1) NOT NULL CHECK (gender IN ('M','F')),
  sport_rank VARCHAR(50),
  photo_url TEXT,
  qr_secret_token VARCHAR(64) NOT NULL UNIQUE DEFAULT encode(gen_random_bytes(24),'hex'),
  region_subject VARCHAR(100),
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

-- ---------------------------------------------------------------------
-- Турниры и доступы бригады
-- ---------------------------------------------------------------------
CREATE TABLE tournaments (
  id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
  title VARCHAR(255) NOT NULL,
  event_date DATE NOT NULL,
  location VARCHAR(255) NOT NULL,
  mats_count SMALLINT NOT NULL DEFAULT 1 CHECK (mats_count BETWEEN 1 AND 20),
  status tournament_status NOT NULL DEFAULT 'draft',
  default_bout_duration_sec INT NOT NULL DEFAULT 300 CHECK (default_bout_duration_sec > 0),
  superiority_diff SMALLINT NOT NULL DEFAULT 12 CHECK (superiority_diff > 0),
  hold_points_cap SMALLINT NOT NULL DEFAULT 4 CHECK (hold_points_cap > 0),
  cover_url TEXT,
  pattern_seed VARCHAR(64),
  created_by UUID REFERENCES users(id) ON DELETE SET NULL,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE INDEX idx_tournaments_status_date ON tournaments(status, event_date DESC);

CREATE TABLE tournament_staff_pins (
  id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
  tournament_id UUID NOT NULL REFERENCES tournaments(id) ON DELETE CASCADE,
  role user_role NOT NULL CHECK (role IN ('weigh_in','mat_secretary','announcer','admin')),
  mat_number SMALLINT,
  pin_code VARCHAR(12) NOT NULL,
  is_active BOOLEAN NOT NULL DEFAULT true,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (tournament_id, pin_code),
  CHECK ((role = 'mat_secretary' AND mat_number IS NOT NULL) OR role <> 'mat_secretary')
);

-- ---------------------------------------------------------------------
-- Категории
-- ---------------------------------------------------------------------
CREATE TABLE categories (
  id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
  tournament_id UUID NOT NULL REFERENCES tournaments(id) ON DELETE CASCADE,
  gender CHAR(1) NOT NULL CHECK (gender IN ('M','F')),
  birth_year_min SMALLINT NOT NULL,
  birth_year_max SMALLINT NOT NULL,
  weight_limit_kg NUMERIC(5,2) NOT NULL CHECK (weight_limit_kg > 0),
  system_type bracket_system NOT NULL DEFAULT 'olympic_repechage_finalists',
  assigned_mat SMALLINT CHECK (assigned_mat IS NULL OR assigned_mat >= 1),
  bout_duration_sec INT CHECK (bout_duration_sec IS NULL OR bout_duration_sec > 0),
  status category_status NOT NULL DEFAULT 'open',
  is_drawn BOOLEAN NOT NULL DEFAULT false,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  CHECK (birth_year_min <= birth_year_max),
  UNIQUE (tournament_id, gender, birth_year_min, birth_year_max, weight_limit_kg)
);

CREATE INDEX idx_categories_tournament ON categories(tournament_id, status);

-- ---------------------------------------------------------------------
-- Заявки / взвешивание
-- ---------------------------------------------------------------------
CREATE TABLE registrations (
  id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
  tournament_id UUID NOT NULL REFERENCES tournaments(id) ON DELETE CASCADE,
  athlete_id UUID NOT NULL REFERENCES athletes(id) ON DELETE CASCADE,
  category_id UUID NOT NULL REFERENCES categories(id) ON DELETE RESTRICT,
  exact_weight_kg NUMERIC(5,2) CHECK (exact_weight_kg IS NULL OR exact_weight_kg > 0),
  weighed_in_at TIMESTAMPTZ,
  weighed_in_by UUID REFERENCES users(id) ON DELETE SET NULL,
  draw_number SMALLINT,
  final_place SMALLINT CHECK (final_place IS NULL OR final_place > 0),
  status reg_status NOT NULL DEFAULT 'pending',
  medical_clearance BOOLEAN NOT NULL DEFAULT false,
  insurance_valid BOOLEAN NOT NULL DEFAULT false,
  antidoping_cert_number VARCHAR(50),
  region_subject VARCHAR(100),
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (tournament_id, athlete_id, category_id)
);

CREATE INDEX idx_registrations_tournament_status ON registrations(tournament_id, status);
CREATE INDEX idx_registrations_category_status ON registrations(category_id, status);
CREATE INDEX idx_registrations_athlete ON registrations(athlete_id);

-- ---------------------------------------------------------------------
-- Командные встречи
-- ---------------------------------------------------------------------
CREATE TABLE team_matches (
  id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
  tournament_id UUID NOT NULL REFERENCES tournaments(id) ON DELETE CASCADE,
  round_name VARCHAR(50) NOT NULL,
  red_club_id UUID NOT NULL REFERENCES clubs(id) ON DELETE RESTRICT,
  blue_club_id UUID NOT NULL REFERENCES clubs(id) ON DELETE RESTRICT,
  red_points INT NOT NULL DEFAULT 0,
  blue_points INT NOT NULL DEFAULT 0,
  winner_club_id UUID REFERENCES clubs(id) ON DELETE SET NULL,
  status team_match_status NOT NULL DEFAULT 'scheduled',
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  CHECK (red_club_id <> blue_club_id)
);

-- ---------------------------------------------------------------------
-- Схватки
-- ---------------------------------------------------------------------
CREATE TABLE bouts (
  id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
  tournament_id UUID NOT NULL REFERENCES tournaments(id) ON DELETE CASCADE,
  category_id UUID NOT NULL REFERENCES categories(id) ON DELETE CASCADE,
  team_match_id UUID REFERENCES team_matches(id) ON DELETE SET NULL,
  mat_number SMALLINT NOT NULL CHECK (mat_number >= 1),
  queue_order INT NOT NULL CHECK (queue_order >= 1),
  round_name VARCHAR(50) NOT NULL,

  red_reg_id UUID REFERENCES registrations(id) ON DELETE SET NULL,
  blue_reg_id UUID REFERENCES registrations(id) ON DELETE SET NULL,

  status bout_status NOT NULL DEFAULT 'scheduled',

  red_score SMALLINT NOT NULL DEFAULT 0,
  blue_score SMALLINT NOT NULL DEFAULT 0,
  red_warnings SMALLINT NOT NULL DEFAULT 0,
  blue_warnings SMALLINT NOT NULL DEFAULT 0,
  red_activity SMALLINT NOT NULL DEFAULT 0,
  blue_activity SMALLINT NOT NULL DEFAULT 0,
  red_remarks SMALLINT NOT NULL DEFAULT 0,
  blue_remarks SMALLINT NOT NULL DEFAULT 0,
  red_hold_points SMALLINT NOT NULL DEFAULT 0 CHECK (red_hold_points BETWEEN 0 AND 4),
  blue_hold_points SMALLINT NOT NULL DEFAULT 0 CHECK (blue_hold_points BETWEEN 0 AND 4),

  remaining_seconds INT NOT NULL DEFAULT 300 CHECK (remaining_seconds >= 0),
  timer_started_at TIMESTAMPTZ,

  hold_seconds NUMERIC(5,1) NOT NULL DEFAULT 0,
  hold_running BOOLEAN NOT NULL DEFAULT false,
  hold_corner corner_color,

  submission_seconds NUMERIC(5,1) NOT NULL DEFAULT 0,
  submission_corner corner_color,

  medical_red_seconds INT NOT NULL DEFAULT 120 CHECK (medical_red_seconds BETWEEN 0 AND 120),
  medical_blue_seconds INT NOT NULL DEFAULT 120 CHECK (medical_blue_seconds BETWEEN 0 AND 120),

  winner_reg_id UUID REFERENCES registrations(id) ON DELETE SET NULL,
  win_method win_method,
  class_pts_red NUMERIC(4,1) NOT NULL DEFAULT 0,
  class_pts_blue NUMERIC(4,1) NOT NULL DEFAULT 0,
  duration_sec INT NOT NULL DEFAULT 0,

  started_at TIMESTAMPTZ,
  finished_at TIMESTAMPTZ,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),

  CHECK (red_reg_id IS DISTINCT FROM blue_reg_id),
  CHECK (winner_reg_id IS NULL OR winner_reg_id IN (red_reg_id, blue_reg_id))
);

CREATE INDEX idx_bouts_mat_queue ON bouts(tournament_id, mat_number, status, queue_order);
CREATE INDEX idx_bouts_category ON bouts(category_id, round_name);
CREATE INDEX idx_bouts_red_reg ON bouts(red_reg_id) WHERE red_reg_id IS NOT NULL;
CREATE INDEX idx_bouts_blue_reg ON bouts(blue_reg_id) WHERE blue_reg_id IS NOT NULL;
CREATE INDEX idx_bouts_team_match ON bouts(team_match_id) WHERE team_match_id IS NOT NULL;

-- ---------------------------------------------------------------------
-- Узлы турнирной сетки
-- ---------------------------------------------------------------------
CREATE TABLE bracket_nodes (
  id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
  category_id UUID NOT NULL REFERENCES categories(id) ON DELETE CASCADE,
  bout_id UUID NOT NULL UNIQUE REFERENCES bouts(id) ON DELETE CASCADE,
  round_index SMALLINT NOT NULL CHECK (round_index >= 1),
  slot_index SMALLINT NOT NULL CHECK (slot_index >= 1),
  next_win_bout_id UUID REFERENCES bouts(id) ON DELETE SET NULL,
  next_win_corner corner_color,
  next_lose_bout_id UUID REFERENCES bouts(id) ON DELETE SET NULL,
  next_lose_corner corner_color,
  UNIQUE (category_id, round_index, slot_index)
);

-- ---------------------------------------------------------------------
-- Журнал событий протокола
-- ---------------------------------------------------------------------
CREATE TABLE bout_events (
  id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
  bout_id UUID NOT NULL REFERENCES bouts(id) ON DELETE CASCADE,
  idempotency_key UUID NOT NULL UNIQUE,
  corner corner_color NOT NULL,
  event_type event_type NOT NULL,
  bout_second INT NOT NULL CHECK (bout_second >= 0),
  points SMALLINT,
  meta JSONB,
  is_reverted BOOLEAN NOT NULL DEFAULT false,
  created_by UUID REFERENCES users(id) ON DELETE SET NULL,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE INDEX idx_bout_events_bout ON bout_events(bout_id, created_at ASC);

-- ---------------------------------------------------------------------
-- Материализованная таблица мест (derived)
-- ---------------------------------------------------------------------
CREATE TABLE category_standings (
  category_id UUID NOT NULL REFERENCES categories(id) ON DELETE CASCADE,
  registration_id UUID NOT NULL REFERENCES registrations(id) ON DELETE CASCADE,
  fights INT NOT NULL DEFAULT 0,
  wins INT NOT NULL DEFAULT 0,
  clean_wins INT NOT NULL DEFAULT 0,
  win_time_total_sec INT NOT NULL DEFAULT 0,
  class_points NUMERIC(5,1) NOT NULL DEFAULT 0,
  tech_diff INT NOT NULL DEFAULT 0,
  place INT NOT NULL,
  PRIMARY KEY (category_id, registration_id)
);

-- ---------------------------------------------------------------------
-- OTP (вспомогательная)
-- ---------------------------------------------------------------------
CREATE TABLE otp_codes (
  id BIGSERIAL PRIMARY KEY,
  phone_or_telegram VARCHAR(64) NOT NULL,
  code VARCHAR(8) NOT NULL,
  expires_at TIMESTAMPTZ NOT NULL,
  used_at TIMESTAMPTZ,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX idx_otp_target ON otp_codes(phone_or_telegram, code, used_at);

-- =====================================================================
-- ФУНКЦИИ И ТРИГГЕРЫ
-- =====================================================================

-- updated_at
CREATE OR REPLACE FUNCTION set_updated_at() RETURNS trigger AS $$
BEGIN
  NEW.updated_at := now();
  RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER trg_users_updated BEFORE UPDATE ON users FOR EACH ROW EXECUTE FUNCTION set_updated_at();
CREATE TRIGGER trg_athletes_updated BEFORE UPDATE ON athletes FOR EACH ROW EXECUTE FUNCTION set_updated_at();
CREATE TRIGGER trg_tournaments_updated BEFORE UPDATE ON tournaments FOR EACH ROW EXECUTE FUNCTION set_updated_at();
CREATE TRIGGER trg_categories_updated BEFORE UPDATE ON categories FOR EACH ROW EXECUTE FUNCTION set_updated_at();
CREATE TRIGGER trg_registrations_updated BEFORE UPDATE ON registrations FOR EACH ROW EXECUTE FUNCTION set_updated_at();
CREATE TRIGGER trg_bouts_updated BEFORE UPDATE ON bouts FOR EACH ROW EXECUTE FUNCTION set_updated_at();
CREATE TRIGGER trg_team_matches_updated BEFORE UPDATE ON team_matches FOR EACH ROW EXECUTE FUNCTION set_updated_at();

-- Проверка допуска на взвешивании
CREATE OR REPLACE FUNCTION validate_weigh_in() RETURNS trigger AS $$
DECLARE
  cat categories%ROWTYPE;
BEGIN
  IF NEW.status = 'weighed_in' AND (OLD.status IS DISTINCT FROM NEW.status) THEN
    SELECT * INTO cat FROM categories WHERE id = NEW.category_id;
    IF NOT NEW.medical_clearance OR NOT NEW.insurance_valid THEN
      RAISE EXCEPTION 'weigh-in requires medical_clearance and insurance_valid'
        USING ERRCODE = 'check_violation';
    END IF;
    IF NEW.exact_weight_kg IS NULL OR NEW.exact_weight_kg > cat.weight_limit_kg THEN
      RAISE EXCEPTION 'weight % exceeds category limit %', NEW.exact_weight_kg, cat.weight_limit_kg
        USING ERRCODE = 'check_violation';
    END IF;
  END IF;
  RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER trg_registrations_weighin
BEFORE UPDATE OF status ON registrations
FOR EACH ROW EXECUTE FUNCTION validate_weigh_in();

-- Пересчёт счёта схватки по журналу событий
CREATE OR REPLACE FUNCTION recalculate_bout_score() RETURNS trigger AS $$
DECLARE
  bid UUID;
  ev RECORD;
  r_score INT := 0; b_score INT := 0;
  r_warn INT := 0;  b_warn INT := 0;
  r_act INT := 0;   b_act INT := 0;
  r_rem INT := 0;   b_rem INT := 0;
  r_hold_sum INT := 0; b_hold_sum INT := 0;
  r_hold INT := 0; b_hold INT := 0;
BEGIN
  bid := COALESCE(NEW.bout_id, OLD.bout_id);

  FOR ev IN
    SELECT corner, event_type
    FROM bout_events
    WHERE bout_id = bid AND is_reverted = false
    ORDER BY created_at ASC, id ASC
  LOOP
    IF ev.corner = 'red' THEN
      CASE ev.event_type
        WHEN 'score_1' THEN r_score := r_score + 1;
        WHEN 'score_2' THEN r_score := r_score + 2;
        WHEN 'score_4' THEN r_score := r_score + 4;
        WHEN 'hold_10' THEN r_hold_sum := r_hold_sum + 2;
        WHEN 'hold_20' THEN r_hold_sum := r_hold_sum + 4;
        WHEN 'activity' THEN r_act := r_act + 1;
        WHEN 'remark'   THEN r_rem := r_rem + 1;
        WHEN 'warning'  THEN r_warn := r_warn + 1;
        ELSE NULL;
      END CASE;
    ELSE
      CASE ev.event_type
        WHEN 'score_1' THEN b_score := b_score + 1;
        WHEN 'score_2' THEN b_score := b_score + 2;
        WHEN 'score_4' THEN b_score := b_score + 4;
        WHEN 'hold_10' THEN b_hold_sum := b_hold_sum + 2;
        WHEN 'hold_20' THEN b_hold_sum := b_hold_sum + 4;
        WHEN 'activity' THEN b_act := b_act + 1;
        WHEN 'remark'   THEN b_rem := b_rem + 1;
        WHEN 'warning'  THEN b_warn := b_warn + 1;
        ELSE NULL;
      END CASE;
    END IF;
  END LOOP;

  -- лимит 4 балла за удержания
  r_hold := LEAST(4, r_hold_sum);
  b_hold := LEAST(4, b_hold_sum);

  r_score := r_score + r_hold;
  b_score := b_score + b_hold;

  -- предупреждения: 2-е → +1 сопернику, 3-е → +2 сопернику
  IF r_warn = 2 THEN b_score := b_score + 1;
  ELSIF r_warn = 3 THEN b_score := b_score + 2;
  END IF;
  IF b_warn = 2 THEN r_score := r_score + 1;
  ELSIF b_warn = 3 THEN r_score := r_score + 2;
  END IF;

  UPDATE bouts SET
    red_score = r_score,
    blue_score = b_score,
    red_warnings = r_warn,
    blue_warnings = b_warn,
    red_activity = r_act,
    blue_activity = b_act,
    red_remarks = r_rem,
    blue_remarks = b_rem,
    red_hold_points = r_hold,
    blue_hold_points = b_hold,
    updated_at = now()
  WHERE id = bid;

  RETURN NULL;
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER trg_bout_events_recalc
AFTER INSERT OR UPDATE OF is_reverted OR DELETE ON bout_events
FOR EACH ROW EXECUTE FUNCTION recalculate_bout_score();

-- Автоперенос победителя и проигравшего по сетке
CREATE OR REPLACE FUNCTION advance_bracket_on_bout_finish() RETURNS trigger AS $$
DECLARE
  node bracket_nodes%ROWTYPE;
  loser UUID;
BEGIN
  IF NEW.status = 'finished' AND OLD.status IS DISTINCT FROM 'finished' AND NEW.winner_reg_id IS NOT NULL THEN
    IF NEW.winner_reg_id = NEW.red_reg_id THEN
      loser := NEW.blue_reg_id;
    ELSE
      loser := NEW.red_reg_id;
    END IF;

    SELECT * INTO node FROM bracket_nodes WHERE bout_id = NEW.id;

    IF FOUND THEN
      IF node.next_win_bout_id IS NOT NULL THEN
        IF node.next_win_corner = 'red' THEN
          UPDATE bouts SET red_reg_id = NEW.winner_reg_id WHERE id = node.next_win_bout_id;
        ELSE
          UPDATE bouts SET blue_reg_id = NEW.winner_reg_id WHERE id = node.next_win_bout_id;
        END IF;
      END IF;

      IF node.next_lose_bout_id IS NOT NULL AND loser IS NOT NULL THEN
        IF node.next_lose_corner = 'red' THEN
          UPDATE bouts SET red_reg_id = loser WHERE id = node.next_lose_bout_id;
        ELSE
          UPDATE bouts SET blue_reg_id = loser WHERE id = node.next_lose_bout_id;
        END IF;
      END IF;
    END IF;
  END IF;
  RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER trg_bout_finish_advance
AFTER UPDATE OF status ON bouts
FOR EACH ROW EXECUTE FUNCTION advance_bracket_on_bout_finish();

-- Пересчёт турнирной таблицы категории
CREATE OR REPLACE FUNCTION refresh_category_standings(p_category_id UUID) RETURNS void AS $$
BEGIN
  DELETE FROM category_standings WHERE category_id = p_category_id;

  WITH regs AS (
    SELECT r.id AS reg_id
    FROM registrations r
    WHERE r.category_id = p_category_id AND r.status = 'weighed_in'
  ),
  stats AS (
    SELECT
      r.reg_id,
      COUNT(b.id) FILTER (WHERE b.status = 'finished') AS fights,
      COUNT(*) FILTER (WHERE b.status = 'finished' AND b.winner_reg_id = r.reg_id) AS wins,
      COUNT(*) FILTER (
        WHERE b.status = 'finished'
          AND b.winner_reg_id = r.reg_id
          AND (
            (b.winner_reg_id = b.red_reg_id  AND b.class_pts_red  = 4) OR
            (b.winner_reg_id = b.blue_reg_id AND b.class_pts_blue = 4)
          )
      ) AS clean_wins,
      COALESCE(SUM(b.duration_sec) FILTER (
        WHERE b.status = 'finished'
          AND b.winner_reg_id = r.reg_id
          AND (
            (b.winner_reg_id = b.red_reg_id  AND b.class_pts_red  = 4) OR
            (b.winner_reg_id = b.blue_reg_id AND b.class_pts_blue = 4)
          )
      ), 0) AS win_time,
      COALESCE(SUM(
        CASE
          WHEN b.red_reg_id  = r.reg_id THEN b.class_pts_red
          WHEN b.blue_reg_id = r.reg_id THEN b.class_pts_blue
          ELSE 0
        END
      ) FILTER (WHERE b.status = 'finished'), 0) AS class_points,
      COALESCE(SUM(
        CASE
          WHEN b.red_reg_id  = r.reg_id THEN b.red_score  - b.blue_score
          WHEN b.blue_reg_id = r.reg_id THEN b.blue_score - b.red_score
          ELSE 0
        END
      ) FILTER (WHERE b.status = 'finished'), 0) AS tech_diff
    FROM regs r
    LEFT JOIN bouts b
      ON b.status = 'finished'
     AND (b.red_reg_id = r.reg_id OR b.blue_reg_id = r.reg_id)
    GROUP BY r.reg_id
  )
  INSERT INTO category_standings
    (category_id, registration_id, fights, wins, clean_wins,
     win_time_total_sec, class_points, tech_diff, place)
  SELECT
    p_category_id,
    reg_id,
    fights,
    wins,
    clean_wins,
    win_time,
    class_points,
    tech_diff,
    ROW_NUMBER() OVER (
      ORDER BY class_points DESC, wins DESC, clean_wins DESC,
               win_time ASC, tech_diff DESC
    )
  FROM stats;
END;
$$ LANGUAGE plpgsql;

-- Обёртка-триггер: после завершения схватки пересчитать таблицу категории
CREATE OR REPLACE FUNCTION trg_refresh_standings_after_finish() RETURNS trigger AS $$
BEGIN
  IF NEW.status = 'finished' AND OLD.status IS DISTINCT FROM 'finished' THEN
    PERFORM refresh_category_standings(NEW.category_id);
  END IF;
  RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER trg_bout_finish_standings
AFTER UPDATE OF status ON bouts
FOR EACH ROW EXECUTE FUNCTION trg_refresh_standings_after_finish();

COMMIT;