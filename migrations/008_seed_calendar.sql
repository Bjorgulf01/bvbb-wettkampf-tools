-- 008_seed_calendar: Rolle lead_coach und Rechte für die Turnierplanung (Plan 2026-12-27-turnierplanung, S10).
-- Einspielen per phpMyAdmin (Import) oder mit App\Migrator, nach 007_calendar.sql.
-- Nur Datenänderungen. App\Migrator führt sie in einer Transaktion aus und die Datei trägt sich am Ende selbst ein.
-- Bricht ein Import in phpMyAdmin mittendrin ab: vor dem neuen Versuch die Rolle lead_coach samt Rechten und alle
-- Rechte calendar… aus role_permissions löschen.
-- lead_coach = „Verantwortlicher Trainer“: darf alles, was coach darf, dazu importieren und Prioritäten setzen.
-- Bekommt coach später neue Rechte, braucht lead_coach sie in derselben Migration auch.

INSERT INTO roles (role_key) VALUES ('lead_coach');

-- Zuerst die Kopie aller bisherigen Rechte von coach, dann die Rechte der Turnierplanung für alle Rollen.
INSERT INTO role_permissions (role_id, perm_group, mode)
SELECT l.id, p.perm_group, p.mode
FROM role_permissions p
JOIN roles c ON c.id = p.role_id AND c.role_key = 'coach'
JOIN roles l ON l.role_key = 'lead_coach';

INSERT INTO role_permissions (role_id, perm_group, mode)
SELECT r.id, g.perm_group, g.mode
FROM roles r
JOIN (
              SELECT 'admin'         AS role_key, 'calendar'             AS perm_group, 'read' AS mode
    UNION ALL SELECT 'admin',         'calendar.import',      'write'
    UNION ALL SELECT 'admin',         'calendar.priority',    'write'
    UNION ALL SELECT 'admin',         'calendar.nominations', 'write'

    UNION ALL SELECT 'lead_coach',    'calendar',             'read'
    UNION ALL SELECT 'lead_coach',    'calendar.import',      'write'
    UNION ALL SELECT 'lead_coach',    'calendar.priority',    'write'
    UNION ALL SELECT 'lead_coach',    'calendar.nominations', 'write'

    UNION ALL SELECT 'coach',         'calendar',             'read'
    UNION ALL SELECT 'coach',         'calendar.priority',    'read'
    UNION ALL SELECT 'coach',         'calendar.nominations', 'write'

    UNION ALL SELECT 'reviewer',      'calendar',             'read'
    UNION ALL SELECT 'reviewer',      'calendar.priority',    'write'
    UNION ALL SELECT 'reviewer',      'calendar.nominations', 'read'

    UNION ALL SELECT 'roster_editor', 'calendar',             'read'
) g ON g.role_key = r.role_key;

INSERT INTO schema_migrations (filename) VALUES ('008_seed_calendar.sql');
