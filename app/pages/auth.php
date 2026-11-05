<?php
function page_login() {
    if (me()) go('dashboard');
    $err = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $em = strtolower(trim($_POST['email'] ?? '')); $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        $fails = (int)val("SELECT COUNT(*) FROM audit_log WHERE action = 'login_fail' AND ip = ? AND created_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)", [$ip]);
        if ($fails >= 5) $err = 'Too many failed attempts. Try again in 15 minutes.';
        else {
            $u = row('SELECT * FROM users WHERE email = ? AND active = 1', [$em]);
            if ($u && password_verify($_POST['password'] ?? '', $u['pass'])) {
                session_regenerate_id(true); $_SESSION['uid'] = (int)$u['id']; unset($GLOBALS['_me']);
                audit('login', 'user', (int)$u['id']); go('dashboard');
            }
            audit('login_fail', 'user', null, $em); $err = 'Email or password is incorrect.';
        }
    }
    ?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Sign in | <?= e(setting('org_name')) ?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=Public+Sans:wght@400;500;600;700&display=swap" rel="stylesheet"><link href="assets/style.css" rel="stylesheet"></head>
<body class="auth"><form method="post" class="auth-card">
<div class="mark">A</div><h1 class="h4 mb-1"><?= e(setting('org_name')) ?></h1><p class="text-secondary">Sign in to the accounting system</p>
<?php if ($err): ?><div class="alert alert-danger"><?= e($err) ?></div><?php endif; ?>
<?= csrf_field() ?>
<label class="form-label">Email</label><input class="form-control mb-3" type="email" name="email" required autofocus value="<?= e($_POST['email'] ?? '') ?>">
<label class="form-label">Password</label><input class="form-control mb-3" type="password" name="password" required>
<button class="btn btn-primary w-100">Sign in</button></form></body></html><?php
}

function page_logout() { audit('logout'); $_SESSION = []; session_destroy(); header('Location: index.php?p=login'); exit; }

function page_profile() {
    need('view');
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $u = me();
        if (!password_verify(post('old'), $u['pass'])) flash('Your current password is incorrect.', 'danger');
        elseif (strlen(post('new')) < 8) flash('The new password must be at least 8 characters.', 'danger');
        elseif (post('new') !== post('new2')) flash('The two new passwords do not match.', 'danger');
        else { q('UPDATE users SET pass = ? WHERE id = ?', [password_hash(post('new'), PASSWORD_DEFAULT), $u['id']]); audit('password', 'user', (int)$u['id']); flash('Password changed.'); go('profile'); }
    }
    layout_start('Change password'); ?>
<form method="post" class="panel" style="max-width:420px"><?= csrf_field() ?>
<label class="form-label">Current password</label><input class="form-control mb-3" type="password" name="old" required>
<label class="form-label">New password</label><input class="form-control mb-3" type="password" name="new" required minlength="8">
<label class="form-label">Repeat new password</label><input class="form-control mb-3" type="password" name="new2" required>
<button class="btn btn-primary">Change password</button></form>
<?php layout_end(); }

function page_notfound() { need('view'); layout_start('Page not found'); echo '<div class="alert alert-warning">That page does not exist.</div>'; layout_end(); }
