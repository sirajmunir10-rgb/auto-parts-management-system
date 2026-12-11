
<?php
session_start();

require_once __DIR__ . '/../config/database.php';

$message = '';
$messageType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $name = trim($_POST['name'] ?? '');
    $username = trim($_POST['username'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';

    if (
        $name === '' ||
        $username === '' ||
        $email === '' ||
        $password === '' ||
        $confirmPassword === ''
    ) {
        $message = "All fields are required.";
        $messageType = "error";

    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {

        $message = "Please enter a valid email.";
        $messageType = "error";

    } elseif (strlen($password) < 8) {

        $message = "Password must be at least 8 characters.";
        $messageType = "error";

    } elseif ($password !== $confirmPassword) {

        $message = "Passwords do not match.";
        $messageType = "error";

    } else {

        try {

            $check = $pdo->prepare("
                SELECT id FROM users
                WHERE username = ? OR email = ?
                LIMIT 1
            ");

            $check->execute([$username, $email]);

            if ($check->fetch()) {

                $message = "Username or email already exists.";
                $messageType = "error";

            } else {

                // Only allow initial owner setup
                $ownerCheck = $pdo->query("
                    SELECT id FROM users
                    WHERE role = 'owner'
                    LIMIT 1
                ");

                if ($ownerCheck->fetch()) {

                    $message = "Owner account already exists. Registration is closed.";
                    $messageType = "error";

                } else {

                    $hashedPassword = password_hash(
                        $password,
                        PASSWORD_DEFAULT
                    );

                    $stmt = $pdo->prepare("
                        INSERT INTO users
                        (name, username, email, password, role, status)
                        VALUES (?, ?, ?, ?, 'owner', 'active')
                    ");

                    $stmt->execute([
                        $name,
                        $username,
                        $email,
                        $hashedPassword
                    ]);

                    $message = "Owner account created successfully! You can login now.";
                    $messageType = "success";
                }
            }

        } catch (PDOException $e) {

            error_log($e->getMessage());

            $message = "Something went wrong.";
            $messageType = "error";
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Owner Registration | Auto Parts</title>

    <link rel="stylesheet" href="../assets/css/style.css">
</head>

<body>

<div class="login-container">

    <div class="login-card">

        <div class="brand">
            <h1>Auto<span>Parts</span></h1>
            <p>Management System</p>
        </div>

        <h2>Create Owner Account</h2>

        <p class="subtitle">
            Register your administrator account
        </p>

        <?php if ($message): ?>
            <div class="<?= $messageType === 'success' ? 'success-message' : 'error-message' ?>">
                <?= htmlspecialchars($message) ?>
            </div>
        <?php endif; ?>

        <form method="POST">

            <div class="form-group">
                <label>Full Name</label>
                <input type="text" name="name"
                    placeholder="Enter full name"
                    required>
            </div>

            <div class="form-group">
                <label>Username</label>
                <input type="text" name="username"
                    placeholder="Create username"
                    required>
            </div>

            <div class="form-group">
                <label>Email</label>
                <input type="email" name="email"
                    placeholder="Enter email"
                    required>
            </div>

            <div class="form-group">
                <label>Password</label>
                <input type="password" name="password"
                    placeholder="Minimum 8 characters"
                    minlength="8"
                    required>
            </div>

            <div class="form-group">
                <label>Confirm Password</label>
                <input type="password" name="confirm_password"
                    placeholder="Confirm password"
                    minlength="8"
                    required>
            </div>

            <button type="submit" class="primary-btn">
                Create Owner Account
            </button>

        </form>

        <div class="login-footer">
            <a href="login.php" style="color:#d6b56d;">
                Back to Login
            </a>
        </div>

    </div>

</div>

</body>
</html>
