<?php
/* ---------- Chart of accounts ---------- */
function page_accounts() {
    need('view');
    $all = rows('SELECT a.*, (SELECT COALESCE(SUM(l.debit_base - l.credit_base), 0) FROM entry_lines l JOIN entries e ON e.id = l.entry_id WHERE l.account_id = a.id AND ' . LIVE . ') bal FROM accounts a ORDER BY a.code');
    $by = array_column($all, null, 'id'); $roll = [];
    foreach ($all as $a) { $p = $a['id']; while ($p) { $roll[$p] = ($roll[$p] ?? 0) + (float)$a['bal']; $p = $by[$p]['parent_id'] ?? null; } }
    $inactive = !empty($_GET['inactive']);
    layout_start('Chart of accounts', can('setup') ? '<a class="btn btn-primary" href="' . e(url('account')) . '"><i class="bi bi-plus-lg"></i> New account</a>' : '');
    ?><div class="mb-2 small"><a href="<?= e(url('accounts', $inactive ? [] : ['inactive' => 1])) ?>"><?= $inactive ? 'Hide inactive accounts' : 'Show inactive accounts' ?></a></div>
<div class="panel flush"><table class="table"><thead><tr><th>Code</th><th>Account</th><th>Type</th><th class="num">Balance</th><th></th></tr></thead><tbody>
<?php foreach ($all as $a):
    if (!$a['active'] && !$inactive) continue;
    $d = 0; $p = $a['parent_id']; while ($p) { $d++; $p = $by[$p]['parent_id'] ?? null; }
    $b = $roll[$a['id']] ?? 0; if (in_array($a['type'], ['liability', 'equity', 'income'], true)) $b = -$b; ?>
<tr class="<?= $a['is_group'] ? 'tr-sub' : '' ?>"><td><?= e($a['code']) ?></td><td style="padding-left:<?= 0.9 + $d * 1.4 ?>rem"><?= e($a['name']) ?>
  <?= $a['is_cash'] ? '<span class="badge text-bg-info">Cash or bank</span>' : '' ?> <?= !$a['active'] ? '<span class="badge text-bg-secondary">Inactive</span>' : '' ?></td>
  <td><?= e(ucfirst($a['type'])) ?></td><td class="num <?= $b < 0 ? 'neg' : '' ?>"><?= fmt($b) ?></td>
  <td class="num"><?php if (can('setup')): ?><a href="<?= e(url('account', ['id' => $a['id']])) ?>">Edit</a><?php endif; ?></td></tr>
<?php endforeach; ?></tbody></table></div>
<p class="muted small">Group accounts (shaded) add up the accounts under them and cannot be posted to. Balances show the normal side of each account: debit for assets and expenses, credit for the rest.</p>
<?php layout_end(); }

function next_account_code(int $parentId): ?string {
    $p = row('SELECT code FROM accounts WHERE id = ?', [$parentId]);
    if (!$p) return null;
    $pc = (string)$p['code'];
    $kids = array_column(rows('SELECT code FROM accounts WHERE parent_id = ?', [$parentId]), 'code');
    $taken = array_flip(array_map('strval', array_column(rows('SELECT code FROM accounts'), 'code')));
    if (ctype_digit($pc) && preg_match('/0+$/', $pc, $m)) {
        $z = strlen($m[0]); $base = (int)$pc; $end = $base + 10 ** $z - 1; $w = strlen($pc); $last = $base;
        foreach ($kids as $k) if (ctype_digit((string)$k) && (int)$k > $last && (int)$k <= $end) $last = (int)$k;
        for ($step = 10 ** ($z - 1); $step >= 1; $step = intdiv($step, 10)) {
            for ($c = $last + $step; $c <= $end; $c += $step) {
                $s = str_pad((string)$c, $w, '0', STR_PAD_LEFT);
                if (!isset($taken[$s])) return $s;
            }
            if ($step === 1) break;
        }
        return null;
    }
    for ($n = count($kids) + 1; $n < 100; $n++) { $s = $pc . sprintf('%02d', $n); if (!isset($taken[$s])) return $s; }
    return null;
}

