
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

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

// Flash message
$message = $_SESSION['flash_msg'] ?? '';
$messageType = $_SESSION['flash_type'] ?? '';
unset($_SESSION['flash_msg'], $_SESSION['flash_type']);

// Categories
$categories = [];

try {
    $categories = $pdo->query("
        SELECT id, name FROM categories ORDER BY name ASC
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log($e->getMessage());
}

$categoryIds = array_map('intval', array_column($categories, 'id'));

$lastCategory = (int)($_SESSION['last_category'] ?? 0);

if (!in_array($lastCategory, $categoryIds, true)) {
    $lastCategory = 0;
}

$form = [
    'name' => '',
    'part_number' => '',
    'category_id' => $lastCategory,
    'brand' => (string)($_SESSION['last_brand'] ?? ''),
    'purchase_price' => '0',
    'selling_price' => '0',
    'quantity' => '0',
    'low_stock_alert' => '5',
    'description' => ''
];

// POST ACTIONS
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        exit("Invalid request!");
    }

    $action = $_POST['action'] ?? '';

    try {

        if ($action === 'add') {

            $name = trim($_POST['name'] ?? '');
            $partNumber = trim($_POST['part_number'] ?? '');
            $categoryId = (int)($_POST['category_id'] ?? 0);
            $brand = trim($_POST['brand'] ?? '');
            $purchase = $_POST['purchase_price'] ?? '';
            $sale = $_POST['selling_price'] ?? '';
            $stock = $_POST['quantity'] ?? '';
            $alert = $_POST['low_stock_alert'] ?? '5';
            $description = trim($_POST['description'] ?? '');

            $form = [
                'name' => $name,
                'part_number' => $partNumber,
                'category_id' => $categoryId,
                'brand' => $brand,
                'purchase_price' => (string)$purchase,
                'selling_price' => (string)$sale,
                'quantity' => (string)$stock,
                'low_stock_alert' => (string)$alert,
                'description' => $description
            ];

            if ($name === '') {
                throw new Exception("Product name is required.");
            }

            if ($categoryId !== 0 && !in_array($categoryId, $categoryIds, true)) {
                throw new Exception("Invalid category.");
            }

            if (
                !is_numeric($purchase) || $purchase < 0 ||
                !is_numeric($sale) || $sale < 0
            ) {
                throw new Exception("Prices must be valid numbers (0 or more).");
            }

            if (
                filter_var($stock, FILTER_VALIDATE_INT) === false || $stock < 0 ||
                filter_var($alert, FILTER_VALIDATE_INT) === false || $alert < 0
            ) {
                throw new Exception("Stock values must be whole numbers (0 or more).");
            }

            $stmt = $pdo->prepare("
                INSERT INTO products
                (product_name, part_number, category_id, brand,
                 purchase_price, selling_price, quantity,
                 low_stock_alert, description)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");

            $stmt->execute([
                $name,
                $partNumber !== '' ? $partNumber : null,
                $categoryId !== 0 ? $categoryId : null,
                $brand !== '' ? $brand : null,
                (float)$purchase,
                (float)$sale,
                (int)$stock,
                (int)$alert,
                $description !== '' ? $description : null
            ]);

            log_activity(
                $pdo,
                'PRODUCT_ADDED',
                $name . ' (qty ' . (int)$stock . ', selling ' . number_format((float)$sale, 2) . ')'
            );

            $_SESSION['last_category'] = $categoryId;
            $_SESSION['last_brand'] = $brand;

            $_SESSION['flash_msg'] = "'" . $name . "' add ho gaya! Agla product bharein.";
            $_SESSION['flash_type'] = "success";

            header("Location: products.php");
            exit;
        }

        elseif ($action === 'delete') {

            $id = (int)($_POST['id'] ?? 0);

            $nameStmt = $pdo->prepare("
                SELECT product_name FROM products WHERE id = ?
            ");
            $nameStmt->execute([$id]);
            $deletedName = (string)$nameStmt->fetchColumn();

            $stmt = $pdo->prepare("DELETE FROM products WHERE id = ?");
            $stmt->execute([$id]);

            if ($stmt->rowCount() > 0) {

                log_activity(
                    $pdo,
                    'PRODUCT_DELETED',
                    $deletedName . ' (ID ' . $id . ')'
                );

                $_SESSION['flash_msg'] = "Product deleted successfully!";
                $_SESSION['flash_type'] = "success";

            } else {
                $_SESSION['flash_msg'] = "Product not found.";
                $_SESSION['flash_type'] = "error";
            }

            header("Location: products.php");
            exit;
        }

    } catch (PDOException $e) {

        error_log($e->getMessage());

        $message = ($e->getCode() === '23000')
            ? "Ye part number pehle se maujood hai, ya product ke saath records linked hain."
            : "Database error occurred.";

        $messageType = "error";

    } catch (Exception $e) {

        $message = $e->getMessage();
        $messageType = "error";
    }
}

// SEARCH AND CATEGORY FILTER
$search = trim($_GET['search'] ?? '');
$filterCategory = (int)($_GET['category'] ?? 0);

$where = [];
$params = [];

if ($search !== '') {
    $like = '%' . $search . '%';

    $where[] = "(
        p.product_name LIKE ?
        OR p.part_number LIKE ?
        OR p.brand LIKE ?
        OR c.name LIKE ?
    )";

    array_push($params, $like, $like, $like, $like);
}

