<?php
declare(strict_types=1);

function cents($v): int { return (int)round(((float)str_replace(',', '', (string)$v)) * 100); }
function dec(int $c): string { return number_format($c / 100, 2, '.', ''); }
function locked(string $date): bool { $l = setting('lock_date', ''); return $l !== '' && $date <= $l; }

function acct_options($sel = 0, bool $cashOnly = false): string {
    $h = '<option value="">Select account</option>'; $cur = '';
    foreach (rows('SELECT id, code, name, type FROM accounts WHERE active = 1 AND is_group = 0' . ($cashOnly ? ' AND is_cash = 1' : '') . ' ORDER BY code') as $a) {
        if ($a['type'] !== $cur) { if ($cur) $h .= '</optgroup>'; $cur = $a['type']; $h .= '<optgroup label="' . e(ucfirst($cur)) . '">'; }
        $h .= '<option value="' . $a['id'] . '"' . ((int)$a['id'] === (int)$sel ? ' selected' : '') . '>' . e($a['code'] . ' ' . $a['name']) . '</option>';
    }
    return $h . ($cur ? '</optgroup>' : '');
}
function dim_options(string $table, $sel = 0, string $blank = 'None'): string {
    if (!in_array($table, ['funds', 'programmes', 'donors'], true)) return '';
    $lab = $table === 'donors' ? 'name' : "CONCAT(code, ' ', name)";
    $h = '<option value="">' . e($blank) . '</option>';
    foreach (rows("SELECT id, $lab AS label FROM $table WHERE active = 1 ORDER BY label") as $r)
        $h .= '<option value="' . $r['id'] . '"' . ((int)$r['id'] === (int)$sel ? ' selected' : '') . '>' . e($r['label']) . '</option>';
    return $h;
}

function next_no(string $type, string $date): string {
    $y = substr($date, 0, 4); $k = "$type-$y";
    q('INSERT INTO counters(name, val) VALUES(?, 1) ON DUPLICATE KEY UPDATE val = val + 1', [$k]);
    return sprintf('%s-%s-%04d', $type, $y, (int)val('SELECT val FROM counters WHERE name = ?', [$k]));
}

