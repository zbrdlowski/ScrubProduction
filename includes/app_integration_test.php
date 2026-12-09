<?php
declare(strict_types=1);
require_once __DIR__ . '/app_settings_store.php';

function appTestIntegration(AppSettingsStore $store, string $section): string
{
    if (!$store->integrationEnabled($section)) {
        throw new RuntimeException('This integration is disabled for this environment.');
    }
    if (!function_exists('curl_init')) {
        throw new RuntimeException('The PHP cURL extension is required.');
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
