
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

// CSRF TOKEN
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// ESCAPE OUTPUT
function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

$message = '';
$messageType = '';

// FORM SUBMISSION
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!hash_equals(
        $_SESSION['csrf_token'],
        $_POST['csrf_token'] ?? ''
    )) {
        http_response_code(403);
        exit("Invalid request!");
    }

    $supplier = trim($_POST['supplier_name'] ?? '');
    $invoiceNo = trim($_POST['invoice_no'] ?? '');
    $notes = trim($_POST['notes'] ?? '');
    $updatePrice = !empty($_POST['update_price']);

    $qtyInput = $_POST['qty'] ?? [];
    $costInput = $_POST['cost'] ?? [];

    try {

        if (!is_array($qtyInput) || !is_array($costInput)) {
            throw new Exception("Invalid data.");
        }

        if (
            mb_strlen($supplier) > 120 ||
            mb_strlen($invoiceNo) > 60 ||
            mb_strlen($notes) > 255
        ) {
            throw new Exception(
                "Supplier, invoice ya notes bohat lambe hain."
            );
        }

        $items = [];

        foreach ($qtyInput as $productId => $qty) {

            $productId = (int)$productId;
            $qty = filter_var($qty, FILTER_VALIDATE_INT);

            if ($productId <= 0 || $qty === false || $qty <= 0) {
                continue;
            }

            if ($qty > 1000000) {
                throw new Exception("Quantity bohat zyada hai.");
            }

            $cost = $costInput[$productId] ?? '';

            if (
                !is_numeric($cost) ||
                $cost < 0 ||
                $cost > 10000000
            ) {
                throw new Exception(
                    "Har product ki cost sahi number honi chahiye."
                );
            }

            $items[$productId] = [
                'qty' => $qty,
                'cost' => (float)$cost
            ];
        }

        if (count($items) === 0) {
            throw new Exception(
                "Kam az kam ek product ki quantity daalein."
            );
        }

        ksort($items);

        // START DATABASE TRANSACTION
        $pdo->beginTransaction();

        $select = $pdo->prepare("
            SELECT id, product_name
            FROM products
            WHERE id = ?
            FOR UPDATE
        ");

        $rows = [];
        $total = 0;

        foreach ($items as $productId => $it) {

            $select->execute([$productId]);

            $product = $select->fetch(PDO::FETCH_ASSOC);

            if (!$product) {
                throw new Exception("Product nahi mila.");
            }

            $subtotal = $it['qty'] * $it['cost'];
            $total += $subtotal;

            $rows[] = [
                'id' => $productId,
                'name' => $product['product_name'],
                'qty' => $it['qty'],
                'cost' => $it['cost'],
                'subtotal' => $subtotal
            ];
        }

        // INSERT PURCHASE
        $insertPurchase = $pdo->prepare("
            INSERT INTO purchases
            (supplier_name, invoice_no, notes, total_cost, created_by)
            VALUES (?, ?, ?, ?, ?)
        ");

        $insertPurchase->execute([
            $supplier !== '' ? $supplier : null,
            $invoiceNo !== '' ? $invoiceNo : null,
            $notes !== '' ? $notes : null,
            $total,
            (int)$_SESSION['user_id']
        ]);

        $purchaseId = (int)$pdo->lastInsertId();

        // INSERT PURCHASE ITEMS
        $insertItem = $pdo->prepare("
            INSERT INTO purchase_items
            (
                purchase_id,
                product_id,
                product_name,
                quantity,
                unit_cost,
                subtotal
            )
            VALUES (?, ?, ?, ?, ?, ?)
        ");

        // STOCK UPDATE
        $addStock = $pdo->prepare("
            UPDATE products
            SET quantity = quantity + ?
            WHERE id = ?
        ");

        // STOCK + PURCHASE PRICE UPDATE
        $addStockAndPrice = $pdo->prepare("
            UPDATE products
            SET quantity = quantity + ?,
                purchase_price = ?
            WHERE id = ?
        ");

        foreach ($rows as $r) {

            $insertItem->execute([
                $purchaseId,
                $r['id'],
                $r['name'],
                $r['qty'],
                $r['cost'],
                $r['subtotal']
            ]);

            if ($updatePrice) {

                $addStockAndPrice->execute([
                    $r['qty'],
                    $r['cost'],
                    $r['id']
                ]);

            } else {

                $addStock->execute([
                    $r['qty'],
                    $r['id']
                ]);
            }
        }

        // COMMIT
        $pdo->commit();

        // ACTIVITY LOG
        log_activity(
            $pdo,
            'PURCHASE',
            'Purchase #' . $purchaseId .
            ', total cost ' . number_format($total, 2) .
            ', supplier: ' . ($supplier !== '' ? $supplier : '-')
        );

        header("Location: purchases.php?done=" . $purchaseId);
        exit;

    } catch (PDOException $ex) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log($ex->getMessage());

        $message = "Database error occurred.";
        $messageType = "error";

    } catch (Exception $ex) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        $message = $ex->getMessage();
        $messageType = "error";
    }
}

// FETCH PRODUCTS
$products = $pdo->query("
    SELECT
        id,
        product_name,
        part_number,
        brand,
        quantity,
        purchase_price
    FROM products
    ORDER BY product_name ASC
")->fetchAll(PDO::FETCH_ASSOC);

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>New Purchase | Auto Parts Management</title>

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
    flex-wrap: wrap;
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

.back-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    padding: 11px 17px;
    border-radius: 8px;
    font-size: 13px;
    font-weight: 700;
    background: var(--white);
    color: var(--primary);
    border: 1px solid var(--border);
    transition: .2s;
}

.back-btn:hover {
    background: var(--primary-light);
}

/* CARDS */

.card {
    background: var(--white);
    border: 1px solid var(--border);
    border-radius: 12px;
    padding: 25px;
    margin-bottom: 23px;
    box-shadow: var(--shadow);
}

.card-heading {
    display: flex;
    align-items: center;
    gap: 12px;
    margin-bottom: 22px;
}

.heading-icon {
    width: 43px;
    height: 43px;
    display: flex;
    align-items: center;
    justify-content: center;
    background: var(--primary-light);
    color: var(--primary);
    border-radius: 10px;
    font-size: 20px;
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

.form-grid {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 20px;
}

.form-group label {
    display: block;
    color: #475569;
    font-size: 13px;
    font-weight: 650;
    margin-bottom: 8px;
}

.form-group input,
.search-box {
    width: 100%;
    padding: 12px 14px;
    background: #ffffff;
    border: 1px solid #cbd5e1;
    border-radius: 8px;
    color: var(--text);
    font-size: 13px;
    outline: none;
    transition: .2s;
}

.form-group input:focus,
.search-box:focus {
    border-color: var(--primary);
    box-shadow: 0 0 0 3px rgba(37,99,235,.10);
}

.form-group input::placeholder,
.search-box::placeholder {
    color: #94a3b8;
}

.span-3 {
    grid-column: 1 / -1;
}

/* SEARCH */

.search-container {
    margin-bottom: 20px;
    position: relative;
}

.search-box {
    padding-left: 42px;
}

.search-icon {
    position: absolute;
    left: 15px;
    top: 12px;
    color: var(--muted);
    font-size: 16px;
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
    padding: 14px 12px;
    text-align: left;
    border-bottom: 1px solid var(--border);
    font-size: 13px;
    vertical-align: middle;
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

.product-name {
    color: var(--text);
    font-weight: 650;
}

.part-number {
    color: var(--primary);
    font-weight: 600;
}

.stock-badge {
    display: inline-block;
    background: #f1f5f9;
    color: #475569;
    padding: 5px 9px;
    border-radius: 6px;
    font-size: 12px;
    font-weight: 650;
}

td input[type="number"] {
    width: 115px;
    padding: 9px 10px;
    background: #ffffff;
    border: 1px solid #cbd5e1;
    border-radius: 7px;
    color: var(--text);
    outline: none;
}

td input[type="number"]:focus {
    border-color: var(--primary);
    box-shadow: 0 0 0 3px rgba(37,99,235,.10);
}

/* CHECKBOX */

.check-row {
    display: flex;
    align-items: flex-start;
    gap: 11px;
    padding: 16px;
    margin-top: 20px;
    background: var(--primary-light);
    border: 1px solid #dbeafe;
    border-radius: 9px;
}

.check-row input {
    width: 17px;
    height: 17px;
    margin-top: 2px;
    accent-color: var(--primary);
    cursor: pointer;
}

.check-row label {
    color: #334155;
    font-size: 13px;
    font-weight: 600;
    cursor: pointer;
}

/* HINT */

.hint {
    color: var(--muted);
    font-size: 12px;
    margin-top: 12px;
    line-height: 1.6;
}

/* TOTAL BAR */

.total-bar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    flex-wrap: wrap;
    margin-top: 25px;
    padding-top: 22px;
    border-top: 1px solid var(--border);
}

.total-label {
    color: var(--muted);
    font-size: 13px;
    font-weight: 600;
}

.total-bar strong {
    display: block;
    color: var(--primary);
    font-size: 27px;
    margin-top: 5px;
}

.primary-btn {
    background: var(--primary);
    color: white;
    border: none;
    padding: 13px 24px;
    border-radius: 8px;
    font-weight: 700;
    font-size: 14px;
    cursor: pointer;
    transition: .2s;
}

.primary-btn:hover {
    background: var(--primary-dark);
    transform: translateY(-1px);
}

.primary-btn:disabled {
    opacity: .6;
    cursor: not-allowed;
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

/* EMPTY PRODUCTS */

.empty-row {
    text-align: center;
    padding: 35px;
    color: var(--muted);
}

/* RESPONSIVE */

@media(max-width: 1100px) {
    .form-grid {
        grid-template-columns: repeat(2, 1fr);
    }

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

    .form-grid {
        grid-template-columns: 1fr;
    }

    .span-3 {
        grid-column: auto;
    }

    .card {
        padding: 17px;
    }

    .topbar {
        align-items: flex-start;
        flex-direction: column;
    }

    .total-bar {
        align-items: stretch;
        flex-direction: column;
    }

    .primary-btn {
        width: 100%;
    }
}

</style>

</head>

<body>

<!-- SIDEBAR -->

<aside class="sidebar">

    <div class="logo">
        Auto<span>Parts</span>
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
            <h1>New Purchase</h1>
            <p>Add new stock and manage supplier purchases.</p>
        </div>

        <a href="purchases.php" class="back-btn">
            ← Back to Purchases
        </a>

    </div>

    <!-- MESSAGES -->

    <?php if ($message): ?>

        <div class="message <?= e($messageType) ?>">
            <?= e($message) ?>
        </div>

    <?php endif; ?>

    <form method="POST" id="purchaseForm">

        <input
            type="hidden"
            name="csrf_token"
            value="<?= e($_SESSION['csrf_token']) ?>"
        >

        <!-- PURCHASE DETAILS -->

        <section class="card">

            <div class="card-heading">

                <div class="heading-icon">🧾</div>

                <div>
                    <h2>Purchase Details</h2>
                    <p>Enter supplier and invoice information.</p>
                </div>

            </div>

            <div class="form-grid">

                <div class="form-group">

                    <label>Supplier Name (Optional)</label>

                    <input
                        type="text"
                        name="supplier_name"
                        maxlength="120"
                        placeholder="Enter supplier name"
                    >

                </div>

                <div class="form-group">

                    <label>Invoice / Bill Number (Optional)</label>

                    <input
                        type="text"
                        name="invoice_no"
                        maxlength="60"
                        placeholder="Enter invoice number"
                    >

                </div>

                <div class="form-group">

                    <label>Notes (Optional)</label>

                    <input
                        type="text"
                        name="notes"
                        maxlength="255"
                        placeholder="Additional information"
                    >

                </div>

            </div>

        </section>

        <!-- PRODUCTS -->

        <section class="card">

            <div class="card-heading">

                <div class="heading-icon">📦</div>

                <div>
                    <h2>Select Products</h2>
                    <p>Enter received quantity and cost per product.</p>
                </div>

            </div>

            <!-- PRODUCT SEARCH -->

            <div class="search-container">

                <span class="search-icon">⌕</span>

                <input
                    type="text"
                    id="filter"
                    class="search-box"
                    placeholder="Search product name, part number or brand..."
                >

            </div>

            <!-- PRODUCT TABLE -->

            <div class="table-wrap">

                <table>

                    <thead>

                        <tr>
                            <th>Product</th>
                            <th>Part Number</th>
                            <th>Brand</th>
                            <th>Current Stock</th>
                            <th>Received Qty</th>
                            <th>Cost / Piece</th>
                        </tr>

                    </thead>

                    <tbody id="productRows">

                    <?php if (count($products) > 0): ?>

                        <?php foreach ($products as $p): ?>

                            <tr data-search="<?= e(strtolower(
                                ($p['product_name'] ?? '') . ' ' .
                                ($p['part_number'] ?? '') . ' ' .
                                ($p['brand'] ?? '')
                            )) ?>">

                                <td>
                                    <div class="product-name">
                                        <?= e($p['product_name']) ?>
                                    </div>
                                </td>

                                <td>
                                    <span class="part-number">
                                        <?= e($p['part_number'] ?? '-') ?>
                                    </span>
                                </td>

                                <td>
                                    <?= e($p['brand'] ?? '-') ?>
                                </td>

                                <td>
                                    <span class="stock-badge">
                                        <?= e($p['quantity']) ?>
                                    </span>
                                </td>

                                <td>

                                    <input
                                        type="number"
                                        class="qty-input"
                                        name="qty[<?= e($p['id']) ?>]"
                                        min="0"
                                        max="1000000"
                                        step="1"
                                        value="0"
                                    >

                                </td>

                                <td>

                                    <input
                                        type="number"
                                        class="cost-input"
                                        name="cost[<?= e($p['id']) ?>]"
                                        min="0"
                                        max="10000000"
                                        step="0.01"
                                        value="<?= e($p['purchase_price']) ?>"
                                    >

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <tr>
                            <td colspan="6" class="empty-row">
                                No products found. Pehle products add karein.
                            </td>
                        </tr>

                    <?php endif; ?>

                    </tbody>

                </table>

            </div>

            <!-- PRICE UPDATE OPTION -->

            <div class="check-row">

                <input
                    type="checkbox"
                    name="update_price"
                    value="1"
                    id="updatePrice"
                    checked
                >

                <label for="updatePrice">
                    Product ki purchase price bhi is cost par update kar dein.
                </label>

            </div>

            <p class="hint">
                Note: Jin products ki quantity 0 hai wo purchase mein
                shamil nahi honge. Checkbox select hone par product ki
                current purchase price bhi update hogi.
            </p>

            <!-- TOTAL -->

            <div class="total-bar">

                <div>

                    <div class="total-label">
                        GRAND TOTAL
                    </div>

                    <strong id="grandTotal">0.00</strong>

                </div>

                <button type="submit" class="primary-btn">
                    ✓ Save Purchase
                </button>

            </div>

        </section>

    </form>

</main>

<script>

// PRODUCT SEARCH
const filter = document.getElementById('filter');

const rows = document.querySelectorAll(
    '#productRows tr[data-search]'
);

filter.addEventListener('input', function () {

    const term = this.value.trim().toLowerCase();

    rows.forEach(row => {

        row.style.display =
            row.dataset.search.includes(term) ? '' : 'none';

    });

});

// AUTOMATIC GRAND TOTAL
const totalEl = document.getElementById('grandTotal');

function updateTotal() {

    let total = 0;

    rows.forEach(row => {

        const qtyInput = row.querySelector('.qty-input');
        const costInput = row.querySelector('.cost-input');

        const qty = parseInt(qtyInput.value, 10);
        const cost = parseFloat(costInput.value);

        if (
            Number.isFinite(qty) &&
            Number.isFinite(cost) &&
            qty > 0 &&
            cost >= 0
        ) {
            total += qty * cost;
        }

    });

    totalEl.textContent = total.toLocaleString(undefined, {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2
    });

}

// LISTEN FOR INPUT CHANGES
document.querySelectorAll('.qty-input, .cost-input')
    .forEach(input => {

        input.addEventListener('input', updateTotal);

    });

// INITIAL CALCULATION
updateTotal();

</script>

</body>
</html>
