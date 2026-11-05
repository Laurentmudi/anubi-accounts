<?php
declare(strict_types=1);
if (is_file(__DIR__ . '/config.php')) { exit('<p style="font-family:sans-serif;padding:2rem">Already installed. For safety, delete install.php from the server.</p>'); }
$err = ''; $done = false; $v = $_POST + ['org' => 'Anubi Foundation CBO', 'host' => 'localhost', 'db' => '', 'user' => '', 'pass' => '', 'name' => '', 'email' => '', 'apass' => ''];
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (strlen($v['apass']) < 8) throw new Exception('Admin password must be at least 8 characters.');
        if (!filter_var($v['email'], FILTER_VALIDATE_EMAIL)) throw new Exception('Enter a valid admin email.');
        if (trim($v['name']) === '' || trim($v['org']) === '') throw new Exception('Organisation and admin name are required.');
        $pdo = new PDO("mysql:host={$v['host']};dbname={$v['db']};charset=utf8mb4", $v['user'], $v['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        if ($pdo->query("SHOW TABLES LIKE 'entries'")->fetchColumn()) throw new Exception('This database already has accounting tables. Use an empty database.');
        foreach (array_filter(array_map('trim', explode(';', file_get_contents(__DIR__ . '/schema.sql')))) as $sql) $pdo->exec($sql);
        $ins = fn($sql, $p = []) => $pdo->prepare($sql)->execute($p);
        foreach (['org_name' => trim($v['org']), 'org_address' => '', 'org_phone' => '', 'org_email' => '', 'base_cur' => 'KES', 'fy_start' => '1',
                  'lock_date' => '', 'approval' => 'off', 'require_fund' => '1'] as $k => $x) $ins('INSERT INTO settings(k, v) VALUES(?, ?)', [$k, $x]);
        $ins('INSERT INTO users(name, email, pass, role) VALUES(?,?,?,?)', [trim($v['name']), strtolower(trim($v['email'])), password_hash($v['apass'], PASSWORD_DEFAULT), 'admin']);
        $ins("INSERT INTO funds(code, name, restricted) VALUES('GEN', 'General fund', 0)");
        foreach ([['SPT', 'Sports and talent'], ['EDU', 'Education'], ['ADV', 'Civic advocacy'], ['CDV', 'Community development'], ['ADM', 'Administration and governance']] as $r)
            $ins('INSERT INTO programmes(code, name) VALUES(?, ?)', $r);
        $ins("INSERT INTO currencies(code, name, rate) VALUES ('KES', 'Kenya shilling', 1), ('USD', 'US dollar', 129), ('EUR', 'Euro', 150), ('GBP', 'Pound sterling', 172)");
        // code, name, type, parent code, group?, cash?
        $coa = [
            ['1000', 'Assets', 'asset', null, 1, 0], ['1100', 'Cash and bank', 'asset', '1000', 1, 0], ['1110', 'Cash in hand', 'asset', '1100', 0, 1],
            ['1120', 'M-Pesa', 'asset', '1100', 0, 1], ['1130', 'Bank account - main', 'asset', '1100', 0, 1], ['1200', 'Receivables', 'asset', '1000', 1, 0],
            ['1210', 'Grants receivable', 'asset', '1200', 0, 0], ['1220', 'Membership fees receivable', 'asset', '1200', 0, 0], ['1230', 'Staff and other advances', 'asset', '1200', 0, 0],
            ['1300', 'Property and equipment', 'asset', '1000', 1, 0], ['1310', 'Equipment at cost', 'asset', '1300', 0, 0], ['1320', 'Accumulated depreciation', 'asset', '1300', 0, 0],
            ['2000', 'Liabilities', 'liability', null, 1, 0], ['2100', 'Accounts payable', 'liability', '2000', 0, 0], ['2200', 'Accrued expenses', 'liability', '2000', 0, 0],
            ['2300', 'Statutory deductions payable', 'liability', '2000', 0, 0], ['2400', 'Grants received in advance', 'liability', '2000', 0, 0],
            ['3000', 'Net assets', 'equity', null, 1, 0], ['3100', 'Accumulated fund', 'equity', '3000', 0, 0], ['3200', 'Reserves', 'equity', '3000', 0, 0],
            ['4000', 'Income', 'income', null, 1, 0], ['4100', 'Grants', 'income', '4000', 1, 0], ['4110', 'Institutional grants', 'income', '4100', 0, 0],
            ['4200', 'Donations', 'income', '4000', 1, 0], ['4210', 'Local donations', 'income', '4200', 0, 0], ['4220', 'Foreign donations', 'income', '4200', 0, 0],
            ['4300', 'Membership', 'income', '4000', 1, 0], ['4310', 'Registration fees', 'income', '4300', 0, 0], ['4320', 'Annual subscriptions', 'income', '4300', 0, 0],
            ['4400', 'Other income', 'income', '4000', 1, 0], ['4410', 'Fundraising events', 'income', '4400', 0, 0], ['4420', 'Interest and other income', 'income', '4400', 0, 0],
            ['5000', 'Expenditure', 'expense', null, 1, 0], ['5100', 'Programme costs', 'expense', '5000', 1, 0], ['5110', 'Bursaries and scholarships', 'expense', '5100', 0, 0],
            ['5120', 'Sports equipment and kits', 'expense', '5100', 0, 0], ['5130', 'Training and workshops', 'expense', '5100', 0, 0], ['5140', 'Facilitators and stipends', 'expense', '5100', 0, 0],
            ['5150', 'Venues and events', 'expense', '5100', 0, 0], ['5160', 'Monitoring and evaluation', 'expense', '5100', 0, 0],
            ['5200', 'Staff costs', 'expense', '5000', 1, 0], ['5210', 'Salaries and wages', 'expense', '5200', 0, 0], ['5220', 'Statutory contributions', 'expense', '5200', 0, 0],
            ['5300', 'Administration', 'expense', '5000', 1, 0], ['5310', 'Rent', 'expense', '5300', 0, 0], ['5320', 'Utilities', 'expense', '5300', 0, 0],
            ['5330', 'Transport and travel', 'expense', '5300', 0, 0], ['5340', 'Communication and internet', 'expense', '5300', 0, 0], ['5350', 'Office supplies', 'expense', '5300', 0, 0],
            ['5360', 'Audit and professional fees', 'expense', '5300', 0, 0], ['5370', 'Bank and M-Pesa charges', 'expense', '5300', 0, 0], ['5380', 'Depreciation', 'expense', '5300', 0, 0],
            ['5390', 'Licences and registration', 'expense', '5300', 0, 0],
        ];
        $ids = [];
        foreach ($coa as [$c, $n, $t, $pc, $g, $ca]) {
            $ins('INSERT INTO accounts(code, name, type, parent_id, is_group, is_cash) VALUES(?,?,?,?,?,?)', [$c, $n, $t, $pc ? $ids[$pc] : null, $g, $ca]);
            $ids[$c] = (int)$pdo->lastInsertId();
        }
        $cfg = "<?php\nreturn " . var_export(['db_host' => $v['host'], 'db_name' => $v['db'], 'db_user' => $v['user'], 'db_pass' => $v['pass'], 'debug' => false], true) . ";\n";
        if (!@file_put_contents(__DIR__ . '/config.php', $cfg)) throw new Exception('Database is ready, but config.php could not be written. Make this folder writable, delete the tables, and run the installer again.');
        $done = true;
    } catch (Throwable $x) { $err = $x->getMessage(); }
}
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Install</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"><link href="assets/style.css" rel="stylesheet"></head>
<body class="auth"><div class="auth-card" style="max-width:560px">
<?php if ($done): ?>
  <h1 class="h4">Installation complete</h1>
  <p>Your accounting system is ready. <strong>Delete install.php from the server now.</strong></p>
  <a class="btn btn-primary" href="index.php?p=login">Go to sign in</a>
