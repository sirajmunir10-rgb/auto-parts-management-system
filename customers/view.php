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

// Har request par active status check
$stmt = $pdo->prepare("SELECT id, status FROM users WHERE id = ? LIMIT 1");
$stmt->execute([(int)$_SESSION['user_id']]);
$me = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$me || $me['status'] !== 'active') {
    session_unset();
    session_destroy();
    header("Location: ../auth/login.php?error=inactive");
    exit;
}

$myId = (int)$me['id'];

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);

$stmt = $pdo->prepare("
    SELECT id, name, phone, address, created_at
    FROM customers
    WHERE id = ?
    LIMIT 1
");
$stmt->execute([$id]);
$customer = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$customer) {
    http_response_code(404);
    exit("Customer not found.");
}

// Baqi udhaar = bill ka udhaar - payments - return se kata hua udhaar
function customerBalance(PDO $pdo, int $customerId): float
{
    $stmt = $pdo->prepare("
        SELECT
            COALESCE((SELECT SUM(total_amount - paid_amount)
                      FROM sales WHERE customer_id = ?), 0)
          - COALESCE((SELECT SUM(amount)
                      FROM customer_payments WHERE customer_id = ?), 0)
          - COALESCE((SELECT SUM(r.account_adjust)
                      FROM sale_returns r
                      JOIN sales s ON s.id = r.sale_id
                      WHERE s.customer_id = ?), 0) AS balance
    ");
    $stmt->execute([$customerId, $customerId, $customerId]);

    return (float)$stmt->fetchColumn();
}

$backUrl = 'index.php';
$message = '';
$messageType = '';

if (isset($_GET['paid'])) {
    $paymentId = (int)$_GET['paid'];

    $q = $pdo->prepare("
        SELECT amount FROM customer_payments
        WHERE id = ? AND customer_id = ? LIMIT 1
    ");
    $q->execute([$paymentId, $id]);
    $paidRow = $q->fetch(PDO::FETCH_ASSOC);

    if ($paidRow) {
        $message = "Payment " . number_format((float)$paidRow['amount'], 2) . " darj ho gayi.";
        $messageType = "success";
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        exit("Invalid request!");
    }

    $action = $_POST['action'] ?? '';

    try {

        if ($action === 'payment') {

            $amountInput = $_POST['amount'] ?? '';
            $note = trim($_POST['note'] ?? '');

            if (!is_numeric($amountInput) || $amountInput <= 0 || $amountInput > 10000000) {
                throw new Exception("Payment ki raqam sahi number honi chahiye.");
            }

            if (mb_strlen($note) > 200) {
                throw new Exception("Note 200 characters se chhota hona chahiye.");
            }

            $amount = round((float)$amountInput, 2);

            $pdo->beginTransaction();

            // Customer ki row lock karein, taake do payments ek saath ghalat na jayein
            $lock = $pdo->prepare("SELECT id FROM customers WHERE id = ? FOR UPDATE");
            $lock->execute([$id]);

            $balance = round(customerBalance($pdo, $id), 2);

            if ($amount > $balance + 0.004) {
                throw new Exception(
                    "Payment baqi udhaar (" . number_format(max(0, $balance), 2)
                    . ") se zyada nahi ho sakti."
                );
            }

            $insert = $pdo->prepare("
                INSERT INTO customer_payments (customer_id, amount, note, received_by)
                VALUES (?, ?, ?, ?)
            ");
            $insert->execute([
                $id,
                $amount,
                $note !== '' ? $note : null,
                $myId
            ]);

            $paymentId = (int)$pdo->lastInsertId();

            $pdo->commit();

            log_activity(
                $pdo,
                'PAYMENT_RECEIVED',
                $customer['name'] . ': ' . number_format($amount, 2) . ' wasool (baqi ' . number_format($balance - $amount, 2) . ')'
            );

            header("Location: view.php?id=" . $id . "&paid=" . $paymentId);
            exit;
        }

        elseif ($action === 'update') {

            if ($role !== 'owner') {
                http_response_code(403);
                exit("Access Denied!");
            }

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
                $check = $pdo->prepare("
                    SELECT name FROM customers WHERE phone = ? AND id <> ? LIMIT 1
                ");
                $check->execute([$phone, $id]);
                $existing = $check->fetch(PDO::FETCH_ASSOC);

                if ($existing) {
                    throw new Exception(
                        "Ye phone number pehle se '" . $existing['name'] . "' ke naam par hai."
                    );
                }
            }

            $update = $pdo->prepare("
                UPDATE customers SET name = ?, phone = ?, address = ? WHERE id = ?
            ");
            $update->execute([
                $name,
                $phone !== '' ? $phone : null,
                $address !== '' ? $address : null,
                $id
            ]);

            log_activity($pdo, 'CUSTOMER_UPDATED', $name . ' (ID ' . $id . ')');

            $customer['name'] = $name;
            $customer['phone'] = $phone !== '' ? $phone : null;
            $customer['address'] = $address !== '' ? $address : null;

            $message = "Customer ki details update ho gayin.";
            $messageType = "success";
        }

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

$balance = round(customerBalance($pdo, $id), 2);

// Khata: bills, payments aur returns ko ek list mein milayen
$events = [];

$q = $pdo->prepare("
    SELECT id, shopkeeper_id, total_amount, paid_amount, created_at
    FROM sales
    WHERE customer_id = ?
");
$q->execute([$id]);

foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $canOpen = $role === 'owner' || (int)$r['shopkeeper_id'] === $myId;

    $events[] = [
        'time' => $r['created_at'],
        'order' => 0,
        'ref' => (int)$r['id'],
        'type' => 'Bill',
        'text' => 'Bill #' . $r['id'] . ' - total ' . number_format((float)$r['total_amount'], 2)
                . ', mile ' . number_format((float)$r['paid_amount'], 2),
        'link' => $canOpen ? '../shopkeeper/receipt.php?id=' . $r['id'] : null,
        'debit' => round((float)$r['total_amount'] - (float)$r['paid_amount'], 2),
        'credit' => 0
    ];
}

$q = $pdo->prepare("
    SELECT id, amount, note, created_at
    FROM customer_payments
    WHERE customer_id = ?
");
$q->execute([$id]);

foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $events[] = [
        'time' => $r['created_at'],
        'order' => 1,
        'ref' => (int)$r['id'],
        'type' => 'Payment',
        'text' => 'Payment mili' . (!empty($r['note']) ? ' - ' . $r['note'] : ''),
        'link' => null,
        'debit' => 0,
        'credit' => round((float)$r['amount'], 2)
    ];
}

$q = $pdo->prepare("
    SELECT r.id, r.sale_id, r.total_refund, r.account_adjust, r.created_at
    FROM sale_returns r
    JOIN sales s ON s.id = r.sale_id
    WHERE s.customer_id = ?
");
$q->execute([$id]);

foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $adjust = round((float)$r['account_adjust'], 2);
    $cash = round((float)$r['total_refund'] - $adjust, 2);

    $events[] = [
        'time' => $r['created_at'],
        'order' => 2,
        'ref' => (int)$r['id'],
        'type' => 'Return',
        'text' => 'Bill #' . $r['sale_id'] . ' ka return - refund ' . number_format((float)$r['total_refund'], 2)
                . ' (udhaar se kata ' . number_format($adjust, 2)
                . ', cash wapas ' . number_format($cash, 2) . ')',
        'link' => null,
        'debit' => 0,
        'credit' => $adjust
    ];
}

usort($events, function ($a, $b) {
    return [$a['time'], $a['order'], $a['ref']] <=> [$b['time'], $b['order'], $b['ref']];
});

$running = 0;
foreach ($events as $i => $ev) {
    $running = round($running + $ev['debit'] - $ev['credit'], 2);
    $events[$i]['running'] = $running;
}

$events = array_reverse($events);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= e($customer['name']) ?> | Khata</title>

<style>
* { margin: 0; padding: 0; box-sizing: border-box; }

body {
    font-family: 'Segoe UI', Arial, sans-serif;
    background: #0b0b0b;
    color: white;
    padding: 30px;
}

.container { max-width: 1000px; margin: auto; }

.header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 30px;
    gap: 15px;
}

h1, h2 { color: #d6b56d; }

h2 { font-size: 20px; margin-bottom: 15px; }

.back-btn, .toggle-btn {
    color: #d6b56d;
    text-decoration: none;
    border: 1px solid #59482a;
    padding: 9px 14px;
    border-radius: 7px;
    background: transparent;
    cursor: pointer;
    font-size: 14px;
    display: inline-block;
}

.card {
    background: #171411;
    border: 1px solid #443821;
    border-radius: 12px;
    padding: 25px;
    margin-bottom: 25px;
}

.top-grid {
    display: grid;
    grid-template-columns: 1.4fr 1fr;
    gap: 25px;
    margin-bottom: 25px;
}

.top-grid .card { margin-bottom: 0; }

.info { color: #cfc6b0; line-height: 1.9; }
.info strong { color: #d6b56d; }

.balance-box { text-align: center; }
.balance-box span { color: #9a8d72; font-size: 13px; }
.balance-box strong { display: block; font-size: 34px; margin-top: 8px; }
.balance-box .due { color: #ff8992; }
.balance-box .clear { color: #65d982; }
.balance-box .advance { color: #e2c17c; }

.form-row { display: flex; gap: 12px; flex-wrap: wrap; align-items: flex-end; }

.form-group { flex: 1; min-width: 160px; }
.form-group label { display: block; color: #d6b56d; margin-bottom: 8px; font-size: 14px; }

input[type="text"], input[type="number"] {
    width: 100%;
    padding: 12px;
    background: #0d0c0b;
    border: 1px solid #49402f;
    border-radius: 7px;
    color: white;
}

input:focus { outline: none; border-color: #d6b56d; }

.primary-btn {
    background: #d6b56d;
    color: #111;
    border: none;
    padding: 12px 20px;
    border-radius: 7px;
    font-weight: bold;
    cursor: pointer;
}

.edit-grid {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 18px;
    margin-bottom: 18px;
}

details summary { cursor: pointer; color: #d6b56d; font-size: 18px; font-weight: bold; }
details[open] summary { margin-bottom: 18px; }

.table-wrap { overflow-x: auto; }

table { width: 100%; border-collapse: collapse; min-width: 720px; }

th, td { padding: 12px; text-align: left; border-bottom: 1px solid #403728; vertical-align: top; }

th { color: #d6b56d; }

.num { text-align: right; white-space: nowrap; }
.when { white-space: nowrap; color: #cfc6b0; font-size: 14px; }

.badge { padding: 4px 10px; border-radius: 5px; font-size: 12px; display: inline-block; }
.badge.Bill { background: #43391a; color: #e2c17c; }
.badge.Payment { background: #153c22; color: #65d982; }
.badge.Return { background: #2a241a; color: #d6b56d; }

.debit { color: #ff8992; }
.credit { color: #65d982; }

.message { padding: 13px; margin-bottom: 20px; border-radius: 7px; }
.success { background: #12351d; color: #65d982; }
.error { background: #451b20; color: #ff8992; }

.muted { color: #9a8d72; }

@media(max-width: 800px) {
    .top-grid { grid-template-columns: 1fr; }
    .edit-grid { grid-template-columns: 1fr; }
}

@media(max-width: 560px) {
    body { padding: 15px; }
    .header { align-items: flex-start; flex-direction: column; }
}
</style>
</head>

<body>
<div class="container">

    <div class="header">
        <h1><?= e($customer['name']) ?></h1>
        <a href="<?= e($backUrl) ?>" class="back-btn">Back to Customers</a>
    </div>

    <?php if ($message): ?>
        <div class="message <?= e($messageType) ?>">
            <?= e($message) ?>
        </div>
    <?php endif; ?>

    <div class="top-grid">

        <section class="card info">
            Phone: <strong><?= e($customer['phone'] ?? '-') ?></strong><br>
            Address: <strong><?= e($customer['address'] ?? '-') ?></strong><br>
            Customer bana: <strong><?= e(date('d M Y', strtotime($customer['created_at']))) ?></strong>
        </section>

        <section class="card balance-box">
            <?php if ($balance > 0.005): ?>
                <span>Baqi udhaar</span>
                <strong class="due"><?= e(number_format($balance, 2)) ?></strong>
            <?php elseif ($balance < -0.005): ?>
                <span>Advance (customer ko wapas dena hai)</span>
                <strong class="advance"><?= e(number_format(abs($balance), 2)) ?></strong>
            <?php else: ?>
                <span>Koi udhaar nahi</span>
                <strong class="clear">0.00</strong>
            <?php endif; ?>
        </section>

    </div>

    <?php if ($balance > 0.005): ?>
    <section class="card">
        <h2>Payment Lein</h2>

        <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
            <input type="hidden" name="id" value="<?= e($id) ?>">
            <input type="hidden" name="action" value="payment">

            <div class="form-row">
                <div class="form-group">
                    <label>Raqam *</label>
                    <input type="number" name="amount" id="amount"
                           min="0.01" max="<?= e($balance) ?>" step="0.01" required>
                </div>

                <div class="form-group" style="flex:2;">
                    <label>Note (Optional)</label>
                    <input type="text" name="note" maxlength="200"
                           placeholder="Jaise: cash, ya kisi ka naam">
                </div>

                <button type="button" class="toggle-btn"
                        onclick="document.getElementById('amount').value = '<?= e(number_format($balance, 2, '.', '')) ?>'">
                    Poora udhaar
                </button>

                <button type="submit" class="primary-btn">Payment Darj Karein</button>
            </div>
        </form>
    </section>
    <?php endif; ?>

    <?php if ($role === 'owner'): ?>
    <section class="card">
        <details>
            <summary>Customer ki details badlein</summary>

            <form method="POST">
                <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                <input type="hidden" name="id" value="<?= e($id) ?>">
                <input type="hidden" name="action" value="update">

                <div class="edit-grid">
                    <div class="form-group">
                        <label>Naam *</label>
                        <input type="text" name="name" maxlength="100"
                               value="<?= e($customer['name']) ?>" required>
                    </div>

                    <div class="form-group">
                        <label>Phone</label>
                        <input type="text" name="phone" maxlength="30"
                               value="<?= e($customer['phone'] ?? '') ?>">
                    </div>

                    <div class="form-group">
                        <label>Address</label>
                        <input type="text" name="address" maxlength="255"
                               value="<?= e($customer['address'] ?? '') ?>">
                    </div>
                </div>

                <button type="submit" class="primary-btn">Save Changes</button>
            </form>
        </details>
    </section>
    <?php endif; ?>

    <section class="card">
        <h2>Khata</h2>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Waqt</th>
                        <th>Kya hua</th>
                        <th class="num">Udhaar bara</th>
                        <th class="num">Kam hua</th>
                        <th class="num">Baqi</th>
                    </tr>
                </thead>
                <tbody>

                <?php if (count($events) > 0): ?>

                    <?php foreach ($events as $ev): ?>
                        <tr>
                            <td class="when">
                                <?= e(date('d M Y', strtotime($ev['time']))) ?><br>
                                <span class="muted"><?= e(date('h:i A', strtotime($ev['time']))) ?></span>
                            </td>
                            <td>
                                <span class="badge <?= e($ev['type']) ?>"><?= e($ev['type']) ?></span>
                                <?= e($ev['text']) ?>
                                <?php if (!empty($ev['link'])): ?>
                                    <a href="<?= e($ev['link']) ?>" style="color:#d6b56d;">(receipt)</a>
                                <?php endif; ?>
                            </td>
                            <td class="num debit">
                                <?= $ev['debit'] > 0 ? e(number_format($ev['debit'], 2)) : '-' ?>
                            </td>
                            <td class="num credit">
                                <?= $ev['credit'] > 0 ? e(number_format($ev['credit'], 2)) : '-' ?>
                            </td>
                            <td class="num"><?= e(number_format($ev['running'], 2)) ?></td>
                        </tr>
                    <?php endforeach; ?>

                <?php else: ?>

                    <tr><td colspan="5">Is customer ka abhi koi lena dena nahi.</td></tr>

                <?php endif; ?>

                </tbody>
            </table>
        </div>
    </section>

</div>
</body>
</html>