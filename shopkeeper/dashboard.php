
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

// Check shopkeeper status
$stmt = $pdo->prepare("
    SELECT id, name, username, status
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

// Shop name
$shopName = 'Maher Autos';

try {
    $row = $pdo->query("
        SELECT shop_name
        FROM shop_settings
        WHERE id = 1
        LIMIT 1
    ")->fetch(PDO::FETCH_ASSOC);

    if ($row && $row['shop_name'] !== '') {
        $shopName = $row['shop_name'];
    }
} catch (PDOException $ex) {
    error_log($ex->getMessage());
}

// Today's sales after returns
$todayBills = 0;
$todayTotal = 0;

try {
    $q = $pdo->prepare("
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

    $q->execute([(int)$user['id']]);
    $row = $q->fetch(PDO::FETCH_ASSOC);

    $todayBills = (int)$row['cnt'];
    $todayTotal = (float)$row['total'];

} catch (PDOException $ex) {
    error_log($ex->getMessage());
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Shopkeeper Dashboard | <?= e($shopName) ?></title>

<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">

<style>
:root {
    --primary: #2563eb;
    --primary-dark: #1d4ed8;
    --primary-light: #eff6ff;
    --background: #f5f7fb;
    --white: #ffffff;
    --text: #172033;
    --muted: #718096;
    --border: #e7edf5;
    --success: #16a36a;
    --shadow: 0 5px 25px rgba(15, 35, 70, .06);
}

* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
}

body {
    font-family: 'Inter', sans-serif;
    background: var(--background);
    color: var(--text);
    min-height: 100vh;
}

/* Layout */
.wrapper {
    display: flex;
    min-height: 100vh;
}

/* Sidebar */
.sidebar {
    width: 255px;
    background: var(--white);
    border-right: 1px solid var(--border);
    padding: 28px 18px;
    position: fixed;
    height: 100vh;
    left: 0;
    top: 0;
    display: flex;
    flex-direction: column;
    z-index: 100;
}

.brand {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 0 10px 30px;
    border-bottom: 1px solid var(--border);
}

.brand-icon {
    width: 43px;
    height: 43px;
    background: var(--primary);
    color: white;
    display: grid;
    place-items: center;
    border-radius: 13px;
    font-size: 21px;
    font-weight: 800;
}

.brand h2 {
    font-size: 17px;
    font-weight: 800;
    color: var(--text);
}

.brand small {
    display: block;
    font-size: 11px;
    color: var(--muted);
    margin-top: 4px;
}

.menu-title {
    color: #9aa6b7;
    font-size: 11px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 1px;
    padding: 28px 12px 12px;
}

.nav-link {
    display: flex;
    align-items: center;
    gap: 13px;
    padding: 13px 14px;
    border-radius: 10px;
    text-decoration: none;
    color: #64748b;
    font-size: 13px;
    font-weight: 600;
    margin-bottom: 7px;
    transition: .2s;
}

.nav-link:hover,
.nav-link.active {
    background: var(--primary-light);
    color: var(--primary);
}

.nav-icon {
    width: 22px;
    text-align: center;
    font-size: 17px;
}

.sidebar-bottom {
    margin-top: auto;
}

.logout-link {
    color: #dc4c4c;
    background: #fff5f5;
}

.logout-link:hover {
    background: #fee2e2;
    color: #dc2626;
}

/* Main */
.main {
    margin-left: 255px;
    width: calc(100% - 255px);
    padding: 30px 38px;
}

.topbar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 32px;
    gap: 15px;
}

.topbar h1 {
    font-size: 25px;
    font-weight: 800;
    letter-spacing: -.6px;
}

.topbar p {
    font-size: 13px;
    color: var(--muted);
    margin-top: 7px;
}

.profile {
    display: flex;
    align-items: center;
    gap: 11px;
    background: white;
    border: 1px solid var(--border);
    padding: 9px 15px;
    border-radius: 12px;
}

.avatar {
    width: 38px;
    height: 38px;
    background: #dbeafe;
    color: var(--primary);
    border-radius: 50%;
    display: grid;
    place-items: center;
    font-size: 16px;
    font-weight: 800;
}

.profile strong {
    display: block;
    font-size: 12px;
}

.profile small {
    display: block;
    font-size: 11px;
    color: var(--muted);
    margin-top: 4px;
}

/* Welcome */
.welcome {
    background: linear-gradient(120deg, #2563eb, #4f8df7);
    border-radius: 18px;
    padding: 30px 32px;
    color: white;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 20px;
    box-shadow: 0 12px 30px rgba(37, 99, 235, .15);
    margin-bottom: 28px;
    overflow: hidden;
}

.welcome h2 {
    font-size: 24px;
    margin-bottom: 10px;
}

.welcome p {
    color: #e1ecff;
    font-size: 13px;
    line-height: 1.7;
}

.welcome-tag {
    background: rgba(255,255,255,.17);
    border: 1px solid rgba(255,255,255,.25);
    padding: 12px 17px;
    border-radius: 12px;
    font-size: 12px;
    font-weight: 700;
    white-space: nowrap;
}

/* Section heading */
.section-heading {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin: 28px 0 17px;
}

.section-heading h3 {
    font-size: 17px;
    font-weight: 800;
}

.section-heading span {
    color: var(--muted);
    font-size: 12px;
}

/* Statistics */
.stats {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 20px;
}

.stat-card {
    background: white;
    border: 1px solid var(--border);
    border-radius: 15px;
    padding: 23px;
    box-shadow: var(--shadow);
    transition: .2s;
}

.stat-card:hover {
    transform: translateY(-3px);
    box-shadow: 0 10px 28px rgba(15,35,70,.09);
}

.stat-top {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 18px;
}

.stat-label {
    color: var(--muted);
    font-size: 13px;
    font-weight: 600;
}

.stat-icon {
    width: 43px;
    height: 43px;
    border-radius: 12px;
    display: grid;
    place-items: center;
    font-size: 20px;
}

.blue-icon {
    color: #2563eb;
    background: #eff6ff;
}

.green-icon {
    color: #059669;
    background: #ecfdf5;
}

.stat-card h2 {
    font-size: 27px;
    font-weight: 800;
    letter-spacing: -.5px;
}

.stat-card p {
    color: #9aa6b7;
    font-size: 11px;
    margin-top: 8px;
}

/* Quick actions */
.actions {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 17px;
    margin-top: 18px;
}

.action-card {
    display: flex;
    align-items: center;
    gap: 14px;
    background: white;
    border: 1px solid var(--border);
    border-radius: 14px;
    padding: 19px;
    text-decoration: none;
    color: var(--text);
    transition: .2s;
}

.action-card:hover {
    border-color: #93b4f8;
    transform: translateY(-3px);
    box-shadow: var(--shadow);
}

.action-icon {
    width: 43px;
    height: 43px;
    border-radius: 12px;
    background: var(--primary-light);
    color: var(--primary);
    display: grid;
    place-items: center;
    font-size: 19px;
    flex-shrink: 0;
}

.action-card strong {
    display: block;
    font-size: 13px;
}

.action-card small {
    display: block;
    color: var(--muted);
    font-size: 11px;
    margin-top: 5px;
}

.footer {
    text-align: center;
    color: #9aa6b7;
    font-size: 11px;
    margin-top: 45px;
    padding: 20px;
}

/* Responsive */
@media(max-width: 900px) {
    .sidebar {
        width: 220px;
    }

    .main {
        margin-left: 220px;
        width: calc(100% - 220px);
        padding: 25px 22px;
    }

    .actions {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}

@media(max-width: 650px) {
    .wrapper {
        display: block;
    }

    .sidebar {
        position: relative;
        width: 100%;
        height: auto;
        padding: 15px;
    }

    .brand {
        padding-bottom: 15px;
    }

    .menu-title {
        padding-top: 17px;
    }

    .sidebar nav {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 5px;
    }

    .nav-link {
        margin: 0;
        padding: 11px;
    }

    .sidebar-bottom {
        margin-top: 10px;
    }

    .main {
        margin-left: 0;
        width: 100%;
        padding: 22px 15px;
    }

    .topbar {
        align-items: flex-start;
    }

    .topbar h1 {
        font-size: 20px;
    }

    .profile {
        padding: 7px;
    }

    .profile div:last-child {
        display: none;
    }

    .welcome {
        padding: 23px 20px;
        align-items: flex-start;
        flex-direction: column;
    }

    .welcome h2 {
        font-size: 21px;
    }

    .stats {
        grid-template-columns: 1fr;
    }

    .actions {
        grid-template-columns: 1fr;
    }
}
</style>
</head>

<body>

<div class="wrapper">

    <!-- Sidebar -->
    <aside class="sidebar">

        <div class="brand">
            <div class="brand-icon">M</div>
            <div>
                <h2><?= e($shopName) ?></h2>
                <small>Shopkeeper Portal</small>
            </div>
        </div>

        <div class="menu-title">Main Menu</div>

        <nav>
            <a href="dashboard.php" class="nav-link active">
                <span class="nav-icon">▦</span>
                Dashboard
            </a>

            <a href="new_sale.php" class="nav-link">
                <span class="nav-icon">＋</span>
                New Sale
            </a>

            <a href="sales.php" class="nav-link">
                <span class="nav-icon">▤</span>
                My Sales
            </a>

            <a href="../customers/index.php" class="nav-link">
                <span class="nav-icon">♙</span>
                Customers
            </a>
        </nav>

        <div class="sidebar-bottom">
            <div class="menu-title">Account</div>

            <a href="../auth/change_password.php" class="nav-link">
                <span class="nav-icon">⚙</span>
                Change Password
            </a>

            <a href="../auth/logout.php" class="nav-link logout-link">
                <span class="nav-icon">↪</span>
                Logout
            </a>
        </div>

    </aside>

    <!-- Main Content -->
    <main class="main">

        <header class="topbar">
            <div>
                <h1>Dashboard</h1>
                <p>Welcome back! Here's your shop overview.</p>
            </div>

            <div class="profile">
                <div class="avatar">
                    <?= e(strtoupper(substr($user['name'], 0, 1))) ?>
                </div>

                <div>
                    <strong><?= e($user['name']) ?></strong>
                    <small>Shopkeeper</small>
                </div>
            </div>
        </header>

        <!-- Welcome Banner -->
        <section class="welcome">
            <div>
                <h2>Hello, <?= e($user['name']) ?>! 👋</h2>
                <p>
                    Welcome to <?= e($shopName) ?>.<br>
                    Manage your sales and customers from one place.
                </p>
            </div>

            <div class="welcome-tag">
                ● Account Active
            </div>
        </section>

        <!-- Statistics -->
        <div class="section-heading">
            <h3>Today's Overview</h3>
            <span>Sales summary</span>
        </div>

        <section class="stats">

            <div class="stat-card">
                <div class="stat-top">
                    <span class="stat-label">Today's Bills</span>
                    <div class="stat-icon blue-icon">▤</div>
                </div>

                <h2><?= e($todayBills) ?></h2>
                <p>Total bills created today</p>
            </div>

            <div class="stat-card">
                <div class="stat-top">
                    <span class="stat-label">Today's Net Sales</span>
                    <div class="stat-icon green-icon">₨</div>
                </div>

                <h2>Rs. <?= e(number_format($todayTotal, 2)) ?></h2>
                <p>After deducting recorded returns</p>
            </div>

        </section>

        <!-- Quick Actions -->
        <div class="section-heading">
            <h3>Quick Actions</h3>
            <span>Frequently used options</span>
        </div>

        <section class="actions">

            <a href="new_sale.php" class="action-card">
                <div class="action-icon">＋</div>
                <div>
                    <strong>New Sale</strong>
                    <small>Create a new customer bill</small>
                </div>
            </a>

            <a href="sales.php" class="action-card">
                <div class="action-icon">▤</div>
                <div>
                    <strong>My Sales</strong>
                    <small>View your sales history</small>
                </div>
            </a>

            <a href="../customers/index.php" class="action-card">
                <div class="action-icon">♙</div>
                <div>
                    <strong>Customers</strong>
                    <small>Manage customer records</small>
                </div>
            </a>

        </section>

        <footer class="footer">
            © <?= date('Y') ?> <?= e($shopName) ?>. All rights reserved.
        </footer>

    </main>

</div>

</body>
</html>
