
<?php
session_start();

// Authentication Protection
if (empty($_SESSION['user_id'])) {
    header("Location: ../auth/login.php");
    exit;
}

// Owner Role Protection
if (($_SESSION['user_role'] ?? '') !== 'owner') {
    http_response_code(403);
    exit("Access Denied!");
}

require_once __DIR__ . '/../config/database.php';

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

$name = $_SESSION['user_name'] ?? 'Owner';

$todaySales = 0;
$todayBills = 0;
$totalProducts = 0;
$lowStockCount = 0;
$lowStockItems = [];

try {
    $todayRow = $pdo->query("
        SELECT COUNT(*) AS cnt, COALESCE(SUM(total_amount), 0) AS total
        FROM sales
        WHERE DATE(created_at) = CURDATE()
    ")->fetch(PDO::FETCH_ASSOC);

    $todayRefund = (float) $pdo->query("
        SELECT COALESCE(SUM(total_refund), 0)
        FROM sale_returns
        WHERE DATE(created_at) = CURDATE()
    ")->fetchColumn();

    $todayBills = (int)$todayRow['cnt'];
    $todaySales = (float)$todayRow['total'] - $todayRefund;

} catch (PDOException $e) {
    error_log($e->getMessage());
}

try {
    $totalProducts = (int) $pdo->query("
        SELECT COUNT(*) FROM products
    ")->fetchColumn();

    $lowStockCount = (int) $pdo->query("
        SELECT COUNT(*) FROM products
        WHERE quantity <= low_stock_alert
    ")->fetchColumn();

    $lowStockItems = $pdo->query("
        SELECT id, product_name, part_number, quantity, low_stock_alert
        FROM products
        WHERE quantity <= low_stock_alert
        ORDER BY quantity ASC, product_name ASC
        LIMIT 10
    ")->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {
    error_log($e->getMessage());
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Owner Dashboard | Maher Auto Point</title>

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
            --shadow: 0 4px 18px rgba(15, 23, 42, 0.05);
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
            min-height: 100vh;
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
            margin-bottom: 7px;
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
            margin-bottom: 35px;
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
            font-weight: 500;
            transition: 0.2s;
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
            font-size: 17px;
        }

        /* MAIN CONTENT */

        .main-content {
            margin-left: 255px;
            padding: 30px 35px;
        }

        /* TOPBAR */

        .topbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            margin-bottom: 28px;
        }

        .topbar h2 {
            font-size: 24px;
            font-weight: 750;
            color: var(--text);
        }

        .admin-info {
            display: flex;
            align-items: center;
            gap: 10px;
            color: #334155;
            background: var(--white);
            border: 1px solid var(--border);
            padding: 10px 16px;
            border-radius: 9px;
            box-shadow: var(--shadow);
            font-size: 14px;
        }

        .user-avatar {
            width: 34px;
            height: 34px;
            display: flex;
            justify-content: center;
            align-items: center;
            background: var(--primary-light);
            color: var(--primary);
            border-radius: 50%;
            font-weight: 800;
        }

        /* WELCOME */

        .welcome-box {
            background: linear-gradient(115deg, #2563eb, #1e40af);
            padding: 30px;
            border-radius: 14px;
            margin-bottom: 30px;
            color: white;
            box-shadow: 0 8px 22px rgba(37, 99, 235, 0.16);
        }

        .welcome-box h1 {
            font-size: 27px;
            margin-bottom: 9px;
        }

        .welcome-box p {
            color: #dbeafe;
            font-size: 14px;
        }

        /* SECTION TITLE */

        .section-title {
            color: var(--text);
            font-size: 19px;
            font-weight: 750;
            margin-bottom: 17px;
        }

        /* STATISTICS */

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 18px;
            margin-bottom: 32px;
        }

        .stat-card {
            background: var(--white);
            border: 1px solid var(--border);
            padding: 22px;
            border-radius: 12px;
            box-shadow: var(--shadow);
            transition: 0.2s;
            position: relative;
            overflow: hidden;
        }

        .stat-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 8px 22px rgba(15, 23, 42, 0.08);
        }

        .stat-card::before {
            content: "";
            position: absolute;
            left: 0;
            top: 0;
            width: 4px;
            height: 100%;
            background: var(--primary);
        }

        .stat-card p {
            color: var(--muted);
            font-size: 13px;
            font-weight: 600;
            margin-bottom: 13px;
        }

        .stat-card h2 {
            color: var(--primary);
            font-size: 27px;
            font-weight: 800;
            overflow-wrap: anywhere;
        }

        .stat-card.warning::before {
            background: var(--danger);
        }

        .stat-card.warning h2 {
            color: var(--danger);
        }

        .stat-icon {
            float: right;
            font-size: 23px;
            background: var(--primary-light);
            padding: 8px;
            border-radius: 9px;
        }

        /* PANELS */

        .panel {
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 23px;
            margin-bottom: 32px;
            box-shadow: var(--shadow);
        }

        .table-wrap {
            width: 100%;
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 560px;
        }

        th,
        td {
            padding: 14px 13px;
            text-align: left;
            border-bottom: 1px solid var(--border);
            font-size: 13px;
        }

        th {
            background: #f8fafc;
            color: #475569;
            font-weight: 700;
        }

        td {
            color: #475569;
        }

        tbody tr:hover {
            background: #f8fafc;
        }

        .badge-low {
            display: inline-block;
            background: #fee2e2;
            color: #b91c1c;
            padding: 5px 10px;
            border-radius: 6px;
            font-size: 12px;
            font-weight: 700;
        }

        .small-btn {
            display: inline-block;
            color: var(--primary);
            background: var(--primary-light);
            border: 1px solid #bfdbfe;
            padding: 7px 11px;
            border-radius: 6px;
            font-size: 12px;
            font-weight: 700;
            transition: 0.2s;
        }

        .small-btn:hover {
            background: var(--primary);
            color: white;
        }

        .empty-note {
            color: var(--success);
            background: #f0fdf4;
            padding: 15px;
            border-radius: 8px;
        }

        /* QUICK ACTIONS */

        .actions-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 18px;
        }

        .action-card {
            background: var(--white);
            border: 1px solid var(--border);
            padding: 22px;
            border-radius: 12px;
            box-shadow: var(--shadow);
            transition: 0.2s;
        }

        .action-card:hover {
            transform: translateY(-3px);
            border-color: #bfdbfe;
        }

        .action-card h3 {
            color: var(--text);
            font-size: 17px;
            margin-bottom: 9px;
        }

        .action-card p {
            color: var(--muted);
            font-size: 13px;
            margin-bottom: 18px;
        }

        .action-card a {
            display: inline-block;
            color: white;
            background: var(--primary);
            padding: 9px 14px;
            border-radius: 7px;
            font-size: 12px;
            font-weight: 700;
            transition: 0.2s;
        }

        .action-card a:hover {
            background: var(--primary-dark);
        }

        /* RESPONSIVE */

        @media (max-width: 1100px) {
            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
            }

            .actions-grid {
                grid-template-columns: repeat(2, 1fr);
            }
        }

        @media (max-width: 750px) {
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

            .menu-title {
                margin-top: 15px;
            }

            .main-content {
                margin-left: 0;
                padding: 20px;
            }

            .topbar {
                align-items: flex-start;
                flex-direction: column;
            }
        }

        @media (max-width: 520px) {
            .stats-grid,
            .actions-grid {
                grid-template-columns: 1fr;
            }

            .welcome-box {
                padding: 22px;
            }

            .welcome-box h1 {
                font-size: 22px;
            }

            .topbar h2 {
                font-size: 21px;
            }

            .panel {
                padding: 15px;
            }
        }
    </style>
</head>

<body>

<!-- SIDEBAR -->

<aside class="sidebar">

    <div class="logo">
        Mahar<span> Auto Point</span>
    </div>

    <div class="sidebar-subtitle">
        MANAGEMENT SYSTEM
    </div>

    <div class="menu-title">MAIN MENU</div>

    <a href="dashboard.php" class="active">
        <span class="nav-icon">▦</span> Dashboard
    </a>

    <a href="products.php">
        <span class="nav-icon">📦</span> Products
    </a>

    <a href="purchases.php">
        <span class="nav-icon">🛒</span> Purchases
    </a>

    <a href="categories.php">
        <span class="nav-icon">▤</span> Categories
    </a>

    <a href="../customers/index.php">
        <span class="nav-icon">👥</span> Customers
    </a>

    <a href="#low-stock">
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

    <a href="../auth/change_password.php">
        <span class="nav-icon">🔒</span> Change Password
    </a>

    <a href="../auth/logout.php">
        <span class="nav-icon">↪</span> Logout
    </a>

</aside>

<!-- MAIN CONTENT -->

<main class="main-content">

    <div class="topbar">

        <h2>Owner Dashboard</h2>

        <div class="admin-info">
            <div class="user-avatar">
                <?= e(strtoupper(substr($name, 0, 1))) ?>
            </div>

            <span>Welcome, <?= e($name) ?></span>
        </div>

    </div>

    <!-- WELCOME -->

    <section class="welcome-box">

        <h1>Welcome Back, <?= e($name) ?>!</h1>

        <p>
            Manage your auto parts business from one
            powerful dashboard.
        </p>

    </section>

    <!-- BUSINESS OVERVIEW -->

    <h2 class="section-title">
        Business Overview
    </h2>

    <section class="stats-grid">

        <div class="stat-card">
            <span class="stat-icon">💰</span>
            <p>Today's Sales</p>
            <h2><?= e(number_format($todaySales, 2)) ?></h2>
        </div>

        <div class="stat-card">
            <span class="stat-icon">🧾</span>
            <p>Today's Bills</p>
            <h2><?= e($todayBills) ?></h2>
        </div>

        <div class="stat-card">
            <span class="stat-icon">📦</span>
            <p>Total Products</p>
            <h2><?= e($totalProducts) ?></h2>
        </div>

        <div class="stat-card <?= $lowStockCount > 0 ? 'warning' : '' ?>">
            <span class="stat-icon">⚠️</span>
            <p>Low Stock Products</p>
            <h2><?= e($lowStockCount) ?></h2>
        </div>

    </section>

    <!-- LOW STOCK -->

    <h2 class="section-title" id="low-stock">
        Low Stock Alert
    </h2>

    <section class="panel">

        <?php if (count($lowStockItems) > 0): ?>

            <div class="table-wrap">

                <table>
                    <thead>
                        <tr>
                            <th>Product</th>
                            <th>Part No.</th>
                            <th>In Stock</th>
                            <th>Alert Level</th>
                            <th>Action</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php foreach ($lowStockItems as $item): ?>

                        <tr>
                            <td><?= e($item['product_name']) ?></td>

                            <td>
                                <?= e($item['part_number'] ?? '-') ?>
                            </td>

                            <td>
                                <span class="badge-low">
                                    <?= e($item['quantity']) ?>
                                </span>
                            </td>

                            <td>
                                <?= e($item['low_stock_alert']) ?>
                            </td>

                            <td>
                                <a
                                    href="edit_product.php?id=<?= e($item['id']) ?>"
                                    class="small-btn"
                                >
                                    Update Stock
                                </a>
                            </td>
                        </tr>

                    <?php endforeach; ?>

                    </tbody>
                </table>

            </div>

            <?php if ($lowStockCount > count($lowStockItems)): ?>

                <p style="margin-top:15px; color:#64748b; font-size:13px;">
                    Sirf pehle <?= e(count($lowStockItems)) ?> products
                    dikhaye gaye hain. Baqi products.php mein dekhein.
                </p>

            <?php endif; ?>

        <?php else: ?>

            <p class="empty-note">
                Sab products ka stock theek hai. Koi low stock nahi.
            </p>

        <?php endif; ?>

    </section>

    <!-- QUICK ACTIONS -->

    <h2 class="section-title">
        Quick Actions
    </h2>

    <section class="actions-grid">

        <div class="action-card">
            <h3>📦 Products</h3>
            <p>Manage your auto parts products.</p>
            <a href="products.php">Manage Products</a>
        </div>

        <div class="action-card">
            <h3>👥 Shopkeepers</h3>
            <p>Manage your shopkeeper accounts.</p>
            <a href="shopkeepers.php">Manage Users</a>
        </div>

        <div class="action-card">
            <h3>🧾 Customers</h3>
            <p>Customer list, udhaar aur wasooli.</p>
            <a href="../customers/index.php">Open Customers</a>
        </div>

    </section>

</main>

</body>
</html>
