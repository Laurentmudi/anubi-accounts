<?php
function page_entries() {
    need('view'); $w = ['1=1']; $p = [];
    foreach (['type', 'status'] as $k) if (!empty($_GET[$k])) { $w[] = "e.$k = ?"; $p[] = $_GET[$k]; }
    if (!empty($_GET['from'])) { $w[] = 'e.entry_date >= ?'; $p[] = $_GET['from']; }
    if (!empty($_GET['to'])) { $w[] = 'e.entry_date <= ?'; $p[] = $_GET['to']; }
    if (!empty($_GET['q'])) { $w[] = '(e.entry_no LIKE ? OR e.reference LIKE ? OR e.party LIKE ? OR e.description LIKE ?)'; $s = '%' . $_GET['q'] . '%'; array_push($p, $s, $s, $s, $s); }
    $pg = max(1, (int)($_GET['pg'] ?? 1)); $per = 40; $W = implode(' AND ', $w);
    $total = (int)val("SELECT COUNT(*) FROM entries e WHERE $W", $p);
    $list = rows("SELECT e.*, u.name creator, (SELECT SUM(debit_base) FROM entry_lines WHERE entry_id = e.id) amt FROM entries e LEFT JOIN users u ON u.id = e.created_by WHERE $W ORDER BY e.entry_date DESC, e.id DESC LIMIT $per OFFSET " . (($pg - 1) * $per), $p);
    $acts = can('entry') ? '<a class="btn btn-primary" href="' . e(url('entry', ['type' => 'RV'])) . '"><i class="bi bi-plus-lg"></i> New transaction</a>' : '';
    layout_start('Transactions', $acts); ?>
<form class="panel row g-2 align-items-end" method="get"><input type="hidden" name="p" value="entries">
 <div class="col-md-2"><label class="form-label">Type</label><select class="form-select" name="type"><option value="">All</option><?php foreach (TYPES as $k => $v): ?><option value="<?= $k ?>" <?= ($_GET['type'] ?? '') === $k ? 'selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select></div>
 <div class="col-md-2"><label class="form-label">Status</label><select class="form-select" name="status"><option value="">All</option><?php foreach (['draft', 'pending', 'posted', 'reversed'] as $s): ?><option value="<?= $s ?>" <?= ($_GET['status'] ?? '') === $s ? 'selected' : '' ?>><?= ucfirst($s) ?></option><?php endforeach; ?></select></div>
 <div class="col-md-2"><label class="form-label">From</label><input class="form-control" type="date" name="from" value="<?= e($_GET['from'] ?? '') ?>"></div>
 <div class="col-md-2"><label class="form-label">To</label><input class="form-control" type="date" name="to" value="<?= e($_GET['to'] ?? '') ?>"></div>
 <div class="col-md-2"><label class="form-label">Search</label><input class="form-control" name="q" placeholder="Number, name, reference" value="<?= e($_GET['q'] ?? '') ?>"></div>
 <div class="col-md-2"><button class="btn btn-outline-primary w-100">Filter</button></div></form>
<div class="panel flush"><div class="table-responsive"><table class="table"><thead><tr><th>No.</th><th>Date</th><th>Type</th><th>Party and description</th><th>Reference</th><th class="num">Amount</th><th>Status</th><th>By</th></tr></thead><tbody>
<?php foreach ($list as $r): ?><tr><td><a href="<?= e(url('entry_view', ['id' => $r['id']])) ?>"><?= e($r['entry_no']) ?></a></td><td><?= e($r['entry_date']) ?></td><td><?= e(TYPES[$r['type']]) ?></td>
<td><?= e($r['party']) ?> <span class="muted"><?= e(mb_strimwidth((string)$r['description'], 0, 60, '...')) ?></span></td><td><?= e($r['reference']) ?></td><td class="num"><?= fmt($r['amt']) ?></td><td><?= badge($r['status']) ?></td><td><?= e($r['creator']) ?></td></tr>
<?php endforeach; if (!$list): ?><tr><td colspan="8" class="muted">No transactions match. Change the filters or record a new transaction.</td></tr><?php endif; ?></tbody></table></div></div>
<?php $pages = (int)ceil($total / $per); if ($pages > 1): ?><nav class="d-flex gap-2 align-items-center"><?php for ($i = 1; $i <= $pages; $i++) echo '<a class="btn btn-sm ' . ($i === $pg ? 'btn-primary' : 'btn-outline-secondary') . '" href="' . e('index.php?' . http_build_query(array_merge($_GET, ['pg' => $i]))) . '">' . $i . '</a>'; ?></nav><?php endif;
    layout_end(); }

