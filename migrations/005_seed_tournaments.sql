-- 005_seed_tournaments: Rechte und Vorgaben für die Turnierabrechnung, Stufe 2a (Plan 2026-11-29-turnierabrechnung-2a, Task 1).
-- Einspielen per phpMyAdmin (Import) oder mit App\Migrator, nach 004_tournaments.sql.
-- Nur Datenänderungen, läuft deshalb vollständig in einer Transaktion. Die Datei trägt sich am Ende selbst ein.
-- tournaments = eigene Turniere (Betreuer des Turniers), tournaments.all = alle Turniere.
-- tournaments.review und tournaments.export kommen erst mit Stufe 2c.

INSERT INTO role_permissions (role_id, perm_group, mode)
SELECT r.id, g.perm_group, g.mode
FROM roles r
JOIN (
              SELECT 'admin'         AS role_key, 'tournaments'     AS perm_group, 'write' AS mode
    UNION ALL SELECT 'admin',         'tournaments.all', 'write'
    UNION ALL SELECT 'admin',         'coaches',         'write'
    UNION ALL SELECT 'admin',         'settings.fees',   'write'

    UNION ALL SELECT 'roster_editor', 'coaches',         'write'

    UNION ALL SELECT 'health_staff',  'coaches',         'read'

    UNION ALL SELECT 'reviewer',      'tournaments.all', 'read'
    UNION ALL SELECT 'reviewer',      'coaches',         'read'

    UNION ALL SELECT 'coach',         'tournaments',     'write'
    UNION ALL SELECT 'coach',         'coaches',         'read'

    UNION ALL SELECT 'basic',         'coaches',         'read'
) g ON g.role_key = r.role_key;

-- Zentrale Sätze: Geschwisterkind 75 %, Absage 50 %, anderer Landesverband noch nicht festgelegt.
INSERT INTO fee_settings (id, sibling_pct, cancel_pct, guest_pct) VALUES (1, 75, 50, NULL);

-- Kostenpunkte aus dem Prototyp, ohne „Vorschuss“ (ein Vorschuss ist keine Ausgabe).
INSERT INTO setting_lists (kind, label, position) VALUES
    ('cost_item', 'Reisekosten', 1),
    ('cost_item', 'Unterkunft', 2),
    ('cost_item', 'Unterkunftsverpflegung', 3),
    ('cost_item', 'Verpflegung', 4),
    ('cost_item', 'Bälle', 5),
    ('cost_item', 'Startgeld', 6),
    ('cost_item', 'sonstige Kosten', 7);

-- Buchungskonten aus dem Prototyp.
INSERT INTO setting_lists (kind, label, position) VALUES
    ('account', 'Wettkämpfe BER/BRA', 1),
    ('account', 'Wettkämpfe BER', 2),
    ('account', 'Sonstige Kosten LS BER', 3),
    ('account', 'Sonstige Kosten LLZ BER', 4),
    ('account', 'Maßnahmen BVBB BER', 5),
    ('account', 'Maßn. BVBB BER/BRA', 6),
    ('account', 'Lehrgänge DBV BRA/BER', 7),
    ('account', 'Lehrgänge DBV BRA', 8),
    ('account', 'Lehrgänge DBV BER', 9),
    ('account', 'Lehrgänge BVBB', 10),
    ('account', 'Honorare LLZ BER', 11),
    ('account', 'Hon. Stg. Maßn. BRA', 12),
    ('account', 'Hon. Stg. Maßn. BER/BRA', 13),
    ('account', 'Hon. Stg. Maßn. BER', 14);

INSERT INTO schema_migrations (filename) VALUES ('005_seed_tournaments.sql');