function page_account_next() {
    need('setup'); header('Content-Type: application/json');
    echo json_encode(['code' => next_account_code((int)($_GET['parent'] ?? 0))]); exit;
}

function page_account() {
    need('setup'); $id = (int)($_GET['id'] ?? 0); $a = $id ? row('SELECT * FROM accounts WHERE id = ?', [$id]) : null;
    if ($id && !$a) go('accounts');
    $used = $id ? (int)val('SELECT COUNT(*) FROM entry_lines WHERE account_id = ?', [$id]) : 0;
    $kids = $id ? (int)val('SELECT COUNT(*) FROM accounts WHERE parent_id = ?', [$id]) : 0;
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        try {
            if (post('action') === 'delete') {
                if ($used || $kids) throw new RuntimeException('This account has postings or sub-accounts. Make it inactive instead.');
                q('DELETE FROM accounts WHERE id = ?', [$id]); audit('delete', 'account', $id, $a['code']); flash('Account deleted.'); go('accounts');
            }
            $par = (int)post('parent_id') ?: null; $code = post('code'); $type = post('type');
            if (!$a && $par) {   // new account under a group: the type and the code come from the group
                $g0 = row('SELECT type FROM accounts WHERE id = ? AND is_group = 1', [$par]);
                if (!$g0) throw new RuntimeException('Choose a valid group account.');
                $type = $g0['type']; $code = next_account_code($par) ?? '';
                if ($code === '') throw new RuntimeException('No free codes are left under this group. Create a sub-group first.');
            }
            $name = post('name'); $grp = isset($_POST['is_group']) ? 1 : 0; $cash = isset($_POST['is_cash']) ? 1 : 0;
            if ($code === '' || $name === '') throw new RuntimeException('Name is required. For a new main heading, the code is required too.');
            if (!in_array($type, ['asset', 'liability', 'equity', 'income', 'expense'], true)) throw new RuntimeException('Choose an account type.');
            if ($a && $used && ($type !== $a['type'] || $grp)) throw new RuntimeException('This account has postings, so its type cannot change and it cannot become a group.');
            if ($grp && $cash) $cash = 0; if ($type !== 'asset') $cash = 0;
            if ($par) {
                $pr = row('SELECT * FROM accounts WHERE id = ?', [$par]);
                if (!$pr || !$pr['is_group'] || $pr['type'] !== $type) throw new RuntimeException('The parent must be a group account of the same type.');
                for ($x = $par; $x; $x = (int)val('SELECT parent_id FROM accounts WHERE id = ?', [$x])) if ($x === $id) throw new RuntimeException('An account cannot sit under itself.');
            }
            $v = [$code, $name, $type, $par, $grp, $cash, isset($_POST['active']) ? 1 : 0, nul(post('description'))];
            if ($a) { q('UPDATE accounts SET code=?, name=?, type=?, parent_id=?, is_group=?, is_cash=?, active=?, description=? WHERE id=?', [...$v, $id]); }
            else { q('INSERT INTO accounts(code, name, type, parent_id, is_group, is_cash, active, description) VALUES(?,?,?,?,?,?,?,?)', $v); $id = (int)db()->lastInsertId(); }
            audit('save', 'account', $id, "$code $name"); flash('Account saved. Its code is ' . $code . '.'); go('accounts');
        } catch (PDOException $x) { flash($x->getCode() === '23000' ? 'That account code is already in use. Try saving again.' : 'Database error.', 'danger'); $a = $_POST + (array)$a; }
        catch (RuntimeException $x) { flash($x->getMessage(), 'danger'); $a = $_POST + (array)$a; }
    }
    $a = $a ?: ['code' => '', 'name' => '', 'type' => $_GET['type'] ?? 'expense', 'parent_id' => $_GET['parent'] ?? '', 'is_group' => 0, 'is_cash' => 0, 'active' => 1, 'description' => ''];
    $groups = rows('SELECT id, code, name, type FROM accounts WHERE is_group = 1 AND id <> ? ORDER BY code', [$id]);
    layout_start($id ? 'Edit account' : 'New account'); ?>
