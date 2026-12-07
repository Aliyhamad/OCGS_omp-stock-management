
<?php
session_start();

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/permissions.php';

omp_require_roles(['ADMIN', 'STOREKEEPER']);

date_default_timezone_set('Africa/Dar_es_Salaam');

function h($value)
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function statusClass($status)
{
    switch (strtoupper($status)) {
        case 'PENDING': return 'pending';
        case 'APPROVED': return 'approved';
        case 'REJECTED': return 'rejected';
        case 'ISSUED': return 'issued';
        default: return 'unknown';
    }
}

$user_id = (int)($_SESSION['user_id'] ?? 0);
$role = strtoupper(trim($_SESSION['role_name'] ?? $_SESSION['role'] ?? ''));

if ($user_id <= 0) {
    header('Location: ../auth/login.php');
    exit;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$csrf_token = $_SESSION['csrf_token'];

$error = '';
$success = '';

/*
|--------------------------------------------------------------------------
| Handle request review
|--------------------------------------------------------------------------
*/
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $posted_token = $_POST['csrf_token'] ?? '';

    if (!hash_equals($csrf_token, $posted_token)) {
        $error = 'Invalid form session. Please refresh the page.';
    } else {

        $request_id = (int)($_POST['request_id'] ?? 0);
        $action = strtoupper(trim($_POST['action'] ?? ''));
        $review_notes = trim($_POST['review_notes'] ?? '');

        if ($request_id <= 0) {
            $error = 'Invalid request selected.';
        } elseif (!in_array($action, ['APPROVE', 'REJECT'], true)) {
            $error = 'Invalid review action.';
        } elseif ($action === 'REJECT' && $review_notes === '') {
            $error = 'Please enter the reason for rejecting this request.';
        } elseif (mb_strlen($review_notes) > 5000) {
            $error = 'Review notes are too long.';
        } else {
            try {
                $pdo->beginTransaction();

                // Lock request to prevent two users reviewing it simultaneously.
                $lockStmt = $pdo->prepare("
                    SELECT id, status
                    FROM stock_requests
                    WHERE id = :request_id
                    FOR UPDATE
                ");

                $lockStmt->execute(['request_id' => $request_id]);
                $request = $lockStmt->fetch(PDO::FETCH_ASSOC);

                if (!$request) {
                    throw new Exception('The selected request was not found.');
                }

                if ($request['status'] !== 'PENDING') {
                    throw new Exception('This request has already been reviewed.');
                }

                $new_status = ($action === 'APPROVE') ? 'APPROVED' : 'REJECTED';

                $updateStmt = $pdo->prepare("
                    UPDATE stock_requests
                    SET
                        status = :status,
                        reviewed_by = :reviewed_by,
                        reviewed_at = NOW(),
                        review_notes = :review_notes
                    WHERE id = :request_id
                      AND status = 'PENDING'
                ");

                $updateStmt->execute([
                    'status' => $new_status,
                    'reviewed_by' => $user_id,
                    'review_notes' => ($review_notes !== '') ? $review_notes : null,
                    'request_id' => $request_id
                ]);

                if ($updateStmt->rowCount() !== 1) {
                    throw new Exception('Unable to update this request. Please refresh and try again.');
                }

                $pdo->commit();

                header('Location: request_review.php?success=' . strtolower($new_status));
                exit;

            } catch (Exception $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                error_log($e->getMessage());
                $error = $e->getMessage();
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                error_log($e->getMessage());
                $error = 'A database error occurred. Please try again.';
            }
        }
    }
}

/*
|--------------------------------------------------------------------------
| Success messages
|--------------------------------------------------------------------------
*/
if (isset($_GET['success'])) {
    if ($_GET['success'] === 'approved') {
        $success = 'Request approved successfully.';
    } elseif ($_GET['success'] === 'rejected') {
        $success = 'Request rejected successfully.';
    }
}

/*
|--------------------------------------------------------------------------
| Filters
|--------------------------------------------------------------------------
*/
$filter_status = strtoupper(trim($_GET['status'] ?? 'ALL'));

$allowed_statuses = ['ALL', 'PENDING', 'APPROVED', 'REJECTED', 'ISSUED'];

if (!in_array($filter_status, $allowed_statuses, true)) {
    $filter_status = 'ALL';
}

/*
|--------------------------------------------------------------------------
| View request details
|--------------------------------------------------------------------------
*/
$view_id = isset($_GET['view']) ? (int)$_GET['view'] : 0;
$selectedRequest = null;
$requestLines = [];

try {

    if ($view_id > 0) {

        $viewStmt = $pdo->prepare("
            SELECT
                sr.id,
                sr.request_no,
                sr.staff_id,
                sr.request_date,
                sr.purpose,
                sr.status,
                sr.reviewed_by,
                sr.reviewed_at,
                sr.review_notes,
                s.full_name,
                s.staff_no,
                s.department,
                s.position
            FROM stock_requests sr
            INNER JOIN staff s ON s.id = sr.staff_id
            WHERE sr.id = :request_id
            LIMIT 1
        ");

        $viewStmt->execute(['request_id' => $view_id]);
        $selectedRequest = $viewStmt->fetch(PDO::FETCH_ASSOC);

        if ($selectedRequest) {
            $lineStmt = $pdo->prepare("
                SELECT
                    srl.id,
                    srl.requested_quantity,
                    srl.notes,
                    i.item_code,
                    i.item_name,
                    u.abbreviation
                FROM stock_request_lines srl
                INNER JOIN items i ON i.id = srl.item_id
                LEFT JOIN units u ON u.id = i.unit_id
                WHERE srl.request_id = :request_id
                ORDER BY srl.id ASC
            ");

            $lineStmt->execute(['request_id' => $view_id]);
            $requestLines = $lineStmt->fetchAll(PDO::FETCH_ASSOC);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Load requests
    |--------------------------------------------------------------------------
    */
    $sql = "
        SELECT
            sr.id,
            sr.request_no,
            sr.request_date,
            sr.purpose,
            sr.status,
            sr.reviewed_at,
            s.full_name,
            s.department,
            COUNT(srl.id) AS total_items,
            GROUP_CONCAT(
                DISTINCT i.item_name
                ORDER BY i.item_name
                SEPARATOR ', '
            ) AS item_names
        FROM stock_requests sr
        INNER JOIN staff s ON s.id = sr.staff_id
        LEFT JOIN stock_request_lines srl ON srl.request_id = sr.id
        LEFT JOIN items i ON i.id = srl.item_id
    ";

    $params = [];

    if ($filter_status !== 'ALL') {
        $sql .= " WHERE sr.status = :status ";
        $params['status'] = $filter_status;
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
            s.department
        ORDER BY
            CASE WHEN sr.status = 'PENDING' THEN 0 ELSE 1 END,
            sr.id DESC
    ";

    $requestsStmt = $pdo->prepare($sql);
    $requestsStmt->execute($params);
    $requests = $requestsStmt->fetchAll(PDO::FETCH_ASSOC);

    // Dashboard counts
    $countStmt = $pdo->query("
        SELECT
            COUNT(*) AS total_requests,
            SUM(status = 'PENDING') AS pending_requests,
            SUM(status = 'APPROVED') AS approved_requests,
            SUM(status = 'REJECTED') AS rejected_requests,
            SUM(status = 'ISSUED') AS issued_requests
        FROM stock_requests
    ");

    $counts = $countStmt->fetch(PDO::FETCH_ASSOC);

} catch (PDOException $e) {
    error_log($e->getMessage());
    die('Unable to load request review page. Please contact the system administrator.');
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Request Review | OMP</title>

<style>
* {
    box-sizing: border-box;
    margin: 0;
    padding: 0;
}

body {
    font-family: Arial, Helvetica, sans-serif;
    background: #f4f6f9;
    color: #263238;
}

.sidebar {
    width: 250px;
    height: 100vh;
    position: fixed;
    top: 0;
    left: 0;
    background: #17365d;
    color: white;
    padding: 22px 15px;
}

.logo {
    font-size: 25px;
    font-weight: bold;
    text-align: center;
    padding: 10px 0 30px;
    border-bottom: 1px solid rgba(255,255,255,.15);
}

.menu-title {
    font-size: 11px;
    color: #b9c9dc;
    margin: 25px 12px 10px;
    text-transform: uppercase;
    letter-spacing: 1px;
}

.menu a {
    display: block;
    color: #eaf0f7;
    text-decoration: none;
    padding: 13px 14px;
    border-radius: 7px;
    margin-bottom: 5px;
    font-size: 14px;
}

.menu a:hover,
.menu a.active {
    background: #294d78;
}

.menu-icon {
    display: inline-block;
    width: 25px;
    font-size: 17px;
}

.main {
    margin-left: 250px;
    min-height: 100vh;
}

.topbar {
    height: 75px;
    background: white;
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 0 30px;
    box-shadow: 0 2px 8px rgba(0,0,0,.04);
}

.topbar h2 {
    color: #17365d;
    font-size: 20px;
}

.user-info {
    text-align: right;
    font-size: 13px;
}

.user-info strong {
    display: block;
    margin-bottom: 4px;
}

.user-info span {
    color: #718096;
}

.content {
    padding: 30px;
    max-width: 1400px;
    margin: auto;
}

.welcome {
    margin-bottom: 25px;
}

.welcome h1 {
    color: #17365d;
    font-size: 25px;
    margin-bottom: 8px;
}

.welcome p {
    color: #718096;
    font-size: 14px;
}

.stats {
    display: grid;
    grid-template-columns: repeat(5, 1fr);
    gap: 15px;
    margin-bottom: 22px;
}

.stat-card {
    background: white;
    padding: 18px;
    border-radius: 9px;
    box-shadow: 0 3px 12px rgba(0,0,0,.04);
}

.stat-card span {
    display: block;
    color: #718096;
    font-size: 12px;
    margin-bottom: 9px;
}

.stat-card strong {
    color: #17365d;
    font-size: 25px;
}

.card {
    background: white;
    border-radius: 10px;
    padding: 24px;
    box-shadow: 0 3px 12px rgba(0,0,0,.04);
    margin-bottom: 22px;
}

.card-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    margin-bottom: 20px;
}

.card-header h3 {
    color: #17365d;
    font-size: 18px;
}

.table-wrap {
    width: 100%;
    overflow-x: auto;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 950px;
}

th {
    background: #f2f5f9;
    color: #526174;
    text-align: left;
    font-size: 12px;
    padding: 14px 12px;
}

td {
    padding: 14px 12px;
    border-bottom: 1px solid #edf0f4;
    font-size: 13px;
    vertical-align: middle;
}

.request-no {
    color: #17365d;
    font-weight: bold;
}

.status {
    display: inline-block;
    padding: 6px 11px;
    border-radius: 20px;
    font-size: 11px;
    font-weight: bold;
}

.pending { background: #fff4d6; color: #946200; }
.approved { background: #e5f5eb; color: #187443; }
.rejected { background: #fde8e8; color: #b42318; }
.issued { background: #e5efff; color: #2457a6; }
.unknown { background: #edf0f4; color: #526174; }

.btn {
    border: none;
    border-radius: 6px;
    padding: 10px 14px;
    cursor: pointer;
    font-size: 13px;
    font-weight: bold;
    text-decoration: none;
    display: inline-block;
}

.btn-primary {
    background: #17365d;
    color: white;
}

.btn-secondary {
    background: #e8edf4;
    color: #17365d;
}

.btn-view {
    background: #e8f0fa;
    color: #17365d;
    padding: 8px 11px;
}

.btn-approve {
    background: #e5f5eb;
    color: #187443;
}

.btn-reject {
    background: #fde8e8;
    color: #b42318;
}

.filter {
    display: flex;
    align-items: center;
    gap: 10px;
}

.filter select {
    padding: 10px;
    border: 1px solid #d7dee8;
    border-radius: 6px;
}

.alert {
    padding: 14px 16px;
    border-radius: 7px;
    margin-bottom: 20px;
    font-size: 14px;
}

.alert-success {
    background: #e8f7ee;
    color: #176b3b;
    border: 1px solid #bce7cb;
}

.alert-error {
    background: #fdecec;
    color: #a32121;
    border: 1px solid #f5c6c6;
}

.detail-grid {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 15px;
    margin-bottom: 20px;
}

.detail-box {
    background: #f7f9fc;
    padding: 15px;
    border-radius: 7px;
}

.detail-box span {
    display: block;
    color: #718096;
    font-size: 12px;
    margin-bottom: 7px;
}

.detail-box strong {
    color: #17365d;
    font-size: 14px;
}

.purpose-box,
.review-box {
    padding: 16px;
    border-radius: 7px;
    margin-bottom: 20px;
}

.purpose-box {
    background: #f7f9fc;
}

.review-box {
    background: #fff9e9;
    border: 1px solid #f3e2b5;
}

.purpose-box strong,
.review-box strong {
    display: block;
    margin-bottom: 8px;
    color: #17365d;
    font-size: 13px;
}

.purpose-box p,
.review-box p {
    color: #526174;
    font-size: 14px;
    line-height: 1.6;
    white-space: pre-wrap;
}

.review-form {
    border-top: 1px solid #edf0f4;
    padding-top: 20px;
    margin-top: 20px;
}

.review-form label {
    display: block;
    margin-bottom: 8px;
    font-size: 13px;
    font-weight: bold;
    color: #344054;
}

.review-form textarea {
    width: 100%;
    min-height: 90px;
    padding: 12px;
    border: 1px solid #d7dee8;
    border-radius: 6px;
    resize: vertical;
    margin-bottom: 15px;
    font-family: inherit;
    font-size: 14px;
}

.review-actions {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
}

.empty {
    text-align: center;
    padding: 35px;
    color: #718096;
}

@media (max-width: 1100px) {
    .stats {
        grid-template-columns: repeat(3, 1fr);
    }
}

@media (max-width: 800px) {
    .sidebar {
        width: 210px;
    }

    .main {
        margin-left: 210px;
    }

    .content {
        padding: 20px;
    }

    .detail-grid {
        grid-template-columns: 1fr 1fr;
    }
}

@media (max-width: 650px) {
    .sidebar {
        position: relative;
        width: 100%;
        height: auto;
    }

    .main {
        margin-left: 0;
    }

    .topbar {
        padding: 0 15px;
    }

    .content {
        padding: 15px;
    }

    .stats {
        grid-template-columns: 1fr 1fr;
    }

    .detail-grid {
        grid-template-columns: 1fr;
    }

    .card {
        padding: 17px;
    }
}
</style>
</head>

<body>

<aside class="sidebar">
    <div class="logo">OMP</div>

    <div class="menu">
        <div class="menu-title">Request Management</div>

        <a href="../<?= $role === 'ADMIN' ? 'admin' : 'storekeeper' ?>/dashboard.php">
            <span class="menu-icon">▦</span> Dashboard
        </a>

        <a href="request_review.php" class="active">
            <span class="menu-icon">▤</span> Request Review
        </a>

        <div class="menu-title">Account</div>

        <a href="../auth/logout.php">
            <span class="menu-icon">⇥</span> Logout
        </a>
    </div>
</aside>

<main class="main">

<header class="topbar">
    <h2>Request Review</h2>

    <div class="user-info">
        <strong><?= h($_SESSION['full_name'] ?? $_SESSION['email'] ?? 'User') ?></strong>
        <span><?= h($role) ?></span>
    </div>
</header>

<div class="content">

<?php if ($success !== ''): ?>
    <div class="alert alert-success"><?= h($success) ?></div>
<?php endif; ?>

<?php if ($error !== ''): ?>
    <div class="alert alert-error"><?= h($error) ?></div>
<?php endif; ?>

<?php if ($selectedRequest): ?>

    <div class="welcome">
        <h1>Request Details</h1>
        <p>Review the staff request and take the appropriate action.</p>
    </div>

    <div style="margin-bottom:18px;">
        <a href="request_review.php" class="btn btn-secondary">
            &larr; Back to Requests
        </a>
    </div>

    <div class="card">

        <div class="card-header">
            <h3><?= h($selectedRequest['request_no']) ?></h3>

            <span class="status <?= h(statusClass($selectedRequest['status'])) ?>">
                <?= h($selectedRequest['status']) ?>
            </span>
        </div>

        <div class="detail-grid">

            <div class="detail-box">
                <span>Staff Name</span>
                <strong><?= h($selectedRequest['full_name']) ?></strong>
            </div>

            <div class="detail-box">
                <span>Staff Number</span>
                <strong><?= h($selectedRequest['staff_no'] ?: '-') ?></strong>
            </div>

            <div class="detail-box">
                <span>Department</span>
                <strong><?= h($selectedRequest['department'] ?: '-') ?></strong>
            </div>

            <div class="detail-box">
                <span>Request Number</span>
                <strong><?= h($selectedRequest['request_no']) ?></strong>
            </div>

            <div class="detail-box">
                <span>Request Date</span>
                <strong><?= h(date('d M Y', strtotime($selectedRequest['request_date']))) ?></strong>
            </div>

            <div class="detail-box">
                <span>Status</span>
                <strong><?= h($selectedRequest['status']) ?></strong>
            </div>

        </div>

        <div class="purpose-box">
            <strong>Purpose of Request</strong>
            <p><?= h($selectedRequest['purpose']) ?></p>
        </div>

        <h3 style="color:#17365d; margin-bottom:15px; font-size:17px;">
            Requested Items
        </h3>

        <div class="table-wrap">
            <table style="min-width:650px;">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Item Code</th>
                        <th>Item Name</th>
                        <th>Requested Quantity</th>
                        <th>Unit</th>
                        <th>Notes</th>
                    </tr>
                </thead>

                <tbody>
                <?php if (count($requestLines) > 0): ?>
                    <?php foreach ($requestLines as $index => $line): ?>
                        <tr>
                            <td><?= $index + 1 ?></td>
                            <td><?= h($line['item_code']) ?></td>
                            <td><?= h($line['item_name']) ?></td>
                            <td><?= h($line['requested_quantity']) ?></td>
                            <td><?= h($line['abbreviation'] ?: '-') ?></td>
                            <td><?= h($line['notes'] ?: '-') ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="6" class="empty">No items found.</td>
                    </tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>

        <?php if ($selectedRequest['reviewed_at']): ?>
            <div class="detail-box" style="margin-top:20px;">
                <span>Reviewed Date</span>
                <strong><?= h(date('d M Y H:i', strtotime($selectedRequest['reviewed_at']))) ?></strong>
            </div>
        <?php endif; ?>

        <?php if ($selectedRequest['review_notes']): ?>
            <div class="review-box" style="margin-top:20px;">
                <strong>Review Notes</strong>
                <p><?= h($selectedRequest['review_notes']) ?></p>
            </div>
        <?php endif; ?>

        <?php if ($selectedRequest['status'] === 'PENDING'): ?>

            <form method="POST" class="review-form">

                <input type="hidden" name="csrf_token" value="<?= h($csrf_token) ?>">
                <input type="hidden" name="request_id" value="<?= (int)$selectedRequest['id'] ?>">

                <label for="review_notes">Review Notes</label>

                <textarea
                    name="review_notes"
                    id="review_notes"
                    maxlength="5000"
                    placeholder="Enter comments. A reason is required when rejecting..."
                ></textarea>

                <div class="review-actions">

                    <button
                        type="submit"
                        name="action"
                        value="APPROVE"
                        class="btn btn-approve"
                        onclick="return confirm('Are you sure you want to approve this request?');"
                    >
                        ✓ Approve Request
                    </button>

                    <button
                        type="submit"
                        name="action"
                        value="REJECT"
                        class="btn btn-reject"
                        onclick="return confirm('Are you sure you want to reject this request?');"
                    >
                        ✕ Reject Request
                    </button>

                </div>
            </form>

        <?php else: ?>

            <div class="alert alert-success" style="margin-top:20px;">
                This request has already been reviewed. No further review action is available.
            </div>

        <?php endif; ?>

    </div>

<?php else: ?>

    <div class="welcome">
        <h1>Request Review</h1>
        <p>View, approve or reject item requests submitted by staff.</p>
    </div>

    <div class="stats">

        <div class="stat-card">
            <span>Total Requests</span>
            <strong><?= (int)($counts['total_requests'] ?? 0) ?></strong>
        </div>

        <div class="stat-card">
            <span>Pending</span>
            <strong><?= (int)($counts['pending_requests'] ?? 0) ?></strong>
        </div>

        <div class="stat-card">
            <span>Approved</span>
            <strong><?= (int)($counts['approved_requests'] ?? 0) ?></strong>
        </div>

        <div class="stat-card">
            <span>Rejected</span>
            <strong><?= (int)($counts['rejected_requests'] ?? 0) ?></strong>
        </div>

        <div class="stat-card">
            <span>Issued</span>
            <strong><?= (int)($counts['issued_requests'] ?? 0) ?></strong>
        </div>

    </div>

    <div class="card">

        <div class="card-header">
            <h3>Staff Requests</h3>

            <form method="GET" class="filter">
                <select name="status" onchange="this.form.submit()">
                    <option value="ALL" <?= $filter_status === 'ALL' ? 'selected' : '' ?>>
                        All Requests
                    </option>
                    <option value="PENDING" <?= $filter_status === 'PENDING' ? 'selected' : '' ?>>
                        Pending
                    </option>
                    <option value="APPROVED" <?= $filter_status === 'APPROVED' ? 'selected' : '' ?>>
                        Approved
                    </option>
                    <option value="REJECTED" <?= $filter_status === 'REJECTED' ? 'selected' : '' ?>>
                        Rejected
                    </option>
                    <option value="ISSUED" <?= $filter_status === 'ISSUED' ? 'selected' : '' ?>>
                        Issued
                    </option>
                </select>
            </form>
        </div>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Request No</th>
                        <th>Staff Name</th>
                        <th>Department</th>
                        <th>Date</th>
                        <th>Items</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (count($requests) > 0): ?>

                    <?php foreach ($requests as $index => $request): ?>
                        <tr>
                            <td><?= $index + 1 ?></td>

                            <td class="request-no">
                                <?= h($request['request_no']) ?>
                            </td>

                            <td><?= h($request['full_name']) ?></td>

                            <td><?= h($request['department'] ?: '-') ?></td>

                            <td>
                                <?= h(date('d M Y', strtotime($request['request_date']))) ?>
                            </td>

                            <td>
                                <?= (int)$request['total_items'] ?> item(s)
                            </td>

                            <td>
                                <span class="status <?= h(statusClass($request['status'])) ?>">
                                    <?= h($request['status']) ?>
                                </span>
                            </td>

                            <td>
                                <a
                                    href="request_review.php?view=<?= (int)$request['id'] ?>"
                                    class="btn btn-view"
                                    title="View and review request"
                                >
                                    &#128065;
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; ?>

                <?php else: ?>

                    <tr>
                        <td colspan="8" class="empty">
                            No requests found.
                        </td>
                    </tr>

                <?php endif; ?>

                </tbody>
            </table>
        </div>

    </div>

<?php endif; ?>

</div>
</main>

</body>
</html>
