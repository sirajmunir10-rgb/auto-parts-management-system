
<?php
session_start();

require_once __DIR__ . '/../config/database.php';

$error = '';

// Inactive account message
if (($_GET['error'] ?? '') === 'inactive') {
    $error = "Your account is inactive. Please contact the owner.";
}

// LOGIN PROCESS
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    if ($username === '' || $password === '') {

        $error = "Please enter username and password.";

    } else {

        try {

            $stmt = $pdo->prepare("
                SELECT id, name, username, email, password, role, status
                FROM users
                WHERE username = ?
                LIMIT 1
            ");

            $stmt->execute([$username]);

            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($user && password_verify($password, $user['password'])) {

                // INACTIVE ACCOUNT CHECK
                if ($user['status'] !== 'active') {

                    $error = "Your account is inactive. Please contact the owner.";

                    log_activity(
                        $pdo,
                        'LOGIN_BLOCKED',
                        'Inactive account ne login ki koshish ki',
                        [
                            'id' => $user['id'],
                            'name' => $user['username'],
                            'role' => $user['role']
                        ]
                    );

                } else {

                    // REGENERATE SESSION
                    session_regenerate_id(true);

                    $_SESSION['user_id'] = $user['id'];
                    $_SESSION['user_name'] = $user['name'];
                    $_SESSION['username'] = $user['username'];
                    $_SESSION['user_role'] = $user['role'];

                    // UPDATE LAST LOGIN
                    $update = $pdo->prepare("
                        UPDATE users
                        SET last_login = NOW()
                        WHERE id = ?
                    ");

                    $update->execute([$user['id']]);

                    // ACTIVITY LOG
                    log_activity(
                        $pdo,
                        'LOGIN',
                        'Login ho gaya'
                    );

                    // ROLE BASED REDIRECT
                    if ($user['role'] === 'owner') {

                        header("Location: ../admin/dashboard.php");

                    } else {

                        header("Location: ../shopkeeper/dashboard.php");

                    }

                    exit;
                }

            } else {

                $error = "Invalid username or password.";

                log_activity(
                    $pdo,
                    'LOGIN_FAILED',
                    'Galat username ya password',
                    [
                        'id' => null,
                        'name' => $username,
                        'role' => null
                    ]
                );

            }

        } catch (PDOException $e) {

            error_log($e->getMessage());

            $error = "Something went wrong. Please try again.";

        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Login | Auto Parts Management System</title>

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
    --bg: #f1f5f9;
    --white: #ffffff;
    --text: #172033;
    --muted: #64748b;
    --border: #e2e8f0;
}

body {
    font-family: 'Segoe UI', Arial, sans-serif;
    background: var(--bg);
    min-height: 100vh;
    display: flex;
    justify-content: center;
    align-items: center;
    padding: 25px 15px;
    color: var(--text);
}

/* MAIN CONTAINER */

.login-container {
    width: 100%;
    max-width: 440px;
}

/* LOGIN CARD */

.login-card {
    background: var(--white);
    border: 1px solid var(--border);
    border-radius: 18px;
    padding: 38px 35px;
    box-shadow: 0 12px 35px rgba(15, 23, 42, 0.07);
}

/* BRAND */

.brand {
    text-align: center;
    margin-bottom: 32px;
}

.brand-icon {
    width: 65px;
    height: 65px;
    margin: 0 auto 15px;
    display: flex;
    align-items: center;
    justify-content: center;
    background: var(--primary-light);
    color: var(--primary);
    border-radius: 17px;
    font-size: 30px;
}

.brand h1 {
    font-size: 31px;
    font-weight: 800;
    letter-spacing: -1px;
    color: #172033;
}

.brand h1 span {
    color: var(--primary);
}

.brand p {
    font-size: 13px;
    color: var(--muted);
    margin-top: 5px;
    letter-spacing: 1px;
}

/* HEADING */

.login-heading {
    margin-bottom: 25px;
}

.login-heading h2 {
    font-size: 23px;
    font-weight: 750;
    margin-bottom: 7px;
}

.subtitle {
    color: var(--muted);
    font-size: 14px;
}

/* ERROR MESSAGE */

.error-message {
    background: #fee2e2;
    color: #991b1b;
    border: 1px solid #fecaca;
    padding: 13px 15px;
    border-radius: 9px;
    font-size: 13px;
    font-weight: 600;
    margin-bottom: 20px;
    line-height: 1.5;
}

/* FORM */

.form-group {
    margin-bottom: 21px;
}

.form-group label {
    display: block;
    color: #334155;
    font-size: 14px;
    font-weight: 650;
    margin-bottom: 9px;
}

.input-wrapper {
    position: relative;
}

.input-icon {
    position: absolute;
    left: 14px;
    top: 50%;
    transform: translateY(-50%);
    color: #94a3b8;
    font-size: 17px;
    pointer-events: none;
}

.form-group input {
    width: 100%;
    height: 49px;
    padding: 0 43px;
    background: #ffffff;
    border: 1px solid #cbd5e1;
    border-radius: 9px;
    color: var(--text);
    font-size: 14px;
    font-family: inherit;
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

/* PASSWORD TOGGLE */

.password-toggle {
    position: absolute;
    right: 13px;
    top: 50%;
    transform: translateY(-50%);
    background: none;
    border: none;
    color: #64748b;
    cursor: pointer;
    font-size: 12px;
    font-weight: 600;
}

.password-toggle:hover {
    color: var(--primary);
}

/* LOGIN BUTTON */

.primary-btn {
    width: 100%;
    height: 49px;
    background: var(--primary);
    color: white;
    border: none;
    border-radius: 9px;
    font-size: 15px;
    font-weight: 700;
    cursor: pointer;
    transition: 0.2s;
    margin-top: 5px;
}

.primary-btn:hover {
    background: var(--primary-dark);
    transform: translateY(-1px);
    box-shadow: 0 5px 14px rgba(37, 99, 235, 0.2);
}

/* FOOTER */

.login-footer {
    text-align: center;
    border-top: 1px solid var(--border);
    margin-top: 28px;
    padding-top: 20px;
    color: var(--muted);
    font-size: 12px;
}

/* SECURITY TEXT */

.security-note {
    text-align: center;
    margin-top: 18px;
    font-size: 12px;
    color: #94a3b8;
}

/* RESPONSIVE */

@media(max-width: 480px) {

    .login-card {
        padding: 30px 22px;
    }

    .brand h1 {
        font-size: 28px;
    }

    .login-heading h2 {
        font-size: 21px;
    }
}

</style>

</head>

<body>

<div class="login-container">

    <div class="login-card">

        <!-- BRAND -->

        <div class="brand">

            <div class="brand-icon">
                🔧
            </div>

            <h1>Auto<span>Parts</span></h1>

            <p>MANAGEMENT SYSTEM</p>

        </div>

        <!-- HEADING -->

        <div class="login-heading">

            <h2>Welcome Back!</h2>

            <p class="subtitle">
                Login to access your account.
            </p>

        </div>

        <!-- ERROR -->

        <?php if ($error): ?>

            <div class="error-message">
                ⚠️ <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
            </div>

        <?php endif; ?>

        <!-- LOGIN FORM -->

        <form method="POST" autocomplete="on">

            <!-- USERNAME -->

            <div class="form-group">

                <label>Username</label>

                <div class="input-wrapper">

                    <span class="input-icon">👤</span>

                    <input
                        type="text"
                        name="username"
                        placeholder="Enter your username"
                        value="<?= htmlspecialchars($_POST['username'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                        autocomplete="username"
                        required
                        autofocus
                    >

                </div>

            </div>

            <!-- PASSWORD -->

            <div class="form-group">

                <label>Password</label>

                <div class="input-wrapper">

                    <span class="input-icon">🔒</span>

                    <input
                        type="password"
                        name="password"
                        id="password"
                        placeholder="Enter your password"
                        autocomplete="current-password"
                        required
                    >

                    <button
                        type="button"
                        class="password-toggle"
                        id="togglePassword"
                    >
                        Show
                    </button>

                </div>

            </div>

            <!-- SUBMIT -->

            <button type="submit" class="primary-btn">
                Login to Dashboard →
            </button>

        </form>

        <!-- FOOTER -->

        <div class="login-footer">

            Auto Parts Management System
            © <?= date('Y') ?>

        </div>

    </div>

    <div class="security-note">
        🔐 Secure access for authorized users only.
    </div>

</div>

<script>

// SHOW / HIDE PASSWORD

const passwordInput = document.getElementById('password');
const togglePassword = document.getElementById('togglePassword');

togglePassword.addEventListener('click', function () {

    if (passwordInput.type === 'password') {

        passwordInput.type = 'text';
        togglePassword.textContent = 'Hide';

    } else {

        passwordInput.type = 'password';
        togglePassword.textContent = 'Show';

    }

});

</script>

</body>
</html>
