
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

$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);

$stmt = $pdo->prepare("
    SELECT id, name, username, email, status
    FROM users
    WHERE id = ? AND role = 'shopkeeper'
    LIMIT 1
");
$stmt->execute([$id]);
$shopkeeper = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$shopkeeper) {
    http_response_code(404);
    exit("Shopkeeper not found.");
}

$message = '';
$messageType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        exit("Invalid request!");
    }

    try {
        $name = trim($_POST['name'] ?? '');
        $username = trim($_POST['username'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';

        if ($name === '' || $username === '') {
            throw new Exception("Name and username are required.");
        }

        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new Exception("Invalid email address.");
        }

        if ($password !== '' && strlen($password) < 8) {
            throw new Exception("New password must be at least 8 characters.");
        }

        $check = $pdo->prepare("
            SELECT id FROM users
            WHERE id <> ?
            AND (username = ? OR (? <> '' AND email = ?))
            LIMIT 1
        ");

        $check->execute([$id, $username, $email, $email]);

        if ($check->fetch()) {
            throw new Exception("Username or email already exists.");
        }

        if ($password !== '') {
            $update = $pdo->prepare("
                UPDATE users
                SET name = ?, username = ?, email = ?, password = ?
                WHERE id = ? AND role = 'shopkeeper'
            ");

            $update->execute([
                $name,
                $username,
                $email !== '' ? $email : null,
                password_hash($password, PASSWORD_DEFAULT),
                $id
            ]);

        } else {
            $update = $pdo->prepare("
                UPDATE users
                SET name = ?, username = ?, email = ?
                WHERE id = ? AND role = 'shopkeeper'
            ");

            $update->execute([
                $name,
                $username,
                $email !== '' ? $email : null,
                $id
            ]);
        }

        log_activity(
            $pdo,
            'SHOPKEEPER_UPDATED',
            $username . ' (ID ' . $id . ')' .
            ($password !== '' ? ' - password reset kiya' : '')
        );

        $message = "Shopkeeper updated successfully!";
        $messageType = "success";

        $shopkeeper['name'] = $name;
        $shopkeeper['username'] = $username;
        $shopkeeper['email'] = $email;

    } catch (PDOException $ex) {
        error_log($ex->getMessage());
        $message = "Database error occurred.";
        $messageType = "error";

    } catch (Exception $ex) {
        $message = $ex->getMessage();
        $messageType = "error";
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Edit Shopkeeper | Auto Parts Management</title>

<style>
:root {
    --primary: #2563eb;
    --primary-dark: #1d4ed8;
    --background: #f4f7fb;
    --white: #ffffff;
    --text: #172033;
    --muted: #718096;
    --border: #e5eaf2;
}

* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
}

body {
    font-family: 'Segoe UI', Arial, sans-serif;
    background: var(--background);
    color: var(--text);
    padding: 30px;
}

.container {
    max-width: 850px;
    margin: auto;
}

/* HEADER */

.header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    margin-bottom: 25px;
}

.header h1 {
    font-size: 27px;
    font-weight: 750;
    color: #172033;
}

.header p {
    color: var(--muted);
    font-size: 14px;
    margin-top: 6px;
}

.back-btn {
    background: white;
    color: var(--primary);
    text-decoration: none;
    border: 1px solid var(--border);
    padding: 11px 16px;
    border-radius: 9px;
    font-size: 13px;
    font-weight: 650;
    transition: .2s;
    white-space: nowrap;
}

.back-btn:hover {
    background: #eff6ff;
    border-color: #bfdbfe;
}

/* CARD */

.card {
    background: var(--white);
    border: 1px solid var(--border);
    border-radius: 14px;
    padding: 28px;
    box-shadow: 0 4px 15px rgba(15, 23, 42, .04);
}

.card-heading {
    margin-bottom: 25px;
    padding-bottom: 18px;
    border-bottom: 1px solid var(--border);
}

.card-heading h2 {
    font-size: 18px;
    color: #1e293b;
}

.card-heading p {
    font-size: 13px;
    color: var(--muted);
    margin-top: 6px;
}

/* FORM */

.form-grid {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 21px;
}

.form-group label {
    display: block;
    color: #334155;
    font-size: 13px;
    font-weight: 650;
    margin-bottom: 9px;
}

.required {
    color: #dc2626;
}

.form-group input {
    width: 100%;
    height: 46px;
    padding: 0 13px;
    background: #fff;
    border: 1px solid #dce3ee;
    border-radius: 8px;
    color: var(--text);
    font-size: 14px;
    outline: none;
    transition: .2s;
}

.form-group input:focus {
    border-color: var(--primary);
    box-shadow: 0 0 0 3px rgba(37, 99, 235, .10);
}

.form-group input::placeholder {
    color: #a0aec0;
}

.hint {
    font-size: 12px;
    color: var(--muted);
    margin-top: 7px;
    line-height: 1.5;
}

/* PASSWORD NOTE */

.password-note {
    background: #eff6ff;
    border: 1px solid #dbeafe;
    color: #1e40af;
    padding: 13px 15px;
    border-radius: 9px;
    font-size: 12px;
    margin-top: 23px;
    line-height: 1.6;
}

/* BUTTONS */

.form-actions {
    display: flex;
    gap: 10px;
    margin-top: 25px;
    padding-top: 20px;
    border-top: 1px solid var(--border);
}

.primary-btn {
    background: var(--primary);
    color: white;
    border: none;
    padding: 13px 22px;
    border-radius: 8px;
    font-weight: 650;
    font-size: 14px;
    cursor: pointer;
    transition: .2s;
}

.primary-btn:hover {
    background: var(--primary-dark);
}

.cancel-btn {
    background: white;
    color: #475569;
    border: 1px solid var(--border);
    padding: 13px 20px;
    border-radius: 8px;
    text-decoration: none;
    font-size: 14px;
    font-weight: 600;
}

/* MESSAGE */

.message {
    padding: 14px 17px;
    margin-bottom: 20px;
    border-radius: 9px;
    font-size: 14px;
    font-weight: 550;
}

.success {
    background: #dcfce7;
    color: #166534;
    border: 1px solid #bbf7d0;
}

.error {
    background: #fee2e2;
    color: #991b1b;
    border: 1px solid #fecaca;
}

/* RESPONSIVE */

@media(max-width: 650px) {
    body {
        padding: 15px;
    }

    .header {
        align-items: flex-start;
        flex-direction: column;
    }

    .form-grid {
        grid-template-columns: 1fr;
        gap: 17px;
    }

    .card {
        padding: 19px;
    }

    .form-actions {
        flex-direction: column;
    }

    .form-actions a,
    .form-actions button {
        width: 100%;
        text-align: center;
    }
}
</style>
</head>

<body>

<div class="container">

    <div class="header">
        <div>
            <h1>Edit Shopkeeper</h1>
            <p>Update shopkeeper account information and password.</p>
        </div>

        <a href="shopkeepers.php" class="back-btn">
            &#8592; Back to Shopkeepers
        </a>
    </div>

    <?php if ($message): ?>
        <div class="message <?= e($messageType) ?>">
            <?= e($message) ?>
        </div>
    <?php endif; ?>

    <section class="card">

        <div class="card-heading">
            <h2>Shopkeeper Information</h2>
            <p>Fields marked with * are required.</p>
        </div>

        <form method="POST">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= e($_SESSION['csrf_token']) ?>"
            >

            <input
                type="hidden"
                name="id"
                value="<?= e($shopkeeper['id']) ?>"
            >

            <div class="form-grid">

                <div class="form-group">
                    <label>
                        Full Name <span class="required">*</span>
                    </label>

                    <input
                        type="text"
                        name="name"
                        maxlength="100"
                        value="<?= e($shopkeeper['name']) ?>"
                        placeholder="Enter full name"
                        required
                    >
                </div>

                <div class="form-group">
                    <label>
                        Username <span class="required">*</span>
                    </label>

                    <input
                        type="text"
                        name="username"
                        maxlength="50"
                        value="<?= e($shopkeeper['username']) ?>"
                        placeholder="Enter username"
                        required
                    >
                </div>

                <div class="form-group">
                    <label>Email Address (Optional)</label>

                    <input
                        type="email"
                        name="email"
                        maxlength="150"
                        value="<?= e($shopkeeper['email'] ?? '') ?>"
                        placeholder="example@email.com"
                    >
                </div>

                <div class="form-group">
                    <label>New Password (Optional)</label>

                    <input
                        type="password"
                        name="password"
                        minlength="8"
                        autocomplete="new-password"
                        placeholder="Enter new password"
                    >

                    <div class="hint">
                        Leave blank to keep the existing password.
                    </div>
                </div>

            </div>

            <div class="password-note">
                <strong>Password Security:</strong>
                New passwords must contain at least 8 characters.
                The password is securely hashed before saving.
            </div>

            <div class="form-actions">

                <button type="submit" class="primary-btn">
                    Save Changes
                </button>

                <a href="shopkeepers.php" class="cancel-btn">
                    Cancel
                </a>

            </div>

        </form>

    </section>

</div>

</body>
</html>
