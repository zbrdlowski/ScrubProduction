<?php
declare(strict_types=1);
require_once __DIR__ . '/app_settings_store.php';

function appTestIntegration(AppSettingsStore $store, string $section, string $recipient = ''): string
{
    if (!$store->integrationEnabled($section)) {
        throw new RuntimeException('This integration is disabled for this environment.');
    }
    if (!function_exists('curl_init')) {
        throw new RuntimeException('The PHP cURL extension is required.');
    }
    if ($section === 'sftp') {
        return appTestSftp($store);
    }
    if ($section === 'smtp') {
        return appTestSmtp($store, $recipient);
    }
    $headers = ['Content-Type: application/x-www-form-urlencoded'];
    if ($section === 'fedex') {
        $sandbox = in_array(strtolower($store->fedexValue('FEDEX_SANDBOX')), ['1', 'true', 'yes', 'on'], true);
        $url = ($sandbox ? 'https://apis-sandbox.fedex.com' : 'https://apis.fedex.com') . '/oauth/token';
        $payload = ['grant_type' => 'client_credentials', 'client_id' => $store->fedexValue('FEDEX_CLIENT_ID'), 'client_secret' => $store->fedexValue('FEDEX_CLIENT_SECRET')];
    } elseif ($section === 'base') {
        $url = 'https://api.baselinker.com/connector.php';
        $headers[] = 'X-BLToken: ' . $store->secret('base', 'BASE_API_TOKEN');
        $payload = ['method' => 'getInventories', 'parameters' => '{}'];
    } else {
        throw new InvalidArgumentException('Unknown integration.');
    }
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($payload, '', '&'),
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    if ($section === 'fedex' && $store->fedexValue('FEDEX_FORCE_IPV4', '1') === '1') {
        curl_setopt($curl, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
    }
    $body = curl_exec($curl);
    $code = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    if ($body === false) {
        throw new RuntimeException('Connection failed or timed out. Check server network access.');
    }
    $data = json_decode((string) $body, true);
    // Provider messages may echo request data; return only our own diagnostic text.
    if ($code < 200 || $code >= 300 || !is_array($data)) {
        throw new RuntimeException('API connection failed (HTTP ' . $code . '). Check credentials and API permissions.');
    }
    if ($section === 'fedex') {
        if (empty($data['access_token'])) {
            throw new RuntimeException('FedEx did not return an access token.');
        }
        return 'FedEx authentication successful. Tracking permissions have not been tested.';
    }
    if (($data['status'] ?? '') !== 'SUCCESS') {
        throw new RuntimeException('Base.com rejected the request. Check the API token and account permissions.');
    }
    return 'Base.com connection successful.';
}

function appTransportEndpoint(array $settings, string $prefix): string
{
    $host = $settings[$prefix . '_HOST'];
    $port = $settings[$prefix . '_PORT'];
    if ((!filter_var($host, FILTER_VALIDATE_IP) && !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME))
        || !ctype_digit($port) || (int) $port < 1 || (int) $port > 65535) {
        throw new RuntimeException('Save a valid host and port before testing.');
    }
    if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
        $host = '[' . $host . ']';
    }
    return $host . ':' . (int) $port;
}

function appRunTransportRequest(string $protocol, string $url, array $options): int
{
    if (!in_array($protocol, curl_version()['protocols'], true)) {
        throw new RuntimeException('The PHP cURL extension must support ' . strtoupper($protocol) . '.');
    }
    $curl = curl_init($url);
    if ($curl === false) {
        throw new RuntimeException('Could not initialize the connection.');
    }
    try {
        $protocolMask = ['sftp' => CURLPROTO_SFTP, 'smtp' => CURLPROTO_SMTP, 'smtps' => CURLPROTO_SMTPS];
        $protocolOption = defined('CURLOPT_PROTOCOLS_STR')
            ? [CURLOPT_PROTOCOLS_STR => $protocol] : [CURLOPT_PROTOCOLS => $protocolMask[$protocol]];
        if (!curl_setopt_array($curl, $options + $protocolOption + [
            CURLOPT_PROXY => '',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $data): int { return strlen($data); },
        ])) {
            throw new RuntimeException('The PHP cURL build could not configure this connection securely.');
        }
        $result = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($result === false) {
            $error = curl_errno($curl);
            if ($error === CURLE_SSL_CACERT) {
                throw new RuntimeException($protocol === 'sftp'
                    ? 'SFTP server host key verification failed. Check the trusted fingerprint or known hosts file.'
                    : 'SMTP server certificate verification failed. Check the hostname and the server CA trust.');
            }
            // Some PHP cURL builds do not export CURLE_LOGIN_DENIED (67).
            if ($error === 67) {
                throw new RuntimeException('Authentication failed. Check the saved credentials and authentication method.');
            }
            if ($protocol !== 'sftp' && $status >= 400 && $status <= 599) {
                throw new RuntimeException('The SMTP server rejected the message (SMTP ' . $status . ').');
            }
            if ($error === CURLE_FTP_SSL_FAILED || $error === CURLE_SSL_CONNECT_ERROR) {
                throw new RuntimeException('TLS setup failed. Check the saved encryption mode and port.');
            }
            if ($protocol === 'sftp' && !empty($options[CURLOPT_UPLOAD])) {
                throw new RuntimeException('SFTP upload failed. Check that the remote directory exists and allows writing.');
            }
            throw new RuntimeException($protocol === 'sftp'
                ? 'SFTP connection or directory access failed. Check the host, credentials and remote directory.'
                : 'SMTP connection or message submission failed. Check the host, port and server access.');
        }
        return $status;
    } finally {
        curl_close($curl);
    }
}

