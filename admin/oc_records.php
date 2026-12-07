<?php
session_start();

require_once __DIR__ . '/../config/database.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: ../auth/login.php');
    exit;
}

if (($_SESSION['role'] ?? '') !== 'ADMIN') {
    http_response_code(403);
    exit('Access denied. Administrator permission is required.');
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function validDate($date) {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return false;
    }
    $parts = explode('-', $date);
    return checkdate((int)$parts[1], (int)$parts[2], (int)$parts[0]);
}

$message = '';
$messageType = 'error';

// ADD / UPDATE / DELETE
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (
        !isset($_POST['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])
    ) {
        exit('Invalid request. Please refresh the page and try again.');
    }

    $action = $_POST['action'] ?? '';

    if ($action === 'save') {
        $id = (int)($_POST['id'] ?? 0);
        $oc_name = trim($_POST['oc_name'] ?? '');
        $start_date = trim($_POST['start_date'] ?? '');
        $description = trim($_POST['description'] ?? '');

        if ($oc_name === '' || $start_date === '') {
            $message = 'Please fill in all required fields.';
        } elseif (!validDate($start_date)) {
            $message = 'Please enter a valid OC entry date.';
        } else {
            try {
                if ($id > 0) {
                    // OC Number is permanent and cannot be changed during editing.
                    $stmt = $pdo->prepare(
                        "UPDATE oc_records SET
                            oc_name = :oc_name,
                            start_date = :start_date,
                            description = :description
                         WHERE id = :id"
                    );
                    $stmt->execute([
                        ':oc_name' => $oc_name,
                        ':start_date' => $start_date,
                        ':description' => $description,
                        ':id' => $id
                    ]);

                    header('Location: oc_records.php?success=updated');
                    exit;
                } else {
                    // Create a temporary unique number, then replace it with
                    // OC- plus the database's auto-increment ID.
                    $pdo->beginTransaction();

                    $temporaryNumber = 'TMP' . bin2hex(random_bytes(6));

                    $stmt = $pdo->prepare(
                        "INSERT INTO oc_records
                            (oc_number, oc_name, start_date, end_date, description)
                         VALUES
                            (:oc_number, :oc_name, :start_date, NULL, :description)"
                    );
                    $stmt->execute([
                        ':oc_number' => $temporaryNumber,
                        ':oc_name' => $oc_name,
                        ':start_date' => $start_date,
                        ':description' => $description
                    ]);

                    $newId = (int)$pdo->lastInsertId();
                    $generatedNumber = 'OC-' . str_pad((string)$newId, 4, '0', STR_PAD_LEFT);

                    $updateNumber = $pdo->prepare(
                        "UPDATE oc_records SET oc_number = :oc_number WHERE id = :id"
                    );
                    $updateNumber->execute([
                        ':oc_number' => $generatedNumber,
                        ':id' => $newId
                    ]);

                    $pdo->commit();

                    header('Location: oc_records.php?success=added');
                    exit;
                }
            } catch (PDOException $ex) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log($ex->getMessage());
                $message = 'Unable to save OC record. Please check the information and try again.';
            } catch (Exception $ex) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $message = $ex->getMessage();
            }
        }
    }

    if ($action === 'delete') {
        $deleteId = (int)($_POST['id'] ?? 0);
        if ($deleteId > 0) {
            try {
                $stmt = $pdo->prepare("DELETE FROM oc_records WHERE id = ?");
                $stmt->execute([$deleteId]);
                header('Location: oc_records.php?success=deleted');
                exit;
            } catch (PDOException $ex) {
                error_log($ex->getMessage());
                $message = 'This OC record cannot be deleted because it may be linked to existing stock records.';
            }
        }
    }
}

// SUCCESS MESSAGES
if (isset($_GET['success'])) {
    $successMessages = [
        'added' => 'OC record registered successfully.',
        'updated' => 'OC record updated successfully.',
        'deleted' => 'OC record deleted successfully.'
    ];
    if (isset($successMessages[$_GET['success']])) {
        $message = $successMessages[$_GET['success']];
        $messageType = 'success';
    }
}

// SEARCH
$search = trim($_GET['search'] ?? '');

// EDIT MODE
$mode = $_GET['mode'] ?? '';
$editOC = null;

if ($mode === 'edit') {
    $editId = (int)($_GET['id'] ?? 0);
    $stmt = $pdo->prepare("SELECT * FROM oc_records WHERE id = ?");
    $stmt->execute([$editId]);
    $editOC = $stmt->fetch();

    if (!$editOC) {
        header('Location: oc_records.php');
        exit;
    }
}

