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

/*
 * AJAX: After selecting Item ID, return only posted Stock Out issue lines
 * for that item which still have a quantity available for return.
 */
if (isset($_GET['ajax']) && $_GET['ajax'] === 'issues') {
    header('Content-Type: application/json; charset=utf-8');

    try {
        $itemId = (int)($_GET['item_id'] ?? 0);
        if ($itemId <= 0) {
            echo json_encode(['success' => true, 'issues' => []]);
            exit;
        }

        $stmt = $pdo->prepare("
            SELECT
                issue_line.id AS issue_line_id,
                issue.id AS issue_transaction_id,
                issue.transaction_no,
                issue.transaction_date,
                issue.source_type,
                issue.project_id,
                p.project_code,
                p.project_name,
                issue.issued_by,
                issue_line.item_id,
                issue_line.quantity AS issued_quantity,
                issue_line.issued_to_staff_id,
                s.staff_no,
                s.full_name,
                COALESCE((
                    SELECT SUM(return_line.quantity + COALESCE(return_line.quantity_damaged, 0))
                    FROM stock_transaction_lines return_line
                    INNER JOIN stock_transactions return_header
                        ON return_header.id = return_line.transaction_id
                    WHERE return_header.transaction_type = 'RETURN'
                      AND return_header.status = 'POSTED'
                      AND return_line.return_of_line_id = issue_line.id
                      AND return_header.id <> ?
                ), 0) AS already_returned
            FROM stock_transaction_lines issue_line
            INNER JOIN stock_transactions issue
                ON issue.id = issue_line.transaction_id
            LEFT JOIN projects p ON p.id = issue.project_id
            LEFT JOIN staff s ON s.id = issue_line.issued_to_staff_id
            WHERE issue.transaction_type = 'ISSUE'
              AND issue.movement = 'OUT'
              AND issue.status = 'POSTED'
              AND issue_line.item_id = ?
            ORDER BY issue.transaction_date DESC, issue.id DESC, issue_line.id DESC
        ");
        $excludeReturnId = (int)($_GET['exclude_return_id'] ?? 0);
        $stmt->execute([$excludeReturnId, $itemId]);

        $issues = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $remaining = (float)$row['issued_quantity'] - (float)$row['already_returned'];
            if ($remaining <= 0.000001) {
                continue;
            }

            $staffLabel = trim((string)($row['full_name'] ?? ''));
            if (!empty($row['staff_no'])) {
                $staffLabel .= ' (' . $row['staff_no'] . ')';
            }

            if ($row['source_type'] === 'PROJECT') {
                $sourceLabel = 'Project - ' . ($row['project_code'] ?? '') . ' ' . ($row['project_name'] ?? '');
            } elseif ($row['source_type'] === 'OC') {
                $sourceLabel = 'OC';
            } else {
                $sourceLabel = 'Unknown';
            }

            $issues[] = [
                'issue_line_id' => (int)$row['issue_line_id'],
                'transaction_no' => $row['transaction_no'],
                'transaction_date' => $row['transaction_date'],
                'staff_id' => (int)$row['issued_to_staff_id'],
                'staff_no' => $row['staff_no'],
                'staff_name' => $row['full_name'],
                'staff_label' => $staffLabel,
                'source_type' => $row['source_type'],
                'source_label' => $sourceLabel,
                'project_id' => $row['project_id'] ? (int)$row['project_id'] : null,
                'project_code' => $row['project_code'],
                'project_name' => $row['project_name'],
                'issued_by' => $row['issued_by'],
                'issued_quantity' => (float)$row['issued_quantity'],
                'already_returned' => (float)$row['already_returned'],
                'remaining_quantity' => $remaining
            ];
        }

        echo json_encode(['success' => true, 'issues' => $issues]);
    } catch (Throwable $ex) {
        error_log('OMP Stock Return AJAX Error: ' . $ex->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Unable to load Stock Out records.']);
    }
    exit;
}

$message = '';
$messageType = 'error';
$mode = $_GET['mode'] ?? '';
$returnId = (int)($_GET['id'] ?? 0);

// Load active items. This list is used only for the first selection (Item ID).
$items = $pdo->query("
    SELECT id, item_code, item_name
    FROM items
    WHERE is_active = 1
    ORDER BY item_name ASC
")->fetchAll(PDO::FETCH_ASSOC);

// Delete a posted return. Removing the return line also removes its stock effect.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_return') {
    try {
        if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], (string)$_POST['csrf_token'])) {
            throw new Exception('Ombi hili si sahihi. Tafadhali refresh ukurasa.');
        }
        $deleteId = (int)($_POST['return_id'] ?? 0);
        if ($deleteId <= 0) throw new Exception('Stock Return haijachaguliwa.');
        $pdo->beginTransaction();
        $check = $pdo->prepare("SELECT id FROM stock_transactions WHERE id = ? AND transaction_type = 'RETURN' AND status = 'POSTED' FOR UPDATE");
        $check->execute([$deleteId]);
        if (!$check->fetchColumn()) throw new Exception('Stock Return haipo au haiwezi kufutwa.');
        $delLines = $pdo->prepare('DELETE FROM stock_transaction_lines WHERE transaction_id = ?');
        $delLines->execute([$deleteId]);
        $delHeader = $pdo->prepare("DELETE FROM stock_transactions WHERE id = ? AND transaction_type = 'RETURN'");
        $delHeader->execute([$deleteId]);
        $pdo->commit();
        header('Location: stock_return.php?success=deleted');
        exit;
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('OMP Stock Return Delete Error: ' . $ex->getMessage());
        $message = $ex->getMessage();
    }
}