function appSftpConnection(AppSettingsStore $store, array $settings): array
{
    $endpoint = appTransportEndpoint($settings, 'SFTP');
    $fingerprint = $settings['SFTP_HOST_KEY_FINGERPRINT'];
    $knownHosts = $settings['SFTP_KNOWN_HOSTS_PATH'];
    if ($fingerprint !== '' && $knownHosts !== '') {
        throw new RuntimeException('For the SFTP test, choose a host key fingerprint or a known hosts file.');
    }
    if ($fingerprint !== '') {
        if (!defined('CURLOPT_SSH_HOST_PUBLIC_KEY_SHA256')) {
            throw new RuntimeException('This PHP cURL build requires a trusted OpenSSH known_hosts file for the SFTP test.');
        }
        if (!preg_match('~\ASHA256:[A-Za-z0-9+/]{43}=?\z~', $fingerprint)) {
            throw new RuntimeException('Save the SFTP server fingerprint in OpenSSH SHA256 format.');
        }
        $options = [CURLOPT_SSH_HOST_PUBLIC_KEY_SHA256 => substr($fingerprint, 7)];
    } else {
        if ($knownHosts === '' || !is_file($knownHosts) || !is_readable($knownHosts)) {
            throw new RuntimeException('Save a trusted SFTP host key fingerprint or a readable OpenSSH known_hosts file path.');
        }
        $options = [CURLOPT_SSH_KNOWNHOSTS => $knownHosts];
    }
    if ($settings['SFTP_USERNAME'] === '') {
        throw new RuntimeException('Save the SFTP username before testing.');
    }
    $options[CURLOPT_USERNAME] = $settings['SFTP_USERNAME'];
    if ($settings['SFTP_AUTH_METHOD'] === 'key') {
        $keyPath = $settings['SFTP_PRIVATE_KEY_PATH'];
        if ($keyPath === '' || !is_file($keyPath) || !is_readable($keyPath)) {
            throw new RuntimeException('Save a readable SSH private key path before testing.');
        }
        $publicKey = $keyPath . '.pub';
        $options[CURLOPT_SSH_AUTH_TYPES] = CURLSSH_AUTH_PUBLICKEY;
        $options[CURLOPT_SSH_PRIVATE_KEYFILE] = $keyPath;
        $options[CURLOPT_SSH_PUBLIC_KEYFILE] = is_file($publicKey) && is_readable($publicKey) ? $publicKey : '';
        $options[CURLOPT_KEYPASSWD] = $store->secret('sftp', 'SFTP_PRIVATE_KEY_PASSPHRASE');
    } else {
        $password = $store->secret('sftp', 'SFTP_PASSWORD');
        if ($password === '') {
            throw new RuntimeException('Save the SFTP password before testing.');
        }
        $options[CURLOPT_SSH_AUTH_TYPES] = CURLSSH_AUTH_PASSWORD;
        $options[CURLOPT_PASSWORD] = $password;
    }
    $directory = $settings['SFTP_REMOTE_DIRECTORY'];
    $start = strpos($directory, '/') === 0 ? '/' : '/~/';
    $relativeDirectory = strpos($directory, '~/') === 0 ? substr($directory, 2) : $directory;
    $path = implode('/', array_map('rawurlencode', explode('/', trim($relativeDirectory, '/'))));
    $url = 'sftp://' . $endpoint . $start . ($path === '' ? '' : $path . '/');
    return ['url' => $url, 'path' => $path, 'options' => $options];
}

function appTestSftp(AppSettingsStore $store): string
{
    $connection = appSftpConnection($store, $store->values('sftp'));
    appRunTransportRequest('sftp', $connection['url'], $connection['options'] + [CURLOPT_DIRLISTONLY => true]);
    return 'SFTP authentication successful. The remote directory is readable.';
}

function appTransportUploadOptions(string $payload): array
{
    $offset = 0;
    return [
        CURLOPT_UPLOAD => true,
        CURLOPT_INFILESIZE => strlen($payload),
        CURLOPT_READFUNCTION => static function ($handle, $stream, int $length) use ($payload, &$offset): string {
            $chunk = (string) substr($payload, $offset, $length);
            $offset += strlen($chunk);
            return $chunk;
        },
    ];
}

