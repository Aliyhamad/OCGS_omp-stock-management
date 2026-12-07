
<?php
session_start();

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/permissions.php';

omp_require_roles(['ADMIN', 'STOREKEEPER']);

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

// CSRF token
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$message = '';
$messageType = 'error';

// Load active items and their units
$itemQuery = $pdo->query("
    SELECT
        i.id,
        i.item_code,
        i.item_name,
        u.unit_name,
        u.abbreviation
    FROM items i
    LEFT JOIN units u ON u.id = i.unit_id
    WHERE i.is_active = 1
    ORDER BY i.item_name ASC
");

$items = $itemQuery->fetchAll(PDO::FETCH_ASSOC);

// Load Projects
$projects = $pdo->query("
    SELECT id, project_code, project_name, status
    FROM projects
    ORDER BY project_code ASC
")->fetchAll(PDO::FETCH_ASSOC);

// Handle POST requests
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (
        !isset($_POST['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])
    ) {
        exit('Invalid request. Please refresh the page.');
    }

    $action = $_POST['action'] ?? '';

    // Delete is allowed only for DRAFT Stock In transactions.
    if ($action === 'delete') {
        $transactionId = (int)($_POST['transaction_id'] ?? 0);

        try {
            if ($transactionId <= 0) {
                throw new Exception('Invalid Stock In transaction.');
            }

            $pdo->beginTransaction();

            // Lock and verify the transaction before deleting it.
            $check = $pdo->prepare("
                SELECT id, status
                FROM stock_transactions
                WHERE id = ? AND transaction_type = 'RECEIPT'
                FOR UPDATE
            ");
            $check->execute([$transactionId]);
            $transactionToDelete = $check->fetch(PDO::FETCH_ASSOC);

            if (!$transactionToDelete) {
                throw new Exception('Stock In transaction was not found.');
            }

            if ($transactionToDelete['status'] !== 'DRAFT') {
                throw new Exception('Only Draft transactions can be deleted. Posted transactions are protected.');
            }

            // Delete child lines first, then the Draft transaction header.
            $deleteLines = $pdo->prepare("
                DELETE FROM stock_transaction_lines
                WHERE transaction_id = ?
            ");
            $deleteLines->execute([$transactionId]);

            $deleteTransaction = $pdo->prepare("
                DELETE FROM stock_transactions
                WHERE id = ? AND transaction_type = 'RECEIPT' AND status = 'DRAFT'
            ");
            $deleteTransaction->execute([$transactionId]);

            if ($deleteTransaction->rowCount() !== 1) {
                throw new Exception('Unable to delete this Draft transaction.');
            }

            $pdo->commit();

            header('Location: stock_in.php?success=deleted');
            exit;

        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log('OMP Stock In Delete Error: ' . $ex->getMessage());
            $message = $ex->getMessage();
        }
    }

    if ($action === 'save') {

        $transactionId = (int)($_POST['transaction_id'] ?? 0);
        $transactionDate = trim($_POST['transaction_date'] ?? '');
        $sourceType = $_POST['source_type'] ?? '';
        $projectId = (int)($_POST['project_id'] ?? 0);
        $referenceNo = trim($_POST['reference_no'] ?? '');
        $notes = trim($_POST['notes'] ?? '');
        $submitStatus = $_POST['submit_status'] ?? 'DRAFT';

        $itemIds = $_POST['item_id'] ?? [];
        $quantities = $_POST['quantity'] ?? [];
        $lineNotes = $_POST['line_notes'] ?? [];

        try {

            if (!in_array($submitStatus, ['DRAFT', 'POSTED'], true)) {
                throw new Exception('Invalid transaction status.');
            }

            if ($transactionDate === '') {
                throw new Exception('Please select the transaction date.');
            }

            $dateObject = DateTime::createFromFormat('Y-m-d', $transactionDate);

            if (!$dateObject || $dateObject->format('Y-m-d') !== $transactionDate) {
                throw new Exception('Invalid transaction date.');
            }

            if ($transactionDate > date('Y-m-d')) {
                throw new Exception('Future dates are not allowed.');
            }

            if (!in_array($sourceType, ['OC', 'PROJECT', 'UNKNOWN'], true)) {
                throw new Exception('Please select a valid source.');
            }

            /*
             * SOURCE VALIDATION
             * OC does not require selecting an OC record.
             * PROJECT requires selecting a project.
             * UNKNOWN does not require OC or Project.
             */

            $ocId = null;

            if ($sourceType === 'OC') {
                $projectId = 0;

            } elseif ($sourceType === 'PROJECT') {

                if ($projectId <= 0) {
                    throw new Exception('Please select a project.');
                }

                $check = $pdo->prepare("
                    SELECT id
                    FROM projects
                    WHERE id = ?
                ");
                $check->execute([$projectId]);

                if (!$check->fetch()) {
                    throw new Exception('Selected project was not found.');
                }

            } else {
                $projectId = 0;
            }

            // Prepare item lines
            $lines = [];

            foreach ($itemIds as $index => $itemId) {

                $itemId = (int)$itemId;
                $quantity = $quantities[$index] ?? '';
                $lineNote = trim($lineNotes[$index] ?? '');

                // Ignore completely empty rows
                if ($itemId === 0 && $quantity === '') {
                    continue;
                }

                if ($itemId <= 0) {
                    throw new Exception('Please select an item for every completed row.');
                }

                if (!is_numeric($quantity) || (float)$quantity <= 0) {
                    throw new Exception('Quantity must be greater than zero.');
                }

                // Confirm item exists and is active
                $checkItem = $pdo->prepare("
                    SELECT id
                    FROM items
                    WHERE id = ? AND is_active = 1
                ");
                $checkItem->execute([$itemId]);

                if (!$checkItem->fetch()) {
                    throw new Exception('An item selected is unavailable or inactive.');
                }

                $lines[] = [
                    'item_id' => $itemId,
                    'quantity' => $quantity,
                    'notes' => $lineNote
                ];
            }

            if (count($lines) === 0) {
                throw new Exception('Please add at least one item.');
            }

            // Check whether this is an existing Draft transaction
            $existingDraft = false;

            if ($transactionId > 0) {

                $check = $pdo->prepare("
                    SELECT id, status
                    FROM stock_transactions
                    WHERE id = ? AND transaction_type = 'RECEIPT'
                ");
                $check->execute([$transactionId]);

                $existing = $check->fetch(PDO::FETCH_ASSOC);

                if (!$existing) {
                    throw new Exception('Stock In transaction was not found.');
                }

                if ($existing['status'] !== 'DRAFT') {
                    throw new Exception('Only Draft transactions can be edited.');
                }

                $existingDraft = true;
            }

            $pdo->beginTransaction();

            if ($existingDraft) {

                // Update existing Draft
                $stmt = $pdo->prepare("
                    UPDATE stock_transactions SET
                        source_type = ?,
                        oc_id = ?,
                        project_id = ?,
                        transaction_date = ?,
                        reference_no = ?,
                        notes = ?
                    WHERE id = ? AND status = 'DRAFT'
                ");

                $stmt->execute([
                    $sourceType,
                    $ocId,
                    $projectId ?: null,
                    $transactionDate,
                    $referenceNo ?: null,
                    $notes ?: null,
                    $transactionId
                ]);

                // Replace old Draft lines
                $deleteLines = $pdo->prepare("
                    DELETE FROM stock_transaction_lines
                    WHERE transaction_id = ?
                ");
                $deleteLines->execute([$transactionId]);

            } else {

            
                // Generate a temporary unique transaction number
                $transactionNo = 'TMP-' . strtoupper(bin2hex(random_bytes(8)));

                $postedBy = $submitStatus === 'POSTED'
                    ? (int)$_SESSION['user_id']
                    : null;

                $postedAt = $submitStatus === 'POSTED'
                    ? date('Y-m-d H:i:s')
                    : null;

                $stmt = $pdo->prepare("
                    INSERT INTO stock_transactions (
                        transaction_no,
                        transaction_type,
                        movement,
                        source_type,
                        oc_id,
                        project_id,
                        transaction_date,
                        reference_no,
                        notes,
                        status,
                        created_by,
                        posted_by,
                        posted_at
                    ) VALUES (
                        ?, 'RECEIPT', 'IN', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?
                    )
                ");

                $stmt->execute([
                    $transactionNo,
                    $sourceType,
                    $ocId,
                    $projectId ?: null,
                    $transactionDate,
                    $referenceNo ?: null,
                    $notes ?: null,
                    $submitStatus,
                    (int)$_SESSION['user_id'],
                    $postedBy,
                    $postedAt
                ]);

               $transactionId = (int)$pdo->lastInsertId();

                // Generate final transaction number using the database ID.
                // Minimum 3 digits; it expands automatically beyond 999.
                $transactionNo = 'TRANS-' . str_pad(
                    (string)$transactionId,
                    4,
                    '0',
                    STR_PAD_LEFT
                );

                $updateNumber = $pdo->prepare("
                    UPDATE stock_transactions
                    SET transaction_no = ?
                    WHERE id = ?
                ");

                $updateNumber->execute([
                    $transactionNo,
                    $transactionId
                ]);
            }

            // Insert item lines
            $insertLine = $pdo->prepare("
                INSERT INTO stock_transaction_lines (
                    transaction_id,
                    item_id,
                    quantity,
                    unit_cost,
                    issued_to_staff_id,
                    return_of_line_id,
                    notes
                ) VALUES (?, ?, ?, NULL, NULL, NULL, ?)
            ");

            foreach ($lines as $line) {
                $insertLine->execute([
                    $transactionId,
                    $line['item_id'],
                    $line['quantity'],
                    $line['notes'] ?: null
                ]);
            }

            /*
             * When posting an existing Draft, update its status.
             * A new transaction already receives its selected status
             * during INSERT, so it must not be posted a second time.
             */
            if ($submitStatus === 'POSTED' && $existingDraft) {

                $postStmt = $pdo->prepare("
                    UPDATE stock_transactions
                    SET status = 'POSTED',
                        posted_by = ?,
                        posted_at = NOW()
                    WHERE id = ? AND status = 'DRAFT'
                ");

                $postStmt->execute([
                    (int)$_SESSION['user_id'],
                    $transactionId
                ]);

                if ($postStmt->rowCount() !== 1) {
                    throw new Exception('Unable to post this transaction.');
                }
            }

            $pdo->commit();

            header('Location: stock_in.php?success=' .
                ($submitStatus === 'POSTED' ? 'posted' : 'saved'));
            exit;

        } catch (Throwable $ex) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log('OMP Stock In Error: ' . $ex->getMessage());
            $message = $ex->getMessage();
        }
    }
}

// Success messages
if (isset($_GET['success'])) {

    $successMessages = [
        'saved' => 'Stock In transaction saved successfully as Draft.',
        'posted' => 'Stock In transaction posted successfully.',
        'deleted' => 'Draft Stock In transaction deleted successfully.'
    ];

    if (isset($successMessages[$_GET['success']])) {
        $message = $successMessages[$_GET['success']];
        $messageType = 'success';
    }
}

// Search
$search = trim($_GET['search'] ?? '');

// Page mode
$mode = $_GET['mode'] ?? '';
$transaction = null;
$transactionLines = [];

if (in_array($mode, ['edit', 'view'], true)) {

    $id = (int)($_GET['id'] ?? 0);

    $stmt = $pdo->prepare("
        SELECT *
        FROM stock_transactions
        WHERE id = ? AND transaction_type = 'RECEIPT'
    ");
    $stmt->execute([$id]);

    $transaction = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$transaction) {
        header('Location: stock_in.php');
        exit;
    }

    if ($mode === 'edit' && $transaction['status'] !== 'DRAFT') {
        header('Location: stock_in.php?mode=view&id=' . $id);
        exit;
    }

    $stmt = $pdo->prepare("
        SELECT *
        FROM stock_transaction_lines
        WHERE transaction_id = ?
        ORDER BY id ASC
    ");
    $stmt->execute([$id]);

    $transactionLines = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// Preserve form values if validation fails
$formDate = $_POST['transaction_date'] ?? ($transaction['transaction_date'] ?? date('Y-m-d'));
$formSource = $_POST['source_type'] ?? ($transaction['source_type'] ?? '');
$formProject = $_POST['project_id'] ?? ($transaction['project_id'] ?? '');
$formReference = $_POST['reference_no'] ?? ($transaction['reference_no'] ?? '');
$formNotes = $_POST['notes'] ?? ($transaction['notes'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save') {
    $mode = !empty($_POST['transaction_id']) ? 'edit' : 'add';
}

$readonly = $mode === 'view';

// List query
$sql = "
    SELECT
        t.*,
        (SELECT COUNT(*)
         FROM stock_transaction_lines l
         WHERE l.transaction_id = t.id) AS item_count,
        (SELECT COALESCE(SUM(l.quantity), 0)
         FROM stock_transaction_lines l
         WHERE l.transaction_id = t.id) AS total_quantity
    FROM stock_transactions t
    WHERE t.transaction_type = 'RECEIPT'
";

$params = [];

if ($search !== '') {

    $sql .= " AND (
        t.transaction_no LIKE ?
        OR t.reference_no LIKE ?
        OR t.notes LIKE ?
    )";

    $term = '%' . $search . '%';
    $params = [$term, $term, $term];
}

$sql .= " ORDER BY t.id DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);

$transactions = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Item options for JavaScript
$itemOptions = [];

foreach ($items as $item) {
    $itemOptions[] = [
        'id' => (int)$item['id'],
        'code' => $item['item_code'],
        'name' => $item['item_name'],
        'unit' => $item['abbreviation'] ?: $item['unit_name']
    ];
}

$itemsJson = json_encode(
    $itemOptions,
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
);
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>OMP | Stock In Management</title>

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

.top-bar h2 {
    margin: 0;
    font-size: 21px;
}

.top-links {
    display: flex;
    gap: 18px;
}

.top-links a {
    color: white;
    text-decoration: none;
    font-size: 14px;
}

.container {
    max-width: 1250px;
    margin: 28px auto;
    padding: 0 20px;
}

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

.page-heading h2 {
    margin: 0;
    color: #17365d;
}

.card {
    background: white;
    padding: 22px;
    border-radius: 8px;
    box-shadow: 0 2px 9px rgba(0,0,0,.07);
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
.btn-success { background: #198754; color: white; }
.btn-secondary { background: #6c757d; color: white; }
.btn-warning { background: #ffc107; color: #333; }

input, select, textarea {
    width: 100%;
    padding: 11px;
    border: 1px solid #ced4da;
    border-radius: 5px;
    font-size: 14px;
    background: white;
}

textarea {
    min-height: 85px;
    resize: vertical;
}

label {
    display: block;
    font-weight: bold;
    margin-bottom: 7px;
    font-size: 14px;
}

.form-group { margin-bottom: 17px; }

.form-grid {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 0 20px;
}

.required { color: #dc3545; }

.search-form {
    display: flex;
    gap: 10px;
    margin-bottom: 18px;
    flex-wrap: wrap;
}

.search-form input {
    flex: 1;
    min-width: 200px;
}

.table-wrapper {
    width: 100%;
    overflow-x: auto;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 850px;
}

th, td {
    padding: 13px 12px;
    border-bottom: 1px solid #e9ecef;
    text-align: left;
    font-size: 14px;
}

th {
    background: #f1f4f8;
    color: #17365d;
}

.status {
    display: inline-block;
    padding: 5px 10px;
    border-radius: 20px;
    font-size: 12px;
    font-weight: bold;
}

.status-draft { background: #fff3cd; color: #856404; }
.status-posted { background: #d1e7dd; color: #0f5132; }

.alert {
    padding: 13px 16px;
    border-radius: 5px;
    margin-bottom: 18px;
}

.alert-success { background: #d1e7dd; color: #0f5132; }
.alert-error { background: #f8d7da; color: #842029; }

.line-table { min-width: 650px; }

.line-table input,
.line-table select {
    min-width: 100px;
}

.line-table .item-select { min-width: 230px; }

.line-actions {
    display: flex;
    gap: 10px;
    margin: 15px 0;
    flex-wrap: wrap;
}

.remove-btn {
    background: #f8d7da;
    color: #842029;
    border: none;
    border-radius: 5px;
    padding: 8px 12px;
    cursor: pointer;
}

.form-actions {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
    margin-top: 20px;
}

.action-links {
    display: flex;
    gap: 8px;
}

.icon-btn {
    display: inline-block;
    padding: 7px 9px;
    border-radius: 5px;
    text-decoration: none;
    font-size: 15px;
}

.edit-btn { background: #fff3cd; color: #856404; }
.view-btn { background: #dbeafe; color: #17365d; }
.delete-btn { background: #f8d7da; color: #842029; border: none; cursor: pointer; }

.empty {
    text-align: center;
    padding: 25px;
    color: #777;
}

.help-text {
    color: #777;
    font-size: 12px;
    margin-top: 5px;
}

@media(max-width: 650px) {
    .top-bar { padding: 15px; }
    .container { padding: 0 12px; }
    .form-grid { grid-template-columns: 1fr; }
    .card { padding: 15px; }
}
</style>
</head>

<body>

<header class="top-bar">
    <h2>OMP | Stock In Management</h2>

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

<?php if (in_array($mode, ['add', 'edit', 'view'], true)): ?>

    <div class="page-heading">
        <h2>
            <?php
            if ($mode === 'add') echo 'Add New Stock In';
            elseif ($mode === 'edit') echo 'Edit Stock In Draft';
            else echo 'View Stock In Transaction';
            ?>
        </h2>
    </div>

    <div class="card">

        <?php if ($readonly): ?>
            <div class="alert alert-success">
                This transaction has been posted and is read-only.
            </div>
        <?php endif; ?>

        <form method="POST" action="stock_in.php" id="stockForm">

            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="transaction_id" value="<?= (int)($transaction['id'] ?? 0) ?>">

            <div class="form-grid">

                <div class="form-group">
                    <label>Transaction Number</label>
                    <input
                        type="text"
                        value="<?= e($transaction['transaction_no'] ?? 'Generated automatically when saved') ?>"
                        readonly
                    >
                </div>

                <div class="form-group">
                    <label>Transaction Date <span class="required">*</span></label>
                    <input
                        type="date"
                        name="transaction_date"
                        value="<?= e($formDate) ?>"
                        max="<?= date('Y-m-d') ?>"
                        required
                        <?= $readonly ? 'disabled' : '' ?>
                    >
                </div>

                <div class="form-group">
                    <label>Source Type <span class="required">*</span></label>
                    <select
                        name="source_type"
                        id="sourceType"
                        required
                        onchange="toggleSourceFields()"
                        <?= $readonly ? 'disabled' : '' ?>
                    >
                        <option value="">Select Source</option>
                        <option value="OC" <?= $formSource === 'OC' ? 'selected' : '' ?>>OC</option>
                        <option value="PROJECT" <?= $formSource === 'PROJECT' ? 'selected' : '' ?>>Project</option>
                        <option value="UNKNOWN" <?= $formSource === 'UNKNOWN' ? 'selected' : '' ?>>Unknown</option>
                    </select>
                </div>

                <div class="form-group" id="projectField">
                    <label>Project <span class="required">*</span></label>
                    <select
                        name="project_id"
                        id="projectSelect"
                        <?= $readonly ? 'disabled' : '' ?>
                    >
                        <option value="">Select Project</option>

                        <?php foreach ($projects as $project): ?>
                            <option
                                value="<?= (int)$project['id'] ?>"
                                <?= (string)$formProject === (string)$project['id'] ? 'selected' : '' ?>
                            >
                                <?= e($project['project_code'] . ' - ' . $project['project_name']) ?>
                            </option>
                        <?php endforeach; ?>

                    </select>
                </div>

                <div class="form-group">
                    <label>Reference Number</label>
                    <input
                        type="text"
                        name="reference_no"
                        value="<?= e($formReference) ?>"
                        placeholder="Optional reference number"
                        <?= $readonly ? 'readonly' : '' ?>
                    >
                </div>

            </div>

            <div class="form-group">
                <label>Notes</label>
                <textarea
                    name="notes"
                    placeholder="Additional information..."
                    <?= $readonly ? 'readonly' : '' ?>
                ><?= e($formNotes) ?></textarea>
            </div>

            <hr>

            <h3>Items Received</h3>

            <div class="table-wrapper">
                <table class="line-table">
                    <thead>
                        <tr>
                            <th>Item</th>
                            <th>Item Name</th>
                            <th>Unit</th>
                            <th>Quantity</th>
                            <th>Line Notes</th>
                            <?php if (!$readonly): ?><th>Action</th><?php endif; ?>
                        </tr>
                    </thead>

                    <tbody id="itemRows">

                    <?php
                    $rowsToShow = $transactionLines;

                    if (
                        $_SERVER['REQUEST_METHOD'] === 'POST' &&
                        ($_POST['action'] ?? '') === 'save' &&
                        $message !== ''
                    ) {
                        $rowsToShow = [];

                        foreach (($_POST['item_id'] ?? []) as $index => $itemId) {
                            $rowsToShow[] = [
                                'item_id' => $itemId,
                                'quantity' => $_POST['quantity'][$index] ?? '',
                                'notes' => $_POST['line_notes'][$index] ?? ''
                            ];
                        }
                    }

                    if (count($rowsToShow) === 0) {
                        $rowsToShow = [[
                            'item_id' => '',
                            'quantity' => '',
                            'notes' => ''
                        ]];
                    }
                    ?>

                    <?php foreach ($rowsToShow as $line): ?>
                        <tr>
                            <td>
                                <select
                                    name="item_id[]"
                                    class="item-select"
                                    onchange="updateItemDetails(this)"
                                    required
                                    <?= $readonly ? 'disabled' : '' ?>
                                >
                                    <option value="">Select Item</option>

                                    <?php foreach ($items as $item): ?>
                                        <option
                                            value="<?= (int)$item['id'] ?>"
                                            <?= (string)$line['item_id'] === (string)$item['id'] ? 'selected' : '' ?>
                                        >
                                            <?= e($item['item_code'] . ' - ' . $item['item_name']) ?>
                                        </option>
                                    <?php endforeach; ?>

                                </select>
                            </td>

                            <td class="item-name">-</td>
                            <td class="item-unit">-</td>

                            <td>
                                <input
                                    type="number"
                                    name="quantity[]"
                                    min="0.001"
                                    step="0.001"
                                    value="<?= e($line['quantity']) ?>"
                                    required
                                    <?= $readonly ? 'readonly' : '' ?>
                                >
                            </td>

                            <td>
                                <input
                                    type="text"
                                    name="line_notes[]"
                                    value="<?= e($line['notes'] ?? '') ?>"
                                    placeholder="Optional"
                                    <?= $readonly ? 'readonly' : '' ?>
                                >
                            </td>

                            <?php if (!$readonly): ?>
                                <td>
                                    <button
                                        type="button"
                                        class="remove-btn"
                                        onclick="removeRow(this)"
                                    >
                                        Remove
                                    </button>
                                </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>

                    </tbody>
                </table>
            </div>

            <?php if (!$readonly): ?>

                <div class="line-actions">
                    <button
                        type="button"
                        class="btn btn-primary"
                        onclick="addItemRow()"
                    >
                        + Add Another Item
                    </button>
                </div>

                <div class="form-actions">

                    <button
                        type="submit"
                        name="submit_status"
                        value="DRAFT"
                        class="btn btn-secondary"
                    >
                        Save as Draft
                    </button>

                    <button
                        type="submit"
                        name="submit_status"
                        value="POSTED"
                        class="btn btn-success"
                        onclick="return confirm('Are you sure? This will officially post the transaction and update the stock balance.');"
                    >
                        Confirm & Post Transaction
                    </button>

                    <a href="stock_in.php" class="btn btn-secondary">Cancel</a>

                </div>

            <?php else: ?>

                <div class="form-actions">
                    <a href="stock_in.php" class="btn btn-secondary">Back to List</a>
                </div>

            <?php endif; ?>

        </form>
    </div>

<?php else: ?>

    <div class="page-heading">
        <h2>Stock In List</h2>

        <a href="stock_in.php?mode=add" class="btn btn-primary">
            + Add New Stock In
        </a>
    </div>

    <div class="card">

        <form method="GET" action="stock_in.php" class="search-form">

            <input
                type="text"
                name="search"
                value="<?= e($search) ?>"
                placeholder="Search Transaction Number or Reference Number..."
            >

            <button type="submit" class="btn btn-primary">Search</button>
            <a href="stock_in.php" class="btn btn-secondary">Reset</a>

        </form>

        <div class="table-wrapper">
            <table>
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Transaction No.</th>
                        <th>Date</th>
                        <th>Source</th>
                        <th>Items</th>
                        <th>Total Quantity</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (count($transactions) > 0): ?>

                    <?php foreach ($transactions as $index => $row): ?>
                        <tr>

                            <td><?= $index + 1 ?></td>
                            <td><?= e($row['transaction_no']) ?></td>
                            <td><?= e($row['transaction_date']) ?></td>
                            <td><?= e($row['source_type']) ?></td>
                            <td><?= (int)$row['item_count'] ?></td>
                            <td><?= e($row['total_quantity']) ?></td>

                            <td>
                                <?php if ($row['status'] === 'POSTED'): ?>
                                    <span class="status status-posted">Posted</span>
                                <?php else: ?>
                                    <span class="status status-draft">
                                        <?= e($row['status']) ?>
                                    </span>
                                <?php endif; ?>
                            </td>

                            <td>
                                <div class="action-links">

                                    <?php if ($row['status'] === 'DRAFT'): ?>

                                        <a
                                            class="icon-btn edit-btn"
                                            href="stock_in.php?mode=edit&id=<?= (int)$row['id'] ?>"
                                            title="Edit Draft"
                                        >✏️</a>

                                        <form method="POST" action="stock_in.php"
                                              onsubmit="return confirm('Delete this Draft Stock In transaction and all its item lines? This action cannot be undone.');"
                                              style="display:inline;">
                                            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="transaction_id" value="<?= (int)$row['id'] ?>">
                                            <button type="submit" class="icon-btn delete-btn" title="Delete Draft" aria-label="Delete Draft">🗑️</button>
                                        </form>

                                    <?php else: ?>

                                        <a
                                            class="icon-btn view-btn"
                                            href="stock_in.php?mode=view&id=<?= (int)$row['id'] ?>"
                                            title="View Transaction"
                                        >👁️</a>

                                    <?php endif; ?>

                                </div>
                            </td>

                        </tr>
                    <?php endforeach; ?>

                <?php else: ?>

                    <tr>
                        <td colspan="8" class="empty">
                            No Stock In transactions found.
                        </td>
                    </tr>

                <?php endif; ?>

                </tbody>
            </table>
        </div>

    </div>

<?php endif; ?>

</div>

<script>
const itemsData = <?= $itemsJson ?: '[]' ?>;

function toggleSourceFields() {
    const source = document.getElementById('sourceType');

    if (!source) return;

    const projectField = document.getElementById('projectField');
    const projectSelect = document.getElementById('projectSelect');

    // Project is shown only when Project is selected.
    // OC and Unknown do not require selecting any record.
    projectField.style.display = source.value === 'PROJECT' ? 'block' : 'none';

    projectSelect.required = source.value === 'PROJECT';

    if (source.value !== 'PROJECT') {
        projectSelect.value = '';
    }
}

function updateItemDetails(select) {
    const row = select.closest('tr');

    const item = itemsData.find(
        x => String(x.id) === String(select.value)
    );

    row.querySelector('.item-name').textContent = item ? item.name : '-';
    row.querySelector('.item-unit').textContent = item ? (item.unit || '-') : '-';
}

function addItemRow() {
    const tbody = document.getElementById('itemRows');

    const row = document.createElement('tr');

    let options = '<option value="">Select Item</option>';

    itemsData.forEach(item => {
        options += `
            <option value="${item.id}">
                ${escapeHtml(item.code)} - ${escapeHtml(item.name)}
            </option>
        `;
    });

    row.innerHTML = `
        <td>
            <select
                name="item_id[]"
                class="item-select"
                onchange="updateItemDetails(this)"
                required
            >
                ${options}
            </select>
        </td>

        <td class="item-name">-</td>
        <td class="item-unit">-</td>

        <td>
            <input
                type="number"
                name="quantity[]"
                min="0.001"
                step="0.001"
                required
            >
        </td>

        <td>
            <input
                type="text"
                name="line_notes[]"
                placeholder="Optional"
            >
        </td>

        <td>
            <button
                type="button"
                class="remove-btn"
                onclick="removeRow(this)"
            >
                Remove
            </button>
        </td>
    `;

    tbody.appendChild(row);
}

function escapeHtml(value) {
    return String(value ?? '').replace(/[&<>"']/g, function(char) {
        return {
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#039;'
        }[char];
    });
}

function removeRow(button) {
    const tbody = document.getElementById('itemRows');

    if (tbody.rows.length <= 1) {
        alert('At least one item row is required.');
        return;
    }

    button.closest('tr').remove();
}

// Load selected item details on page load
document.querySelectorAll('#itemRows .item-select').forEach(select => {
    updateItemDetails(select);
});

toggleSourceFields();
</script>

</body>
</html>
