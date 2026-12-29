-- 012_frozen_club: Verein eingefrorener Athleten (Plan 2026-12-28-turnierabrechnung-2c, Task 4).
-- Einspielen per phpMyAdmin (Import) oder mit App\Migrator, nach 011_seed_tournament_flow.sql.
-- Nur Strukturänderungen. MariaDB nimmt sie nicht zurück, wenn ein Import mittendrin abbricht. IF NOT EXISTS erlaubt
-- dann, die Datei einfach noch einmal zu importieren.
-- Der Export für netXP findet damit die jetzige Vereinsnummer, auch wenn der Verein inzwischen anders heißt.

ALTER TABLE tournament_participants
    ADD COLUMN IF NOT EXISTS frozen_club_id INT UNSIGNED NULL;

ALTER TABLE tournament_participants
    ADD CONSTRAINT fk_tournament_participants_frozen_club FOREIGN KEY IF NOT EXISTS (frozen_club_id) REFERENCES clubs (id);

INSERT INTO schema_migrations (filename) VALUES ('012_frozen_club.sql');
