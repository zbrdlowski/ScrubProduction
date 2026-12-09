<?php
require_once __DIR__ . '/app_settings_store.php';
try {
    $appPrivate = appPrivateConfig();
    $databaseConfig = $appPrivate['database'] ?? [];
    $host = (string) ($databaseConfig['host'] ?? 'localhost');
    $dbname = (string) ($databaseConfig['database'] ?? '');
    $username = (string) ($databaseConfig['username'] ?? '');
    $password = (string) ($databaseConfig['password'] ?? '');
} catch (Throwable $e) {
    http_response_code(503);
    echo 'Private application configuration is unavailable. See docs/application-settings.md.';
    exit(1);
}

$dbHosts = [];
foreach ([$host, '127.0.0.1'] as $candidateHost) {
    $candidateHost = trim((string) $candidateHost);
    if ($candidateHost === '' || in_array($candidateHost, $dbHosts, true)) {
        continue;
    }
    $dbHosts[] = $candidateHost;
}

$pdo = null;
$conn = null;
$connectionErrors = [];

foreach ($dbHosts as $dbHost) {
    try {
        $candidatePdo = new PDO(
            "mysql:host=$dbHost;dbname=$dbname;charset=utf8mb4",
            $username,
            $password,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION
            ]
        );

        $candidateConn = @new mysqli($dbHost, $username, $password, $dbname);
        if ($candidateConn->connect_error) {
            $connectionErrors[] = $dbHost . ' (mysqli): ' . $candidateConn->connect_error;
            $candidateConn->close();
            continue;
        }

        $candidateConn->set_charset('utf8mb4');

        $pdo = $candidatePdo;
        $conn = $candidateConn;
        $host = $dbHost;
        break;
    } catch (Throwable $e) {
        $connectionErrors[] = 'Database connection attempt failed.';
    }
}

if (!($pdo instanceof PDO) || !($conn instanceof mysqli)) {
    http_response_code(503);
    echo 'Database connection failed. Check the private server configuration.';
    exit(1);
}

try {
    $connectionSettings = new AppSettingsStore($pdo, $appPrivate);
    $appGeneralSettings = $connectionSettings->values('general');
    if ($connectionSettings->row('general') !== null) {
        date_default_timezone_set($appGeneralSettings['timezone']);
    }
} catch (Throwable $e) {
    http_response_code(503);
    echo 'Application settings are unavailable. Check the database configuration.';
    exit(1);
}

if (!isset($_REQUEST['year']) || empty($_REQUEST['year'])) {
    $append = date('Y');
    $attdn_table = 'attdn_' . date('Y');
} else {
    $append = $_REQUEST['year'];
    $attdn_table = 'attdn_' . $_REQUEST['year'];
}
?>
