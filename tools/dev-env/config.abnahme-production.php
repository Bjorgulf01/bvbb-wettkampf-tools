<?php
declare(strict_types=1);

// Absichtlich UNSICHER: nur für die Gegenprobe der lokalen Abnahme (Port 8091). Echtbetrieb mit Testanmeldung
// darf nicht starten, /api/health muss mit 500 antworten. Enthält keine Zugangsdaten.
return [
    'env' => 'production',
    'test_auth' => true,
    'session_max_age' => 8 * 3600,
    'session_save_path' => '/var/lib/bvbb-sessions', // im Container (Dockerfile.abnahme-php), nicht im eingebundenen Ordner
    'db' => [
        'dsn' => (string) getenv('TEST_DB_DSN'),
        'user' => (string) getenv('TEST_DB_USER'),
        'pass' => (string) getenv('TEST_DB_PASS'),
    ],
];
