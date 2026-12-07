
<?php
session_start();

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/permissions.php';

omp_require_roles(['ADMIN', 'STOREKEEPER']);

date_default_timezone_set('Africa/Dar_es_Salaam');

/*
|--------------------------------------------------------------------------
| HELPERS
|--------------------------------------------------------------------------
*/

function e($value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function redirect_to(string $url): void {
    header('Location: ' . $url);
    exit;
}

function generate_transaction_no(): string {
    return 'SO-' . date('Ymd-His') . '-' . random_int(100, 999);
}

function valid_transaction_date(string $date): bool {
    $d = DateTime::createFromFormat('Y-m-d', $date);
    return $d && $d->format('Y-m-d') === $date && $date <= date('Y-m-d');
}

function verify_csrf(): void {
    if (
        empty($_POST['csrf_token']) ||
        empty($_SESSION['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])
    ) {
        throw new RuntimeException('Invalid security token. Please refresh the page and try again.');
    }
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

/*
|--------------------------------------------------------------------------
| STOCK BALANCE
|--------------------------------------------------------------------------
| Only POSTED transactions affect stock.
| IN  = adds usable quantity.
| OUT = deducts quantity.
| For returns, damaged quantity is excluded from usable stock.
|
| Stock Adjustment and Stock Return must also save their movement
| correctly as IN or OUT for this calculation to work.
|--------------------------------------------------------------------------
*/

function get_stock_balance(PDO $pdo, int $itemId, bool $lock = false): float {

    if ($lock) {
        $lockStmt = $pdo->prepare("
            SELECT id
            FROM items
            WHERE id = :id
            FOR UPDATE
        ");
        $lockStmt->execute([':id' => $itemId]);

        if (!$lockStmt->fetchColumn()) {
            throw new RuntimeException('Selected item was not found.');
        }
    }

    $stmt = $pdo->prepare("
        SELECT COALESCE(SUM(
            CASE
                WHEN st.movement = 'IN'
                    THEN COALESCE(stl.quantity, 0)
                         - COALESCE(stl.quantity_damaged, 0)

                WHEN st.movement = 'OUT'
                    THEN -COALESCE(stl.quantity, 0)

                ELSE 0
            END
        ), 0)
        FROM stock_transaction_lines stl
        INNER JOIN stock_transactions st
            ON st.id = stl.transaction_id
        WHERE stl.item_id = :item_id
          AND st.status = 'POSTED'
    ");

    $stmt->execute([':item_id' => $itemId]);

    return (float)$stmt->fetchColumn();
}

function get_item(PDO $pdo, int $itemId): ?array {
    $stmt = $pdo->prepare("
        SELECT i.id, i.item_code, i.item_name, i.is_active,
               u.unit_name, u.abbreviation
        FROM items i
        LEFT JOIN units u ON u.id = i.unit_id
        WHERE i.id = :id
        LIMIT 1
    ");

    $stmt->execute([':id' => $itemId]);

    $item = $stmt->fetch(PDO::FETCH_ASSOC);

    return $item ?: null;
}

/*
|--------------------------------------------------------------------------
| LOCK ITEMS AND CHECK TOTAL QUANTITY
|--------------------------------------------------------------------------
| This prevents issuing more stock when the same item appears
| on multiple lines in one transaction.
|--------------------------------------------------------------------------
*/

function check_stock_quantities(PDO $pdo, array $lines): void {

    $totals = [];

    foreach ($lines as $line) {
        $itemId = (int)$line['item_id'];

        if (!isset($totals[$itemId])) {
            $totals[$itemId] = 0;
        }

        $totals[$itemId] += (float)$line['quantity'];
    }

    // Lock items in ascending order to reduce deadlock risk.
    ksort($totals);

    foreach ($totals as $itemId => $totalQty) {

        $balance = get_stock_balance($pdo, (int)$itemId, true);
        $item = get_item($pdo, (int)$itemId);

        if ($totalQty > $balance) {
            throw new RuntimeException(
                'Insufficient stock for ' .
                ($item['item_name'] ?? 'selected item') .
                '. Required: ' . $totalQty .
                ', Available: ' . $balance
            );
        }
    }
}

/*
|--------------------------------------------------------------------------
| POST ACTIONS
|--------------------------------------------------------------------------
*/

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    try {

        verify_csrf();

        $action = $_POST['action'] ?? '';

        /*
        |--------------------------------------------------------------------------
        | APPROVE STAFF REQUEST
        |--------------------------------------------------------------------------
        */

        if ($action === 'approve_request') {

            $requestId = (int)($_POST['request_id'] ?? 0);
            $approved = $_POST['approved_quantity'] ?? [];
            $reviewNotes = trim($_POST['review_notes'] ?? '');

            if ($requestId <= 0) {
                throw new RuntimeException('Invalid request.');
            }

            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                SELECT id, status
                FROM stock_requests
                WHERE id = :id
                FOR UPDATE
            ");
            $stmt->execute([':id' => $requestId]);

            $request = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$request || $request['status'] !== 'PENDING') {
                throw new RuntimeException('Only pending requests can be approved.');
            }

            $stmt = $pdo->prepare("
                SELECT id, requested_quantity
                FROM stock_request_lines
                WHERE request_id = :request_id
                FOR UPDATE
            ");
            $stmt->execute([':request_id' => $requestId]);

            $lines = $stmt->fetchAll(PDO::FETCH_ASSOC);

            if (!$lines) {
                throw new RuntimeException('This request has no items.');
            }

            $approvedCount = 0;

            $updateLine = $pdo->prepare("
                UPDATE stock_request_lines
                SET approved_quantity = :approved
                WHERE id = :id
                  AND request_id = :request_id
            ");

            foreach ($lines as $line) {

                $lineId = (int)$line['id'];

                $qty = isset($approved[$lineId])
                    ? (float)$approved[$lineId]
                    : 0;

                $requestedQty = (float)$line['requested_quantity'];

                if (
                    !is_finite($qty) ||
                    $qty < 0 ||
                    $qty > $requestedQty
                ) {
                    throw new RuntimeException(
                        'Approved quantity cannot be negative or greater than requested quantity.'
                    );
                }

                if ($qty > 0) {
                    $approvedCount++;
                }

                $updateLine->execute([
                    ':approved' => $qty,
                    ':id' => $lineId,
                    ':request_id' => $requestId
                ]);
            }

            if ($approvedCount === 0) {
                throw new RuntimeException(
                    'Approve at least one item with a quantity greater than zero.'
                );
            }

            $stmt = $pdo->prepare("
                UPDATE stock_requests
                SET status = 'APPROVED',
                    reviewed_by = :reviewed_by,
                    reviewed_at = NOW(),
                    review_notes = :review_notes
                WHERE id = :id
            ");

            $stmt->execute([
                ':reviewed_by' => (int)$_SESSION['user_id'],
                ':review_notes' => $reviewNotes !== '' ? $reviewNotes : null,
                ':id' => $requestId
            ]);

            $pdo->commit();

            redirect_to('stock_out.php?tab=requests&message=approved');
        }

        /*
        |--------------------------------------------------------------------------
        | REJECT STAFF REQUEST
        |--------------------------------------------------------------------------
        */

        if ($action === 'reject_request') {

            $requestId = (int)($_POST['request_id'] ?? 0);
            $reason = trim($_POST['review_notes'] ?? '');

            if ($requestId <= 0) {
                throw new RuntimeException('Invalid request.');
            }

            if ($reason === '') {
                throw new RuntimeException(
                    'Please enter the reason for rejecting this request.'
                );
            }

            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                SELECT id, status
                FROM stock_requests
                WHERE id = :id
                FOR UPDATE
            ");
            $stmt->execute([':id' => $requestId]);

            $request = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$request || $request['status'] !== 'PENDING') {
                throw new RuntimeException(
                    'Only pending requests can be rejected.'
                );
            }

            $stmt = $pdo->prepare("
                UPDATE stock_requests
                SET status = 'REJECTED',
                    reviewed_by = :reviewed_by,
                    reviewed_at = NOW(),
                    review_notes = :review_notes
                WHERE id = :id
            ");

            $stmt->execute([
                ':reviewed_by' => (int)$_SESSION['user_id'],
                ':review_notes' => $reason,
                ':id' => $requestId
            ]);

            $pdo->commit();

            redirect_to('stock_out.php?tab=requests&message=rejected');
        }

        /*
        |--------------------------------------------------------------------------
        | ISSUE APPROVED STAFF REQUEST
        |--------------------------------------------------------------------------
        */

        if ($action === 'issue_request') {

            $requestId = (int)($_POST['request_id'] ?? 0);

            $transactionDate = trim($_POST['transaction_date'] ?? '');

            $sourceType = strtoupper(trim($_POST['source_type'] ?? 'UNKNOWN'));

            $projectId = !empty($_POST['project_id'])
                ? (int)$_POST['project_id']
                : null;

            $referenceNo = trim($_POST['reference_no'] ?? '');
            $notes = trim($_POST['notes'] ?? '');

            $quantities = $_POST['issue_quantity'] ?? [];

            if ($requestId <= 0) {
                throw new RuntimeException('Invalid request.');
            }

            if (!in_array($sourceType, ['OC', 'PROJECT', 'UNKNOWN'], true)) {
                throw new RuntimeException('Invalid source type.');
            }

            if ($sourceType === 'PROJECT' && !$projectId) {
                throw new RuntimeException('Please select a project.');
            }

            if (!valid_transaction_date($transactionDate)) {
                throw new RuntimeException(
                    'Issue date is required and cannot be in the future.'
                );
            }

            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                SELECT sr.*, s.full_name
                FROM stock_requests sr
                INNER JOIN staff s ON s.id = sr.staff_id
                WHERE sr.id = :id
                FOR UPDATE
            ");
            $stmt->execute([':id' => $requestId]);

            $request = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$request || $request['status'] !== 'APPROVED') {
                throw new RuntimeException(
                    'Only approved requests can be issued.'
                );
            }

            $stmt = $pdo->prepare("
                SELECT srl.*, i.item_name, i.is_active
                FROM stock_request_lines srl
                INNER JOIN items i ON i.id = srl.item_id
                WHERE srl.request_id = :request_id
                ORDER BY srl.item_id, srl.id
                FOR UPDATE
            ");
            $stmt->execute([':request_id' => $requestId]);

            $lines = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $issueLines = [];

            foreach ($lines as $line) {

                $lineId = (int)$line['id'];

                $approvedQty = (float)($line['approved_quantity'] ?? 0);
                $alreadyIssued = (float)($line['issued_quantity'] ?? 0);

                $remainingApproved = max(
                    0,
                    $approvedQty - $alreadyIssued
                );

                $issueQty = isset($quantities[$lineId])
                    ? (float)$quantities[$lineId]
                    : 0;

                if (
                    !is_finite($issueQty) ||
                    $issueQty < 0 ||
                    $issueQty > $remainingApproved
                ) {
                    throw new RuntimeException(
                        'Issue quantity for ' . $line['item_name'] .
                        ' cannot exceed its remaining approved quantity.'
                    );
                }

                if ($issueQty > 0) {

                    if ((int)$line['is_active'] !== 1) {
                        throw new RuntimeException(
                            'An item in this request is inactive.'
                        );
                    }

                    $issueLines[] = [
                        'request_line_id' => $lineId,
                        'item_id' => (int)$line['item_id'],
                        'quantity' => $issueQty
                    ];
                }
            }

            if (!$issueLines) {
                throw new RuntimeException(
                    'Enter at least one quantity to issue.'
                );
            }

            // Check combined quantity for repeated items.
            check_stock_quantities($pdo, $issueLines);

            $transactionNo = generate_transaction_no();

            $stmt = $pdo->prepare("
                INSERT INTO stock_transactions
                    (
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
                    )
                VALUES
                    (
                        :transaction_no,
                        'ISSUE',
                        'OUT',
                        :source_type,
                        :issued_by,
                        NULL,
                        :project_id,
                        :transaction_date,
                        :reference_no,
                        :notes,
                        'POSTED',
                        :created_by,
                        :posted_by,
                        NOW()
                    )
            ");

            $stmt->execute([
                ':transaction_no' => $transactionNo,
                ':source_type' => $sourceType,
                ':issued_by' => $request['full_name'],
                ':project_id' => $sourceType === 'PROJECT' ? $projectId : null,
                ':transaction_date' => $transactionDate,
                ':reference_no' => $referenceNo !== ''
                    ? $referenceNo
                    : $request['request_no'],
                ':notes' => $notes !== ''
                    ? $notes
                    : 'Issue against request ' . $request['request_no'],
                ':created_by' => (int)$_SESSION['user_id'],
                ':posted_by' => (int)$_SESSION['user_id']
            ]);

            $transactionId = (int)$pdo->lastInsertId();

            $insertLine = $pdo->prepare("
                INSERT INTO stock_transaction_lines
                    (
                        transaction_id,
                        item_id,
                        stock_request_line_id,
                        quantity,
                        quantity_damaged,
                        unit_cost,
                        issued_to_staff_id,
                        return_of_line_id,
                        notes
                    )
                VALUES
                    (
                        :transaction_id,
                        :item_id,
                        :request_line_id,
                        :quantity,
                        0,
                        0,
                        :staff_id,
                        NULL,
                        :notes
                    )
            ");

            $updateRequestLine = $pdo->prepare("
                UPDATE stock_request_lines
                SET issued_quantity = issued_quantity + :quantity
                WHERE id = :id
            ");

            foreach ($issueLines as $line) {

                $insertLine->execute([
                    ':transaction_id' => $transactionId,
                    ':item_id' => $line['item_id'],
                    ':request_line_id' => $line['request_line_id'],
                    ':quantity' => $line['quantity'],
                    ':staff_id' => (int)$request['staff_id'],
                    ':notes' => 'Issued against request ' . $request['request_no']
                ]);

                $updateRequestLine->execute([
                    ':quantity' => $line['quantity'],
                    ':id' => $line['request_line_id']
                ]);
            }

            // Check whether all approved quantities have been issued.
            $stmt = $pdo->prepare("
                SELECT COUNT(*)
                FROM stock_request_lines
                WHERE request_id = :request_id
                  AND COALESCE(issued_quantity, 0)
                      < COALESCE(approved_quantity, 0)
                  AND COALESCE(approved_quantity, 0) > 0
            ");

            $stmt->execute([':request_id' => $requestId]);

            $remainingLines = (int)$stmt->fetchColumn();

            if ($remainingLines === 0) {

                $stmt = $pdo->prepare("
                    UPDATE stock_requests
                    SET status = 'ISSUED'
                    WHERE id = :id
                ");

                $stmt->execute([':id' => $requestId]);
            }

            $pdo->commit();

            redirect_to('stock_out.php?tab=transactions&message=request_issued');
        }

        /*
        |--------------------------------------------------------------------------
        | SAVE MANUAL STOCK OUT
        |--------------------------------------------------------------------------
        */

        if ($action === 'save_manual') {

            $transactionId = (int)($_POST['transaction_id'] ?? 0);

            $submitStatus = strtoupper(
                trim($_POST['submit_status'] ?? 'DRAFT')
            );

            $transactionDate = trim($_POST['transaction_date'] ?? '');

            $sourceType = strtoupper(
                trim($_POST['source_type'] ?? 'UNKNOWN')
            );

            $projectId = !empty($_POST['project_id'])
                ? (int)$_POST['project_id']
                : null;

            $issuedBy = trim($_POST['issued_by'] ?? '');
            $referenceNo = trim($_POST['reference_no'] ?? '');
            $notes = trim($_POST['notes'] ?? '');

            $itemIds = $_POST['item_id'] ?? [];
            $staffIds = $_POST['staff_id'] ?? [];
            $quantities = $_POST['quantity'] ?? [];
            $lineNotes = $_POST['line_notes'] ?? [];

            if (!in_array($submitStatus, ['DRAFT', 'POSTED'], true)) {
                throw new RuntimeException('Invalid transaction status.');
            }

            if (!in_array($sourceType, ['OC', 'PROJECT', 'UNKNOWN'], true)) {
                throw new RuntimeException('Invalid source type.');
            }

            if ($sourceType === 'PROJECT' && !$projectId) {
                throw new RuntimeException('Please select a project.');
            }

            if (!valid_transaction_date($transactionDate)) {
                throw new RuntimeException(
                    'Transaction date is required and cannot be in the future.'
                );
            }

            if ($issuedBy === '') {
                throw new RuntimeException('Please enter Issued By.');
            }

            $validLines = [];

            foreach ($itemIds as $index => $itemIdValue) {

                $itemId = (int)$itemIdValue;

                $staffId = !empty($staffIds[$index])
                    ? (int)$staffIds[$index]
                    : null;

                $qty = isset($quantities[$index])
                    ? (float)$quantities[$index]
                    : 0;

                // Ignore a completely empty row.
                if ($itemId <= 0 && $qty <= 0) {
                    continue;
                }

                if (
                    $itemId <= 0 ||
                    $qty <= 0 ||
                    !is_finite($qty)
                ) {
                    throw new RuntimeException(
                        'Each Stock Out line must have an item and a quantity greater than zero.'
                    );
                }

                $item = get_item($pdo, $itemId);

                if (!$item || (int)$item['is_active'] !== 1) {
                    throw new RuntimeException(
                        'A selected item does not exist or is inactive.'
                    );
                }

                if ($staffId) {

                    $staffStmt = $pdo->prepare("
                        SELECT id
                        FROM staff
                        WHERE id = :id
                          AND is_active = 1
                    ");

                    $staffStmt->execute([':id' => $staffId]);

                    if (!$staffStmt->fetchColumn()) {
                        throw new RuntimeException(
                            'A selected staff member is inactive or does not exist.'
                        );
                    }
                }

                $validLines[] = [
                    'item_id' => $itemId,
                    'staff_id' => $staffId,
                    'quantity' => $qty,
                    'notes' => trim($lineNotes[$index] ?? '')
                ];
            }

            if (!$validLines) {
                throw new RuntimeException(
                    'Add at least one item to the Stock Out transaction.'
                );
            }

            $pdo->beginTransaction();

            /*
             * EDIT EXISTING DRAFT
             */

            if ($transactionId > 0) {

                $stmt = $pdo->prepare("
                    SELECT id, status
                    FROM stock_transactions
                    WHERE id = :id
                      AND transaction_type = 'ISSUE'
                    FOR UPDATE
                ");

                $stmt->execute([':id' => $transactionId]);

                $existing = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$existing || $existing['status'] !== 'DRAFT') {
                    throw new RuntimeException(
                        'Only draft Stock Out transactions can be edited.'
                    );
                }

                // Check stock before changing this Draft to POSTED.
                if ($submitStatus === 'POSTED') {
                    check_stock_quantities($pdo, $validLines);
                }

                $stmt = $pdo->prepare("
                    UPDATE stock_transactions
                    SET source_type = :source_type,
                        project_id = :project_id,
                        issued_by = :issued_by,
                        transaction_date = :transaction_date,
                        reference_no = :reference_no,
                        notes = :notes,
                        status = :status,
                        posted_by = :posted_by,
                        posted_at = :posted_at
                    WHERE id = :id
                      AND status = 'DRAFT'
                ");

                $stmt->execute([
                    ':source_type' => $sourceType,
                    ':project_id' => $sourceType === 'PROJECT' ? $projectId : null,
                    ':issued_by' => $issuedBy,
                    ':transaction_date' => $transactionDate,
                    ':reference_no' => $referenceNo !== '' ? $referenceNo : null,
                    ':notes' => $notes !== '' ? $notes : null,
                    ':status' => $submitStatus,
                    ':posted_by' => $submitStatus === 'POSTED'
                        ? (int)$_SESSION['user_id']
                        : null,
                    ':posted_at' => $submitStatus === 'POSTED'
                        ? date('Y-m-d H:i:s')
                        : null,
                    ':id' => $transactionId
                ]);

                // Draft lines do not affect stock, so replace them.
                $pdo->prepare("
                    DELETE FROM stock_transaction_lines
                    WHERE transaction_id = :id
                ")->execute([':id' => $transactionId]);

            } else {

                /*
                 * CREATE NEW MANUAL STOCK OUT
                 */

                $transactionNo = generate_transaction_no();

                $stmt = $pdo->prepare("
                    INSERT INTO stock_transactions
                        (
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
                        )
                    VALUES
                        (
                            :transaction_no,
                            'ISSUE',
                            'OUT',
                            :source_type,
                            :issued_by,
                            NULL,
                            :project_id,
                            :transaction_date,
                            :reference_no,
                            :notes,
                            :status,
                            :created_by,
                            :posted_by,
                            :posted_at
                        )
                ");

                $stmt->execute([
                    ':transaction_no' => $transactionNo,
                    ':source_type' => $sourceType,
                    ':issued_by' => $issuedBy,
                    ':project_id' => $sourceType === 'PROJECT' ? $projectId : null,
                    ':transaction_date' => $transactionDate,
                    ':reference_no' => $referenceNo !== '' ? $referenceNo : null,
                    ':notes' => $notes !== '' ? $notes : null,
                    ':status' => $submitStatus,
                    ':created_by' => (int)$_SESSION['user_id'],
                    ':posted_by' => $submitStatus === 'POSTED'
                        ? (int)$_SESSION['user_id']
                        : null,
                    ':posted_at' => $submitStatus === 'POSTED'
                        ? date('Y-m-d H:i:s')
                        : null
                ]);

                $transactionId = (int)$pdo->lastInsertId();

                if ($submitStatus === 'POSTED') {
                    check_stock_quantities($pdo, $validLines);
                }
            }

            /*
             * INSERT TRANSACTION LINES
             */

            $insertLine = $pdo->prepare("
                INSERT INTO stock_transaction_lines
                    (
                        transaction_id,
                        item_id,
                        stock_request_line_id,
                        quantity,
                        quantity_damaged,
                        unit_cost,
                        issued_to_staff_id,
                        return_of_line_id,
                        notes
                    )
                VALUES
                    (
                        :transaction_id,
                        :item_id,
                        NULL,
                        :quantity,
                        0,
                        0,
                        :staff_id,
                        NULL,
                        :notes
                    )
            ");

            foreach ($validLines as $line) {

                $insertLine->execute([
                    ':transaction_id' => $transactionId,
                    ':item_id' => $line['item_id'],
                    ':quantity' => $line['quantity'],
                    ':staff_id' => $line['staff_id'],
                    ':notes' => $line['notes'] !== ''
                        ? $line['notes']
                        : null
                ]);
            }

            $pdo->commit();

            redirect_to('stock_out.php?tab=transactions&message=saved');
        }

        /*
        |--------------------------------------------------------------------------
        | DELETE DRAFT MANUAL STOCK OUT
        |--------------------------------------------------------------------------
        */

        if ($action === 'delete_manual') {

            $transactionId = (int)($_POST['transaction_id'] ?? 0);

            if ($transactionId <= 0) {
                throw new RuntimeException('Invalid transaction.');
            }

            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                SELECT id, status
                FROM stock_transactions
                WHERE id = :id
                  AND transaction_type = 'ISSUE'
                FOR UPDATE
            ");

            $stmt->execute([':id' => $transactionId]);

            $transaction = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$transaction || $transaction['status'] !== 'DRAFT') {
                throw new RuntimeException(
                    'Only draft Stock Out transactions can be deleted.'
                );
            }

            $pdo->prepare("
                DELETE FROM stock_transaction_lines
                WHERE transaction_id = :id
            ")->execute([':id' => $transactionId]);

            $pdo->prepare("
                DELETE FROM stock_transactions
                WHERE id = :id
                  AND status = 'DRAFT'
            ")->execute([':id' => $transactionId]);

            $pdo->commit();

            redirect_to('stock_out.php?tab=transactions&message=deleted');
        }

        throw new RuntimeException('Unknown action.');

    } catch (Throwable $ex) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        $error = $ex->getMessage();
    }
}

/*
|--------------------------------------------------------------------------
| PAGE DATA
|--------------------------------------------------------------------------
*/

$tab = $_GET['tab'] ?? 'transactions';
$mode = $_GET['mode'] ?? '';
$id = (int)($_GET['id'] ?? 0);

if (!in_array($tab, ['transactions', 'requests'], true)) {
    $tab = 'transactions';
}

if (!in_array($mode, ['', 'add', 'edit', 'view', 'review', 'issue'], true)) {
    $mode = '';
}

if (!empty($_GET['message'])) {

    $messages = [
        'approved' => 'Staff request approved successfully.',
        'rejected' => 'Staff request rejected successfully.',
        'request_issued' => 'Approved request issued successfully.',
        'saved' => 'Stock Out transaction saved successfully.',
        'deleted' => 'Draft Stock Out transaction deleted successfully.'
    ];

    $success = $messages[$_GET['message']] ?? '';
}

/*
|--------------------------------------------------------------------------
| DROPDOWN DATA
|--------------------------------------------------------------------------
*/

$items = $pdo->query("
    SELECT i.id, i.item_code, i.item_name,
           u.abbreviation
    FROM items i
    LEFT JOIN units u ON u.id = i.unit_id
    WHERE i.is_active = 1
    ORDER BY i.item_name
")->fetchAll(PDO::FETCH_ASSOC);

$staffList = $pdo->query("
    SELECT id, full_name, department
    FROM staff
    WHERE is_active = 1
    ORDER BY full_name
")->fetchAll(PDO::FETCH_ASSOC);

/*
 * The query below assumes active projects have status = 'ACTIVE',
 * as in your original code.
 */
$projects = $pdo->query("
    SELECT id, project_code, project_name
    FROM projects
    WHERE status = 'ACTIVE'
    ORDER BY project_name
")->fetchAll(PDO::FETCH_ASSOC);


/*
|--------------------------------------------------------------------------
| STAFF REQUEST LIST
|--------------------------------------------------------------------------
*/

$requests = [];
$search = trim($_GET['search'] ?? '');

if ($tab === 'requests') {

    $sql = "
        SELECT
            sr.id,
            sr.request_no,
            sr.request_date,
            sr.purpose,
            sr.status,
            sr.reviewed_at,
            s.full_name,
            COUNT(srl.id) AS item_count,
            COALESCE(SUM(srl.requested_quantity), 0) AS total_requested,
            COALESCE(SUM(srl.approved_quantity), 0) AS total_approved,
            COALESCE(SUM(srl.issued_quantity), 0) AS total_issued

        FROM stock_requests sr

        INNER JOIN staff s
            ON s.id = sr.staff_id

        LEFT JOIN stock_request_lines srl
            ON srl.request_id = sr.id

        WHERE sr.status <> 'ISSUED'
    ";

    $params = [];

    if ($search !== '') {

        $sql .= "
            AND (
                sr.request_no LIKE :search1
                OR s.full_name LIKE :search2
                OR sr.purpose LIKE :search3
                OR sr.status LIKE :search4
                OR EXISTS (
                    SELECT 1
                    FROM stock_request_lines search_lines
                    INNER JOIN items search_items
                        ON search_items.id = search_lines.item_id
                    WHERE search_lines.request_id = sr.id
                    AND (
                        search_items.item_name LIKE :search5
                        OR search_items.item_code LIKE :search6
                    )
                )
            )
        ";

        $searchValue = '%' . $search . '%';

        $params = [
            ':search1' => $searchValue,
            ':search2' => $searchValue,
            ':search3' => $searchValue,
            ':search4' => $searchValue,
            ':search5' => $searchValue,
            ':search6' => $searchValue
        ];
    }

    $sql .= "
        GROUP BY
            sr.id,
            sr.request_no,
            sr.request_date,
            sr.purpose,
            sr.status,
            sr.reviewed_at,
            s.full_name,
            sr.created_at

        ORDER BY
            CASE sr.status
                WHEN 'PENDING' THEN 1
                WHEN 'APPROVED' THEN 2
                WHEN 'REJECTED' THEN 3
                ELSE 4
            END,
            sr.created_at DESC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $requests = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/*
|--------------------------------------------------------------------------
| STOCK OUT TRANSACTION LIST
|--------------------------------------------------------------------------
*/

$transactions = [];

$search = trim($_GET['search'] ?? '');

if ($tab === 'transactions') {

    $sql = "
        SELECT
            st.id,
            st.transaction_no,
            st.transaction_date,
            st.source_type,
            st.status,
            st.issued_by,
            st.reference_no,
            st.created_at,
            COUNT(stl.id) AS item_count,
            COALESCE(SUM(stl.quantity), 0) AS total_quantity
        FROM stock_transactions st
        LEFT JOIN stock_transaction_lines stl
            ON stl.transaction_id = st.id
        WHERE st.transaction_type = 'ISSUE'
    ";

    $params = [];

    if ($search !== '') {

        $sql .= "
            AND (
                st.transaction_no LIKE :search1
                OR st.reference_no LIKE :search2
                OR st.issued_by LIKE :search3
            )
        ";

        $searchValue = '%' . $search . '%';

        $params = [
            ':search1' => $searchValue,
            ':search2' => $searchValue,
            ':search3' => $searchValue
        ];
    }

    $sql .= "
        GROUP BY
            st.id,
            st.transaction_no,
            st.transaction_date,
            st.source_type,
            st.status,
            st.issued_by,
            st.reference_no,
            st.created_at
        ORDER BY st.created_at DESC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $transactions = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/*
|--------------------------------------------------------------------------
| SELECTED STAFF REQUEST
|--------------------------------------------------------------------------
*/

$selectedRequest = null;
$requestLines = [];

if ($id > 0 && in_array($mode, ['review', 'issue'], true)) {

    $stmt = $pdo->prepare("
        SELECT
            sr.*,
            s.full_name,
            s.department
        FROM stock_requests sr
        INNER JOIN staff s
            ON s.id = sr.staff_id
        WHERE sr.id = :id
        LIMIT 1
    ");

    $stmt->execute([':id' => $id]);

    $selectedRequest = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($selectedRequest) {

        $stmt = $pdo->prepare("
            SELECT
                srl.*,
                i.item_code,
                i.item_name,
                u.abbreviation
            FROM stock_request_lines srl
            INNER JOIN items i
                ON i.id = srl.item_id
            LEFT JOIN units u
                ON u.id = i.unit_id
            WHERE srl.request_id = :request_id
            ORDER BY srl.id
        ");

        $stmt->execute([':request_id' => $id]);

        $requestLines = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

/*
|--------------------------------------------------------------------------
| SELECTED MANUAL STOCK OUT TRANSACTION
|--------------------------------------------------------------------------
*/

$manualTransaction = null;
$manualLines = [];

if ($id > 0 && in_array($mode, ['edit', 'view'], true)) {

    $stmt = $pdo->prepare("
        SELECT *
        FROM stock_transactions
        WHERE id = :id
          AND transaction_type = 'ISSUE'
        LIMIT 1
    ");

    $stmt->execute([':id' => $id]);

    $manualTransaction = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($manualTransaction) {

        $stmt = $pdo->prepare("
            SELECT
                stl.*,
                i.item_code,
                i.item_name,
                u.abbreviation,
                s.full_name
            FROM stock_transaction_lines stl
            INNER JOIN items i
                ON i.id = stl.item_id
            LEFT JOIN units u
                ON u.id = i.unit_id
            LEFT JOIN staff s
                ON s.id = stl.issued_to_staff_id
            WHERE stl.transaction_id = :transaction_id
            ORDER BY stl.id
        ");

        $stmt->execute([':transaction_id' => $id]);

        $manualLines = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    if (
        $mode === 'edit' &&
        (!$manualTransaction || $manualTransaction['status'] !== 'DRAFT')
    ) {
        $mode = 'view';
    }
}

$pageTitle = 'Stock Out';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title><?= e($pageTitle) ?> | OMP Stock Management</title>

<style>
*{box-sizing:border-box}
body{margin:0;background:#f4f6f9;font-family:Arial,sans-serif;color:#263238}
.container{max-width:1250px;margin:25px auto;padding:0 18px}
.header{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:20px}
h2{color:#17365d;margin:0}
h3{color:#17365d;margin-top:0}
.card{background:#fff;padding:20px;border-radius:8px;box-shadow:0 2px 8px rgba(0,0,0,.06);margin-bottom:20px}
.tabs{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:18px}
.btn{display:inline-block;border:0;border-radius:5px;padding:10px 15px;text-decoration:none;cursor:pointer;font-size:14px}
.primary{background:#17365d;color:#fff}
.secondary{background:#64748b;color:#fff}
.success-btn{background:#198754;color:#fff}
.danger-btn{background:#dc3545;color:#fff}
.warning-btn{background:#f0ad4e;color:#17202a}
.active-tab{background:#17365d;color:#fff}
.inactive-tab{background:#e5e7eb;color:#263238}
table{width:100%;border-collapse:collapse;background:#fff}
th,td{padding:11px 9px;border-bottom:1px solid #e5e7eb;text-align:left;font-size:13px;vertical-align:middle}
th{background:#f1f5f9;color:#17365d}
input,select,textarea{width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:5px;font-size:14px}
textarea{min-height:75px;resize:vertical}
label{font-weight:bold;font-size:13px;display:block;margin-bottom:6px}
.form-grid{display:grid;grid-template-columns:repeat(3,1fr);gap:15px;margin-bottom:15px}
.form-group{margin-bottom:12px}
.table-wrap{overflow-x:auto}
.alert{padding:12px 15px;border-radius:5px;margin-bottom:15px}
.alert-error{background:#fee2e2;color:#991b1b}
.alert-success{background:#dcfce7;color:#166534}
.badge{padding:5px 8px;border-radius:12px;font-size:11px;font-weight:bold;display:inline-block}
.pending{background:#fff3cd;color:#856404}
.approved{background:#dbeafe;color:#1d4ed8}
.rejected{background:#fee2e2;color:#b91c1c}
.issued{background:#dcfce7;color:#166534}
.draft{background:#e5e7eb;color:#374151}
.posted{background:#dcfce7;color:#166534}
.actions{display:flex;gap:7px;align-items:center}
.icon-btn{display:inline-flex;align-items:center;justify-content:center;width:31px;height:31px;border-radius:5px;text-decoration:none;background:#e8eef5;color:#17365d;font-size:16px;border:0;cursor:pointer}
.icon-btn:hover{background:#d2deeb}
.small{font-size:12px;color:#64748b}
.item-row{display:grid;grid-template-columns:2fr 1fr 2fr 40px;gap:10px;align-items:end;margin-bottom:10px}
.right{text-align:right}
.hidden{display:none}
.info-grid{display:grid;grid-template-columns:repeat(3,1fr);gap:15px;margin-bottom:18px}
.info-item label{margin-bottom:5px}
.info-value{font-size:14px}
@media(max-width:750px){
 .form-grid,.info-grid{grid-template-columns:1fr}
 .header{align-items:flex-start}
}
</style>
</head>

<body>
<div class="container">

<div class="header">
    <div>
        <h2>Stock Out Management</h2>
        <div class="small">Manage staff requests and stock issue transactions</div>
    </div>

   <div class="actions">
    <a class="btn secondary" href="<?= strtoupper($_SESSION['role'] ?? $_SESSION['role_name'] ?? '') === 'STOREKEEPER'
        ? '../storekeeper/dashboard.php'
        : 'dashboard.php' ?>">
        ← Dashboard
    </a>

    <a class="btn danger-btn" href="../auth/logout.php">
        Logout
    </a>
</div>
</div>
</div>

<?php if ($error): ?>
    <div class="alert alert-error"><?= e($error) ?></div>
<?php endif; ?>

<?php if ($success): ?>
    <div class="alert alert-success"><?= e($success) ?></div>
<?php endif; ?>

<div class="tabs">
    <a class="btn <?= $tab === 'transactions' ? 'active-tab' : 'inactive-tab' ?>"
       href="stock_out.php?tab=transactions">
        Stock Out Transactions
    </a>

    <a class="btn <?= $tab === 'requests' ? 'active-tab' : 'inactive-tab' ?>"
       href="stock_out.php?tab=requests">
        Staff Requests
    </a>

    <a class="btn primary"
       href="stock_out.php?tab=transactions&mode=add">
        + Manual Stock Out
    </a>
</div>

<?php
/*
|--------------------------------------------------------------------------
| REVIEW STAFF REQUEST
|--------------------------------------------------------------------------
*/
if ($mode === 'review' && $selectedRequest):
?>

<div class="card">

    <div class="header">
        <h3>Review Staff Request</h3>
        <a class="btn secondary" href="stock_out.php?tab=requests">
            ← Back to Requests
        </a>
    </div>

    <div class="info-grid">

        <div class="info-item">
            <label>Request Number</label>
            <div class="info-value"><?= e($selectedRequest['request_no']) ?></div>
        </div>

        <div class="info-item">
            <label>Staff Name</label>
            <div class="info-value"><?= e($selectedRequest['full_name']) ?></div>
        </div>

        <div class="info-item">
            <label>Department</label>
            <div class="info-value"><?= e($selectedRequest['department']) ?></div>
        </div>

        <div class="info-item">
            <label>Request Date</label>
            <div class="info-value"><?= e($selectedRequest['request_date']) ?></div>
        </div>

        <div class="info-item">
            <label>Status</label>
            <div class="info-value">
                <span class="badge <?= e(strtolower($selectedRequest['status'])) ?>">
                    <?= e($selectedRequest['status']) ?>
                </span>
            </div>
        </div>

        <div class="info-item">
            <label>Purpose</label>
            <div class="info-value"><?= e($selectedRequest['purpose']) ?></div>
        </div>

    </div>

    <h3>Requested Items</h3>

    <div class="table-wrap">
    <table>
        <thead>
            <tr>
                <th>Item</th>
                <th>Requested Quantity</th>
                <th>Unit</th>
                <th>Notes</th>

                <?php if ($selectedRequest['status'] === 'PENDING'): ?>
                    <th>Approve Quantity</th>
                <?php else: ?>
                    <th>Approved Quantity</th>
                    <th>Already Issued</th>
                <?php endif; ?>
            </tr>
        </thead>

        <tbody>
        <?php foreach ($requestLines as $line): ?>
            <tr>
                <td>
                    <?= e($line['item_code'] . ' - ' . $line['item_name']) ?>
                </td>

                <td><?= e($line['requested_quantity']) ?></td>

                <td><?= e($line['abbreviation']) ?></td>

                <td><?= e($line['notes']) ?></td>

                <?php if ($selectedRequest['status'] === 'PENDING'): ?>
                    <td>
                        <input
                            type="number"
                            step="0.01"
                            min="0"
                            max="<?= e($line['requested_quantity']) ?>"
                            name="approved_quantity[<?= (int)$line['id'] ?>]"
                            form="approveRequestForm"
                            value="<?= e($line['requested_quantity']) ?>"
                            required
                        >
                    </td>
                <?php else: ?>
                    <td><?= e($line['approved_quantity'] ?? 0) ?></td>
                    <td><?= e($line['issued_quantity'] ?? 0) ?></td>
                <?php endif; ?>
            </tr>
        <?php endforeach; ?>

        <?php if (!$requestLines): ?>
            <tr><td colspan="6">No items found for this request.</td></tr>
        <?php endif; ?>
        </tbody>
    </table>
    </div>

    <?php if ($selectedRequest['status'] === 'PENDING'): ?>

        <form method="post" id="approveRequestForm" style="margin-top:18px">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="approve_request">
            <input type="hidden" name="request_id" value="<?= (int)$id ?>">

            <div class="form-group">
                <label>Review Notes</label>
                <textarea name="review_notes"
                          placeholder="Optional approval notes"></textarea>
            </div>

            <button
                class="btn success-btn"
                type="submit"
                onclick="return confirm('Approve this staff request?')"
            >
                Approve Request
            </button>
        </form>

        <form method="post"
              style="margin-top:18px"
              onsubmit="return confirm('Reject this staff request?')">

            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="reject_request">
            <input type="hidden" name="request_id" value="<?= (int)$id ?>">

            <div class="form-group">
                <label>Reason for Rejection (Required)</label>
                <textarea name="review_notes"
                          required
                          placeholder="Enter rejection reason"></textarea>
            </div>

            <button class="btn danger-btn" type="submit">
                Reject Request
            </button>
        </form>

    <?php else: ?>

        <div class="alert alert-success" style="margin-top:18px">
            This request has already been reviewed.
        </div>

        <?php if (!empty($selectedRequest['review_notes'])): ?>
            <div class="form-group">
                <label>Review Notes</label>
                <div><?= nl2br(e($selectedRequest['review_notes'])) ?></div>
            </div>
        <?php endif; ?>

        <?php if ($selectedRequest['status'] === 'APPROVED'): ?>
            <a class="btn success-btn"
               href="stock_out.php?tab=requests&mode=issue&id=<?= (int)$id ?>">
                Issue Approved Items
            </a>
        <?php endif; ?>

    <?php endif; ?>

</div>

<?php
/*
|--------------------------------------------------------------------------
| ISSUE APPROVED REQUEST
|--------------------------------------------------------------------------
*/
elseif ($mode === 'issue' && $selectedRequest):
?>

<div class="card">

    <div class="header">
        <h3>Issue Approved Staff Request</h3>

        <a class="btn secondary" href="stock_out.php?tab=requests">
            ← Back to Requests
        </a>
    </div>

    <div class="info-grid">

        <div class="info-item">
            <label>Request Number</label>
            <div class="info-value"><?= e($selectedRequest['request_no']) ?></div>
        </div>

        <div class="info-item">
            <label>Staff Name</label>
            <div class="info-value"><?= e($selectedRequest['full_name']) ?></div>
        </div>

        <div class="info-item">
            <label>Department</label>
            <div class="info-value"><?= e($selectedRequest['department']) ?></div>
        </div>

        <div class="info-item">
            <label>Request Date</label>
            <div class="info-value"><?= e($selectedRequest['request_date']) ?></div>
        </div>

        <div class="info-item">
            <label>Purpose</label>
            <div class="info-value"><?= e($selectedRequest['purpose']) ?></div>
        </div>

        <div class="info-item">
            <label>Status</label>
            <div class="info-value">
                <span class="badge approved">
                    <?= e($selectedRequest['status']) ?>
                </span>
            </div>
        </div>

    </div>

    <?php if ($selectedRequest['status'] !== 'APPROVED'): ?>

        <div class="alert alert-error">
            Only approved requests can be issued.
        </div>

    <?php else: ?>

    <form method="post" id="issueRequestForm">

        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
        <input type="hidden" name="action" value="issue_request">
        <input type="hidden" name="request_id" value="<?= (int)$id ?>">

        <div class="form-grid">

            <div class="form-group">
                <label>Issue Date</label>
                <input
                    type="date"
                    name="transaction_date"
                    value="<?= date('Y-m-d') ?>"
                    max="<?= date('Y-m-d') ?>"
                    required
                >
            </div>

            <div class="form-group">
                <label>Source Type</label>

                <select
                    name="source_type"
                    id="request_source_type"
                    onchange="toggleProject('request_source_type','request_project_wrap')"
                >
                    <option value="UNKNOWN">UNKNOWN</option>
                    <option value="OC">OC</option>
                    <option value="PROJECT">PROJECT</option>
                </select>
            </div>

            <div class="form-group"
                 id="request_project_wrap"
                 style="display:none">

                <label>Project</label>

                <select name="project_id">
                    <option value="">Select Project</option>

                    <?php foreach ($projects as $project): ?>
                        <option value="<?= (int)$project['id'] ?>">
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
                    value="<?= e($selectedRequest['request_no']) ?>"
                >
            </div>

        </div>

        <h3>Approved Items</h3>

        <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Item</th>
                    <th>Requested</th>
                    <th>Approved</th>
                    <th>Already Issued</th>
                    <th>Remaining Approved</th>
                    <th>Available Stock</th>
                    <th>Issue Now</th>
                    <th>Unit</th>
                </tr>
            </thead>

            <tbody>

            <?php foreach ($requestLines as $line):

                $approvedQty = (float)($line['approved_quantity'] ?? 0);
                $issuedQty = (float)($line['issued_quantity'] ?? 0);

                $remainingQty = max(0, $approvedQty - $issuedQty);

                $balance = get_stock_balance(
                    $pdo,
                    (int)$line['item_id']
                );

                $maxIssue = min($remainingQty, max(0, $balance));

            ?>

                <tr>
                    <td>
                        <?= e($line['item_code'] . ' - ' . $line['item_name']) ?>
                    </td>

                    <td><?= e($line['requested_quantity']) ?></td>

                    <td><?= e($approvedQty) ?></td>

                    <td><?= e($issuedQty) ?></td>

                    <td><?= e($remainingQty) ?></td>

                    <td><?= e($balance) ?></td>

                    <td>
                        <?php if ($remainingQty > 0): ?>
                            <input
                                type="number"
                                step="0.01"
                                min="0"
                                max="<?= e($maxIssue) ?>"
                                name="issue_quantity[<?= (int)$line['id'] ?>]"
                                value="0"
                            >
                        <?php else: ?>
                            <span class="small">Fully issued</span>
                        <?php endif; ?>
                    </td>

                    <td><?= e($line['abbreviation']) ?></td>
                </tr>

            <?php endforeach; ?>

            </tbody>
        </table>
        </div>

        <div class="form-group" style="margin-top:15px">
            <label>Notes</label>
            <textarea name="notes"
                      placeholder="Optional issue notes"></textarea>
        </div>

        <button
            class="btn success-btn"
            type="submit"
            onclick="return confirm('Post this Stock Out transaction? Stock will be deducted.')"
        >
            Confirm and Post Issue
        </button>

    </form>

    <?php endif; ?>

</div>

<?php
/*
|--------------------------------------------------------------------------
| MANUAL STOCK OUT FORM
|--------------------------------------------------------------------------
*/
elseif (in_array($mode, ['add', 'edit', 'view'], true)):

    $isView = ($mode === 'view');
    $isEdit = ($mode === 'edit');

    $formTransaction = $manualTransaction ?: [];
    $formLines = $manualLines;

    if ($mode === 'add') {

        $formTransaction = [
            'transaction_date' => date('Y-m-d'),
            'source_type' => 'UNKNOWN',
            'project_id' => '',
            'issued_by' => '',
            'reference_no' => '',
            'notes' => '',
            'status' => 'DRAFT'
        ];

        $formLines = [[
            'item_id' => '',
            'quantity' => '',
            'issued_to_staff_id' => '',
            'notes' => ''
        ]];
    }

?>

<div class="card">

    <div class="header">
        <h3>
            <?= $isView
                ? 'View Stock Out'
                : ($isEdit ? 'Edit Draft Stock Out' : 'New Manual Stock Out') ?>
        </h3>

        <a class="btn secondary"
           href="stock_out.php?tab=transactions">
            ← Back to List
        </a>
    </div>

    <?php if (!$manualTransaction && $mode !== 'add'): ?>

        <div class="alert alert-error">
            Stock Out transaction was not found.
        </div>

    <?php else: ?>

    <form method="post" id="manualForm">

        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
        <input type="hidden" name="action" value="save_manual">

        <input
            type="hidden"
            name="transaction_id"
            value="<?= (int)($formTransaction['id'] ?? 0) ?>"
        >

        <div class="form-grid">

            <div class="form-group">
                <label>Transaction Date</label>

                <input
                    type="date"
                    name="transaction_date"
                    value="<?= e($formTransaction['transaction_date'] ?? date('Y-m-d')) ?>"
                    max="<?= date('Y-m-d') ?>"
                    required
                    <?= $isView ? 'disabled' : '' ?>
                >
            </div>

            <div class="form-group">
                <label>Source Type</label>

                <select
                    name="source_type"
                    id="manual_source_type"
                    onchange="toggleProject('manual_source_type','manual_project_wrap')"
                    <?= $isView ? 'disabled' : '' ?>
                >
                    <?php foreach (['OC', 'PROJECT', 'UNKNOWN'] as $source): ?>
                        <option
                            value="<?= $source ?>"
                            <?= ($formTransaction['source_type'] ?? 'UNKNOWN') === $source ? 'selected' : '' ?>
                        >
                            <?= $source ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div
                class="form-group"
                id="manual_project_wrap"
                style="display:none"
            >
                <label>Project</label>

                <select
                    name="project_id"
                    <?= $isView ? 'disabled' : '' ?>
                >
                    <option value="">Select Project</option>

                    <?php foreach ($projects as $project): ?>
                        <option
                            value="<?= (int)$project['id'] ?>"
                            <?= (string)($formTransaction['project_id'] ?? '') === (string)$project['id'] ? 'selected' : '' ?>
                        >
                            <?= e($project['project_code'] . ' - ' . $project['project_name']) ?>
                        </option>
                    <?php endforeach; ?>

                </select>
            </div>

            <div class="form-group">
                <label>Issued By</label>

                <input
                    type="text"
                    name="issued_by"
                    value="<?= e($formTransaction['issued_by'] ?? '') ?>"
                    required
                    <?= $isView ? 'disabled' : '' ?>
                >
            </div>

            <div class="form-group">
                <label>Reference Number</label>

                <input
                    type="text"
                    name="reference_no"
                    value="<?= e($formTransaction['reference_no'] ?? '') ?>"
                    <?= $isView ? 'disabled' : '' ?>
                >
            </div>

            <div class="form-group">
                <label>Status</label>

                <input
                    type="text"
                    value="<?= e($formTransaction['status'] ?? 'DRAFT') ?>"
                    disabled
                >
            </div>

        </div>

        <h3>Items to Issue</h3>

        <div class="table-wrap">
        <table>

            <thead>
                <tr>
                    <th style="width:30%">Item</th>
                    <th>Available Balance</th>
                    <th>Quantity Issued</th>
                    <th>Received By</th>
                    <th>Line Notes</th>

                    <?php if (!$isView): ?>
                        <th>Action</th>
                    <?php endif; ?>
                </tr>
            </thead>

            <tbody id="manualLines">

            <?php foreach ($formLines as $line):

                $selectedItemId = (int)($line['item_id'] ?? 0);

                $balance = $selectedItemId
                    ? get_stock_balance($pdo, $selectedItemId)
                    : 0;

                $selectedStaffId = $line['issued_to_staff_id']
                    ?? $line['staff_id']
                    ?? '';

            ?>

                <tr>

                    <td>
                        <?php if ($isView): ?>

                            <?= e(
                                ($line['item_code'] ?? '') .
                                ' - ' .
                                ($line['item_name'] ?? '')
                            ) ?>

                        <?php else: ?>

                            <select
                                name="item_id[]"
                                class="item-select"
                                onchange="updateBalance(this)"
                                required
                            >
                                <option value="">Select Item</option>

                                <?php foreach ($items as $item): ?>

                                    <option
                                        value="<?= (int)$item['id'] ?>"
                                        data-balance="<?= e(get_stock_balance($pdo, (int)$item['id'])) ?>"
                                        <?= $selectedItemId === (int)$item['id'] ? 'selected' : '' ?>
                                    >
                                        <?= e(
                                            $item['item_code'] .
                                            ' - ' .
                                            $item['item_name'] .
                                            ' (' .
                                            $item['abbreviation'] .
                                            ')'
                                        ) ?>
                                    </option>

                                <?php endforeach; ?>

                            </select>

                        <?php endif; ?>
                    </td>

                    <td class="balance-cell"><?= e($balance) ?></td>

                    <td>
                        <input
                            type="number"
                            step="0.01"
                            min="0.01"
                            name="quantity[]"
                            value="<?= e($line['quantity'] ?? '') ?>"
                            required
                            <?= $isView ? 'disabled' : '' ?>
                        >
                    </td>

                    <td>

                        <?php if ($isView): ?>

                            <?= e($line['full_name'] ?? '-') ?>

                        <?php else: ?>

                            <select name="staff_id[]">
                                <option value="">Select Staff</option>

                                <?php foreach ($staffList as $staff): ?>
                                    <option
                                        value="<?= (int)$staff['id'] ?>"
                                        <?= (string)$selectedStaffId === (string)$staff['id'] ? 'selected' : '' ?>
                                    >
                                        <?= e(
                                            $staff['full_name'] .
                                            ' - ' .
                                            $staff['department']
                                        ) ?>
                                    </option>
                                <?php endforeach; ?>

                            </select>

                        <?php endif; ?>

                    </td>

                    <td>
                        <input
                            type="text"
                            name="line_notes[]"
                            value="<?= e($line['notes'] ?? '') ?>"
                            <?= $isView ? 'disabled' : '' ?>
                        >
                    </td>

                    <?php if (!$isView): ?>
                        <td>
                            <button
                                type="button"
                                class="icon-btn"
                                title="Remove item"
                                onclick="removeManualLine(this)"
                            >
                                🗑
                            </button>
                        </td>
                    <?php endif; ?>

                </tr>

            <?php endforeach; ?>

            </tbody>
        </table>
        </div>

        <?php if (!$isView): ?>

            <button
                type="button"
                class="btn secondary"
                style="margin-top:12px"
                onclick="addManualLine()"
            >
                + Add Item
            </button>

            <div class="form-group" style="margin-top:15px">
                <label>Notes</label>

                <textarea name="notes"><?= e($formTransaction['notes'] ?? '') ?></textarea>
            </div>

            <button
                class="btn warning-btn"
                type="submit"
                name="submit_status"
                value="DRAFT"
            >
                Save as Draft
            </button>

            <button
                class="btn success-btn"
                type="submit"
                name="submit_status"
                value="POSTED"
                onclick="return confirm('Confirm and post this Stock Out? Stock will be deducted.')"
            >
                Confirm and Post
            </button>

        <?php else: ?>

            <div class="form-group" style="margin-top:15px">
                <label>Notes</label>

                <textarea disabled><?= e($formTransaction['notes'] ?? '') ?></textarea>
            </div>

        <?php endif; ?>

    </form>

    <?php if (!$isView && $isEdit): ?>

        <form
            method="post"
            style="margin-top:15px"
            onsubmit="return confirm('Delete this draft Stock Out transaction?')"
        >
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="delete_manual">
            <input type="hidden" name="transaction_id" value="<?= (int)$id ?>">

            <button class="btn danger-btn" type="submit">
                Delete Draft
            </button>
        </form>

    <?php endif; ?>

    <?php endif; ?>

</div>

<?php
/*
|--------------------------------------------------------------------------
| STAFF REQUESTS LIST
|--------------------------------------------------------------------------
*/
elseif ($tab === 'requests'):
?>

<div class="card">

    <h3>Staff Requests</h3>

    <p class="small">
        Review requests submitted by staff members, approve quantities,
        reject requests, or issue approved items.
    </p>

    <form method="get" class="form-grid">

        <input type="hidden" name="tab" value="requests">

        <div class="form-group">
            <label>Search Staff Requests</label>

            <input
                type="text"
                name="search"
                value="<?= e($search) ?>"
                placeholder="Request No., Staff, Item, Purpose or Status"
            >
        </div>

        <div class="form-group" style="align-self:end">

            <button class="btn primary" type="submit">
                Search
            </button>

            <a
                class="btn secondary"
                href="stock_out.php?tab=requests"
            >
                Reset
            </a>

        </div>

    </form>


    <div class="table-wrap">
    <table>

        <thead>
            <tr>
                <th>Request No.</th>
                <th>Date</th>
                <th>Staff</th>
                <th>Purpose</th>
                <th>Items</th>
                <th>Requested</th>
                <th>Approved</th>
                <th>Issued</th>
                <th>Status</th>
                <th>Action</th>
            </tr>
        </thead>

        <tbody>

        <?php if (!$requests): ?>

            <tr>
                <td colspan="10">No staff requests found.</td>
            </tr>

        <?php else: ?>

            <?php foreach ($requests as $request):

                $statusClass = strtolower($request['status']);

                $partIssued = (
                    $request['status'] === 'APPROVED' &&
                    (float)$request['total_issued'] > 0
                );

            ?>

            <tr>

                <td><?= e($request['request_no']) ?></td>

                <td><?= e($request['request_date']) ?></td>

                <td><?= e($request['full_name']) ?></td>

                <td><?= e($request['purpose']) ?></td>

                <td><?= (int)$request['item_count'] ?></td>

                <td><?= e($request['total_requested']) ?></td>

                <td><?= e($request['total_approved']) ?></td>

                <td><?= e($request['total_issued']) ?></td>

                <td>
                    <span class="badge <?= e($statusClass) ?>">
                        <?= $partIssued
                            ? 'PARTIALLY ISSUED'
                            : e($request['status']) ?>
                    </span>
                </td>

                <td>
                    <div class="actions">

                        <?php if ($request['status'] === 'PENDING'): ?>

                            <a
                                class="icon-btn"
                                title="Review request"
                                href="stock_out.php?tab=requests&mode=review&id=<?= (int)$request['id'] ?>"
                            >
                                ✎
                            </a>

                        <?php elseif ($request['status'] === 'APPROVED'): ?>

                            <a
                                class="icon-btn"
                                title="Issue approved items"
                                href="stock_out.php?tab=requests&mode=issue&id=<?= (int)$request['id'] ?>"
                            >
                                ⇧
                            </a>

                            <a
                                class="icon-btn"
                                title="View request"
                                href="stock_out.php?tab=requests&mode=review&id=<?= (int)$request['id'] ?>"
                            >
                                👁
                            </a>

                        <?php else: ?>

                            <a
                                class="icon-btn"
                                title="View request"
                                href="stock_out.php?tab=requests&mode=review&id=<?= (int)$request['id'] ?>"
                            >
                                👁
                            </a>

                        <?php endif; ?>

                    </div>
                </td>

            </tr>

            <?php endforeach; ?>

        <?php endif; ?>

        </tbody>
    </table>
    </div>

</div>

<?php
/*
|--------------------------------------------------------------------------
| STOCK OUT TRANSACTIONS LIST
|--------------------------------------------------------------------------
*/
else:
?>

<div class="card">

    <div class="header">
        <h3>Stock Out Transactions</h3>

        <a
            class="btn primary"
            href="stock_out.php?tab=transactions&mode=add"
        >
            + New Manual Stock Out
        </a>
    </div>

    <form method="get" class="form-grid">

        <input type="hidden" name="tab" value="transactions">

        <div class="form-group">
            <label>Search</label>

            <input
                type="text"
                name="search"
                value="<?= e($search) ?>"
                placeholder="Transaction No., Reference or Issued By"
            >
        </div>

        <div class="form-group" style="align-self:end">

            <button class="btn primary" type="submit">
                Search
            </button>

            <a
                class="btn secondary"
                href="stock_out.php?tab=transactions"
            >
                Reset
            </a>

        </div>

    </form>

    <div class="table-wrap">
    <table>

        <thead>
            <tr>
                <th>Transaction No.</th>
                <th>Date</th>
                <th>Source</th>
                <th>Issued By</th>
                <th>Reference</th>
                <th>Items</th>
                <th>Total Quantity</th>
                <th>Status</th>
                <th>Action</th>
            </tr>
        </thead>

        <tbody>

        <?php if (!$transactions): ?>

            <tr>
                <td colspan="9">No Stock Out transactions found.</td>
            </tr>

        <?php else: ?>

            <?php foreach ($transactions as $transaction): ?>

            <tr>

                <td><?= e($transaction['transaction_no']) ?></td>

                <td><?= e($transaction['transaction_date']) ?></td>

                <td><?= e($transaction['source_type']) ?></td>

                <td><?= e($transaction['issued_by']) ?></td>

                <td><?= e($transaction['reference_no']) ?></td>

                <td><?= (int)$transaction['item_count'] ?></td>

                <td><?= e($transaction['total_quantity']) ?></td>

                <td>
                    <span class="badge <?= e(strtolower($transaction['status'])) ?>">
                        <?= e($transaction['status']) ?>
                    </span>
                </td>

                <td>
                    <div class="actions">

                        <a
                            class="icon-btn"
                            title="View"
                            href="stock_out.php?tab=transactions&mode=view&id=<?= (int)$transaction['id'] ?>"
                        >
                            👁
                        </a>

                        <?php if ($transaction['status'] === 'DRAFT'): ?>

                            <a
                                class="icon-btn"
                                title="Edit Draft"
                                href="stock_out.php?tab=transactions&mode=edit&id=<?= (int)$transaction['id'] ?>"
                            >
                                ✎
                            </a>

                            <form
                                method="post"
                                style="display:inline"
                                onsubmit="return confirm('Delete this draft transaction?')"
                            >
                                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                <input type="hidden" name="action" value="delete_manual">
                                <input type="hidden" name="transaction_id" value="<?= (int)$transaction['id'] ?>">

                                <button
                                    class="icon-btn"
                                    title="Delete Draft"
                                    type="submit"
                                >
                                    🗑
                                </button>
                            </form>

                        <?php endif; ?>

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

<script>
function toggleProject(sourceId, projectWrapId) {

    const source = document.getElementById(sourceId);
    const wrap = document.getElementById(projectWrapId);

    if (!source || !wrap) {
        return;
    }

    const projectSelect = wrap.querySelector('select');

    if (source.value === 'PROJECT') {
        wrap.style.display = 'block';

        if (projectSelect) {
            projectSelect.required = true;
        }

    } else {
        wrap.style.display = 'none';

        if (projectSelect) {
            projectSelect.required = false;
            projectSelect.value = '';
        }
    }
}

function updateBalance(select) {

    const row = select.closest('tr');
    const option = select.options[select.selectedIndex];

    const balanceCell = row.querySelector('.balance-cell');

    if (balanceCell) {
        balanceCell.textContent = option
            ? (option.dataset.balance || '0')
            : '0';
    }
}

function removeManualLine(button) {

    const tbody = document.getElementById('manualLines');

    if (!tbody || tbody.children.length <= 1) {
        alert('At least one item row is required.');
        return;
    }

    button.closest('tr').remove();
}

function addManualLine() {

    const tbody = document.getElementById('manualLines');

    if (!tbody) {
        return;
    }

    const firstRow = tbody.querySelector('tr');

    if (!firstRow) {
        return;
    }

    const newRow = firstRow.cloneNode(true);

    newRow.querySelectorAll('input').forEach(input => {
        input.value = '';
    });

    newRow.querySelectorAll('select').forEach(select => {
        select.selectedIndex = 0;
    });

    const balanceCell = newRow.querySelector('.balance-cell');

    if (balanceCell) {
        balanceCell.textContent = '0';
    }

    tbody.appendChild(newRow);
}

document.addEventListener('DOMContentLoaded', function() {

    toggleProject(
        'manual_source_type',
        'manual_project_wrap'
    );

    toggleProject(
        'request_source_type',
        'request_project_wrap'
    );

    document.querySelectorAll('.item-select').forEach(updateBalance);

    /*
     * Client-side warning for manual Stock Out.
     * The server also checks the combined quantities,
     * so this is only an additional user-friendly check.
     */

    const manualForm = document.getElementById('manualForm');

    if (manualForm) {

        manualForm.addEventListener('submit', function(event) {

            const submitter = event.submitter;

            if (!submitter || submitter.value !== 'POSTED') {
                return;
            }

            const rows = document.querySelectorAll('#manualLines tr');

            const totals = {};

            for (const row of rows) {

                const item = row.querySelector('[name="item_id[]"]');
                const quantity = row.querySelector('[name="quantity[]"]');

                if (!item || !quantity || !item.value) {
                    continue;
                }

                const itemId = item.value;
                const qty = parseFloat(quantity.value || '0');

                if (!Number.isFinite(qty) || qty <= 0) {
                    event.preventDefault();
                    alert('Enter a valid quantity greater than zero.');
                    return;
                }

                if (!totals[itemId]) {
                    totals[itemId] = {
                        quantity: 0,
                        balance: parseFloat(
                            item.options[item.selectedIndex].dataset.balance || '0'
                        )
                    };
                }

                totals[itemId].quantity += qty;
            }

            for (const itemId in totals) {

                if (totals[itemId].quantity > totals[itemId].balance) {

                    event.preventDefault();

                    alert(
                        'The total issued quantity for a selected item ' +
                        'cannot exceed its available stock balance.'
                    );

                    return;
                }
            }
        });
    }

});
</script>

</body>
</html>
