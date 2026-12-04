-- beispielturniere: drei Beispielturniere für die Vorschau und die Prüfung der Turnierabrechnung.
-- Nur für den Test-Webspace oder die lokale Vorschau, NIE im Echtbetrieb einspielen.
-- Voraussetzung: Testkaderliste (erfundene Daten) ist importiert, Migrationen bis 006 sind eingespielt.
-- Einspielen per phpMyAdmin (Import, Zeichensatz utf-8) oder mit tools/dev-env/seed-preview.php.
-- Die Datei schreibt keinen Eintrag ins Änderungsprotokoll (audit_log) und nicht in schema_migrations.
-- Wiederholbar: Sie löscht nur die drei Turniere mit den Titeln unten (samt Athleten, Betreuern, Ausgaben)
-- und legt sie neu an. Spieler, Vereine, Listen und Sätze werden nie gelöscht oder geändert.
-- Fehlende Benutzer, Betreuer und Spieler werden angelegt, vorhandene unverändert übernommen.
-- Einzige Ausnahme: Gibt es noch keinen mit der Testperson „trainer“ verknüpften Betreuer, aber einen
-- Betreuer „Training, Tina“ ohne Benutzer, wird er mit ihr verknüpft.
-- Alle Namen sind erfunden. Beträge in Cent.

SET NAMES utf8mb4;

START TRANSACTION;

-- 1. Die drei Turniere entfernen (Athleten, Betreuer, Ausgaben, Einnahmen folgen per ON DELETE CASCADE).
DELETE FROM tournaments WHERE title IN (
    'Beispiel: Ranglistenturnier U11/U13 (geplant)',
    'Beispiel: Internationales Jugendturnier U13/U15',
    'Beispiel: Ranglistenturnier U15/U17 (Stolpersteine)'
);

-- 2. Testpersonen anlegen, wenn sie fehlen. Rollen nur beim Anlegen.
SET @new_trainer = NOT EXISTS (SELECT 1 FROM users WHERE subject = 'test:trainer');
INSERT INTO users (subject, name, email)
SELECT 'test:trainer', 'Tina Training', 'trainer@example.org' FROM (SELECT 1) d
WHERE NOT EXISTS (SELECT 1 FROM users WHERE subject = 'test:trainer');
INSERT INTO user_roles (user_id, role_id)
SELECT u.id, r.id FROM users u JOIN roles r ON r.role_key = 'coach'
WHERE u.subject = 'test:trainer' AND @new_trainer = 1;

SET @new_theo = NOT EXISTS (SELECT 1 FROM users WHERE subject = 'test:trainer-kaderpflege');
INSERT INTO users (subject, name, email)
SELECT 'test:trainer-kaderpflege', 'Theo Doppelrolle', 'doppelrolle@example.org' FROM (SELECT 1) d
WHERE NOT EXISTS (SELECT 1 FROM users WHERE subject = 'test:trainer-kaderpflege');
INSERT INTO user_roles (user_id, role_id)
SELECT u.id, r.id FROM users u JOIN roles r ON r.role_key IN ('coach', 'roster_editor')
WHERE u.subject = 'test:trainer-kaderpflege' AND @new_theo = 1;

SET @tina_user = (SELECT MIN(id) FROM users WHERE subject = 'test:trainer');

-- 3. Betreuer. Tina = der Betreuer der Testperson „trainer“.
SET @tina = (SELECT MIN(id) FROM coaches WHERE user_id = @tina_user);
SET @tina_old = (SELECT MIN(id) FROM coaches
    WHERE last_name = 'Training' AND first_name = 'Tina' AND user_id IS NULL AND @tina IS NULL);
UPDATE coaches SET user_id = @tina_user WHERE id = @tina_old;
INSERT INTO coaches (last_name, first_name, user_id)
SELECT 'Training', 'Tina', @tina_user FROM (SELECT 1) d WHERE @tina IS NULL AND @tina_old IS NULL;
SET @tina = (SELECT MIN(id) FROM coaches WHERE user_id = @tina_user);

INSERT INTO coaches (last_name, first_name)
SELECT 'Netz', 'Nele' FROM (SELECT 1) d
WHERE NOT EXISTS (SELECT 1 FROM coaches WHERE last_name = 'Netz' AND first_name = 'Nele');
SET @netz = (SELECT MIN(id) FROM coaches WHERE last_name = 'Netz' AND first_name = 'Nele');