function entry_row($i, array $l = []): string {
    $sel = fn($t, $k) => '<td><select class="form-select form-select-sm" name="lines[' . $i . '][' . $k . ']">' . dim_options($t, $l[$k] ?? 0, $k === 'fund_id' ? 'No fund' : 'None') . '</select></td>';
    $n = fn($k, $cls) => '<td class="c' . ($k === 'debit' ? 'Dr' : 'Cr') . '"><input class="form-control form-control-sm text-end ' . $cls . '" type="number" step="0.01" min="0" name="lines[' . $i . '][' . $k . ']" value="' . e(($l[$k] ?? '') !== '' && (float)($l[$k] ?? 0) == 0 ? '' : ($l[$k] ?? '')) . '"></td>';
    return '<tr><td><select class="form-select form-select-sm acc" name="lines[' . $i . '][account_id]">' . acct_options($l['account_id'] ?? 0) . '</select></td>'
        . $sel('funds', 'fund_id') . $sel('programmes', 'programme_id') . $sel('donors', 'donor_id')
        . '<td><input class="form-control form-control-sm" name="lines[' . $i . '][memo]" value="' . e($l['memo'] ?? '') . '"></td>'
        . $n('debit', 'dr') . $n('credit', 'cr') . '<td><a href="#" class="rm" title="Remove line"><i class="bi bi-x-lg"></i></a></td></tr>';
}

function page_entry() {
    need('entry'); $id = (int)($_GET['id'] ?? 0); $e = $id ? row('SELECT * FROM entries WHERE id = ?', [$id]) : null;
    if ($id && (!$e || !in_array($e['status'], ['draft', 'pending'], true))) { flash('That entry cannot be edited.', 'danger'); go('entries'); }
    $base = setting('base_cur', 'KES');
    $v = $e ?: ['type' => in_array($_GET['type'] ?? '', ['RV', 'PV', 'JV'], true) ? $_GET['type'] : 'RV', 'entry_date' => date('Y-m-d'), 'reference' => '', 'party' => '', 'method' => 'M-Pesa', 'description' => '', 'currency' => $base, 'rate' => 1, 'cash_account_id' => ''];
    $lines = null;
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $v = array_merge($v, ['type' => $e['type'] ?? post('type'), 'entry_date' => post('entry_date'), 'reference' => post('reference'), 'party' => post('party'), 'method' => post('method'), 'description' => post('description'), 'currency' => post('currency', $base), 'rate' => post('rate', '1'), 'cash_account_id' => post('cash_account_id')]);
        $lines = $_POST['lines'] ?? [];
        try {
            $up = store_upload($_FILES['attach'] ?? null);
            $h = $v + ['attach_name' => $up[0] ?? null, 'attach_file' => $up[1] ?? null];
            $nid = save_entry($h, $lines, $id ?: null);
            if (post('action') === 'submit') {
                try { submit_entry($nid); flash(setting('approval', 'off') === 'on' ? 'Submitted for approval.' : 'Entry posted.'); }
                catch (RuntimeException $x) { flash('Saved as a draft. ' . $x->getMessage(), 'warning'); }
            } else flash('Draft saved.');
            go('entry_view', ['id' => $nid]);
        } catch (RuntimeException $x) { flash($x->getMessage(), 'danger'); }
    }
    if ($lines === null) {
        $lines = [];
        if ($id) foreach (rows('SELECT * FROM entry_lines WHERE entry_id = ? AND is_counter = 0 ORDER BY id', [$id]) as $l) $lines[] = $l;
    }
    if (!$lines) $lines = [[], []];
    $cur = rows('SELECT code, rate FROM currencies ORDER BY code');
    layout_start($id ? 'Edit ' . $e['entry_no'] : 'New transaction'); ?>