/** Validate and save an entry as a draft. $in = raw line rows from the form. */
function save_entry(array $h, array $in, ?int $id = null): int {
    $type = $h['type'];
    if (!isset(TYPES[$type])) throw new RuntimeException('Choose a transaction type.');
    $date = $h['entry_date'];
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !strtotime($date)) throw new RuntimeException('Enter a valid date.');
    if (locked($date)) throw new RuntimeException('That date is in a locked period (on or before ' . setting('lock_date') . '). Use a later date, or ask an admin to change the lock date.');
    $base = setting('base_cur', 'KES'); $cur = $h['currency'] ?: $base;
    $rate = $cur === $base ? 1.0 : (float)$h['rate'];
    if ($rate <= 0) throw new RuntimeException('Enter an exchange rate greater than zero.');
    $acc = array_column(rows('SELECT id, type, is_group FROM accounts WHERE active = 1'), null, 'id');
    $needFund = setting('require_fund', '1') === '1';
    $L = []; $cashId = (int)($h['cash_account_id'] ?? 0);
    foreach ($in as $r) {
        $aid = (int)($r['account_id'] ?? 0); $d = cents($r['debit'] ?? 0); $c = cents($r['credit'] ?? 0);
        if (!$aid && !$d && !$c) continue;
        if (!$aid || !isset($acc[$aid])) throw new RuntimeException('Every line needs a valid account.');
        if ($acc[$aid]['is_group']) throw new RuntimeException('Group accounts cannot be posted to. Pick a detail account.');
        if ($type === 'RV') { $d = 0; } elseif ($type === 'PV') { $c = 0; }
        if ($d < 0 || $c < 0 || (($d > 0) === ($c > 0))) throw new RuntimeException('Each line needs one positive amount (a debit or a credit, not both).');
        $fund = (int)($r['fund_id'] ?? 0);
        if ($needFund && !$fund && in_array($acc[$aid]['type'], ['income', 'expense'], true))
            throw new RuntimeException('Choose a fund on every income and expense line.');
        $L[] = ['account_id' => $aid, 'fund_id' => $fund ?: null, 'programme_id' => ((int)($r['programme_id'] ?? 0)) ?: null,
                'donor_id' => ((int)($r['donor_id'] ?? 0)) ?: null, 'memo' => trim((string)($r['memo'] ?? '')) ?: null, 'd' => $d, 'c' => $c, 'counter' => 0];
    }
    if (!$L) throw new RuntimeException('Add at least one line.');
    if ($type !== 'JV') {
        if (!$cashId || !isset($acc[$cashId])) throw new RuntimeException('Choose the cash or bank account.');
        $by = [];
        foreach ($L as $l) { $f = $l['fund_id'] ?? 0; $by[$f] = ($by[$f] ?? 0) + $l['d'] + $l['c']; }
        foreach ($by as $f => $amt)
            $L[] = ['account_id' => $cashId, 'fund_id' => $f ?: null, 'programme_id' => null, 'donor_id' => null, 'memo' => null,
                    'd' => $type === 'RV' ? $amt : 0, 'c' => $type === 'PV' ? $amt : 0, 'counter' => 1];
    }
    $sd = array_sum(array_column($L, 'd')); $sc = array_sum(array_column($L, 'c'));
    if (count($L) < 2 || $sd !== $sc) throw new RuntimeException('Debits (' . dec($sd) . ') and credits (' . dec($sc) . ') must be equal, with at least two lines.');
    foreach ($L as &$l) { $l['db'] = (int)round($l['d'] * $rate); $l['cb'] = (int)round($l['c'] * $rate); } unset($l);
    $diff = array_sum(array_column($L, 'db')) - array_sum(array_column($L, 'cb'));
    if ($diff !== 0) {                       // fix cents lost to rounding on the largest line
        $key = $diff > 0 ? 'cb' : 'db'; $best = null;
        foreach ($L as $i => $l) if ($l[$key] > 0 && ($best === null || $l[$key] > $L[$best][$key])) $best = $i;
        if ($best === null || abs($diff) > max(100, count($L))) throw new RuntimeException('Could not convert to the base currency. Check the exchange rate.');
        $L[$best][$key] += abs($diff);
    }
    $pdo = db(); $pdo->beginTransaction();
    try {
        $att = [$h['attach_name'] ?? null, $h['attach_file'] ?? null];
        if ($id) {
            $cur0 = row('SELECT status FROM entries WHERE id = ? FOR UPDATE', [$id]);
            if (!$cur0 || !in_array($cur0['status'], ['draft', 'pending'], true)) throw new RuntimeException('Only draft or pending entries can be edited.');
            q("UPDATE entries SET entry_date=?, reference=?, party=?, method=?, description=?, currency=?, rate=?, cash_account_id=?, status='draft' WHERE id=?",
                [$date, nul($h['reference']), nul($h['party']), nul($h['method']), nul($h['description']), $cur, $rate, $type === 'JV' ? null : $cashId, $id]);
            if ($att[1]) q('UPDATE entries SET attach_name=?, attach_file=? WHERE id=?', [$att[0], $att[1], $id]);
            q('DELETE FROM entry_lines WHERE entry_id = ?', [$id]);
        } else {
            $no = next_no($type, $date);
            q("INSERT INTO entries(entry_no, entry_date, type, reference, party, method, description, currency, rate, cash_account_id, status, created_by, attach_name, attach_file) VALUES(?,?,?,?,?,?,?,?,?,?,'draft',?,?,?)",
                [$no, $date, $type, nul($h['reference']), nul($h['party']), nul($h['method']), nul($h['description']), $cur, $rate, $type === 'JV' ? null : $cashId, me()['id'], $att[0], $att[1]]);
            $id = (int)$pdo->lastInsertId();
        }
        foreach ($L as $l)
            q('INSERT INTO entry_lines(entry_id, account_id, fund_id, programme_id, donor_id, memo, debit, credit, debit_base, credit_base, is_counter) VALUES(?,?,?,?,?,?,?,?,?,?,?)',
                [$id, $l['account_id'], $l['fund_id'], $l['programme_id'], $l['donor_id'], $l['memo'], dec($l['d']), dec($l['c']), dec($l['db']), dec($l['cb']), $l['counter']]);
        $pdo->commit();
    } catch (Throwable $t) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $t; }
    audit('save', 'entry', $id, $type . ' ' . $date . ' ' . dec($sd) . ' ' . $cur);
    return $id;
}

