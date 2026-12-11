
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

$saleId = (int)($_GET['id'] ?? 0);

if ($saleId <= 0) {
    http_response_code(400);
    exit("Invalid receipt ID.");
}

$stmt = $pdo->prepare("
    SELECT
        s.id,
        s.customer_id,
        s.customer_name,
        s.total_amount,
        s.paid_amount,
        s.created_at,
        s.shopkeeper_id,
        u.name AS shopkeeper_name
    FROM sales s
    LEFT JOIN users u ON u.id = s.shopkeeper_id
    WHERE s.id = ?
    LIMIT 1
");

$stmt->execute([$saleId]);
$sale = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$sale) {
    http_response_code(404);
    exit("Sale not found.");
}

// Shopkeeper sirf apni receipt dekh sakta hai
if (
    $role === 'shopkeeper' &&
    (int)$sale['shopkeeper_id'] !== (int)$_SESSION['user_id']
) {
    http_response_code(403);
    exit("Access Denied!");
}

// Sale items
$itemsStmt = $pdo->prepare("
    SELECT product_name, quantity, unit_price, subtotal
    FROM sale_items
    WHERE sale_id = ?
    ORDER BY id ASC
");

$itemsStmt->execute([$saleId]);
$items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

// Shop settings
$shop = [
    'shop_name' => 'Maher Autos',
    'address' => '',
    'phone' => '',
    'receipt_footer' => 'Shukriya! Dobara tashreef layein.'
];

try {
    $row = $pdo->query("
        SELECT shop_name, address, phone, receipt_footer
        FROM shop_settings
        WHERE id = 1
        LIMIT 1
    ")->fetch(PDO::FETCH_ASSOC);

    if ($row) {
        $shop = array_merge($shop, $row);
    }

} catch (PDOException $ex) {
    error_log($ex->getMessage());
}

// Payment calculation
$billTotal = (float)$sale['total_amount'];
$paidAmount = (float)$sale['paid_amount'];
$billDue = round($billTotal - $paidAmount, 2);

$backUrl = $role === 'owner'
    ? '../admin/sales.php'
    : 'sales.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>
Receipt #<?= e($sale['id']) ?> | <?= e($shop['shop_name']) ?>
</title>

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
    padding: 35px 15px;
}

/* Actions */
.actions {
    max-width: 520px;
    margin: 0 auto 20px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
}

.action-left {
    display: flex;
    gap: 10px;
}

.btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 7px;
    padding: 12px 18px;
    border-radius: 9px;
    border: none;
    text-decoration: none;
    font-family: inherit;
    font-size: 12px;
    font-weight: 700;
    cursor: pointer;
    transition: .2s;
}

.btn-primary {
    background: var(--primary);
    color: white;
}

.btn-primary:hover {
    background: var(--primary-dark);
}

.btn-outline {
    background: white;
    color: var(--text);
    border: 1px solid var(--border);
}

.btn-outline:hover {
    background: var(--primary-light);
    color: var(--primary);
}

/* Receipt */
.receipt {
    width: 100%;
    max-width: 520px;
    margin: auto;
    background: white;
    border: 1px solid var(--border);
    border-radius: 16px;
    padding: 35px;
    box-shadow: 0 10px 40px rgba(15,35,70,.08);
}

/* Shop Header */
.shop-header {
    text-align: center;
    padding-bottom: 23px;
    border-bottom: 2px dashed #dce3ed;
}

.shop-logo {
    width: 52px;
    height: 52px;
    margin: 0 auto 12px;
    background: var(--primary-light);
    color: var(--primary);
    border-radius: 14px;
    display: grid;
    place-items: center;
    font-size: 25px;
    font-weight: 800;
}

.shop-header h1 {
    font-size: 23px;
    font-weight: 800;
    letter-spacing: -.5px;
}

.shop-info {
    color: var(--muted);
    font-size: 11px;
    line-height: 1.8;
    margin-top: 9px;
}

.receipt-label {
    display: inline-block;
    margin-top: 14px;
    padding: 7px 15px;
    border-radius: 30px;
    background: var(--primary-light);
    color: var(--primary);
    font-size: 10px;
    font-weight: 800;
    letter-spacing: 1px;
    text-transform: uppercase;
}