<?php else: ?>
  <h1 class="h4">Set up the accounting system</h1>
  <p class="text-secondary">Create an empty MySQL database first, then fill this in.</p>
  <?php if ($err): ?><div class="alert alert-danger"><?= h($err) ?></div><?php endif; ?>
  <form method="post" class="row g-3">
    <div class="col-12"><label class="form-label">Organisation name</label><input class="form-control" name="org" value="<?= h($v['org']) ?>" required></div>
    <div class="col-md-6"><label class="form-label">Database host</label><input class="form-control" name="host" value="<?= h($v['host']) ?>" required></div>
    <div class="col-md-6"><label class="form-label">Database name</label><input class="form-control" name="db" value="<?= h($v['db']) ?>" required></div>
    <div class="col-md-6"><label class="form-label">Database user</label><input class="form-control" name="user" value="<?= h($v['user']) ?>" required></div>
    <div class="col-md-6"><label class="form-label">Database password</label><input class="form-control" type="password" name="pass" value="<?= h($v['pass']) ?>"></div>
    <div class="col-md-6"><label class="form-label">Admin name</label><input class="form-control" name="name" value="<?= h($v['name']) ?>" required></div>
    <div class="col-md-6"><label class="form-label">Admin email</label><input class="form-control" type="email" name="email" value="<?= h($v['email']) ?>" required></div>
    <div class="col-12"><label class="form-label">Admin password (8+ characters)</label><input class="form-control" type="password" name="apass" required></div>
    <div class="col-12"><button class="btn btn-primary w-100">Install</button></div>
  </form>
<?php endif; ?>
</div></body></html>
