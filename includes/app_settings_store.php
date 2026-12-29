<?php
declare(strict_types=1);
require_once __DIR__ . '/app_config.php';

function appSettingsDefinitions(): array
{
    return [
        'general' => [
            'app_name' => ['type' => 'text', 'default' => 'Scrub Production', 'label' => 'Application name'],
            'timezone' => ['type' => 'timezone', 'default' => 'Europe/Bratislava', 'label' => 'Time zone'],
        ],
        'fedex' => [
            'enabled' => ['type' => 'bool', 'default' => '0', 'label' => 'Tracking synchronization'],
            'FEDEX_SANDBOX' => ['type' => 'enum', 'default' => '1', 'label' => 'API environment', 'options' => ['1' => 'Sandbox', '0' => 'Production']],
            'FEDEX_CLIENT_ID' => ['type' => 'secret', 'default' => '', 'label' => 'API key'],
            'FEDEX_CLIENT_SECRET' => ['type' => 'secret', 'default' => '', 'label' => 'Secret key'],
            'FEDEX_LOCALE' => ['type' => 'enum', 'default' => 'en_US', 'label' => 'Response language', 'options' => ['en_US' => 'English', 'de_DE' => 'German', 'fr_FR' => 'French', 'es_ES' => 'Spanish']],
            'FEDEX_TRACKING_SYNC_LIMIT' => ['type' => 'int', 'default' => '300', 'label' => 'Tracking numbers per run', 'min' => 1, 'max' => 300],
            'FEDEX_TRACKING_POLL_MINUTES' => ['type' => 'int', 'default' => '360', 'label' => 'Minimum check interval (minutes)', 'min' => 5, 'max' => 10080],
            'FEDEX_CONNECT_TIMEOUT' => ['type' => 'int', 'default' => '25', 'label' => 'Connection timeout (seconds)', 'min' => 5, 'max' => 120],
            'FEDEX_HTTP_TIMEOUT' => ['type' => 'int', 'default' => '90', 'label' => 'Request timeout (seconds)', 'min' => 10, 'max' => 300],
            'FEDEX_FORCE_IPV4' => ['type' => 'bool', 'default' => '1', 'label' => 'Use IPv4'],
        ],
        'base' => [
            'enabled' => ['type' => 'bool', 'default' => '0', 'label' => 'API access'],
            'BASE_API_TOKEN' => ['type' => 'secret', 'default' => '', 'label' => 'API token'],
        ],
        'sftp' => [
            'SFTP_HOST' => ['type' => 'host', 'default' => '', 'label' => 'Host', 'required' => false, 'max' => 253],
            'SFTP_PORT' => ['type' => 'int', 'default' => '22', 'label' => 'Port', 'min' => 1, 'max' => 65535],
            'SFTP_USERNAME' => ['type' => 'text', 'default' => '', 'label' => 'Username', 'required' => false, 'max' => 255],
            'SFTP_AUTH_METHOD' => ['type' => 'enum', 'default' => 'password', 'label' => 'Authentication', 'options' => ['password' => 'Password', 'key' => 'SSH key']],
            'SFTP_PASSWORD' => ['type' => 'secret', 'default' => '', 'label' => 'Password', 'preserve_spaces' => true],
            'SFTP_PRIVATE_KEY_PATH' => [
                'type' => 'text', 'default' => '', 'label' => 'Private key path', 'required' => false, 'max' => 1024,
                'pattern' => '~^/~', 'format_error' => 'Enter an absolute path on the server for the SSH private key.',
            ],
            'SFTP_PRIVATE_KEY_PASSPHRASE' => ['type' => 'secret', 'default' => '', 'label' => 'Private key passphrase', 'preserve_spaces' => true],
            'SFTP_HOST_KEY_FINGERPRINT' => [
                'type' => 'text', 'default' => '', 'label' => 'Server host key fingerprint', 'required' => false, 'max' => 51,
                'pattern' => '~\ASHA256:[A-Za-z0-9+/]{43}=?\z~', 'format_error' => 'Enter the server host key fingerprint in OpenSSH SHA256 format.',
                'help' => 'Use the SHA256 fingerprint provided by the SFTP server administrator.',
            ],
            'SFTP_KNOWN_HOSTS_PATH' => [
                'type' => 'text', 'default' => '', 'label' => 'Known hosts file path', 'required' => false, 'max' => 1024,
                'pattern' => '~^/~', 'format_error' => 'Enter an absolute path on the server for the known hosts file.',
                'help' => 'Use a trusted OpenSSH known_hosts file as an alternative to the fingerprint.',
            ],
            'SFTP_REMOTE_DIRECTORY' => ['type' => 'text', 'default' => '', 'label' => 'Remote directory', 'required' => false, 'max' => 1024],
            'SFTP_PUBLIC_BASE_URL' => [
                'type' => 'https_url', 'default' => '', 'label' => 'Public base URL', 'required' => false, 'max' => 1024,
                'help' => 'Public URL for the SFTP root. The remote directory and file name are appended.',
            ],
        ],
        'smtp' => [
            'SMTP_HOST' => ['type' => 'host', 'default' => '', 'label' => 'Host', 'required' => false, 'max' => 253],
            'SMTP_PORT' => ['type' => 'int', 'default' => '587', 'label' => 'Port', 'min' => 1, 'max' => 65535],
            'SMTP_ENCRYPTION' => ['type' => 'enum', 'default' => 'starttls', 'label' => 'Encryption', 'options' => ['starttls' => 'STARTTLS', 'tls' => 'Implicit TLS']],
            'SMTP_AUTH_METHOD' => ['type' => 'enum', 'default' => 'password', 'label' => 'Authentication', 'options' => ['password' => 'Username and password', 'none' => 'No authentication']],
            'SMTP_USERNAME' => ['type' => 'text', 'default' => '', 'label' => 'Username', 'required' => false, 'max' => 255],
            'SMTP_PASSWORD' => ['type' => 'secret', 'default' => '', 'label' => 'Password', 'preserve_spaces' => true],
            'SMTP_FROM_EMAIL' => ['type' => 'email', 'default' => '', 'label' => 'Sender email', 'required' => false, 'max' => 254],
            'SMTP_FROM_NAME' => ['type' => 'text', 'default' => '', 'label' => 'Sender name', 'required' => false, 'max' => 120],
        ],
    ];
}

