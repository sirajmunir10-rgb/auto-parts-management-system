
<?php
session_start();

// LOGIN PROTECTION
if (empty($_SESSION['user_id'])) {
    header("Location: ../auth/login.php");
    exit;
}

// OWNER ROLE PROTECTION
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

$message = '';
$messageType = '';

if (isset($_GET['done'])) {
    $doneId = (int)$_GET['done'];

    $q = $pdo->prepare("
        SELECT total_cost
        FROM purchases
        WHERE id = ?
        LIMIT 1
    ");

    $q->execute([$doneId]);
    $done = $q->fetch(PDO::FETCH_ASSOC);

    if ($done) {
        $message = "Purchase #" . $doneId .
            " save ho gayi. Total cost: " .
            number_format((float)$done['total_cost'], 2) .
            ". Stock barh gaya.";

        $messageType = "success";
    }
}

// DATE FILTERS
$from = trim($_GET['from'] ?? '');
$to = trim($_GET['to'] ?? '');

$where = "1=1";
$params = [];

if ($from !== '' && validDate($from)) {
    $where .= " AND DATE(p.created_at) >= ?";
    $params[] = $from;
} else {
    $from = '';
}

if ($to !== '' && validDate($to)) {
    $where .= " AND DATE(p.created_at) <= ?";
    $params[] = $to;
} else {
    $to = '';
}

// DATA
$purchases = [];
$itemsByPurchase = [];
$summary = ['cnt' => 0, 'total' => 0];

try {

    // PURCHASE LIST
    $list = $pdo->prepare("
        SELECT
            p.id,
            p.supplier_name,
            p.invoice_no,
            p.notes,
            p.total_cost,
            p.created_at,
            u.name AS by_name
        FROM purchases p
        LEFT JOIN users u ON u.id = p.created_by
        WHERE $where
        ORDER BY p.id DESC
        LIMIT 200
    ");

    $list->execute($params);
    $purchases = $list->fetchAll(PDO::FETCH_ASSOC);

    // SUMMARY
    $sum = $pdo->prepare("
        SELECT
            COUNT(*) AS cnt,
            COALESCE(SUM(p.total_cost), 0) AS total
        FROM purchases p
        WHERE $where
    ");

    $sum->execute($params);
    $summary = $sum->fetch(PDO::FETCH_ASSOC);

    // PURCHASE ITEMS
    if (count($purchases) > 0) {

        $ids = array_map(function ($row) {
            return (int)$row['id'];
        }, $purchases);

        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        $itemsStmt = $pdo->prepare("
            SELECT
                purchase_id,
                product_name,
                quantity,
                unit_cost,
                subtotal
            FROM purchase_items
            WHERE purchase_id IN ($placeholders)
            ORDER BY id ASC
        ");

        $itemsStmt->execute($ids);

        foreach ($itemsStmt->fetchAll(PDO::FETCH_ASSOC) as $item) {
            $itemsByPurchase[(int)$item['purchase_id']][] = $item;
        }
    }

} catch (PDOException $ex) {

    error_log($ex->getMessage());

    if ($message === '') {
        $message = "Purchases load nahi hui. Database tables check karein.";
        $messageType = "error";
    }
}

$totalPurchases = (int)($summary['cnt'] ?? 0);
$totalCost = (float)($summary['total'] ?? 0);
?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Purchases Management | Maher Auto Point</title>

<style>

:root {
    --primary: #2563eb;
    --primary-dark: #1d4ed8;
    --primary-light: #eff6ff;
    --body-bg: #f5f7fb;
    --white: #ffffff;
    --text: #1e293b;
    --muted: #64748b;
    --border: #e2e8f0;
    --success: #16a34a;
    --danger: #dc2626;
    --shadow: 0 4px 18px rgba(15,23,42,.05);
}

* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
}

body {
    font-family: 'Segoe UI', Arial, sans-serif;
    background: var(--body-bg);
    color: var(--text);
}

a {
    text-decoration: none;
}

/* SIDEBAR */

.sidebar {
    width: 255px;
    height: 100vh;
    position: fixed;
    left: 0;
    top: 0;
    background: var(--white);
    border-right: 1px solid var(--border);
    padding: 25px 18px;
    overflow-y: auto;
    z-index: 100;
}

.logo {
    font-size: 25px;
    font-weight: 800;
    color: var(--text);
    padding-left: 10px;
}

.logo span {
    color: var(--primary);
}

.sidebar-subtitle {
    color: var(--muted);
    font-size: 11px;
    letter-spacing: 1.8px;
    padding-left: 10px;
    margin: 7px 0 35px;
}

.menu-title {
    color: #94a3b8;
    font-size: 11px;
    font-weight: 700;
    margin: 22px 0 12px 10px;
    letter-spacing: 1.2px;
}

.sidebar a {
    display: flex;
    align-items: center;
    gap: 12px;
    color: #475569;
    padding: 12px 13px;
    margin-bottom: 5px;
    border-radius: 8px;
    font-size: 14px;
    transition: .2s;
}

.sidebar a:hover,
.sidebar a.active {
    background: var(--primary-light);
    color: var(--primary);
}

.sidebar a.active {
    font-weight: 700;
}

.nav-icon {
    width: 22px;
    text-align: center;
}

/* MAIN CONTENT */

.main-content {
    margin-left: 255px;
    padding: 30px 35px;
}

.topbar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    margin-bottom: 25px;
}

.topbar h1 {
    font-size: 25px;
    color: var(--text);
}

.topbar p {
    color: var(--muted);
    font-size: 13px;
    margin-top: 6px;
}

.header-actions {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
}

.back-btn,
.primary-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    padding: 11px 17px;
    border-radius: 8px;
    font-size: 13px;
    font-weight: 700;
    transition: .2s;
}

.back-btn {
    background: var(--white);
    color: var(--primary);
    border: 1px solid var(--border);
}

.back-btn:hover {
    background: var(--primary-light);
}

.primary-btn {
    background: var(--primary);
    color: white;
    border: 1px solid var(--primary);
}

.primary-btn:hover {
    background: var(--primary-dark);
}

/* STATISTICS */

.stats-grid {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 18px;
    margin-bottom: 25px;
}

.stat-card {
    background: var(--white);
    border: 1px solid var(--border);
    border-radius: 12px;
    padding: 23px;
    box-shadow: var(--shadow);
    border-left: 4px solid var(--primary);
}

.stat-card p {
    color: var(--muted);
    font-size: 13px;
    font-weight: 600;
    margin-bottom: 10px;
}

.stat-card h2 {
    color: var(--primary);
    font-size: 27px;
}

/* CARD */

.card {
    background: var(--white);
    border: 1px solid var(--border);
    border-radius: 12px;
    padding: 25px;
    margin-bottom: 25px;
    box-shadow: var(--shadow);
}

.card-heading {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    margin-bottom: 20px;
}

.card-heading h2 {
    font-size: 18px;
    color: var(--text);
}

.card-heading p {
    font-size: 12px;
    color: var(--muted);
    margin-top: 5px;
}

/* FILTER */

.filter-form {
    display: flex;
    align-items: flex-end;
    gap: 13px;
    flex-wrap: wrap;
    margin-bottom: 23px;
}

.filter-group {
    display: flex;
    flex-direction: column;
    gap: 7px;
}

.filter-group label {
    color: #475569;
    font-size: 12px;
    font-weight: 700;
}

.filter-form input {
    padding: 11px 13px;
    background: white;
    border: 1px solid #cbd5e1;
    border-radius: 8px;
    color: var(--text);
    font-size: 13px;
    outline: none;
}

.filter-form input:focus {
    border-color: var(--primary);
    box-shadow: 0 0 0 3px rgba(37,99,235,.10);
}

.filter-btn,
.clear-btn {
    padding: 11px 18px;
    border-radius: 8px;
    font-size: 13px;
    font-weight: 700;
    cursor: pointer;
}

.filter-btn {
    border: none;
    background: var(--primary);
    color: white;
}

.filter-btn:hover {
    background: var(--primary-dark);
}

.clear-btn {
    display: inline-block;
    background: #f1f5f9;
    color: #475569;
    border: 1px solid var(--border);
}

/* SUMMARY BAR */

.summary-bar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    flex-wrap: wrap;
    background: var(--primary-light);
    border: 1px solid #dbeafe;
    border-radius: 9px;
    padding: 15px 17px;
    margin-bottom: 20px;
}

