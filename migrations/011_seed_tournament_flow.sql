-- 011_seed_tournament_flow: Rechte zum Prüfen und Exportieren (Plan 2026-12-28-turnierabrechnung-2c, Task 2).
-- Einspielen per phpMyAdmin (Import) oder mit App\Migrator, nach 010_tournament_flow.sql.
-- Nur Datenänderungen. App\Migrator führt sie in einer Transaktion aus und die Datei trägt sich am Ende selbst ein.
-- Bricht ein Import in phpMyAdmin mittendrin ab: vor dem neuen Versuch die Rechte tournaments.review und
-- tournaments.export aus role_permissions löschen.
-- Nur Administrator und Prüfer. Trainer und verantwortliche Trainer bekommen nichts Neues.

INSERT INTO role_permissions (role_id, perm_group, mode)
SELECT r.id, g.perm_group, 'write'
FROM roles r
JOIN (SELECT 'tournaments.review' AS perm_group UNION ALL SELECT 'tournaments.export') g
WHERE r.role_key IN ('admin', 'reviewer');

INSERT INTO schema_migrations (filename) VALUES ('011_seed_tournament_flow.sql');