<form method="post" enctype="multipart/form-data" id="entryForm" data-base="<?= e($base) ?>"><?= csrf_field() ?>
<div class="panel"><div class="row g-3">
 <div class="col-12"><div class="btn-group" role="group"><?php foreach (TYPES as $k => $lab): ?>
   <input type="radio" class="btn-check" name="type" id="t<?= $k ?>" value="<?= $k ?>" <?= $v['type'] === $k ? 'checked' : '' ?> <?= $id ? 'disabled' : '' ?>><label class="btn btn-outline-primary" for="t<?= $k ?>"><?= $lab ?></label><?php endforeach; ?></div></div>
 <div class="col-md-3"><label class="form-label">Date</label><input class="form-control" type="date" name="entry_date" value="<?= e($v['entry_date']) ?>" required></div>
 <div class="col-md-5"><label class="form-label" id="partyLbl">Received from</label><input class="form-control" name="party" value="<?= e($v['party']) ?>"></div>
 <div class="col-md-4"><label class="form-label">Reference (M-Pesa code, cheque, invoice)</label><input class="form-control" name="reference" value="<?= e($v['reference']) ?>"></div>
 <div class="col-md-5 cashbox"><label class="form-label" id="cashLbl">Money received into</label><select class="form-select" name="cash_account_id"><?= acct_options($v['cash_account_id'], true) ?></select></div>
 <div class="col-md-3 cashbox"><label class="form-label">Payment method</label><select class="form-select" name="method"><?php foreach (['M-Pesa', 'Cash', 'Bank transfer', 'Cheque', 'Other'] as $m): ?><option <?= $v['method'] === $m ? 'selected' : '' ?>><?= $m ?></option><?php endforeach; ?></select></div>
 <div class="col-md-2"><label class="form-label">Currency</label><select class="form-select" name="currency"><?php foreach ($cur as $c): ?><option value="<?= e($c['code']) ?>" data-rate="<?= e($c['rate']) ?>" <?= $v['currency'] === $c['code'] ? 'selected' : '' ?>><?= e($c['code']) ?></option><?php endforeach; ?></select></div>
 <div class="col-md-2 ratebox"><label class="form-label">Rate to <?= e($base) ?></label><input class="form-control" type="number" step="0.000001" min="0" name="rate" value="<?= e($v['rate']) ?>"></div>
 <div class="col-12"><label class="form-label">Description</label><input class="form-control" name="description" maxlength="500" value="<?= e($v['description']) ?>"></div></div></div>
<div class="panel"><div class="d-flex justify-content-between flex-wrap"><h2>Lines</h2><span class="muted small" id="lineHint"></span></div>
<div class="table-responsive"><table class="table lines"><thead><tr><th>Account</th><th>Fund (optional)</th><th>Programme (optional)</th><th>Donor (optional) </th><th>Note</th>
 <th class="cDr num"><span class="jv">Debit</span><span class="rvpv">Amount</span></th><th class="cCr num"><span class="jv">Credit</span><span class="rvpv">Amount</span></th><th></th></tr></thead>
 <tbody id="lines"><?php $i = 0; foreach ($lines as $l) echo entry_row($i++, $l); ?></tbody></table></div>
<template id="rowT"><?= entry_row('__i__') ?></template>
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2"><button type="button" class="btn btn-sm btn-outline-secondary" data-addrow="#lines" data-tpl="rowT"><i class="bi bi-plus"></i> Add line</button><span id="tot"></span></div></div>
<div class="panel"><label class="form-label">Attach receipt or invoice (PDF, image, Word, Excel; up to 5 MB)</label><input class="form-control" type="file" name="attach">
<?php if (!empty($e['attach_name'])): ?><div class="small muted mt-1">Current file: <?= e($e['attach_name']) ?>. Uploading a new file replaces it.</div><?php endif; ?></div>
<div class="d-flex gap-2"><button class="btn btn-outline-primary" name="action" value="draft">Save draft</button>
<button class="btn btn-primary" name="action" value="submit"><?= setting('approval', 'off') === 'on' ? 'Submit for approval' : 'Save and post' ?></button><a class="btn btn-outline-secondary" href="<?= e(url('entries')) ?>">Cancel</a></div></form>
<?php layout_end(); }