function appSettingsCanTestConnection(string $section): bool
{
    return in_array($section, ['fedex', 'base', 'sftp', 'smtp'], true);
}

function appSettingsIsPublicHttpsUrl(string $value): bool
{
    if (!filter_var($value, FILTER_VALIDATE_URL) || strpbrk($value, '?#') !== false) {
        return false;
    }
    $url = parse_url($value);
    return strtolower($url['scheme'] ?? '') === 'https' && isset($url['host'])
        && !isset($url['user']) && !isset($url['pass']);
}

final class AppSettingsStore
{
    private $pdo;
    private $config;
    private $rows = [];

    public function __construct(PDO $pdo, array $config)
    {
        if (!in_array($config['environment'] ?? '', ['development', 'production'], true)) {
            throw new RuntimeException('Invalid application environment.');
        }
        $this->pdo = $pdo;
        $this->config = $config;
    }

    public function environment(): string { return $this->config['environment']; }
    public function networkAllowed(): bool { return ($this->config['allow_integrations'] ?? false) === true; }
    public function transportTestsAllowed(): bool
    {
        return $this->networkAllowed() || ($this->config['allow_transport_tests'] ?? false) === true;
    }

    public function legacyAllowed(): bool { return $this->networkAllowed() && ($this->config['allow_legacy_fedex'] ?? false) === true; }

