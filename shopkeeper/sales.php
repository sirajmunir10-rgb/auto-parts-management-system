
<?php
session_start();

if (empty($_SESSION['user_id'])) {
    header("Location: ../auth/login.php");
    exit;
}

if (($_SESSION['user_role'] ?? '') !== 'shopkeeper') {
    http_response_code(403);
    exit("Access Denied!");
}

require_once __DIR__ . '/../config/database.php';

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

// Active shopkeeper verification
$stmt = $pdo->prepare("
    SELECT id, status
    FROM users
    WHERE id = ? AND role = 'shopkeeper'
    LIMIT 1
");
$stmt->execute([(int)$_SESSION['user_id']]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$user || $user['status'] !== 'active') {
    session_unset();
    session_destroy();
    header("Location: ../auth/login.php?error=inactive");
    exit;
}

$myId = (int)$user['id'];

function validDate($value) {
    if (!is_string($value) || $value === '') {
        return false;
    }

    $d = DateTime::createFromFormat('Y-m-d', $value);

    return $d && $d->format('Y-m-d') === $value;
}

$from = trim($_GET['from'] ?? '');
$to = trim($_GET['to'] ?? '');

$where = "shopkeeper_id = ?";
$params = [$myId];

if ($from !== '' && validDate($from)) {
    $where .= " AND DATE(created_at) >= ?";
    $params[] = $from;
} else {
    $from = '';
}

if ($to !== '' && validDate($to)) {
    $where .= " AND DATE(created_at) <= ?";
    $params[] = $to;
} else {
    $to = '';
}

$sales = [];
$summary = ['cnt' => 0, 'total' => 0];
$today = ['cnt' => 0, 'total' => 0];
$errorMessage = '';

try {

    // Sales list with refund information
    $list = $pdo->prepare("
        SELECT
            id,
            customer_name,
            total_amount,
            created_at,
            (
                SELECT COALESCE(SUM(r.total_refund), 0)
                FROM sale_returns r
                WHERE r.sale_id = sales.id
            ) AS refunded
        FROM sales
        WHERE $where
        ORDER BY id DESC
        LIMIT 200
    ");

    $list->execute($params);
    $sales = $list->fetchAll(PDO::FETCH_ASSOC);

    // Filtered sales summary after refunds
    $sum = $pdo->prepare("
        SELECT
            COUNT(*) AS cnt,
            COALESCE(
                SUM(
                    total_amount - (
                        SELECT COALESCE(SUM(r.total_refund), 0)
                        FROM sale_returns r
                        WHERE r.sale_id = sales.id
                    )
                ),
                0
            ) AS total
        FROM sales
        WHERE $where
    ");

    $sum->execute($params);
    $summary = $sum->fetch(PDO::FETCH_ASSOC);

    // Today's sales after refunds
    $todayStmt = $pdo->prepare("
        SELECT
            COUNT(*) AS cnt,
            COALESCE(
                SUM(
                    total_amount - (
                        SELECT COALESCE(SUM(r.total_refund), 0)
                        FROM sale_returns r
                        WHERE r.sale_id = sales.id
                    )
                ),
                0
            ) AS total
        FROM sales
        WHERE shopkeeper_id = ?
        AND DATE(created_at) = CURDATE()
    ");

    $todayStmt->execute([$myId]);
    $today = $todayStmt->fetch(PDO::FETCH_ASSOC);

} catch (PDOException $ex) {
    error_log($ex->getMessage());
    $errorMessage = 'Sales data load nahi ho saka. Please dobara try karein.';
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>My Sales | Auto Parts Management</title>

<style>
:root {
    --primary: #2563eb;
    --primary-dark: #1d4ed8;
    --primary-light: #eff6ff;
    --bg: #f4f7fc;
    --white: #ffffff;
    --text: #172033;
    --muted: #64748b;
    --border: #e2e8f0;
    --success: #15803d;
    --danger: #dc2626;
    --shadow: 0 4px 18px rgba(15, 23, 42, 0.05);
}

* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
}

body {
    font-family: 'Segoe UI', Arial, sans-serif;
    background: var(--bg);
    color: var(--text);
    min-height: 100vh;
    padding: 30px;
}

.container {
    max-width: 1150px;
    margin: 0 auto;
}

/* Header */

.header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    margin-bottom: 28px;
}

.header-left {
    display: flex;
    align-items: center;
    gap: 14px;
}

.header-icon {
    width: 52px;
    height: 52px;
    background: var(--primary-light);
    color: var(--primary);
    border-radius: 14px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 25px;
}

.header h1 {
    font-size: 27px;
    font-weight: 750;
    color: var(--text);
}

.header p {
    color: var(--muted);
    font-size: 13px;
    margin-top: 4px;
}

.back-btn {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 11px 17px;
    border-radius: 9px;
    background: var(--white);
    border: 1px solid var(--border);
    color: var(--text);
    text-decoration: none;
    font-size: 14px;
    font-weight: 600;
    transition: 0.2s;
}

.back-btn:hover {
    background: var(--primary-light);
    color: var(--primary);
    border-color: #bfdbfe;
}

/* Statistics */

.stats {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 20px;
    margin-bottom: 25px;
}

.stat-card {
    background: var(--white);
    border: 1px solid var(--border);
    border-radius: 14px;
    padding: 23px;
    box-shadow: var(--shadow);
    display: flex;
    align-items: center;
    gap: 17px;
}

.stat-icon {
    width: 52px;
    height: 52px;
    border-radius: 12px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 23px;
    flex-shrink: 0;
}

.icon-blue {
    background: #eff6ff;
    color: #2563eb;
}

.icon-green {
    background: #f0fdf4;
    color: #15803d;
}

.stat-info span {
    color: var(--muted);
    font-size: 13px;
    font-weight: 500;
}

.stat-info strong {
    display: block;
    font-size: 24px;
    font-weight: 750;
    color: var(--text);
    margin-top: 5px;
}

/* Main Card */

.card {
    background: var(--white);
    border: 1px solid var(--border);
    border-radius: 14px;
    padding: 25px;
    box-shadow: var(--shadow);
}

.card-heading {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    margin-bottom: 22px;
}

.card-heading h2 {
    font-size: 19px;
    font-weight: 700;
}

.card-heading p {
    font-size: 13px;
    color: var(--muted);
    margin-top: 5px;
}

/* Filter */

.filter-box {
    background: #f8fafc;
    border: 1px solid var(--border);
    padding: 17px;
    border-radius: 11px;
    margin-bottom: 22px;
}

.filter-form {
    display: flex;
    gap: 13px;
    flex-wrap: wrap;
    align-items: end;
}

.form-group {
    display: flex;
    flex-direction: column;
    gap: 7px;
}

.form-group label {
    color: #475569;
    font-size: 12px;
    font-weight: 650;
}

.form-group input {
    min-width: 175px;
    padding: 10px 12px;
    background: var(--white);
    border: 1px solid #cbd5e1;
    border-radius: 8px;
    color: var(--text);
    font-family: inherit;
    font-size: 13px;
    outline: none;
}

.form-group input:focus {
    border-color: var(--primary);
    box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.10);
}

.btn {
    display: inline-flex;
    justify-content: center;
    align-items: center;
    gap: 7px;
    padding: 10px 17px;
    border-radius: 8px;
    border: none;
    cursor: pointer;
    text-decoration: none;
    font-size: 13px;
    font-weight: 650;
    transition: 0.2s;
    font-family: inherit;
}

.btn-primary {
    background: var(--primary);
    color: white;
}

.btn-primary:hover {
    background: var(--primary-dark);
}

.btn-light {
    background: var(--white);
    color: #475569;
    border: 1px solid var(--border);
}

.btn-light:hover {
    background: #f1f5f9;
}

/* Summary */

.summary-line {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 10px;
    margin-bottom: 17px;
}

.summary-text {
    color: var(--muted);
    font-size: 13px;
}

.summary-text strong {
    color: var(--primary);
    font-size: 16px;
    margin-left: 5px;
}

/* Table */

.table-wrap {
    width: 100%;
    overflow-x: auto;
    border: 1px solid var(--border);
    border-radius: 10px;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 650px;
}

thead {
    background: #f8fafc;
}

th {
    padding: 15px;
    text-align: left;
    color: #475569;
    font-size: 12px;
    font-weight: 700;
    white-space: nowrap;
    border-bottom: 1px solid var(--border);
}

td {
    padding: 15px;
    font-size: 13px;
    color: #334155;
    border-bottom: 1px solid #edf0f5;
}

tbody tr:last-child td {
    border-bottom: none;
}

tbody tr:hover {
    background: #f8fbff;
}

.bill-number {
    color: var(--primary);
    font-weight: 700;
}

.amount {
    font-weight: 700;
    color: var(--text);
}

.refund-note {
    color: var(--danger);
    font-size: 11px;
    margin-top: 5px;
    font-weight: 600;
}

.customer-name {
    font-weight: 600;
    color: #334155;
}

.view-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
    padding: 7px 12px;
    border-radius: 7px;
    background: var(--primary-light);
    color: var(--primary);
    text-decoration: none;
    font-size: 12px;
    font-weight: 700;
    border: 1px solid #dbeafe;
    transition: 0.2s;
}

.view-btn:hover {
    background: var(--primary);
    color: white;
}

.empty-state {
    text-align: center;
    padding: 35px 15px !important;
    color: var(--muted);
}

.empty-icon {
    font-size: 30px;
    display: block;
    margin-bottom: 10px;
}

.error-message {
    padding: 13px 16px;
    margin-bottom: 20px;
    background: #fef2f2;
    border: 1px solid #fecaca;
    color: #b91c1c;
    border-radius: 9px;
    font-size: 13px;
}

/* Responsive */

@media(max-width: 700px) {
    body {
        padding: 18px;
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
        gap: 13px;
    }

    .stat-card {
        padding: 18px;
    }

    .card {
        padding: 17px;
    }

    .filter-form {
        align-items: stretch;
        flex-direction: column;
    }

    .form-group input {
        width: 100%;
    }

    .filter-form .btn {
        width: 100%;
    }

    .summary-line {
        align-items: flex-start;
        flex-direction: column;
    }
}

@media(max-width: 400px) {
    body {
        padding: 12px;
    }

    .header-icon {
        width: 44px;
        height: 44px;
    }

    .stat-info strong {
        font-size: 21px;
    }
}
</style>
</head>

<body>

<div class="container">

    <!-- Header -->
    <header class="header">

        <div class="header-left">
            <div class="header-icon">📊</div>

            <div>
                <h1>My Sales</h1>
                <p>Manage and view your sales records</p>
            </div>
        </div>

        <a href="dashboard.php" class="back-btn">
            ← Back to Dashboard
        </a>

    </header>

    <!-- Error -->
    <?php if ($errorMessage !== ''): ?>
        <div class="error-message">
            <?= e($errorMessage) ?>
        </div>
    <?php endif; ?>

    <!-- Statistics -->
    <section class="stats">

        <div class="stat-card">

            <div class="stat-icon icon-blue">🧾</div>

            <div class="stat-info">
                <span>Today's Bills</span>
                <strong><?= e($today['cnt'] ?? 0) ?></strong>
            </div>

        </div>

        <div class="stat-card">

            <div class="stat-icon icon-green">💰</div>

            <div class="stat-info">
                <span>Today's Net Sales</span>
                <strong>
                    Rs. <?= e(number_format((float)($today['total'] ?? 0), 2)) ?>
                </strong>
            </div>

        </div>

    </section>

    <!-- Sales Section -->
    <section class="card">

        <div class="card-heading">
            <div>
                <h2>Sales History</h2>
                <p>View your sales and customer receipts</p>
            </div>
        </div>

        <!-- Date Filter -->
        <div class="filter-box">

            <form method="GET" class="filter-form">

                <div class="form-group">
                    <label for="from">From Date</label>
                    <input
                        type="date"
                        id="from"
                        name="from"
                        value="<?= e($from) ?>"
                    >
                </div>

                <div class="form-group">
                    <label for="to">To Date</label>
                    <input
                        type="date"
                        id="to"
                        name="to"
                        value="<?= e($to) ?>"
                    >
                </div>

                <button type="submit" class="btn btn-primary">
                    🔍 Apply Filter
                </button>

                <?php if ($from !== '' || $to !== ''): ?>
                    <a href="sales.php" class="btn btn-light">
                        ✕ Clear Filter
                    </a>
                <?php endif; ?>

            </form>

        </div>

        <!-- Filtered Summary -->
        <div class="summary-line">

            <div class="summary-text">
                Total Bills:
                <strong><?= e($summary['cnt'] ?? 0) ?></strong>
            </div>

            <div class="summary-text">
                Net Sales (After Returns):
                <strong>
                    Rs. <?= e(number_format((float)($summary['total'] ?? 0), 2)) ?>
                </strong>
            </div>

        </div>

        <!-- Sales Table -->
        <div class="table-wrap">

            <table>

                <thead>
                    <tr>
                        <th>Bill #</th>
                        <th>Date & Time</th>
                        <th>Customer</th>
                        <th>Bill Amount</th>
                        <th>Receipt</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (!empty($sales)): ?>

                    <?php foreach ($sales as $s): ?>

                        <tr>

                            <td>
                                <span class="bill-number">
                                    #<?= e($s['id']) ?>
                                </span>
                            </td>

                            <td>
                                <?= e(date(
                                    'd M Y, h:i A',
                                    strtotime($s['created_at'])
                                )) ?>
                            </td>

                            <td>
                                <span class="customer-name">
                                    <?= e(
                                        !empty($s['customer_name'])
                                        ? $s['customer_name']
                                        : 'Walk-in Customer'
                                    ) ?>
                                </span>
                            </td>

                            <td>

                                <span class="amount">
                                    Rs. <?= e(number_format(
                                        (float)$s['total_amount'],
                                        2
                                    )) ?>
                                </span>

                                <?php if ((float)$s['refunded'] > 0): ?>

                                    <div class="refund-note">
                                        Return: Rs.
                                        <?= e(number_format(
                                            (float)$s['refunded'],
                                            2
                                        )) ?>
                                    </div>

                                <?php endif; ?>

                            </td>

                            <td>
                                <a
                                    href="receipt.php?id=<?= e($s['id']) ?>"
                                    class="view-btn"
                                >
                                    👁 View Receipt
                                </a>
                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php else: ?>

                    <tr>
                        <td colspan="5" class="empty-state">
                            <span class="empty-icon">📭</span>
                            <strong>No Sales Found</strong>
                            <p style="margin-top:6px;">
                                Is date range mein koi sale available nahi hai.
                            </p>
                        </td>
                    </tr>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

        <p style="font-size:12px;color:#94a3b8;margin-top:14px;">
            Showing maximum 200 recent sales records.
        </p>

    </section>

</div>

</body>
</html>