function page_entry_view() {
    need('view'); $id = (int)($_GET['id'] ?? 0);
    $e = row('SELECT e.*, c.name creator, a.name approver, ca.code cash_code, ca.name cash_name FROM entries e LEFT JOIN users c ON c.id = e.created_by LEFT JOIN users a ON a.id = e.approved_by LEFT JOIN accounts ca ON ca.id = e.cash_account_id WHERE e.id = ?', [$id]);
    if (!$e) { flash('Entry not found.', 'danger'); go('entries'); }
    $L = rows('SELECT l.*, a.code, a.name an, f.name fn, p.name pn, d.name dn FROM entry_lines l JOIN accounts a ON a.id = l.account_id LEFT JOIN funds f ON f.id = l.fund_id LEFT JOIN programmes p ON p.id = l.programme_id LEFT JOIN donors d ON d.id = l.donor_id WHERE l.entry_id = ? ORDER BY l.id', [$id]);
    $td = array_sum(array_column($L, 'debit')); $tb = array_sum(array_column($L, 'debit_base')); $s = $e['status']; $u = me();
    $orig = $e['reversal_of'] ? row('SELECT id, entry_no FROM entries WHERE id = ?', [$e['reversal_of']]) : null;
    $rev = row('SELECT id, entry_no FROM entries WHERE reversal_of = ?', [$id]);
    $btn = fn($a, $label, $cls, $conf = '') => '<form method="post" action="' . e(url('entry_action', ['id' => $id])) . '" class="d-inline">' . csrf_field() . '<button class="btn ' . $cls . '" name="action" value="' . $a . '"' . ($conf ? ' data-confirm="' . e($conf) . '"' : '') . '>' . $label . '</button></form>';
    $acts = '<button class="btn btn-outline-secondary" onclick="window.print()"><i class="bi bi-printer"></i> Print</button>';
    if (in_array($s, ['draft', 'pending'], true) && can('entry')) $acts .= '<a class="btn btn-outline-primary" href="' . e(url('entry', ['id' => $id])) . '">Edit</a>';
    if ($s === 'draft' && can('entry')) $acts .= $btn('submit', setting('approval', 'off') === 'on' ? 'Submit for approval' : 'Post', 'btn-primary') . $btn('delete', 'Delete', 'btn-outline-danger', 'Delete this draft?');
    if ($s === 'pending' && can('approve')) $acts .= $btn('post', 'Approve and post', 'btn-primary') . $btn('return', 'Return to draft', 'btn-outline-secondary');
    layout_start($e['entry_no'], $acts); ?>
<div class="panel voucher"><div class="vh"><div><div class="h5 mb-0"><?= e(setting('org_name')) ?></div><div class="muted"><?= e(setting('org_address')) ?> <?= e(setting('org_phone')) ?></div></div>
  <div class="text-end"><div class="h5 mb-0"><?= e(TYPES[$e['type']]) ?></div><div><?= e($e['entry_no']) ?> <?= badge($s) ?></div></div></div>
<dl><dt>Date</dt><dd><?= e($e['entry_date']) ?></dd>
<?php if ($e['party']): ?><dt><?= $e['type'] === 'RV' ? 'Received from' : ($e['type'] === 'PV' ? 'Paid to' : 'Party') ?></dt><dd><?= e($e['party']) ?></dd><?php endif; ?>
<?php if ($e['cash_name']): ?><dt><?= $e['type'] === 'RV' ? 'Received into' : 'Paid from' ?></dt><dd><?= e($e['cash_code'] . ' ' . $e['cash_name']) ?><?= $e['method'] ? ' (' . e($e['method']) . ')' : '' ?></dd><?php endif; ?>
<?php if ($e['reference']): ?><dt>Reference</dt><dd><?= e($e['reference']) ?></dd><?php endif; ?>
<?php if ($e['description']): ?><dt>Description</dt><dd><?= e($e['description']) ?></dd><?php endif; ?>
<?php if ($e['currency'] !== setting('base_cur', 'KES')): ?><dt>Currency</dt><dd><?= e($e['currency']) ?> at rate <?= e(rtrim(rtrim($e['rate'], '0'), '.')) ?> to <?= e(setting('base_cur', 'KES')) ?></dd><?php endif; ?>
<?php if ($orig): ?><dt>Reverses</dt><dd><a href="<?= e(url('entry_view', ['id' => $orig['id']])) ?>"><?= e($orig['entry_no']) ?></a></dd><?php endif; ?>
<?php if ($rev): ?><dt>Reversed by</dt><dd><a href="<?= e(url('entry_view', ['id' => $rev['id']])) ?>"><?= e($rev['entry_no']) ?></a></dd><?php endif; ?></dl>
<div class="table-responsive mt-3"><table class="table"><thead><tr><th>Account</th><th>Fund</th><th>Programme</th><th>Donor</th><th>Note</th><th class="num">Debit</th><th class="num">Credit</th></tr></thead><tbody>
<?php foreach ($L as $l): ?><tr><td><?= e($l['code'] . ' ' . $l['an']) ?></td><td><?= e($l['fn']) ?></td><td><?= e($l['pn']) ?></td><td><?= e($l['dn']) ?></td><td><?= e($l['memo']) ?></td><td class="num"><?= fmt($l['debit']) ?></td><td class="num"><?= fmt($l['credit']) ?></td></tr><?php endforeach; ?>
<tr class="tr-total"><td colspan="5">Total <?= e($e['currency']) ?></td><td class="num"><?= fmt($td) ?></td><td class="num"><?= fmt($td) ?></td></tr>
<?php if ($e['currency'] !== setting('base_cur', 'KES')): ?><tr><td colspan="5" class="muted">Total in <?= e(setting('base_cur', 'KES')) ?></td><td class="num"><?= fmt($tb) ?></td><td class="num"><?= fmt($tb) ?></td></tr><?php endif; ?></tbody></table></div>
<div class="small muted">Prepared by <?= e($e['creator']) ?> on <?= e($e['created_at']) ?><?= $e['approver'] ? '. Approved by ' . e($e['approver']) . ' on ' . e($e['posted_at']) : '' ?></div>
<?php if ($e['attach_file']): ?><div class="mt-2 no-print"><i class="bi bi-paperclip"></i> <a href="<?= e(url('file', ['id' => $id])) ?>"><?= e($e['attach_name']) ?></a></div><?php endif; ?>
<div class="sign"><div>Prepared by</div><div>Approved by</div><div>Received by</div></div></div>
<?php if ($s === 'posted' && !$e['reversal_of'] && can('approve')): ?>
<form method="post" action="<?= e(url('entry_action', ['id' => $id])) ?>" class="panel no-print row g-2 align-items-end"><?= csrf_field() ?><input type="hidden" name="action" value="reverse">
 <div class="col-12"><h2>Reverse this entry</h2><p class="muted small mb-0">Posted entries are never edited or deleted. A reversal posts the opposite entry and keeps the history.</p></div>
 <div class="col-md-3"><label class="form-label">Reversal date</label><input class="form-control" type="date" name="date" value="<?= date('Y-m-d') ?>"></div>
 <div class="col-md-6"><label class="form-label">Reason</label><input class="form-control" name="reason" required></div>
 <div class="col-md-3"><button class="btn btn-outline-danger w-100" data-confirm="Post a reversal of <?= e($e['entry_no']) ?>?">Reverse entry</button></div></form><?php endif;
    layout_end(); }

