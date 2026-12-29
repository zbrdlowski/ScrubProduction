<?php
// EXAMPLE ONLY. Place the completed file OUTSIDE the web root, never in the repository.
// Generate a fresh key locally: php -r "echo base64_encode(random_bytes(32)), PHP_EOL;"
return [
    'environment' => 'development',
    'allow_integrations' => false,
    'allow_transport_tests' => false,
    'allow_legacy_fedex' => false,
    'encryption_key' => 'REPLACE_WITH_A_FRESH_BASE64_32_BYTE_KEY',
    'database' => [
        'host' => 'localhost',
        'database' => 'scrubproduction',
        'username' => 'YOUR_LOCAL_DB_USER',
        'password' => 'YOUR_LOCAL_DB_PASSWORD',
    ],
];
