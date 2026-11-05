<?php
declare(strict_types=1);
require __DIR__ . '/app/core.php';
require __DIR__ . '/app/acct.php';
foreach (glob(__DIR__ . '/app/pages/*.php') as $f) require $f;
check_csrf();
$p = preg_replace('/[^a-z_]/', '', (string)($_GET['p'] ?? 'dashboard'));
$fn = 'page_' . $p;
if (!function_exists($fn)) { http_response_code(404); $fn = 'page_notfound'; }
try { $fn(); } catch (PDOException $x) {
    http_response_code(500);
    echo '<p style="font-family:sans-serif;padding:2rem">A database error occurred. ' . (!empty($CFG['debug']) ? e($x->getMessage()) : 'Set debug to true in config.php to see details.') . '</p>';
}
