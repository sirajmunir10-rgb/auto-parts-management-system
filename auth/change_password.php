
<?php
session_start();

// LOGIN PROTECTION
if (empty($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

// ROLE CHECK
$role = $_SESSION['user_role'] ?? '';

if (!in_array($role, ['owner', 'shopkeeper'], true)) {
    http_response_code(403);
    exit("Access Denied!");
}

require_once __DIR__ . '/../config/database.php';

// ESCAPE FUNCTION
function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

// CSRF TOKEN
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// FETCH CURRENT USER
$stmt = $pdo->prepare("
    SELECT id, name, username, password, status
    FROM users
    WHERE id = ?
    LIMIT 1
");

$stmt->execute([(int)$_SESSION['user_id']]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);

// ACCOUNT STATUS CHECK
if (!$user || $user['status'] !== 'active') {
    session_unset();
    session_destroy();
    header("Location: login.php?error=inactive");
    exit;
}

// DASHBOARD URL
$backUrl = $role === 'owner'
    ? '../admin/dashboard.php'
    : '../shopkeeper/dashboard.php';

$message = '';
$messageType = '';

$maxFails = 5;
$lockSeconds = 600;

$lockedUntil = (int)($_SESSION['pw_lock_until'] ?? 0);
$isLocked = $lockedUntil > time();

// PASSWORD CHANGE
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        exit("Invalid request!");
    }

    try {

        if ($isLocked) {
            $minutes = (int)ceil(($lockedUntil - time()) / 60);

            throw new Exception(
                "Bohat zyada galat koshishein. " .
                $minutes . " minute baad dobara try karein."
            );
        }

        $current = $_POST['current_password'] ?? '';
        $new = $_POST['new_password'] ?? '';
        $confirm = $_POST['confirm_password'] ?? '';

        if ($current === '' || $new === '' || $confirm === '') {
            throw new Exception("Teeno fields bharna zaroori hai.");
        }

        // CURRENT PASSWORD CHECK
        if (!password_verify($current, $user['password'])) {

            $_SESSION['pw_fails'] =
                (int)($_SESSION['pw_fails'] ?? 0) + 1;

            if ($_SESSION['pw_fails'] >= $maxFails) {

                $_SESSION['pw_lock_until'] = time() + $lockSeconds;
                $_SESSION['pw_fails'] = 0;

                throw new Exception(
                    "Purana password " . $maxFails .
                    " baar galat hua. 10 minute ke liye page lock ho gaya."
                );
            }

            throw new Exception("Purana password galat hai.");
        }

        // NEW PASSWORD VALIDATION
        if (strlen($new) < 8) {
            throw new Exception(
                "Naya password kam az kam 8 characters ka hona chahiye."
            );
        }

        // BCRYPT LIMIT
        if (strlen($new) > 72) {
            throw new Exception(
                "Naya password 72 bytes se chhota hona chahiye."
            );
        }

        // CONFIRM PASSWORD
        if ($new !== $confirm) {
            throw new Exception(
                "Naya password aur confirm password match nahi karte."
            );
        }

        // OLD PASSWORD CHECK
        if (hash_equals($current, $new)) {
            throw new Exception(
                "Naya password purane password se alag hona chahiye."
            );
        }

        // USERNAME CHECK
        if (strcasecmp($new, $user['username']) === 0) {
            throw new Exception(
                "Password username jaisa nahi ho sakta."
            );
        }

        // UPDATE PASSWORD
        $update = $pdo->prepare("
            UPDATE users
            SET password = ?
            WHERE id = ?
        ");

        $update->execute([
            password_hash($new, PASSWORD_DEFAULT),
            (int)$user['id']
        ]);

        // REGENERATE SESSION ID
        session_regenerate_id(true);

        $_SESSION['pw_fails'] = 0;
        unset($_SESSION['pw_lock_until']);

        // ACTIVITY LOG
        log_activity(
            $pdo,
            'PASSWORD_CHANGED',
            'Apna password badla'
        );

        $message = "Password successfully change ho gaya!";
        $messageType = "success";

    } catch (PDOException $ex) {

        error_log($ex->getMessage());

        $message = "Database error occurred.";
        $messageType = "error";

    } catch (Exception $ex) {

        $message = $ex->getMessage();
        $messageType = "error";
    }

    $lockedUntil = (int)($_SESSION['pw_lock_until'] ?? 0);
    $isLocked = $lockedUntil > time();
}
?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Change Password | Auto Parts Management</title>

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
    max-width: 650px;
    margin: auto;
}

/* HEADER */

.header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    margin-bottom: 28px;
}

