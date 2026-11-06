<?php
function page_dashboard() {
    need('view'); [$fs, $fe] = fy_range();
    $j = 'FROM entry_lines l JOIN entries e ON e.id = l.entry_id JOIN accounts a ON a.id = l.account_id WHERE ' . LIVE;
    $cash = (float)val("SELECT SUM(l.debit_base - l.credit_base) $j AND a.is_cash = 1");
    $t = row("SELECT SUM(CASE WHEN a.type='income' THEN l.credit_base-l.debit_base END) inc, SUM(CASE WHEN a.type='expense' THEN l.debit_base-l.credit_base END) exp $j AND e.entry_date BETWEEN ? AND ?", [$fs, $fe]);
    $inc = (float)$t['inc']; $exp = (float)$t['exp'];
    $mon = rows("SELECT DATE_FORMAT(e.entry_date,'%Y-%m') m, SUM(CASE WHEN a.type='income' THEN l.credit_base-l.debit_base ELSE 0 END) inc, SUM(CASE WHEN a.type='expense' THEN l.debit_base-l.credit_base ELSE 0 END) exp $j AND a.type IN ('income','expense') AND e.entry_date BETWEEN ? AND ? GROUP BY m ORDER BY m", [$fs, $fe]);
    $prog = rows("SELECT COALESCE(p.name,'Not tagged') n, SUM(l.debit_base-l.credit_base) v FROM entry_lines l JOIN entries e ON e.id=l.entry_id JOIN accounts a ON a.id=l.account_id LEFT JOIN programmes p ON p.id=l.programme_id WHERE " . LIVE . " AND a.type='expense' AND e.entry_date BETWEEN ? AND ? GROUP BY l.programme_id, p.name ORDER BY v DESC", [$fs, $fe]);
    $funds = rows("SELECT f.name, f.restricted, SUM(l.credit_base-l.debit_base) bal FROM entry_lines l JOIN entries e ON e.id=l.entry_id JOIN accounts a ON a.id=l.account_id JOIN funds f ON f.id=l.fund_id WHERE " . LIVE . " AND a.type IN ('income','expense') GROUP BY f.id, f.name, f.restricted ORDER BY f.restricted DESC, f.name");
    $pending = can('approve') ? (int)val("SELECT COUNT(*) FROM entries WHERE status='pending'") : 0;
    $recent = rows('SELECT e.*, (SELECT SUM(debit_base) FROM entry_lines WHERE entry_id = e.id) amt FROM entries e ORDER BY e.id DESC LIMIT 8');
    layout_start('Dashboard', can('entry') ? '<a class="btn btn-primary" href="' . e(url('entry', ['type' => 'RV'])) . '"><i class="bi bi-plus-lg"></i> New transaction</a>' : '');
    if ($pending): ?><div class="alert alert-warning">You have <?= $pending ?> entr<?= $pending === 1 ? 'y' : 'ies' ?> waiting for approval. <a href="<?= e(url('entries', ['status' => 'pending'])) ?>">Review them</a></div><?php endif; ?>
<div class="row g-3 mb-3">
  <div class="col-lg-3"><div class="hero"><div class="lbl">Cash and bank balance</div><div class="big"><?= e(setting('base_cur', 'KES')) ?> <?= number_format($cash, 2) ?></div>
    <div class="lbl mt-3">Financial year <?= e(date('j M Y', strtotime($fs))) ?> to <?= e(date('j M Y', strtotime($fe))) ?></div></div></div>
  <div class="col-sm-4 col-lg-3"><div class="stat"><div class="lbl">Income</div><div class="v"><?= number_format($inc, 2) ?></div></div></div>
  <div class="col-sm-4 col-lg-3"><div class="stat"><div class="lbl">Expenditure</div><div class="v"><?= number_format($exp, 2) ?></div></div></div>
  <div class="col-sm-4 col-lg-3"><div class="stat"><div class="lbl">Surplus or deficit</div><div class="v <?= $inc - $exp < 0 ? 'neg' : 'pos' ?>"><?= number_format($inc - $exp, 2) ?></div></div></div>
</div>
<div class="row g-3">
  <div class="col-lg-7"><div class="panel"><h2>Income and expenditure by month</h2><canvas id="cm" height="130"></canvas></div></div>
  <div class="col-lg-5"><div class="panel"><h2>Fund balances</h2>
    <?php if (!$funds): ?><p class="muted mb-0">Fund balances appear once you post income or expenditure.</p><?php else: ?>
    <table class="table"><tbody><?php foreach ($funds as $f): ?><tr><td><?= e($f['name']) ?> <?= $f['restricted'] ? '<span class="badge text-bg-warning">Restricted</span>' : '' ?></td><td class="num <?= $f['bal'] < 0 ? 'neg' : '' ?>"><?= fmt($f['bal']) ?></td></tr><?php endforeach; ?></tbody></table><?php endif; ?></div></div>
  <div class="col-lg-5"><div class="panel"><h2>Spending by programme</h2>
    <?php if (!$prog): ?><p class="muted mb-0">No expenditure posted this financial year.</p><?php else: ?>
    <table class="table"><tbody><?php foreach ($prog as $r): ?><tr><td><?= e($r['n']) ?></td><td class="num"><?= fmt($r['v']) ?></td></tr><?php endforeach; ?></tbody></table><?php endif; ?></div></div>
  <div class="col-lg-7"><div class="panel flush"><h2>Latest transactions</h2>
    <table class="table"><thead><tr><th>No.</th><th>Date</th><th>Details</th><th class="num">Amount</th><th>Status</th></tr></thead><tbody>
    <?php foreach ($recent as $r): ?><tr><td><a href="<?= e(url('entry_view', ['id' => $r['id']])) ?>"><?= e($r['entry_no']) ?></a></td><td><?= e($r['entry_date']) ?></td><td><?= e($r['party'] ?: $r['description']) ?></td><td class="num"><?= fmt($r['amt']) ?></td><td><?= badge($r['status']) ?></td></tr><?php endforeach;
    if (!$recent): ?><tr><td colspan="5" class="muted">No transactions yet. Record the first receipt, payment or journal.</td></tr><?php endif; ?></tbody></table></div></div>
</div>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>
<script>
const m=<?= json_encode($mon) ?>;
new Chart(document.getElementById('cm'),{type:'bar',data:{labels:m.map(x=>x.m),datasets:[{label:'Income',data:m.map(x=>+x.inc),backgroundColor:'#1e7b62'},{label:'Expenditure',data:m.map(x=>+x.exp),backgroundColor:'#c98b2b'}]},options:{plugins:{legend:{position:'bottom'}},scales:{y:{beginAtZero:true}}}});
</script>
<?php layout_end(); }