function submit_entry(int $id): void {
    $e = row('SELECT * FROM entries WHERE id = ?', [$id]);
    if (!$e || $e['status'] !== 'draft') throw new RuntimeException('Only draft entries can be submitted.');
    if (setting('approval', 'off') === 'on') {
        q("UPDATE entries SET status='pending' WHERE id = ?", [$id]);
        audit('submit', 'entry', $id, $e['entry_no']);
    } else post_entry($id);
}

function post_entry(int $id): void {
    $e = row('SELECT * FROM entries WHERE id = ?', [$id]); $u = me();
    if (!$e || !in_array($e['status'], ['draft', 'pending'], true)) throw new RuntimeException('This entry is already posted.');
    if (locked($e['entry_date'])) throw new RuntimeException('This entry is dated in a locked period.');
    if (setting('approval', 'off') === 'on') {
        if (!can('approve')) throw new RuntimeException('Only an approver or admin can post entries.');
        if ((int)$e['created_by'] === (int)$u['id']) throw new RuntimeException('Approval is on: someone other than the person who prepared this entry must approve it.');
    } elseif (!can('entry') && !can('approve')) throw new RuntimeException('You cannot post entries.');
    $t = row('SELECT COALESCE(SUM(debit_base),0) d, COALESCE(SUM(credit_base),0) c, COUNT(*) n FROM entry_lines WHERE entry_id = ?', [$id]);
    if ($t['n'] < 2 || abs($t['d'] - $t['c']) > 0.004) throw new RuntimeException('This entry does not balance.');
    q("UPDATE entries SET status='posted', approved_by=?, posted_at=NOW() WHERE id = ?", [$u['id'], $id]);
    audit('post', 'entry', $id, $e['entry_no']);
}

function reverse_entry(int $id, string $date, string $reason): int {
    $e = row('SELECT * FROM entries WHERE id = ?', [$id]);
    if (!can('approve')) throw new RuntimeException('Only an approver or admin can reverse entries.');
    if (!$e || $e['status'] !== 'posted' || $e['reversal_of']) throw new RuntimeException('Only a posted entry can be reversed.');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !strtotime($date)) throw new RuntimeException('Enter a valid reversal date.');
    if (locked($date)) throw new RuntimeException('The reversal date is in a locked period.');
    $pdo = db(); $pdo->beginTransaction();
    try {
        $no = next_no($e['type'], $date);
        q("INSERT INTO entries(entry_no, entry_date, type, reference, party, method, description, currency, rate, cash_account_id, status, reversal_of, created_by, approved_by, posted_at) VALUES(?,?,?,?,?,?,?,?,?,?,'posted',?,?,?,NOW())",
            [$no, $date, $e['type'], 'REV ' . $e['entry_no'], $e['party'], $e['method'], mb_substr('Reversal of ' . $e['entry_no'] . ($reason ? ': ' . $reason : ''), 0, 500), $e['currency'], $e['rate'], $e['cash_account_id'], $id, me()['id'], me()['id']]);
        $nid = (int)$pdo->lastInsertId();
        q('INSERT INTO entry_lines(entry_id, account_id, fund_id, programme_id, donor_id, memo, debit, credit, debit_base, credit_base, is_counter)
           SELECT ?, account_id, fund_id, programme_id, donor_id, memo, credit, debit, credit_base, debit_base, is_counter FROM entry_lines WHERE entry_id = ?', [$nid, $id]);
        q("UPDATE entries SET status='reversed' WHERE id = ?", [$id]);
        $pdo->commit();
    } catch (Throwable $t) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $t; }
    audit('reverse', 'entry', $id, $e['entry_no'] . ' -> ' . $no);
    return $nid;
}

function store_upload(?array $f): ?array {
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return null;
    if ($f['error'] !== UPLOAD_ERR_OK) throw new RuntimeException('The file could not be uploaded.');
    if ($f['size'] > 5 * 1024 * 1024) throw new RuntimeException('Attachments must be 5 MB or smaller.');
    $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'doc', 'docx', 'xls', 'xlsx'], true)) throw new RuntimeException('Allowed attachments: PDF, images, Word and Excel files.');
    $name = bin2hex(random_bytes(10)) . '.' . $ext;
    if (!move_uploaded_file($f['tmp_name'], __DIR__ . '/../uploads/' . $name)) throw new RuntimeException('The uploads folder is not writable. See the README.');
    return [mb_substr(basename($f['name']), 0, 200), $name];
}
