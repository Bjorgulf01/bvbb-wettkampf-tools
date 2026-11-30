-- 004_tournaments: Schema für die Turnierabrechnung, Stufe 2a (Plan 2026-11-29-turnierabrechnung-2a, Task 1).
-- Einspielen per phpMyAdmin (Import) oder mit App\Migrator, vor 005_seed_tournaments.sql.
-- Nur Schema. MariaDB beendet bei DDL die Transaktion implizit, deshalb gibt es IF NOT EXISTS:
-- Nach einem Abbruch ist ein neuer Lauf möglich. Die Datei trägt sich am Ende selbst ein.
-- Beträge sind ganze Cent, Sätze ganze Prozent (0 bis 1000).

-- nuLiga-ID des Spielers (Format 08-NNNNNN), freiwillig, eindeutig, wenn gesetzt.
ALTER TABLE players
    ADD COLUMN IF NOT EXISTS nuliga_id VARCHAR(9) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER list_no,
    ADD UNIQUE KEY IF NOT EXISTS uq_players_nuliga_id (nuliga_id);

-- Betreuerliste. Betreuer werden nie gelöscht, nur auf passiv gesetzt.
-- Keine IBAN und keine Anschrift (liegen in DiGS).
CREATE TABLE IF NOT EXISTS coaches (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    last_name  VARCHAR(100) NOT NULL,
    first_name VARCHAR(100) NOT NULL,
    active     TINYINT(1)   NOT NULL DEFAULT 1,
    user_id    INT UNSIGNED NULL,
    player_id  INT UNSIGNED NULL,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_coaches_user (user_id),
    UNIQUE KEY uq_coaches_player (player_id),
    KEY ix_coaches_name (last_name, first_name),
    CONSTRAINT fk_coaches_user FOREIGN KEY (user_id) REFERENCES users (id),
    CONSTRAINT fk_coaches_player FOREIGN KEY (player_id) REFERENCES players (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Zentrale Sätze, genau eine Zeile. guest_pct leer heißt: Betrag je Athlet von Hand.
CREATE TABLE IF NOT EXISTS fee_settings (
    id          TINYINT UNSIGNED  NOT NULL PRIMARY KEY,
    sibling_pct SMALLINT UNSIGNED NOT NULL,
    cancel_pct  SMALLINT UNSIGNED NOT NULL,
    guest_pct   SMALLINT UNSIGNED NULL,
    CONSTRAINT ck_fee_settings_single CHECK (id = 1),
    CONSTRAINT ck_fee_settings_sibling CHECK (sibling_pct <= 1000),
    CONSTRAINT ck_fee_settings_cancel CHECK (cancel_pct <= 1000),
    CONSTRAINT ck_fee_settings_guest CHECK (guest_pct IS NULL OR guest_pct <= 1000)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Listen der Verwaltung: Kostenpunkte und Buchungskonten. Turniere und Ausgaben speichern den Text.
CREATE TABLE IF NOT EXISTS setting_lists (
    id       INT UNSIGNED      NOT NULL AUTO_INCREMENT PRIMARY KEY,
    kind     ENUM('cost_item', 'account') NOT NULL,
    label    VARCHAR(100)      NOT NULL,
    position SMALLINT UNSIGNED NOT NULL,
    active   TINYINT(1)        NOT NULL DEFAULT 1,
    UNIQUE KEY uq_setting_lists_label (kind, label)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Turniere. Die Sätze werden beim Anlegen aus fee_settings kopiert.
CREATE TABLE IF NOT EXISTS tournaments (
    id             INT UNSIGNED      NOT NULL AUTO_INCREMENT PRIMARY KEY,
    kind           ENUM('tournament', 'course', 'screening') NOT NULL DEFAULT 'tournament',
    title          VARCHAR(190)      NOT NULL,
    place          VARCHAR(190)      NOT NULL,
    start_date     DATE              NOT NULL,
    end_date       DATE              NOT NULL,
    status         ENUM('planning', 'accounting', 'review', 'checked') NOT NULL DEFAULT 'planning',
    base_fee_cents INT UNSIGNED      NOT NULL,
    sibling_pct    SMALLINT UNSIGNED NOT NULL,
    cancel_pct     SMALLINT UNSIGNED NOT NULL,
    guest_pct      SMALLINT UNSIGNED NULL,
    account        VARCHAR(100)      NULL,
    info           TEXT              NULL,
    created_by     INT UNSIGNED      NULL,
    reviewed_by    INT UNSIGNED      NULL,
    reviewed_at    DATETIME          NULL,
    return_comment TEXT              NULL,
    created_at     DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY ix_tournaments_start (start_date),
    CONSTRAINT ck_tournaments_dates CHECK (end_date >= start_date),
    CONSTRAINT fk_tournaments_created_by FOREIGN KEY (created_by) REFERENCES users (id),
    CONSTRAINT fk_tournaments_reviewed_by FOREIGN KEY (reviewed_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Betreuer je Turnier. Vorschuss, Bestätigung und eingefrorener Name werden ab 2b und 2c genutzt.
CREATE TABLE IF NOT EXISTS tournament_coaches (
    tournament_id INT UNSIGNED NOT NULL,
    coach_id      INT UNSIGNED NOT NULL,
    advance_cents INT UNSIGNED NOT NULL DEFAULT 0,
    confirmed_at  DATETIME     NULL,
    frozen_name   VARCHAR(205) NULL,
    PRIMARY KEY (tournament_id, coach_id),
    KEY ix_tournament_coaches_coach (coach_id),
    CONSTRAINT fk_tournament_coaches_tournament FOREIGN KEY (tournament_id) REFERENCES tournaments (id) ON DELETE CASCADE,
    CONSTRAINT fk_tournament_coaches_coach FOREIGN KEY (coach_id) REFERENCES coaches (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Athleten je Turnier. Die Teilnahme folgt aus dem Fall (cancel = abgesagt).
-- Die eingefrorenen Felder bleiben leer bis zum Wechsel auf „Zur Prüfung“ (2c).
CREATE TABLE IF NOT EXISTS tournament_participants (
    id                   INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    tournament_id        INT UNSIGNED NOT NULL,
    player_id            INT UNSIGNED NOT NULL,
    fee_case             ENUM('normal', 'sibling', 'cancel', 'guest', 'special') NOT NULL,
    fee_cents            INT UNSIGNED NOT NULL,
    fee_overridden       TINYINT(1)   NOT NULL DEFAULT 0,
    fee_reason           VARCHAR(190) NULL,
    frozen_last_name     VARCHAR(100) NULL,
    frozen_first_name    VARCHAR(100) NULL,
    frozen_club_name     VARCHAR(190) NULL,
    frozen_club_short    VARCHAR(20)  NULL,
    frozen_state         CHAR(3) CHARACTER SET ascii COLLATE ascii_bin NULL,
    frozen_member_no     VARCHAR(20)  NULL,
    frozen_nuliga_id     VARCHAR(9) CHARACTER SET ascii COLLATE ascii_bin NULL,
    frozen_gender        VARCHAR(10)  NULL,
    frozen_birth_year    SMALLINT UNSIGNED NULL,
    frozen_ak            VARCHAR(5)   NULL,
    frozen_roster_status VARCHAR(10)  NULL,
    UNIQUE KEY uq_tournament_participants (tournament_id, player_id),
    KEY ix_tournament_participants_player (player_id),
    CONSTRAINT fk_tournament_participants_tournament FOREIGN KEY (tournament_id) REFERENCES tournaments (id) ON DELETE CASCADE,
    CONSTRAINT fk_tournament_participants_player FOREIGN KEY (player_id) REFERENCES players (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Ausgaben. payer_coach_id leer heißt Kreditkarte des Verbands.
CREATE TABLE IF NOT EXISTS tournament_expenses (
    id             INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    tournament_id  INT UNSIGNED NOT NULL,
    spent_on       DATE         NULL,
    cost_item      VARCHAR(100) NOT NULL,
    description    VARCHAR(190) NOT NULL DEFAULT '',
    amount_cents   INT          NOT NULL,
    payer_coach_id INT UNSIGNED NULL,
    foreign_note   VARCHAR(100) NULL,
    created_by     INT UNSIGNED NULL,
    created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY ix_tournament_expenses_tournament (tournament_id),
    CONSTRAINT fk_tournament_expenses_tournament FOREIGN KEY (tournament_id) REFERENCES tournaments (id) ON DELETE CASCADE,
    CONSTRAINT fk_tournament_expenses_payer FOREIGN KEY (payer_coach_id) REFERENCES coaches (id),
    CONSTRAINT fk_tournament_expenses_created_by FOREIGN KEY (created_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO schema_migrations (filename) VALUES ('004_tournaments.sql');
