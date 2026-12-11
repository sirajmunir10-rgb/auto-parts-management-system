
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

$from = trim($_GET['from'] ?? '');
$to = trim($_GET['to'] ?? '');
$shopkeeperId = (int)($_GET['shopkeeper'] ?? 0);

$where = "1=1";
$params = [];

if ($from !== '' && validDate($from)) {
    $where .= " AND DATE(s.created_at) >= ?";
    $params[] = $from;
} else {
    $from = '';
}

if ($to !== '' && validDate($to)) {
    $where .= " AND DATE(s.created_at) <= ?";
    $params[] = $to;
} else {
    $to = '';
}

if ($shopkeeperId > 0) {
    $where .= " AND s.shopkeeper_id = ?";
    $params[] = $shopkeeperId;
}

$list = $pdo->prepare("
    SELECT s.id, s.customer_name, s.total_amount, s.created_at,
           u.name AS shopkeeper_name
    FROM sales s
    LEFT JOIN users u ON u.id = s.shopkeeper_id
    WHERE $where
    ORDER BY s.id DESC
    LIMIT 200
");
$list->execute($params);
$sales = $list->fetchAll(PDO::FETCH_ASSOC);

$sum = $pdo->prepare("
    SELECT COUNT(*) AS cnt, COALESCE(SUM(s.total_amount), 0) AS total
    FROM sales s WHERE $where
");
$sum->execute($params);
$summary = $sum->fetch(PDO::FETCH_ASSOC);

$today = $pdo->query("
    SELECT COUNT(*) AS cnt, COALESCE(SUM(total_amount), 0) AS total
    FROM sales WHERE DATE(created_at) = CURDATE()
")->fetch(PDO::FETCH_ASSOC);

$shopkeepers = $pdo->query("
    SELECT id, name FROM users
    WHERE role = 'shopkeeper'
    ORDER BY name ASC
")->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Sales Management | Auto Parts</title>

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
    max-width: 1200px;
    margin: auto;
}

.header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    margin-bottom: 28px;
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
    text-decoration: none;
    color: var(--primary);
    background: white;
    border: 1px solid var(--border);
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

.stats {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 18px;
    margin-bottom: 25px;
}

.stat {
    background: var(--surface);
    border: 1px solid var(--border);
    border-radius: 13px;
    padding: 23px;
    box-shadow: var(--shadow);
}

.stat-top {
    display: flex;
    align-items: center;
    justify-content: space-between;
}

.stat span {
    color: var(--muted);
    font-size: 13px;
    font-weight: 600;
}

.stat-icon {
    width: 40px;
    height: 40px;
    display: grid;
    place-items: center;
    border-radius: 10px;
    background: var(--primary-light);
    color: var(--primary);
    font-size: 19px;
}

.stat strong {
    display: block;
    color: var(--text);
    font-size: 27px;
    margin-top: 12px;
}

.card {
    background: var(--surface);
    border: 1px solid var(--border);
    border-radius: 13px;
    padding: 25px;
    box-shadow: var(--shadow);
}

.card-heading {
    display: flex;
    align-items: center;
    gap: 10px;
    margin-bottom: 22px;
}

.heading-icon {
    width: 36px;
    height: 36px;
    display: grid;
    place-items: center;
    border-radius: 9px;
    background: var(--primary-light);
    color: var(--primary);
    font-size: 18px;
}

.card-heading h2 {
    font-size: 19px;
}

.filter-form {
    display: flex;
    gap: 12px;
    flex-wrap: wrap;
    align-items: end;
    padding: 18px;
    background: #f8fafc;
    border: 1px solid var(--border);
    border-radius: 10px;
    margin-bottom: 20px;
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

.filter-form input,
.filter-form select {
    min-width: 150px;
    padding: 10px 12px;
    background: white;
    border: 1px solid #cbd5e1;
    border-radius: 8px;
    color: var(--text);
    font-family: inherit;
    outline: none;
}

.filter-form input:focus,
.filter-form select:focus {
    border-color: var(--primary);
    box-shadow: 0 0 0 3px rgba(37, 99, 235, .10);
}

.filter-btn,
.clear-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    text-decoration: none;
    padding: 11px 17px;
    border-radius: 8px;
    font-size: 13px;
    font-weight: 600;
    cursor: pointer;
}

.filter-btn {
    background: var(--primary);
    color: white;
    border: none;
}

.filter-btn:hover {
    background: var(--primary-dark);
}

.clear-btn {
    background: white;
    color: #475569;
    border: 1px solid var(--border);
}

.clear-btn:hover {
    background: #f1f5f9;
}

.summary {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 10px;
    background: var(--primary-light);
    border: 1px solid #dbeafe;
    border-radius: 9px;
    padding: 14px 16px;
    margin-bottom: 20px;
    color: #334155;
    font-size: 14px;
}

.summary strong {
    color: var(--primary-dark);
    font-size: 16px;
}

.table-wrap {
    overflow-x: auto;
    border: 1px solid var(--border);
    border-radius: 9px;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 800px;
}

th, td {
    padding: 15px 14px;
    text-align: left;
    border-bottom: 1px solid var(--border);
    font-size: 13px;
}

th {
    background: #f8fafc;
    color: #475569;
    font-size: 12px;
    text-transform: uppercase;
    letter-spacing: .4px;
}

tbody tr:hover {
    background: #f8fbff;
}

tbody tr:last-child td {
    border-bottom: none;
}

.bill-number {
    color: var(--primary);
    font-weight: 700;
}

.amount {
    font-weight: 700;
    color: #172033;
    white-space: nowrap;
}

.receipt-btn,
.return-btn {
    display: inline-block;
    text-decoration: none;
    padding: 8px 12px;
    border-radius: 7px;
    font-size: 12px;
    font-weight: 700;
    white-space: nowrap;
    transition: .2s;
}

.receipt-btn {
    background: var(--primary-light);
    color: var(--primary);
    border: 1px solid #bfdbfe;
}

.receipt-btn:hover {
    background: var(--primary);
    color: white;
}

.return-btn {
    background: #fff7ed;
    color: #c2410c;
    border: 1px solid #fed7aa;
    margin-left: 5px;
}

.return-btn:hover {
    background: #ffedd5;
}

.empty {
    text-align: center;
    padding: 35px !important;
    color: var(--muted);
}

@media(max-width: 650px) {
    body {
        padding: 15px;
    }

    .header {
        align-items: flex-start;
        flex-direction: column;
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
    .filter-form select {
        width: 100%;
    }

    .filter-btn,
    .clear-btn {
        width: 100%;
    }

    .card {
        padding: 17px;
    }
}
</style>
</head>

<body>
<div class="container">

    <div class="header">
        <div>
            <h1>Sales Management</h1>
            <p class="subtitle">Sales records, shopkeeper performance aur receipts manage karein.</p>
        </div>

        <a href="dashboard.php" class="back-btn">
            ← Back to Dashboard
        </a>
    </div>

    <div class="stats">

        <div class="stat">
            <div class="stat-top">
                <span>Today's Bills</span>
                <div class="stat-icon">🧾</div>
            </div>
            <strong><?= e($today['cnt']) ?></strong>
        </div>

        <div class="stat">
            <div class="stat-top">
                <span>Today's Total Sales</span>
                <div class="stat-icon">💰</div>
            </div>
            <strong>Rs. <?= e(number_format((float)$today['total'], 2)) ?></strong>
        </div>

    </div>

    <section class="card">

        <div class="card-heading">
            <div class="heading-icon">📊</div>
            <h2>Sales Records</h2>
        </div>

        <form method="GET" class="filter-form">

            <div class="filter-group">
                <label>FROM DATE</label>
                <input type="date" name="from" value="<?= e($from) ?>">
            </div>

            <div class="filter-group">
                <label>TO DATE</label>
                <input type="date" name="to" value="<?= e($to) ?>">
            </div>

            <div class="filter-group">
                <label>SHOPKEEPER</label>
                <select name="shopkeeper">
                    <option value="0">All Shopkeepers</option>

                    <?php foreach ($shopkeepers as $sk): ?>
                        <option value="<?= e($sk['id']) ?>"
                            <?= $shopkeeperId === (int)$sk['id'] ? 'selected' : '' ?>>
                            <?= e($sk['name']) ?>
                        </option>
                    <?php endforeach; ?>

                </select>
            </div>

            <button type="submit" class="filter-btn">Apply Filters</button>

            <?php if ($from !== '' || $to !== '' || $shopkeeperId > 0): ?>
                <a href="sales.php" class="clear-btn">Clear Filters</a>
            <?php endif; ?>

        </form>

        <div class="summary">
            <span>
                Showing <strong><?= e($summary['cnt']) ?></strong> sales
                (maximum 200 records displayed)
            </span>

            <span>
                Total Amount:
                <strong>Rs. <?= e(number_format((float)$summary['total'], 2)) ?></strong>
            </span>
        </div>

        <div class="table-wrap">
            <table>

                <thead>
                    <tr>
                        <th>Bill #</th>
                        <th>Date & Time</th>
                        <th>Shopkeeper</th>
                        <th>Customer</th>
                        <th>Total Amount</th>
                        <th>Actions</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (count($sales) > 0): ?>

                    <?php foreach ($sales as $s): ?>
                        <tr>

                            <td class="bill-number">
                                #<?= e($s['id']) ?>
                            </td>

                            <td>
                                <?= e(date('d M Y, h:i A', strtotime($s['created_at']))) ?>
                            </td>

                            <td>
                                <?= e($s['shopkeeper_name'] ?? '-') ?>
                            </td>

                            <td>
                                <?= e($s['customer_name'] ?? 'Walk-in') ?>
                            </td>

                            <td class="amount">
                                Rs. <?= e(number_format((float)$s['total_amount'], 2)) ?>
                            </td>

                            <td>
                                <a href="../shopkeeper/receipt.php?id=<?= e($s['id']) ?>"
                                   class="receipt-btn">
                                    View Receipt
                                </a>

                                <a href="return_sale.php?id=<?= e($s['id']) ?>"
                                   class="return-btn">
                                    Return
                                </a>
                            </td>

                        </tr>
                    <?php endforeach; ?>

                <?php else: ?>

                    <tr>
                        <td colspan="6" class="empty">
                            Koi sale nahi mili.
                        </td>
                    </tr>

                <?php endif; ?>

                </tbody>
            </table>
        </div>

    </section>

</div>
</body>
</html>