// LOAD OC RECORDS
if ($search !== '') {
    $stmt = $pdo->prepare(
        "SELECT * FROM oc_records
         WHERE oc_number LIKE :search
            OR oc_name LIKE :search
            OR description LIKE :search
         ORDER BY id DESC"
    );
    $stmt->execute([':search' => '%' . $search . '%']);
} else {
    $stmt = $pdo->query("SELECT * FROM oc_records ORDER BY id DESC");
}
$ocList = $stmt->fetchAll();

// FORM VALUES
$formOC = $editOC ?: [
    'id' => '',
    'oc_number' => '',
    'oc_name' => '',
    'start_date' => '',
    'description' => ''
];

// Preserve entered values after validation errors
if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    ($_POST['action'] ?? '') === 'save' &&
    $message !== ''
) {
    $formOC = [
        'id' => $_POST['id'] ?? '',
        'oc_number' => !empty($_POST['id']) ? ($editOC['oc_number'] ?? '') : '',
        'oc_name' => $_POST['oc_name'] ?? '',
        'start_date' => $_POST['start_date'] ?? '',
        'description' => $_POST['description'] ?? ''
    ];
    $mode = !empty($formOC['id']) ? 'edit' : 'add';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>OMP | OC Records Management</title>
<style>
* { box-sizing: border-box; }
body {
    margin: 0;
    font-family: Arial, Helvetica, sans-serif;
    background: #f4f6f9;
    color: #333;
}
.top-bar {
    background: #17365d;
    color: white;
    padding: 17px 30px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 12px;
}
.top-bar h2 { margin: 0; font-size: 21px; }
.top-links { display: flex; gap: 18px; }
.top-links a { color: white; text-decoration: none; font-size: 14px; }
.container { max-width: 1200px; margin: 28px auto; padding: 0 20px; }
.back-link {
    display: inline-block;
    color: #17365d;
    text-decoration: none;
    font-weight: bold;
    margin-bottom: 20px;
}
.page-heading {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 15px;
    margin-bottom: 20px;
}
.page-heading h2 { margin: 0; color: #17365d; }
.card {
    background: white;
    padding: 22px;
    border-radius: 8px;
    box-shadow: 0 2px 9px rgba(0,0,0,0.07);
    margin-bottom: 22px;
}
.btn {
    display: inline-block;
    padding: 10px 16px;
    border: none;
    border-radius: 5px;
    text-decoration: none;
    cursor: pointer;
    font-size: 14px;
    font-weight: bold;
}
.btn-primary { background: #17365d; color: white; }
.btn-secondary { background: #6c757d; color: white; }
.btn-success { background: #198754; color: white; }
.search-form { display: flex; gap: 10px; margin-bottom: 18px; flex-wrap: wrap; }
.search-form input { flex: 1; min-width: 200px; }
input, textarea {
    width: 100%;
    padding: 11px;
    border: 1px solid #ced4da;
    border-radius: 5px;
    font-size: 14px;
    background: white;
    font-family: inherit;
}
input[readonly] { background: #f1f3f5; color: #555; }
textarea { resize: vertical; min-height: 90px; }
label { display: block; font-weight: bold; margin-bottom: 7px; font-size: 14px; }
.form-group { margin-bottom: 17px; }
.required { color: #dc3545; }
.form-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 0 20px; }
.full-width { grid-column: 1 / -1; }
.table-wrapper { width: 100%; overflow-x: auto; }
table { width: 100%; border-collapse: collapse; min-width: 750px; }
th, td { padding: 13px 12px; border-bottom: 1px solid #e9ecef; text-align: left; font-size: 14px; }
th { background: #f1f4f8; color: #17365d; }
tr:hover td { background: #fafbfc; }
.action-links { display: flex; gap: 8px; align-items: center; }
.icon-btn {
    border: none; cursor: pointer; padding: 7px 9px; border-radius: 5px;
    font-size: 16px; text-decoration: none; display: inline-block;
}
.edit-btn { background: #fff3cd; color: #856404; }
.delete-btn { background: #f8d7da; color: #842029; }
.alert { padding: 13px 16px; border-radius: 5px; margin-bottom: 18px; }
.alert-success { background: #d1e7dd; color: #0f5132; }
.alert-error { background: #f8d7da; color: #842029; }
.form-actions { display: flex; gap: 10px; margin-top: 8px; }
.empty { text-align: center; padding: 25px; color: #777; }
@media (max-width: 650px) {
    .top-bar { padding: 15px; }
    .container { padding: 0 12px; }
    .form-grid { grid-template-columns: 1fr; }
    .full-width { grid-column: auto; }
    .card { padding: 15px; }
}
</style>
</head>
<body>
<header class="top-bar">
    <h2>OMP | OC Records Management</h2>
   
    <div class="top-links">
    <?php if (!in_array($mode, ['add', 'edit', 'view'], true)): ?>
        <a href="<?= strtoupper($_SESSION['role'] ?? $_SESSION['role_name'] ?? '') === 'STOREKEEPER'
            ? '../storekeeper/dashboard.php'
            : 'dashboard.php' ?>">Dashboard</a>
    <?php else: ?>
        <a href="stock_in.php">Back to List</a>
    <?php endif; ?>

    <a href="../auth/logout.php">Logout</a>
</div>

</header>

<div class="container">

    <?php if (in_array($mode, ['add', 'edit', 'view'], true)): ?>

        <a class="back-link" href="stock_in.php">
            ← Back to List
        </a>

    <?php else: ?>

        <a class="back-link" href="<?= strtoupper($_SESSION['role'] ?? $_SESSION['role_name'] ?? '') === 'STOREKEEPER'
            ? '../storekeeper/dashboard.php'
            : 'dashboard.php' ?>">
            ← Back to Dashboard
        </a>

    <?php endif; ?>

    <?php if ($message !== ''): ?>
        <div class="alert <?= $messageType === 'success' ? 'alert-success' : 'alert-error' ?>">
            <?= e($message) ?>
        </div>
    <?php endif; ?>

    <?php if ($mode === 'add' || $mode === 'edit'): ?>
        <div class="page-heading">
            <h2><?= $mode === 'edit' ? 'Edit OC Record' : 'Add New OC Record' ?></h2>
        </div>

        <div class="card">
            <form method="POST" action="oc_records.php">
                <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                <input type="hidden" name="action" value="save">
                <input type="hidden" name="id" value="<?= e($formOC['id']) ?>">

                <div class="form-grid">
                    <div class="form-group">
                        <label>OC Number</label>
                        <input type="text"
                               value="<?= e($formOC['oc_number']) ?>"
                               placeholder="Generated automatically when saved"
                               readonly>
                        <small style="color:#6c757d;">OC Number will be generated automatically by the system.</small>
                    </div>

                    <div class="form-group">
                        <label>OC Name <span class="required">*</span></label>
                        <input type="text" name="oc_name"
                               value="<?= e($formOC['oc_name']) ?>"
                               placeholder="Enter OC Name" required>
                    </div>

                    <div class="form-group">
                        <label>OC Entry Date <span class="required">*</span></label>
                        <input type="date" name="start_date"
                               value="<?= e($formOC['start_date']) ?>" required>
                    </div>

                    <div class="form-group full-width">
                        <label>Description</label>
                        <textarea name="description"
                                  placeholder="Enter OC description (Optional)"><?= e($formOC['description']) ?></textarea>
                    </div>
                </div>

                <div class="form-actions">
                    <button type="submit" class="btn btn-success">
                        <?= $mode === 'edit' ? 'Update OC' : 'Save OC' ?>
                    </button>
                    <a href="oc_records.php" class="btn btn-secondary">Cancel</a>
                </div>
            </form>
        </div>
    <?php else: ?>
        <div class="page-heading">
            <h2>OC Records List</h2>
            <a href="oc_records.php?mode=add" class="btn btn-primary">+ Add New OC</a>
        </div>

        <div class="card">
            <form method="GET" action="oc_records.php" class="search-form">
                <input type="text" name="search" value="<?= e($search) ?>"
                       placeholder="Search OC Number, OC Name or Description...">
                <button type="submit" class="btn btn-primary">Search</button>
                <a href="oc_records.php" class="btn btn-secondary">Reset</a>
            </form>

            <div class="table-wrapper">
                <table>
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>OC Number</th>
                            <th>OC Name</th>
                            <th>OC Entry Date</th>
                            <th>Description</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (count($ocList) > 0): ?>
                        <?php foreach ($ocList as $index => $oc): ?>
                            <tr>
                                <td><?= $index + 1 ?></td>
                                <td><?= e($oc['oc_number']) ?></td>
                                <td><?= e($oc['oc_name']) ?></td>
                                <td><?= e($oc['start_date']) ?></td>
                                <td><?= e($oc['description']) ?></td>
                                <td>
                                    <div class="action-links">
                                        <a href="oc_records.php?mode=edit&id=<?= (int)$oc['id'] ?>"
                                           class="icon-btn edit-btn" title="Edit OC">✏️</a>
                                        <form method="POST" action="oc_records.php"
                                              onsubmit="return confirm('Are you sure you want to delete this OC record?');"
                                              style="display:inline;">
                                            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="id" value="<?= (int)$oc['id'] ?>">
                                            <button type="submit" class="icon-btn delete-btn" title="Delete OC">🗑️</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="6" class="empty">No OC records found.</td>
                        </tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>
</div>
</body>
</html>