.summary-bar p {
    font-size: 13px;
    color: #475569;
}

.summary-bar strong {
    color: var(--primary);
    font-size: 15px;
}

/* TABLE */

.table-wrap {
    width: 100%;
    overflow-x: auto;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 850px;
}

th,
td {
    padding: 14px 13px;
    text-align: left;
    border-bottom: 1px solid var(--border);
    vertical-align: top;
    font-size: 13px;
}

th {
    background: #f8fafc;
    color: #475569;
    font-weight: 700;
    white-space: nowrap;
}

td {
    color: #475569;
}

tbody tr:hover {
    background: #f8fafc;
}

.num {
    text-align: right;
    white-space: nowrap;
}

.purchase-id {
    color: var(--primary);
    font-weight: 700;
}

.supplier-name {
    color: var(--text);
    font-weight: 650;
}

.invoice-badge {
    display: inline-block;
    padding: 5px 9px;
    background: #f1f5f9;
    color: #475569;
    border-radius: 6px;
    font-size: 11px;
    font-weight: 700;
}

.cost-text {
    color: var(--primary);
    font-weight: 700;
    white-space: nowrap;
}

.muted {
    color: var(--muted);
    font-size: 12px;
    margin-top: 5px;
}

/* ITEMS DETAILS */

details {
    min-width: 100px;
}

