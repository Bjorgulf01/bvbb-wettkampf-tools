-- 009_school_letters: Recht für Schulbefreiungen (Plan 2026-12-28-schulbefreiungen, Task 1).
-- Einspielen per phpMyAdmin (Import) oder mit App\Migrator, nach 008_seed_calendar.sql.
-- Nur Datenänderungen. App\Migrator führt sie in einer Transaktion aus und die Datei trägt sich am Ende selbst ein.
-- Bricht ein Import in phpMyAdmin mittendrin ab: vor dem neuen Versuch das Recht calendar.school_letters aus
-- role_permissions löschen.
-- calendar.school_letters gibt genau ein privates Feld frei: die Schule (player_private.school) der Vorgemerkten.
-- Weitere Rollen bekommen das Recht nur nach Entscheidung des Projektinhabers.

INSERT INTO role_permissions (role_id, perm_group, mode)
SELECT id, 'calendar.school_letters', 'read' FROM roles WHERE role_key = 'admin';

INSERT INTO schema_migrations (filename) VALUES ('009_school_letters.sql');