INSERT INTO coaches (last_name, first_name)
SELECT 'Feder', 'Finn' FROM (SELECT 1) d
WHERE NOT EXISTS (SELECT 1 FROM coaches WHERE last_name = 'Feder' AND first_name = 'Finn');
SET @feder = (SELECT MIN(id) FROM coaches WHERE last_name = 'Feder' AND first_name = 'Finn');

-- 4. Athleten: vorhandene (Name und Vorname) werden genommen, fehlende angelegt.
--    Verein: aktiver Verein mit genau diesem Namen, sonst mit diesem Alias, sonst ohne Zuordnung.

-- Eckhardt, Hanna
INSERT INTO players (last_name, first_name, club_name, club_id, gender, birth_year, roster_status, active)
SELECT 'Eckhardt', 'Hanna', 'SG RW Neuenhagen',
    COALESCE((SELECT MIN(id) FROM clubs WHERE active = 1 AND name = 'SG RW Neuenhagen'),
             (SELECT MIN(c.id) FROM clubs c JOIN club_aliases a ON a.club_id = c.id WHERE c.active = 1 AND a.alias = 'SG RW Neuenhagen')),
    'w', 2016, 'LK', 1
FROM (SELECT 1) d
WHERE NOT EXISTS (SELECT 1 FROM players WHERE last_name = 'Eckhardt' AND first_name = 'Hanna');
SET @p_eckhardt = (SELECT MIN(id) FROM players WHERE last_name = 'Eckhardt' AND first_name = 'Hanna');

-- Kellermann, Bruno
INSERT INTO players (last_name, first_name, club_name, club_id, gender, birth_year, roster_status, active)
SELECT 'Kellermann', 'Bruno', 'BC Potsdam',
    COALESCE((SELECT MIN(id) FROM clubs WHERE active = 1 AND name = 'BC Potsdam'),
             (SELECT MIN(c.id) FROM clubs c JOIN club_aliases a ON a.club_id = c.id WHERE c.active = 1 AND a.alias = 'BC Potsdam')),
    'm', 2016, 'LK', 1
FROM (SELECT 1) d
WHERE NOT EXISTS (SELECT 1 FROM players WHERE last_name = 'Kellermann' AND first_name = 'Bruno');
SET @p_kellermann = (SELECT MIN(id) FROM players WHERE last_name = 'Kellermann' AND first_name = 'Bruno');

-- Mädler, Henri
INSERT INTO players (last_name, first_name, club_name, club_id, gender, birth_year, roster_status, active)
SELECT 'Mädler', 'Henri', 'SV Berliner Brauereien',
    COALESCE((SELECT MIN(id) FROM clubs WHERE active = 1 AND name = 'SV Berliner Brauereien'),
             (SELECT MIN(c.id) FROM clubs c JOIN club_aliases a ON a.club_id = c.id WHERE c.active = 1 AND a.alias = 'SV Berliner Brauereien')),
    'm', 2017, 'LK', 1
FROM (SELECT 1) d
WHERE NOT EXISTS (SELECT 1 FROM players WHERE last_name = 'Mädler' AND first_name = 'Henri');
SET @p_maedler = (SELECT MIN(id) FROM players WHERE last_name = 'Mädler' AND first_name = 'Henri');

-- Jessen, Mathilde
INSERT INTO players (last_name, first_name, club_name, club_id, gender, birth_year, roster_status, active)
SELECT 'Jessen', 'Mathilde', 'Berliner SC',
    COALESCE((SELECT MIN(id) FROM clubs WHERE active = 1 AND name = 'Berliner SC'),
             (SELECT MIN(c.id) FROM clubs c JOIN club_aliases a ON a.club_id = c.id WHERE c.active = 1 AND a.alias = 'Berliner SC')),
    'w', 2016, 'SK', 1
FROM (SELECT 1) d
WHERE NOT EXISTS (SELECT 1 FROM players WHERE last_name = 'Jessen' AND first_name = 'Mathilde');
SET @p_jessen = (SELECT MIN(id) FROM players WHERE last_name = 'Jessen' AND first_name = 'Mathilde');

