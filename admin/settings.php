
<?php
session_start();

// LOGIN PROTECTION
if (empty($_SESSION['user_id'])) {
    header("Location: ../auth/login.php");
    exit;
}

// OWNER ROLE CHECK
if (($_SESSION['user_role'] ?? '') !== 'owner') {
    http_response_code(403);
    exit("Access Denied!");
}

require_once __DIR__ . '/../config/database.php';

// CSRF TOKEN
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// ESCAPE FUNCTION
function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

$message = '';
$messageType = '';

$settings = [
    'shop_name' => 'Maher Autos',
    'address' => '',
    'phone' => '',
    'receipt_footer' => 'Shukriya! Dobara tashreef layein.'
];

// SAVE SETTINGS
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        exit("Invalid request!");
    }

    try {
        $shopName = trim($_POST['shop_name'] ?? '');
        $address = trim($_POST['address'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        $footer = trim($_POST['receipt_footer'] ?? '');

        if ($shopName === '') {
            throw new Exception("Shop ka naam zaroori hai.");
        }

        if ($phone !== '' && !preg_match('/^[0-9+\-\s()]{5,30}$/', $phone)) {
            throw new Exception("Phone number mein sirf number, +, -, bracket aur space ho sakte hain.");
        }

        $stmt = $pdo->prepare("
            INSERT INTO shop_settings
                (id, shop_name, address, phone, receipt_footer)
            VALUES (1, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                shop_name = VALUES(shop_name),
                address = VALUES(address),
                phone = VALUES(phone),
                receipt_footer = VALUES(receipt_footer)
        ");

        $stmt->execute([
            $shopName,
            $address !== '' ? $address : null,
            $phone !== '' ? $phone : null,
            $footer !== '' ? $footer : null
        ]);

        log_activity(
            $pdo,
            'SETTINGS_UPDATED',
            'Shop settings badli: ' . $shopName
        );

        $message = "Settings successfully save ho gayi hain!";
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

// FETCH SETTINGS
try {
    $row = $pdo->query("
        SELECT * FROM shop_settings
        WHERE id = 1
        LIMIT 1
    ")->fetch(PDO::FETCH_ASSOC);

    if ($row) {
        $settings = $row;
    }

} catch (PDOException $ex) {
    error_log($ex->getMessage());

    if ($message === '') {
        $message = "shop_settings table nahi mili. Pehle phpMyAdmin mein SQL check karein.";
        $messageType = "error";
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Shop Settings | Auto Parts Management</title>

<style>
* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
}

:root {
    --primary: #2563eb;
    --primary-dark: #1d4ed8;
    --primary-light: #eff6ff;
    --bg: #f4f7fb;
    --white: #ffffff;
    --text: #172033;
    --muted: #64748b;
    --border: #e2e8f0;
    --success-bg: #dcfce7;
    --success-text: #166534;
    --error-bg: #fee2e2;
    --error-text: #991b1b;
}

body {
    font-family: 'Segoe UI', Arial, sans-serif;
    background: var(--bg);
    color: var(--text);
    min-height: 100vh;
    padding: 35px 20px;
}

.container {
    width: 100%;
    max-width: 950px;
    margin: auto;
}

/* HEADER */

.header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 20px;
    margin-bottom: 28px;
}

.header-left {
    display: flex;
    align-items: center;
    gap: 15px;
}

.header-icon {
    width: 55px;
    height: 55px;
    border-radius: 14px;
    background: var(--primary-light);
    color: var(--primary);
    display: flex;
    justify-content: center;
    align-items: center;
    font-size: 25px;
}

.header h1 {
    font-size: 27px;
    font-weight: 750;
    margin-bottom: 5px;
}

.header p {
    color: var(--muted);
    font-size: 14px;
}

/* BACK BUTTON */

.back-btn {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 11px 17px;
    background: var(--white);
    border: 1px solid var(--border);
    border-radius: 9px;
    color: var(--text);
    text-decoration: none;
    font-size: 14px;
    font-weight: 600;
    transition: 0.2s;
}

.back-btn:hover {
    background: var(--primary-light);
    color: var(--primary);
    border-color: var(--primary);
}

/* MESSAGE */

.message {
    padding: 15px 18px;
    margin-bottom: 22px;
    border-radius: 10px;
    font-size: 14px;
    font-weight: 600;
    display: flex;
    align-items: center;
    gap: 10px;
}

.success {
    background: var(--success-bg);
    color: var(--success-text);
    border: 1px solid #bbf7d0;
}

.error {
    background: var(--error-bg);
    color: var(--error-text);
    border: 1px solid #fecaca;
}

/* CARD */

.card {
    background: var(--white);
    border: 1px solid var(--border);
    border-radius: 15px;
    box-shadow: 0 4px 15px rgba(15, 23, 42, 0.04);
    overflow: hidden;
}

.card-header {
    padding: 23px 28px;
    border-bottom: 1px solid var(--border);
    display: flex;
    align-items: center;
    gap: 12px;
}

.card-header-icon {
    width: 42px;
    height: 42px;
    border-radius: 11px;
    background: var(--primary-light);
    color: var(--primary);
    display: flex;
    justify-content: center;
    align-items: center;
    font-size: 20px;
}

.card-header h2 {
    font-size: 18px;
    font-weight: 700;
}

.card-header p {
    color: var(--muted);
    font-size: 13px;
    margin-top: 4px;
}

/* FORM */

.form-body {
    padding: 28px;
}

.form-group {
    margin-bottom: 23px;
}

.form-group label {
    display: block;
    font-size: 14px;
    font-weight: 650;
    margin-bottom: 9px;
    color: #334155;
}

.required {
    color: #dc2626;
}

.form-group input {
    width: 100%;
    height: 48px;
    padding: 0 14px;
    background: #ffffff;
    border: 1px solid #cbd5e1;
    border-radius: 9px;
    color: var(--text);
    font-family: inherit;
    font-size: 14px;
    transition: 0.2s;
}

.form-group input::placeholder {
    color: #94a3b8;
}

.form-group input:focus {
    outline: none;
    border-color: var(--primary);
    box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.12);
}

.hint {
    font-size: 12px;
    color: var(--muted);
    margin-top: 8px;
    line-height: 1.5;
}

/* BUTTONS */

.form-actions {
    display: flex;
    align-items: center;
    gap: 12px;
    padding-top: 8px;
    border-top: 1px solid var(--border);
}

.primary-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 9px;
    background: var(--primary);
    color: white;
    border: none;
    padding: 13px 23px;
    border-radius: 9px;
    font-size: 14px;
    font-weight: 700;
    cursor: pointer;
    transition: 0.2s;
}

.primary-btn:hover {
    background: var(--primary-dark);
    transform: translateY(-1px);
}

.info-box {
    background: #eff6ff;
    border: 1px solid #dbeafe;
    color: #1e40af;
    padding: 15px;
    border-radius: 10px;
    font-size: 13px;
    line-height: 1.6;
    margin-bottom: 25px;
}

/* RESPONSIVE */

@media(max-width: 650px) {
    body {
        padding: 20px 13px;
    }

    .header {
        align-items: flex-start;
        flex-direction: column;
    }

    .header h1 {
        font-size: 23px;
    }

    .back-btn {
        width: 100%;
        justify-content: center;
    }

    .card-header,
    .form-body {
        padding: 20px;
    }

    .form-actions {
        flex-direction: column;
        align-items: stretch;
    }

    .primary-btn {
        width: 100%;
    }
}
</style>
</head>

<body>

<div class="container">

    <!-- HEADER -->
    <div class="header">

        <div class="header-left">

            <div class="header-icon">⚙</div>

            <div>
                <h1>Shop Settings</h1>
                <p>Manage your shop information and receipt details.</p>
            </div>

        </div>

        <a href="dashboard.php" class="back-btn">
            ← Back to Dashboard
        </a>

    </div>

    <!-- MESSAGE -->
    <?php if ($message): ?>

        <div class="message <?= e($messageType) ?>">
            <?php if ($messageType === 'success'): ?>
                ✓
            <?php else: ?>
                !
            <?php endif; ?>

            <?= e($message) ?>
        </div>

    <?php endif; ?>

    <!-- SETTINGS CARD -->
    <section class="card">

        <div class="card-header">

            <div class="card-header-icon">🏪</div>

            <div>
                <h2>Business Information</h2>
                <p>Update your shop details and receipt settings.</p>
            </div>

        </div>

        <div class="form-body">

            <div class="info-box">
                ℹ️ Ye information aapke shop records aur sales receipts mein use ho sakti hai.
                Save karne se pehle details check kar lein.
            </div>

            <form method="POST">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= e($_SESSION['csrf_token']) ?>"
                >

                <!-- SHOP NAME -->
                <div class="form-group">

                    <label>
                        Shop Name <span class="required">*</span>
                    </label>

                    <input
                        type="text"
                        name="shop_name"
                        maxlength="100"
                        placeholder="Enter your shop name"
                        value="<?= e($settings['shop_name']) ?>"
                        required
                    >

                    <div class="hint">
                        Aapke business ya shop ka naam.
                    </div>

                </div>

                <!-- ADDRESS -->
                <div class="form-group">

                    <label>Shop Address (Optional)</label>

                    <input
                        type="text"
                        name="address"
                        maxlength="255"
                        placeholder="Enter complete shop address"
                        value="<?= e($settings['address'] ?? '') ?>"
                    >

                </div>

                <!-- PHONE -->
                <div class="form-group">

                    <label>Contact Phone (Optional)</label>

                    <input
                        type="text"
                        name="phone"
                        maxlength="30"
                        placeholder="e.g. 03001234567"
                        value="<?= e($settings['phone'] ?? '') ?>"
                    >

                    <div class="hint">
                        Number ke saath +, -, brackets aur spaces bhi use kar sakte hain.
                    </div>

                </div>

                <!-- RECEIPT FOOTER -->
                <div class="form-group">

                    <label>Receipt Footer Message (Optional)</label>

                    <input
                        type="text"
                        name="receipt_footer"
                        maxlength="200"
                        placeholder="Enter receipt footer message"
                        value="<?= e($settings['receipt_footer'] ?? '') ?>"
                    >

                    <div class="hint">
                        Ye message sales receipt ke aakhir mein print hoga.
                    </div>

                </div>

                <!-- ACTION -->
                <div class="form-actions">

                    <button type="submit" class="primary-btn">
                        ✓ Save Settings
                    </button>

                </div>

            </form>

        </div>

    </section>

</div>

</body>
</html>
