
<?php
session_start();

require_once __DIR__ . '/../config/database.php';

// Security
if (!isset($_SESSION['user_id'])) {
    header('Location: ../auth/login.php');
    exit;
}

if (($_SESSION['role'] ?? '') !== 'ADMIN') {
    http_response_code(403);
    exit('Access denied.');
}

// CSRF protection
if (empty($_SESSION['items_csrf'])) {
    $_SESSION['items_csrf'] = bin2hex(random_bytes(32));
}

function e($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

$message = $_SESSION['items_message'] ?? '';
$error = '';
unset($_SESSION['items_message']);

$search = trim($_GET['search'] ?? '');
$editItem = null;

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!hash_equals(
            $_SESSION['items_csrf'],
            $_POST['csrf_token'] ?? ''
        )) {
            throw new Exception('Invalid request. Please refresh the page.');
        }

        $action = $_POST['action'] ?? '';

        // DELETE ITEM
        if ($action === 'delete') {
            $id = (int)($_POST['id'] ?? 0);

            if ($id <= 0) {
                throw new Exception('Invalid item selected.');
            }

            // Prevent deletion if item has stock transaction history
            $check = $pdo->prepare(
                "SELECT COUNT(*)
                 FROM stock_transaction_lines
                 WHERE item_id = ?"
            );
            $check->execute([$id]);

            if ((int)$check->fetchColumn() > 0) {
                throw new Exception(
                    'This item has stock transaction history and cannot be permanently deleted. Please edit it and set its status to Inactive.'
                );
            }

            $stmt = $pdo->prepare("DELETE FROM items WHERE id = ?");
            $stmt->execute([$id]);

            $_SESSION['items_message'] = 'Item deleted successfully.';
            header('Location: items.php');
            exit;
        }

        // SAVE OR UPDATE ITEM
        if ($action === 'save') {
            $id = (int)($_POST['id'] ?? 0);

            $itemCode = trim($_POST['item_code'] ?? '');
            $itemName = trim($_POST['item_name'] ?? '');
            $categoryId = (int)($_POST['category_id'] ?? 0);
            $unitId = (int)($_POST['unit_id'] ?? 0);
            $description = trim($_POST['description'] ?? '');
            $minimumStock = $_POST['minimum_stock'] ?? '0';
            $isActive = isset($_POST['is_active']) ? 1 : 0;

            if ($itemCode === '' || $itemName === '') {
                throw new Exception('Item Code and Item Name are required.');
            }

            if (!is_numeric($minimumStock) || (float)$minimumStock < 0) {
                throw new Exception('Minimum Stock must be zero or greater.');
            }

            // Validate category
            $check = $pdo->prepare(
                "SELECT COUNT(*) FROM categories WHERE id = ?"
            );
            $check->execute([$categoryId]);

            if (!$check->fetchColumn()) {
                throw new Exception('Please select a valid category.');
            }

            // Validate unit
            $check = $pdo->prepare(
                "SELECT COUNT(*) FROM units WHERE id = ?"
            );
            $check->execute([$unitId]);

            if (!$check->fetchColumn()) {
                throw new Exception('Please select a valid unit.');
            }

            // Check duplicate item code
            $duplicate = $pdo->prepare(
                "SELECT COUNT(*)
                 FROM items
                 WHERE item_code = ? AND id != ?"
            );
            $duplicate->execute([$itemCode, $id]);

            if ($duplicate->fetchColumn() > 0) {
                throw new Exception('This Item Code already exists.');
            }

            if ($id > 0) {
                $stmt = $pdo->prepare("
                    UPDATE items SET
                        item_code = ?,
                        item_name = ?,
                        category_id = ?,
                        unit_id = ?,
                        description = ?,
                        minimum_stock = ?,
                        is_active = ?,
                        updated_at = CURRENT_TIMESTAMP
                    WHERE id = ?
                ");

                $stmt->execute([
                    $itemCode,
                    $itemName,
                    $categoryId,
                    $unitId,
                    $description ?: null,
                    $minimumStock,
                    $isActive,
                    $id
                ]);

                $_SESSION['items_message'] = 'Item updated successfully.';
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO items (
                        item_code,
                        item_name,
                        category_id,
                        unit_id,
                        description,
                        minimum_stock,
                        is_active
                    ) VALUES (?, ?, ?, ?, ?, ?, ?)
                ");

                $stmt->execute([
                    $itemCode,
                    $itemName,
                    $categoryId,
                    $unitId,
                    $description ?: null,
                    $minimumStock,
                    $isActive
                ]);

                $_SESSION['items_message'] = 'Item registered successfully.';
            }

            header('Location: items.php');
            exit;
        }

    } catch (PDOException $ex) {
        error_log('OMP Items error: ' . $ex->getMessage());
        $error = 'Database error. Unable to complete this action.';
    } catch (Exception $ex) {
        $error = $ex->getMessage();
    }
}