details summary {
    display: inline-block;
    cursor: pointer;
    color: var(--primary);
    background: var(--primary-light);
    border: 1px solid #dbeafe;
    border-radius: 6px;
    padding: 7px 10px;
    font-size: 12px;
    font-weight: 700;
}

details summary:hover {
    background: #dbeafe;
}

.items-table {
    margin-top: 12px;
    min-width: 450px;
    background: #ffffff;
    border: 1px solid var(--border);
}

.items-table th,
.items-table td {
    padding: 9px 10px;
    font-size: 12px;
}

.items-table th {
    background: #eff6ff;
}

/* MESSAGES */

.message {
    padding: 14px 16px;
    margin-bottom: 20px;
    border-radius: 8px;
    font-size: 13px;
}

.success {
    background: #f0fdf4;
    border: 1px solid #bbf7d0;
    color: #15803d;
}

.error {
    background: #fef2f2;
    border: 1px solid #fecaca;
    color: #b91c1c;
}

/* EMPTY STATE */

.empty-row {
    text-align: center;
    padding: 35px;
    color: var(--muted);
}

/* RESPONSIVE */

@media(max-width: 1000px) {
    .main-content {
        padding: 25px 20px;
    }
}

@media(max-width: 750px) {

    .sidebar {
        width: 100%;
        height: auto;
        position: relative;
        padding: 18px;
    }

    .sidebar-subtitle {
        margin-bottom: 18px;
    }

    .sidebar a {
        display: inline-flex;
        margin-right: 3px;
    }

    .main-content {
        margin-left: 0;
        padding: 20px;
    }
}

@media(max-width: 560px) {

    .stats-grid {
        grid-template-columns: 1fr;
    }

    .topbar {
        align-items: flex-start;
        flex-direction: column;
    }

    .header-actions {
        width: 100%;
    }

    .header-actions a {
        flex: 1;
    }

    .filter-form {
        align-items: stretch;
        flex-direction: column;
    }

    .filter-group,
    .filter-form input {
        width: 100%;
    }

    .card {
        padding: 17px;
    }

    .card-heading {
        align-items: flex-start;
        flex-direction: column;
    }
}

</style>

</head>

<body>

<!-- SIDEBAR -->

<aside class="sidebar">

    <div class="logo">
        Mahar<span>Auto Point</span>
    </div>

    <div class="sidebar-subtitle">
        MANAGEMENT SYSTEM
    </div>

    <div class="menu-title">MAIN MENU</div>

    <a href="dashboard.php">
        <span class="nav-icon">▦</span> Dashboard
    </a>

    <a href="products.php">
        <span class="nav-icon">📦</span> Products
    </a>

    <a href="purchases.php" class="active">
        <span class="nav-icon">🛒</span> Purchases
    </a>

    <a href="categories.php">
        <span class="nav-icon">▤</span> Categories
    </a>

    <a href="dashboard.php#low-stock">
        <span class="nav-icon">📊</span> Inventory
    </a>

    <a href="shopkeepers.php">
        <span class="nav-icon">👤</span> Shopkeepers
    </a>

    <a href="sales.php">
        <span class="nav-icon">💰</span> Sales
    </a>

    <a href="reports.php">
        <span class="nav-icon">📈</span> Reports
    </a>

    <a href="activity_log.php">
        <span class="nav-icon">📋</span> Activity Log
    </a>

    <div class="menu-title">SYSTEM</div>

    <a href="settings.php">
        <span class="nav-icon">⚙</span> Settings
    </a>

    <a href="../auth/logout.php">
        <span class="nav-icon">↪</span> Logout
    </a>

</aside>

<!-- MAIN CONTENT -->

