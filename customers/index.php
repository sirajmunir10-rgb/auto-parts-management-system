
<?php
session_start();

if (empty($_SESSION['user_id'])) {
    header("Location: ../auth/login.php");
    exit;
}

$role = $_SESSION['user_role'] ?? '';

if (!in_array($role, ['owner', 'shopkeeper'], true)) {
    http_response_code(403);
    exit("Access Denied!");
}

require_once __DIR__ . '/../config/database.php';

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

// Active user check
$stmt = $pdo->prepare("SELECT id, status FROM users WHERE id = ? LIMIT 1");
$stmt->execute([(int)$_SESSION['user_id']]);
$me = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$me || $me['status'] !== 'active') {
    session_unset();
    session_destroy();
    header("Location: ../auth/login.php?error=inactive");
    exit;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$backUrl = $role === 'owner'
    ? '../admin/dashboard.php'
    : '../shopkeeper/dashboard.php';

// Customer balance calculation
$balanceExpr = "(
    COALESCE((SELECT SUM(s.total_amount - s.paid_amount)
              FROM sales s WHERE s.customer_id = c.id), 0)
  - COALESCE((SELECT SUM(p.amount)
              FROM customer_payments p WHERE p.customer_id = c.id), 0)
  - COALESCE((SELECT SUM(r.account_adjust)
              FROM sale_returns r
              JOIN sales s2 ON s2.id = r.sale_id
              WHERE s2.customer_id = c.id), 0)
)";

