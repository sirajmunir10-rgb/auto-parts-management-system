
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

// Active status check
$stmt = $pdo->prepare("
    SELECT id, name, status FROM users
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

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$message = '';
$messageType = '';
$receiptLink = '';

if (isset($_GET['done'])) {
    $saleId = (int)$_GET['done'];

    $q = $pdo->prepare("
        SELECT total_amount, paid_amount FROM sales
        WHERE id = ? AND shopkeeper_id = ? LIMIT 1
    ");
    $q->execute([$saleId, (int)$user['id']]);
    $done = $q->fetch(PDO::FETCH_ASSOC);

    if ($done) {
        $due = round(
            (float)$done['total_amount'] - (float)$done['paid_amount'],
            2
        );

        $message = "Sale #" . $saleId . " save ho gayi. Total: "
                 . number_format((float)$done['total_amount'], 2);

        if ($due > 0) {
            $message .= " | Mile: "
                      . number_format((float)$done['paid_amount'], 2)
                      . " | Udhaar: " . number_format($due, 2);
        }

        $messageType = "success";
        $receiptLink = "receipt.php?id=" . $saleId;
    }
}

// Save sale
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        exit("Invalid request!");
    }

    $customerId = (int)($_POST['customer_id'] ?? 0);
    $walkInName = trim($_POST['customer_name'] ?? '');
    $payFull = !empty($_POST['pay_full']);
    $paidInput = $_POST['paid'] ?? '';
    $qtyInput = $_POST['qty'] ?? [];

    try {

        if (!is_array($qtyInput)) {
            throw new Exception("Invalid data.");
        }

        if (mb_strlen($walkInName) > 100) {
            throw new Exception("Customer ka naam bohat lamba hai.");
        }

        $customerName = $walkInName;

        if ($customerId > 0) {
            $cs = $pdo->prepare("
                SELECT id, name FROM customers WHERE id = ? LIMIT 1
            ");
            $cs->execute([$customerId]);
            $cust = $cs->fetch(PDO::FETCH_ASSOC);

            if (!$cust) {
                throw new Exception("Customer nahi mila.");
            }

            $customerName = $cust['name'];
        }

        // Validate quantities
        $items = [];

        foreach ($qtyInput as $productId => $qty) {
            $productId = (int)$productId;
            $qty = filter_var($qty, FILTER_VALIDATE_INT);

            if ($productId > 0 && $qty !== false && $qty > 0) {
                $items[$productId] = $qty;
            }
        }

        if (count($items) === 0) {
            throw new Exception("Kam az kam ek product ki quantity daalein.");
        }

        ksort($items);

        $pdo->beginTransaction();

        $total = 0;
        $rows = [];

        $select = $pdo->prepare("
            SELECT id, product_name, selling_price, purchase_price, quantity
            FROM products WHERE id = ? FOR UPDATE
        ");

        foreach ($items as $productId => $qty) {

            $select->execute([$productId]);
            $product = $select->fetch(PDO::FETCH_ASSOC);

            if (!$product) {
                throw new Exception("Product nahi mila.");
            }

            if ($qty > (int)$product['quantity']) {
                throw new Exception(
                    $product['product_name'] . " ka stock sirf "
                    . $product['quantity'] . " hai."
                );
            }

            $price = (float)$product['selling_price'];
            $subtotal = $price * $qty;
            $total += $subtotal;

            $rows[] = [
                'id' => $productId,
                'name' => $product['product_name'],
                'qty' => $qty,
                'price' => $price,
                'cost' => (float)$product['purchase_price'],
                'subtotal' => $subtotal
            ];
        }

        $total = round($total, 2);

        if ($payFull) {
            $paid = $total;
        } else {
            if (!is_numeric($paidInput) || $paidInput < 0) {
                throw new Exception("Mile hue paise sahi number hone chahiye.");
            }

            $paid = round((float)$paidInput, 2);

            if ($paid > $total) {
                throw new Exception("Mile hue paise bill ke total se zyada nahi ho sakte.");
            }
        }

        $due = round($total - $paid, 2);

        if ($due > 0 && $customerId === 0) {
            throw new Exception("Udhaar ke liye customer chunna zaroori hai.");
        }

        $insertSale = $pdo->prepare("
            INSERT INTO sales
            (shopkeeper_id, customer_id, customer_name, total_amount, paid_amount)
            VALUES (?, ?, ?, ?, ?)
        ");

        $insertSale->execute([
            (int)$user['id'],
            $customerId > 0 ? $customerId : null,
            $customerName !== '' ? $customerName : null,
            $total,
            $paid
        ]);

        $saleId = (int)$pdo->lastInsertId();

        $insertItem = $pdo->prepare("
            INSERT INTO sale_items
            (sale_id, product_id, product_name, quantity, unit_price, purchase_price, subtotal)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");

        $reduce = $pdo->prepare("
            UPDATE products SET quantity = quantity - ? WHERE id = ?
        ");

        foreach ($rows as $r) {
            $insertItem->execute([
                $saleId,
                $r['id'],
                $r['name'],
                $r['qty'],
                $r['price'],
                $r['cost'],
                $r['subtotal']
            ]);

            $reduce->execute([$r['qty'], $r['id']]);
        }

        $pdo->commit();

        log_activity(
            $pdo,
            'SALE',
            'Bill #' . $saleId . ', total ' . number_format($total, 2)
            . ', items: ' . count($rows)
            . ($customerName !== '' ? ', customer: ' . $customerName : '')
            . ($due > 0 ? ', UDHAAR ' . number_format($due, 2) : '')
        );

        header("Location: new_sale.php?done=" . $saleId);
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

// Products
$products = $pdo->query("
    SELECT id, product_name, part_number, brand, selling_price, quantity
    FROM products
    WHERE quantity > 0
    ORDER BY product_name ASC
")->fetchAll(PDO::FETCH_ASSOC);

// Customers and outstanding balances
$customers = [];

try {
    $customers = $pdo->query("
        SELECT c.id, c.name, c.phone,
            (
                COALESCE((SELECT SUM(s.total_amount - s.paid_amount)
                          FROM sales s WHERE s.customer_id = c.id), 0)
              - COALESCE((SELECT SUM(p.amount)
                          FROM customer_payments p WHERE p.customer_id = c.id), 0)
              - COALESCE((SELECT SUM(r.account_adjust)
                          FROM sale_returns r
                          JOIN sales s2 ON s2.id = r.sale_id
                          WHERE s2.customer_id = c.id), 0)
            ) AS balance
        FROM customers c
        ORDER BY c.name ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $ex) {
    error_log($ex->getMessage());
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>New Sale | Maher Autos</title>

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
    --success: #059669;
    --danger: #dc2626;
    --shadow: 0 5px 25px rgba(15,35,70,.06);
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

.container {
    max-width: 1250px;
    margin: auto;
    padding: 30px;
}

/* Header */
.header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    margin-bottom: 28px;
}

.header h1 {
    font-size: 25px;
    font-weight: 800;
    letter-spacing: -.5px;
}

.header p {
    color: var(--muted);
    font-size: 13px;
    margin-top: 7px;
}

.back-btn {
    text-decoration: none;
    color: var(--primary);
    background: white;
    border: 1px solid var(--border);
    border-radius: 10px;
    padding: 12px 17px;
    font-size: 12px;
    font-weight: 700;
    transition: .2s;
}

.back-btn:hover {
    background: var(--primary-light);
    border-color: #b9d0ff;
}

/* Cards */
.card {
    background: white;
    border: 1px solid var(--border);
    border-radius: 16px;
    padding: 25px;
    box-shadow: var(--shadow);
    margin-bottom: 22px;
}

.card-heading {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    margin-bottom: 22px;
}

.card-heading h2 {
    font-size: 17px;
    font-weight: 800;
}

.card-heading span {
    color: var(--muted);
    font-size: 12px;
}

/* Messages */
.message {
    padding: 16px 18px;
    border-radius: 11px;
    margin-bottom: 20px;
    font-size: 13px;
    line-height: 1.6;
}

.success {
    background: #ecfdf5;
    color: #047857;
    border: 1px solid #a7f3d0;
}

.error {
    background: #fef2f2;
    color: #b91c1c;
    border: 1px solid #fecaca;
}

.message a {
    display: inline-block;
    margin-left: 10px;
    color: inherit;
    font-weight: 800;
}

/* Customer section */
.top-row {
    display: grid;
    grid-template-columns: 1.2fr 1fr 1.2fr;
    gap: 14px;
    margin-bottom: 14px;
}

.field {
    width: 100%;
    min-width: 0;
}

.field label {
    display: block;
    font-size: 12px;
    font-weight: 700;
    color: #475569;
    margin-bottom: 8px;
}

.field input,
.field select {
    width: 100%;
    padding: 13px 14px;
    background: #fbfcff;
    border: 1px solid #dfe6f0;
    border-radius: 9px;
    color: var(--text);
    font-family: inherit;
    font-size: 12px;
    outline: none;
    transition: .2s;
}

.field input:focus,
.field select:focus {
    border-color: var(--primary);
    background: white;
    box-shadow: 0 0 0 3px rgba(37,99,235,.09);
}

.hint {
    font-size: 11px;
    color: var(--muted);
    margin-top: 12px;
}

.hint a {
    color: var(--primary);
    text-decoration: none;
    font-weight: 700;
}

/* Product table */
.table-wrap {
    width: 100%;
    overflow-x: auto;
    border: 1px solid var(--border);
    border-radius: 11px;
}

table {
    width: 100%;
    min-width: 750px;
    border-collapse: collapse;
}

thead {
    background: #f8faff;
}

th {
    color: #64748b;
    font-size: 11px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: .5px;
    text-align: left;
    padding: 15px 14px;
}

td {
    padding: 14px;
    border-top: 1px solid var(--border);
    font-size: 12px;
    color: #475569;
}

tbody tr:hover {
    background: #fafcff;
}

.product-name {
    color: var(--text);
    font-weight: 700;
}

.price {
    color: var(--primary);
    font-weight: 700;
}

.stock-badge {
    display: inline-block;
    padding: 5px 9px;
    background: #eff6ff;
    color: #2563eb;
    border-radius: 6px;
    font-size: 11px;
    font-weight: 700;
}

.qty-input {
    width: 78px;
    padding: 9px;
    border: 1px solid #dfe6f0;
    background: white;
    border-radius: 8px;
    outline: none;
    font-family: inherit;
    font-size: 12px;
}

.qty-input:focus {
    border-color: var(--primary);
    box-shadow: 0 0 0 3px rgba(37,99,235,.08);
}

.empty-row {
    text-align: center;
    padding: 35px;
    color: var(--muted);
}

/* Payment */
.payment-section {
    margin-top: 25px;
    padding: 20px;
    background: #f8faff;
    border: 1px solid var(--border);
    border-radius: 12px;
}

.payment-heading {
    font-size: 14px;
    font-weight: 800;
    margin-bottom: 17px;
}

.check-row {
    display: flex;
    align-items: center;
    gap: 10px;
    font-size: 12px;
    font-weight: 600;
    color: #475569;
}

.check-row input {
    width: 17px;
    height: 17px;
    accent-color: var(--primary);
}

#paidWrap {
    display: none;
    margin-top: 18px;
    max-width: 320px;
}

#paidWrap label {
    display: block;
    font-size: 12px;
    font-weight: 700;
    margin-bottom: 8px;
}

#paidWrap input {
    width: 100%;
    padding: 12px;
    border: 1px solid #dfe6f0;
    border-radius: 8px;
    font-family: inherit;
    outline: none;
}

#paidWrap input:focus {
    border-color: var(--primary);
}

#dueLine {
    color: var(--danger);
    font-size: 13px;
    margin-top: 14px;
}

.due-value {
    font-weight: 800;
}

/* Total */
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
    font-size: 12px;
    font-weight: 700;
}

.total-amount {
    display: block;
    color: var(--primary);
    font-size: 28px;
    font-weight: 800;
    margin-top: 6px;
}

.primary-btn {
    background: var(--primary);
    color: white;
    border: none;
    padding: 14px 25px;
    border-radius: 9px;
    font-family: inherit;
    font-size: 13px;
    font-weight: 800;
    cursor: pointer;
    transition: .2s;
}

.primary-btn:hover {
    background: var(--primary-dark);
    transform: translateY(-2px);
    box-shadow: 0 7px 17px rgba(37,99,235,.2);
}

.primary-btn:disabled {
    opacity: .6;
    cursor: not-allowed;
    transform: none;
}

@media(max-width: 850px) {
    .top-row {
        grid-template-columns: 1fr 1fr;
    }

    .top-row .field:last-child {
        grid-column: 1 / -1;
    }
}

@media(max-width: 600px) {
    .container {
        padding: 18px 13px;
    }

    .header {
        align-items: flex-start;
        flex-direction: column;
    }

    .header h1 {
        font-size: 21px;
    }

    .card {
        padding: 17px;
    }

    .top-row {
        grid-template-columns: 1fr;
    }

    .top-row .field:last-child {
        grid-column: auto;
    }

    .total-bar {
        align-items: stretch;
        flex-direction: column;
    }

    .primary-btn {
        width: 100%;
    }

    .total-amount {
        font-size: 24px;
    }
}
</style>
</head>

<body>

<div class="container">

    <!-- Header -->
    <header class="header">
        <div>
            <h1>New Sale</h1>
            <p>Create a new bill and manage customer payments.</p>
        </div>

        <a href="dashboard.php" class="back-btn">
            ← Back to Dashboard
        </a>
    </header>

    <?php if ($message): ?>
        <div class="message <?= e($messageType) ?>">
            <?= e($message) ?>

            <?php if ($receiptLink !== ''): ?>
                <a href="<?= e($receiptLink) ?>">
                    View / Print Receipt →
                </a>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <form method="POST" id="saleForm">

        <input type="hidden" name="csrf_token"
               value="<?= e($_SESSION['csrf_token']) ?>">

        <!-- Customer Information -->
        <section class="card">

            <div class="card-heading">
                <h2>Customer Information</h2>
                <span>Step 01</span>
            </div>

            <div class="top-row">

                <div class="field">
                    <label>Select Customer</label>

                    <select name="customer_id" id="customerSelect">
                        <option value="0">Walk-in customer (udhaar nahi)</option>

                        <?php foreach ($customers as $c): ?>
                            <?php $bal = round((float)$c['balance'], 2); ?>

                            <option value="<?= e($c['id']) ?>">
                                <?= e($c['name']) ?>
                                <?= !empty($c['phone']) ? ' - ' . e($c['phone']) : '' ?>
                                <?= $bal > 0.005 ? ' (baqi ' . e(number_format($bal, 2)) . ')' : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="field">
                    <label>Walk-in Customer Name</label>

                    <input type="text"
                           name="customer_name"
                           maxlength="100"
                           placeholder="Optional customer name">
                </div>

                <div class="field">
                    <label>Search Products</label>

                    <input type="text"
                           id="filter"
                           placeholder="Name, part number, brand...">
                </div>

            </div>

            <p class="hint">
                New customer chahiye?
                <a href="../customers/index.php">Add Customer →</a>
            </p>

        </section>

        <!-- Products -->
        <section class="card">

            <div class="card-heading">
                <h2>Select Products</h2>
                <span>Step 02</span>
            </div>

            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Product Name</th>
                            <th>Part Number</th>
                            <th>Brand</th>
                            <th>Selling Price</th>
                            <th>Stock</th>
                            <th>Quantity</th>
                        </tr>
                    </thead>

                    <tbody id="productRows">

                    <?php if (count($products) > 0): ?>

                        <?php foreach ($products as $p): ?>

                            <tr data-search="<?= e(strtolower(
                                $p['product_name'] . ' ' .
                                $p['part_number'] . ' ' .
                                $p['brand']
                            )) ?>">

                                <td class="product-name">
                                    <?= e($p['product_name']) ?>
                                </td>

                                <td><?= e($p['part_number'] ?? '-') ?></td>

                                <td><?= e($p['brand'] ?? '-') ?></td>

                                <td class="price">
                                    Rs. <?= e(number_format((float)$p['selling_price'], 2)) ?>
                                </td>

                                <td>
                                    <span class="stock-badge">
                                        <?= e($p['quantity']) ?> Available
                                    </span>
                                </td>

                                <td>
                                    <input type="number"
                                           class="qty-input"
                                           name="qty[<?= e($p['id']) ?>]"
                                           data-price="<?= e($p['selling_price']) ?>"
                                           min="0"
                                           max="<?= e($p['quantity']) ?>"
                                           step="1"
                                           value="0">
                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <tr>
                            <td colspan="6" class="empty-row">
                                No products available in stock.
                            </td>
                        </tr>

                    <?php endif; ?>

                    </tbody>
                </table>
            </div>

            <!-- Payment -->
            <div class="payment-section">

                <div class="payment-heading">
                    Payment Information
                </div>

                <div class="check-row">
                    <input type="checkbox"
                           name="pay_full"
                           value="1"
                           id="payFull"
                           checked>

                    <label for="payFull">
                        Full payment received
                    </label>
                </div>

                <div id="paidWrap">

                    <label for="paidInput">
                        Amount Received (Rs.)
                    </label>

                    <input type="number"
                           name="paid"
                           id="paidInput"
                           min="0"
                           step="0.01"
                           value="0">

                    <p class="hint">
                        Remaining amount customer ke udhaar mein add hoga.
                    </p>

                </div>

                <div id="dueLine" style="display:none;">
                    Remaining Due:
                    <span class="due-value" id="dueAmount">0.00</span>
                </div>

            </div>

            <!-- Total -->
            <div class="total-bar">

                <div>
                    <span class="total-label">Grand Total</span>

                    <strong class="total-amount">
                        Rs. <span id="grandTotal">0.00</span>
                    </strong>
                </div>

                <button type="submit" class="primary-btn">
                    Save Sale & Generate Bill →
                </button>

            </div>

        </section>

    </form>

</div>

<script>
const filter = document.getElementById('filter');
const rows = document.querySelectorAll('#productRows tr[data-search]');
const inputs = document.querySelectorAll('.qty-input');
const totalEl = document.getElementById('grandTotal');

const payFull = document.getElementById('payFull');
const paidWrap = document.getElementById('paidWrap');
const paidInput = document.getElementById('paidInput');
const dueLine = document.getElementById('dueLine');
const dueEl = document.getElementById('dueAmount');
const customerSelect = document.getElementById('customerSelect');

let currentTotal = 0;

function fmt(n) {
    return n.toLocaleString(undefined, {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2
    });
}

// Product search
filter.addEventListener('input', () => {
    const term = filter.value.trim().toLowerCase();

    rows.forEach(row => {
        row.style.display =
            row.dataset.search.includes(term) ? '' : 'none';
    });
});

// Calculate remaining due
function updateDue() {
    if (payFull.checked) {
        dueLine.style.display = 'none';
        return;
    }

    const paid = parseFloat(paidInput.value) || 0;
    const due = Math.max(0, currentTotal - paid);

    dueEl.textContent = fmt(due);
    dueLine.style.display = due > 0 ? 'block' : 'none';
}

// Calculate bill total
function updateTotal() {
    let total = 0;

    inputs.forEach(input => {
        const qty = parseInt(input.value, 10);
        const price = parseFloat(input.dataset.price);

        if (qty > 0 && price >= 0) {
            total += qty * price;
        }
    });

    currentTotal = total;
    totalEl.textContent = fmt(total);

    updateDue();
}

// Payment checkbox
payFull.addEventListener('change', () => {
    paidWrap.style.display = payFull.checked ? 'none' : 'block';
    updateDue();
});

// Payment amount
paidInput.addEventListener('input', updateDue);

// Quantity changes
inputs.forEach(input => {
    input.addEventListener('input', updateTotal);
});

// Final form validation
document.getElementById('saleForm').addEventListener('submit', (event) => {

    if (!payFull.checked) {
        const paid = parseFloat(paidInput.value);

        if (isNaN(paid) || paid < 0 || paid > currentTotal) {
            alert('Payment amount sahi enter karein.');
            event.preventDefault();
            return;
        }

        if (currentTotal - paid > 0 && customerSelect.value === '0') {
            alert('Udhaar ke liye pehle customer select karein.');
            event.preventDefault();
            return;
        }
    }

    if (currentTotal <= 0) {
        alert('Kam az kam ek product ki quantity enter karein.');
        event.preventDefault();
    }
});
</script>

</body>
</html>
