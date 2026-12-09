<?php
declare(strict_types=1);

function appPrivateConfigPath(): string
{
    $explicit = trim((string) getenv('DARKSCRUB_CONFIG_FILE'));
    return $explicit !== '' ? $explicit : (PHP_OS_FAMILY === 'Windows'
        ? rtrim(dirname(__DIR__, 3), '/\\') . '/darkscrub-private/config.php'
        : '/etc/darkscrub/config.php');
}

function appPrivateConfig(): array
{
    static $config;
    if ($config !== null) {
        return $config;
    }
    $path = appPrivateConfigPath();
    if (!is_file($path) || !is_readable($path)) {
        throw new RuntimeException('Private configuration is missing or unreadable. See docs/application-settings.md.');
    }
    $loaded = (static function (string $file) { return require $file; })($path);
    if (!is_array($loaded) || !in_array($loaded['environment'] ?? '', ['development', 'production'], true)) {
        throw new RuntimeException('Invalid private application configuration.');
    }
    return $config = $loaded;
}