-- Dietzel, Paula
INSERT INTO players (last_name, first_name, club_name, club_id, gender, birth_year, roster_status, active)
SELECT 'Dietzel', 'Paula', 'BC Tempelhof',
    COALESCE((SELECT MIN(id) FROM clubs WHERE active = 1 AND name = 'BC Tempelhof'),
             (SELECT MIN(c.id) FROM clubs c JOIN club_aliases a ON a.club_id = c.id WHERE c.active = 1 AND a.alias = 'BC Tempelhof')),
    'w', 2013, 'SK', 1
FROM (SELECT 1) d
WHERE NOT EXISTS (SELECT 1 FROM players WHERE last_name = 'Dietzel' AND first_name = 'Paula');
SET @p_dietzel = (SELECT MIN(id) FROM players WHERE last_name = 'Dietzel' AND first_name = 'Paula');

-- Gerlach, Gustav
INSERT INTO players (last_name, first_name, club_name, club_id, gender, birth_year, roster_status, active)
SELECT 'Gerlach', 'Gustav', 'BC Potsdam',
    COALESCE((SELECT MIN(id) FROM clubs WHERE active = 1 AND name = 'BC Potsdam'),
             (SELECT MIN(c.id) FROM clubs c JOIN club_aliases a ON a.club_id = c.id WHERE c.active = 1 AND a.alias = 'BC Potsdam')),
    'm', 2013, 'SK', 1
FROM (SELECT 1) d
WHERE NOT EXISTS (SELECT 1 FROM players WHERE last_name = 'Gerlach' AND first_name = 'Gustav');
SET @p_gerlach = (SELECT MIN(id) FROM players WHERE last_name = 'Gerlach' AND first_name = 'Gustav');

-- Nowotny, Malte
INSERT INTO players (last_name, first_name, club_name, club_id, gender, birth_year, roster_status, active)
SELECT 'Nowotny', 'Malte', 'SG EBT Berlin',
    COALESCE((SELECT MIN(id) FROM clubs WHERE active = 1 AND name = 'SG EBT Berlin'),
             (SELECT MIN(c.id) FROM clubs c JOIN club_aliases a ON a.club_id = c.id WHERE c.active = 1 AND a.alias = 'SG EBT Berlin')),
    'm', 2014, 'NK2', 1
FROM (SELECT 1) d
WHERE NOT EXISTS (SELECT 1 FROM players WHERE last_name = 'Nowotny' AND first_name = 'Malte');
SET @p_nowotny = (SELECT MIN(id) FROM players WHERE last_name = 'Nowotny' AND first_name = 'Malte');

-- Ulbricht, Yara
INSERT INTO players (last_name, first_name, club_name, club_id, gender, birth_year, roster_status, active)
SELECT 'Ulbricht', 'Yara', 'SV Berliner Brauereien',
    COALESCE((SELECT MIN(id) FROM clubs WHERE active = 1 AND name = 'SV Berliner Brauereien'),
             (SELECT MIN(c.id) FROM clubs c JOIN club_aliases a ON a.club_id = c.id WHERE c.active = 1 AND a.alias = 'SV Berliner Brauereien')),
    'w', 2014, 'LK', 1
FROM (SELECT 1) d
WHERE NOT EXISTS (SELECT 1 FROM players WHERE last_name = 'Ulbricht' AND first_name = 'Yara');
SET @p_ulbricht = (SELECT MIN(id) FROM players WHERE last_name = 'Ulbricht' AND first_name = 'Yara');

-- Ilgner, Mathilde
INSERT INTO players (last_name, first_name, club_name, club_id, gender, birth_year, roster_status, active)
SELECT 'Ilgner', 'Mathilde', 'BC Eintracht Südring',
    COALESCE((SELECT MIN(id) FROM clubs WHERE active = 1 AND name = 'BC Eintracht Südring'),
             (SELECT MIN(c.id) FROM clubs c JOIN club_aliases a ON a.club_id = c.id WHERE c.active = 1 AND a.alias = 'BC Eintracht Südring')),
    'w', 2013, 'SK', 1
