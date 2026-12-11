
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

$message = '';
$messageType = '';

// CSRF TOKEN
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// SAFE OUTPUT
function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

// POST ACTIONS
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!hash_equals(
        $_SESSION['csrf_token'],
        $_POST['csrf_token'] ?? ''
    )) {
        http_response_code(403);
        exit("Invalid request!");
    }

    $action = $_POST['action'] ?? '';

    try {

        // ADD CATEGORY
        if ($action === 'add') {

            $name = trim($_POST['name'] ?? '');

            if ($name === '') {
                throw new Exception("Category ka naam zaroori hai.");
            }

            if (mb_strlen($name) > 80) {
                throw new Exception("Category ka naam 80 characters se chhota hona chahiye.");
            }

            $check = $pdo->prepare("
                SELECT id FROM categories
                WHERE name = ?
                LIMIT 1
            ");

            $check->execute([$name]);

            if ($check->fetch()) {
                throw new Exception("Ye category pehle se maujood hai.");
            }

            $stmt = $pdo->prepare("
                INSERT INTO categories (name)
                VALUES (?)
            ");

            $stmt->execute([$name]);

            $message = "Category add ho gayi!";
            $messageType = "success";
        }

        // RENAME CATEGORY
        elseif ($action === 'rename') {

            $id = (int)($_POST['id'] ?? 0);
            $name = trim($_POST['name'] ?? '');

            if ($id <= 0) {
                throw new Exception("Invalid category ID.");
            }

            if ($name === '') {
                throw new Exception("Category ka naam zaroori hai.");
            }

            if (mb_strlen($name) > 80) {
                throw new Exception("Category ka naam 80 characters se chhota hona chahiye.");
            }

            $check = $pdo->prepare("
                SELECT id FROM categories
                WHERE name = ? AND id <> ?
                LIMIT 1
            ");

            $check->execute([$name, $id]);

            if ($check->fetch()) {
                throw new Exception("Is naam ki category pehle se maujood hai.");
            }

            $stmt = $pdo->prepare("
                UPDATE categories
                SET name = ?
                WHERE id = ?
            ");

            $stmt->execute([$name, $id]);

            $message = "Category ka naam update ho gaya!";
            $messageType = "success";
        }

        // DELETE CATEGORY
        elseif ($action === 'delete') {

            $id = (int)($_POST['id'] ?? 0);

            if ($id <= 0) {
                throw new Exception("Invalid category ID.");
            }

            $stmt = $pdo->prepare("
                DELETE FROM categories
                WHERE id = ?
            ");

            $stmt->execute([$id]);

            if ($stmt->rowCount() > 0) {
                $message = "Category delete ho gayi. Is ke products ab 'No category' mein hain.";
                $messageType = "success";
            } else {
                $message = "Category nahi mili.";
                $messageType = "error";
            }
        }

    } catch (PDOException $e) {

        error_log($e->getMessage());

        $message = ($e->getCode() === '23000')
            ? "Ye category pehle se maujood hai."
            : "Database error occurred.";

        $messageType = "error";

    } catch (Exception $e) {

        $message = $e->getMessage();
        $messageType = "error";
    }
}

// FETCH CATEGORIES
$categories = [];

try {

    $categories = $pdo->query("
        SELECT
            c.id,
            c.name,
            COUNT(p.id) AS product_count
        FROM categories c
        LEFT JOIN products p
            ON p.category_id = c.id
        GROUP BY c.id, c.name
        ORDER BY c.name ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {

    error_log($e->getMessage());

    if ($message === '') {
        $message = "Categories table ya database query mein problem hai.";
        $messageType = "error";
    }
}

// STATISTICS
$totalCategories = count($categories);
$totalAssignedProducts = 0;

foreach ($categories as $category) {
    $totalAssignedProducts += (int)$category['product_count'];
}
?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Categories Management | Auto Parts</title>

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
    margin-top: 5px;
}

.back-btn {
    background: var(--white);
    color: var(--primary);
    border: 1px solid var(--border);
    padding: 10px 15px;
    border-radius: 8px;
    font-size: 13px;
    font-weight: 700;
    transition: .2s;
}

.back-btn:hover {
    background: var(--primary-light);
}

/* STATISTICS */

.stats-grid {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 18px;
    margin-bottom: 25px;
}

.stat-card {
    background: var(--white);
    border: 1px solid var(--border);
    padding: 22px;
    border-radius: 12px;
    box-shadow: var(--shadow);
    position: relative;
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

/* CARDS */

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
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 20px;
}

.card-heading h2 {
    font-size: 18px;
    color: var(--text);
}

.card-heading p {
    color: var(--muted);
    font-size: 12px;
    margin-top: 5px;
}

/* FORM */

.add-form {
    display: flex;
    align-items: flex-end;
    gap: 12px;
    flex-wrap: wrap;
}

.form-group {
    flex: 1;
    min-width: 220px;
}

.form-group label {
    display: block;
    color: #334155;
    margin-bottom: 8px;
    font-size: 13px;
    font-weight: 650;
}

.form-group input {
    width: 100%;
    padding: 12px 14px;
    background: white;
    border: 1px solid #cbd5e1;
    border-radius: 8px;
    color: var(--text);
    outline: none;
    font-size: 14px;
    transition: .2s;
}

.form-group input:focus {
    border-color: var(--primary);
    box-shadow: 0 0 0 3px rgba(37,99,235,.10);
}

.primary-btn {
    background: var(--primary);
    color: white;
    border: none;
    padding: 12px 20px;
    border-radius: 8px;
    font-size: 13px;
    font-weight: 700;
    cursor: pointer;
    transition: .2s;
    white-space: nowrap;
}

.primary-btn:hover {
    background: var(--primary-dark);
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

/* TABLE */

.table-wrap {
    width: 100%;
    overflow-x: auto;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 700px;
}

th,
td {
    padding: 15px 13px;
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

.category-name {
    color: var(--text);
    font-weight: 650;
}

.count-badge {
    display: inline-block;
    padding: 6px 11px;
    background: var(--primary-light);
    color: var(--primary);
    border-radius: 6px;
    font-weight: 700;
    font-size: 12px;
}

/* RENAME FORM */

.rename-form {
    display: flex;
    align-items: center;
    gap: 8px;
}

.rename-form input {
    width: 190px;
    max-width: 100%;
    padding: 9px 11px;
    background: white;
    border: 1px solid #cbd5e1;
    border-radius: 7px;
    color: var(--text);
    outline: none;
    font-size: 13px;
}

.rename-form input:focus {
    border-color: var(--primary);
    box-shadow: 0 0 0 2px rgba(37,99,235,.10);
}

/* ACTION BUTTONS */

.actions {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
}

.actions form {
    margin: 0;
}

.action-btn {
    display: inline-block;
    padding: 8px 12px;
    border: 1px solid #bfdbfe;
    background: var(--primary-light);
    color: var(--primary);
    border-radius: 6px;
    font-size: 12px;
    font-weight: 700;
    cursor: pointer;
    transition: .2s;
    white-space: nowrap;
}

.action-btn:hover {
    background: var(--primary);
    color: white;
}

.delete-btn {
    background: #fef2f2;
    border-color: #fecaca;
    color: var(--danger);
}

.delete-btn:hover {
    background: var(--danger);
    color: white;
}

.empty-row {
    text-align: center;
    padding: 30px;
    color: var(--muted);
}

/* RESPONSIVE */

@media(max-width: 1000px) {
    .stats-grid {
        grid-template-columns: repeat(2, 1fr);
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

    .card {
        padding: 17px;
    }

    .add-form {
        align-items: stretch;
        flex-direction: column;
    }

    .form-group {
        width: 100%;
    }

    .rename-form {
        flex-wrap: wrap;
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

    <a href="purchases.php">
        <span class="nav-icon">🛒</span> Purchases
    </a>

    <a href="categories.php" class="active">
        <span class="nav-icon">▤</span> Categories
    </a>

    <a href="../customers/index.php">
        <span class="nav-icon">👥</span> Customers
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

        <div>
            <h1>Categories Management</h1>
            <p>Manage product categories and organize your inventory.</p>
        </div>

        <a href="dashboard.php" class="back-btn">
            ← Back to Dashboard
        </a>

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
            <p>Total Categories</p>
            <h2><?= e($totalCategories) ?></h2>
        </div>

        <div class="stat-card">
            <p>Products in Categories</p>
            <h2><?= e($totalAssignedProducts) ?></h2>
        </div>

        <div class="stat-card">
            <p>Average Products per Category</p>
            <h2>
                <?= $totalCategories > 0
                    ? e(number_format($totalAssignedProducts / $totalCategories, 1))
                    : '0' ?>
            </h2>
        </div>

    </section>

    <!-- ADD CATEGORY -->

    <section class="card">

        <div class="card-heading">

            <div>
                <h2>＋ Add New Category</h2>
                <p>Create a new category for your auto parts products.</p>
            </div>

        </div>

        <form method="POST" class="add-form">

            <input type="hidden" name="csrf_token"
                   value="<?= e($_SESSION['csrf_token']) ?>">

            <input type="hidden" name="action" value="add">

            <div class="form-group">

                <label>Category Name *</label>

                <input
                    type="text"
                    name="name"
                    maxlength="80"
                    placeholder="e.g. Brakes, Filters, Oil, Batteries..."
                    required
                >

            </div>

            <button type="submit" class="primary-btn">
                ＋ Add Category
            </button>

        </form>

    </section>

    <!-- ALL CATEGORIES -->

    <section class="card">

        <div class="card-heading">

            <div>
                <h2>All Categories</h2>
                <p>Rename categories, view their products or delete them.</p>
            </div>

            <span class="count-badge">
                <?= e($totalCategories) ?> Categories
            </span>

        </div>

        <div class="table-wrap">

            <table>

                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Category Name</th>
                        <th>Products</th>
                        <th>Actions</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (count($categories) > 0): ?>

                    <?php foreach ($categories as $c): ?>

                        <tr>

                            <td>
                                <?= e($c['id']) ?>
                            </td>

                            <td>

                                <form method="POST" class="rename-form">

                                    <input
                                        type="hidden"
                                        name="csrf_token"
                                        value="<?= e($_SESSION['csrf_token']) ?>"
                                    >

                                    <input
                                        type="hidden"
                                        name="action"
                                        value="rename"
                                    >

                                    <input
                                        type="hidden"
                                        name="id"
                                        value="<?= e($c['id']) ?>"
                                    >

                                    <input
                                        type="text"
                                        name="name"
                                        maxlength="80"
                                        value="<?= e($c['name']) ?>"
                                        required
                                    >

                                    <button type="submit" class="action-btn">
                                        Save
                                    </button>

                                </form>

                            </td>

                            <td>
                                <span class="count-badge">
                                    <?= e($c['product_count']) ?>
                                </span>
                            </td>

                            <td>

                                <div class="actions">

                                    <a
                                        href="products.php?category=<?= e($c['id']) ?>"
                                        class="action-btn"
                                    >
                                        View Products
                                    </a>

                                    <form
                                        method="POST"
                                        onsubmit="return confirm('Ye category delete karni hai? Is ke products delete nahi honge, sirf No category mein chale jayenge.');"
                                    >

                                        <input
                                            type="hidden"
                                            name="csrf_token"
                                            value="<?= e($_SESSION['csrf_token']) ?>"
                                        >

                                        <input
                                            type="hidden"
                                            name="action"
                                            value="delete"
                                        >

                                        <input
                                            type="hidden"
                                            name="id"
                                            value="<?= e($c['id']) ?>"
                                        >

                                        <button
                                            type="submit"
                                            class="action-btn delete-btn"
                                        >
                                            Delete
                                        </button>

                                    </form>

                                </div>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php else: ?>

                    <tr>
                        <td colspan="4" class="empty-row">
                            Abhi koi category nahi hai. Upar se apni pehli category add karein.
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