$message = '';
$messageType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        exit("Invalid request!");
    }

    try {
        $name = trim($_POST['name'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        $address = trim($_POST['address'] ?? '');

        if ($name === '') {
            throw new Exception("Customer ka naam zaroori hai.");
        }

        if (mb_strlen($name) > 100 || mb_strlen($address) > 255) {
            throw new Exception("Naam ya address bohat lamba hai.");
        }

        if ($phone !== '' && !preg_match('/^[0-9+\-\s()]{5,30}$/', $phone)) {
            throw new Exception("Phone number mein sirf number, +, -, bracket aur space ho sakte hain.");
        }

        if ($phone !== '') {
            $check = $pdo->prepare("SELECT name FROM customers WHERE phone = ? LIMIT 1");
            $check->execute([$phone]);
            $existing = $check->fetch(PDO::FETCH_ASSOC);

            if ($existing) {
                throw new Exception(
                    "Ye phone number pehle se '" . $existing['name'] . "' ke naam par hai."
                );
            }
        }

        $insert = $pdo->prepare("
            INSERT INTO customers (name, phone, address)
            VALUES (?, ?, ?)
        ");

        $insert->execute([
            $name,
            $phone !== '' ? $phone : null,
            $address !== '' ? $address : null
        ]);

        log_activity(
            $pdo,
            'CUSTOMER_ADDED',
            $name . ($phone !== '' ? ' (' . $phone . ')' : '')
        );

        $message = "Customer add ho gaya!";
        $messageType = "success";

    } catch (PDOException $ex) {
        error_log($ex->getMessage());
        $message = "Database error occurred.";
        $messageType = "error";

    } catch (Exception $ex) {
        $message = $ex->getMessage();
        $messageType = "error";
    }
}

$search = trim($_GET['search'] ?? '');
$onlyDue = !empty($_GET['due']);

$customers = [];
$totals = [
    'total_due' => 0,
    'due_count' => 0,
    'cnt' => 0
];

try {

    $sql = "SELECT c.id, c.name, c.phone, c.address,
                   $balanceExpr AS balance
            FROM customers c";

    $params = [];

    if ($search !== '') {
        $sql .= " WHERE (c.name LIKE ? OR c.phone LIKE ?)";
        $like = '%' . $search . '%';
        $params[] = $like;
        $params[] = $like;
    }

    if ($onlyDue) {
        $sql .= " HAVING balance > 0.005";
    }

    $sql .= " ORDER BY balance DESC, c.name ASC LIMIT 300";

    $list = $pdo->prepare($sql);
    $list->execute($params);
    $customers = $list->fetchAll(PDO::FETCH_ASSOC);

    $totals = $pdo->query("
        SELECT COALESCE(SUM(GREATEST(b.balance, 0)), 0) AS total_due,
               COALESCE(SUM(b.balance > 0.005), 0) AS due_count,
               COUNT(*) AS cnt
        FROM (SELECT $balanceExpr AS balance FROM customers c) b
    ")->fetch(PDO::FETCH_ASSOC);

} catch (PDOException $ex) {
    error_log($ex->getMessage());

    if ($message === '') {
        $message = "Customers load nahi hue. Database tables check karein.";
        $messageType = "error";
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Customers | Auto Parts Management</title>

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
    --warning: #b45309;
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
    margin-bottom: 25px;
}

.header h1 {
    font-size: 27px;
    font-weight: 700;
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
    font-weight: 600;
    transition: .2s;
}

.back-btn:hover {
    background: var(--primary-light);
    border-color: var(--primary);
}

.stats {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 18px;
    margin-bottom: 25px;
}

.stat {
    background: var(--surface);
    border: 1px solid var(--border);
    border-radius: 13px;
    padding: 22px;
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
    border-radius: 10px;
    background: var(--primary-light);
    color: var(--primary);
    font-size: 19px;
}

.stat strong {
    display: block;
    font-size: 27px;
    margin-top: 13px;
    color: var(--text);
}

.stat strong.alert {
    color: var(--danger);
}

.card {
    background: var(--surface);
    border: 1px solid var(--border);
    border-radius: 13px;
    padding: 25px;
    margin-bottom: 24px;
    box-shadow: var(--shadow);
}

.card-heading {
    display: flex;
    align-items: center;
    gap: 10px;
    margin-bottom: 22px;
}

.card-heading h2 {
    font-size: 19px;
    color: var(--text);
}

.heading-icon {
    width: 36px;
    height: 36px;
    border-radius: 9px;
    background: var(--primary-light);
    color: var(--primary);
    display: grid;
    place-items: center;
    font-size: 18px;
}

.form-grid {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 18px;
}

.form-group label {
    display: block;
    color: #334155;
    font-size: 13px;
    font-weight: 600;
    margin-bottom: 8px;
}

.form-group input,
.search-form input[type="text"] {
    width: 100%;
    padding: 12px 13px;
    background: #fff;
    border: 1px solid #cbd5e1;
    border-radius: 8px;
    color: var(--text);
    font-size: 14px;
    outline: none;
    transition: .2s;
}

.form-group input:focus,
.search-form input[type="text"]:focus {
    border-color: var(--primary);
    box-shadow: 0 0 0 3px rgba(37, 99, 235, .10);
}

.primary-btn {
    background: var(--primary);
    color: white;
    border: none;
    padding: 12px 20px;
    border-radius: 8px;
    font-weight: 600;
    font-size: 14px;
    cursor: pointer;
    margin-top: 21px;
    transition: .2s;
}

.primary-btn:hover {
    background: var(--primary-dark);
    transform: translateY(-1px);
}

.search-form {
    display: flex;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
    margin-bottom: 20px;
}

.search-form input[type="text"] {
    flex: 1;
    min-width: 220px;
}

.due-filter {
    display: flex;
    align-items: center;
    gap: 7px;
    color: #475569;
    font-size: 13px;
    font-weight: 600;
    cursor: pointer;
    white-space: nowrap;
}

.due-filter input {
    width: 16px;
    height: 16px;
    accent-color: var(--primary);
}

.search-btn,
.clear-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    text-decoration: none;
    padding: 11px 17px;
    border-radius: 8px;
    font-weight: 600;
    font-size: 13px;
    cursor: pointer;
}

.search-btn {
    background: var(--primary);
    color: white;
    border: none;
}

.search-btn:hover {
    background: var(--primary-dark);
}

.clear-btn {
    background: #f1f5f9;
    color: #475569;
    border: 1px solid var(--border);
}

.table-wrap {
    overflow-x: auto;
    border: 1px solid var(--border);
    border-radius: 9px;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 750px;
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
    font-weight: 700;
}

tbody tr:hover {
    background: #f8fbff;
}

tbody tr:last-child td {
    border-bottom: none;
}

.num {
    text-align: right;
}

.due {
    color: var(--danger);
    font-weight: 700;
}

.clear {
    color: var(--success);
    font-weight: 700;
}

.advance {
    color: var(--warning);
    font-weight: 700;
}

.action-btn {
    display: inline-block;
    text-decoration: none;
    background: var(--primary-light);
    color: var(--primary);
    border: 1px solid #bfdbfe;
    padding: 8px 12px;
    border-radius: 7px;
    font-size: 12px;
    font-weight: 700;
    white-space: nowrap;
}

.action-btn:hover {
    background: var(--primary);
    color: white;
}

.message {
    padding: 14px 16px;
    margin-bottom: 20px;
    border-radius: 9px;
    font-size: 14px;
    font-weight: 600;
}

.success {
    background: #dcfce7;
    color: #166534;
    border: 1px solid #bbf7d0;
}

.error {
    background: #fee2e2;
    color: #991b1b;
    border: 1px solid #fecaca;
}

.empty {
    text-align: center;
    color: var(--muted);
    padding: 30px !important;
}

@media(max-width: 800px) {
    body {
        padding: 20px;
    }

    .form-grid {
        grid-template-columns: 1fr;
    }

    .stats {
        grid-template-columns: 1fr;
    }
}

@media(max-width: 560px) {
    body {
        padding: 13px;
    }

    .header {
        align-items: flex-start;
        flex-direction: column;
    }

    .header h1 {
        font-size: 23px;
    }

    .card {
        padding: 17px;
    }

    .search-form {
        align-items: stretch;
        flex-direction: column;
    }

    .search-form input[type="text"] {
        width: 100%;
    }

    .search-btn,
    .clear-btn {
        width: 100%;
    }
}
</style>
</head>

<body>
<div class="container">

    <div class="header">
        <div>
            <h1>Customers Management</h1>
            <p class="subtitle">Customers, account balances aur udhaar records manage karein.</p>
        </div>

        <a href="<?= e($backUrl) ?>" class="back-btn">
            ← Back to Dashboard
        </a>
    </div>

    <?php if ($message): ?>
        <div class="message <?= e($messageType) ?>">
            <?= e($message) ?>
        </div>
    <?php endif; ?>

    <div class="stats">

        <div class="stat">
            <div class="stat-top">
                <span>Total Customers</span>
                <div class="stat-icon">👥</div>
            </div>
            <strong><?= e($totals['cnt']) ?></strong>
        </div>

        <div class="stat">
            <div class="stat-top">
                <span>Udhaar Wale Customers</span>
                <div class="stat-icon">📋</div>
            </div>
            <strong><?= e($totals['due_count']) ?></strong>
        </div>

        <div class="stat">
            <div class="stat-top">
                <span>Total Remaining Udhaar</span>
                <div class="stat-icon">💰</div>
            </div>
            <strong class="<?= (float)$totals['total_due'] > 0 ? 'alert' : '' ?>">
                Rs. <?= e(number_format((float)$totals['total_due'], 2)) ?>
            </strong>
        </div>

    </div>

    <section class="card">

        <div class="card-heading">
            <div class="heading-icon">＋</div>
            <h2>Add New Customer</h2>
        </div>

        <form method="POST">

            <input type="hidden" name="csrf_token"
                   value="<?= e($_SESSION['csrf_token']) ?>">

            <div class="form-grid">

                <div class="form-group">
                    <label>Customer Name *</label>
                    <input type="text" name="name" maxlength="100"
                           placeholder="Enter customer name" required>
                </div>

                <div class="form-group">
                    <label>Phone Number (Optional)</label>
                    <input type="text" name="phone" maxlength="30"
                           placeholder="03XXXXXXXXX">
                </div>

                <div class="form-group">
                    <label>Address (Optional)</label>
                    <input type="text" name="address" maxlength="255"
                           placeholder="Enter customer address">
                </div>

            </div>

            <button type="submit" class="primary-btn">
                + Add Customer
            </button>

        </form>
    </section>

    <section class="card">

        <div class="card-heading">
            <div class="heading-icon">👥</div>
            <h2>All Customers</h2>
        </div>

        <form method="GET" class="search-form">

            <input type="text" name="search"
                   value="<?= e($search) ?>"
                   placeholder="Search by customer name or phone...">

            <label class="due-filter">
                <input type="checkbox" name="due" value="1"
                       <?= $onlyDue ? 'checked' : '' ?>>
                Only customers with due
            </label>

            <button type="submit" class="search-btn">Search</button>

            <?php if ($search !== '' || $onlyDue): ?>
                <a href="customers.php" class="clear-btn">Clear Filters</a>
            <?php endif; ?>

        </form>

        <div class="table-wrap">
            <table>

                <thead>
                    <tr>
                        <th>Customer Name</th>
                        <th>Phone</th>
                        <th>Address</th>
                        <th class="num">Remaining Balance</th>
                        <th>Action</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (count($customers) > 0): ?>

                    <?php foreach ($customers as $c): ?>
                        <?php $bal = round((float)$c['balance'], 2); ?>

                        <tr>
                            <td><strong><?= e($c['name']) ?></strong></td>

                            <td><?= e($c['phone'] ?? '-') ?></td>

                            <td><?= e($c['address'] ?? '-') ?></td>

                            <td class="num">
                                <?php if ($bal > 0.005): ?>
                                    <span class="due">
                                        Rs. <?= e(number_format($bal, 2)) ?>
                                    </span>

                                <?php elseif ($bal < -0.005): ?>
                                    <span class="advance">
                                        Advance Rs. <?= e(number_format(abs($bal), 2)) ?>
                                    </span>

                                <?php else: ?>
                                    <span class="clear">Rs. 0.00</span>
                                <?php endif; ?>
                            </td>

                            <td>
                                <a href="view.php?id=<?= e($c['id']) ?>"
                                   class="action-btn">
                                    View Khata →
                                </a>
                            </td>
                        </tr>

                    <?php endforeach; ?>

                <?php else: ?>

                    <tr>
                        <td colspan="5" class="empty">
                            Koi customer nahi mila.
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
