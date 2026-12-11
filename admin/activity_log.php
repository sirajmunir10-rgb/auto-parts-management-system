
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

$labels = [
    'LOGIN' => 'Login',
    'LOGIN_FAILED' => 'Failed Login',
    'LOGIN_BLOCKED' => 'Blocked Login',
    'LOGOUT' => 'Logout',
    'SALE' => 'Sale',
    'SALE_RETURN' => 'Return',
    'PURCHASE' => 'Restock',
    'PRODUCT_ADDED' => 'Product Added',
    'PRODUCT_UPDATED' => 'Product Updated',
    'PRODUCT_DELETED' => 'Product Deleted',
    'SHOPKEEPER_ADDED' => 'Shopkeeper Added',
    'SHOPKEEPER_UPDATED' => 'Shopkeeper Updated',
    'SHOPKEEPER_TOGGLED' => 'Shopkeeper Status',
    'SHOPKEEPER_DELETED' => 'Shopkeeper Deleted',
    'PASSWORD_CHANGED' => 'Password Changed',
    'SETTINGS_UPDATED' => 'Settings Updated',
    'CUSTOMER_ADDED' => 'Customer Added',
    'CUSTOMER_UPDATED' => 'Customer Updated',
    'PAYMENT_RECEIVED' => 'Payment Received'
];

function badgeClass($action) {
    if (
        $action === 'LOGIN_FAILED' ||
        $action === 'LOGIN_BLOCKED' ||
        substr($action, -8) === '_DELETED'
    ) {
        return 'bad';
    }

    if (in_array($action, ['SALE', 'PURCHASE', 'LOGIN'], true)) {
        return 'good';
    }

    if (in_array($action, ['SALE_RETURN', 'PASSWORD_CHANGED'], true)) {
        return 'warn';
    }

    return 'neutral';
}

$from = trim($_GET['from'] ?? '');
$to = trim($_GET['to'] ?? '');
$actionFilter = trim($_GET['action'] ?? '');
$q = trim($_GET['q'] ?? '');

$where = ["1=1"];
$params = [];

if ($from !== '' && validDate($from)) {
    $where[] = "DATE(created_at) >= ?";
    $params[] = $from;
} else {
    $from = '';
}

if ($to !== '' && validDate($to)) {
    $where[] = "DATE(created_at) <= ?";
    $params[] = $to;
} else {
    $to = '';
}

if ($actionFilter !== '') {
    $where[] = "action = ?";
    $params[] = $actionFilter;
}

if ($q !== '') {
    $where[] = "(user_name LIKE ? OR details LIKE ?)";
    $params[] = '%' . $q . '%';
    $params[] = '%' . $q . '%';
}

$whereSql = implode(' AND ', $where);

$perPage = 50;
$page = max(1, (int)($_GET['page'] ?? 1));

$logs = [];
$actions = [];
$total = 0;
$totalPages = 1;
$failedToday = 0;
$error = '';

