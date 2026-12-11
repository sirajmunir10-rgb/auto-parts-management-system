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

$saleId = (int)($_GET['id'] ?? $_POST['id'] ?? 0);

$stmt = $pdo->prepare("
    SELECT s.id, s.customer_id, s.customer_name, s.total_amount, s.paid_amount,
           s.created_at, u.name AS shopkeeper_name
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

$message = '';
$messageType = '';

if (isset($_GET['done'])) {
    $returnId = (int)$_GET['done'];

    $q = $pdo->prepare("
        SELECT total_refund, account_adjust FROM sale_returns
        WHERE id = ? AND sale_id = ? LIMIT 1
    ");
    $q->execute([$returnId, $saleId]);
    $done = $q->fetch(PDO::FETCH_ASSOC);

    if ($done) {
        $adjust = (float)$done['account_adjust'];
        $cash = (float)$done['total_refund'] - $adjust;

        $message = "Return #" . $returnId . " ho gaya. Refund: "
                 . number_format((float)$done['total_refund'], 2);

        if ($adjust > 0) {
            $message .= " (udhaar se kata: " . number_format($adjust, 2)
                      . ", cash wapas: " . number_format($cash, 2) . ")";
        }

        $message .= ". Stock wapas barh gaya.";
        $messageType = "success";
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        exit("Invalid request!");
    }

    $reason = trim($_POST['reason'] ?? '');
    $qtyInput = $_POST['qty'] ?? [];

    try {

        if (!is_array($qtyInput)) {
            throw new Exception("Invalid data.");
        }

        if (mb_strlen($reason) > 200) {
            throw new Exception("Reason 200 characters se chhota hona chahiye.");
        }

        $wanted = [];
        foreach ($qtyInput as $saleItemId => $qty) {
            $saleItemId = (int)$saleItemId;
            $qty = filter_var($qty, FILTER_VALIDATE_INT);

            if ($saleItemId > 0 && $qty !== false && $qty > 0) {
                $wanted[$saleItemId] = $qty;
            }
        }

        if (count($wanted) === 0) {
            throw new Exception("Kam az kam ek item ki return quantity daalein.");
        }

        $pdo->beginTransaction();

        // Is bill ke items lock karein, taake do return ek saath na ho sakein
        $lock = $pdo->prepare("
            SELECT si.id, si.product_id, si.product_name, si.quantity,
                   si.unit_price, si.purchase_price,
                   COALESCE((
                       SELECT SUM(ri.quantity)
                       FROM sale_return_items ri
                       WHERE ri.sale_item_id = si.id
                   ), 0) AS returned
            FROM sale_items si
            WHERE si.sale_id = ?
            FOR UPDATE
        ");
        $lock->execute([$saleId]);

        $itemsById = [];
        foreach ($lock->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $itemsById[(int)$row['id']] = $row;
        }

        $total = 0;
        $rows = [];

        foreach ($wanted as $saleItemId => $qty) {

            if (!isset($itemsById[$saleItemId])) {
                throw new Exception("Item is bill ka nahi hai.");
            }

            $item = $itemsById[$saleItemId];
            $available = (int)$item['quantity'] - (int)$item['returned'];

            if ($qty > $available) {
                throw new Exception(
                    $item['product_name'] . ": zyada se zyada "
                    . $available . " wapas ho sakte hain."
                );
            }

            $refund = (float)$item['unit_price'] * $qty;
            $total += $refund;

            $rows[] = [
                'sale_item_id' => $saleItemId,
                'product_id' => (int)$item['product_id'],
                'name' => $item['product_name'],
                'qty' => $qty,
                'unit_price' => (float)$item['unit_price'],
                'purchase_price' => (float)$item['purchase_price'],
                'refund' => $refund
            ];
        }

        $total = round($total, 2);

        // Agar bill par udhaar tha to refund pehle udhaar se katega
        $saleLock = $pdo->prepare("
            SELECT customer_id, total_amount, paid_amount
            FROM sales WHERE id = ? FOR UPDATE
        ");
        $saleLock->execute([$saleId]);
        $saleRow = $saleLock->fetch(PDO::FETCH_ASSOC);

        $creditPortion = !empty($saleRow['customer_id'])
            ? max(0, round((float)$saleRow['total_amount'] - (float)$saleRow['paid_amount'], 2))
            : 0;

        $adjStmt = $pdo->prepare("
            SELECT COALESCE(SUM(account_adjust), 0)
            FROM sale_returns WHERE sale_id = ?
        ");
        $adjStmt->execute([$saleId]);
        $alreadyAdjusted = (float)$adjStmt->fetchColumn();

        $accountAdjust = round(min($total, max(0, $creditPortion - $alreadyAdjusted)), 2);
        $cashRefund = round($total - $accountAdjust, 2);

        $insertReturn = $pdo->prepare("
            INSERT INTO sale_returns
            (sale_id, returned_by, total_refund, account_adjust, reason)
            VALUES (?, ?, ?, ?, ?)
        ");
        $insertReturn->execute([
            $saleId,
            (int)$_SESSION['user_id'],
            $total,
            $accountAdjust,
            $reason !== '' ? $reason : null
        ]);

        $returnId = (int)$pdo->lastInsertId();

        $insertItem = $pdo->prepare("
            INSERT INTO sale_return_items
            (return_id, sale_item_id, product_id, product_name, quantity,
             unit_price, purchase_price, refund_amount)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");

        $restock = $pdo->prepare("
            UPDATE products SET quantity = quantity + ? WHERE id = ?
        ");

        foreach ($rows as $r) {
            $insertItem->execute([
                $returnId, $r['sale_item_id'], $r['product_id'], $r['name'],
                $r['qty'], $r['unit_price'], $r['purchase_price'], $r['refund']
            ]);
            $restock->execute([$r['qty'], $r['product_id']]);
        }

        $pdo->commit();

        log_activity(
            $pdo,
            'SALE_RETURN',
            'Bill #' . $saleId . ', return #' . $returnId
            . ', refund ' . number_format($total, 2)
            . ($accountAdjust > 0
                ? ' (udhaar se kata ' . number_format($accountAdjust, 2)
                  . ', cash ' . number_format($cashRefund, 2) . ')'
                : '')
        );

        header("Location: return_sale.php?id=" . $saleId . "&done=" . $returnId);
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

// Bill ke items aur ab tak kitna return hua
$itemsStmt = $pdo->prepare("
    SELECT si.id, si.product_name, si.quantity, si.unit_price,
           COALESCE((
               SELECT SUM(ri.quantity)
               FROM sale_return_items ri
               WHERE ri.sale_item_id = si.id
           ), 0) AS returned
    FROM sale_items si
    WHERE si.sale_id = ?
    ORDER BY si.id ASC
");
$itemsStmt->execute([$saleId]);
$items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

$retStmt = $pdo->prepare("
    SELECT id, total_refund, account_adjust, reason, created_at
    FROM sale_returns
    WHERE sale_id = ?
    ORDER BY id DESC
");
$retStmt->execute([$saleId]);
$returns = $retStmt->fetchAll(PDO::FETCH_ASSOC);

$anyReturnable = false;
foreach ($items as $it) {
    if ((int)$it['quantity'] - (int)$it['returned'] > 0) {
        $anyReturnable = true;
        break;
    }
}

// Is bill ka udhaar (sirf customer wale bill par)
$billDue = !empty($sale['customer_id'])
    ? max(0, round((float)$sale['total_amount'] - (float)$sale['paid_amount'], 2))
    : 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Return Bill #<?= e($sale['id']) ?> | Auto Parts</title>

<style>
* { margin: 0; padding: 0; box-sizing: border-box; }

body {
    font-family: 'Segoe UI', Arial, sans-serif;
    background: #0b0b0b;
    color: white;
    padding: 30px;
}

.container { max-width: 950px; margin: auto; }

.header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 30px;
    gap: 15px;
}

h1, h2 { color: #d6b56d; }

h2 { font-size: 20px; margin-bottom: 15px; }

.back-btn {
    color: #d6b56d;
    text-decoration: none;
    border: 1px solid #59482a;
    padding: 10px 15px;
    border-radius: 7px;
}

.card {
    background: #171411;
    border: 1px solid #443821;
    border-radius: 12px;
    padding: 25px;
    margin-bottom: 25px;
}

.meta { color: #cfc6b0; line-height: 1.8; }
.meta strong { color: #d6b56d; }

.notice {
    margin-top: 14px;
    padding: 12px;
    background: #43391a;
    color: #e2c17c;
    border-radius: 7px;
    font-size: 14px;
}

.table-wrap { overflow-x: auto; }

table { width: 100%; border-collapse: collapse; min-width: 640px; }

th, td { padding: 13px; text-align: left; border-bottom: 1px solid #403728; }

th { color: #d6b56d; }

.qty-input, .reason-input {
    padding: 10px;
    background: #0d0c0b;
    border: 1px solid #49402f;
    border-radius: 6px;
    color: white;
}

.qty-input { width: 90px; }
.reason-input { width: 100%; }

.qty-input:focus, .reason-input:focus {
    outline: none;
    border-color: #d6b56d;
}

.qty-input:disabled { opacity: 0.4; }

.field { margin-top: 20px; }
.field label { display: block; color: #d6b56d; margin-bottom: 8px; }

.refund-bar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-top: 20px;
    gap: 15px;
    flex-wrap: wrap;
}

.refund-bar strong { color: #d6b56d; font-size: 22px; }

.primary-btn {
    background: #d6b56d;
    color: #111;
    border: none;
    padding: 13px 24px;
    border-radius: 7px;
    font-weight: bold;
    cursor: pointer;
}

.message { padding: 13px; margin-bottom: 20px; border-radius: 7px; }
.success { background: #12351d; color: #65d982; }
.error { background: #451b20; color: #ff8992; }

.muted { color: #9a8d72; }

@media(max-width: 650px) {
    body { padding: 15px; }
    .header { align-items: flex-start; flex-direction: column; }
}
</style>
</head>

<body>
<div class="container">

    <div class="header">
        <h1>Return - Bill #<?= e($sale['id']) ?></h1>
        <a href="sales.php" class="back-btn">Back to Sales</a>
    </div>

    <?php if ($message): ?>
        <div class="message <?= e($messageType) ?>">
            <?= e($message) ?>
        </div>
    <?php endif; ?>

    <section class="card">
        <div class="meta">
            Date: <strong><?= e(date('d M Y, h:i A', strtotime($sale['created_at']))) ?></strong><br>
            Customer: <strong><?= e($sale['customer_name'] ?? 'Walk-in') ?></strong><br>
            Shopkeeper: <strong><?= e($sale['shopkeeper_name'] ?? '-') ?></strong><br>
            Bill Total: <strong><?= e(number_format((float)$sale['total_amount'], 2)) ?></strong>
            <?php if ($billDue > 0): ?>
                <br>Mile: <strong><?= e(number_format((float)$sale['paid_amount'], 2)) ?></strong>
                | Udhaar tha: <strong><?= e(number_format($billDue, 2)) ?></strong>
            <?php endif; ?>
        </div>

        <?php if ($billDue > 0): ?>
            <div class="notice">
                Is bill par udhaar tha, is liye return ki raqam pehle customer ke udhaar se kategi.
                Jo raqam udhaar se zyada ho wo cash wapas hogi.
            </div>
        <?php endif; ?>
    </section>

    <form method="POST" class="card" id="returnForm">

        <h2>Return Items</h2>

        <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
        <input type="hidden" name="id" value="<?= e($saleId) ?>">

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Product</th>
                        <th>Price</th>
                        <th>Sold</th>
                        <th>Already Returned</th>
                        <th>Return Qty</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($items as $it): ?>
                    <?php $available = (int)$it['quantity'] - (int)$it['returned']; ?>
                    <tr>
                        <td><?= e($it['product_name']) ?></td>
                        <td><?= e(number_format((float)$it['unit_price'], 2)) ?></td>
                        <td><?= e($it['quantity']) ?></td>
                        <td><?= e($it['returned']) ?></td>
                        <td>
                            <input type="number" class="qty-input"
                                   name="qty[<?= e($it['id']) ?>]"
                                   data-price="<?= e($it['unit_price']) ?>"
                                   min="0" max="<?= e($available) ?>"
                                   step="1" value="0"
                                   <?= $available <= 0 ? 'disabled' : '' ?>>
                            <?php if ($available <= 0): ?>
                                <span class="muted">poora return ho chuka</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <?php if ($anyReturnable): ?>

            <div class="field">
                <label>Reason (Optional)</label>
                <input type="text" name="reason" maxlength="200" class="reason-input"
                       placeholder="Jaise: galat part, kharab piece, customer ne wapas kiya...">
            </div>

            <div class="refund-bar">
                <div>Refund: <strong id="refundTotal">0.00</strong></div>
                <button type="submit" class="primary-btn"
                        onclick="return confirm('Return process karna hai? Stock wapas barh jayega.');">
                    Process Return
                </button>
            </div>

        <?php else: ?>

            <p class="muted" style="margin-top:20px;">
                Is bill ka saara saman wapas ho chuka hai.
            </p>

        <?php endif; ?>

    </form>

    <?php if (count($returns) > 0): ?>
    <section class="card">
        <h2>Pichle Returns</h2>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Return #</th>
                        <th>Date</th>
                        <th>Refund</th>
                        <th>Udhaar se kata</th>
                        <th>Cash wapas</th>
                        <th>Reason</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($returns as $r): ?>
                    <tr>
                        <td><?= e($r['id']) ?></td>
                        <td><?= e(date('d M Y, h:i A', strtotime($r['created_at']))) ?></td>
                        <td><?= e(number_format((float)$r['total_refund'], 2)) ?></td>
                        <td><?= e(number_format((float)$r['account_adjust'], 2)) ?></td>
                        <td><?= e(number_format((float)$r['total_refund'] - (float)$r['account_adjust'], 2)) ?></td>
                        <td><?= e($r['reason'] ?? '-') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
    <?php endif; ?>

</div>

<script>
const inputs = document.querySelectorAll('.qty-input');
const totalEl = document.getElementById('refundTotal');

function updateRefund() {
    if (!totalEl) return;
    let total = 0;
    inputs.forEach(input => {
        const qty = parseInt(input.value, 10);
        const price = parseFloat(input.dataset.price);
        if (qty > 0 && price >= 0) {
            total += qty * price;
        }
    });
    totalEl.textContent = total.toLocaleString(undefined, {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2
    });
}

inputs.forEach(input => input.addEventListener('input', updateRefund));
</script>
</body>
</html>