function appTestSftpUpload(AppSettingsStore $store): string
{
    if (!$store->integrationEnabled('sftp')) {
        throw new RuntimeException('This integration is disabled for this environment.');
    }
    if (!function_exists('curl_init')) {
        throw new RuntimeException('The PHP cURL extension is required.');
    }

    $settings = $store->values('sftp');
    $directory = $settings['SFTP_REMOTE_DIRECTORY'];
    $publicBaseUrl = $settings['SFTP_PUBLIC_BASE_URL'];
    if ($directory === '' || !appSettingsIsPublicHttpsUrl($publicBaseUrl)) {
        throw new InvalidArgumentException('Save the SFTP remote directory and HTTPS public base URL before testing upload.');
    }
    if (preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $directory)) {
        throw new InvalidArgumentException('Save a remote directory path without . or .. segments before testing upload.');
    }

    $connection = appSftpConnection($store, $settings);
    $filename = 'darkscrub-test-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(8)) . '.txt';
    $contents = "DarkScrub SFTP test upload.\r\n";
    appRunTransportRequest(
        'sftp',
        $connection['url'] . $filename,
        $connection['options'] + appTransportUploadOptions($contents)
    );

    $publicDirectory = $connection['path'] === '' ? '' : $connection['path'] . '/';
    return rtrim($publicBaseUrl, '/') . '/' . $publicDirectory . $filename;
}

function appPrepareSmtpMessage(AppSettingsStore $store, string $recipient, string $subject, string $body): array
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('The PHP cURL extension is required.');
    }
    if (!filter_var($recipient, FILTER_VALIDATE_EMAIL) || strlen($recipient) > 254 || preg_match('/[\x00-\x1f\x7f]/', $recipient)) {
        throw new InvalidArgumentException('Enter one valid email recipient.');
    }
    if ($subject === '' || !mb_check_encoding($subject, 'UTF-8') || preg_match('/[\x00-\x1f\x7f]/', $subject)) {
        throw new InvalidArgumentException('The email subject is invalid.');
    }
    $settings = $store->values('smtp');
    $endpoint = appTransportEndpoint($settings, 'SMTP');
    $sender = $settings['SMTP_FROM_EMAIL'];
    if (!filter_var($sender, FILTER_VALIDATE_EMAIL) || preg_match('/[\x00-\x1f\x7f]/', $sender)) {
        throw new RuntimeException('Save a valid SMTP sender email before sending messages.');
    }
    $senderName = $settings['SMTP_FROM_NAME'];
    $from = '<' . $sender . '>';
    if ($senderName !== '' && !preg_match('/[\x00-\x1f\x7f]/', $senderName)) {
        $name = preg_match('/[^\x20-\x7e]/', $senderName)
            ? mb_encode_mimeheader($senderName, 'UTF-8', 'B', "\r\n", 6)
            : '"' . addcslashes($senderName, "\"\\") . '"';
        $from = $name . ' ' . $from;
    }
    $encodedSubject = preg_match('/[^\x20-\x7e]/', $subject)
        ? mb_encode_mimeheader($subject, 'UTF-8', 'B', "\r\n", 9) : $subject;
    $normalizedBody = str_replace("\n", "\r\n", str_replace(["\r\n", "\r"], "\n", $body));
    $mail = implode("\r\n", [
        'Date: ' . gmdate('D, d M Y H:i:s') . ' +0000',
        'From: ' . $from,
        'To: <' . $recipient . '>',
        'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . substr(strrchr($sender, '@'), 1) . '>',
        'Subject: ' . $encodedSubject,
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: quoted-printable',
        '',
        quoted_printable_encode($normalizedBody),
        '',
    ]);
    $options = [
        CURLOPT_USE_SSL => CURLUSESSL_ALL,
        CURLOPT_MAIL_FROM => '<' . $sender . '>',
        CURLOPT_MAIL_RCPT => ['<' . $recipient . '>'],
    ] + appTransportUploadOptions($mail);
    if ($settings['SMTP_AUTH_METHOD'] === 'password') {
        $password = $store->secret('smtp', 'SMTP_PASSWORD');
        if ($settings['SMTP_USERNAME'] === '' || $password === '') {
            throw new RuntimeException('Save the SMTP username and password before sending messages.');
        }
        $options[CURLOPT_USERNAME] = $settings['SMTP_USERNAME'];
        $options[CURLOPT_PASSWORD] = $password;
    }
    $protocol = $settings['SMTP_ENCRYPTION'] === 'tls' ? 'smtps' : 'smtp';
    if (!in_array($protocol, curl_version()['protocols'], true)) {
        throw new RuntimeException('The PHP cURL extension must support ' . strtoupper($protocol) . '.');
    }
    return [$protocol, $protocol . '://' . $endpoint, $options];
}

function appDeliverSmtpMessage(array $request): void
{
    [$protocol, $url, $options] = $request;
    $code = appRunTransportRequest($protocol, $url, $options);
    if ($code < 200 || $code >= 300) {
        throw new RuntimeException('The SMTP server did not accept the message.');
    }
}

function appTestSmtp(AppSettingsStore $store, string $recipient): string
{
    $request = appPrepareSmtpMessage(
        $store,
        $recipient,
        'Scrub Production SMTP test',
        'This is a test email sent from DarkScrub Application Settings.'
    );
    appDeliverSmtpMessage($request);
    return 'The SMTP server accepted the test email.';
}