    public function row(string $section): ?array
    {
        if (!isset(appSettingsDefinitions()[$section])) {
            throw new InvalidArgumentException('Unknown settings section.');
        }
        if (array_key_exists($section, $this->rows)) {
            return $this->rows[$section];
        }
        try {
            $stmt = $this->pdo->prepare('SELECT settings_json, version, updated_at FROM app_settings WHERE environment = ? AND section = ?');
            $stmt->execute([$this->environment(), $section]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            if ($e->getCode() === '42S02' || strpos($e->getMessage(), 'no such table: app_settings') !== false) {
                return $this->rows[$section] = null;
            }
            throw $e;
        }
        return $this->rows[$section] = ($row ?: null);
    }

    private function stored(string $section): array
    {
        $row = $this->row($section);
        if ($row === null) {
            return [];
        }
        $values = json_decode($row['settings_json'], true);
        if (!is_array($values)) {
            throw new RuntimeException('Stored settings are invalid.');
        }
        return $values;
    }

    public function values(string $section): array
    {
        $stored = $this->stored($section);
        $result = [];
        foreach (appSettingsDefinitions()[$section] as $key => $field) {
            $value = (string) ($stored[$key] ?? $field['default']);
            $result[$key] = $field['type'] === 'secret' ? ($value === '' ? '' : 'stored') : $value;
        }
        return $result;
    }

    private function encryptionKey(): string
    {
        $key = base64_decode((string) ($this->config['encryption_key'] ?? ''), true);
        if ($key === false || strlen($key) !== 32) {
            throw new RuntimeException('The local encryption key must contain 32 random bytes, encoded as base64.');
        }
        return $key;
    }

    private function encrypt(string $value, string $context): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($value, 'aes-256-gcm', $this->encryptionKey(), OPENSSL_RAW_DATA, $iv, $tag, $this->environment() . ':' . $context, 16);
        if ($cipher === false) {
            throw new RuntimeException('Credential encryption failed.');
        }
        return 'v1:' . base64_encode($iv . $tag . $cipher);
    }