try {
    $count = $pdo->prepare("SELECT COUNT(*) FROM audit_logs WHERE $whereSql");
    $count->execute($params);
    $total = (int)$count->fetchColumn();

    $totalPages = max(1, (int)ceil($total / $perPage));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    $list = $pdo->prepare("
        SELECT id, user_name, user_role, action, details, ip_address, created_at
        FROM audit_logs
        WHERE $whereSql
        ORDER BY id DESC
        LIMIT ? OFFSET ?
    ");

    $i = 1;

    foreach ($params as $p) {
        $list->bindValue($i++, $p, PDO::PARAM_STR);
    }

    $list->bindValue($i++, $perPage, PDO::PARAM_INT);
    $list->bindValue($i, $offset, PDO::PARAM_INT);
    $list->execute();

    $logs = $list->fetchAll(PDO::FETCH_ASSOC);

    $actions = $pdo->query("
        SELECT DISTINCT action
        FROM audit_logs
        ORDER BY action ASC
    ")->fetchAll(PDO::FETCH_COLUMN);

    $failedToday = (int)$pdo->query("
        SELECT COUNT(*)
        FROM audit_logs
        WHERE action = 'LOGIN_FAILED'
        AND DATE(created_at) = CURDATE()
    ")->fetchColumn();

} catch (PDOException $ex) {
    error_log($ex->getMessage());
    $totalPages = 1;
    $error = "Activity log load nahi hua. Kya audit_logs wali SQL chala di thi?";
}

$filterQuery = http_build_query(array_filter([
    'from' => $from,
    'to' => $to,
    'action' => $actionFilter,
    'q' => $q
], function ($v) {
    return $v !== '';
}));

function pageUrl($filterQuery, $page) {
    return 'activity_log.php?' .
        ($filterQuery !== '' ? $filterQuery . '&' : '') .
        'page=' . $page;
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Activity Log | Auto Parts Management</title>

<style>
:root {
    --primary: #2563eb;
    --primary-dark: #1d4ed8;
    --primary-light: #eff6ff;
    --background: #f4f7fb;
    --white: #ffffff;
    --text: #172033;
    --muted: #718096;
    --border: #e5eaf2;
    --success: #15803d;
    --danger: #dc2626;
    --warning: #b45309;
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
    max-width: 1400px;
    margin: auto;
}

/* HEADER */

.header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    margin-bottom: 28px;
}

.header h1 {
    font-size: 27px;
    font-weight: 750;
    color: #172033;
}

.header p {
    color: var(--muted);
    font-size: 14px;
    margin-top: 6px;
}

.back-btn {
    background: var(--primary);
    color: white;
    text-decoration: none;
    padding: 11px 18px;
    border-radius: 9px;
    font-size: 14px;
    font-weight: 600;
    transition: .2s;
    white-space: nowrap;
}

.back-btn:hover {
    background: var(--primary-dark);
}

/* STATS */

.stats {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 20px;
    margin-bottom: 25px;
}

.stat {
    background: var(--white);
    border: 1px solid var(--border);
    border-radius: 13px;
    padding: 22px;
    box-shadow: 0 3px 12px rgba(15, 23, 42, .035);
    position: relative;
    overflow: hidden;
}

.stat::before {
    content: "";
    position: absolute;
    left: 0;
    top: 0;
    height: 100%;
    width: 4px;
    background: var(--primary);
}

.stat.danger::before {
    background: var(--danger);
}

.stat span {
    display: block;
    color: var(--muted);
    font-size: 13px;
    font-weight: 600;
}

.stat strong {
    display: block;
    font-size: 29px;
    color: var(--primary);
    margin-top: 10px;
}

.stat strong.alert {
    color: var(--danger);
}

/* CARD */

.card {
    background: var(--white);
    border: 1px solid var(--border);
    border-radius: 14px;
    padding: 24px;
    box-shadow: 0 3px 12px rgba(15, 23, 42, .035);
}

.card-heading {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 20px;
    gap: 10px;
}

.card-heading h2 {
    font-size: 18px;
    color: var(--text);
}

.card-heading span {
    font-size: 13px;
    color: var(--muted);
}

/* FILTERS */

.filter-form {
    display: flex;
    gap: 12px;
    flex-wrap: wrap;
    align-items: end;
    padding: 17px;
    background: #f8faff;
    border: 1px solid var(--border);
    border-radius: 11px;
    margin-bottom: 22px;
}

.filter-group {
    display: flex;
    flex-direction: column;
    gap: 7px;
}

.filter-group label {
    font-size: 12px;
    font-weight: 700;
    color: #475569;
}

.filter-form input,
.filter-form select {
    height: 41px;
    padding: 0 11px;
    border: 1px solid #dce3ee;
    border-radius: 8px;
    background: white;
    color: var(--text);
    outline: none;
    font-size: 13px;
    min-width: 145px;
}

.filter-form input[type="text"] {
    min-width: 220px;
}

.filter-form input:focus,
.filter-form select:focus {
    border-color: var(--primary);
    box-shadow: 0 0 0 3px rgba(37, 99, 235, .10);
}

.btn {
    height: 41px;
    padding: 0 17px;
    border-radius: 8px;
    border: none;
    text-decoration: none;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    font-size: 13px;
    font-weight: 650;
    transition: .2s;
    white-space: nowrap;
}

.btn-primary {
    background: var(--primary);
    color: white;
}

.btn-primary:hover {
    background: var(--primary-dark);
}

.btn-light {
    background: white;
    color: #475569;
    border: 1px solid var(--border);
}

.btn-light:hover {
    background: #f1f5f9;
}

/* TABLE */

.table-wrap {
    overflow-x: auto;
    border: 1px solid var(--border);
    border-radius: 10px;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 900px;
}

th {
    background: #f8faff;
    color: #475569;
    font-size: 12px;
    text-transform: uppercase;
    letter-spacing: .4px;
    padding: 15px;
    text-align: left;
    border-bottom: 1px solid var(--border);
}

td {
    padding: 15px;
    border-bottom: 1px solid #edf0f5;
    vertical-align: top;
    font-size: 13px;
}

tbody tr {
    transition: .15s;
}

tbody tr:hover {
    background: #f8faff;
}

tbody tr:last-child td {
    border-bottom: none;
}

.when {
    white-space: nowrap;
    color: #334155;
    font-weight: 600;
}

.muted {
    color: var(--muted);
    font-size: 12px;
    margin-top: 5px;
}

.details {
    max-width: 420px;
    min-width: 180px;
    word-break: break-word;
    color: #475569;
    line-height: 1.6;
}

.user-name {
    font-weight: 650;
    color: #1e293b;
}

/* BADGES */

.badge {
    padding: 6px 10px;
    border-radius: 20px;
    font-size: 11px;
    font-weight: 700;
    white-space: nowrap;
    display: inline-block;
}

.badge.good {
    background: #dcfce7;
    color: #15803d;
}

.badge.bad {
    background: #fee2e2;
    color: #b91c1c;
}

.badge.warn {
    background: #fef3c7;
    color: #92400e;
}

.badge.neutral {
    background: #dbeafe;
    color: #1d4ed8;
}

/* ERROR */

.error {
    background: #fef2f2;
    color: #b91c1c;
    border: 1px solid #fecaca;
    padding: 14px 17px;
    border-radius: 9px;
    margin-bottom: 20px;
    font-size: 14px;
}

/* EMPTY */

.empty {
    text-align: center;
    padding: 45px 20px;
    color: var(--muted);
}

.empty strong {
    display: block;
    font-size: 16px;
    color: #334155;
    margin-bottom: 7px;
}

/* PAGINATION */

.pager {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-top: 22px;
    gap: 12px;
    flex-wrap: wrap;
}

.pager-info {
    color: var(--muted);
    font-size: 13px;
}

.pager .links {
    display: flex;
    gap: 8px;
}

.btn.disabled {
    opacity: .4;
    pointer-events: none;
}

/* RESPONSIVE */

@media(max-width: 750px) {
    body {
        padding: 16px;
    }

    .header {
        align-items: flex-start;
        flex-direction: column;
    }

    .stats {
        grid-template-columns: 1fr;
    }

    .card {
        padding: 15px;
    }

    .filter-form {
        align-items: stretch;
        flex-direction: column;
    }

    .filter-group,
    .filter-form input,
    .filter-form select,
    .filter-form input[type="text"] {
        width: 100%;
    }

    .filter-form .btn {
        width: 100%;
    }

    .pager {
        align-items: flex-start;
        flex-direction: column;
    }
}
</style>
</head>

<body>

<div class="container">

    <div class="header">
        <div>
            <h1>Activity Log</h1>
            <p>Monitor system activities, user actions and security events.</p>
        </div>

        <a href="dashboard.php" class="back-btn">
            &#8592; Back to Dashboard
        </a>
    </div>

    <?php if ($error): ?>
        <div class="error"><?= e($error) ?></div>
    <?php endif; ?>

    <div class="stats">

        <div class="stat">
            <span>Records in Current Filter</span>
            <strong><?= e($total) ?></strong>
        </div>

        <div class="stat danger">
            <span>Failed Logins Today</span>
            <strong class="<?= $failedToday > 0 ? 'alert' : '' ?>">
                <?= e($failedToday) ?>
            </strong>
        </div>

    </div>

    <section class="card">

        <div class="card-heading">
            <h2>Activity Records</h2>
            <span>Latest activities first</span>
        </div>

        <form method="GET" class="filter-form">

            <div class="filter-group">
                <label>From Date</label>
                <input type="date" name="from" value="<?= e($from) ?>">
            </div>

            <div class="filter-group">
                <label>To Date</label>
                <input type="date" name="to" value="<?= e($to) ?>">
            </div>

            <div class="filter-group">
                <label>Activity Type</label>
                <select name="action">
                    <option value="">All Actions</option>

                    <?php foreach ($actions as $a): ?>
                        <option value="<?= e($a) ?>"
                            <?= $actionFilter === $a ? 'selected' : '' ?>>
                            <?= e($labels[$a] ?? $a) ?>
                        </option>
                    <?php endforeach; ?>

                </select>
            </div>

            <div class="filter-group">
                <label>Search</label>
                <input
                    type="text"
                    name="q"
                    value="<?= e($q) ?>"
                    placeholder="Search name or details..."
                >
            </div>

            <button type="submit" class="btn btn-primary">
                Search
            </button>

            <?php if ($filterQuery !== ''): ?>
                <a href="activity_log.php" class="btn btn-light">
                    Clear Filters
                </a>
            <?php endif; ?>

        </form>

        <div class="table-wrap">

            <table>

                <thead>
                    <tr>
                        <th>Date & Time</th>
                        <th>User</th>
                        <th>Activity</th>
                        <th>Details</th>
                        <th>IP Address</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (count($logs) > 0): ?>

                    <?php foreach ($logs as $log): ?>

                        <tr>

                            <td class="when">
                                <?= e(date('d M Y', strtotime($log['created_at']))) ?>

                                <div class="muted">
                                    <?= e(date('h:i:s A', strtotime($log['created_at']))) ?>
                                </div>
                            </td>

                            <td>
                                <div class="user-name">
                                    <?= e($log['user_name'] ?? '-') ?>
                                </div>

                                <?php if (!empty($log['user_role'])): ?>
                                    <div class="muted">
                                        <?= e(ucfirst($log['user_role'])) ?>
                                    </div>
                                <?php endif; ?>
                            </td>

                            <td>
                                <span class="badge <?= e(badgeClass($log['action'])) ?>">
                                    <?= e($labels[$log['action']] ?? $log['action']) ?>
                                </span>
                            </td>

                            <td class="details">
                                <?= e($log['details'] ?? '-') ?>
                            </td>

                            <td class="muted">
                                <?= e($log['ip_address'] ?? '-') ?>
                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php else: ?>

                    <tr>
                        <td colspan="5">
                            <div class="empty">
                                <strong>No Activity Found</strong>
                                No records match your current filters.
                            </div>
                        </td>
                    </tr>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

        <div class="pager">

            <div class="pager-info">
                Page <?= e($page) ?> of <?= e($totalPages) ?>
                &nbsp; | &nbsp;
                Total Records: <?= e($total) ?>
            </div>

            <div class="links">

                <a
                    class="btn btn-light <?= $page <= 1 ? 'disabled' : '' ?>"
                    href="<?= e(pageUrl($filterQuery, max(1, $page - 1))) ?>"
                >
                    &#8592; Previous
                </a>

                <a
                    class="btn btn-primary <?= $page >= $totalPages ? 'disabled' : '' ?>"
                    href="<?= e(pageUrl($filterQuery, min($totalPages, $page + 1))) ?>"
                >
                    Next &#8594;
                </a>

            </div>

        </div>

    </section>

</div>

</body>
</html>