.header-left {
    display: flex;
    align-items: center;
    gap: 14px;
}

.header-icon {
    width: 55px;
    height: 55px;
    background: var(--primary-light);
    color: var(--primary);
    border-radius: 14px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 25px;
}

.header h1 {
    font-size: 26px;
    font-weight: 750;
    margin-bottom: 5px;
}

.header p {
    color: var(--muted);
    font-size: 13px;
}

/* BACK BUTTON */

.back-btn {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 11px 15px;
    background: var(--white);
    border: 1px solid var(--border);
    border-radius: 9px;
    color: var(--text);
    text-decoration: none;
    font-size: 13px;
    font-weight: 600;
    transition: 0.2s;
}

.back-btn:hover {
    color: var(--primary);
    border-color: var(--primary);
    background: var(--primary-light);
}

/* MESSAGE */

.message {
    padding: 14px 16px;
    margin-bottom: 20px;
    border-radius: 10px;
    font-size: 14px;
    font-weight: 600;
    line-height: 1.5;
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
    padding: 22px 26px;
    border-bottom: 1px solid var(--border);
    display: flex;
    align-items: center;
    gap: 13px;
}

.card-header-icon {
    width: 43px;
    height: 43px;
    background: var(--primary-light);
    color: var(--primary);
    border-radius: 11px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 20px;
}

.card-header h2 {
    font-size: 18px;
}

.card-header p {
    color: var(--muted);
    font-size: 13px;
    margin-top: 4px;
}

/* ACCOUNT */

.form-body {
    padding: 26px;
}

.who {
    background: #f8fafc;
    border: 1px solid var(--border);
    border-radius: 10px;
    padding: 14px;
    margin-bottom: 24px;
    font-size: 14px;
    color: var(--muted);
    line-height: 1.6;
}

.who strong {
    color: var(--text);
}

.role-label {
    display: inline-block;
    margin-top: 5px;
    padding: 3px 9px;
    background: var(--primary-light);
    color: var(--primary);
    border-radius: 20px;
    font-size: 11px;
    font-weight: 700;
    text-transform: capitalize;
}

/* FORM */

.form-group {
    margin-bottom: 21px;
}

.form-group label {
    display: block;
    margin-bottom: 9px;
    color: #334155;
    font-size: 14px;
    font-weight: 650;
}

.input-wrapper {
    position: relative;
}

.form-group input {
    width: 100%;
    height: 48px;
    padding: 0 45px 0 14px;
    background: #ffffff;
    border: 1px solid #cbd5e1;
    border-radius: 9px;
    color: var(--text);
    font-size: 14px;
    font-family: inherit;
    transition: 0.2s;
}

.form-group input:focus {
    outline: none;
    border-color: var(--primary);
    box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.12);
}

.form-group input:disabled {
    background: #f1f5f9;
    cursor: not-allowed;
}

.hint {
    font-size: 12px;
    color: var(--muted);
    margin-top: 7px;
    line-height: 1.5;
}

/* SHOW PASSWORD */

.show-row {
    display: flex;
    align-items: center;
    gap: 9px;
    margin-bottom: 23px;
    color: #475569;
    font-size: 13px;
}

.show-row input {
    width: 16px;
    height: 16px;
    accent-color: var(--primary);
    cursor: pointer;
}

.show-row label {
    cursor: pointer;
}

/* BUTTON */

.primary-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    background: var(--primary);
    color: white;
    border: none;
    padding: 13px 22px;
    border-radius: 9px;
    font-size: 14px;
    font-weight: 700;
    cursor: pointer;
    transition: 0.2s;
}

.primary-btn:hover:not(:disabled) {
    background: var(--primary-dark);
    transform: translateY(-1px);
}

