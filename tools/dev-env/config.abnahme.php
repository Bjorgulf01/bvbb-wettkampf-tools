<?php
declare(strict_types=1);

// Konfiguration der lokalen Abnahme mit Apache (Port 8090). Enthält keine Zugangsdaten: Die Datenbank kommt
// aus TEST_DB_* (tools/dev-env/.env), also aus der eigenen Test-Datenbank dieses Rechners.
return [
    'env' => 'development',
    'test_auth' => true,
    'session_max_age' => 8 * 3600,
    'session_save_path' => '/var/lib/bvbb-sessions', // im Container (Dockerfile.abnahme-php), nicht im eingebundenen Ordner
    'db' => [
        'dsn' => (string) getenv('TEST_DB_DSN'),
        'user' => (string) getenv('TEST_DB_USER'),
        'pass' => (string) getenv('TEST_DB_PASS'),
    ],
];
