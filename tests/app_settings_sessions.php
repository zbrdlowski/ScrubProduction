<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// Test sessions live outside the web root and are used only by the isolated localhost test server.
session_save_path($argv[1]);
$sessions = [];
foreach (['admin' => 900, 'worker' => 1] as $role => $permission) {
    session_id(bin2hex(random_bytes(24)));
    session_start();
    $_SESSION = ['user_id' => $role === 'admin' ? 2147483641 : 2147483640, 'permission' => $permission, 'dpt' => 0];
    $sessions[$role] = session_id();
    session_write_close();
}
echo json_encode($sessions);