// Load categories
$categories = $pdo->query("
    SELECT id, category_name
    FROM categories
    ORDER BY category_name
")->fetchAll();

// Load units
$units = $pdo->query("
    SELECT id, unit_name, abbreviation
    FROM units
    ORDER BY unit_name
")->fetchAll();

// Load item for editing
if (isset($_GET['edit'])) {
    $stmt = $pdo->prepare("SELECT * FROM items WHERE id = ?");
    $stmt->execute([(int)$_GET['edit']]);
    $editItem = $stmt->fetch();

    if (!$editItem) {
        $error = 'Item not found.';
    }
}

// Load items list
$sql = "
    SELECT
        i.id,
        i.item_code,
        i.item_name,
        i.minimum_stock,
        i.is_active,
        c.category_name,
        u.unit_name,
        u.abbreviation
    FROM items i
    LEFT JOIN categories c ON c.id = i.category_id
    LEFT JOIN units u ON u.id = i.unit_id
";

$params = [];

if ($search !== '') {
    $sql .= "
        WHERE i.item_code LIKE ?
           OR i.item_name LIKE ?
           OR c.category_name LIKE ?
    ";

    $term = '%' . $search . '%';
    $params = [$term, $term, $term];
}

$sql .= " ORDER BY i.item_name ASC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$items = $stmt->fetchAll();

// Form values
$formItem = $editItem ?: [];
$showForm = isset($_GET['add']) || isset($_GET['edit']);
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Items Management | OMP</title>

<style>
* {
    box-sizing: border-box;
}

body {
    margin: 0;
    font-family: Arial, sans-serif;
    background: #f4f6f9;
    color: #263445;
}

.header {
    background: #17365d;
    color: white;
    padding: 18px 25px;
    display: flex;
    justify-content: space-between;
    align-items: center;
}

.header h2 {
    margin: 0;
    font-size: 20px;
}

.header a {
    color: white;
    text-decoration: none;
    margin-left: 15px;
}

.container {
    max-width: 1250px;
    margin: 28px auto;
    padding: 0 18px;
}

.top-section {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    margin-bottom: 22px;
}

.top-section h2 {
    margin: 0;
    font-size: 22px;
}

.card {
    background: white;
    border-radius: 9px;
    padding: 22px;
    margin-bottom: 22px;
    box-shadow: 0 2px 8px rgba(0,0,0,.05);
}

.btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    border: none;
    padding: 10px 16px;
    border-radius: 5px;
    cursor: pointer;
    text-decoration: none;
    font-size: 14px;
    font-weight: bold;
}

.btn-primary {
    background: #1765a5;
    color: white;
}

.btn-secondary {
    background: #e5e9ef;
    color: #263445;
}

.search-box {
    display: flex;
    gap: 10px;
    margin-bottom: 18px;
}

.search-box input {
    width: 100%;
    max-width: 420px;
    padding: 11px;
    border: 1px solid #ccd3dc;
    border-radius: 5px;
}

.table-wrap {
    overflow-x: auto;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 850px;
}

th, td {
    text-align: left;
    padding: 14px 11px;
    border-bottom: 1px solid #e8ebef;
    font-size: 14px;
}

th {
    background: #f2f5f8;
    color: #34465a;
}

.status-active {
    color: #168044;
    font-weight: bold;
}

.status-inactive {
    color: #b33b3b;
    font-weight: bold;
}

.actions {
    display: flex;
    gap: 8px;
}

.icon-btn {
    width: 34px;
    height: 34px;
    border: none;
    border-radius: 5px;
    cursor: pointer;
    font-size: 17px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
}

.edit-btn {
    background: #e8f1fb;
    color: #1765a5;
}

.delete-btn {
    background: #fde8e8;
    color: #b32626;
}

.alert {
    padding: 13px 15px;
    border-radius: 5px;
    margin-bottom: 18px;
}

.success {
    background: #e4f5e9;
    color: #176b35;
}

.danger {
    background: #fde8e8;
    color: #a12626;
}

/* Modal form */
.modal {
    position: fixed;
    inset: 0;
    background: rgba(20, 35, 55, .55);
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 18px;
    z-index: 1000;
}

.modal-content {
    background: white;
    width: 100%;
    max-width: 700px;
    max-height: 90vh;
    overflow-y: auto;
    border-radius: 9px;
    padding: 25px;
}

.modal-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 22px;
}