FROM (SELECT 1) d
WHERE NOT EXISTS (SELECT 1 FROM players WHERE last_name = 'Ilgner' AND first_name = 'Mathilde');
SET @p_ilgner_m = (SELECT MIN(id) FROM players WHERE last_name = 'Ilgner' AND first_name = 'Mathilde');

-- Ilgner, Jette (Verein in der Liste als Kürzel geschrieben)
INSERT INTO players (last_name, first_name, club_name, club_id, gender, birth_year, roster_status, active)
SELECT 'Ilgner', 'Jette', 'SVBB',
    COALESCE((SELECT MIN(id) FROM clubs WHERE active = 1 AND name = 'SVBB'),
             (SELECT MIN(c.id) FROM clubs c JOIN club_aliases a ON a.club_id = c.id WHERE c.active = 1 AND a.alias = 'SVBB')),
    'w', 2015, 'LK', 1
FROM (SELECT 1) d
WHERE NOT EXISTS (SELECT 1 FROM players WHERE last_name = 'Ilgner' AND first_name = 'Jette');
SET @p_ilgner_j = (SELECT MIN(id) FROM players WHERE last_name = 'Ilgner' AND first_name = 'Jette');

-- Vollmer, Dario
INSERT INTO players (last_name, first_name, club_name, club_id, gender, birth_year, roster_status, active)
SELECT 'Vollmer', 'Dario', 'SC Siemensstadt',
    COALESCE((SELECT MIN(id) FROM clubs WHERE active = 1 AND name = 'SC Siemensstadt'),
             (SELECT MIN(c.id) FROM clubs c JOIN club_aliases a ON a.club_id = c.id WHERE c.active = 1 AND a.alias = 'SC Siemensstadt')),
    'm', 2011, 'LK', 1
FROM (SELECT 1) d
WHERE NOT EXISTS (SELECT 1 FROM players WHERE last_name = 'Vollmer' AND first_name = 'Dario');
SET @p_vollmer = (SELECT MIN(id) FROM players WHERE last_name = 'Vollmer' AND first_name = 'Dario');

-- Hollmann, Elias
INSERT INTO players (last_name, first_name, club_name, club_id, gender, birth_year, roster_status, active)
SELECT 'Hollmann', 'Elias', 'SC Brandenburg',
    COALESCE((SELECT MIN(id) FROM clubs WHERE active = 1 AND name = 'SC Brandenburg'),
             (SELECT MIN(c.id) FROM clubs c JOIN club_aliases a ON a.club_id = c.id WHERE c.active = 1 AND a.alias = 'SC Brandenburg')),
    'm', 2010, 'LK', 1
FROM (SELECT 1) d
WHERE NOT EXISTS (SELECT 1 FROM players WHERE last_name = 'Hollmann' AND first_name = 'Elias');
SET @p_hollmann = (SELECT MIN(id) FROM players WHERE last_name = 'Hollmann' AND first_name = 'Elias');

-- Thalmann, Hanna
INSERT INTO players (last_name, first_name, club_name, club_id, gender, birth_year, roster_status, active)
SELECT 'Thalmann', 'Hanna', 'SV Berliner Brauereien',
    COALESCE((SELECT MIN(id) FROM clubs WHERE active = 1 AND name = 'SV Berliner Brauereien'),
             (SELECT MIN(c.id) FROM clubs c JOIN club_aliases a ON a.club_id = c.id WHERE c.active = 1 AND a.alias = 'SV Berliner Brauereien')),
    'w', 2010, 'LK', 1
FROM (SELECT 1) d
WHERE NOT EXISTS (SELECT 1 FROM players WHERE last_name = 'Thalmann' AND first_name = 'Hanna');
SET @p_thalmann = (SELECT MIN(id) FROM players WHERE last_name = 'Thalmann' AND first_name = 'Hanna');

-- Grünwald, Rasmus (ohne Verein)
INSERT INTO players (last_name, first_name, club_name, club_id, gender, birth_year, roster_status, active)
SELECT 'Grünwald', 'Rasmus', '', NULL, 'm', 2010, 'LK', 1
FROM (SELECT 1) d
WHERE NOT EXISTS (SELECT 1 FROM players WHERE last_name = 'Grünwald' AND first_name = 'Rasmus');
SET @p_gruenwald = (SELECT MIN(id) FROM players WHERE last_name = 'Grünwald' AND first_name = 'Rasmus');

