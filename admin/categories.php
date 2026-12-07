
<?php
session_start();

require_once __DIR__ . '/../config/database.php';

// Login and permission verification
if (!isset($_SESSION['user_id'])) {
    header('Location: ../auth/login.php');
    exit;
}

if (($_SESSION['role'] ?? '') !== 'ADMIN') {
    http_response_code(403);
    exit('Access denied.');
}

// CSRF protection
if (empty($_SESSION['categories_csrf'])) {
    $_SESSION['categories_csrf'] = bin2hex(random_bytes(32));
}

function e($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

$message = $_GET['message'] ?? '';
$error = '';
$editCategory = null;
$showForm = isset($_GET['add']) || isset($_GET['edit']);

$search = trim($_GET['search'] ?? '');

// Save or update category
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!hash_equals(
            $_SESSION['categories_csrf'],
            $_POST['csrf_token'] ?? ''
        )) {
            throw new Exception('Invalid request. Please refresh the page.');
        }

        $id = (int)($_POST['id'] ?? 0);
        $categoryName = trim($_POST['category_name'] ?? '');
        $description = trim($_POST['description'] ?? '');

        if ($categoryName === '') {
            throw new Exception('Category Name is required.');
        }

        // Check duplicate category name
        $check = $pdo->prepare("
            SELECT COUNT(*)
            FROM categories
            WHERE LOWER(category_name) = LOWER(?)
              AND id != ?
        ");
        $check->execute([$categoryName, $id]);

        if ((int)$check->fetchColumn() > 0) {
            throw new Exception('This Category already exists.');
        }

        if ($id > 0) {
            $stmt = $pdo->prepare("
                UPDATE categories
                SET category_name = ?,
                    description = ?
                WHERE id = ?
            ");

            $stmt->execute([
                $categoryName,
                $description ?: null,
                $id
            ]);

            $message = 'Category updated successfully.';
        } else {
            $stmt = $pdo->prepare("
                INSERT INTO categories
                    (category_name, description)
                VALUES (?, ?)
            ");

            $stmt->execute([
                $categoryName,
                $description ?: null
            ]);

            $message = 'Category registered successfully.';
        }

        header('Location: categories.php?message=' . urlencode($message));
        exit;

    } catch (PDOException $ex) {
        error_log('OMP Categories error: ' . $ex->getMessage());
        $error = 'Unable to save category. Please try again.';
    } catch (Exception $ex) {
        $error = $ex->getMessage();
    }
}

// Delete category
if (isset($_GET['delete'])) {
    try {
        if (!hash_equals(
            $_SESSION['categories_csrf'],
            $_GET['token'] ?? ''
        )) {
            throw new Exception('Invalid delete request.');
        }

        $id = (int)$_GET['delete'];

        // Prevent deletion if category is used by an item
        $check = $pdo->prepare("
            SELECT COUNT(*)
            FROM items
            WHERE category_id = ?
        ");
        $check->execute([$id]);

        if ((int)$check->fetchColumn() > 0) {
            throw new Exception(
                'This category is already used by items and cannot be deleted.'
            );
        }

        $stmt = $pdo->prepare("
            DELETE FROM categories WHERE id = ?
        ");
        $stmt->execute([$id]);

        header('Location: categories.php?message=' .
            urlencode('Category deleted successfully.'));
        exit;

    } catch (PDOException $ex) {
        error_log('OMP Category delete error: ' . $ex->getMessage());
        $error = 'Unable to delete category.';
    } catch (Exception $ex) {
        $error = $ex->getMessage();
    }
}

// Load category for editing
if (isset($_GET['edit'])) {
    $stmt = $pdo->prepare("
        SELECT * FROM categories WHERE id = ?
    ");
    $stmt->execute([(int)$_GET['edit']]);
    $editCategory = $stmt->fetch();

    if (!$editCategory) {
        $error = 'Category not found.';
        $showForm = false;
    }
}

// Load categories
$sql = "
    SELECT
        c.id,
        c.category_name,
        c.description,
        c.created_at,
        COUNT(i.id) AS item_count
    FROM categories c
    LEFT JOIN items i ON i.category_id = c.id
";

$params = [];

if ($search !== '') {
    $sql .= "
        WHERE c.category_name LIKE ?
           OR c.description LIKE ?
    ";

    $term = '%' . $search . '%';
    $params = [$term, $term];
}

$sql .= "
    GROUP BY
        c.id,
        c.category_name,
        c.description,
        c.created_at
    ORDER BY c.category_name ASC
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$categories = $stmt->fetchAll();

?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Categories Management | OMP</title>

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
    max-width: 1200px;
    margin: 25px auto;
    padding: 0 18px;
}

.top-bar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 20px;
    gap: 12px;
    flex-wrap: wrap;
}

.top-bar a {
    text-decoration: none;
    color: #1765a5;
    font-weight: bold;
}

.card {
    background: white;
    border-radius: 8px;
    padding: 22px;
    margin-bottom: 22px;
    box-shadow: 0 2px 8px rgba(0,0,0,.05);
}

.card h3 {
    margin-top: 0;
}

.btn {
    display: inline-block;
    padding: 10px 16px;
    border: none;
    border-radius: 5px;
    cursor: pointer;
    text-decoration: none;
    font-size: 14px;
}

.btn-primary {
    background: #17365d;
    color: white;
}

.btn-secondary {
    background: #e5e9ef;
    color: #263445;
}

.btn-edit {
    background: #e8f1fb;
    color: #1765a5;
}

.btn-delete {
    background: #fde8e8;
    color: #b32626;
}

.field {
    margin-bottom: 16px;
}

.field label {
    display: block;
    margin-bottom: 7px;
    font-weight: bold;
    font-size: 14px;
}

.field input,
.field textarea,
.search-box input {
    width: 100%;
    padding: 11px;
    border: 1px solid #ccd3dc;
    border-radius: 5px;
    font-size: 14px;
}

.field textarea {
    min-height: 85px;
    resize: vertical;
}

.search-box {
    display: flex;
    gap: 10px;
    margin-bottom: 18px;
    flex-wrap: wrap;
}

.search-box input {
    max-width: 400px;
}

.alert {
    padding: 12px 15px;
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

.table-wrap {
    overflow-x: auto;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 700px;
}

th, td {
    text-align: left;
    padding: 13px 10px;
    border-bottom: 1px solid #e8ebef;
    font-size: 14px;
}

th {
    background: #f2f5f8;
}

.actions {
    display: flex;
    gap: 7px;
}

.icon-btn {
    width: 35px;
    height: 35px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    border-radius: 5px;
    text-decoration: none;
    border: none;
    cursor: pointer;
    font-size: 17px;
}

@media(max-width: 650px) {
    .header {
        padding: 15px;
    }
}
</style>
</head>

<body>

<div class="header">
    <h2>OMP | Categories Management</h2>

    <div>
        <a href="dashboard.php">Dashboard</a>
        <a href="../auth/logout.php">Logout</a>
    </div>
</div>

<div class="container">

   
    <div class="top-bar">

        <?php if ($showForm): ?>

            <a href="categories.php">← Back to List</a>

        <?php else: ?>

            <a href="dashboard.php">← Back to Dashboard</a>

            <a class="btn btn-primary" href="categories.php?add=1">
                + Add New Category
            </a>

        <?php endif; ?>

    </div>


    <?php if ($message): ?>
        <div class="alert success"><?= e($message) ?></div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="alert danger"><?= e($error) ?></div>
    <?php endif; ?>

    <?php if ($showForm): ?>

        <div class="card">

            <h3>
                <?= $editCategory ? 'Edit Category' : 'Add New Category' ?>
            </h3>

            <form method="POST" action="categories.php<?= $editCategory ? '?edit=' . (int)$editCategory['id'] : '' ?>">

                <input type="hidden" name="csrf_token"
                       value="<?= e($_SESSION['categories_csrf']) ?>">

                <input type="hidden" name="id"
                       value="<?= e($editCategory['id'] ?? '') ?>">

                <div class="field">
                    <label>Category Name *</label>
                    <input
                        type="text"
                        name="category_name"
                        maxlength="100"
                        required
                        placeholder="Example: Stationery"
                        value="<?= e($editCategory['category_name'] ?? '') ?>">
                </div>

                <div class="field">
                    <label>Description</label>
                    <textarea
                        name="description"
                        placeholder="Optional description"><?= e($editCategory['description'] ?? '') ?></textarea>
                </div>

                <button type="submit" class="btn btn-primary">
                    <?= $editCategory ? 'Update Category' : 'Save Category' ?>
                </button>

                <a href="categories.php" class="btn btn-secondary">
                    Cancel
                </a>

            </form>

        </div>

    <?php else: ?>

        <div class="card">

            <h3>Registered Categories</h3>

            <form method="GET" class="search-box">

                <input
                    type="text"
                    name="search"
                    placeholder="Search Category..."
                    value="<?= e($search) ?>">

                <button type="submit" class="btn btn-primary">
                    Search
                </button>

                <a href="categories.php" class="btn btn-secondary">
                    Clear
                </a>

            </form>

            <div class="table-wrap">

                <table>

                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Category Name</th>
                            <th>Description</th>
                            <th>Items</th>
                            <th>Created Date</th>
                            <th>Action</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php if (empty($categories)): ?>

                        <tr>
                            <td colspan="6">No categories registered yet.</td>
                        </tr>

                    <?php else: ?>

                        <?php foreach ($categories as $index => $category): ?>

                            <tr>
                                <td><?= $index + 1 ?></td>

                                <td><?= e($category['category_name']) ?></td>

                                <td><?= e($category['description'] ?? '-') ?></td>

                                <td><?= (int)$category['item_count'] ?></td>

                                <td><?= e($category['created_at'] ?? '-') ?></td>

                                <td>
                                    <div class="actions">

                                        <a
                                            class="icon-btn btn-edit"
                                            title="Edit"
                                            href="categories.php?edit=<?= (int)$category['id'] ?>">
                                            ✏️
                                        </a>

                                        <a
                                            class="icon-btn btn-delete"
                                            title="Delete"
                                            href="categories.php?delete=<?= (int)$category['id'] ?>&token=<?= e($_SESSION['categories_csrf']) ?>"
                                            onclick="return confirm('Are you sure you want to delete this category?');">
                                            🗑️
                                        </a>

                                    </div>
                                </td>
                            </tr>

                        <?php endforeach; ?>

                    <?php endif; ?>

                    </tbody>

                </table>

            </div>

        </div>

    <?php endif; ?>

</div>

</body>
</html>