.modal-header h3 {
    margin: 0;
}

.close-btn {
    text-decoration: none;
    color: #555;
    font-size: 26px;
    font-weight: bold;
}

.form-grid {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 17px;
}

.field label {
    display: block;
    margin-bottom: 7px;
    font-weight: bold;
    font-size: 14px;
}

.field input,
.field select,
.field textarea {
    width: 100%;
    padding: 11px;
    border: 1px solid #ccd3dc;
    border-radius: 5px;
    font-size: 14px;
}

.field textarea {
    resize: vertical;
    min-height: 75px;
}

.full-width {
    grid-column: 1 / -1;
}

.checkbox {
    display: flex;
    align-items: center;
    gap: 9px;
    margin-top: 10px;
}

.checkbox input {
    width: auto;
}

.form-actions {
    display: flex;
    gap: 10px;
    margin-top: 8px;
}

@media(max-width: 650px) {
    .form-grid {
        grid-template-columns: 1fr;
    }

    .full-width {
        grid-column: auto;
    }

    .top-section {
        align-items: flex-start;
        flex-direction: column;
    }

    .header {
        padding: 15px;
    }
}
</style>
</head>

<body>

<div class="header">
    <h2>OMP | Items Management</h2>

    <div>
        <a href="dashboard.php">Dashboard</a>
        <a href="../auth/logout.php">Logout</a>
    </div>
</div>

<div class="container">

    <div class="top-section">
        <div>
            <h2>Items List</h2>
            <p>Manage registered stock items.</p>
        </div>

        <a href="items.php?add=1" class="btn btn-primary">
            + Add New Item
        </a>
    </div>

    <?php if ($message): ?>
        <div class="alert success"><?= e($message) ?></div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="alert danger"><?= e($error) ?></div>
    <?php endif; ?>

    <div class="card">

        <form method="GET" class="search-box">
            <input
                type="text"
                name="search"
                placeholder="Search Item Code, Name or Category..."
                value="<?= e($search) ?>"
            >

            <button type="submit" class="btn btn-primary">
                Search
            </button>

            <a href="items.php" class="btn btn-secondary">
                Clear
            </a>
        </form>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Item Code</th>
                        <th>Item Name</th>
                        <th>Category</th>
                        <th>Unit</th>
                        <th>Minimum Stock</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                </thead>

                <tbody>
                <?php if (empty($items)): ?>

                    <tr>
                        <td colspan="8">No items registered yet.</td>
                    </tr>

                <?php else: ?>

                    <?php foreach ($items as $index => $item): ?>
                        <tr>
                            <td><?= $index + 1 ?></td>

                            <td><?= e($item['item_code']) ?></td>

                            <td><?= e($item['item_name']) ?></td>

                            <td><?= e($item['category_name'] ?? '-') ?></td>

                            <td>
                                <?= e($item['unit_name'] ?? '-') ?>
                                <?= $item['abbreviation']
                                    ? ' (' . e($item['abbreviation']) . ')'
                                    : '' ?>
                            </td>

                            <td><?= e($item['minimum_stock']) ?></td>

                            <td>
                                <?php if ((int)$item['is_active'] === 1): ?>
                                    <span class="status-active">Active</span>
                                <?php else: ?>
                                    <span class="status-inactive">Inactive</span>
                                <?php endif; ?>
                            </td>

                            <td>
                                <div class="actions">

                                    <a
                                        class="icon-btn edit-btn"
                                        href="items.php?edit=<?= (int)$item['id'] ?>"
                                        title="Edit Item"
                                        aria-label="Edit Item"
                                    >✏️</a>

                                    <form
                                        method="POST"
                                        onsubmit="return confirm('Are you sure you want to delete this item?');"
                                    >
                                        <input type="hidden" name="csrf_token"
                                            value="<?= e($_SESSION['items_csrf']) ?>">

                                        <input type="hidden" name="action" value="delete">

                                        <input type="hidden" name="id"
                                            value="<?= (int)$item['id'] ?>">

                                        <button
                                            type="submit"
                                            class="icon-btn delete-btn"
                                            title="Delete Item"
                                            aria-label="Delete Item"
                                        >🗑️</button>
                                    </form>

                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>

                <?php endif; ?>
                </tbody>
            </table>
        </div>

    </div>
