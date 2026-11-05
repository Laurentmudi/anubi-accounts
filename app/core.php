<?php
declare(strict_types=1);

$CFG = is_file(__DIR__ . '/../config.php') ? require __DIR__ . '/../config.php' : null;
if (!$CFG) { header('Location: install.php'); exit; }
error_reporting(E_ALL);
ini_set('display_errors', !empty($CFG['debug']) ? '1' : '0');
date_default_timezone_set('Africa/Nairobi');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS'])]);
session_start();

const ROLES = [
    'admin'      => ['view', 'entry', 'approve', 'setup', 'users', 'audit', 'settings'],
    'accountant' => ['view', 'entry', 'setup'],
    'approver'   => ['view', 'approve'],
    'auditor'    => ['view', 'audit'],
];
const TYPES = ['JV' => 'Journal voucher', 'RV' => 'Receipt voucher', 'PV' => 'Payment voucher'];
const LIVE = "e.status IN ('posted','reversed')";

/* ---------- database ---------- */
function db(): PDO {
    static $pdo; global $CFG;
    if (!$pdo) {
        $pdo = new PDO("mysql:host={$CFG['db_host']};dbname={$CFG['db_name']};charset=utf8mb4", $CFG['db_user'], $CFG['db_pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $pdo->exec("SET time_zone = '+03:00'");
    }
    return $pdo;
}
function q(string $sql, array $p = []): PDOStatement { $s = db()->prepare($sql); $s->execute($p); return $s; }
function rows(string $sql, array $p = []): array { return q($sql, $p)->fetchAll(); }
function row(string $sql, array $p = []): ?array { $r = q($sql, $p)->fetch(); return $r ?: null; }
function val(string $sql, array $p = []) { $r = q($sql, $p)->fetchColumn(); return $r === false ? null : $r; }

/* ---------- helpers ---------- */
function e($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function fmt($n): string { $n = (float)$n; if (abs($n) < 0.005) return '-'; return $n < 0 ? '(' . number_format(-$n, 2) . ')' : number_format($n, 2); }
function url(string $p, array $a = []): string { return 'index.php?' . http_build_query(['p' => $p] + $a); }
function go(string $p, array $a = []): void { header('Location: ' . url($p, $a)); exit; }
function flash(?string $m = null, string $t = 'success') {
    if ($m !== null) { $_SESSION['f'][] = [$t, $m]; return null; }
    $f = $_SESSION['f'] ?? []; unset($_SESSION['f']); return $f;
}
function csrf(): string { return $_SESSION['csrf'] ??= bin2hex(random_bytes(16)); }
function csrf_field(): string { return '<input type="hidden" name="_t" value="' . csrf() . '">'; }
function check_csrf(): void {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !hash_equals(csrf(), (string)($_POST['_t'] ?? ''))) {
        http_response_code(419); exit('Your session expired. Go back, refresh the page and try again.');
    }
}
function setting(string $k, string $d = ''): string {
    static $c = null;
    if ($c === null) $c = array_column(rows('SELECT k, v FROM settings'), 'v', 'k');
    return (string)($c[$k] ?? $d);
}
function set_setting(string $k, string $v): void { q('INSERT INTO settings(k, v) VALUES(?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', [$k, $v]); }
function post(string $k, string $d = ''): string { return trim((string)($_POST[$k] ?? $d)); }
function nul($v) { return ($v === '' || $v === null || $v === '0' || $v === 0) ? null : $v; }
function fy_range(?string $d = null): array {
    $d = $d ?: date('Y-m-d'); $m = max(1, min(12, (int)setting('fy_start', '1')));
    $y = (int)substr($d, 0, 4); $cm = (int)substr($d, 5, 2); $sy = $cm >= $m ? $y : $y - 1;
    $s = sprintf('%04d-%02d-01', $sy, $m);
    return [$s, date('Y-m-d', strtotime("$s +1 year -1 day"))];
}
function badge(string $s): string {
    $c = ['draft' => 'secondary', 'pending' => 'warning', 'posted' => 'success', 'reversed' => 'dark'][$s] ?? 'secondary';
    return '<span class="badge text-bg-' . $c . '">' . e(ucfirst($s)) . '</span>';
}

/* ---------- auth ---------- */
function me(): ?array {
    if (!array_key_exists('_me', $GLOBALS)) {
        $GLOBALS['_me'] = isset($_SESSION['uid']) ? row('SELECT * FROM users WHERE id = ? AND active = 1', [$_SESSION['uid']]) : null;
    }
    return $GLOBALS['_me'];
}
function can(string $perm): bool { $u = me(); return $u && in_array($perm, ROLES[$u['role']] ?? [], true); }
function need(string $perm = 'view'): void {
    if (!me()) go('login');
    if (!can($perm)) {
        http_response_code(403);
        layout_start('Not allowed');
        echo '<div class="alert alert-warning">Your role does not have access to this page.</div>';
        layout_end(); exit;
    }
}
function audit(string $action, string $entity = '', ?int $id = null, string $details = ''): void {
    q('INSERT INTO audit_log(user_id, action, entity, entity_id, details, ip) VALUES(?,?,?,?,?,?)',
        [me()['id'] ?? null, $action, $entity, $id, mb_substr($details, 0, 500), $_SERVER['REMOTE_ADDR'] ?? '']);
}

/* ---------- layout ---------- */
function layout_start(string $title, string $actions = ''): void {
    $u = me(); $org = setting('org_name', 'Accounts'); $p = $_GET['p'] ?? 'dashboard'; $t = $_GET['t'] ?? '';
    $alias = ['entry' => 'entries', 'entry_view' => 'entries', 'account' => 'accounts', 'budget' => 'budgets'];
    $cur = $alias[$p] ?? $p;
    $nav = [
        ['dashboard', '', 'Dashboard', 'bi-speedometer2', 'view'],
        ['entries', '', 'Transactions', 'bi-journal-text', 'view'],
        ['report', '', 'Reports', 'bi-bar-chart-line', 'view'],
        'Setup',
        ['accounts', '', 'Chart of accounts', 'bi-diagram-3', 'view'],
        ['lookup', 'funds', 'Funds', 'bi-piggy-bank', 'view'],
        ['lookup', 'programmes', 'Programmes', 'bi-collection', 'view'],
        ['lookup', 'donors', 'Donors', 'bi-people', 'view'],
        ['lookup', 'currencies', 'Currencies', 'bi-currency-exchange', 'view'],
        ['budgets', '', 'Budgets', 'bi-bullseye', 'view'],
        'Administration',
        ['users', '', 'Users', 'bi-person-gear', 'users'],
        ['settings', '', 'Settings', 'bi-sliders', 'settings'],
        ['audit', '', 'Audit log', 'bi-shield-check', 'audit'],
    ];
    $bal = row("SELECT COALESCE(SUM(l.debit_base),0) d, COALESCE(SUM(l.credit_base),0) c FROM entry_lines l JOIN entries e ON e.id = l.entry_id WHERE " . LIVE);
    $ok = abs($bal['d'] - $bal['c']) < 0.005;
    ?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title) ?> | <?= e($org) ?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=Public+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
<link href="assets/style.css" rel="stylesheet"></head>
<body>
<aside class="side no-print">
  <div class="brand"><span class="mark">A</span><div><strong><?= e($org) ?></strong><small>Accounting system</small></div></div>
  <nav>
  <?php foreach ($nav as $n):
      if (is_string($n)) { echo '<div class="grp">' . e($n) . '</div>'; continue; }
      if (!can($n[4])) continue;
      $act = $cur === $n[0] && ($n[1] === '' || $n[1] === $t);
      echo '<a href="' . e(url($n[0], $n[1] ? ['t' => $n[1]] : [])) . '" class="' . ($act ? 'on' : '') . '"><i class="bi ' . $n[3] . '"></i>' . e($n[2]) . '</a>';
  endforeach; ?>
  </nav>
  <div class="side-foot">
    <div class="chk <?= $ok ? 'good' : 'bad' ?>"><i class="bi <?= $ok ? 'bi-check-circle-fill' : 'bi-exclamation-triangle-fill' ?>"></i>
      <?= $ok ? 'Books are balanced' : 'Books are out of balance' ?></div>
    <div class="who"><?= e($u['name'] ?? '') ?><small><?= e(ucfirst($u['role'] ?? '')) ?></small></div>
    <a href="<?= e(url('profile')) ?>">Change password</a> <a href="<?= e(url('logout')) ?>">Sign out</a>
  </div>
</aside>
<main class="main">
  <div class="topbar no-print"><button class="btn btn-sm btn-outline-secondary d-lg-none" data-nav type="button"><i class="bi bi-list"></i></button></div>
  <div class="head"><h1><?= e($title) ?></h1><div class="acts no-print"><?= $actions ?></div></div>
  <?php foreach (flash() as [$ft, $fm]): ?><div class="alert alert-<?= e($ft) ?> no-print"><?= e($fm) ?></div><?php endforeach; ?>
<?php
}
function layout_end(): void {
    echo '</main><script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script><script src="assets/app.js"></script></body></html>';
}
