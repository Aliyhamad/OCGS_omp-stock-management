<?php
session_start();

require_once __DIR__ . '/../config/database.php';

// Allow Administrator and Storekeeper
if (!isset($_SESSION['user_id'])) {
    header('Location: ../auth/login.php');
    exit;
}

if (!in_array($_SESSION['role'] ?? '', ['ADMIN', 'STOREKEEPER'], true)) {
    http_response_code(403);
    exit('Access denied.');
}

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$message = '';
$messageType = 'error';
$mode = $_GET['mode'] ?? '';
$transaction = null;
$transactionLines = [];

$reasons = [
    'DAMAGED' => 'Damaged',
    'LOST' => 'Lost',
    'FOUND' => 'Found',
    'STOCK_TAKING_DIFFERENCE' => 'Stock Taking Difference',
    'DATA_CORRECTION' => 'Data Correction'
];

// Load active items and current posted balances
$items = $pdo->query("
    SELECT
        i.id,
        i.item_code,
        i.item_name,
        u.unit_name,
        u.abbreviation,
        COALESCE((
            SELECT SUM(
                CASE
                    WHEN t.movement = 'IN' THEN l.quantity
                    WHEN t.movement = 'OUT' THEN -l.quantity
                    ELSE 0
                END
            )
            FROM stock_transaction_lines l
            INNER JOIN stock_transactions t ON t.id = l.transaction_id
            WHERE l.item_id = i.id
              AND t.status = 'POSTED'
        ), 0) AS available_balance
    FROM items i
    LEFT JOIN units u ON u.id = i.unit_id
    WHERE i.is_active = 1
    ORDER BY i.item_name ASC
")->fetchAll(PDO::FETCH_ASSOC);

$projects = $pdo->query("
    SELECT id, project_code, project_name
    FROM projects
    ORDER BY project_code ASC
")->fetchAll(PDO::FETCH_ASSOC);

// Load transaction for Edit / View
if (in_array($mode, ['edit', 'view'], true)) {
    $id = (int)($_GET['id'] ?? 0);

    $stmt = $pdo->prepare("
        SELECT * FROM stock_transactions
        WHERE id = ? AND transaction_type = 'ADJUSTMENT'
    ");
    $stmt->execute([$id]);
    $transaction = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$transaction) {
        header('Location: stock_adjustment.php');
        exit;
    }

    if ($mode === 'edit' && $transaction['status'] !== 'DRAFT') {
        header('Location: stock_adjustment.php?mode=view&id=' . $id);
        exit;
    }

    $stmt = $pdo->prepare("
        SELECT * FROM stock_transaction_lines
        WHERE transaction_id = ? ORDER BY id ASC
    ");
    $stmt->execute([$id]);
    $transactionLines = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// Handle Save / Post
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        exit('Invalid request. Please refresh the page.');
    }

    if (($_POST['action'] ?? '') === 'save') {
        $transactionId = (int)($_POST['transaction_id'] ?? 0);
        $transactionDate = trim($_POST['transaction_date'] ?? '');
        $movement = $_POST['movement'] ?? '';
        $sourceType = $_POST['source_type'] ?? '';
        $projectId = (int)($_POST['project_id'] ?? 0);
        $referenceNo = trim($_POST['reference_no'] ?? '');
        $headerNotes = trim($_POST['notes'] ?? '');
        $submitStatus = $_POST['submit_status'] ?? 'DRAFT';

        $itemIds = $_POST['item_id'] ?? [];
        $quantities = $_POST['quantity'] ?? [];
        $lineReasons = $_POST['reason'] ?? [];
        $lineNotes = $_POST['line_notes'] ?? [];

        try {
            if (!in_array($submitStatus, ['DRAFT', 'POSTED'], true)) {
                throw new Exception('Invalid transaction status.');
            }
            if (!in_array($movement, ['IN', 'OUT'], true)) {
                throw new Exception('Please select Adjustment IN or Adjustment OUT.');
            }
            if ($transactionDate === '') {
                throw new Exception('Please select the adjustment date.');
            }

            $dateObject = DateTime::createFromFormat('Y-m-d', $transactionDate);
            if (!$dateObject || $dateObject->format('Y-m-d') !== $transactionDate) {
                throw new Exception('Invalid adjustment date.');
            }
            if ($transactionDate > date('Y-m-d')) {
                throw new Exception('Future dates are not allowed.');
            }
            if (!in_array($sourceType, ['OC', 'PROJECT', 'UNKNOWN'], true)) {
                throw new Exception('Please select a valid source.');
            }

            if ($sourceType === 'PROJECT') {
                if ($projectId <= 0) {
                    throw new Exception('Please select a project.');
                }
                $checkProject = $pdo->prepare('SELECT id FROM projects WHERE id = ?');
                $checkProject->execute([$projectId]);
                if (!$checkProject->fetch()) {
                    throw new Exception('Selected project was not found.');
                }
            } else {
                $projectId = 0;
            }

            $lines = [];
            foreach ($itemIds as $index => $itemIdValue) {
                $itemId = (int)$itemIdValue;
                $quantity = $quantities[$index] ?? '';
                $reason = $lineReasons[$index] ?? '';
                $lineNote = trim($lineNotes[$index] ?? '');

                if ($itemId === 0 && $quantity === '' && $reason === '' && $lineNote === '') {
                    continue;
                }
                if ($itemId <= 0) {
                    throw new Exception('Please select an item for every completed row.');
                }
                if (!is_numeric($quantity) || (float)$quantity <= 0) {
                    throw new Exception('Quantity must be greater than zero.');
                }
                if (!array_key_exists($reason, $reasons)) {
                    throw new Exception('Please select a valid adjustment reason for every item.');
                }

                $checkItem = $pdo->prepare('SELECT id FROM items WHERE id = ? AND is_active = 1');
                $checkItem->execute([$itemId]);
                if (!$checkItem->fetch()) {
                    throw new Exception('An item selected is unavailable or inactive.');
                }

                // Store the reason in the existing line notes field; no database column change is required.
                $storedLineNote = 'Reason: ' . $reasons[$reason];
                if ($lineNote !== '') {
                    $storedLineNote .= ' | ' . $lineNote;
                }

                $lines[] = [
                    'item_id' => $itemId,
                    'quantity' => (float)$quantity,
                    'reason' => $reason,
                    'notes' => $storedLineNote
                ];
            }

            if (!$lines) {
                throw new Exception('Please add at least one item.');
            }

            // Editing is permitted only while the adjustment is Draft.
            if ($transactionId > 0) {
                $check = $pdo->prepare("
                    SELECT id, status FROM stock_transactions
                    WHERE id = ? AND transaction_type = 'ADJUSTMENT'
                ");
                $check->execute([$transactionId]);
                $existing = $check->fetch(PDO::FETCH_ASSOC);
                if (!$existing) {
                    throw new Exception('Stock Adjustment transaction was not found.');
                }
                if ($existing['status'] !== 'DRAFT') {
                    throw new Exception('Only Draft adjustments can be edited.');
                }
            }

            $pdo->beginTransaction();

            if ($transactionId > 0) {
                $stmt = $pdo->prepare("
                    UPDATE stock_transactions SET
                        movement = ?, source_type = ?, oc_id = NULL,
                        project_id = ?, transaction_date = ?, reference_no = ?, notes = ?
                    WHERE id = ? AND transaction_type = 'ADJUSTMENT' AND status = 'DRAFT'
                ");
                $stmt->execute([
                    $movement, $sourceType, $projectId ?: null,
                    $transactionDate, $referenceNo ?: null,
                    $headerNotes ?: null, $transactionId
                ]);

                $deleteLines = $pdo->prepare('DELETE FROM stock_transaction_lines WHERE transaction_id = ?');
                $deleteLines->execute([$transactionId]);
            } else {
                $transactionNo = 'SA-' . date('Ymd-His') . '-' . strtoupper(bin2hex(random_bytes(2)));
                $stmt = $pdo->prepare("
                    INSERT INTO stock_transactions (
                        transaction_no, transaction_type, movement, source_type,
                        issued_by, oc_id, project_id, transaction_date,
                        reference_no, notes, status, created_by, posted_by, posted_at
                    ) VALUES (?, 'ADJUSTMENT', ?, ?, NULL, NULL, ?, ?, ?, ?, 'DRAFT', ?, NULL, NULL)
                ");
                $stmt->execute([
                    $transactionNo, $movement, $sourceType,
                    $projectId ?: null, $transactionDate,
                    $referenceNo ?: null, $headerNotes ?: null,
                    (int)$_SESSION['user_id']
                ]);
                $transactionId = (int)$pdo->lastInsertId();
            }

            $insertLine = $pdo->prepare("
                INSERT INTO stock_transaction_lines (
                    transaction_id, item_id, quantity, unit_cost,
                    issued_to_staff_id, return_of_line_id, notes
                ) VALUES (?, ?, ?, NULL, NULL, NULL, ?)
            ");
            foreach ($lines as $line) {
                $insertLine->execute([
                    $transactionId, $line['item_id'],
                    $line['quantity'], $line['notes']
                ]);
            }

            if ($submitStatus === 'POSTED') {
                // Lock item records in a consistent order before checking balances.
                $uniqueItemIds = array_values(array_unique(array_column($lines, 'item_id')));
                sort($uniqueItemIds);
                $lockItem = $pdo->prepare('SELECT id FROM items WHERE id = ? FOR UPDATE');
                foreach ($uniqueItemIds as $itemId) {
                    $lockItem->execute([$itemId]);
                    if (!$lockItem->fetch()) {
                        throw new Exception('An item could not be locked for posting.');
                    }
                }

                // For Adjustment OUT, ensure the posted stock balance is sufficient.
                if ($movement === 'OUT') {
                    $requested = [];
                    foreach ($lines as $line) {
                        $iid = $line['item_id'];
                        $requested[$iid] = ($requested[$iid] ?? 0) + $line['quantity'];
                    }

                    $balanceQuery = $pdo->prepare("
                        SELECT COALESCE(SUM(
                            CASE WHEN t.movement = 'IN' THEN l.quantity
                                 WHEN t.movement = 'OUT' THEN -l.quantity
                                 ELSE 0 END
                        ), 0)
                        FROM stock_transaction_lines l
                        INNER JOIN stock_transactions t ON t.id = l.transaction_id
                        WHERE l.item_id = ? AND t.status = 'POSTED'
                    ");
                    $itemInfoQuery = $pdo->prepare('SELECT item_code, item_name FROM items WHERE id = ?');

                    foreach ($requested as $iid => $requestedQty) {
                        $balanceQuery->execute([$iid]);
                        $balance = (float)$balanceQuery->fetchColumn();
                        if ($requestedQty > $balance) {
                            $itemInfoQuery->execute([$iid]);
                            $info = $itemInfoQuery->fetch(PDO::FETCH_ASSOC);
                            $label = $info ? $info['item_code'] . ' - ' . $info['item_name'] : 'Selected item';
                            throw new Exception($label . ': Available stock is ' . $balance . ', but adjustment out is ' . $requestedQty . '.');
                        }
                    }
                }

                $postStmt = $pdo->prepare("
                    UPDATE stock_transactions
                    SET status = 'POSTED', posted_by = ?, posted_at = NOW()
                    WHERE id = ? AND transaction_type = 'ADJUSTMENT' AND status = 'DRAFT'
                ");
                $postStmt->execute([(int)$_SESSION['user_id'], $transactionId]);
                if ($postStmt->rowCount() !== 1) {
                    throw new Exception('Unable to post this adjustment.');
                }
            }

            $pdo->commit();
            header('Location: stock_adjustment.php?success=' . ($submitStatus === 'POSTED' ? 'posted' : 'saved'));
            exit;

        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('OMP Stock Adjustment Error: ' . $ex->getMessage());
            $message = $ex->getMessage();
        }
    }
}

// Success messages
if (isset($_GET['success'])) {
    $successMessages = [
        'saved' => 'Stock Adjustment saved successfully as Draft.',
        'posted' => 'Stock Adjustment posted successfully and stock balance updated.'
    ];
    if (isset($successMessages[$_GET['success']])) {
        $message = $successMessages[$_GET['success']];
        $messageType = 'success';
    }
}

$search = trim($_GET['search'] ?? '');

// Preserve values after validation errors
$formDate = $_POST['transaction_date'] ?? ($transaction['transaction_date'] ?? date('Y-m-d'));
$formMovement = $_POST['movement'] ?? ($transaction['movement'] ?? '');
$formSource = $_POST['source_type'] ?? ($transaction['source_type'] ?? '');
$formProject = $_POST['project_id'] ?? ($transaction['project_id'] ?? '');
$formReference = $_POST['reference_no'] ?? ($transaction['reference_no'] ?? '');
$formNotes = $_POST['notes'] ?? ($transaction['notes'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save') {
    $mode = !empty($_POST['transaction_id']) ? 'edit' : 'add';
}
$readonly = $mode === 'view';

$rowsToShow = $transactionLines;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save' && $message !== '') {
    $rowsToShow = [];
    foreach (($_POST['item_id'] ?? []) as $index => $itemId) {
        $reasonKey = $_POST['reason'][$index] ?? '';
        $rowsToShow[] = [
            'item_id' => $itemId,
            'quantity' => $_POST['quantity'][$index] ?? '',
            'reason_key' => $reasonKey,
            'notes' => $_POST['line_notes'][$index] ?? ''
        ];
    }
}
if (!$rowsToShow) {
    $rowsToShow = [['item_id' => '', 'quantity' => '', 'reason_key' => '', 'notes' => '']];
}

// List query
$sql = "
    SELECT t.*,
        p.project_code,
        p.project_name,
        (SELECT COUNT(*) FROM stock_transaction_lines l WHERE l.transaction_id = t.id) AS item_count,
        (SELECT COALESCE(SUM(l.quantity), 0) FROM stock_transaction_lines l WHERE l.transaction_id = t.id) AS total_quantity,
        (SELECT GROUP_CONCAT(DISTINCT i.item_name ORDER BY i.item_name SEPARATOR ', ')
         FROM stock_transaction_lines l INNER JOIN items i ON i.id = l.item_id
         WHERE l.transaction_id = t.id) AS item_names
    FROM stock_transactions t
    LEFT JOIN projects p ON p.id = t.project_id
    WHERE t.transaction_type = 'ADJUSTMENT'
";
$params = [];
if ($search !== '') {
    $sql .= " AND (t.transaction_no LIKE ? OR t.reference_no LIKE ? OR t.notes LIKE ? OR p.project_code LIKE ? OR p.project_name LIKE ?)";
    $term = '%' . $search . '%';
    $params = [$term, $term, $term, $term, $term];
}
$sql .= ' ORDER BY t.id DESC';
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$transactions = $stmt->fetchAll(PDO::FETCH_ASSOC);

// JavaScript item data
$itemOptions = [];
foreach ($items as $item) {
    $itemOptions[] = [
        'id' => (int)$item['id'],
        'code' => $item['item_code'],
        'name' => $item['item_name'],
        'unit' => $item['abbreviation'] ?: $item['unit_name'],
        'balance' => (float)$item['available_balance']
    ];
}
$itemsJson = json_encode($itemOptions, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>OMP | Stock Adjustment Management</title>
<style>
* { box-sizing: border-box; }
body { margin: 0; font-family: Arial, Helvetica, sans-serif; background: #f4f6f9; color: #333; }
.top-bar { background: #17365d; color: white; padding: 17px 30px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; }
.top-bar h2 { margin: 0; font-size: 21px; }
.top-links { display: flex; gap: 18px; }
.top-links a { color: white; text-decoration: none; font-size: 14px; }
.container { max-width: 1250px; margin: 28px auto; padding: 0 20px; }
.back-link { display: inline-block; color: #17365d; text-decoration: none; font-weight: bold; margin-bottom: 20px; }
.page-heading { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 15px; margin-bottom: 20px; }
.page-heading h2 { margin: 0; color: #17365d; }
.card { background: white; padding: 22px; border-radius: 8px; box-shadow: 0 2px 9px rgba(0,0,0,.07); margin-bottom: 22px; }
.btn { display: inline-block; padding: 10px 16px; border: none; border-radius: 5px; text-decoration: none; cursor: pointer; font-size: 14px; font-weight: bold; }
.btn-primary { background: #17365d; color: white; } .btn-success { background: #198754; color: white; } .btn-secondary { background: #6c757d; color: white; }
input, select, textarea { width: 100%; padding: 11px; border: 1px solid #ced4da; border-radius: 5px; font-size: 14px; background: white; }
textarea { min-height: 85px; resize: vertical; }
label { display: block; font-weight: bold; margin-bottom: 7px; font-size: 14px; }
.form-group { margin-bottom: 17px; } .form-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 0 20px; }
.required { color: #dc3545; }
.search-form { display: flex; gap: 10px; margin-bottom: 18px; flex-wrap: wrap; } .search-form input { flex: 1; min-width: 200px; }
.table-wrapper { width: 100%; overflow-x: auto; }
table { width: 100%; border-collapse: collapse; min-width: 1000px; }
th, td { padding: 13px 12px; border-bottom: 1px solid #e9ecef; text-align: left; font-size: 14px; }
th { background: #f1f4f8; color: #17365d; }
.status { display: inline-block; padding: 5px 10px; border-radius: 20px; font-size: 12px; font-weight: bold; }
.status-draft { background: #fff3cd; color: #856404; } .status-posted { background: #d1e7dd; color: #0f5132; }
.alert { padding: 13px 16px; border-radius: 5px; margin-bottom: 18px; } .alert-success { background: #d1e7dd; color: #0f5132; } .alert-error { background: #f8d7da; color: #842029; }
.line-table { min-width: 950px; } .line-table input, .line-table select { min-width: 120px; } .line-table .item-select { min-width: 220px; }
.line-actions, .form-actions { display: flex; gap: 10px; flex-wrap: wrap; margin: 15px 0; }
.remove-btn { background: #f8d7da; color: #842029; border: none; border-radius: 5px; padding: 8px 12px; cursor: pointer; }
.action-links { display: flex; gap: 8px; } .icon-btn { display: inline-block; padding: 7px 9px; border-radius: 5px; text-decoration: none; font-size: 16px; }
.edit-btn { background: #fff3cd; color: #856404; } .view-btn { background: #dbeafe; color: #17365d; }
.empty { text-align: center; padding: 25px; color: #777; }
.balance-box { background: #eef3f8; border: 1px solid #d6e0eb; border-radius: 5px; padding: 10px; min-height: 40px; }
@media(max-width: 650px) { .top-bar { padding: 15px; } .container { padding: 0 12px; } .form-grid { grid-template-columns: 1fr; } .card { padding: 15px; } }
</style>
</head>
<body>
<header class="top-bar">
    <h2>OMP | Stock Adjustment Management</h2>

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
    <div class="alert <?= $messageType === 'success' ? 'alert-success' : 'alert-error' ?>"><?= e($message) ?></div>
<?php endif; ?>

<?php if (in_array($mode, ['add', 'edit', 'view'], true)): ?>
    <div class="page-heading"><h2><?= $mode === 'add' ? 'Add New Stock Adjustment' : ($mode === 'edit' ? 'Edit Stock Adjustment Draft' : 'View Stock Adjustment') ?></h2></div>
    <div class="card">
        <?php if ($readonly): ?><div class="alert alert-success">This adjustment has been posted and is read-only.</div><?php endif; ?>
        <form method="POST" action="stock_adjustment.php" id="stockForm">
            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="transaction_id" value="<?= (int)($transaction['id'] ?? 0) ?>">
            <div class="form-grid">
                <div class="form-group">
                    <label>Adjustment Number</label>
                    <input type="text" value="<?= e($transaction['transaction_no'] ?? 'Generated automatically when saved') ?>" readonly>
                </div>
                <div class="form-group">
                    <label>Adjustment Date <span class="required">*</span></label>
                    <input type="date" name="transaction_date" value="<?= e($formDate) ?>" max="<?= date('Y-m-d') ?>" required <?= $readonly ? 'disabled' : '' ?>>
                </div>
                <div class="form-group">
                    <label>Adjustment Type <span class="required">*</span></label>
                    <select name="movement" id="movement" required <?= $readonly ? 'disabled' : '' ?> onchange="updateAllBalances()">
                        <option value="">Select Adjustment Type</option>
                        <option value="IN" <?= $formMovement === 'IN' ? 'selected' : '' ?>>Adjustment IN - Increase Stock</option>
                        <option value="OUT" <?= $formMovement === 'OUT' ? 'selected' : '' ?>>Adjustment OUT - Reduce Stock</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>Source Type <span class="required">*</span></label>
                    <select name="source_type" id="sourceType" required <?= $readonly ? 'disabled' : '' ?> onchange="toggleSourceFields()">
                        <option value="">Select Source</option>
                        <option value="OC" <?= $formSource === 'OC' ? 'selected' : '' ?>>OC</option>
                        <option value="PROJECT" <?= $formSource === 'PROJECT' ? 'selected' : '' ?>>Project</option>
                        <option value="UNKNOWN" <?= $formSource === 'UNKNOWN' ? 'selected' : '' ?>>Unknown</option>
                    </select>
                </div>
                <div class="form-group" id="projectField">
                    <label>Project <span class="required">*</span></label>
                    <select name="project_id" id="projectSelect" <?= $readonly ? 'disabled' : '' ?>>
                        <option value="">Select Project</option>
                        <?php foreach ($projects as $project): ?>
                            <option value="<?= (int)$project['id'] ?>" <?= (string)$formProject === (string)$project['id'] ? 'selected' : '' ?>><?= e($project['project_code'] . ' - ' . $project['project_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label>Reference Number</label>
                    <input type="text" name="reference_no" value="<?= e($formReference) ?>" placeholder="Optional reference number" <?= $readonly ? 'readonly' : '' ?>>
                </div>
            </div>
            <div class="form-group">
                <label>General Notes</label>
                <textarea name="notes" placeholder="Additional information about this adjustment..." <?= $readonly ? 'readonly' : '' ?>><?= e($formNotes) ?></textarea>
            </div>
            <hr>
            <h3>Items to Adjust</h3>
            <div class="table-wrapper">
                <table class="line-table">
                    <thead><tr>
                        <th>Item</th><th>Item Name</th><th>Unit</th><th>Current Balance</th><th>Quantity</th><th>New Balance</th><th>Reason</th><th>Line Notes</th>
                        <?php if (!$readonly): ?><th>Action</th><?php endif; ?>
                    </tr></thead>
                    <tbody id="itemRows">
                    <?php foreach ($rowsToShow as $line):
                        $savedNote = $line['notes'] ?? '';
                        $reasonKey = $line['reason_key'] ?? '';
                        if ($reasonKey === '' && preg_match('/^Reason: ([^|]+)/', $savedNote, $matches)) {
                            $reasonLabel = trim($matches[1]);
                            foreach ($reasons as $key => $label) { if ($label === $reasonLabel) { $reasonKey = $key; break; } }
                            $savedNote = trim(preg_replace('/^Reason: [^|]+\s*\|?\s*/', '', $savedNote));
                        }
                    ?>
                        <tr>
                            <td><select name="item_id[]" class="item-select" onchange="updateItemDetails(this)" required <?= $readonly ? 'disabled' : '' ?>><option value="">Select Item</option>
                                <?php foreach ($items as $item): ?><option value="<?= (int)$item['id'] ?>" <?= (string)($line['item_id'] ?? '') === (string)$item['id'] ? 'selected' : '' ?>><?= e($item['item_code'] . ' - ' . $item['item_name']) ?></option><?php endforeach; ?>
                            </select></td>
                            <td class="item-name">-</td><td class="item-unit">-</td><td class="item-balance">-</td>
                            <td><input type="number" name="quantity[]" min="0.001" step="0.001" value="<?= e($line['quantity'] ?? '') ?>" required <?= $readonly ? 'readonly' : '' ?> oninput="updateRowBalance(this)"></td>
                            <td class="new-balance">-</td>
                            <td><select name="reason[]" required <?= $readonly ? 'disabled' : '' ?>><option value="">Select Reason</option><?php foreach ($reasons as $key => $label): ?><option value="<?= e($key) ?>" <?= $reasonKey === $key ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></td>
                            <td><input type="text" name="line_notes[]" value="<?= e($savedNote) ?>" placeholder="Optional" <?= $readonly ? 'readonly' : '' ?>></td>
                            <?php if (!$readonly): ?><td><button type="button" class="remove-btn" onclick="removeRow(this)" title="Remove item">✖</button></td><?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if (!$readonly): ?>
                <div class="line-actions"><button type="button" class="btn btn-primary" onclick="addItemRow()">+ Add Another Item</button></div>
                <div class="form-actions">
                    <button type="submit" name="submit_status" value="DRAFT" class="btn btn-secondary">Save as Draft</button>
                    <button type="submit" name="submit_status" value="POSTED" class="btn btn-success" onclick="return confirm('Confirm posting this Stock Adjustment? The stock balance will be updated.');">Confirm &amp; Post Adjustment</button>
                    <a href="stock_adjustment.php" class="btn btn-secondary">Cancel</a>
                </div>
            <?php else: ?>
                <div class="form-actions"><a href="stock_adjustment.php" class="btn btn-secondary">Back to List</a></div>
            <?php endif; ?>
        </form>
    </div>
<?php else: ?>
    <div class="page-heading"><h2>Stock Adjustment List</h2><a href="stock_adjustment.php?mode=add" class="btn btn-primary">+ Add New Stock Adjustment</a></div>
    <div class="card">
        <form method="GET" action="stock_adjustment.php" class="search-form">
            <input type="text" name="search" value="<?= e($search) ?>" placeholder="Search adjustment number, reference or notes...">
            <button type="submit" class="btn btn-primary">Search</button><a href="stock_adjustment.php" class="btn btn-secondary">Reset</a>
        </form>
        <div class="table-wrapper"><table>
            <thead><tr><th>#</th><th>Adjustment No.</th><th>Date</th><th>Type</th><th>Source</th><th>Project</th><th>Items</th><th>Total Quantity</th><th>Status</th><th>Action</th></tr></thead>
            <tbody>
            <?php if ($transactions): foreach ($transactions as $index => $row): ?>
                <tr>
                    <td><?= $index + 1 ?></td><td><?= e($row['transaction_no']) ?></td><td><?= e($row['transaction_date']) ?></td>
                    <td><?= $row['movement'] === 'IN' ? 'Adjustment IN' : 'Adjustment OUT' ?></td>
                    <td><?= e($row['source_type']) ?></td>
                    <td><?= $row['source_type'] === 'PROJECT' ? e(($row['project_code'] ?? '') . ' - ' . ($row['project_name'] ?? '')) : ($row['source_type'] === 'OC' ? 'OC' : 'Unknown') ?></td>
                    <td><?= e($row['item_names'] ?: '-') ?></td><td><?= e($row['total_quantity']) ?></td>
                    <td><?php if ($row['status'] === 'POSTED'): ?><span class="status status-posted">Posted</span><?php else: ?><span class="status status-draft">Draft</span><?php endif; ?></td>
                    <td><div class="action-links">
                        <?php if ($row['status'] === 'DRAFT'): ?>
                            <a class="icon-btn edit-btn" href="stock_adjustment.php?mode=edit&amp;id=<?= (int)$row['id'] ?>" title="Edit Draft" aria-label="Edit Draft">✏️</a>
                        <?php endif; ?>
                        <a class="icon-btn view-btn" href="stock_adjustment.php?mode=view&amp;id=<?= (int)$row['id'] ?>" title="View Adjustment" aria-label="View Adjustment">👁️</a>
                    </div></td>
                </tr>
            <?php endforeach; else: ?>
                <tr><td colspan="10" class="empty">No Stock Adjustment transactions found.</td></tr>
            <?php endif; ?>
            </tbody>
        </table></div>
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
    projectField.style.display = source.value === 'PROJECT' ? 'block' : 'none';
    projectSelect.required = source.value === 'PROJECT';
    if (source.value !== 'PROJECT' && !<?= $readonly ? 'true' : 'false' ?>) projectSelect.value = '';
}

function updateItemDetails(select) {
    const row = select.closest('tr');
    const item = itemsData.find(x => String(x.id) === String(select.value));
    row.querySelector('.item-name').textContent = item ? item.name : '-';
    row.querySelector('.item-unit').textContent = item ? (item.unit || '-') : '-';
    row.dataset.balance = item ? item.balance : '';
    row.querySelector('.item-balance').textContent = item ? item.balance : '-';
    updateRowBalance(row.querySelector('input[name="quantity[]"]'));
}

function updateRowBalance(input) {
    if (!input) return;
    const row = input.closest('tr');
    const balance = parseFloat(row.dataset.balance || '0');
    const quantity = parseFloat(input.value || '0');
    const movement = document.getElementById('movement')?.value;
    if (!row.dataset.balance || !movement || !input.value) {
        row.querySelector('.new-balance').textContent = '-';
        return;
    }
    const result = movement === 'IN' ? balance + quantity : balance - quantity;
    row.querySelector('.new-balance').textContent = result.toFixed(3).replace(/\.000$/, '');
    row.querySelector('.new-balance').style.color = result < 0 ? '#dc3545' : '#198754';
}

function updateAllBalances() {
    document.querySelectorAll('#itemRows input[name="quantity[]"]').forEach(updateRowBalance);
}

function escapeHtml(value) {
    return String(value ?? '').replace(/[&<>"']/g, char => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[char]));
}

function addItemRow() {
    const tbody = document.getElementById('itemRows');
    const row = document.createElement('tr');
    let options = '<option value="">Select Item</option>';
    itemsData.forEach(item => { options += `<option value="${item.id}">${escapeHtml(item.code)} - ${escapeHtml(item.name)}</option>`; });
    row.innerHTML = `
        <td><select name="item_id[]" class="item-select" onchange="updateItemDetails(this)" required>${options}</select></td>
        <td class="item-name">-</td><td class="item-unit">-</td><td class="item-balance">-</td>
        <td><input type="number" name="quantity[]" min="0.001" step="0.001" required oninput="updateRowBalance(this)"></td>
        <td class="new-balance">-</td>
        <td><select name="reason[]" required><option value="">Select Reason</option>
            <option value="DAMAGED">Damaged</option><option value="LOST">Lost</option><option value="FOUND">Found</option>
            <option value="STOCK_TAKING_DIFFERENCE">Stock Taking Difference</option><option value="DATA_CORRECTION">Data Correction</option>
        </select></td>
        <td><input type="text" name="line_notes[]" placeholder="Optional"></td>
        <td><button type="button" class="remove-btn" onclick="removeRow(this)" title="Remove item">✖</button></td>`;
    tbody.appendChild(row);
}

function removeRow(button) {
    const tbody = document.getElementById('itemRows');
    if (tbody.rows.length <= 1) { alert('At least one item row is required.'); return; }
    button.closest('tr').remove();
}

document.querySelectorAll('#itemRows .item-select').forEach(updateItemDetails);
toggleSourceFields();
</script>
</body>
</html>
