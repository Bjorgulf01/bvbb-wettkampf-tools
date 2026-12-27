-- 007_calendar: Schema für die Turnierplanung (Plan 2026-12-27-turnierplanung, Task 1).
-- Einspielen per phpMyAdmin (Import) oder mit App\Migrator, vor 008_seed_calendar.sql.
-- Nur Schema. MariaDB beendet bei DDL die Transaktion implizit, deshalb gibt es IF NOT EXISTS:
-- Nach einem Abbruch ist ein neuer Lauf möglich. Die Datei trägt sich am Ende selbst ein.
-- Der Kalender ist getrennt von den Turnieren der Abrechnung (tournaments).

-- Turniere im Kalender. priority: 1 sehr interessant bis 5 ausgeblendet, leer heißt offen.
-- manual_fields: von Hand geänderte Felder (kommagetrennt), die ein Import nicht überschreibt.
-- tournament_id: das daraus entstandene Turnier der Abrechnung. Wird es gelöscht, ist der Plan wieder frei.
CREATE TABLE IF NOT EXISTS calendar_events (
    id               INT UNSIGNED     NOT NULL AUTO_INCREMENT PRIMARY KEY,
    title            VARCHAR(190)     NOT NULL,
    place            VARCHAR(190)     NULL,
    postal_code      VARCHAR(12)      NULL,
    country          VARCHAR(60)      NULL,
    start_date       DATE             NOT NULL,
    end_date         DATE             NOT NULL,
    entry_deadline   DATE             NULL,
    organizer        VARCHAR(40)      NOT NULL,
    event_type       VARCHAR(40)      NULL,
    category         VARCHAR(100)     NULL,
    tournament_url   VARCHAR(500)     NULL,
    announcement_url VARCHAR(500)     NULL,
    cancelled        TINYINT(1)       NOT NULL DEFAULT 0,
    manual_fields    VARCHAR(500)     NOT NULL DEFAULT '',
    priority         TINYINT UNSIGNED NULL,
    priority_by      INT UNSIGNED     NULL,
    priority_at      DATETIME         NULL,
    tournament_id    INT UNSIGNED     NULL,
    created_by       INT UNSIGNED     NULL,
    created_at       DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY ix_calendar_events_start (start_date),
    UNIQUE KEY uq_calendar_events_tournament (tournament_id),
    CONSTRAINT ck_calendar_events_dates CHECK (end_date >= start_date),
    CONSTRAINT ck_calendar_events_priority CHECK (priority IS NULL OR priority BETWEEN 1 AND 5),
    CONSTRAINT fk_calendar_events_priority_by FOREIGN KEY (priority_by) REFERENCES users (id),
    CONSTRAINT fk_calendar_events_tournament FOREIGN KEY (tournament_id) REFERENCES tournaments (id) ON DELETE SET NULL,
    CONSTRAINT fk_calendar_events_created_by FOREIGN KEY (created_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Altersklassen je Turnier. priority ist die Abweichung für diese AK, leer heißt: wie das Turnier.
CREATE TABLE IF NOT EXISTS calendar_event_classes (
    event_id    INT UNSIGNED     NOT NULL,
    ak          ENUM('U09', 'U11', 'U13', 'U15', 'U17', 'U19', 'O19') NOT NULL,
    disciplines VARCHAR(60)      NULL,
    priority    TINYINT UNSIGNED NULL,
    PRIMARY KEY (event_id, ak),
    CONSTRAINT ck_calendar_event_classes_priority CHECK (priority IS NULL OR priority BETWEEN 1 AND 5),
    CONSTRAINT fk_calendar_event_classes_event FOREIGN KEY (event_id) REFERENCES calendar_events (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Übernommene Importe. list_date ist der Stand der Liste, falls die Datei ihn nennt.
CREATE TABLE IF NOT EXISTS calendar_imports (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    source          VARCHAR(20)  NOT NULL,
    format          VARCHAR(40)  NOT NULL,
    list_date       DATE         NULL,
    imported_by     INT UNSIGNED NOT NULL,
    imported_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_count   INT UNSIGNED NOT NULL DEFAULT 0,
    updated_count   INT UNSIGNED NOT NULL DEFAULT 0,
    unchanged_count INT UNSIGNED NOT NULL DEFAULT 0,
    merged_count    INT UNSIGNED NOT NULL DEFAULT 0,
    skipped_count   INT UNSIGNED NOT NULL DEFAULT 0,
    KEY ix_calendar_imports_source (source, imported_at),
    CONSTRAINT fk_calendar_imports_imported_by FOREIGN KEY (imported_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Herkunft je Turnier, mehrere Quellen möglich. external_id fehlt oft und kommt später dazu.
-- source_key ist nicht eindeutig: Zwei Turniere dürfen gleich heißen, wenn ihre Kennungen verschieden sind.
-- values_json: die zuletzt gelesenen Werte dieser Quelle.
CREATE TABLE IF NOT EXISTS calendar_event_sources (
    id             INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    event_id       INT UNSIGNED NOT NULL,
    source         VARCHAR(20)  NOT NULL,
    external_id    VARCHAR(64)  NULL,
    source_key     VARCHAR(255) NOT NULL,
    values_json    TEXT         NOT NULL,
    last_import_id INT UNSIGNED NULL,
    UNIQUE KEY uq_calendar_event_sources_external (source, external_id),
    KEY ix_calendar_event_sources_key (source, source_key),
    CONSTRAINT fk_calendar_event_sources_event FOREIGN KEY (event_id) REFERENCES calendar_events (id) ON DELETE CASCADE,
    CONSTRAINT fk_calendar_event_sources_import FOREIGN KEY (last_import_id) REFERENCES calendar_imports (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Vorgemerkte Athleten.
CREATE TABLE IF NOT EXISTS calendar_nominations (
    event_id   INT UNSIGNED NOT NULL,
    player_id  INT UNSIGNED NOT NULL,
    created_by INT UNSIGNED NULL,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (event_id, player_id),
    CONSTRAINT fk_calendar_nominations_event FOREIGN KEY (event_id) REFERENCES calendar_events (id) ON DELETE CASCADE,
    CONSTRAINT fk_calendar_nominations_player FOREIGN KEY (player_id) REFERENCES players (id),
    CONSTRAINT fk_calendar_nominations_created_by FOREIGN KEY (created_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO schema_migrations (filename) VALUES ('007_calendar.sql');
