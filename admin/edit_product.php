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

$stmt = $pdo->prepare("SELECT * FROM products WHERE id = ? LIMIT 1");
$stmt->execute([$id]);
$product = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$product) {
    http_response_code(404);
    exit("Product not found.");
}

$categories = [];

try {
    $categories = $pdo->query("SELECT id, name FROM categories ORDER BY name ASC")
                      ->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $ex) {
    error_log($ex->getMessage());
}

$categoryIds = array_map('intval', array_column($categories, 'id'));

$message = '';
$messageType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        exit("Invalid request!");
    }

    try {
        $name = trim($_POST['name'] ?? '');
        $partNumber = trim($_POST['part_number'] ?? '');
        $categoryId = (int)($_POST['category_id'] ?? 0);
        $brand = trim($_POST['brand'] ?? '');
        $purchase = $_POST['purchase_price'] ?? '';
        $sale = $_POST['selling_price'] ?? '';
        $stock = $_POST['quantity'] ?? '';
        $alert = $_POST['low_stock_alert'] ?? '';
        $description = trim($_POST['description'] ?? '');

        if ($name === '') {
            throw new Exception("Product name is required.");
        }

        if ($categoryId !== 0 && !in_array($categoryId, $categoryIds, true)) {
            throw new Exception("Invalid category.");
        }

        if (
            !is_numeric($purchase) || $purchase < 0 ||
            !is_numeric($sale) || $sale < 0
        ) {
            throw new Exception("Prices must be valid numbers (0 or more).");
        }

        if (
            filter_var($stock, FILTER_VALIDATE_INT) === false || $stock < 0 ||
            filter_var($alert, FILTER_VALIDATE_INT) === false || $alert < 0
        ) {
            throw new Exception("Stock values must be whole numbers (0 or more).");
        }

        if ($partNumber !== '') {
            $check = $pdo->prepare("
                SELECT id FROM products
                WHERE part_number = ? AND id <> ?
                LIMIT 1
            ");
            $check->execute([$partNumber, $id]);

            if ($check->fetch()) {
                throw new Exception("Ye part number kisi aur product ka hai.");
            }
        }

        $update = $pdo->prepare("
            UPDATE products
            SET product_name = ?, part_number = ?, category_id = ?, brand = ?,
                purchase_price = ?, selling_price = ?, quantity = ?,
                low_stock_alert = ?, description = ?
            WHERE id = ?
        ");

        $update->execute([
            $name,
            $partNumber !== '' ? $partNumber : null,
            $categoryId !== 0 ? $categoryId : null,
            $brand !== '' ? $brand : null,
            (float)$purchase,
            (float)$sale,
            (int)$stock,
            (int)$alert,
            $description !== '' ? $description : null,
            $id
        ]);
        $changes = [];

        if ($product['product_name'] !== $name) {
            $changes[] = 'naam: ' . $product['product_name'] . ' -> ' . $name;
        }
        if ((float)$product['purchase_price'] !== (float)$purchase) {
            $changes[] = 'purchase: ' . number_format((float)$product['purchase_price'], 2) . ' -> ' . number_format((float)$purchase, 2);
        }
        if ((float)$product['selling_price'] !== (float)$sale) {
            $changes[] = 'selling: ' . number_format((float)$product['selling_price'], 2) . ' -> ' . number_format((float)$sale, 2);
        }
        if ((int)$product['quantity'] !== (int)$stock) {
            $changes[] = 'stock: ' . (int)$product['quantity'] . ' -> ' . (int)$stock;
        }

        log_activity($pdo, 'PRODUCT_UPDATED', $name . ' | ' . ($changes ? implode(', ', $changes) : 'koi badlao nahi'));
        $message = "Product updated successfully!";
        $messageType = "success";

        // Form mein naya data dikhane ke liye dobara load karein
        $stmt->execute([$id]);
        $product = $stmt->fetch(PDO::FETCH_ASSOC);

    } catch (PDOException $ex) {
        error_log($ex->getMessage());
        $message = "Database error occurred.";
        $messageType = "error";

    } catch (Exception $ex) {
        $message = $ex->getMessage();
        $messageType = "error";
    }
}

$currentCategory = (int)($product['category_id'] ?? 0);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Edit Product | Auto Parts</title>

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

h1 { color: #d6b56d; }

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
}

.form-grid {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 18px;
}

.form-group label {
    display: block;
    color: #d6b56d;
    margin-bottom: 8px;
}

.form-group input,
.form-group select {
    width: 100%;
    padding: 13px;
    background: #0d0c0b;
    border: 1px solid #49402f;
    border-radius: 7px;
    color: white;
}

.form-group input:focus,
.form-group select:focus {
    outline: none;
    border-color: #d6b56d;
}

.span-3 { grid-column: 1 / -1; }

.primary-btn {
    background: #d6b56d;
    color: #111;
    border: none;
    padding: 13px 20px;
    border-radius: 7px;
    font-weight: bold;
    cursor: pointer;
    margin-top: 20px;
}

.message { padding: 13px; margin-bottom: 20px; border-radius: 7px; }
.success { background: #12351d; color: #65d982; }
.error { background: #451b20; color: #ff8992; }

@media(max-width: 800px) {
    .form-grid { grid-template-columns: repeat(2, 1fr); }
}

@media(max-width: 560px) {
    body { padding: 15px; }
    .form-grid { grid-template-columns: 1fr; }
    .header { align-items: flex-start; flex-direction: column; }
}
</style>
</head>

<body>
<div class="container">

    <div class="header">
        <h1>Edit Product</h1>
        <a href="products.php" class="back-btn">Back to Products</a>
    </div>

    <?php if ($message): ?>
        <div class="message <?= e($messageType) ?>">
            <?= e($message) ?>
        </div>
    <?php endif; ?>

    <section class="card">
        <form method="POST">

            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
            <input type="hidden" name="id" value="<?= e($product['id']) ?>">

            <div class="form-grid">

                <div class="form-group">
                    <label>Product Name *</label>
                    <input type="text" name="name" maxlength="255"
                           value="<?= e($product['product_name']) ?>" required>
                </div>

                <div class="form-group">
                    <label>Part Number (Optional)</label>
                    <input type="text" name="part_number" maxlength="60"
                           value="<?= e($product['part_number'] ?? '') ?>">
                </div>

                <div class="form-group">
                    <label>Category (Optional)</label>
                    <select name="category_id">
                        <option value="0">No category</option>
                        <?php foreach ($categories as $c): ?>
                            <option value="<?= e($c['id']) ?>"
                                <?= $currentCategory === (int)$c['id'] ? 'selected' : '' ?>>
                                <?= e($c['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label>Brand (Optional)</label>
                    <input type="text" name="brand" maxlength="80"
                           value="<?= e($product['brand'] ?? '') ?>">
                </div>

                <div class="form-group">
                    <label>Purchase Price *</label>
                    <input type="number" name="purchase_price" min="0" step="0.01"
                           value="<?= e($product['purchase_price']) ?>" required>
                </div>

                <div class="form-group">
                    <label>Selling Price *</label>
                    <input type="number" name="selling_price" min="0" step="0.01"
                           value="<?= e($product['selling_price']) ?>" required>
                </div>

                <div class="form-group">
                    <label>Quantity *</label>
                    <input type="number" name="quantity" min="0" step="1"
                           value="<?= e($product['quantity']) ?>" required>
                </div>

                <div class="form-group">
                    <label>Low Stock Alert *</label>
                    <input type="number" name="low_stock_alert" min="0" step="1"
                           value="<?= e($product['low_stock_alert']) ?>" required>
                </div>

                <div class="form-group span-3">
                    <label>Description (Optional)</label>
                    <input type="text" name="description" maxlength="500"
                           value="<?= e($product['description'] ?? '') ?>">
                </div>

            </div>

            <button type="submit" class="primary-btn">Save Changes</button>

        </form>
    </section>

</div>
</body>
</html>