/* Receipt Details */
.receipt-details {
    padding: 22px 0;
    border-bottom: 2px dashed #dce3ed;
}

.receipt-number {
    background: #f8faff;
    border: 1px solid var(--border);
    border-radius: 10px;
    padding: 13px;
    margin-bottom: 17px;
    display: flex;
    justify-content: space-between;
    align-items: center;
}

.receipt-number span {
    color: var(--muted);
    font-size: 11px;
    font-weight: 600;
}

.receipt-number strong {
    color: var(--primary);
    font-size: 15px;
}

.meta-row {
    display: flex;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 11px;
    font-size: 11px;
}

.meta-row:last-child {
    margin-bottom: 0;
}

.meta-row span {
    color: var(--muted);
}

.meta-row strong {
    text-align: right;
    color: var(--text);
    font-weight: 700;
    max-width: 65%;
    overflow-wrap: anywhere;
}

/* Items */
.items-section {
    padding: 22px 0;
    border-bottom: 2px dashed #dce3ed;
}

.section-title {
    font-size: 13px;
    font-weight: 800;
    margin-bottom: 15px;
}

table {
    width: 100%;
    border-collapse: collapse;
}

thead {
    background: #f8faff;
}

th {
    color: #64748b;
    padding: 11px 7px;
    text-align: left;
    font-size: 9px;
    text-transform: uppercase;
    letter-spacing: .4px;
    font-weight: 800;
}

td {
    padding: 12px 7px;
    border-bottom: 1px solid #edf1f7;
    font-size: 10px;
    color: #475569;
    vertical-align: top;
}

td:first-child {
    color: var(--text);
    font-weight: 700;
    max-width: 130px;
    overflow-wrap: anywhere;
}

th:nth-child(n+2),
td:nth-child(n+2) {
    text-align: right;
    white-space: nowrap;
}

/* Totals */
.summary {
    padding-top: 22px;
}

.summary-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    margin-bottom: 13px;
    font-size: 12px;
}

.summary-row span:first-child {
    color: var(--muted);
}

.summary-row strong {
    color: var(--text);
    font-weight: 700;
}

.grand-total {
    background: var(--primary-light);
    padding: 16px;
    border-radius: 10px;
    margin: 17px 0;
}

.grand-total span {
    color: var(--primary-dark);
    font-size: 12px;
    font-weight: 700;
}

.grand-total strong {
    color: var(--primary-dark);
    font-size: 22px;
    font-weight: 800;
}

.payment-status {
    padding-top: 5px;
}

.paid {
    color: var(--success) !important;
}

.due {
    color: var(--danger) !important;
    font-weight: 800 !important;
}

/* Footer */
.receipt-footer {
    text-align: center;
    border-top: 2px dashed #dce3ed;
    margin-top: 24px;
    padding-top: 22px;
}

.thanks {
    font-size: 12px;
    font-weight: 700;
    color: var(--text);
    line-height: 1.7;
}

.footer-small {
    color: var(--muted);
    font-size: 9px;
    margin-top: 9px;
}

/* Responsive */
@media(max-width: 550px) {
    body {
        padding: 15px 8px;
    }

    .receipt {
        padding: 22px 16px;
        border-radius: 12px;
    }

    .shop-header h1 {
        font-size: 20px;
    }

    .actions {
        flex-wrap: wrap;
    }

    .btn {
        padding: 11px 13px;
    }

    .meta-row {
        font-size: 10px;
    }

    th {
        font-size: 8px;
        padding: 9px 4px;
    }

    td {
        font-size: 9px;
        padding: 10px 4px;
    }
}

/* Print */
@media print {
    @page {
        margin: 8mm;
    }

    body {
        background: white;
        padding: 0;
        color: black;
    }

    .actions {
        display: none !important;
    }

    .receipt {
        max-width: 100%;
        width: 100%;
        padding: 10px;
        border: none;
        border-radius: 0;
        box-shadow: none;
    }

    .shop-logo {
        print-color-adjust: exact;
        -webkit-print-color-adjust: exact;
    }

    .receipt-label,
    .grand-total,
    .receipt-number,
    thead {
        print-color-adjust: exact;
        -webkit-print-color-adjust: exact;
    }

    .receipt-footer {
        break-inside: avoid;
    }
}
</style>

</head>

<body>

