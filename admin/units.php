
<?php
session_start();

require_once __DIR__ . '/../config/database.php';

// Login and role verification
if (!isset($_SESSION['user_id'])) {
    header('Location: ../auth/login.php');
    exit;
}

if (($_SESSION['role'] ?? '') !== 'ADMIN') {
    http_response_code(403);
    exit('Access denied.');
}

// CSRF protection
if (empty($_SESSION['units_csrf'])) {
    $_SESSION['units_csrf'] = bin2hex(random_bytes(32));
}

function e($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

$message = $_GET['message'] ?? '';
$error = '';
$editUnit = null;

$search = trim($_GET['search'] ?? '');
$showForm = isset($_GET['add']) || isset($_GET['edit']);

// Save or update unit
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!hash_equals(
            $_SESSION['units_csrf'],
            $_POST['csrf_token'] ?? ''
        )) {
            throw new Exception('Invalid request. Please refresh the page.');
        }

        $id = (int)($_POST['id'] ?? 0);
        $unitName = trim($_POST['unit_name'] ?? '');
        $abbreviation = trim($_POST['abbreviation'] ?? '');

        if ($unitName === '') {
            throw new Exception('Unit Name is required.');
        }

        // Check duplicate unit name
        $check = $pdo->prepare("
            SELECT COUNT(*)
            FROM units
            WHERE LOWER(unit_name) = LOWER(?)
              AND id != ?
        ");
        $check->execute([$unitName, $id]);

        if ((int)$check->fetchColumn() > 0) {
            throw new Exception('This Unit already exists.');
        }

        // Check duplicate abbreviation
        if ($abbreviation !== '') {
            $check = $pdo->prepare("
                SELECT COUNT(*)
                FROM units
                WHERE LOWER(abbreviation) = LOWER(?)
                  AND id != ?
            ");
            $check->execute([$abbreviation, $id]);

            if ((int)$check->fetchColumn() > 0) {
                throw new Exception('This abbreviation is already in use.');
            }
        }

        if ($id > 0) {
            $stmt = $pdo->prepare("
                UPDATE units
                SET unit_name = ?,
                    abbreviation = ?
                WHERE id = ?
            ");

            $stmt->execute([
                $unitName,
                $abbreviation ?: null,
                $id
            ]);

            $message = 'Unit updated successfully.';

        } else {
            $stmt = $pdo->prepare("
                INSERT INTO units
                    (unit_name, abbreviation)
                VALUES (?, ?)
            ");

            $stmt->execute([
                $unitName,
                $abbreviation ?: null
            ]);

            $message = 'Unit registered successfully.';
        }

        header('Location: units.php?message=' . urlencode($message));
        exit;

    } catch (PDOException $ex) {
        error_log('OMP Units error: ' . $ex->getMessage());
        $error = 'Unable to save unit. Please try again.';
    } catch (Exception $ex) {
        $error = $ex->getMessage();
    }
}

// Delete unit
if (isset($_GET['delete'])) {
    try {
        if (!hash_equals(
            $_SESSION['units_csrf'],
            $_GET['token'] ?? ''
        )) {
            throw new Exception('Invalid delete request.');
        }

        $id = (int)$_GET['delete'];

        // Prevent deletion if unit is used by an item
        $check = $pdo->prepare("
            SELECT COUNT(*)
            FROM items
            WHERE unit_id = ?
        ");
        $check->execute([$id]);

        if ((int)$check->fetchColumn() > 0) {
            throw new Exception(
                'This unit is already used by items and cannot be deleted.'
            );
        }

        $stmt = $pdo->prepare("
            DELETE FROM units WHERE id = ?
        ");
        $stmt->execute([$id]);

        header('Location: units.php?message=' .
            urlencode('Unit deleted successfully.'));
        exit;

    } catch (PDOException $ex) {
        error_log('OMP Unit delete error: ' . $ex->getMessage());
        $error = 'Unable to delete unit.';
    } catch (Exception $ex) {
        $error = $ex->getMessage();
    }
}

// Load unit for editing
if (isset($_GET['edit'])) {
    $stmt = $pdo->prepare("
        SELECT * FROM units WHERE id = ?
    ");
    $stmt->execute([(int)$_GET['edit']]);
    $editUnit = $stmt->fetch();

    if (!$editUnit) {
        $error = 'Unit not found.';
        $showForm = false;
    }
}

// Load units
$sql = "
    SELECT
        u.id,
        u.unit_name,
        u.abbreviation,
        COUNT(i.id) AS item_count
    FROM units u
    LEFT JOIN items i ON i.unit_id = u.id
";

$params = [];

if ($search !== '') {
    $sql .= "
        WHERE u.unit_name LIKE ?
           OR u.abbreviation LIKE ?
    ";

    $term = '%' . $search . '%';
    $params = [$term, $term];
}

$sql .= "
    GROUP BY u.id, u.unit_name, u.abbreviation
    ORDER BY u.unit_name ASC
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$units = $stmt->fetchAll();

?>

<!DOCTYPE html>
<html lang="en">

<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Units Management | OMP</title>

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
.search-box input {
    width: 100%;
    padding: 11px;
    border: 1px solid #ccd3dc;
    border-radius: 5px;
    font-size: 14px;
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
    min-width: 650px;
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
    <h2>OMP | Units Management</h2>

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
                    + Add New Units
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
                <?= $editUnit ? 'Edit Unit' : 'Add New Unit' ?>
            </h3>

            <form method="POST"
                  action="units.php<?= $editUnit ? '?edit=' . (int)$editUnit['id'] : '' ?>">

                <input type="hidden" name="csrf_token"
                       value="<?= e($_SESSION['units_csrf']) ?>">

                <input type="hidden" name="id"
                       value="<?= e($editUnit['id'] ?? '') ?>">

                <div class="field">

                    <label>Unit Name *</label>

                    <input
                        type="text"
                        name="unit_name"
                        maxlength="100"
                        required
                        placeholder="Example: Piece"
                        value="<?= e($editUnit['unit_name'] ?? '') ?>">

                </div>

                <div class="field">

                    <label>Abbreviation</label>

                    <input
                        type="text"
                        name="abbreviation"
                        maxlength="30"
                        placeholder="Example: PCS"
                        value="<?= e($editUnit['abbreviation'] ?? '') ?>">

                </div>

                <button type="submit" class="btn btn-primary">
                    <?= $editUnit ? 'Update Unit' : 'Save Unit' ?>
                </button>

                <a href="units.php" class="btn btn-secondary">
                    Cancel
                </a>

            </form>

        </div>

    <?php else: ?>

        <div class="card">

            <h3>Registered Units</h3>

            <form method="GET" class="search-box">

                <input
                    type="text"
                    name="search"
                    placeholder="Search Unit Name or Abbreviation..."
                    value="<?= e($search) ?>">

                <button type="submit" class="btn btn-primary">
                    Search
                </button>

                <a href="units.php" class="btn btn-secondary">
                    Clear
                </a>

            </form>

            <div class="table-wrap">

                <table>

                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Unit Name</th>
                            <th>Abbreviation</th>
                            <th>Items</th>
                            <th>Action</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php if (empty($units)): ?>

                        <tr>
                            <td colspan="5">No units registered yet.</td>
                        </tr>

                    <?php else: ?>

                        <?php foreach ($units as $index => $unit): ?>

                            <tr>

                                <td><?= $index + 1 ?></td>

                                <td><?= e($unit['unit_name']) ?></td>

                                <td><?= e($unit['abbreviation'] ?? '-') ?></td>

                                <td><?= (int)$unit['item_count'] ?></td>

                                <td>

                                    <div class="actions">

                                        <a
                                            class="icon-btn btn-edit"
                                            title="Edit"
                                            href="units.php?edit=<?= (int)$unit['id'] ?>">
                                            ✏️
                                        </a>

                                        <a
                                            class="icon-btn btn-delete"
                                            title="Delete"
                                            href="units.php?delete=<?= (int)$unit['id'] ?>&token=<?= e($_SESSION['units_csrf']) ?>"
                                            onclick="return confirm('Are you sure you want to delete this unit?');">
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