</div>

<?php if ($showForm): ?>

<div class="modal">
    <div class="modal-content">

        <div class="modal-header">
            <h3>
                <?= $editItem ? 'Update Item' : 'Register New Item' ?>
            </h3>

            <a href="items.php" class="close-btn" title="Close">&times;</a>
        </div>

        <?php if (empty($categories) || empty($units)): ?>

            <div class="alert danger">
                Please register at least one Category and one Unit before registering items.
            </div>

        <?php else: ?>

        <form method="POST" action="items.php">

            <input type="hidden" name="csrf_token"
                value="<?= e($_SESSION['items_csrf']) ?>">

            <input type="hidden" name="action" value="save">

            <input type="hidden" name="id"
                value="<?= e($formItem['id'] ?? '') ?>">

            <div class="form-grid">

                <div class="field">
                    <label>Item Code *</label>

                    <input
                        type="text"
                        name="item_code"
                        required
                        placeholder="Example: OMP-ITM-001"
                        value="<?= e($formItem['item_code'] ?? '') ?>"
                    >
                </div>

                <div class="field">
                    <label>Item Name *</label>

                    <input
                        type="text"
                        name="item_name"
                        required
                        placeholder="Example: KALAMU"
                        value="<?= e($formItem['item_name'] ?? '') ?>"
                    >
                </div>

                <div class="field">
                    <label>Category *</label>

                    <select name="category_id" required>
                        <option value="">Select Category</option>

                        <?php foreach ($categories as $category): ?>
                            <option
                                value="<?= (int)$category['id'] ?>"
                                <?= (string)($formItem['category_id'] ?? '') ===
                                    (string)$category['id'] ? 'selected' : '' ?>
                            >
                                <?= e($category['category_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="field">
                    <label>Unit *</label>

                    <select name="unit_id" required>
                        <option value="">Select Unit</option>

                        <?php foreach ($units as $unit): ?>
                            <option
                                value="<?= (int)$unit['id'] ?>"
                                <?= (string)($formItem['unit_id'] ?? '') ===
                                    (string)$unit['id'] ? 'selected' : '' ?>
                            >
                                <?= e($unit['unit_name']) ?>
                                <?= $unit['abbreviation']
                                    ? ' (' . e($unit['abbreviation']) . ')'
                                    : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="field">
                    <label>Minimum Stock Level *</label>

                    <input
                        type="number"
                        name="minimum_stock"
                        min="0"
                        step="0.01"
                        required
                        value="<?= e($formItem['minimum_stock'] ?? '0') ?>"
                    >
                </div>

                <div class="field">
                    <label>Item Status</label>

                    <label class="checkbox">
                        <input
                            type="checkbox"
                            name="is_active"
                            value="1"
                            <?= (int)($formItem['is_active'] ?? 1) === 1
                                ? 'checked'
                                : '' ?>
                        >
                        Active
                    </label>
                </div>

                <div class="field full-width">
                    <label>Description</label>

                    <textarea
                        name="description"
                        placeholder="Optional item description"
                    ><?= e($formItem['description'] ?? '') ?></textarea>
                </div>

                <div class="field full-width">
                    <div class="form-actions">

                        <button type="submit" class="btn btn-primary">
                            <?= $editItem ? 'Update Item' : 'Save Item' ?>
                        </button>

                        <a href="items.php" class="btn btn-secondary">
                            Cancel
                        </a>

                    </div>
                </div>

            </div>
        </form>

        <?php endif; ?>

    </div>
</div>

<?php endif; ?>

</body>
</html>
