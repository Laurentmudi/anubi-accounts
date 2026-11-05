<?php
function page_users() {
    need('users'); $id = (int)($_GET['id'] ?? 0); $cur = $id ? row('SELECT * FROM users WHERE id = ?', [$id]) : null; $me = me();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        try {
            $name = post('name'); $em = strtolower(post('email')); $role = post('role'); $act = isset($_POST['active']) ? 1 : 0; $pw = (string)($_POST['password'] ?? '');
            if ($name === '' || !filter_var($em, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Enter a name and a valid email.');
            if (!isset(ROLES[$role])) throw new RuntimeException('Choose a role.');
            if (($pw !== '' || !$cur) && strlen($pw) < 8) throw new RuntimeException('Passwords must be at least 8 characters.');
            if ($cur && $cur['id'] == $me['id'] && (!$act || $role !== 'admin')) throw new RuntimeException('You cannot remove your own admin access or deactivate yourself.');
            if ($cur) {
                q('UPDATE users SET name=?, email=?, role=?, active=? WHERE id=?', [$name, $em, $role, $act, $id]);
                if ($pw !== '') q('UPDATE users SET pass=? WHERE id=?', [password_hash($pw, PASSWORD_DEFAULT), $id]);
            } else { q('INSERT INTO users(name, email, pass, role, active) VALUES(?,?,?,?,?)', [$name, $em, password_hash($pw, PASSWORD_DEFAULT), $role, $act]); $id = (int)db()->lastInsertId(); }
            audit('save', 'user', $id, "$em $role"); flash('User saved.'); go('users');
        } catch (PDOException $x) { flash($x->getCode() === '23000' ? 'That email is already used by another user.' : 'Database error.', 'danger'); $cur = $_POST + ['id' => $id]; }
        catch (RuntimeException $x) { flash($x->getMessage(), 'danger'); $cur = $_POST + ['id' => $id]; }
    }
    $cur = $cur ?: ['name' => '', 'email' => '', 'role' => 'accountant', 'active' => 1];
    layout_start('Users'); ?>
<form method="post" class="panel"><?= csrf_field() ?><h2><?= $id ? 'Edit user' : 'Add user' ?></h2><div class="row g-3">
 <div class="col-md-3"><label class="form-label">Name</label><input class="form-control" name="name" value="<?= e($cur['name']) ?>" required></div>
 <div class="col-md-3"><label class="form-label">Email</label><input class="form-control" type="email" name="email" value="<?= e($cur['email']) ?>" required></div>
 <div class="col-md-2"><label class="form-label">Role</label><select class="form-select" name="role"><?php foreach (['admin' => 'Admin', 'accountant' => 'Accountant', 'approver' => 'Approver', 'auditor' => 'Auditor (read only)'] as $k => $l): ?><option value="<?= $k ?>" <?= $cur['role'] === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></div>
 <div class="col-md-2"><label class="form-label"><?= $id ? 'New password (optional)' : 'Password' ?></label><input class="form-control" type="password" name="password" autocomplete="new-password"></div>
 <div class="col-md-2 d-flex align-items-end gap-2"><div class="form-check"><input class="form-check-input" type="checkbox" name="active" id="ua" <?= $cur['active'] ? 'checked' : '' ?>><label class="form-check-label" for="ua">Active</label></div></div>
 <div class="col-12"><button class="btn btn-primary">Save user</button> <?php if ($id): ?><a class="btn btn-outline-secondary" href="<?= e(url('users')) ?>">Cancel</a><?php endif; ?></div></div>
 <p class="muted small mt-3 mb-0">Admin does everything. Accountant records transactions and manages the chart of accounts. Approver approves, posts and reverses entries. Auditor can view everything, including the audit log, but cannot change anything.</p></form>
<div class="panel flush"><table class="table"><thead><tr><th>Name</th><th>Email</th><th>Role</th><th>Status</th><th></th></tr></thead><tbody>
<?php foreach (rows('SELECT * FROM users ORDER BY name') as $u): ?><tr><td><?= e($u['name']) ?></td><td><?= e($u['email']) ?></td><td><?= e(ucfirst($u['role'])) ?></td><td><?= $u['active'] ? 'Active' : '<span class="muted">Inactive</span>' ?></td><td class="num"><a href="<?= e(url('users', ['id' => $u['id']])) ?>">Edit</a></td></tr><?php endforeach; ?></tbody></table></div>
<?php layout_end(); }

function page_settings() {
    need('settings');
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $lock = post('lock_date');
        if ($lock !== '' && !strtotime($lock)) { flash('Enter a valid lock date or leave it empty.', 'danger'); }
        else {
            foreach (['org_name', 'org_address', 'org_phone', 'org_email'] as $k) set_setting($k, post($k));
            set_setting('fy_start', (string)max(1, min(12, (int)post('fy_start', '1')))); set_setting('lock_date', $lock);
            set_setting('approval', post('approval') === 'on' ? 'on' : 'off'); set_setting('require_fund', isset($_POST['require_fund']) ? '1' : '0');
            audit('settings', 'settings', null, 'lock=' . $lock . ' approval=' . post('approval')); flash('Settings saved.'); go('settings');
        }
    }
    layout_start('Settings'); ?>
<form method="post" class="panel" style="max-width:760px"><?= csrf_field() ?><div class="row g-3">
 <div class="col-12"><label class="form-label">Organisation name</label><input class="form-control" name="org_name" value="<?= e(setting('org_name')) ?>" required></div>
 <div class="col-md-6"><label class="form-label">Address</label><input class="form-control" name="org_address" value="<?= e(setting('org_address')) ?>"></div>
 <div class="col-md-3"><label class="form-label">Phone</label><input class="form-control" name="org_phone" value="<?= e(setting('org_phone')) ?>"></div>
 <div class="col-md-3"><label class="form-label">Email</label><input class="form-control" name="org_email" value="<?= e(setting('org_email')) ?>"></div>
 <div class="col-md-4"><label class="form-label">Base currency</label><input class="form-control" value="<?= e(setting('base_cur', 'KES')) ?>" disabled><div class="form-text">Fixed at installation.</div></div>
 <div class="col-md-4"><label class="form-label">Financial year starts in</label><select class="form-select" name="fy_start"><?php foreach (range(1, 12) as $m): ?><option value="<?= $m ?>" <?= (int)setting('fy_start', '1') === $m ? 'selected' : '' ?>><?= date('F', mktime(0, 0, 0, $m, 1)) ?></option><?php endforeach; ?></select></div>
 <div class="col-md-4"><label class="form-label">Lock books up to (date)</label><input class="form-control" type="date" name="lock_date" value="<?= e(setting('lock_date')) ?>"><div class="form-text">No entries can be added or posted on or before this date.</div></div>
 <div class="col-md-6"><label class="form-label">Approval of entries</label><select class="form-select" name="approval"><option value="off" <?= setting('approval', 'off') === 'off' ? 'selected' : '' ?>>Off: users post their own entries</option><option value="on" <?= setting('approval', 'off') === 'on' ? 'selected' : '' ?>>On: another person must approve each entry</option></select><div class="form-text">Turn this on once you have a second person who can approve. It is the best control against errors and fraud.</div></div>
 <div class="col-md-6 d-flex align-items-center"><div class="form-check"><input class="form-check-input" type="checkbox" name="require_fund" id="rf" <?= setting('require_fund', '1') === '1' ? 'checked' : '' ?>><label class="form-check-label" for="rf">Require a fund on every income and expense line</label></div></div>
 <div class="col-12"><button class="btn btn-primary">Save settings</button></div></div></form>
<?php layout_end(); }