<form method="post" class="panel" style="max-width:680px"><?= csrf_field() ?><div class="row g-3">
 <div class="col-md-6"><label class="form-label">Sits under (group account)</label><select class="form-select" name="parent_id" id="par"><option value="" data-type="">Top level (new main heading)</option><?php foreach ($groups as $g): ?><option value="<?= $g['id'] ?>" data-type="<?= e($g['type']) ?>" <?= (int)$a['parent_id'] === (int)$g['id'] ? 'selected' : '' ?>><?= e($g['code'] . ' ' . $g['name'] . ' (' . $g['type'] . ')') ?></option><?php endforeach; ?></select></div>
 <div class="col-md-6"><label class="form-label">Account name</label><input class="form-control" name="name" value="<?= e($a['name']) ?>" required></div>
 <div class="col-12" id="autoBox" <?= $id ? 'hidden' : '' ?>><div class="alert alert-info py-2 mb-0">Type: <strong id="autoType"></strong>. Code: <strong id="autoCode">...</strong>. The code is given automatically and the account goes after the last one in this group.</div></div>
 <div class="col-md-6 manual"><label class="form-label">Type</label><select class="form-select" name="type"><?php foreach (['asset', 'liability', 'equity', 'income', 'expense'] as $t): ?><option value="<?= $t ?>" <?= $a['type'] === $t ? 'selected' : '' ?>><?= ucfirst($t) ?></option><?php endforeach; ?></select></div>
 <div class="col-md-6 manual"><label class="form-label">Code<?= $id ? '' : ' (only for a new main heading)' ?></label><input class="form-control" name="code" value="<?= e($a['code']) ?>"></div>
 <div class="col-12"><label class="form-label">Description (optional)</label><input class="form-control" name="description" value="<?= e($a['description']) ?>"></div>
 <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" name="is_group" id="g" <?= $a['is_group'] ? 'checked' : '' ?>><label class="form-check-label" for="g">Group account: a heading that adds up the accounts under it, no postings</label></div>
 <div class="form-check"><input class="form-check-input" type="checkbox" name="is_cash" id="c" <?= $a['is_cash'] ? 'checked' : '' ?>><label class="form-check-label" for="c">Cash or bank account (asset): appears in the money-in and money-out lists and the cash reports</label></div>
 <div class="form-check"><input class="form-check-input" type="checkbox" name="active" id="ac" <?= $a['active'] ? 'checked' : '' ?>><label class="form-check-label" for="ac">Active</label></div></div>
 <div class="col-12 d-flex gap-2"><button class="btn btn-primary">Save account</button><a class="btn btn-outline-secondary" href="<?= e(url('accounts')) ?>">Cancel</a></div></div></form>
<?php if (!$id): ?><script>
(function () {
  var par = document.getElementById('par'), manual = document.querySelectorAll('.manual'), auto = document.getElementById('autoBox');
  function sync() {
    var top = par.value === '', opt = par.options[par.selectedIndex];
    manual.forEach(function (x) { x.hidden = !top; }); auto.hidden = top;
    if (top) return;
    document.getElementById('autoType').textContent = opt.dataset.type; document.getElementById('autoCode').textContent = '...';
    fetch('index.php?p=account_next&parent=' + par.value).then(function (r) { return r.json(); })
      .then(function (d) { document.getElementById('autoCode').textContent = d.code || 'none free'; })
      .catch(function () { document.getElementById('autoCode').textContent = '(given when you save)'; });
  }
  par.addEventListener('change', sync); sync();
})();
</script><?php endif; ?>
<?php if ($id && !$used && !$kids): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><button class="btn btn-sm btn-outline-danger" data-confirm="Delete this account?">Delete account</button></form><?php endif;
    layout_end(); }/* ---------- Funds, programmes, donors, currencies ---------- */