if ($filterCategory > 0) {
    $where[] = "p.category_id = ?";
    $params[] = $filterCategory;

} elseif ($filterCategory === -1) {
    $where[] = "p.category_id IS NULL";
}

$sql = "
    SELECT p.*, c.name AS category_name
    FROM products p
    LEFT JOIN categories c ON c.id = p.category_id
";

if ($where) {
    $sql .= " WHERE " . implode(" AND ", $where);
}

$sql .= " ORDER BY p.id DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$products = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Product statistics
$totalProducts = count($products);
$lowStockProducts = 0;

foreach ($products as $product) {
    if ((int)$product['quantity'] <= (int)$product['low_stock_alert']) {
        $lowStockProducts++;
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Products Management |Maher Auto Point</title>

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

/* MAIN */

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
}

/* STAT CARDS */

.stats-grid {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 16px;
    margin-bottom: 25px;
}

.stat-card {
    background: var(--white);
    padding: 19px 21px;
    border: 1px solid var(--border);
    border-radius: 11px;
    box-shadow: var(--shadow);
}

.stat-card p {
    color: var(--muted);
    font-size: 13px;
    margin-bottom: 8px;
}

.stat-card h2 {
    color: var(--primary);
    font-size: 25px;
}

/* CARDS */

.card {
    background: var(--white);
    border: 1px solid var(--border);
    border-radius: 12px;
    padding: 24px;
    margin-bottom: 24px;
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
    font-size: 18px;
    color: var(--text);
}

/* FORM */

.form-grid {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 18px;
}

.form-group label {
    display: block;
    color: #334155;
    margin-bottom: 8px;
    font-size: 13px;
    font-weight: 650;
}

.form-group input,
.form-group select,
.form-group textarea {
    width: 100%;
    padding: 12px 13px;
    background: #fff;
    border: 1px solid #cbd5e1;
    border-radius: 8px;
    color: var(--text);
    outline: none;
    font-size: 13px;
    transition: .2s;
}

.form-group input:focus,
.form-group select:focus,
.form-group textarea:focus {
    border-color: var(--primary);
    box-shadow: 0 0 0 3px rgba(37,99,235,.10);
}

.form-group textarea {
    resize: vertical;
    min-height: 75px;
}

.span-3 {
    grid-column: 1 / -1;
}

.hint {
    font-size: 12px;
    color: var(--muted);
    margin-top: 7px;
}

.hint a {
    color: var(--primary);
    font-weight: 600;
}

/* BUTTONS */

.primary-btn {
    display: inline-block;
    background: var(--primary);
    color: #fff;
    border: none;
    padding: 12px 20px;
    border-radius: 8px;
    font-weight: 700;
    font-size: 13px;
    cursor: pointer;
    transition: .2s;
    margin-top: 20px;
}

.primary-btn:hover {
    background: var(--primary-dark);
}

.secondary-btn {
    background: #f1f5f9;
    color: #334155;
    border: 1px solid var(--border);
    padding: 11px 15px;
    border-radius: 8px;
    font-size: 13px;
    font-weight: 600;
}

/* MESSAGES */

.message {
    padding: 13px 16px;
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

/* SEARCH */

.search-form {
    display: flex;
    gap: 10px;
    margin-bottom: 20px;
    flex-wrap: wrap;
}

.search-form input,
.search-form select {
    padding: 11px 13px;
    background: #fff;
    border: 1px solid #cbd5e1;
    border-radius: 8px;
    color: var(--text);
    outline: none;
    font-size: 13px;
}

.search-form input {
    flex: 1;
    min-width: 220px;
}

.search-form input:focus,
.search-form select:focus {
    border-color: var(--primary);
}

.search-btn {
    padding: 11px 18px;
    background: var(--primary);
    color: white;
    border: none;
    border-radius: 8px;
    font-weight: 700;
    cursor: pointer;
}

/* TABLE */

.table-wrap {
    width: 100%;
    overflow-x: auto;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 900px;
}

th,
td {
    padding: 14px 12px;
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

.badge {
    display: inline-block;
    padding: 5px 9px;
    border-radius: 6px;
    font-size: 11px;
    font-weight: 700;
}

.stock-ok {
    background: #dcfce7;
    color: #15803d;
}

.stock-low {
    background: #fee2e2;
    color: #b91c1c;
}

.actions {
    display: flex;
    gap: 7px;
    align-items: center;
}

.actions form {
    margin: 0;
}

.toggle-btn {
    display: inline-block;
    padding: 7px 11px;
    background: var(--primary-light);
    border: 1px solid #bfdbfe;
    color: var(--primary);
    border-radius: 6px;
    font-size: 12px;
    font-weight: 700;
    cursor: pointer;
}

.toggle-btn:hover {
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
    padding: 25px;
    color: var(--muted);
}

/* RESPONSIVE */

@media(max-width: 1100px) {
    .form-grid {
        grid-template-columns: repeat(2, 1fr);
    }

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
    .form-grid,
    .stats-grid {
        grid-template-columns: 1fr;
    }

    .span-3 {
        grid-column: auto;
    }

    .topbar {
        align-items: flex-start;
        flex-direction: column;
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

    <div class="logo">Mahar<span>Auto Point</span></div>

    <div class="sidebar-subtitle">MANAGEMENT SYSTEM</div>

    <div class="menu-title">MAIN MENU</div>

    <a href="dashboard.php">
        <span class="nav-icon">▦</span> Dashboard
    </a>

    <a href="products.php" class="active">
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
            <h1>Products / Inventory</h1>
            <p>Manage your auto parts products and stock.</p>
        </div>

        <a href="dashboard.php" class="back-btn">
            ← Back to Dashboard
        </a>
    </div>

    <?php if ($message): ?>
        <div class="message <?= e($messageType) ?>">
            <?= e($message) ?>
        </div>
    <?php endif; ?>

    <!-- STATISTICS -->

    <section class="stats-grid">

        <div class="stat-card">
            <p>Products in Current View</p>
            <h2><?= e($totalProducts) ?></h2>
        </div>

        <div class="stat-card">
            <p>Low Stock in Current View</p>
            <h2><?= e($lowStockProducts) ?></h2>
        </div>

        <div class="stat-card">
            <p>Available Categories</p>
            <h2><?= e(count($categories)) ?></h2>
        </div>

    </section>

    <!-- ADD PRODUCT -->

    <section class="card">

        <div class="card-heading">
            <h2>＋ Add New Product</h2>
        </div>

        <form method="POST">

            <input type="hidden" name="csrf_token"
                   value="<?= e($_SESSION['csrf_token']) ?>">

            <input type="hidden" name="action" value="add">

            <div class="form-grid">

                <div class="form-group">
                    <label>Product Name *</label>
                    <input type="text" name="name" maxlength="255"
                           required autofocus
                           value="<?= e($form['name']) ?>"
                           placeholder="Enter product name">
                </div>

                <div class="form-group">
                    <label>Part Number (Optional)</label>
                    <input type="text" name="part_number" maxlength="60"
                           value="<?= e($form['part_number']) ?>"
                           placeholder="Enter part number">
                </div>

                <div class="form-group">
                    <label>Category (Optional)</label>

                    <select name="category_id">
                        <option value="0">No category</option>

                        <?php foreach ($categories as $c): ?>
                            <option value="<?= e($c['id']) ?>"
                                <?= (int)$form['category_id'] === (int)$c['id'] ? 'selected' : '' ?>>
                                <?= e($c['name']) ?>
                            </option>
                        <?php endforeach; ?>

                    </select>

                    <div class="hint">
                        Nayi category chahiye?
                        <a href="categories.php">Categories page</a> se add karein.
                    </div>
                </div>

                <div class="form-group">
                    <label>Brand (Optional)</label>
                    <input type="text" name="brand" maxlength="80"
                           value="<?= e($form['brand']) ?>"
                           placeholder="Enter brand">
                </div>

                <div class="form-group">
                    <label>Purchase Price *</label>
                    <input type="number" name="purchase_price"
                           class="num-input" min="0" step="0.01"
                           required value="<?= e($form['purchase_price']) ?>">
                </div>

                <div class="form-group">
                    <label>Selling Price *</label>
                    <input type="number" name="selling_price"
                           class="num-input" min="0" step="0.01"
                           required value="<?= e($form['selling_price']) ?>">
                </div>

                <div class="form-group">
                    <label>Quantity *</label>
                    <input type="number" name="quantity"
                           class="num-input" min="0" step="1"
                           required value="<?= e($form['quantity']) ?>">
                </div>

                <div class="form-group">
                    <label>Low Stock Alert *</label>
                    <input type="number" name="low_stock_alert"
                           class="num-input" min="0" step="1"
                           required value="<?= e($form['low_stock_alert']) ?>">
                </div>

                <div class="form-group span-3">
                    <label>Description (Optional)</label>
                    <textarea name="description" maxlength="500"
                              placeholder="Enter product description"><?= e($form['description']) ?></textarea>
                </div>

            </div>

            <button type="submit" class="primary-btn">
                ＋ Add Product
            </button>

        </form>

    </section>

    <!-- ALL PRODUCTS -->

    <section class="card">

        <div class="card-heading">
            <h2>All Products</h2>
        </div>

        <form method="GET" class="search-form">

            <input type="text" name="search"
                   placeholder="Search name, part number, brand or category..."
                   value="<?= e($search) ?>">

            <select name="category">
                <option value="0">All Categories</option>

                <option value="-1"
                    <?= $filterCategory === -1 ? 'selected' : '' ?>>
                    No Category
                </option>

                <?php foreach ($categories as $c): ?>
                    <option value="<?= e($c['id']) ?>"
                        <?= $filterCategory === (int)$c['id'] ? 'selected' : '' ?>>
                        <?= e($c['name']) ?>
                    </option>
                <?php endforeach; ?>

            </select>

            <button type="submit" class="search-btn">Search</button>

            <?php if ($search !== '' || $filterCategory !== 0): ?>
                <a href="products.php" class="secondary-btn">Clear Filter</a>
            <?php endif; ?>

        </form>

        <div class="table-wrap">

            <table>

                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Product Name</th>
                        <th>Part Number</th>
                        <th>Category</th>
                        <th>Brand</th>
                        <th>Purchase Price</th>
                        <th>Selling Price</th>
                        <th>Quantity</th>
                        <th>Actions</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (count($products) > 0): ?>

                    <?php foreach ($products as $p): ?>

                        <?php
                        $isLow = (int)$p['quantity'] <= (int)$p['low_stock_alert'];
                        ?>

                        <tr>

                            <td><?= e($p['id']) ?></td>

                            <td><?= e($p['product_name']) ?></td>

                            <td><?= e($p['part_number'] ?? '-') ?></td>

                            <td><?= e($p['category_name'] ?? '-') ?></td>

                            <td><?= e($p['brand'] ?? '-') ?></td>

                            <td><?= e(number_format((float)$p['purchase_price'], 2)) ?></td>

                            <td><?= e(number_format((float)$p['selling_price'], 2)) ?></td>

                            <td>
                                <span class="badge <?= $isLow ? 'stock-low' : 'stock-ok' ?>">
                                    <?= e($p['quantity']) ?>
                                    <?= $isLow ? ' (Low)' : '' ?>
                                </span>
                            </td>

                            <td>
                                <div class="actions">

                                    <a href="edit_product.php?id=<?= e($p['id']) ?>"
                                       class="toggle-btn">
                                        Edit
                                    </a>

                                    <form method="POST"
                                          onsubmit="return confirm('Kya aap waqai is product ko delete karna chahte hain?');">

                                        <input type="hidden" name="csrf_token"
                                               value="<?= e($_SESSION['csrf_token']) ?>">

                                        <input type="hidden" name="action"
                                               value="delete">

                                        <input type="hidden" name="id"
                                               value="<?= e($p['id']) ?>">

                                        <button type="submit"
                                                class="toggle-btn delete-btn">
                                            Delete
                                        </button>

                                    </form>

                                </div>
                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php else: ?>

                    <tr>
                        <td colspan="9" class="empty-row">
                            No products found.
                        </td>
                    </tr>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

    </section>

</main>

<script>
document.querySelectorAll('.num-input').forEach(function (input) {
    input.addEventListener('focus', function () {
        input.select();
    });
});
</script>

</body>
</html>