<main class="main-content">

    <div class="topbar">

        <div>
            <h1>Purchases Management</h1>
            <p>Track supplier purchases, invoices and stock purchases.</p>
        </div>

        <div class="header-actions">

            <a href="new_purchase.php" class="primary-btn">
                ＋ New Purchase
            </a>

            <a href="dashboard.php" class="back-btn">
                ← Dashboard
            </a>

        </div>

    </div>

    <!-- MESSAGES -->

    <?php if ($message): ?>

        <div class="message <?= e($messageType) ?>">
            <?= e($message) ?>
        </div>

    <?php endif; ?>

    <!-- STATISTICS -->

    <section class="stats-grid">

        <div class="stat-card">
            <p>Total Purchases</p>
            <h2><?= e($totalPurchases) ?></h2>
        </div>

        <div class="stat-card">
            <p>Total Purchase Cost</p>
            <h2><?= e(number_format($totalCost, 2)) ?></h2>
        </div>

    </section>

    <!-- PURCHASE HISTORY -->

    <section class="card">

        <div class="card-heading">

            <div>
                <h2>Purchase History</h2>
                <p>Filter purchases by date and view their details.</p>
            </div>

        </div>

        <!-- DATE FILTER -->

        <form method="GET" class="filter-form">

            <div class="filter-group">

                <label>From Date</label>

                <input
                    type="date"
                    name="from"
                    value="<?= e($from) ?>"
                >

            </div>

            <div class="filter-group">

                <label>To Date</label>

                <input
                    type="date"
                    name="to"
                    value="<?= e($to) ?>"
                >

            </div>

            <button type="submit" class="filter-btn">
                Apply Filter
            </button>

            <?php if ($from !== '' || $to !== ''): ?>

                <a href="purchases.php" class="clear-btn">
                    Clear Filter
                </a>

            <?php endif; ?>

        </form>

        <!-- SUMMARY -->

        <div class="summary-bar">

            <p>
                Purchases Found:
                <strong><?= e($totalPurchases) ?></strong>
            </p>

            <p>
                Total Cost:
                <strong><?= e(number_format($totalCost, 2)) ?></strong>
            </p>

        </div>

        <!-- PURCHASE TABLE -->

        <div class="table-wrap">

            <table>

                <thead>

                    <tr>
                        <th>#</th>
                        <th>Date</th>
                        <th>Supplier</th>
                        <th>Invoice</th>
                        <th class="num">Total Cost</th>
                        <th>Items</th>
                    </tr>

                </thead>

                <tbody>

                <?php if (count($purchases) > 0): ?>

                    <?php foreach ($purchases as $p): ?>

                        <?php
                        $its = $itemsByPurchase[(int)$p['id']] ?? [];
                        ?>

                        <tr>

                            <td class="purchase-id">
                                #<?= e($p['id']) ?>
                            </td>

                            <td>
                                <?= e(date(
                                    'd M Y, h:i A',
                                    strtotime($p['created_at'])
                                )) ?>

                                <?php if (!empty($p['by_name'])): ?>
                                    <div class="muted">
                                        By: <?= e($p['by_name']) ?>
                                    </div>
                                <?php endif; ?>
                            </td>

                            <td>

                                <div class="supplier-name">
                                    <?= e($p['supplier_name'] ?? '-') ?>
                                </div>

                                <?php if (!empty($p['notes'])): ?>

                                    <div class="muted">
                                        <?= e($p['notes']) ?>
                                    </div>

                                <?php endif; ?>

                            </td>

                            <td>

                                <span class="invoice-badge">
                                    <?= e($p['invoice_no'] ?? '-') ?>
                                </span>

                            </td>

                            <td class="num">

                                <span class="cost-text">
                                    <?= e(number_format(
                                        (float)$p['total_cost'],
                                        2
                                    )) ?>
                                </span>

                            </td>

                            <td>

                                <details>

                                    <summary>
                                        <?= e(count($its)) ?> Items
                                    </summary>

                                    <div class="table-wrap">

                                        <table class="items-table">

                                            <thead>
                                                <tr>
                                                    <th>Product</th>
                                                    <th class="num">Qty</th>
                                                    <th class="num">Unit Cost</th>
                                                    <th class="num">Subtotal</th>
                                                </tr>
                                            </thead>

                                            <tbody>

                                            <?php if (count($its) > 0): ?>

                                                <?php foreach ($its as $it): ?>

                                                    <tr>

                                                        <td>
                                                            <?= e($it['product_name']) ?>
                                                        </td>

                                                        <td class="num">
                                                            <?= e($it['quantity']) ?>
                                                        </td>

                                                        <td class="num">
                                                            <?= e(number_format(
                                                                (float)$it['unit_cost'],
                                                                2
                                                            )) ?>
                                                        </td>

                                                        <td class="num">
                                                            <?= e(number_format(
                                                                (float)$it['subtotal'],
                                                                2
                                                            )) ?>
                                                        </td>

                                                    </tr>

                                                <?php endforeach; ?>

                                            <?php else: ?>

                                                <tr>
                                                    <td colspan="4">
                                                        No items found.
                                                    </td>
                                                </tr>

                                            <?php endif; ?>

                                            </tbody>

                                        </table>

                                    </div>

                                </details>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php else: ?>

                    <tr>

                        <td colspan="6" class="empty-row">
                            <div style="font-size:30px; margin-bottom:10px;">
                                🛒
                            </div>

                            <strong>No Purchases Found</strong>

                            <p style="margin-top:7px;">
                                Abhi koi purchase available nahi hai.
                            </p>

                        </td>

                    </tr>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

    </section>

</main>

</body>
</html>