    private function decrypt(string $value, string $context): string
    {
        $raw = substr($value, 0, 3) === 'v1:' ? base64_decode(substr($value, 3), true) : false;
        if ($raw === false || strlen($raw) < 29) {
            throw new RuntimeException('Stored credentials cannot be opened. Enter replacement credentials.');
        }
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $this->encryptionKey(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), $this->environment() . ':' . $context);
        if ($plain === false) {
            throw new RuntimeException('Stored credentials cannot be opened with this server key. Enter replacement credentials.');
        }
        return $plain;
    }

    public function secret(string $section, string $key): string
    {
        if ((appSettingsDefinitions()[$section][$key]['type'] ?? '') !== 'secret') {
            throw new InvalidArgumentException('Unknown credential.');
        }
        $value = (string) ($this->stored($section)[$key] ?? '');
        return $value === '' ? '' : $this->decrypt($value, $section . ':' . $key);
    }

    private function legacyValue(string $key, string $default): string
    {
        $value = getenv($key);
        if ($value === false) {
            $value = $_SERVER[$key] ?? '';
        }
        $value = trim((string) $value);
        return $value === '' ? $default : $value;
    }

    public function fedexValue(string $key, string $default = ''): string
    {
        if ($this->row('fedex') === null) {
            return $this->legacyAllowed() ? $this->legacyValue($key, $default) : $default;
        }
        if ($key === 'FEDEX_API_BASE_URL') {
            return $this->values('fedex')['FEDEX_SANDBOX'] === '1' ? 'https://apis-sandbox.fedex.com' : 'https://apis.fedex.com';
        }
        $field = appSettingsDefinitions()['fedex'][$key] ?? null;
        if ($field !== null) {
            return $field['type'] === 'secret' ? $this->secret('fedex', $key) : $this->values('fedex')[$key];
        }
        // A saved DB section owns the entire integration; never revive stale env keys.
        return $default;
    }

    public function integrationEnabled(string $section): bool
    {
        if (!appSettingsCanTestConnection($section)) {
            return false;
        }
        if ($section === 'sftp' || $section === 'smtp') {
            return $this->transportTestsAllowed() && $this->values($section)[strtoupper($section) . '_HOST'] !== '';
        }
        if (!$this->networkAllowed()) {
            return false;
        }
        if ($section === 'fedex' && $this->row($section) === null) {
            return $this->legacyAllowed() && $this->fedexValue('FEDEX_CLIENT_ID') !== '' && $this->fedexValue('FEDEX_CLIENT_SECRET') !== '';
        }
        return $this->values($section)['enabled'] === '1';
    }

    public function importLegacyFedex(): void
    {
        if (!$this->legacyAllowed() || $this->row('fedex') !== null) {
            throw new RuntimeException('Legacy import is unavailable or database settings already exist.');
        }
        if ($this->fedexValue('FEDEX_CHILD_KEY') !== '' || $this->fedexValue('FEDEX_CHILD_SECRET') !== ''
            || $this->fedexValue('FEDEX_GRANT_TYPE', 'client_credentials') !== 'client_credentials') {
            throw new RuntimeException('Legacy import only supports the client_credentials grant.');
        }
        $input = ['enabled' => '1'];
        foreach (appSettingsDefinitions()['fedex'] as $key => $field) {
            if ($key === 'enabled') { continue; }
            // Legacy FedEx calls defaulted to production when SANDBOX was absent.
            $input[$key] = $this->fedexValue($key, $key === 'FEDEX_SANDBOX' ? '0' : $field['default']);
            if ($field['type'] === 'bool' || $key === 'FEDEX_SANDBOX') {
                $input[$key] = in_array(strtolower($input[$key]), ['1', 'true', 'yes', 'on'], true) ? '1' : '0';
            }
        }
        $expectedUrl = $input['FEDEX_SANDBOX'] === '1' ? 'https://apis-sandbox.fedex.com' : 'https://apis.fedex.com';
        if (rtrim($this->fedexValue('FEDEX_API_BASE_URL', $expectedUrl), '/') !== $expectedUrl) {
            throw new RuntimeException('Legacy API URL conflicts with the selected FedEx environment. Correct the environment file first.');
        }
        $this->save('fedex', $input, [], 0, null);
    }

    public function save(string $section, array $input, array $clearSecrets, int $version, ?int $actor): void
    {
        unset($this->rows[$section]);
        $row = $this->row($section);
        if ($version !== (int) ($row['version'] ?? 0)) {
            throw new DomainException('Settings changed in another session. Reload the page.');
        }
        $old = $this->stored($section);
        $values = $old;
        $changed = [];
        foreach (appSettingsDefinitions()[$section] as $key => $field) {
            if (isset($input[$key]) && !is_scalar($input[$key])) {
                throw new InvalidArgumentException('Invalid value for ' . $field['label'] . '.');
            }
            $value = trim((string) ($input[$key] ?? ($old[$key] ?? $field['default'])));
            if ($field['type'] === 'secret') {
                $replacement = (string) ($input[$key] ?? '');
                $preserveSpaces = $field['preserve_spaces'] ?? false;
                if (!$preserveSpaces) {
                    $replacement = trim($replacement);
                }
                if (in_array($key, $clearSecrets, true)) {
                    if ($replacement !== '') {
                        throw new InvalidArgumentException('Choose either replacement or removal for ' . $field['label'] . '.');
                    }
                    $value = '';
                } elseif ($replacement !== '') {
                    $invalidCharacters = $preserveSpaces ? '/[\x00-\x1f\x7f]/' : '/[\x00-\x20\x7f]/';
                    if (strlen($replacement) > 4096 || preg_match($invalidCharacters, $replacement)) {
                        throw new InvalidArgumentException('Invalid credential format.');
                    }
                    $value = $this->encrypt($replacement, $section . ':' . $key);
                } else {
                    $value = (string) ($old[$key] ?? '');
                }
            } elseif ($field['type'] === 'bool' && !in_array($value, ['0', '1'], true)) {
                throw new InvalidArgumentException('Invalid switch value.');
            } elseif ($field['type'] === 'enum' && !array_key_exists($value, $field['options'])) {
                throw new InvalidArgumentException('Invalid option for ' . $field['label'] . '.');
            } elseif ($field['type'] === 'int') {
                if (!ctype_digit($value) || (int) $value < $field['min'] || (int) $value > $field['max']) {
                    throw new InvalidArgumentException($field['label'] . ' must be between ' . $field['min'] . ' and ' . $field['max'] . '.');
                }
                $value = (string) (int) $value;
            } elseif ($field['type'] === 'timezone' && !in_array($value, DateTimeZone::listIdentifiers(), true)) {
                throw new InvalidArgumentException('Invalid time zone.');
            } elseif (in_array($field['type'], ['text', 'host', 'email', 'https_url'], true)) {
                $maxLength = $field['max'] ?? 80;
                if (($value === '' && ($field['required'] ?? true))
                    || mb_strlen($value) > $maxLength || preg_match('/[\x00-\x1f\x7f]/', $value)) {
                    throw new InvalidArgumentException($field['label'] . ' must contain '
                        . (($field['required'] ?? true) ? '1 to ' : 'at most ') . $maxLength . ' characters.');
                }
                if ($value !== '' && $field['type'] === 'host'
                    && !filter_var($value, FILTER_VALIDATE_IP) && !filter_var($value, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
                    throw new InvalidArgumentException('Enter a host name or IP address without a scheme or port.');
                }
                if ($value !== '' && $field['type'] === 'email' && !filter_var($value, FILTER_VALIDATE_EMAIL)) {
                    throw new InvalidArgumentException('Enter a valid sender email address.');
                }
                if ($value !== '' && $field['type'] === 'https_url' && !appSettingsIsPublicHttpsUrl($value)) {
                    throw new InvalidArgumentException('Enter a valid HTTPS public base URL without a login, query or fragment.');
                }
                if ($value !== '' && isset($field['pattern']) && !preg_match($field['pattern'], $value)) {
                    throw new InvalidArgumentException($field['format_error']);
                }
            }
            $values[$key] = $value;
            if (!array_key_exists($key, $old) || $old[$key] !== $value) {
                $changed[] = $key;
            }
        }
        if ($section === 'fedex') {
            if ((int) $values['FEDEX_HTTP_TIMEOUT'] < (int) $values['FEDEX_CONNECT_TIMEOUT'] + 5) {
                throw new InvalidArgumentException('Request timeout must exceed connection timeout by at least 5 seconds.');
            }
            if (isset($old['FEDEX_SANDBOX']) && $old['FEDEX_SANDBOX'] !== $values['FEDEX_SANDBOX']) {
                foreach (['FEDEX_CLIENT_ID', 'FEDEX_CLIENT_SECRET'] as $key) {
                    if ($values[$key] !== '' && trim((string) ($input[$key] ?? '')) === '') {
                        throw new InvalidArgumentException('Replace both credentials when changing the FedEx environment.');
                    }
                }
            }
        }
        if (($values['enabled'] ?? '') === '1') {
            foreach (appSettingsDefinitions()[$section] as $key => $field) {
                if ($field['type'] === 'secret') {
                    if ($values[$key] === '') {
                        throw new InvalidArgumentException('Enter ' . $field['label'] . ' before enabling the integration.');
                    }
                    $this->decrypt($values[$key], $section . ':' . $key);
                }
            }
        }
        $json = json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $this->pdo->beginTransaction();
        try {
            if ($row !== null) {
                $stmt = $this->pdo->prepare('UPDATE app_settings SET settings_json = ?, version = version + 1, updated_by = ?, updated_at = CURRENT_TIMESTAMP WHERE environment = ? AND section = ? AND version = ?');
                $stmt->execute([$json, $actor, $this->environment(), $section, $version]);
                if ($stmt->rowCount() !== 1) {
                    throw new DomainException('Settings changed in another session. Reload the page.');
                }
            } else {
                $stmt = $this->pdo->prepare('INSERT INTO app_settings (environment, section, settings_json, version, updated_by) VALUES (?, ?, ?, 1, ?)');
                $stmt->execute([$this->environment(), $section, $json, $actor]);
            }
            $this->audit($section, 'save', $changed, $actor);
            $this->pdo->commit();
            unset($this->rows[$section]);
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function audit(string $section, string $action, array $keys, ?int $actor): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO app_settings_audit (environment, section, action, changed_keys, actor_employee_id) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute([$this->environment(), $section, $action, json_encode(array_values($keys), JSON_THROW_ON_ERROR), $actor]);
    }

    public function history(): array
    {
        $stmt = $this->pdo->prepare('SELECT section, action, changed_keys, actor_employee_id, created_at FROM app_settings_audit WHERE environment = ? ORDER BY id DESC LIMIT 20');
        $stmt->execute([$this->environment()]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

function appSettingsStore(): AppSettingsStore
{
    static $store;
    if ($store === null) {
        global $pdo;
        if (!$pdo instanceof PDO) {
            throw new RuntimeException('Application settings require a database connection.');
        }
        $store = new AppSettingsStore($pdo, appPrivateConfig());
    }
    return $store;
}