function page_audit() {
    need('audit'); $w = '1=1'; $p = [];
    if (!empty($_GET['q'])) { $w = '(a.action LIKE ? OR a.entity LIKE ? OR a.details LIKE ? OR u.name LIKE ?)'; $s = '%' . $_GET['q'] . '%'; $p = [$s, $s, $s, $s]; }
    layout_start('Audit log'); ?>
<form class="panel row g-2" method="get"><input type="hidden" name="p" value="audit"><div class="col-md-6"><input class="form-control" name="q" placeholder="Search by user, action or details" value="<?= e($_GET['q'] ?? '') ?>"></div><div class="col-auto"><button class="btn btn-outline-primary">Search</button></div></form>
<div class="panel flush"><div class="table-responsive"><table class="table"><thead><tr><th>When</th><th>User</th><th>Action</th><th>Item</th><th>Details</th><th>IP address</th></tr></thead><tbody>
<?php foreach (rows("SELECT a.*, u.name FROM audit_log a LEFT JOIN users u ON u.id = a.user_id WHERE $w ORDER BY a.id DESC LIMIT 300", $p) as $r): ?><tr><td><?= e($r['created_at']) ?></td><td><?= e($r['name']) ?></td><td><?= e($r['action']) ?></td><td><?= e($r['entity'] . ($r['entity_id'] ? ' #' . $r['entity_id'] : '')) ?></td><td><?= e($r['details']) ?></td><td><?= e($r['ip']) ?></td></tr><?php endforeach; ?></tbody></table></div></div>
<p class="muted small">Showing the latest 300 events.</p><?php layout_end(); }