// Update an existing posted return while preserving its link to the original Stock Out line.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_return') {
    try {
        if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], (string)$_POST['csrf_token'])) {
            throw new Exception('Ombi hili si sahihi. Tafadhali refresh ukurasa.');
        }
        $editId = (int)($_POST['return_id'] ?? 0);
        $transactionDate = trim($_POST['transaction_date'] ?? '');
        $goodRaw = trim((string)($_POST['quantity_good'] ?? ''));
        $damagedRaw = trim((string)($_POST['quantity_damaged'] ?? ''));
        $notes = trim($_POST['notes'] ?? '');
        $goodQty = $goodRaw === '' ? 0 : (is_numeric($goodRaw) ? (float)$goodRaw : -1);
        $damagedQty = $damagedRaw === '' ? 0 : (is_numeric($damagedRaw) ? (float)$damagedRaw : -1);
        $totalReturn = $goodQty + $damagedQty;
        $dateObject = DateTime::createFromFormat('Y-m-d', $transactionDate);
        if ($editId <= 0) throw new Exception('Stock Return haijachaguliwa.');
        if (!$dateObject || $dateObject->format('Y-m-d') !== $transactionDate || $transactionDate > date('Y-m-d')) throw new Exception('Tarehe ya kurejesha si sahihi.');
        if ($goodQty < 0 || $damagedQty < 0 || $totalReturn <= 0) throw new Exception('Weka Idadi Nzima au Idadi Mbovu iliyo sahihi.');

        $pdo->beginTransaction();
        $currentStmt = $pdo->prepare("SELECT t.id, l.id AS line_id, l.item_id, l.return_of_line_id, t.transaction_no FROM stock_transactions t INNER JOIN stock_transaction_lines l ON l.transaction_id = t.id WHERE t.id = ? AND t.transaction_type = 'RETURN' AND t.status = 'POSTED' FOR UPDATE");
        $currentStmt->execute([$editId]);
        $current = $currentStmt->fetch(PDO::FETCH_ASSOC);
        if (!$current || empty($current['return_of_line_id'])) throw new Exception('Stock Return haipo au haina Issue ID halali.');

        $issueStmt = $pdo->prepare("SELECT l.id, l.quantity AS issued_quantity, t.status FROM stock_transaction_lines l INNER JOIN stock_transactions t ON t.id = l.transaction_id WHERE l.id = ? AND l.item_id = ? AND t.transaction_type = 'ISSUE' AND t.movement = 'OUT' AND t.status = 'POSTED' FOR UPDATE");
        $issueStmt->execute([$current['return_of_line_id'], $current['item_id']]);
        $issue = $issueStmt->fetch(PDO::FETCH_ASSOC);
        if (!$issue) throw new Exception('Stock Out ya awali haipatikani au haijapostiwa.');

        $sumStmt = $pdo->prepare("SELECT COALESCE(SUM(l.quantity + COALESCE(l.quantity_damaged,0)),0) FROM stock_transaction_lines l INNER JOIN stock_transactions t ON t.id = l.transaction_id WHERE t.transaction_type = 'RETURN' AND t.status = 'POSTED' AND l.return_of_line_id = ? AND t.id <> ?");
        $sumStmt->execute([$current['return_of_line_id'], $editId]);
        $otherReturned = (float)$sumStmt->fetchColumn();
        $remaining = (float)$issue['issued_quantity'] - $otherReturned;
        if ($totalReturn > $remaining + 0.000001) throw new Exception('Jumla ya kurejesha imezidi baki. Kiasi cha juu kinachoruhusiwa ni ' . rtrim(rtrim(number_format(max(0,$remaining),3,'.',''),'0'),'.') . '.');

        $upHeader = $pdo->prepare('UPDATE stock_transactions SET transaction_date = ?, notes = ? WHERE id = ?');
        $upHeader->execute([$transactionDate, $notes ?: null, $editId]);
        $upLine = $pdo->prepare('UPDATE stock_transaction_lines SET quantity = ?, quantity_damaged = ?, notes = ? WHERE id = ? AND transaction_id = ?');
        $upLine->execute([$goodQty, $damagedQty, $notes ?: null, $current['line_id'], $editId]);
        $pdo->commit();
        header('Location: stock_return.php?success=updated');
        exit;
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('OMP Stock Return Update Error: ' . $ex->getMessage());
        $message = $ex->getMessage();
        $mode = 'edit';
        $returnId = (int)($_POST['return_id'] ?? 0);
    }
}

