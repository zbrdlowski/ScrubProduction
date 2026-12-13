<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if ((int) ($_SESSION['user_id'] ?? 0) <= 0) {
    http_response_code(403);
    exit('No permission for this System Controls action.');
}
if (!isset($pdo) || !($pdo instanceof PDO)) {
    require_once dirname(__DIR__, 2) . '/includes/conn.php';
}
require_once dirname(__DIR__, 2) . '/includes/auth.php';
auth_require('administration.controls', 'No permission for this System Controls action.');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Method not allowed');
}
