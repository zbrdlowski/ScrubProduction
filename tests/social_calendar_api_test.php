<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$case = $argv[1] ?? '';
$cases = ['guest' => 401, 'no_permission' => 401, 'method' => 405, 'missing_csrf' => 403, 'wrong_csrf' => 403];
if ($case === '') {
    foreach ($cases as $name => $expected) {
        $process = proc_open([PHP_BINARY, __FILE__, $name], [1 => ['pipe','w'], 2 => ['pipe','w']], $pipes);
        $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]); $exit = proc_close($process);
        $body = json_decode($out, true);
        if ($exit !== 0 || $err !== 'STATUS:' . $expected || !isset($body['error']) || $body['ok'] !== false) throw new RuntimeException($name . ': ' . $out . ' ' . $err);
    }
    echo "social_calendar_api: authentication, HTTP method and CSRF guards passed.\n";
    exit;
}
final class SocialCalendarSession implements SessionHandlerInterface {
    private string $value = '';
    public function open(string $path, string $name): bool { return true; }
    public function close(): bool { return true; }
    public function read(string $id): string { return $this->value; }
    public function write(string $id, string $data): bool { $this->value = $data; return true; }
    public function destroy(string $id): bool { $this->value = ''; return true; }
    public function gc(int $max_lifetime): int { return 0; }
}
ini_set('session.use_cookies', '0');
session_set_save_handler(new SocialCalendarSession(), true);
session_start();
$_SESSION = ['user_id' => 701, 'permission' => 900, 'social_calendar_csrf' => 'test-token'];
if ($case === 'guest') $_SESSION = [];
if ($case === 'no_permission') unset($_SESSION['permission']);
session_write_close();
$_SERVER['REQUEST_METHOD'] = $case === 'method' ? 'DELETE' : 'POST';
if ($case === 'wrong_csrf') $_SERVER['HTTP_X_CSRF_TOKEN'] = 'wrong';
register_shutdown_function(static function (): void { fwrite(STDERR, 'STATUS:' . http_response_code()); });
require __DIR__ . '/../scripts/social_calendar/api.php';