// Save a return. One return line is linked to one original Stock Out issue line.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_return') {
    try {
        if (
            !isset($_POST['csrf_token']) ||
            !hash_equals($_SESSION['csrf_token'], (string)$_POST['csrf_token'])
        ) {
            throw new Exception('Ombi hili si sahihi. Tafadhali refresh ukurasa.');
        }

        $transactionDate = trim($_POST['transaction_date'] ?? '');
        $itemId = (int)($_POST['item_id'] ?? 0);
        $issueLineId = (int)($_POST['issue_line_id'] ?? 0);
        $goodQtyRaw = trim((string)($_POST['quantity_good'] ?? ''));
        $damagedQtyRaw = trim((string)($_POST['quantity_damaged'] ?? ''));
        $notes = trim($_POST['notes'] ?? '');

        if ($transactionDate === '') {
            throw new Exception('Tafadhali chagua tarehe ya kurejesha bidhaa.');
        }

        $dateObject = DateTime::createFromFormat('Y-m-d', $transactionDate);
        if (!$dateObject || $dateObject->format('Y-m-d') !== $transactionDate) {
            throw new Exception('Tarehe uliyochagua si sahihi.');
        }
        if ($transactionDate > date('Y-m-d')) {
            throw new Exception('Hairuhusiwi kutumia tarehe ya mbele.');
        }

        if ($itemId <= 0) {
            throw new Exception('Tafadhali chagua Item ID kwanza.');
        }
        if ($issueLineId <= 0) {
            throw new Exception('Tafadhali chagua Transaction Number / Issue ID.');
        }

        if (($goodQtyRaw === '' || !is_numeric($goodQtyRaw)) && ($damagedQtyRaw === '' || !is_numeric($damagedQtyRaw))) {
            throw new Exception('Weka Idadi Nzima au Idadi Mbovu.');
        }

        $goodQty = ($goodQtyRaw === '') ? 0 : (float)$goodQtyRaw;
        $damagedQty = ($damagedQtyRaw === '') ? 0 : (float)$damagedQtyRaw;
        $totalReturn = $goodQty + $damagedQty;

        if ($goodQty < 0 || $damagedQty < 0 || $totalReturn <= 0) {
            throw new Exception('Idadi ya kurejesha lazima iwe zaidi ya sifuri.');
        }
        if ($goodQty > 999999999 || $damagedQty > 999999999) {
            throw new Exception('Idadi uliyoingiza ni kubwa kuliko kiwango kinachoruhusiwa.');
        }

        $pdo->beginTransaction();

        // Lock the original issue line and its transaction while validating remaining quantity.
        $issueStmt = $pdo->prepare("
            SELECT
                l.id AS issue_line_id,
                l.item_id,
                l.quantity AS issued_quantity,
                l.issued_to_staff_id,
                t.id AS issue_transaction_id,
                t.transaction_no,
                t.transaction_type,
                t.movement,
                t.source_type,
                t.issued_by,
                t.project_id,
                t.status
            FROM stock_transaction_lines l
            INNER JOIN stock_transactions t ON t.id = l.transaction_id
            WHERE l.id = ?
              AND l.item_id = ?
              AND t.transaction_type = 'ISSUE'
              AND t.movement = 'OUT'
              AND t.status = 'POSTED'
            FOR UPDATE
        ");
        $issueStmt->execute([$issueLineId, $itemId]);
        $issue = $issueStmt->fetch(PDO::FETCH_ASSOC);

        if (!$issue) {
            throw new Exception('Stock Out uliyochagua haupatikani, haujapostiwa, au hauhusiani na Item ID hii.');
        }

        if (empty($issue['issued_to_staff_id'])) {
            throw new Exception('Stock Out hii haina taarifa ya Staff aliyepokea bidhaa.');
        }

        $returnedStmt = $pdo->prepare("
            SELECT COALESCE(SUM(l.quantity + COALESCE(l.quantity_damaged, 0)), 0)
            FROM stock_transaction_lines l
            INNER JOIN stock_transactions t ON t.id = l.transaction_id
            WHERE t.transaction_type = 'RETURN'
              AND t.status = 'POSTED'
              AND l.return_of_line_id = ?
        ");
        $returnedStmt->execute([$issueLineId]);
        $alreadyReturned = (float)$returnedStmt->fetchColumn();

        $remaining = (float)$issue['issued_quantity'] - $alreadyReturned;
        if ($totalReturn > $remaining + 0.000001) {
            throw new Exception(
                'Kiasi kinachoweza kurejeshwa ni ' . rtrim(rtrim(number_format(max(0, $remaining), 3, '.', ''), '0'), '.') .
                '. Umeingiza jumla ya ' . rtrim(rtrim(number_format($totalReturn, 3, '.', ''), '0'), '.') . '.'
            );
        }

        // Verify the selected item is still active.
        $itemCheck = $pdo->prepare('SELECT id FROM items WHERE id = ? AND is_active = 1');
        $itemCheck->execute([$itemId]);
        if (!$itemCheck->fetchColumn()) {
            throw new Exception('Bidhaa uliyochagua haipo au haipo active.');
        }

        // RETURN is an IN movement. Only good quantity is stored in quantity,
        // so the normal stock balance increases by good quantity only.
        $transactionNo = 'RT-' . date('Ymd-His') . '-' . strtoupper(bin2hex(random_bytes(2)));

        $headerStmt = $pdo->prepare("
            INSERT INTO stock_transactions (
                transaction_no,
                transaction_type,
                movement,
                source_type,
                issued_by,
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
                ?, 'RETURN', 'IN', ?, ?, NULL, ?, ?, ?, ?, 'POSTED', ?, ?, NOW()
            )
        ");
        $headerStmt->execute([
            $transactionNo,
            $issue['source_type'],
            $issue['issued_by'],
            $issue['project_id'] ?: null,
            $transactionDate,
            $issue['transaction_no'],
            $notes ?: null,
            (int)$_SESSION['user_id'],
            (int)$_SESSION['user_id']
        ]);

        $returnTransactionId = (int)$pdo->lastInsertId();

        $lineStmt = $pdo->prepare("
            INSERT INTO stock_transaction_lines (
                transaction_id,
                item_id,
                quantity,
                quantity_damaged,
                unit_cost,
                issued_to_staff_id,
                return_of_line_id,
                notes
            ) VALUES (?, ?, ?, ?, NULL, ?, ?, ?)
        ");
        $lineStmt->execute([
            $returnTransactionId,
            $itemId,
            $goodQty,
            $damagedQty,
            (int)$issue['issued_to_staff_id'],
            $issueLineId,
            $notes ?: null
        ]);

        $pdo->commit();

        header('Location: stock_return.php?success=saved');
        exit;

    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('OMP Stock Return Error: ' . $ex->getMessage());
        $message = $ex->getMessage();
    }
}

if (isset($_GET['success'])) {
    if ($_GET['success'] === 'saved') $message = 'Stock Return imehifadhiwa na ku-postiwa kikamilifu.';
    elseif ($_GET['success'] === 'updated') $message = 'Stock Return imefanyiwa marekebisho kikamilifu.';
    elseif ($_GET['success'] === 'deleted') $message = 'Stock Return imefutwa kikamilifu.';
    if ($message !== '') $messageType = 'success';
}

$search = trim($_GET['search'] ?? '');
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_return' && $message !== '') {
    $mode = 'add';
}

// Return history
$listSql = "
    SELECT
        t.id,
        t.transaction_no,
        t.transaction_date,
        t.reference_no,
        t.source_type,
        t.status,
        p.project_code,
        p.project_name,
        i.item_code,
        i.item_name,
        l.quantity AS quantity_good,
        COALESCE(l.quantity_damaged, 0) AS quantity_damaged,
        (l.quantity + COALESCE(l.quantity_damaged, 0)) AS total_returned,
        s.staff_no,
        s.full_name AS staff_name
    FROM stock_transactions t
    INNER JOIN stock_transaction_lines l ON l.transaction_id = t.id
    INNER JOIN items i ON i.id = l.item_id
    LEFT JOIN staff s ON s.id = l.issued_to_staff_id
    LEFT JOIN projects p ON p.id = t.project_id
    WHERE t.transaction_type = 'RETURN'
";
$listParams = [];
if ($search !== '') {
    $like = '%' . $search . '%';
    $listSql .= " AND (
        t.transaction_no LIKE ?
        OR t.reference_no LIKE ?
        OR i.item_code LIKE ?
        OR i.item_name LIKE ?
        OR s.staff_no LIKE ?
        OR s.full_name LIKE ?
    )";
    $listParams = [$like, $like, $like, $like, $like, $like];
}
$listSql .= ' ORDER BY t.id DESC';
$listStmt = $pdo->prepare($listSql);
$listStmt->execute($listParams);
$returnRows = $listStmt->fetchAll(PDO::FETCH_ASSOC);

$selectedReturn = null;
if (in_array($mode, ['view', 'edit'], true) && $returnId > 0) {
    $detailStmt = $pdo->prepare("SELECT t.id, t.transaction_no, t.transaction_date, t.reference_no, t.source_type, t.project_id, t.notes, p.project_code, p.project_name, i.id AS item_id, i.item_code, i.item_name, l.id AS line_id, l.quantity AS quantity_good, COALESCE(l.quantity_damaged,0) AS quantity_damaged, l.return_of_line_id, s.staff_no, s.full_name AS staff_name FROM stock_transactions t INNER JOIN stock_transaction_lines l ON l.transaction_id = t.id INNER JOIN items i ON i.id = l.item_id LEFT JOIN staff s ON s.id = l.issued_to_staff_id LEFT JOIN projects p ON p.id = t.project_id WHERE t.id = ? AND t.transaction_type = 'RETURN'");
    $detailStmt->execute([$returnId]);
    $selectedReturn = $detailStmt->fetch(PDO::FETCH_ASSOC);
    if (!$selectedReturn) { $mode = ''; $message = 'Stock Return uliyochagua haikupatikana.'; $messageType = 'error'; }
}

$itemOptions = [];
foreach ($items as $item) {
    $itemOptions[] = [
        'id' => (int)$item['id'],
        'code' => $item['item_code'],
        'name' => $item['item_name']
    ];
}
$itemOptionsJson = json_encode($itemOptions, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
?>
<!DOCTYPE html>
<html lang="sw">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>OMP | Stock Return</title>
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
.btn-primary { background: #17365d; color: white; }
.btn-success { background: #198754; color: white; }
.btn-secondary { background: #6c757d; color: white; }
.action-buttons { display: flex; align-items: center; gap: 7px; margin: 0; }
.action-icon { width: 34px; height: 34px; padding: 7px; display: inline-flex; align-items: center; justify-content: center; border: 0; border-radius: 5px; color: #fff; cursor: pointer; text-decoration: none; }
.action-icon svg { width: 18px; height: 18px; fill: none; stroke: currentColor; stroke-width: 2; stroke-linecap: round; stroke-linejoin: round; }
.action-view { background: #17365d; }
.action-edit { background: #198754; }
.action-delete { background: #dc3545; }
input, select, textarea { width: 100%; padding: 11px; border: 1px solid #ced4da; border-radius: 5px; font-size: 14px; background: white; }
textarea { min-height: 85px; resize: vertical; }
label { display: block; font-weight: bold; margin-bottom: 7px; font-size: 14px; }
.form-group { margin-bottom: 17px; }
.form-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 0 20px; }
.required { color: #dc3545; }
.table-wrapper { width: 100%; overflow-x: auto; }
table { width: 100%; border-collapse: collapse; min-width: 1050px; }
th, td { padding: 13px 12px; border-bottom: 1px solid #e9ecef; text-align: left; font-size: 14px; }
th { background: #f1f4f8; color: #17365d; }
.alert { padding: 13px 16px; border-radius: 5px; margin-bottom: 18px; }
.alert-success { background: #d1e7dd; color: #0f5132; }
.alert-error { background: #f8d7da; color: #842029; }
.details-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 14px 20px; background: #f7f9fc; padding: 17px; border-radius: 6px; margin: 18px 0; }
.detail-label { display: block; color: #687385; font-size: 12px; margin-bottom: 5px; }
.detail-value { display: block; color: #17365d; font-weight: bold; font-size: 14px; min-height: 17px; overflow-wrap: anywhere; }
.form-actions { display: flex; gap: 10px; flex-wrap: wrap; margin-top: 20px; }
.search-form { display: flex; gap: 10px; margin-bottom: 18px; flex-wrap: wrap; }
.search-form input { flex: 1; min-width: 200px; }
.empty { text-align: center; padding: 25px; color: #777; }
.hint { color: #687385; font-size: 12px; margin-top: 6px; }
@media(max-width: 750px) { .details-grid { grid-template-columns: repeat(2, 1fr); } }
@media(max-width: 650px) { .top-bar { padding: 15px; } .container { padding: 0 12px; } .form-grid, .details-grid { grid-template-columns: 1fr; } .card { padding: 15px; } }
</style>
</head>
<body>
<header class="top-bar">
    <h2>OMP | Stock Return Management</h2>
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

<?php if ($mode === 'view' && $selectedReturn): ?>
<div class="page-heading"><h2>View Stock Return</h2><a href="stock_return.php" class="btn btn-secondary">← Back to List</a></div>
<div class="card">
    <h3><?= e($selectedReturn['transaction_no']) ?></h3>
    <div class="details-grid">
        <div><span class="detail-label">Return Number</span><span class="detail-value"><?= e($selectedReturn['transaction_no']) ?></span></div>
        <div><span class="detail-label">Tarehe</span><span class="detail-value"><?= e($selectedReturn['transaction_date']) ?></span></div>
        <div><span class="detail-label">Issue ID</span><span class="detail-value"><?= e($selectedReturn['reference_no'] ?: '-') ?></span></div>
        <div><span class="detail-label">Item ID / Bidhaa</span><span class="detail-value"><?= e($selectedReturn['item_code'] . ' - ' . $selectedReturn['item_name']) ?></span></div>
        <div><span class="detail-label">Staff</span><span class="detail-value"><?= e(trim(($selectedReturn['staff_name'] ?? '') . (!empty($selectedReturn['staff_no']) ? ' (' . $selectedReturn['staff_no'] . ')' : '')) ?: '-') ?></span></div>
        <div><span class="detail-label">Chanzo</span><span class="detail-value"><?php if ($selectedReturn['source_type'] === 'PROJECT'): ?><?= e(($selectedReturn['project_code'] ?? '') . ' - ' . ($selectedReturn['project_name'] ?? '')) ?><?php elseif ($selectedReturn['source_type'] === 'OC'): ?>OC<?php else: ?>Unknown<?php endif; ?></span></div>
        <div><span class="detail-label">Idadi Nzima</span><span class="detail-value"><?= e($selectedReturn['quantity_good']) ?></span></div>
        <div><span class="detail-label">Idadi Mbovu</span><span class="detail-value"><?= e($selectedReturn['quantity_damaged']) ?></span></div>
        <div><span class="detail-label">Jumla Iliyorejeshwa</span><span class="detail-value"><?= e((float)$selectedReturn['quantity_good'] + (float)$selectedReturn['quantity_damaged']) ?></span></div>
    </div>
    <div class="form-group"><label>Sababu / Maelezo</label><p><?= nl2br(e($selectedReturn['notes'] ?? '-')) ?></p></div>
    <div class="form-actions"><a class="btn btn-primary" href="stock_return.php?mode=edit&id=<?= (int)$selectedReturn['id'] ?>">Edit</a><a class="btn btn-secondary" href="stock_return.php">Back to List</a></div>
</div>
<?php elseif ($mode === 'add' || $mode === 'edit'): ?>
<div class="page-heading">
    <h2><?= $mode === 'edit' ? 'Edit Stock Return' : 'Add New Stock Return' ?></h2>
</div>

<div class="card">
    <h3><?= $mode === 'edit' ? 'Hariri Taarifa za Stock Return' : 'Rejesha Bidhaa Stoo' ?></h3>
    <p class="hint">Chagua Item ID kwanza. Mfumo utaonyesha miamala ya Stock Out ya bidhaa hiyo ambayo bado ina kiasi cha kurejeshwa.</p>

    <form method="POST" action="stock_return.php" id="returnForm">
        <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
        <input type="hidden" name="action" value="<?= $mode === 'edit' ? 'update_return' : 'save_return' ?>">
        <?php if ($mode === 'edit' && $selectedReturn): ?><input type="hidden" name="return_id" value="<?= (int)$selectedReturn['id'] ?>"><?php endif; ?>

        <div class="form-grid">
            <div class="form-group">
                <label>Tarehe ya Kurejesha <span class="required">*</span></label>
                <input type="date" name="transaction_date" value="<?= e($_POST['transaction_date'] ?? ($selectedReturn['transaction_date'] ?? date('Y-m-d'))) ?>" max="<?= date('Y-m-d') ?>" required>
            </div>
            <div class="form-group">
                <label>Item ID <span class="required">*</span></label>
                <select name="item_id" id="itemId" required>
                    <option value="">Chagua Item ID</option>
                    <?php foreach ($items as $item): ?>
                        <option value="<?= (int)$item['id'] ?>" <?= (string)($_POST['item_id'] ?? ($selectedReturn['item_id'] ?? '')) === (string)$item['id'] ? 'selected' : '' ?>>
                            <?= e($item['item_code'] . ' - ' . $item['item_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label>Transaction Number / Issue ID <span class="required">*</span></label>
                <select name="issue_line_id" id="issueId" required disabled>
                    <option value="">Kwanza chagua Item ID</option>
                </select>
                <div class="hint">Orodha hii itaonyesha Stock Out zilizopostiwa na ambazo hazijarejeshwa zote.</div>
            </div>
            <div class="form-group">
                <label>Jina la Bidhaa</label>
                <input type="text" id="itemName" readonly placeholder="Litajazwa baada ya kuchagua Item ID">
            </div>
        </div>

        <div class="details-grid">
            <div><span class="detail-label">Staff ID / Staff No.</span><span class="detail-value" id="staffId">-</span></div>
            <div><span class="detail-label">Jina la Staff</span><span class="detail-value" id="staffName">-</span></div>
            <div><span class="detail-label">Transaction Number</span><span class="detail-value" id="transactionNo">-</span></div>
            <div><span class="detail-label">Chanzo</span><span class="detail-value" id="sourceType">-</span></div>
            <div><span class="detail-label">Project ID / Code</span><span class="detail-value" id="projectCode">-</span></div>
            <div><span class="detail-label">Jina la Project</span><span class="detail-value" id="projectName">-</span></div>
            <div><span class="detail-label">Idadi Iliyotolewa</span><span class="detail-value" id="issuedQty">-</span></div>
            <div><span class="detail-label">Iliyorejeshwa Awali</span><span class="detail-value" id="returnedQty">-</span></div>
            <div><span class="detail-label">Baki Inayoweza Kurejeshwa</span><span class="detail-value" id="remainingQty">-</span></div>
        </div>

        <div class="form-grid">
            <div class="form-group">
                <label>Idadi Nzima</label>
                <input type="number" name="quantity_good" min="0" step="0.001" value="<?= e($_POST['quantity_good'] ?? ($selectedReturn['quantity_good'] ?? '')) ?>" placeholder="Idadi inayoweza kutumika">
            </div>
            <div class="form-group">
                <label>Idadi Mbovu</label>
                <input type="number" name="quantity_damaged" min="0" step="0.001" value="<?= e($_POST['quantity_damaged'] ?? ($selectedReturn['quantity_damaged'] ?? '')) ?>" placeholder="Idadi iliyoharibika">
            </div>
        </div>

        <div class="form-group">
            <label>Sababu / Maelezo</label>
            <textarea name="notes" placeholder="Andika maelezo ya kurejesha bidhaa..."><?= e($_POST['notes'] ?? ($selectedReturn['notes'] ?? '')) ?></textarea>
        </div>

        <div class="form-actions">
            <button type="submit" class="btn btn-success" onclick="return confirm('Unathibitisha <?= $mode === 'edit' ? 'kusasisha' : 'kuhifadhi' ?> Stock Return hii?');"><?= $mode === 'edit' ? 'Save Changes' : 'Hifadhi Stock Return' ?></button>
            <a href="stock_return.php" class="btn btn-secondary">Cancel</a>
        </div>
    </form>
</div>


<div class="form-actions" style="margin-top:-5px; margin-bottom:20px;">
    <a href="stock_return.php" class="btn btn-secondary">← Back to Stock Return List</a>
</div>
<?php else: ?>
<div class="page-heading">
    <h2>Stock Return List</h2>
    <a href="stock_return.php?mode=add" class="btn btn-primary">+ Add New Stock Return</a>
</div>

<div class="card">
    <h3>Stock Return History</h3>
    <form method="GET" action="stock_return.php" class="search-form">
        <input type="text" name="search" value="<?= e($search) ?>" placeholder="Tafuta Return No., Issue No., bidhaa au staff...">
        <button type="submit" class="btn btn-primary">Search</button>
        <a href="stock_return.php" class="btn btn-secondary">Reset</a>
    </form>
    <div class="table-wrapper">
        <table>
            <thead>
                <tr>
                    <th>#</th>
                    <th>Return Number</th>
                    <th>Tarehe</th>
                    <th>Item ID / Bidhaa</th>
                    <th>Issue ID</th>
                    <th>Staff</th>
                    <th>Idadi Nzima</th>
                    <th>Idadi Mbovu</th>
                    <th>Jumla Iliyorejeshwa</th>
                    <th>Chanzo</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
            <?php if ($returnRows): ?>
                <?php foreach ($returnRows as $index => $row): ?>
                    <tr>
                        <td><?= $index + 1 ?></td>
                        <td><?= e($row['transaction_no']) ?></td>
                        <td><?= e($row['transaction_date']) ?></td>
                        <td><?= e($row['item_code'] . ' - ' . $row['item_name']) ?></td>
                        <td><?= e($row['reference_no'] ?: '-') ?></td>
                        <td><?= e(trim(($row['staff_name'] ?? '') . (!empty($row['staff_no']) ? ' (' . $row['staff_no'] . ')' : '')) ?: '-') ?></td>
                        <td><?= e($row['quantity_good']) ?></td>
                        <td><?= e($row['quantity_damaged']) ?></td>
                        <td><?= e($row['total_returned']) ?></td>
                        <td>
                            <?php if ($row['source_type'] === 'PROJECT'): ?>
                                <?= e(($row['project_code'] ?? '') . ' - ' . ($row['project_name'] ?? '')) ?>
                            <?php elseif ($row['source_type'] === 'OC'): ?>
                                OC
                            <?php else: ?>
                                Unknown
                            <?php endif; ?>
                        </td>
                        <td>
                            <div class="action-buttons">
                                <a class="action-icon action-view" href="stock_return.php?mode=view&id=<?= (int)$row['id'] ?>" title="View" aria-label="View">
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
                                </a>
                                <a class="action-icon action-edit" href="stock_return.php?mode=edit&id=<?= (int)$row['id'] ?>" title="Edit" aria-label="Edit">
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L8 18l-4 1 1-4Z"/></svg>
                                </a>
                                <form method="POST" action="stock_return.php" style="display:inline;" onsubmit="return confirm('Una uhakika unataka kufuta Stock Return <?= e($row['transaction_no']) ?>? Idadi Nzima itaondolewa kwenye stock balance.');">
                                    <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                                    <input type="hidden" name="action" value="delete_return">
                                    <input type="hidden" name="return_id" value="<?= (int)$row['id'] ?>">
                                    <button type="submit" class="action-icon action-delete" title="Delete" aria-label="Delete">
                                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h18"/><path d="M8 6V4h8v2"/><path d="m19 6-1 14H6L5 6"/><path d="M10 11v5M14 11v5"/></svg>
                                    </button>
                                </form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php else: ?>
                <tr><td colspan="11" class="empty">Hakuna Stock Return iliyopatikana.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>
</div>

<script>
<?php if ($mode === 'add' || $mode === 'edit'): ?>
const itemsData = <?= $itemOptionsJson ?: '[]' ?>;
const itemSelect = document.getElementById('itemId');
const issueSelect = document.getElementById('issueId');
const itemNameInput = document.getElementById('itemName');
let issueRecords = [];

function clearIssueDetails() {
    ['staffId','staffName','transactionNo','sourceType','projectCode','projectName','issuedQty','returnedQty','remainingQty'].forEach(id => {
        document.getElementById(id).textContent = '-';
    });
}

function formatQty(value) {
    const n = Number(value || 0);
    return Number.isInteger(n) ? String(n) : n.toFixed(3).replace(/0+$/, '').replace(/\.$/, '');
}

async function loadIssues(itemId, selectedIssueId = '') {
    issueSelect.innerHTML = '<option value="">Inapakia miamala...</option>';
    issueSelect.disabled = true;
    clearIssueDetails();

    const item = itemsData.find(x => String(x.id) === String(itemId));
    itemNameInput.value = item ? item.name : '';

    if (!itemId) {
        issueSelect.innerHTML = '<option value="">Kwanza chagua Item ID</option>';
        return;
    }

    try {
        const excludeReturnId = <?= $mode === 'edit' && $selectedReturn ? (int)$selectedReturn['id'] : 0 ?>;
        const response = await fetch('stock_return.php?ajax=issues&item_id=' + encodeURIComponent(itemId) + '&exclude_return_id=' + excludeReturnId, {
            headers: {'X-Requested-With': 'XMLHttpRequest'}
        });
        const data = await response.json();

        if (!response.ok || !data.success) {
            throw new Error(data.message || 'Imeshindikana kupata Stock Out.');
        }

        issueRecords = data.issues || [];
        issueSelect.innerHTML = '<option value="">Chagua Transaction Number / Issue ID</option>';

        if (issueRecords.length === 0) {
            issueSelect.innerHTML = '<option value="">Hakuna Stock Out yenye baki la kurejeshwa</option>';
            issueSelect.disabled = true;
            return;
        }

        issueRecords.forEach(issue => {
            const option = document.createElement('option');
            option.value = issue.issue_line_id;
            option.textContent = issue.transaction_no + ' | ' + (issue.staff_label || 'Staff haijatajwa') + ' | Baki: ' + formatQty(issue.remaining_quantity);
            issueSelect.appendChild(option);
        });

        issueSelect.disabled = false;
        if (selectedIssueId) {
            issueSelect.value = String(selectedIssueId);
            showIssueDetails();
        }
    } catch (error) {
        issueSelect.innerHTML = '<option value="">Hitilafu: ' + error.message + '</option>';
        issueSelect.disabled = true;
    }
}

function showIssueDetails() {
    const issue = issueRecords.find(x => String(x.issue_line_id) === String(issueSelect.value));
    clearIssueDetails();
    if (!issue) return;

    document.getElementById('staffId').textContent = issue.staff_no || issue.staff_id || '-';
    document.getElementById('staffName').textContent = issue.staff_name || '-';
    document.getElementById('transactionNo').textContent = issue.transaction_no || '-';
    document.getElementById('sourceType').textContent = issue.source_label || issue.source_type || '-';
    document.getElementById('projectCode').textContent = issue.project_code || '-';
    document.getElementById('projectName').textContent = issue.project_name || '-';
    document.getElementById('issuedQty').textContent = formatQty(issue.issued_quantity);
    document.getElementById('returnedQty').textContent = formatQty(issue.already_returned);
    document.getElementById('remainingQty').textContent = formatQty(issue.remaining_quantity);
}

itemSelect.addEventListener('change', function() {
    loadIssues(this.value);
});
issueSelect.addEventListener('change', showIssueDetails);

// Restore the selected item if the form returned with a validation message.
if (itemSelect.value) {
    loadIssues(itemSelect.value, <?= json_encode((string)($_POST['issue_line_id'] ?? ($selectedReturn['return_of_line_id'] ?? ''))) ?>);
} else {
    clearIssueDetails();
}
<?php endif; ?>
</script>
</body>
</html>