function page_entry_action() {
    need('view'); if ($_SERVER['REQUEST_METHOD'] !== 'POST') go('entries');
    $id = (int)($_GET['id'] ?? 0); $e = row('SELECT * FROM entries WHERE id = ?', [$id]); if (!$e) go('entries'); $a = post('action');
    try {
        if ($a === 'submit' && can('entry')) { submit_entry($id); flash(setting('approval', 'off') === 'on' ? 'Submitted for approval.' : 'Entry posted.'); }
        elseif ($a === 'post') { post_entry($id); flash('Entry approved and posted.'); }
        elseif ($a === 'return' && can('approve') && $e['status'] === 'pending') { q("UPDATE entries SET status='draft' WHERE id = ?", [$id]); audit('return', 'entry', $id, $e['entry_no']); flash('Returned to draft.'); }
        elseif ($a === 'delete' && can('entry') && $e['status'] === 'draft') { q('DELETE FROM entries WHERE id = ?', [$id]); audit('delete', 'entry', $id, $e['entry_no']); flash('Draft deleted.'); go('entries'); }
        elseif ($a === 'reverse') { $n = reverse_entry($id, post('date'), post('reason')); flash('Reversal posted.'); go('entry_view', ['id' => $n]); }
        else throw new RuntimeException('That action is not available.');
    } catch (RuntimeException $x) { flash($x->getMessage(), 'danger'); }
    go('entry_view', ['id' => $id]);
}

function page_file() {
    need('view'); $e = row('SELECT attach_name, attach_file FROM entries WHERE id = ?', [(int)($_GET['id'] ?? 0)]);
    $f = $e ? __DIR__ . '/../../uploads/' . basename((string)$e['attach_file']) : '';
    if (!$e || !$e['attach_file'] || !is_file($f)) { http_response_code(404); exit('File not found.'); }
    $ext = strtolower(pathinfo($f, PATHINFO_EXTENSION));
    $mime = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'][$ext] ?? 'application/octet-stream';
    header('Content-Type: ' . $mime); header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: ' . ($mime === 'application/octet-stream' ? 'attachment' : 'inline') . '; filename="' . str_replace('"', '', $e['attach_name']) . '"');
    readfile($f); exit;
}