-- 5. Turniere. Geschwister- und Absagesatz fest 75 und 50, Gastsatz aus den zentralen Sätzen (T3: von Hand).

-- T1: geplant, vier Athleten, keine Ausgaben
INSERT INTO tournaments (title, place, start_date, end_date, status, base_fee_cents, sibling_pct, cancel_pct, guest_pct, account, created_by)
VALUES ('Beispiel: Ranglistenturnier U11/U13 (geplant)', 'Magdeburg', '2027-02-19', '2027-02-21', 'planning', 15000, 75, 50,
        (SELECT guest_pct FROM fee_settings WHERE id = 1), 'Wettkämpfe BER/BRA', @tina_user);
SET @t1 = LAST_INSERT_ID();
INSERT INTO tournament_coaches (tournament_id, coach_id, advance_cents) VALUES
    (@t1, @tina, 0),
    (@t1, @netz, 0);
INSERT INTO tournament_participants (tournament_id, player_id, fee_case, fee_cents, fee_overridden, fee_reason) VALUES
    (@t1, @p_eckhardt, 'normal', 15000, 0, NULL),
    (@t1, @p_kellermann, 'normal', 15000, 0, NULL),
    (@t1, @p_maedler, 'normal', 15000, 0, NULL),
    (@t1, @p_jessen, 'normal', 15000, 0, NULL);

-- T2: Auslandsturnier mit Auslagen mehrerer Betreuer
INSERT INTO tournaments (title, place, start_date, end_date, status, base_fee_cents, sibling_pct, cancel_pct, guest_pct, account, created_by)
VALUES ('Beispiel: Internationales Jugendturnier U13/U15', 'Rotterdam, Niederlande', '2026-10-02', '2026-10-05', 'planning', 25000, 75, 50,
        (SELECT guest_pct FROM fee_settings WHERE id = 1), 'Wettkämpfe BER/BRA', @tina_user);
SET @t2 = LAST_INSERT_ID();
INSERT INTO tournament_coaches (tournament_id, coach_id, advance_cents) VALUES
    (@t2, @tina, 0),
    (@t2, @feder, 0),
    (@t2, @netz, 0);
INSERT INTO tournament_participants (tournament_id, player_id, fee_case, fee_cents, fee_overridden, fee_reason) VALUES
    (@t2, @p_dietzel, 'normal', 25000, 0, NULL),
    (@t2, @p_gerlach, 'normal', 25000, 0, NULL),
    (@t2, @p_kellermann, 'normal', 25000, 0, NULL),
    (@t2, @p_nowotny, 'normal', 25000, 0, NULL),
    (@t2, @p_ulbricht, 'normal', 25000, 0, NULL),
    (@t2, @p_ilgner_m, 'normal', 25000, 0, NULL),
    (@t2, @p_ilgner_j, 'sibling', 18750, 0, NULL);
INSERT INTO tournament_expenses (tournament_id, spent_on, cost_item, description, amount_cents, payer_coach_id, created_by) VALUES
    (@t2, '2026-10-02', 'Unterkunft', 'Hotel mit Frühstück, 3 Nächte', 228000, NULL, @tina_user),
    (@t2, '2026-10-02', 'Reisekosten', 'Bahn Hin- und Rückfahrt, Gruppe', 89500, NULL, @tina_user),
    (@t2, '2026-10-02', 'Reisekosten', 'Bahn Hin- und Rückfahrt, Betreuerin', 41000, NULL, @tina_user),
    (@t2, '2026-10-05', 'Reisekosten', 'Anschlussfahrt Rückweg', 3650, NULL, @tina_user),
    (@t2, '2026-10-02', 'Verpflegung', 'Einkauf Anreisetag', 8540, NULL, @tina_user),
    (@t2, '2026-10-03', 'Verpflegung', 'Abendessen', 16250, NULL, @tina_user),
    (@t2, '2026-10-04', 'Verpflegung', 'Abendessen', 15800, NULL, @tina_user),
    (@t2, '2026-10-03', 'Reisekosten', 'Bus zur Halle, 10 Fahrten', 2200, NULL, @tina_user),
    (@t2, '2026-10-02', 'Startgeld', 'Startgeld und Bälle laut Ausschreibung', 47400, NULL, @tina_user),
    (@t2, '2026-10-04', 'Unterkunftsverpflegung', 'Lunchpakete Halle', 6300, NULL, @tina_user),
    (@t2, '2026-10-05', 'sonstige Kosten', 'Gepäckaufbewahrung', 1200, NULL, @tina_user),
    (@t2, '2026-10-03', 'Verpflegung', 'Obst und Wasser', 1890, NULL, @tina_user),
    (@t2, '2026-10-03', 'Bälle', 'zwei Rollen Turnierbälle', 5100, @feder, @tina_user),
    (@t2, '2026-10-04', 'Verpflegung', 'Einkauf', 640, @feder, @tina_user),
    (@t2, '2026-10-05', 'Verpflegung', 'Einkauf', 580, @feder, @tina_user),
    (@t2, '2026-10-05', 'Verpflegung', 'Wasser', 300, @feder, @tina_user),
    (@t2, '2026-10-04', 'Reisekosten', 'Bus zur Halle, 10 Fahrten', 2200, @netz, @tina_user),
    (@t2, '2026-10-04', 'Verpflegung', 'Abendessen Nachzügler', 14375, @netz, @tina_user),
    (@t2, '2026-10-05', 'Verpflegung', 'Brot', 300, @netz, @tina_user);