const LK = [
    'funds' => ['Funds', [['code', 'Code', 'text'], ['name', 'Name', 'text'], ['restricted', 'Restricted: a donor limits how this money can be spent', 'check'], ['active', 'Active', 'check']]],
    'programmes' => ['Programmes', [['code', 'Code', 'text'], ['name', 'Name', 'text'], ['active', 'Active', 'check']]],
    'donors' => ['Donors', [['name', 'Name', 'text'], ['contact', 'Contact (optional)', 'text'], ['active', 'Active', 'check']]],
    'currencies' => ['Currencies', [['code', 'Code (3 letters)', 'text'], ['name', 'Name', 'text'], ['rate', 'Rate to base currency', 'number']]],
];
function page_lookup() {
    need('view'); $t = $_GET['t'] ?? 'funds'; if (!isset(LK[$t])) go('dashboard');
    [$title, $fields] = LK[$t]; $id = (int)($_GET['id'] ?? 0); $cur = $id ? row("SELECT * FROM $t WHERE id = ?", [$id]) : null;
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        need('setup');
        try {
            $vals = [];
            foreach ($fields as [$k, $l, $ty]) {
                if ($ty === 'check') $vals[$k] = isset($_POST[$k]) ? 1 : 0;
                elseif ($ty === 'number') { $vals[$k] = (float)post($k); if ($vals[$k] <= 0) throw new RuntimeException('The rate must be greater than zero.'); }
                else { $vals[$k] = post($k); if ($vals[$k] === '' && $k !== 'contact') throw new RuntimeException('Fill in all required fields.'); }
            }
            if ($t === 'currencies') { $vals['code'] = strtoupper($vals['code']); if (!preg_match('/^[A-Z]{3}$/', $vals['code'])) throw new RuntimeException('Currency code must be 3 letters.'); if ($vals['code'] === setting('base_cur', 'KES')) $vals['rate'] = 1; }
            if ($cur) { q("UPDATE $t SET " . implode(', ', array_map(fn($k) => "$k = ?", array_keys($vals))) . ' WHERE id = ?', [...array_values($vals), $id]); }
            else { q("INSERT INTO $t(" . implode(', ', array_keys($vals)) . ') VALUES(' . implode(', ', array_fill(0, count($vals), '?')) . ')', array_values($vals)); }
            audit('save', $t, $id ?: (int)db()->lastInsertId(), json_encode($vals)); flash('Saved.'); go('lookup', ['t' => $t]);
        } catch (PDOException $x) { flash($x->getCode() === '23000' ? 'That code already exists.' : 'Database error.', 'danger'); }
        catch (RuntimeException $x) { flash($x->getMessage(), 'danger'); }
        $cur = $_POST + ['id' => $id];
    }
    layout_start($title);
    if (can('setup')): ?><form method="post" class="panel"><?= csrf_field() ?><h2><?= $cur ? 'Edit' : 'Add' ?> <?= e(strtolower(rtrim($title, 's'))) ?></h2><div class="row g-3 align-items-end">
    <?php foreach ($fields as [$k, $l, $ty]): $v = $cur[$k] ?? ($k === 'active' ? 1 : ''); ?>
      <?php if ($ty === 'check'): ?><div class="col-md-4"><div class="form-check"><input class="form-check-input" type="checkbox" name="<?= $k ?>" id="f<?= $k ?>" <?= $v ? 'checked' : '' ?>><label class="form-check-label" for="f<?= $k ?>"><?= e($l) ?></label></div></div>
      <?php else: ?><div class="col-md-3"><label class="form-label"><?= e($l) ?></label><input class="form-control" name="<?= $k ?>" value="<?= e($v) ?>" <?= $ty === 'number' ? 'type="number" step="0.000001" min="0"' : '' ?>></div><?php endif; ?>
    <?php endforeach; ?>
    <div class="col-auto"><button class="btn btn-primary">Save</button> <?php if ($cur): ?><a class="btn btn-outline-secondary" href="<?= e(url('lookup', ['t' => $t])) ?>">Cancel</a><?php endif; ?></div></div>
    <?php if ($t === 'currencies'): ?><p class="muted small mt-3 mb-0">Rates are a starting point. You can change the rate on each transaction. Starting rates for USD, EUR and GBP are approximate, so update them to the rate you actually used.</p><?php endif; ?></form><?php endif; ?>
