<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/includes/app_config.php';
$options = getopt('', ['init-private', 'environment:', 'migrate', 'import-fedex-env']);
try {
    if (isset($options['init-private'])) {
        $environment = (string) ($options['environment'] ?? 'development');
        if (!in_array($environment, ['development', 'production'], true)) {
            throw new RuntimeException('Environment must be development or production.');
        }
        $path = appPrivateConfigPath();
        if (file_exists($path)) {
            throw new RuntimeException('Private configuration already exists. It will NOT be overwritten.');
        }
        // Run this step against the original conn.php before deploying its replacement.
        require dirname(__DIR__) . '/includes/conn.php';
        if (!isset($host, $dbname, $username, $password)) {
            throw new RuntimeException('Original database configuration was not found.');
        }
        $config = [
            'environment' => $environment,
            'allow_integrations' => $environment === 'production',
            'allow_legacy_fedex' => $environment === 'production',
            'encryption_key' => base64_encode(random_bytes(32)),
            'database' => ['host' => $host, 'database' => $dbname, 'username' => $username, 'password' => $password],
        ];
        $oldMask = umask(0077);
        if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0700, true)) {
            throw new RuntimeException('Cannot create private configuration directory.');
        }
        $file = fopen($path, 'x');
        if (!$file) {
            throw new RuntimeException('Cannot create private configuration.');
        }
        $content = "<?php\nreturn " . var_export($config, true) . ";\n";
        $written = fwrite($file, $content);
        fclose($file);
        umask($oldMask);
        if ($written !== strlen($content)) {
            throw new RuntimeException('Incomplete configuration write. Check the private file before proceeding.');
        }
        echo "Private configuration created at " . $path . ". Back up this file securely.\n";
    } elseif (isset($options['migrate'])) {
        require dirname(__DIR__) . '/includes/conn.php';
        $pdo->exec(file_get_contents(dirname(__DIR__) . '/db/app_settings.sql'));
        echo "Application settings schema is ready.\n";
    } elseif (isset($options['import-fedex-env'])) {
        require dirname(__DIR__) . '/includes/conn.php';
        appSettingsStore()->importLegacyFedex();
        echo "FedEx environment settings imported into encrypted database storage. No credentials were printed.\n";
    } else {
        echo "Before replacing conn.php: --init-private --environment=development|production\nAfter deployment: --migrate\n";
        echo "Optional one-time migration of loaded environment credentials: --import-fedex-env\n";
    }
} catch (Throwable $e) {
    // Never print a driver exception that could contain connection details.
    fwrite(STDERR, $e instanceof PDOException ? "Database setup failed. Check schema and permissions.\n" : $e->getMessage() . "\n");
    exit(1);
}
