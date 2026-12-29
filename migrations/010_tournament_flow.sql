-- 010_tournament_flow: Bestätigen, Prüfen und Exportieren von Turnieren (Plan 2026-12-28-turnierabrechnung-2c, Task 2).
-- Einspielen per phpMyAdmin (Import) oder mit App\Migrator, nach 009_school_letters.sql.
-- Nur Strukturänderungen. MariaDB nimmt sie nicht zurück, wenn ein Import mittendrin abbricht. IF NOT EXISTS erlaubt
-- dann, die Datei einfach noch einmal zu importieren.
-- confirmation: submitted = Betreuer hat alles eingetragen, none = reicht nichts ein, NULL = noch nicht bestätigt.
-- revision zählt die geprüften Fassungen, replaced_checked_at ist das Prüfdatum der ersetzten Fassung.

ALTER TABLE tournament_coaches
    ADD COLUMN IF NOT EXISTS confirmation ENUM('submitted', 'none') NULL,
    ADD COLUMN IF NOT EXISTS confirmed_by INT UNSIGNED NULL;

ALTER TABLE tournament_coaches
    ADD CONSTRAINT fk_tournament_coaches_confirmed_by FOREIGN KEY IF NOT EXISTS (confirmed_by) REFERENCES users (id);

ALTER TABLE tournaments
    ADD COLUMN IF NOT EXISTS reviewed_name       VARCHAR(190)      NULL,
    ADD COLUMN IF NOT EXISTS revision            SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    ADD COLUMN IF NOT EXISTS replaced_checked_at DATETIME          NULL;

ALTER TABLE tournament_expenses
    ADD COLUMN IF NOT EXISTS frozen_payer_name VARCHAR(205) NULL;

CREATE TABLE IF NOT EXISTS tournament_exports (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    tournament_id INT UNSIGNED NOT NULL,
    kind          ENUM('netxp', 'guests') NOT NULL,
    created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_by    INT UNSIGNED NULL,
    rows_json     LONGTEXT     NOT NULL,
    KEY ix_tournament_exports_tournament (tournament_id, kind, id),
    CONSTRAINT fk_tournament_exports_tournament FOREIGN KEY (tournament_id) REFERENCES tournaments (id) ON DELETE CASCADE,
    CONSTRAINT fk_tournament_exports_created_by FOREIGN KEY (created_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO schema_migrations (filename) VALUES ('010_tournament_flow.sql');