<div class="panel flush"><table class="table"><thead><tr><?php foreach ($fields as [$k, $l, $ty]) echo '<th>' . e($ty === 'check' ? ucfirst($k) : $l) . '</th>'; ?><th></th></tr></thead><tbody>
<?php foreach (rows("SELECT * FROM $t ORDER BY " . ($t === 'donors' ? 'name' : 'code')) as $r): ?><tr>
<?php foreach ($fields as [$k, $l, $ty]) echo '<td' . ($ty === 'number' ? ' class="num"' : '') . '>' . ($ty === 'check' ? ($r[$k] ? 'Yes' : 'No') : e($r[$k])) . '</td>'; ?>
<td class="num"><?php if (can('setup')): ?><a href="<?= e(url('lookup', ['t' => $t, 'id' => $r['id']])) ?>">Edit</a><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div>
<?php layout_end(); }

/* ---------- Budgets ---------- */
function budget_row($i, $l = []): string {
    $o = '<option value="">Select account</option>';
    foreach (rows("SELECT id, code, name FROM accounts WHERE is_group = 0 AND active = 1 AND type IN ('income','expense') ORDER BY code") as $a)
        $o .= '<option value="' . $a['id'] . '"' . ((int)($l['account_id'] ?? 0) === (int)$a['id'] ? ' selected' : '') . '>' . e($a['code'] . ' ' . $a['name']) . '</option>';
    return '<tr><td><select class="form-select form-select-sm" name="lines[' . $i . '][account_id]">' . $o . '</select></td><td><input class="form-control form-control-sm text-end" type="number" step="0.01" min="0" name="lines[' . $i . '][amount]" value="' . e($l['amount'] ?? '') . '"></td><td><a href="#" class="rm">Remove</a></td></tr>';
}
function page_budgets() {
    need('view');
    layout_start('Budgets', can('setup') ? '<a class="btn btn-primary" href="' . e(url('budget')) . '"><i class="bi bi-plus-lg"></i> New budget</a>' : '');
    ?><div class="panel flush"><table class="table"><thead><tr><th>Budget</th><th>Period</th><th>Fund</th><th>Programme</th><th class="num">Lines</th><th></th></tr></thead><tbody>
<?php foreach (rows('SELECT b.*, f.name fund, p.name prog, (SELECT COUNT(*) FROM budget_lines WHERE budget_id = b.id) n FROM budgets b LEFT JOIN funds f ON f.id = b.fund_id LEFT JOIN programmes p ON p.id = b.programme_id ORDER BY b.start_date DESC') as $b): ?>
<tr><td><?= e($b['name']) ?></td><td><?= e($b['start_date'] . ' to ' . $b['end_date']) ?></td><td><?= e($b['fund'] ?: 'All') ?></td><td><?= e($b['prog'] ?: 'All') ?></td><td class="num"><?= $b['n'] ?></td>
<td class="num"><a href="<?= e(url('report', ['r' => 'budget', 'budget' => $b['id']])) ?>">Budget vs actual</a> <?php if (can('setup')): ?> &nbsp; <a href="<?= e(url('budget', ['id' => $b['id']])) ?>">Edit</a><?php endif; ?></td></tr>
<?php endforeach; ?></tbody></table></div>
<p class="muted small">A budget can cover everything, or be limited to one fund (for a grant) or one programme. Use it to track a donor's approved budget against what was actually spent.</p>
<?php layout_end(); }

