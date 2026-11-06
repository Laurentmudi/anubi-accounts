<?php
const REPORTS = ['tb' => 'Trial balance', 'ie' => 'Income and expenditure', 'bs' => 'Balance sheet', 'rp' => 'Receipts and payments', 'fund' => 'Fund statement', 'ledger' => 'Account ledger', 'budget' => 'Budget vs actual'];
const RJ = 'FROM entry_lines l JOIN entries e ON e.id = l.entry_id JOIN accounts a ON a.id = l.account_id WHERE e.status IN (\'posted\',\'reversed\')';

function dimw(array $g, array &$p): string {
    $w = '';
    foreach (['fund_id', 'programme_id', 'donor_id'] as $k) if (!empty($g[$k])) { $w .= " AND l.$k = ?"; $p[] = (int)$g[$k]; }
    return $w;
}
function R($title, $sub, $head, $num = []): array { return ['title' => $title, 'sub' => $sub, 'head' => $head, 'num' => $num, 'rows' => []]; }
function rr(array &$R, array $c, string $cls = ''): void { $R['rows'][] = ['c' => array_map(fn($x) => is_int($x) ? (float)$x : $x, $c), 'cls' => $cls]; }

function rep_tb(array $g): array {
    $f = $g['from']; $t = $g['to']; $p = [$f, $f, $t, $f, $t, $t]; $dw = dimw($g, $p);
    $R = R('Trial balance', $f . ' to ' . $t, ['Code', 'Account', 'Opening debit', 'Opening credit', 'Period debit', 'Period credit', 'Closing debit', 'Closing credit'], [2, 3, 4, 5, 6, 7]);
    $tot = array_fill(0, 6, 0.0);
    foreach (rows("SELECT a.code, a.name,
        SUM(CASE WHEN e.entry_date < ? THEN l.debit_base - l.credit_base ELSE 0 END) ob,
        SUM(CASE WHEN e.entry_date BETWEEN ? AND ? THEN l.debit_base ELSE 0 END) pd,
        SUM(CASE WHEN e.entry_date BETWEEN ? AND ? THEN l.credit_base ELSE 0 END) pc " . RJ . " AND e.entry_date <= ? $dw GROUP BY a.id, a.code, a.name ORDER BY a.code", $p) as $r) {
        $ob = (float)$r['ob']; $pd = (float)$r['pd']; $pc = (float)$r['pc']; $cb = $ob + $pd - $pc;
        if (abs($ob) < 0.005 && abs($pd) < 0.005 && abs($pc) < 0.005 && abs($cb) < 0.005) continue;
        $c = [max($ob, 0.0), max(-$ob, 0.0), $pd, $pc, max($cb, 0.0), max(-$cb, 0.0)];
        rr($R, array_merge([$r['code'], $r['name']], $c)); foreach ($c as $i => $v) $tot[$i] += $v;
    }
    rr($R, array_merge(['', 'Total'], $tot), 'tr-total'); return $R;
}
function rep_ie(array $g): array {
    $p = [$g['from'], $g['to']]; $dw = dimw($g, $p);
    $R = R('Income and expenditure', $g['from'] . ' to ' . $g['to'], ['Code', 'Account', 'Amount'], [2]); $tot = ['income' => 0, 'expense' => 0];
    $data = rows("SELECT a.code, a.name, a.type, SUM(CASE WHEN a.type='income' THEN l.credit_base-l.debit_base ELSE l.debit_base-l.credit_base END) v " . RJ . " AND a.type IN ('income','expense') AND e.entry_date BETWEEN ? AND ? $dw GROUP BY a.id, a.code, a.name, a.type ORDER BY a.code", $p);
    foreach (['income' => 'Income', 'expense' => 'Expenditure'] as $t => $lab) {
        rr($R, ['', $lab, ''], 'tr-head');
        foreach ($data as $r) if ($r['type'] === $t && abs($r['v']) >= 0.005) { rr($R, [$r['code'], $r['name'], (float)$r['v']]); $tot[$t] += (float)$r['v']; }
        rr($R, ['', 'Total ' . strtolower($lab), $tot[$t]], 'tr-sub');
    }
    rr($R, ['', 'Surplus or (deficit) for the period', $tot['income'] - $tot['expense']], 'tr-total'); return $R;
}
function bs_net(string $date): array {
    return array_column(rows("SELECT a.id, a.code, a.name, a.type, SUM(l.debit_base - l.credit_base) n " . RJ . " AND e.entry_date <= ? GROUP BY a.id, a.code, a.name, a.type", [$date]), null, 'id');
}
function rep_bs(array $g): array {
    $t = $g['to']; $o = date('Y-m-d', strtotime($g['from'] . ' -1 day'));
    $R = R('Balance sheet', 'As at ' . $o . ' and as at ' . $t, ['Code', 'Account', 'As at ' . $o, 'As at ' . $t, 'Change'], [2, 3, 4]);
    $A = bs_net($o); $Z = bs_net($t); $all = $A + $Z;
    uasort($all, fn($x, $y) => strcmp($x['code'], $y['code']));
    $pl = [0.0, 0.0];
    foreach ($all as $id => $a) if ($a['type'] === 'income' || $a['type'] === 'expense') { $pl[0] -= (float)($A[$id]['n'] ?? 0); $pl[1] -= (float)($Z[$id]['n'] ?? 0); }
    $sum = ['asset' => [0.0, 0.0], 'liability' => [0.0, 0.0], 'equity' => [0.0, 0.0]];
    foreach (['asset' => 'Assets', 'liability' => 'Liabilities', 'equity' => 'Net assets and funds'] as $ty => $lab) {
        rr($R, ['', $lab, '', '', ''], 'tr-head');
        foreach ($all as $id => $a) if ($a['type'] === $ty) {
            $sg = $ty === 'asset' ? 1 : -1; $vo = $sg * (float)($A[$id]['n'] ?? 0); $vz = $sg * (float)($Z[$id]['n'] ?? 0);
            if (abs($vo) < 0.005 && abs($vz) < 0.005) continue;
            rr($R, [$a['code'], $a['name'], $vo, $vz, $vz - $vo]); $sum[$ty][0] += $vo; $sum[$ty][1] += $vz;
        }
        if ($ty === 'equity') { rr($R, ['', 'Surplus or (deficit) to date', $pl[0], $pl[1], $pl[1] - $pl[0]]); $sum[$ty][0] += $pl[0]; $sum[$ty][1] += $pl[1]; }
        rr($R, ['', 'Total ' . strtolower($lab), $sum[$ty][0], $sum[$ty][1], $sum[$ty][1] - $sum[$ty][0]], 'tr-sub');
    }
    $l0 = $sum['liability'][0] + $sum['equity'][0]; $l1 = $sum['liability'][1] + $sum['equity'][1];
    rr($R, ['', 'Total liabilities and net assets', $l0, $l1, $l1 - $l0], 'tr-total');
    $d0 = $sum['asset'][0] - $l0; $d1 = $sum['asset'][1] - $l1;
    if (abs($d0) >= 0.005 || abs($d1) >= 0.005) rr($R, ['', 'Difference (should be zero)', $d0, $d1, $d1 - $d0], 'tr-total');
    return $R;
}
function rep_rp(array $g): array {
    $R = R('Receipts and payments', $g['from'] . ' to ' . $g['to'], ['Code', 'Account', 'Amount'], [2]);
    $open = (float)val("SELECT SUM(l.debit_base - l.credit_base) " . RJ . " AND a.is_cash = 1 AND e.entry_date < ?", [$g['from']]);
    $close = (float)val("SELECT SUM(l.debit_base - l.credit_base) " . RJ . " AND a.is_cash = 1 AND e.entry_date <= ?", [$g['to']]);
    $ex = "AND EXISTS (SELECT 1 FROM entry_lines l2 JOIN accounts a2 ON a2.id = l2.account_id WHERE l2.entry_id = e.id AND a2.is_cash = 1)";
    $data = rows("SELECT a.code, a.name, SUM(l.credit_base) cr, SUM(l.debit_base) dr " . RJ . " AND a.is_cash = 0 AND e.entry_date BETWEEN ? AND ? $ex GROUP BY a.id, a.code, a.name ORDER BY a.code", [$g['from'], $g['to']]);
    rr($R, ['', 'Opening cash and bank balances', $open], 'tr-sub'); $tr = $tp = 0;
    rr($R, ['', 'Receipts', ''], 'tr-head');
    foreach ($data as $r) { $n = (float)$r['cr'] - (float)$r['dr']; if ($n >= 0.005) { rr($R, [$r['code'], $r['name'], $n]); $tr += $n; } }
    rr($R, ['', 'Total receipts', $tr], 'tr-sub'); rr($R, ['', 'Payments', ''], 'tr-head');
    foreach ($data as $r) { $n = (float)$r['dr'] - (float)$r['cr']; if ($n >= 0.005) { rr($R, [$r['code'], $r['name'], $n]); $tp += $n; } }
    rr($R, ['', 'Total payments', $tp], 'tr-sub');
    rr($R, ['', 'Closing cash and bank balances', $close], 'tr-total');
    $chk = $open + $tr - $tp - $close; if (abs($chk) >= 0.005) rr($R, ['', 'Unreconciled difference (check transfers)', $chk], 'tr-total');
    return $R;
}
function rep_fund(array $g): array {
    $R = R('Fund statement', $g['from'] . ' to ' . $g['to'], ['Fund', 'Type', 'Balance b/f', 'Income', 'Expenditure', 'Balance c/f'], [2, 3, 4, 5]); $t = [0, 0, 0, 0];
    $d = rows("SELECT COALESCE(f.name, 'Not tagged to a fund') fname, COALESCE(f.restricted, 0) rs,
      SUM(CASE WHEN e.entry_date < ? THEN l.credit_base - l.debit_base ELSE 0 END) bf,
      SUM(CASE WHEN e.entry_date BETWEEN ? AND ? AND a.type='income' THEN l.credit_base - l.debit_base ELSE 0 END) inc,
      SUM(CASE WHEN e.entry_date BETWEEN ? AND ? AND a.type='expense' THEN l.debit_base - l.credit_base ELSE 0 END) exp
      FROM entry_lines l JOIN entries e ON e.id = l.entry_id JOIN accounts a ON a.id = l.account_id LEFT JOIN funds f ON f.id = l.fund_id
      WHERE e.status IN ('posted','reversed') AND a.type IN ('income','expense') AND e.entry_date <= ? GROUP BY l.fund_id, f.name, f.restricted ORDER BY rs DESC, fname",
      [$g['from'], $g['from'], $g['to'], $g['from'], $g['to'], $g['to']]);
    foreach ($d as $r) { $bf = (float)$r['bf']; $i = (float)$r['inc']; $x = (float)$r['exp']; rr($R, [$r['fname'], $r['rs'] ? 'Restricted' : 'Unrestricted', $bf, $i, $x, $bf + $i - $x]); $t[0] += $bf; $t[1] += $i; $t[2] += $x; }
    rr($R, ['Total', '', $t[0], $t[1], $t[2], $t[0] + $t[1] - $t[2]], 'tr-total'); return $R;
}
function rep_ledger(array $g): array {
    $acc = row('SELECT * FROM accounts WHERE id = ?', [(int)($g['account'] ?? 0)]);
    if (!$acc) return ['error' => 'Choose an account to see its ledger.'];
    $p = [$acc['id'], $g['from']]; $dw = dimw($g, $p);
    $bal = (float)val("SELECT SUM(l.debit_base - l.credit_base) " . RJ . " AND l.account_id = ? AND e.entry_date < ? $dw", $p);
    $R = R('Ledger: ' . $acc['code'] . ' ' . $acc['name'], $g['from'] . ' to ' . $g['to'], ['Date', 'No.', 'Description', 'Fund', 'Debit', 'Credit', 'Balance'], [4, 5, 6]);
    rr($R, ['', '', 'Balance brought forward', '', '', '', $bal], 'tr-sub'); $td = $tc = 0;
    $p = [$acc['id'], $g['from'], $g['to']]; $dw = dimw($g, $p);
    foreach (rows("SELECT e.entry_date, e.entry_no, COALESCE(NULLIF(l.memo,''), e.description, e.party) d, f.name fn, l.debit_base, l.credit_base FROM entry_lines l JOIN entries e ON e.id = l.entry_id JOIN accounts a ON a.id = l.account_id LEFT JOIN funds f ON f.id = l.fund_id WHERE e.status IN ('posted','reversed') AND l.account_id = ? AND e.entry_date BETWEEN ? AND ? $dw ORDER BY e.entry_date, e.id, l.id", $p) as $r) {
        $bal += (float)$r['debit_base'] - (float)$r['credit_base']; $td += (float)$r['debit_base']; $tc += (float)$r['credit_base'];
        rr($R, [$r['entry_date'], $r['entry_no'], $r['d'], $r['fn'], (float)$r['debit_base'], (float)$r['credit_base'], $bal]);
    }
    rr($R, ['', '', 'Totals and closing balance (debit positive)', '', $td, $tc, $bal], 'tr-total'); return $R;
}
function rep_budget(array $g): array {
    $b = row('SELECT * FROM budgets WHERE id = ?', [(int)($g['budget'] ?? 0)]);
    if (!$b) return ['error' => 'Choose a budget.'];
    $R = R('Budget vs actual: ' . $b['name'], $b['start_date'] . ' to ' . $b['end_date'], ['Code', 'Account', 'Budget', 'Actual', 'Variance', 'Used'], [2, 3, 4, 5]);
    $p = [$b['start_date'], $b['end_date']]; $dw = dimw(['fund_id' => $b['fund_id'], 'programme_id' => $b['programme_id']], $p);
    $act = array_column(rows("SELECT a.id, SUM(CASE WHEN a.type='income' THEN l.credit_base-l.debit_base ELSE l.debit_base-l.credit_base END) v " . RJ . " AND e.entry_date BETWEEN ? AND ? $dw GROUP BY a.id", $p), 'v', 'id');
    $ls = rows('SELECT a.id, a.code, a.name, a.type, bl.amount FROM budget_lines bl JOIN accounts a ON a.id = bl.account_id WHERE bl.budget_id = ? ORDER BY a.code', [$b['id']]);
    foreach (['income' => 'Income', 'expense' => 'Expenditure'] as $t => $lab) {
        rr($R, ['', $lab, '', '', '', ''], 'tr-head'); $tb = $ta = 0;
        foreach ($ls as $l) if ($l['type'] === $t) { $a = (float)($act[$l['id']] ?? 0); $m = (float)$l['amount']; $tb += $m; $ta += $a; rr($R, [$l['code'], $l['name'], $m, $a, $a - $m, $m > 0 ? round($a / $m * 100) . '%' : '']); }
        rr($R, ['', 'Total ' . strtolower($lab), $tb, $ta, $ta - $tb, $tb > 0 ? round($ta / $tb * 100) . '%' : ''], 'tr-sub');
    }
    return $R;
}

function page_report() {
    need('view'); $r = $_GET['r'] ?? 'tb'; if (!isset(REPORTS[$r])) $r = 'tb';
    [$fs, $fe] = fy_range(); $g = $_GET + ['from' => $fs, 'to' => ($r === 'tb' || $r === 'bs') ? date('Y-m-d') : $fe];
    $g['from'] = $g['from'] ?: $fs; $g['to'] = $g['to'] ?: $fe; $run = isset($_GET['run']) || isset($_GET['csv']) || in_array($r, ['tb', 'ie', 'bs', 'rp', 'fund'], true);
    $R = $run ? ('rep_' . $r)($g) : null;
    if ($R && isset($_GET['csv']) && !isset($R['error'])) {
        header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="' . $r . '-' . date('Ymd') . '.csv"');
        $o = fopen('php://output', 'w'); fwrite($o, "\xEF\xBB\xBF"); fputcsv($o, [setting('org_name')]); fputcsv($o, [$R['title'], $R['sub']]); fputcsv($o, $R['head']);
        foreach ($R['rows'] as $x) fputcsv($o, array_map(fn($c) => is_float($c) ? number_format($c, 2, '.', '') : $c, $x['c'])); exit;
    }
    layout_start('Reports');
    ?><ul class="nav nav-pills mb-3 no-print"><?php foreach (REPORTS as $k => $lab): ?><li class="nav-item"><a class="nav-link <?= $k === $r ? 'active' : '' ?>" href="<?= e(url('report', ['r' => $k])) ?>"><?= e($lab) ?></a></li><?php endforeach; ?></ul>
<form class="panel row g-2 align-items-end no-print" method="get"><input type="hidden" name="p" value="report"><input type="hidden" name="r" value="<?= e($r) ?>"><input type="hidden" name="run" value="1">
<?php if ($r !== 'budget'): ?><div class="col-md-3"><label class="form-label">From</label><input class="form-control" type="date" name="from" value="<?= e($g['from']) ?>"></div><div class="col-md-3"><label class="form-label">To</label><input class="form-control" type="date" name="to" value="<?= e($g['to']) ?>"></div><?php endif; ?>
<?php if ($r === 'ledger'): ?><div class="col-md-6"><label class="form-label">Account</label><select class="form-select" name="account"><?= acct_options($g['account'] ?? 0) ?></select></div><?php endif; ?>
<?php if ($r === 'budget'): ?><div class="col-md-6"><label class="form-label">Budget</label><select class="form-select" name="budget"><option value="">Select budget</option><?php foreach (rows('SELECT id, name FROM budgets ORDER BY start_date DESC') as $b): ?><option value="<?= $b['id'] ?>" <?= (int)($g['budget'] ?? 0) === (int)$b['id'] ? 'selected' : '' ?>><?= e($b['name']) ?></option><?php endforeach; ?></select></div><?php endif; ?>
<?php if (in_array($r, ['ie', 'tb', 'ledger'], true)): ?>
 <div class="col-md-3"><label class="form-label">Fund</label><select class="form-select" name="fund_id"><?= dim_options('funds', $g['fund_id'] ?? 0, 'All funds') ?></select></div>
 <div class="col-md-3"><label class="form-label">Programme</label><select class="form-select" name="programme_id"><?= dim_options('programmes', $g['programme_id'] ?? 0, 'All programmes') ?></select></div>
 <div class="col-md-3"><label class="form-label">Donor</label><select class="form-select" name="donor_id"><?= dim_options('donors', $g['donor_id'] ?? 0, 'All donors') ?></select></div><?php endif; ?>
<div class="col-auto"><button class="btn btn-primary">Run report</button> <?php if ($R && !isset($R['error'])): ?><button class="btn btn-outline-secondary" name="csv" value="1">Download CSV</button> <button type="button" class="btn btn-outline-secondary" onclick="window.print()">Print</button><?php endif; ?></div></form>
<?php if ($R && isset($R['error'])): ?><div class="alert alert-warning"><?= e($R['error']) ?></div>
<?php elseif ($R): ?><div class="panel flush"><div class="p-3 pb-0"><div class="muted"><?= e(setting('org_name')) ?></div><h2 class="mb-0"><?= e($R['title']) ?></h2><div class="muted"><?= e($R['sub']) ?> in <?= e(setting('base_cur', 'KES')) ?></div></div>
<div class="table-responsive"><table class="table mt-2"><thead><tr><?php foreach ($R['head'] as $i => $h) echo '<th' . (in_array($i, $R['num'], true) ? ' class="num"' : '') . '>' . e($h) . '</th>'; ?></tr></thead><tbody>
<?php foreach ($R['rows'] as $x): ?><tr class="<?= e($x['cls']) ?>"><?php foreach ($x['c'] as $i => $c) echo '<td' . (in_array($i, $R['num'], true) ? ' class="num"' : '') . '>' . (is_float($c) ? fmt($c) : e($c)) . '</td>'; ?></tr><?php endforeach;
if (count($R['rows']) <= 1) echo '<tr><td colspan="' . count($R['head']) . '" class="muted">No posted transactions match these filters.</td></tr>'; ?></tbody></table></div></div>
<?php else: ?><p class="muted">Pick the dates and filters, then run the report. Only posted entries are included.</p><?php endif;
    layout_end(); }