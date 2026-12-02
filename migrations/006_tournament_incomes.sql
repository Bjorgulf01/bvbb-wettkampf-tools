-- Sonstige Einnahmen je Turnier (Turnierabrechnung Stufe 2b, Plan 2b Task 2; Design 8.6).
-- Zum Beispiel ein Zuschuss eines Vereins. Beträge in Cent, negativ für Korrekturen, nie 0 (prüft die Schnittstelle).
-- Auf dem Webspace per phpMyAdmin nach 005 einspielen.

CREATE TABLE IF NOT EXISTS tournament_incomes (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    tournament_id INT UNSIGNED NOT NULL,
    description   VARCHAR(190) NOT NULL,
    amount_cents  INT          NOT NULL,
    created_by    INT UNSIGNED NULL,
    created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY ix_tournament_incomes_tournament (tournament_id),
    CONSTRAINT fk_tournament_incomes_tournament FOREIGN KEY (tournament_id) REFERENCES tournaments (id) ON DELETE CASCADE,
    CONSTRAINT fk_tournament_incomes_created_by FOREIGN KEY (created_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO schema_migrations (filename) VALUES ('006_tournament_incomes.sql');