<!-- Action Buttons -->
<div class="actions">

    <div class="action-left">

        <button class="btn btn-primary" onclick="window.print()">
            Print Receipt
        </button>

        <a href="<?= e($backUrl) ?>" class="btn btn-outline">
            ← Back
        </a>

    </div>

</div>

<!-- Receipt -->
<div class="receipt">

    <!-- Shop Information -->
    <header class="shop-header">

        <div class="shop-logo">M</div>

        <h1><?= e($shop['shop_name']) ?></h1>

        <div class="shop-info">

            <?php if (!empty($shop['address'])): ?>
                <div><?= e($shop['address']) ?></div>
            <?php endif; ?>

            <?php if (!empty($shop['phone'])): ?>
                <div>Phone: <?= e($shop['phone']) ?></div>
            <?php endif; ?>

        </div>

        <div class="receipt-label">
            Sales Receipt
        </div>

    </header>

    <!-- Receipt Information -->
    <section class="receipt-details">

        <div class="receipt-number">
            <span>RECEIPT NUMBER</span>
            <strong>#<?= e($sale['id']) ?></strong>
        </div>

        <div class="meta-row">
            <span>Date & Time</span>

            <strong>
                <?= e(date(
                    'd M Y, h:i A',
                    strtotime($sale['created_at'])
                )) ?>
            </strong>
        </div>

        <div class="meta-row">
            <span>Customer</span>

            <strong>
                <?= e(
                    !empty($sale['customer_name'])
                    ? $sale['customer_name']
                    : 'Walk-in Customer'
                ) ?>
            </strong>
        </div>

        <div class="meta-row">
            <span>Served By</span>

            <strong>
                <?= e($sale['shopkeeper_name'] ?? '-') ?>
            </strong>
        </div>

    </section>

    <!-- Product Items -->
    <section class="items-section">

        <h3 class="section-title">
            Purchased Items
        </h3>

        <table>

            <thead>
                <tr>
                    <th>Item</th>
                    <th>Qty</th>
                    <th>Price</th>
                    <th>Total</th>
                </tr>
            </thead>

            <tbody>

            <?php if (count($items) > 0): ?>

                <?php foreach ($items as $item): ?>

                    <tr>

                        <td>
                            <?= e($item['product_name']) ?>
                        </td>

                        <td>
                            <?= e($item['quantity']) ?>
                        </td>

                        <td>
                            <?= e(number_format(
                                (float)$item['unit_price'],
                                2
                            )) ?>
                        </td>

                        <td>
                            <?= e(number_format(
                                (float)$item['subtotal'],
                                2
                            )) ?>
                        </td>

                    </tr>

                <?php endforeach; ?>

            <?php else: ?>

                <tr>
                    <td colspan="4" style="text-align:center;">
                        No items found.
                    </td>
                </tr>

            <?php endif; ?>

            </tbody>

        </table>

    </section>

    <!-- Payment Summary -->
    <section class="summary">

        <div class="grand-total">
            <div class="summary-row">
                <span>GRAND TOTAL</span>

                <strong>
                    Rs. <?= e(number_format($billTotal, 2)) ?>
                </strong>
            </div>
        </div>

        <div class="payment-status">

            <div class="summary-row">
                <span>Paid Amount</span>

                <strong class="paid">
                    Rs. <?= e(number_format($paidAmount, 2)) ?>
                </strong>
            </div>

            <?php if ($billDue > 0): ?>

                <div class="summary-row">
                    <span>Remaining Due (Udhaar)</span>

                    <strong class="due">
                        Rs. <?= e(number_format($billDue, 2)) ?>
                    </strong>
                </div>

            <?php else: ?>

                <div class="summary-row">
                    <span>Payment Status</span>

                    <strong class="paid">
                        Fully Paid
                    </strong>
                </div>

            <?php endif; ?>

        </div>

    </section>

    <!-- Footer -->
    <footer class="receipt-footer">

        <?php if (!empty($shop['receipt_footer'])): ?>

            <p class="thanks">
                <?= e($shop['receipt_footer']) ?>
            </p>

        <?php endif; ?>

        <p class="footer-small">
            Thank you for shopping with us!
        </p>

        <p class="footer-small">
            Powered by Auto Parts Management System
        </p>

    </footer>

</div>

</body>
</html>