-- T3: Stolpersteine (Vorschuss, Absage, Athlet ohne Verein, kein Gastsatz)
INSERT INTO tournaments (title, place, start_date, end_date, status, base_fee_cents, sibling_pct, cancel_pct, guest_pct, account, created_by)
VALUES ('Beispiel: Ranglistenturnier U15/U17 (Stolpersteine)', 'Kassel', '2026-09-11', '2026-09-13', 'planning', 15000, 75, 50,
        NULL, 'Wettkämpfe BER/BRA', @tina_user);
SET @t3 = LAST_INSERT_ID();
INSERT INTO tournament_coaches (tournament_id, coach_id, advance_cents) VALUES
    (@t3, @tina, 10000);
INSERT INTO tournament_participants (tournament_id, player_id, fee_case, fee_cents, fee_overridden, fee_reason) VALUES
    (@t3, @p_vollmer, 'normal', 15000, 0, NULL),
    (@t3, @p_hollmann, 'normal', 15000, 0, NULL),
    (@t3, @p_thalmann, 'cancel', 7500, 0, NULL),
    (@t3, @p_gruenwald, 'normal', 15000, 0, NULL);
INSERT INTO tournament_expenses (tournament_id, spent_on, cost_item, description, amount_cents, payer_coach_id, created_by) VALUES
    (@t3, '2026-09-11', 'Unterkunft', 'Hotel, 2 Nächte', 58400, NULL, @tina_user),
    (@t3, '2026-09-11', 'Reisekosten', 'Bahn Hinfahrt', 21180, NULL, @tina_user),
    (@t3, '2026-09-13', 'Reisekosten', 'Bahn Rückfahrt', 23065, NULL, @tina_user),
    (@t3, '2026-09-11', 'sonstige Kosten', 'Gebühren Bargeldabhebung (Vorschuss 100 €)', 1170, NULL, @tina_user),
    (@t3, '2026-09-12', 'Startgeld', 'Startgeld', 9300, NULL, @tina_user),
    (@t3, '2026-09-12', 'Verpflegung', 'Einkauf', 2850, NULL, @tina_user),
    (@t3, '2026-09-12', 'Verpflegung', 'Abendessen', 6500, NULL, @tina_user),
    (@t3, '2026-09-12', 'Reisekosten', 'Regionalbahn', 1380, NULL, @tina_user),
    (@t3, '2026-09-13', 'Verpflegung', 'Einkauf', 1855, NULL, @tina_user),
    (@t3, '2026-09-11', 'Reisekosten', 'Taxi abends', 5894, @tina, @tina_user),
    (@t3, '2026-09-12', 'Reisekosten', 'Taxi morgens', 4794, @tina, @tina_user),
    (@t3, '2026-09-12', 'Bälle', 'eine Rolle Turnierbälle', 4000, @tina, @tina_user),
    (@t3, '2026-09-13', 'Verpflegung', 'Einkauf', 4600, @tina, @tina_user);

COMMIT;
