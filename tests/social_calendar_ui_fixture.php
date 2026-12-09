<?php
declare(strict_types=1);
// Static markup only. Not a web-accessible authentication bypass.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$_SESSION = ['user_id' => 701, 'permission' => 900, 'social_calendar_csrf' => 'social-calendar-ui-token'];
$pdo = null;
$target = __DIR__ . '/../.cache/social-calendar';
if (!is_dir($target)) mkdir($target, 0777, true);
ob_start();
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><base href="/"><title>Social Media Calendar</title><link rel="stylesheet" href="dist/css/adminlte.min.css"><link rel="stylesheet" href="plugins/fontawesome-free/css/all.min.css"></head><body class="dark-mode" style="padding:20px;background:#343a40"><?php
require __DIR__ . '/../includes/social_calendar.php';
?></body></html><?php
file_put_contents($target . '/preview.html', ob_get_clean());
echo "Social calendar fixture generated.\n";
