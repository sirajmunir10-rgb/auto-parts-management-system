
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

$message = '';
$messageType = '';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

// Add / delete / toggle shopkeeper
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        exit("Invalid request!");
    }

    $action = $_POST['action'] ?? '';

    try {

        if ($action === 'add') {

            $name = trim($_POST['name'] ?? '');
            $username = trim($_POST['username'] ?? '');
            $email = trim($_POST['email'] ?? '');
            $password = $_POST['password'] ?? '';

            if ($name === '' || $username === '' || $password === '') {
                throw new Exception("Required fields are missing.");
            } elseif (strlen($password) < 8) {
                throw new Exception("Password must be at least 8 characters.");
            } elseif ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new Exception("Invalid email address.");
            }

            $check = $pdo->prepare("
                SELECT id FROM users
                WHERE username = ?
                OR (? <> '' AND email = ?)
                LIMIT 1
            ");
            $check->execute([$username, $email, $email]);

            if ($check->fetch()) {
                throw new Exception("Username or email already exists.");
            }

            $hashedPassword = password_hash($password, PASSWORD_DEFAULT);

            $stmt = $pdo->prepare("
                INSERT INTO users
                (name, username, email, password, role, status)
                VALUES (?, ?, ?, ?, 'shopkeeper', 'active')
            ");

            $stmt->execute([
                $name,
                $username,
                $email !== '' ? $email : null,
                $hashedPassword
            ]);

            $message = "Shopkeeper created successfully!";
            $messageType = "success";

            log_activity($pdo, 'SHOPKEEPER_ADDED', $username);
        }

        elseif ($action === 'delete') {

            $id = (int)($_POST['id'] ?? 0);

            $stmt = $pdo->prepare("
                DELETE FROM users
                WHERE id = ? AND role = 'shopkeeper'
            ");
            $stmt->execute([$id]);

            if ($stmt->rowCount() > 0) {
                $message = "Shopkeeper deleted successfully!";
                $messageType = "success";

                log_activity(
                    $pdo,
                    'SHOPKEEPER_DELETED',
                    'Shopkeeper ID ' . $id . ' delete kiya'
                );
            } else {
                $message = "Shopkeeper not found.";
                $messageType = "error";
            }
        }

        elseif ($action === 'toggle') {

            $id = (int)($_POST['id'] ?? 0);

            $stmt = $pdo->prepare("
                UPDATE users
                SET status = CASE
                    WHEN status = 'active' THEN 'inactive'
                    ELSE 'active'
                END
                WHERE id = ? AND role = 'shopkeeper'
            ");
            $stmt->execute([$id]);

            if ($stmt->rowCount() > 0) {
                $message = "Shopkeeper status updated!";
                $messageType = "success";

                log_activity(
                    $pdo,
                    'SHOPKEEPER_TOGGLED',
                    'Shopkeeper ID ' . $id . ' ka status badla'
                );
            } else {
                $message = "Shopkeeper not found.";
                $messageType = "error";
            }
        }

    } catch (PDOException $e) {
        error_log($e->getMessage());

        $message = ($e->getCode() === '23000')
            ? "Is shopkeeper ke saath records linked hain, delete nahi ho sakta. Deactivate use karein."
            : "Database error occurred.";

        $messageType = "error";

    } catch (Exception $e) {
        $message = $e->getMessage();
        $messageType = "error";
    }
}

// Fetch shopkeepers
$search = trim($_GET['search'] ?? '');

if ($search !== '') {

    $like = '%' . $search . '%';

    $stmt = $pdo->prepare("
        SELECT id, name, username, email, status, created_at
        FROM users
        WHERE role = 'shopkeeper'
        AND (name LIKE ? OR username LIKE ? OR email LIKE ?)
        ORDER BY id DESC
    ");

    $stmt->execute([$like, $like, $like]);

} else {

    $stmt = $pdo->query("
        SELECT id, name, username, email, status, created_at
        FROM users
        WHERE role = 'shopkeeper'
        ORDER BY id DESC
    ");
}

$shopkeepers = $stmt->fetchAll(PDO::FETCH_ASSOC);

$totalShopkeepers = count($shopkeepers);
$activeCount = 0;
$inactiveCount = 0;

foreach ($shopkeepers as $item) {
    if ($item['status'] === 'active') {
        $activeCount++;
    } else {
        $inactiveCount++;
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Shopkeeper Management | Auto Parts</title>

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
    max-width: 1350px;
    margin: auto;
}

/* HEADER */

.header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    margin-bottom: 27px;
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
    color: var(--primary);
    text-decoration: none;
    background: white;
    border: 1px solid var(--border);
    padding: 11px 17px;
    border-radius: 9px;
    font-size: 13px;
    font-weight: 650;
    white-space: nowrap;
}

.back-btn:hover {
    background: #eff6ff;
}

/* STATS */

.stats {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 18px;
    margin-bottom: 24px;
}

.stat {
    background: white;
    border: 1px solid var(--border);
    border-radius: 12px;
    padding: 20px;
    box-shadow: 0 3px 12px rgba(15, 23, 42, .035);
    border-left: 4px solid var(--primary);
}

.stat.active-stat {
    border-left-color: #16a34a;
}

.stat.inactive-stat {
    border-left-color: #dc2626;
}

.stat span {
    display: block;
    color: var(--muted);
    font-size: 13px;
    font-weight: 600;
}

.stat strong {
    display: block;
    font-size: 28px;
    margin-top: 9px;
    color: var(--primary);
}

.stat.active-stat strong {
    color: #16a34a;
}

.stat.inactive-stat strong {
    color: #dc2626;
}

/* CARD */

.card {
    background: white;
    border: 1px solid var(--border);
    border-radius: 13px;
    padding: 25px;
    margin-bottom: 24px;
    box-shadow: 0 3px 12px rgba(15, 23, 42, .035);
}

.card-heading {
    margin-bottom: 22px;
}

.card-heading h2 {
    font-size: 19px;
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
    gap: 19px;
}

.form-group label {
    display: block;
    color: #334155;
    font-size: 13px;
    font-weight: 650;
    margin-bottom: 8px;
}

.required {
    color: #dc2626;
}

.form-group input {
    width: 100%;
    height: 45px;
    padding: 0 13px;
    background: white;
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

/* BUTTONS */

.primary-btn {
    background: var(--primary);
    color: white;
    border: none;
    padding: 12px 19px;
    border-radius: 8px;
    font-size: 13px;
    font-weight: 650;
    cursor: pointer;
    transition: .2s;
    margin-top: 21px;
}

.primary-btn:hover {
    background: var(--primary-dark);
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

/* SEARCH */

.search-form {
    display: flex;
    gap: 10px;
    margin-bottom: 20px;
    flex-wrap: wrap;
}

.search-form input {
    flex: 1;
    min-width: 220px;
    height: 43px;
    padding: 0 13px;
    background: white;
    border: 1px solid #dce3ee;
    border-radius: 8px;
    color: var(--text);
    font-size: 13px;
    outline: none;
}

.search-form input:focus {
    border-color: var(--primary);
    box-shadow: 0 0 0 3px rgba(37, 99, 235, .10);
}

.search-btn,
.clear-btn {
    height: 43px;
    padding: 0 17px;
    border-radius: 8px;
    font-size: 13px;
    font-weight: 650;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    text-decoration: none;
    cursor: pointer;
}

.search-btn {
    background: var(--primary);
    color: white;
    border: none;
}

.search-btn:hover {
    background: var(--primary-dark);
}

.clear-btn {
    background: white;
    border: 1px solid var(--border);
    color: #475569;
}

/* TABLE */

.table-wrap {
    overflow-x: auto;
    border: 1px solid var(--border);
    border-radius: 10px;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 850px;
}

th {
    background: #f8faff;
    color: #475569;
    padding: 15px;
    text-align: left;
    font-size: 12px;
    text-transform: uppercase;
    letter-spacing: .4px;
    border-bottom: 1px solid var(--border);
}

td {
    padding: 15px;
    font-size: 13px;
    border-bottom: 1px solid #edf0f5;
    vertical-align: middle;
}

tbody tr:hover {
    background: #f8faff;
}

tbody tr:last-child td {
    border-bottom: none;
}

.name {
    font-weight: 650;
    color: #1e293b;
}

.subtext {
    color: var(--muted);
    font-size: 12px;
    margin-top: 5px;
}

/* STATUS */

.status {
    padding: 6px 11px;
    border-radius: 20px;
    font-size: 11px;
    font-weight: 700;
    display: inline-block;
}

.status.active {
    background: #dcfce7;
    color: #15803d;
}

.status.inactive {
    background: #fee2e2;
    color: #b91c1c;
}

/* ACTIONS */

.actions {
    display: flex;
    gap: 7px;
    align-items: center;
    flex-wrap: wrap;
}

.actions form {
    margin: 0;
}

.action-btn {
    padding: 7px 11px;
    border-radius: 7px;
    font-size: 12px;
    font-weight: 650;
    cursor: pointer;
    text-decoration: none;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    border: 1px solid;
    transition: .2s;
    white-space: nowrap;
}

.edit-btn {
    color: #1d4ed8;
    background: #eff6ff;
    border-color: #bfdbfe;
}

.edit-btn:hover {
    background: #dbeafe;
}

.toggle-btn {
    color: #b45309;
    background: #fffbeb;
    border-color: #fde68a;
}

.toggle-btn:hover {
    background: #fef3c7;
}

.delete-btn {
    color: #dc2626;
    background: #fef2f2;
    border-color: #fecaca;
}

.delete-btn:hover {
    background: #fee2e2;
}

/* EMPTY */

.empty {
    text-align: center;
    padding: 35px 15px;
    color: var(--muted);
}

/* RESPONSIVE */

@media(max-width: 800px) {
    body {
        padding: 18px;
    }

    .stats {
        grid-template-columns: 1fr;
    }
}

@media(max-width: 650px) {
    body {
        padding: 13px;
    }

    .header {
        align-items: flex-start;
        flex-direction: column;
    }

    .form-grid {
        grid-template-columns: 1fr;
    }

    .card {
        padding: 18px;
    }

    .search-form {
        flex-direction: column;
    }

    .search-form input,
    .search-btn,
    .clear-btn {
        width: 100%;
    }
}
</style>
</head>

<body>

<div class="container">

    <div class="header">
        <div>
            <h1>Shopkeeper Management</h1>
            <p>Manage shopkeeper accounts, access and account status.</p>
        </div>

        <a href="dashboard.php" class="back-btn">
            &#8592; Back to Dashboard
        </a>
    </div>

    <?php if ($message): ?>
        <div class="message <?= e($messageType) ?>">
            <?= e($message) ?>
        </div>
    <?php endif; ?>

    <!-- STATISTICS -->

    <div class="stats">

        <div class="stat">
            <span>
                <?= $search !== '' ? 'Matching Shopkeepers' : 'Total Shopkeepers' ?>
            </span>
            <strong><?= e($totalShopkeepers) ?></strong>
        </div>

        <div class="stat active-stat">
            <span>Active Shopkeepers</span>
            <strong><?= e($activeCount) ?></strong>
        </div>

        <div class="stat inactive-stat">
            <span>Inactive Shopkeepers</span>
            <strong><?= e($inactiveCount) ?></strong>
        </div>

    </div>

    <!-- ADD SHOPKEEPER -->

    <section class="card">

        <div class="card-heading">
            <h2>Add New Shopkeeper</h2>
            <p>Create a new shopkeeper account for your business.</p>
        </div>

        <form method="POST">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= e($_SESSION['csrf_token']) ?>"
            >

            <input type="hidden" name="action" value="add">

            <div class="form-grid">

                <div class="form-group">
                    <label>Full Name <span class="required">*</span></label>
                    <input
                        type="text"
                        name="name"
                        maxlength="100"
                        placeholder="Enter full name"
                        required
                    >
                </div>

                <div class="form-group">
                    <label>Username <span class="required">*</span></label>
                    <input
                        type="text"
                        name="username"
                        maxlength="50"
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
                        placeholder="example@email.com"
                    >
                </div>

                <div class="form-group">
                    <label>Password <span class="required">*</span></label>
                    <input
                        type="password"
                        name="password"
                        minlength="8"
                        autocomplete="new-password"
                        placeholder="Minimum 8 characters"
                        required
                    >
                </div>

            </div>

            <button type="submit" class="primary-btn">
                + Create Shopkeeper
            </button>

        </form>

    </section>

    <!-- SHOPKEEPER LIST -->

    <section class="card">

        <div class="card-heading">
            <h2>All Shopkeepers</h2>
            <p>View, search and manage all registered shopkeepers.</p>
        </div>

        <form method="GET" class="search-form">

            <input
                type="text"
                name="search"
                placeholder="Search by name, username or email..."
                value="<?= e($search) ?>"
            >

            <button type="submit" class="search-btn">
                Search
            </button>

            <?php if ($search !== ''): ?>
                <a href="shopkeepers.php" class="clear-btn">
                    Clear
                </a>
            <?php endif; ?>

        </form>

        <div class="table-wrap">

            <table>

                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Shopkeeper</th>
                        <th>Username</th>
                        <th>Email</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (count($shopkeepers) > 0): ?>

                    <?php foreach ($shopkeepers as $shopkeeper): ?>

                        <tr>

                            <td>#<?= e($shopkeeper['id']) ?></td>

                            <td>
                                <div class="name">
                                    <?= e($shopkeeper['name']) ?>
                                </div>
                            </td>

                            <td>
                                <?= e($shopkeeper['username']) ?>
                            </td>

                            <td>
                                <?= e($shopkeeper['email'] ?? '-') ?>
                            </td>

                            <td>
                                <span class="status <?= e($shopkeeper['status']) ?>">
                                    <?= e(ucfirst($shopkeeper['status'])) ?>
                                </span>
                            </td>

                            <td>

                                <div class="actions">

                                    <a
                                        href="edit_shopkeeper.php?id=<?= e($shopkeeper['id']) ?>"
                                        class="action-btn edit-btn"
                                    >
                                        Edit
                                    </a>

                                    <form method="POST">

                                        <input
                                            type="hidden"
                                            name="csrf_token"
                                            value="<?= e($_SESSION['csrf_token']) ?>"
                                        >

                                        <input type="hidden" name="action" value="toggle">

                                        <input
                                            type="hidden"
                                            name="id"
                                            value="<?= e($shopkeeper['id']) ?>"
                                        >

                                        <button type="submit" class="action-btn toggle-btn">
                                            <?= $shopkeeper['status'] === 'active'
                                                ? 'Deactivate'
                                                : 'Activate' ?>
                                        </button>

                                    </form>

                                    <form
                                        method="POST"
                                        onsubmit="return confirm('Kya aap waqai is shopkeeper ko delete karna chahte hain? Ye wapas nahi ho sakta.');"
                                    >

                                        <input
                                            type="hidden"
                                            name="csrf_token"
                                            value="<?= e($_SESSION['csrf_token']) ?>"
                                        >

                                        <input type="hidden" name="action" value="delete">

                                        <input
                                            type="hidden"
                                            name="id"
                                            value="<?= e($shopkeeper['id']) ?>"
                                        >

                                        <button type="submit" class="action-btn delete-btn">
                                            Delete
                                        </button>

                                    </form>

                                </div>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php else: ?>

                    <tr>
                        <td colspan="6">
                            <div class="empty">
                                No shopkeepers found.
                            </div>
                        </td>
                    </tr>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

    </section>

</div>

</body>
</html>
