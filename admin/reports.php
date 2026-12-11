
<?php
session_start();

if (empty($_SESSION['user_id'])) {
    header("Location: ../auth/login.php");
    exit;
}

if (($_SESSION['user_role'] ?? '') !== 'owner') {
    http_response_code(403);
    exit("Access Denied!");
}

require_once __DIR__ . '/../config/database.php';

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function validDate($value) {
    $d = DateTime::createFromFormat('Y-m-d', $value);
    return $d && $d->format('Y-m-d') === $value;
}

$today = date('Y-m-d');
$monthStart = date('Y-m-01');

$from = trim($_GET['from'] ?? '');
$to = trim($_GET['to'] ?? '');

if (!validDate($from)) {
    $from = $monthStart;
}

if (!validDate($to)) {
    $to = $today;
}

if ($from > $to) {
    [$from, $to] = [$to, $from];
}

$grossSales = 0;
$bills = 0;
$refunds = 0;
$grossQty = 0;
$grossProfit = 0;
$retQty = 0;
$retProfit = 0;
$daily = [];
$topProducts = [];
$byShopkeeper = [];
$error = '';

try {

    $users = [];
    foreach ($pdo->query("SELECT id, name FROM users")->fetchAll(PDO::FETCH_ASSOC) as $u) {
        $users[(int)$u['id']] = $u['name'];
    }

    // Total sales aur bills
    $stmt = $pdo->prepare("
        SELECT COUNT(*) AS bills, COALESCE(SUM(total_amount), 0) AS sales
        FROM sales
        WHERE DATE(created_at) BETWEEN ? AND ?
    ");
    $stmt->execute([$from, $to]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $bills = (int)$row['bills'];
    $grossSales = (float)$row['sales'];

    // Refunds
    $stmt = $pdo->prepare("
        SELECT COALESCE(SUM(total_refund), 0) AS refunds
        FROM sale_returns
        WHERE DATE(created_at) BETWEEN ? AND ?
    ");
    $stmt->execute([$from, $to]);
    $refunds = (float)$stmt->fetchColumn();

    // Sold quantity aur profit
    $stmt = $pdo->prepare("
        SELECT COALESCE(SUM(si.quantity), 0) AS qty,
               COALESCE(SUM(si.subtotal - (si.quantity * si.purchase_price)), 0) AS profit
        FROM sale_items si
        JOIN sales s ON s.id = si.sale_id
        WHERE DATE(s.created_at) BETWEEN ? AND ?
    ");
    $stmt->execute([$from, $to]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $grossQty = (int)$row['qty'];
    $grossProfit = (float)$row['profit'];

    // Returned quantity aur profit
    $stmt = $pdo->prepare("
        SELECT COALESCE(SUM(ri.quantity), 0) AS qty,
               COALESCE(SUM(ri.refund_amount - (ri.quantity * ri.purchase_price)), 0) AS profit
        FROM sale_return_items ri
        JOIN sale_returns r ON r.id = ri.return_id
        WHERE DATE(r.created_at) BETWEEN ? AND ?
    ");
    $stmt->execute([$from, $to]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $retQty = (int)$row['qty'];
    $retProfit = (float)$row['profit'];

    // Daily sales
    $stmt = $pdo->prepare("
        SELECT DATE(created_at) AS day, COUNT(*) AS bills,
               SUM(total_amount) AS total
        FROM sales
        WHERE DATE(created_at) BETWEEN ? AND ?
        GROUP BY DATE(created_at)
    ");
    $stmt->execute([$from, $to]);

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $d) {
        $daily[$d['day']] = [
            'bills' => (int)$d['bills'],
            'sales' => (float)$d['total'],
            'refunds' => 0
        ];
    }

    // Daily returns
    $stmt = $pdo->prepare("
        SELECT DATE(created_at) AS day, SUM(total_refund) AS refunds
        FROM sale_returns
        WHERE DATE(created_at) BETWEEN ? AND ?
        GROUP BY DATE(created_at)
    ");
    $stmt->execute([$from, $to]);

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $d) {
        if (!isset($daily[$d['day']])) {
            $daily[$d['day']] = [
                'bills' => 0,
                'sales' => 0,
                'refunds' => 0
            ];
        }

        $daily[$d['day']]['refunds'] = (float)$d['refunds'];
    }

    krsort($daily);

    // Top products
    $stmt = $pdo->prepare("
        SELECT si.product_id, si.product_name,
               SUM(si.quantity) AS qty,
               SUM(si.subtotal) AS revenue,
               SUM(si.subtotal - (si.quantity * si.purchase_price)) AS profit
        FROM sale_items si
        JOIN sales s ON s.id = si.sale_id
        WHERE DATE(s.created_at) BETWEEN ? AND ?
        GROUP BY si.product_id, si.product_name
    ");
    $stmt->execute([$from, $to]);

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $topProducts[(int)$p['product_id']] = [
            'name' => $p['product_name'],
            'qty' => (int)$p['qty'],
            'revenue' => (float)$p['revenue'],
            'profit' => (float)$p['profit']
        ];
    }

    // Returned products
    $stmt = $pdo->prepare("
        SELECT ri.product_id, ri.product_name,
               SUM(ri.quantity) AS qty,
               SUM(ri.refund_amount) AS revenue,
               SUM(ri.refund_amount - (ri.quantity * ri.purchase_price)) AS profit
        FROM sale_return_items ri
        JOIN sale_returns r ON r.id = ri.return_id
        WHERE DATE(r.created_at) BETWEEN ? AND ?
        GROUP BY ri.product_id, ri.product_name
    ");
    $stmt->execute([$from, $to]);

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $pid = (int)$p['product_id'];

        if (!isset($topProducts[$pid])) {
            $topProducts[$pid] = [
                'name' => $p['product_name'],
                'qty' => 0,
                'revenue' => 0,
                'profit' => 0
            ];
        }

        $topProducts[$pid]['qty'] -= (int)$p['qty'];
        $topProducts[$pid]['revenue'] -= (float)$p['revenue'];
        $topProducts[$pid]['profit'] -= (float)$p['profit'];
    }

    usort($topProducts, function ($a, $b) {
        return [$b['qty'], $b['revenue']] <=> [$a['qty'], $a['revenue']];
    });

    $topProducts = array_slice($topProducts, 0, 10);

    // Shopkeeper wise sales
    $stmt = $pdo->prepare("
        SELECT shopkeeper_id, COUNT(*) AS bills, SUM(total_amount) AS total
        FROM sales
        WHERE DATE(created_at) BETWEEN ? AND ?
        GROUP BY shopkeeper_id
    ");
    $stmt->execute([$from, $to]);

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $s) {
        $sid = (int)$s['shopkeeper_id'];

        $byShopkeeper[$sid] = [
            'name' => $users[$sid] ?? 'Unknown',
            'bills' => (int)$s['bills'],
            'sales' => (float)$s['total'],
            'refunds' => 0
        ];
    }

    // Shopkeeper wise returns
    $stmt = $pdo->prepare("
        SELECT s.shopkeeper_id, SUM(r.total_refund) AS refunds
        FROM sale_returns r
        JOIN sales s ON s.id = r.sale_id
        WHERE DATE(r.created_at) BETWEEN ? AND ?
        GROUP BY s.shopkeeper_id
    ");
    $stmt->execute([$from, $to]);

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $s) {
        $sid = (int)$s['shopkeeper_id'];

        if (!isset($byShopkeeper[$sid])) {
            $byShopkeeper[$sid] = [
                'name' => $users[$sid] ?? 'Unknown',
                'bills' => 0,
                'sales' => 0,
                'refunds' => 0
            ];
        }

        $byShopkeeper[$sid]['refunds'] = (float)$s['refunds'];
    }

    uasort($byShopkeeper, function ($a, $b) {
        return ($b['sales'] - $b['refunds']) <=> ($a['sales'] - $a['refunds']);
    });

} catch (PDOException $ex) {
    error_log($ex->getMessage());
    $error = "Report load karte waqt database error aaya. Database aur return records check karein.";
}

$netSales = $grossSales - $refunds;
$netQty = $grossQty - $retQty;
$netProfit = $grossProfit - $retProfit;

$last7 = date('Y-m-d', strtotime('-6 days'));
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Reports | Auto Parts Management</title>

<style>
:root {
    --primary: #2563eb;
    --primary-dark: #1d4ed8;
    --primary-light: #eff6ff;
    --background: #f4f7fb;
    --surface: #ffffff;
    --border: #e2e8f0;
    --text: #172033;
    --muted: #64748b;
    --success: #15803d;
    --danger: #dc2626;
    --shadow: 0 5px 20px rgba(15, 23, 42, .05);
}

* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
}

body {
    font-family: 'Segoe UI', Arial, sans-serif;
    background: var(--background);
    color: var(--text);
    padding: 30px;
}

.container {
    max-width: 1250px;
    margin: auto;
}

.header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    margin-bottom: 26px;
}

.header h1 {
    font-size: 27px;
    color: var(--text);
}

.subtitle {
    color: var(--muted);
    font-size: 14px;
    margin-top: 6px;
}

.back-btn {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    color: var(--primary);
    background: white;
    border: 1px solid var(--border);
    text-decoration: none;
    padding: 11px 16px;
    border-radius: 9px;
    font-size: 14px;
    font-weight: 600;
    transition: .2s;
}

.back-btn:hover {
    background: var(--primary-light);
    border-color: var(--primary);
}

.card {
    background: var(--surface);
    border: 1px solid var(--border);
    border-radius: 13px;
    padding: 24px;
    margin-bottom: 24px;
    box-shadow: var(--shadow);
}

.filter-form {
    display: flex;
    gap: 12px;
    flex-wrap: wrap;
    align-items: end;
}

.filter-group {
    display: flex;
    flex-direction: column;
    gap: 7px;
}

.filter-form label {
    color: #475569;
    font-size: 12px;
    font-weight: 700;
}

.filter-form input {
    padding: 11px 12px;
    background: white;
    border: 1px solid #cbd5e1;
    border-radius: 8px;
    color: var(--text);
    outline: none;
}

.filter-form input:focus {
    border-color: var(--primary);
    box-shadow: 0 0 0 3px rgba(37, 99, 235, .10);
}

.show-btn,
.quick-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    text-decoration: none;
    padding: 11px 16px;
    border-radius: 8px;
    font-size: 13px;
    font-weight: 600;
    transition: .2s;
}

.show-btn {
    background: var(--primary);
    color: white;
    border: none;
    cursor: pointer;
}

.show-btn:hover {
    background: var(--primary-dark);
}

.quick {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
    margin-top: 17px;
}

.quick-btn {
    background: white;
    color: var(--primary);
    border: 1px solid #bfdbfe;
}

.quick-btn:hover {
    background: var(--primary-light);
}

.stats {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 18px;
    margin-bottom: 24px;
}

.stat {
    background: white;
    border: 1px solid var(--border);
    border-radius: 13px;
    padding: 21px;
    box-shadow: var(--shadow);
}

.stat-top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
}

.stat span {
    color: var(--muted);
    font-size: 13px;
    font-weight: 600;
}

.stat-icon {
    width: 39px;
    height: 39px;
    display: grid;
    place-items: center;
    background: var(--primary-light);
    color: var(--primary);
    border-radius: 10px;
    font-size: 18px;
}

.stat strong {
    display: block;
    color: var(--text);
    font-size: 25px;
    margin-top: 12px;
    overflow-wrap: anywhere;
}

.stat strong.profit {
    color: var(--success);
}

.stat strong.loss {
    color: var(--danger);
}

.stat small {
    display: block;
    color: var(--muted);
    font-size: 12px;
    margin-top: 7px;
    line-height: 1.6;
}

.two-col {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 24px;
}

h2 {
    color: var(--text);
    font-size: 18px;
    margin-bottom: 18px;
}

.table-wrap {
    overflow-x: auto;
    border: 1px solid var(--border);
    border-radius: 9px;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 440px;
}

th, td {
    padding: 13px 12px;
    text-align: left;
    border-bottom: 1px solid var(--border);
    font-size: 13px;
}

th {
    color: #475569;
    background: #f8fafc;
    font-size: 11px;
    text-transform: uppercase;
    letter-spacing: .3px;
}

tbody tr:hover {
    background: #f8fbff;
}

tbody tr:last-child td {
    border-bottom: none;
}

.num {
    text-align: right;
    white-space: nowrap;
}

.neg {
    color: var(--danger);
    font-weight: 600;
}

.positive {
    color: var(--success);
    font-weight: 600;
}

.note {
    color: var(--muted);
    font-size: 12px;
    margin-top: 14px;
    line-height: 1.7;
    background: #f8fafc;
    border: 1px solid var(--border);
    border-radius: 8px;
    padding: 12px;
}

.error {
    background: #fee2e2;
    color: #991b1b;
    border: 1px solid #fecaca;
    padding: 14px 16px;
    border-radius: 9px;
    margin-bottom: 20px;
    font-size: 14px;
}

.empty {
    text-align: center;
    color: var(--muted);
    padding: 25px !important;
}

@media(max-width: 1000px) {
    .stats {
        grid-template-columns: repeat(2, 1fr);
    }

    .two-col {
        grid-template-columns: 1fr;
    }
}

@media(max-width: 560px) {
    body {
        padding: 14px;
    }

    .header {
        align-items: flex-start;
        flex-direction: column;
    }

    .header h1 {
        font-size: 23px;
    }

    .stats {
        grid-template-columns: 1fr;
    }

    .filter-form {
        align-items: stretch;
        flex-direction: column;
    }

    .filter-group,
    .filter-form input,
    .show-btn {
        width: 100%;
    }

    .card {
        padding: 16px;
    }

    .stat strong {
        font-size: 23px;
    }
}
</style>
</head>

<body>
<div class="container">

    <div class="header">
        <div>
            <h1>Business Reports</h1>
            <p class="subtitle">Sales, returns, profit aur shopkeeper performance ka overview.</p>
        </div>

        <a href="dashboard.php" class="back-btn">
            ← Back to Dashboard
        </a>
    </div>

    <?php if ($error): ?>
        <div class="error"><?= e($error) ?></div>
    <?php endif; ?>

    <section class="card">

        <h2>Report Date Range</h2>

        <form method="GET" class="filter-form">

            <div class="filter-group">
                <label>FROM DATE</label>
                <input type="date" name="from" value="<?= e($from) ?>">
            </div>

            <div class="filter-group">
                <label>TO DATE</label>
                <input type="date" name="to" value="<?= e($to) ?>">
            </div>

            <button type="submit" class="show-btn">
                Show Report
            </button>

        </form>

        <div class="quick">
            <a class="quick-btn"
               href="reports.php?from=<?= e($today) ?>&to=<?= e($today) ?>">
                Today
            </a>

            <a class="quick-btn"
               href="reports.php?from=<?= e($last7) ?>&to=<?= e($today) ?>">
                Last 7 Days
            </a>

            <a class="quick-btn"
               href="reports.php?from=<?= e($monthStart) ?>&to=<?= e($today) ?>">
                This Month
            </a>
        </div>

    </section>

    <section class="stats">

        <div class="stat">
            <div class="stat-top">
                <span>Net Sales</span>
                <div class="stat-icon">💰</div>
            </div>

            <strong>Rs. <?= e(number_format($netSales, 2)) ?></strong>

            <small>
                Sales: <?= e(number_format($grossSales, 2)) ?>
                <br>
                Returns: <?= e(number_format($refunds, 2)) ?>
            </small>
        </div>

        <div class="stat">
            <div class="stat-top">
                <span>Total Bills</span>
                <div class="stat-icon">🧾</div>
            </div>

            <strong><?= e($bills) ?></strong>
            <small>Selected date range</small>
        </div>

        <div class="stat">
            <div class="stat-top">
                <span>Items Sold (Net)</span>
                <div class="stat-icon">📦</div>
            </div>

            <strong><?= e($netQty) ?></strong>
            <small>Returned items: <?= e($retQty) ?></small>
        </div>

        <div class="stat">
            <div class="stat-top">
                <span>Estimated Profit</span>
                <div class="stat-icon">📈</div>
            </div>

            <strong class="<?= $netProfit >= 0 ? 'profit' : 'loss' ?>">
                Rs. <?= e(number_format($netProfit, 2)) ?>
            </strong>

            <small>After deducting returned-item profit</small>
        </div>

    </section>

    <section class="two-col">

        <div class="card">
            <h2>Daily Sales</h2>

            <div class="table-wrap">
                <table>

                    <thead>
                        <tr>
                            <th>Date</th>
                            <th class="num">Bills</th>
                            <th class="num">Sales</th>
                            <th class="num">Returns</th>
                            <th class="num">Net</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php if (count($daily) > 0): ?>

                        <?php foreach ($daily as $day => $d): ?>
                            <tr>
                                <td><?= e(date('d M Y', strtotime($day))) ?></td>

                                <td class="num"><?= e($d['bills']) ?></td>

                                <td class="num">
                                    <?= e(number_format($d['sales'], 2)) ?>
                                </td>

                                <td class="num <?= $d['refunds'] > 0 ? 'neg' : '' ?>">
                                    <?= e(number_format($d['refunds'], 2)) ?>
                                </td>

                                <td class="num positive">
                                    <?= e(number_format($d['sales'] - $d['refunds'], 2)) ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>

                    <?php else: ?>

                        <tr>
                            <td colspan="5" class="empty">
                                Is muddat mein koi sale nahi.
                            </td>
                        </tr>

                    <?php endif; ?>

                    </tbody>
                </table>
            </div>
        </div>

        <div class="card">
            <h2>Shopkeeper Wise Performance</h2>

            <div class="table-wrap">
                <table>

                    <thead>
                        <tr>
                            <th>Shopkeeper</th>
                            <th class="num">Bills</th>
                            <th class="num">Returns</th>
                            <th class="num">Net Sales</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php if (count($byShopkeeper) > 0): ?>

                        <?php foreach ($byShopkeeper as $row): ?>
                            <tr>
                                <td><strong><?= e($row['name']) ?></strong></td>

                                <td class="num"><?= e($row['bills']) ?></td>

                                <td class="num <?= $row['refunds'] > 0 ? 'neg' : '' ?>">
                                    <?= e(number_format($row['refunds'], 2)) ?>
                                </td>

                                <td class="num positive">
                                    <?= e(number_format($row['sales'] - $row['refunds'], 2)) ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>

                    <?php else: ?>

                        <tr>
                            <td colspan="4" class="empty">
                                Is muddat mein koi sale nahi.
                            </td>
                        </tr>

                    <?php endif; ?>

                    </tbody>
                </table>
            </div>
        </div>

    </section>

    <section class="card">

        <h2>Top Selling Products</h2>

        <div class="table-wrap">
            <table>

                <thead>
                    <tr>
                        <th>#</th>
                        <th>Product</th>
                        <th class="num">Qty Sold (Net)</th>
                        <th class="num">Revenue (Net)</th>
                        <th class="num">Estimated Profit</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (count($topProducts) > 0): ?>

                    <?php foreach ($topProducts as $i => $p): ?>
                        <tr>
                            <td><?= e($i + 1) ?></td>

                            <td><strong><?= e($p['name']) ?></strong></td>

                            <td class="num">
                                <?= e($p['qty']) ?>
                            </td>

                            <td class="num">
                                <?= e(number_format($p['revenue'], 2)) ?>
                            </td>

                            <td class="num <?= $p['profit'] >= 0 ? 'positive' : 'neg' ?>">
                                <?= e(number_format($p['profit'], 2)) ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>

                <?php else: ?>

                    <tr>
                        <td colspan="5" class="empty">
                            Is muddat mein koi product nahi bika.
                        </td>
                    </tr>

                <?php endif; ?>

                </tbody>
            </table>
        </div>

        <p class="note">
            Profit = Selling Price minus Purchase Price, jo sale ke waqt save hui thi.
            Returns un ki return wali tareekh par sales se ghatayi jati hain,
            bill ki tareekh par nahi.
        </p>

    </section>

</div>
</body>
</html>