.primary-btn:disabled {
    opacity: 0.5;
    cursor: not-allowed;
}

/* SECURITY INFO */

.security-info {
    display: flex;
    gap: 12px;
    padding: 15px;
    margin-top: 23px;
    background: #eff6ff;
    border: 1px solid #dbeafe;
    border-radius: 10px;
    color: #1e40af;
    font-size: 12px;
    line-height: 1.6;
}

.security-icon {
    font-size: 19px;
}

/* RESPONSIVE */

@media(max-width: 560px) {

    body {
        padding: 20px 13px;
    }

    .header {
        flex-direction: column;
        align-items: flex-start;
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
        padding: 19px;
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

            <div class="header-icon">🔐</div>

            <div>
                <h1>Change Password</h1>
                <p>Update your account security password.</p>
            </div>

        </div>

        <a href="<?= e($backUrl) ?>" class="back-btn">
            ← Back to Dashboard
        </a>

    </div>

    <!-- MESSAGE -->

    <?php if ($message): ?>

        <div class="message <?= e($messageType) ?>">
            <?= e($message) ?>
        </div>

    <?php endif; ?>

    <!-- PASSWORD CARD -->

    <section class="card">

        <div class="card-header">

            <div class="card-header-icon">🔑</div>

            <div>
                <h2>Password Security</h2>
                <p>Change your existing account password.</p>
            </div>

        </div>

        <div class="form-body">

            <!-- USER INFORMATION -->

            <div class="who">

                Account:
                <strong><?= e($user['name']) ?></strong>

                <br>

                Username:
                <strong><?= e($user['username']) ?></strong>

                <br>

                Role:
                <span class="role-label"><?= e($role) ?></span>

            </div>

            <form method="POST" autocomplete="off">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= e($_SESSION['csrf_token']) ?>"
                >

                <!-- CURRENT PASSWORD -->

                <div class="form-group">

                    <label>Current Password</label>

                    <div class="input-wrapper">

                        <input
                            type="password"
                            name="current_password"
                            class="pw"
                            required
                            autocomplete="current-password"
                            <?= $isLocked ? 'disabled' : '' ?>
                        >

                    </div>

                </div>

                <!-- NEW PASSWORD -->

                <div class="form-group">

                    <label>New Password</label>

                    <input
                        type="password"
                        name="new_password"
                        class="pw"
                        minlength="8"
                        maxlength="72"
                        required
                        autocomplete="new-password"
                        <?= $isLocked ? 'disabled' : '' ?>
                    >

                    <div class="hint">
                        Kam az kam 8 characters. Harf, number aur symbol mila kar rakhein.
                    </div>

                </div>

                <!-- CONFIRM PASSWORD -->

                <div class="form-group">

                    <label>Confirm New Password</label>

                    <input
                        type="password"
                        name="confirm_password"
                        class="pw"
                        minlength="8"
                        maxlength="72"
                        required
                        autocomplete="new-password"
                        <?= $isLocked ? 'disabled' : '' ?>
                    >

                </div>

                <!-- SHOW PASSWORD -->

                <div class="show-row">

                    <input
                        type="checkbox"
                        id="showPw"
                    >

                    <label for="showPw">
                        Show Passwords
                    </label>

                </div>

                <!-- SUBMIT -->

                <button
                    type="submit"
                    class="primary-btn"
                    <?= $isLocked ? 'disabled' : '' ?>
                >
                    🔒 Change Password
                </button>

            </form>

            <!-- SECURITY INFORMATION -->

            <div class="security-info">

                <div class="security-icon">🛡️</div>

                <div>
                    <strong>Security Notice</strong>
                    <br>
                    5 baar galat current password enter karne par
                    10 minutes ke liye password change temporarily lock ho jayega.
                    Apna password kisi ke saath share na karein.
                </div>

            </div>

        </div>

    </section>

</div>

<script>

// SHOW / HIDE PASSWORD
document.getElementById('showPw').addEventListener('change', function () {

    const show = this.checked;

    document.querySelectorAll('.pw').forEach(function (input) {
        input.type = show ? 'text' : 'password';
    });

});

</script>

</body>
</html>