function page_budget() {
    need('setup'); $id = (int)($_GET['id'] ?? 0); $b = $id ? row('SELECT * FROM budgets WHERE id = ?', [$id]) : null;
    $lines = $id ? rows('SELECT * FROM budget_lines WHERE budget_id = ? ORDER BY id', [$id]) : [];
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        try {
            if (post('action') === 'delete' && $id) { q('DELETE FROM budgets WHERE id = ?', [$id]); audit('delete', 'budget', $id); flash('Budget deleted.'); go('budgets'); }
            if (post('name') === '' || !strtotime(post('start_date')) || !strtotime(post('end_date')) || post('end_date') < post('start_date')) throw new RuntimeException('Enter a name and a valid start and end date.');
            $ls = []; foreach ($_POST['lines'] ?? [] as $l) if ((int)($l['account_id'] ?? 0) && (float)($l['amount'] ?? 0) > 0) $ls[(int)$l['account_id']] = ($ls[(int)$l['account_id']] ?? 0) + (float)$l['amount'];
            if (!$ls) throw new RuntimeException('Add at least one budget line.');
            $pdo = db(); $pdo->beginTransaction();
            $v = [post('name'), nul((int)post('fund_id')), nul((int)post('programme_id')), post('start_date'), post('end_date')];
            if ($id) { q('UPDATE budgets SET name=?, fund_id=?, programme_id=?, start_date=?, end_date=? WHERE id=?', [...$v, $id]); q('DELETE FROM budget_lines WHERE budget_id = ?', [$id]); }
            else { q('INSERT INTO budgets(name, fund_id, programme_id, start_date, end_date) VALUES(?,?,?,?,?)', $v); $id = (int)$pdo->lastInsertId(); }
            foreach ($ls as $a => $m) q('INSERT INTO budget_lines(budget_id, account_id, amount) VALUES(?,?,?)', [$id, $a, $m]);
            $pdo->commit(); audit('save', 'budget', $id, post('name')); flash('Budget saved.'); go('budgets');
        } catch (RuntimeException $x) { if (db()->inTransaction()) db()->rollBack(); flash($x->getMessage(), 'danger'); $b = $_POST; $lines = $_POST['lines'] ?? []; }
    }
    $b = $b ?: ['name' => '', 'fund_id' => '', 'programme_id' => '', 'start_date' => fy_range()[0], 'end_date' => fy_range()[1]];
    layout_start($id ? 'Edit budget' : 'New budget'); ?>
<form method="post" class="panel"><?= csrf_field() ?><div class="row g-3 mb-3">
 <div class="col-md-6"><label class="form-label">Budget name</label><input class="form-control" name="name" value="<?= e($b['name']) ?>" required></div>
 <div class="col-md-3"><label class="form-label">Start date</label><input class="form-control" type="date" name="start_date" value="<?= e($b['start_date']) ?>" required></div>
 <div class="col-md-3"><label class="form-label">End date</label><input class="form-control" type="date" name="end_date" value="<?= e($b['end_date']) ?>" required></div>
 <div class="col-md-6"><label class="form-label">Limit to fund (optional)</label><select class="form-select" name="fund_id"><?= dim_options('funds', $b['fund_id'], 'All funds') ?></select></div>
 <div class="col-md-6"><label class="form-label">Limit to programme (optional)</label><select class="form-select" name="programme_id"><?= dim_options('programmes', $b['programme_id'], 'All programmes') ?></select></div></div>
<table class="table"><thead><tr><th>Income or expense account</th><th class="num">Budget amount</th><th></th></tr></thead><tbody id="bl">
<?php $i = 0; foreach ($lines ?: [[], []] as $l) echo budget_row($i++, $l); ?></tbody></table>
<template id="blT"><?= budget_row('__i__') ?></template>
<button type="button" class="btn btn-sm btn-outline-secondary mb-3" data-addrow="#bl" data-tpl="blT"><i class="bi bi-plus"></i> Add line</button>
<div class="d-flex gap-2"><button class="btn btn-primary">Save budget</button><a class="btn btn-outline-secondary" href="<?= e(url('budgets')) ?>">Cancel</a></div></form>
<?php if ($id): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><button class="btn btn-sm btn-outline-danger" data-confirm="Delete this budget?">Delete budget</button></form><?php endif;
    layout_end(); }
