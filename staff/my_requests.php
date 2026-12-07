
<?php
session_start();

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/permissions.php';

omp_require_roles(['STAFF']);

date_default_timezone_set('Africa/Dar_es_Salaam');

function h($value)
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

/*
|--------------------------------------------------------------------------
| Verify Logged-in Staff
|--------------------------------------------------------------------------
*/
$staff_id = (int)($_SESSION['staff_id'] ?? 0);

if ($staff_id <= 0) {
    session_unset();
    session_destroy();
    header('Location: ../auth/login.php');
    exit;
}

/*
|--------------------------------------------------------------------------
| Search
|--------------------------------------------------------------------------
*/
$search = trim($_GET['search'] ?? '');

try {

    $staffStmt = $pdo->prepare("
        SELECT
            id,
            staff_no,
            full_name,
            department,
            position,
            phone,
            email
        FROM staff
        WHERE id = :staff_id
          AND is_active = 1
        LIMIT 1
    ");

    $staffStmt->execute([
        ':staff_id' => $staff_id
    ]);

    $staff = $staffStmt->fetch(PDO::FETCH_ASSOC);

    if (!$staff) {
        session_unset();
        session_destroy();
        header('Location: ../auth/login.php');
        exit;
    }

    /*
    |--------------------------------------------------------------------------
    | View One Request Belonging to This Staff
    |--------------------------------------------------------------------------
    */
    $view_id = isset($_GET['view']) ? (int)$_GET['view'] : 0;

    $selectedRequest = null;
    $requestLines = [];

    if ($view_id > 0) {

        $viewStmt = $pdo->prepare("
            SELECT
                id,
                request_no,
                request_date,
                purpose,
                status,
                reviewed_at,
                review_notes,
                created_at
            FROM stock_requests
            WHERE id = :request_id
              AND staff_id = :staff_id
            LIMIT 1
        ");

        $viewStmt->execute([
            ':request_id' => $view_id,
            ':staff_id' => $staff_id
        ]);

        $selectedRequest = $viewStmt->fetch(PDO::FETCH_ASSOC);

        if ($selectedRequest) {

            $lineStmt = $pdo->prepare("
                SELECT
                    srl.id,
                    srl.requested_quantity,
                    srl.approved_quantity,
                    srl.issued_quantity,
                    srl.notes,
                    i.item_code,
                    i.item_name,
                    u.abbreviation
                FROM stock_request_lines srl
                INNER JOIN items i
                    ON i.id = srl.item_id
                LEFT JOIN units u
                    ON u.id = i.unit_id
                WHERE srl.request_id = :request_id
                ORDER BY srl.id ASC
            ");

            $lineStmt->execute([
                ':request_id' => $view_id
            ]);

            $requestLines = $lineStmt->fetchAll(PDO::FETCH_ASSOC);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Load All Requests Belonging to This Staff
    | Search by Request No, Item, Purpose, Status and Date
    |--------------------------------------------------------------------------
    */
    $requestsSql = "
        SELECT
            sr.id,
            sr.request_no,
            sr.request_date,
            sr.purpose,
            sr.status,
            sr.reviewed_at,
            COUNT(srl.id) AS total_items,
            GROUP_CONCAT(
                DISTINCT i.item_name
                ORDER BY i.item_name
                SEPARATOR ', '
            ) AS item_names
        FROM stock_requests sr
        LEFT JOIN stock_request_lines srl
            ON srl.request_id = sr.id
        LEFT JOIN items i
            ON i.id = srl.item_id
        WHERE sr.staff_id = :staff_id
    ";

    if ($search !== '') {
        $requestsSql .= "
            AND (
                sr.request_no LIKE :search_request
                OR sr.purpose LIKE :search_purpose
                OR sr.status LIKE :search_status
                OR CAST(sr.request_date AS CHAR) LIKE :search_date
                OR i.item_code LIKE :search_code
                OR i.item_name LIKE :search_item
            )
        ";
    }

    $requestsSql .= "
        GROUP BY
            sr.id,
            sr.request_no,
            sr.request_date,
            sr.purpose,
            sr.status,
            sr.reviewed_at
        ORDER BY sr.id DESC
    ";

    $requestsStmt = $pdo->prepare($requestsSql);

    $requestParams = [
        ':staff_id' => $staff_id
    ];

    if ($search !== '') {
        $searchValue = '%' . $search . '%';

        $requestParams[':search_request'] = $searchValue;
        $requestParams[':search_purpose'] = $searchValue;
        $requestParams[':search_status'] = $searchValue;
        $requestParams[':search_date'] = $searchValue;
        $requestParams[':search_code'] = $searchValue;
        $requestParams[':search_item'] = $searchValue;
    }

    $requestsStmt->execute($requestParams);

    $requests = $requestsStmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {

    error_log('OMP My Requests Error: ' . $e->getMessage());

    die('Unable to load your requests. Please contact the system administrator.');
}

/*
|--------------------------------------------------------------------------
| Status Display
|--------------------------------------------------------------------------
*/
function statusClass($status)
{
    switch (strtoupper((string)$status)) {

        case 'PENDING':
            return 'pending';

        case 'APPROVED':
            return 'approved';

        case 'REJECTED':
            return 'rejected';

        case 'ISSUED':
            return 'issued';

        default:
            return 'unknown';
    }
}

function displayDate($date, $format = 'd M Y')
{
    if (empty($date)) {
        return '-';
    }

    $timestamp = strtotime($date);

    return $timestamp ? date($format, $timestamp) : '-';
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>My Requests | OMP</title>

<style>

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    font-family: Arial, Helvetica, sans-serif;
    background: #f4f7fb;
    color: #243447;
}

/* HEADER */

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
    font-size: 14px;
}

.header a:hover {
    text-decoration: underline;
}

/* MAIN CONTAINER */

.container {
    max-width: 1250px;
    margin: 25px auto;
    padding: 0 18px;
}

/* TOP BAR */

.top-bar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 22px;
    gap: 12px;
    flex-wrap: wrap;
}

.top-bar a {
    text-decoration: none;
    color: #1765a5;
    font-weight: bold;
    font-size: 14px;
}

/* PAGE HEADING */

.page-heading {
    margin-bottom: 24px;
}

.page-heading h1 {
    color: #17365d;
    font-size: 25px;
    margin: 0 0 8px;
}

.page-heading p {
    color: #718096;
    font-size: 14px;
    margin: 0;
}

/* CARDS */

.card {
    background: white;
    border-radius: 9px;
    padding: 24px;
    box-shadow: 0 2px 9px rgba(0,0,0,.06);
    margin-bottom: 22px;
}

.card-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    margin-bottom: 22px;
    flex-wrap: wrap;
}

.card-header h3 {
    color: #17365d;
    font-size: 17px;
    margin: 0;
}

/* STAFF INFORMATION */

.staff-card {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 15px;
}

.staff-detail {
    background: #f7f9fc;
    padding: 16px;
    border-radius: 7px;
    border: 1px solid #edf1f5;
}

.staff-detail span {
    display: block;
    font-size: 12px;
    color: #718096;
    margin-bottom: 7px;
}

.staff-detail strong {
    font-size: 14px;
    color: #17365d;
    overflow-wrap: anywhere;
}

/* DETAIL GRID */

.detail-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 15px;
    margin-bottom: 20px;
}

.detail-box {
    background: #f7f9fc;
    padding: 16px;
    border-radius: 7px;
    border: 1px solid #edf1f5;
}

.detail-box span {
    display: block;
    font-size: 12px;
    color: #718096;
    margin-bottom: 7px;
}

.detail-box strong {
    font-size: 14px;
    color: #17365d;
    overflow-wrap: anywhere;
}

/* PURPOSE */

.purpose-box {
    background: #f7f9fc;
    padding: 16px;
    border-radius: 7px;
    border: 1px solid #edf1f5;
    margin-bottom: 22px;
}

.purpose-box strong {
    display: block;
    color: #17365d;
    font-size: 13px;
    margin-bottom: 8px;
}

.purpose-box p {
    color: #526174;
    font-size: 14px;
    line-height: 1.6;
    white-space: pre-wrap;
    margin: 0;
}

/* REVIEW NOTES */

.review-box {
    background: #fff9e9;
    border: 1px solid #f3e2b5;
    padding: 15px;
    border-radius: 7px;
    margin-top: 20px;
}

.review-box strong {
    display: block;
    margin-bottom: 8px;
    color: #795600;
}

.review-box p {
    font-size: 14px;
    line-height: 1.5;
    color: #654b13;
    white-space: pre-wrap;
    margin: 0;
}

/* SEARCH BAR */

.search-form {
    display: flex;
    align-items: center;
    gap: 10px;
    width: 100%;
    margin-bottom: 22px;
    flex-wrap: wrap;
}

.search-input {
    flex: 1;
    min-width: 220px;
    height: 43px;
    padding: 0 14px;
    border: 1px solid #d7e0ea;
    border-radius: 6px;
    outline: none;
    font-size: 14px;
    color: #243447;
    background: #fff;
}

.search-input:focus {
    border-color: #1765a5;
    box-shadow: 0 0 0 3px rgba(23,101,165,.10);
}

.search-button {
    height: 43px;
    padding: 0 20px;
    border: none;
    border-radius: 6px;
    background: #17365d;
    color: white;
    font-size: 13px;
    font-weight: bold;
    cursor: pointer;
}

.search-button:hover {
    background: #254b78;
}

.clear-search {
    height: 43px;
    padding: 0 16px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    background: #e8edf4;
    color: #17365d;
    text-decoration: none;
    border-radius: 6px;
    font-size: 13px;
    font-weight: bold;
}

.clear-search:hover {
    background: #dce5ef;
}

.search-result {
    color: #718096;
    font-size: 13px;
    margin: -8px 0 18px;
}

/* TABLE */

.table-wrap {
    width: 100%;
    overflow-x: auto;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 850px;
}

th {
    background: #f1f4f8;
    color: #17365d;
    text-align: left;
    font-size: 12px;
    padding: 13px 10px;
    white-space: nowrap;
}

td {
    padding: 12px 10px;
    border-bottom: 1px solid #edf0f4;
    font-size: 13px;
    vertical-align: middle;
}

.request-no {
    color: #17365d;
    font-weight: bold;
}

/* STATUS */

.status {
    display: inline-block;
    padding: 6px 11px;
    border-radius: 20px;
    font-size: 11px;
    font-weight: bold;
    white-space: nowrap;
}

.pending {
    background: #fff4d6;
    color: #946200;
}

.approved {
    background: #e5f5eb;
    color: #187443;
}

.rejected {
    background: #fde8e8;
    color: #b42318;
}

.issued {
    background: #e5efff;
    color: #2457a6;
}

.unknown {
    background: #edf0f4;
    color: #526174;
}

/* BUTTONS */

.btn {
    border: none;
    border-radius: 6px;
    padding: 11px 16px;
    cursor: pointer;
    font-size: 13px;
    font-weight: bold;
    text-decoration: none;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 7px;
}

.btn-primary {
    background: #17365d;
    color: white;
}

.btn-primary:hover {
    background: #254b78;
}

.btn-secondary {
    background: #e8edf4;
    color: #17365d;
}

.btn-secondary:hover {
    background: #dce5ef;
}

.btn-view {
    background: #e8f0fa;
    color: #17365d;
    padding: 9px 12px;
}

.btn-view:hover {
    background: #d8e7f8;
}

/* EMPTY STATE */

.empty {
    text-align: center;
    padding: 40px 15px;
    color: #718096;
    font-size: 14px;
}

.empty strong {
    display: block;
    color: #17365d;
    font-size: 16px;
    margin-bottom: 10px;
}

/* RESPONSIVE */

@media (max-width: 800px) {

    .container {
        padding: 0 18px;
    }

    .staff-card {
        grid-template-columns: 1fr 1fr;
    }
}

@media (max-width: 600px) {

    .header {
        padding: 15px;
        gap: 12px;
        flex-wrap: wrap;
    }

    .header h2 {
        font-size: 18px;
    }

    .header a {
        margin-left: 10px;
    }

    .container {
        padding: 0 12px;
        margin-top: 18px;
    }

    .staff-card,
    .detail-grid {
        grid-template-columns: 1fr;
    }

    .card {
        padding: 17px;
    }

    .page-heading h1 {
        font-size: 22px;
    }

    .search-input {
        min-width: 100%;
    }

    .search-button,
    .clear-search {
        flex: 1;
    }
}

</style>

</head>

<body>

<!-- HEADER -->

<div class="header">

    <h2>OMP | My Requests</h2>

    <div>
        <a href="dashboard.php">Dashboard</a>
        <a href="../auth/logout.php">Logout</a>
    </div>

</div>


<div class="container">

    <!-- TOP BAR -->

    <div class="top-bar">

        <?php if ($selectedRequest): ?>

            <a href="my_requests.php">
                &larr; Back to My Requests
            </a>

        <?php else: ?>

            <a href="staff_dashboard.php">
                &larr; Back to Dashboard
            </a>

        <?php endif; ?>

    </div>


    <?php if ($selectedRequest): ?>

        <!-- REQUEST DETAILS HEADING -->

        <div class="page-heading">

            <h1>Request Details</h1>

            <p>
                View the details and review status of your request.
            </p>

        </div>


        <!-- REQUEST INFORMATION -->

        <section class="card">

            <div class="card-header">

                <h3>
                    <?= h($selectedRequest['request_no']) ?>
                </h3>

                <span class="status <?= h(statusClass($selectedRequest['status'])) ?>">
                    <?= h($selectedRequest['status']) ?>
                </span>

            </div>


            <!-- STAFF INFORMATION -->

            <div class="card-header">
                <h3>Staff Information</h3>
            </div>

            <div class="staff-card">

                <div class="staff-detail">

                    <span>Full Name</span>

                    <strong>
                        <?= h($staff['full_name']) ?>
                    </strong>

                </div>

                <div class="staff-detail">

                    <span>Department</span>

                    <strong>
                        <?= h($staff['department'] ?: '-') ?>
                    </strong>

                </div>

                <div class="staff-detail">

                    <span>Staff ID</span>

                    <strong>
                        <?= h($staff['id']) ?>
                    </strong>

                </div>

            </div>

        </section>


        <!-- REQUEST DETAILS -->

        <section class="card">

            <div class="card-header">
                <h3>Request Information</h3>
            </div>

            <div class="detail-grid">

                <div class="detail-box">

                    <span>Request Number</span>

                    <strong>
                        <?= h($selectedRequest['request_no']) ?>
                    </strong>

                </div>

                <div class="detail-box">

                    <span>Request Date</span>

                    <strong>
                        <?= h(displayDate($selectedRequest['request_date'])) ?>
                    </strong>

                </div>

                <div class="detail-box">

                    <span>Current Status</span>

                    <strong>
                        <?= h($selectedRequest['status']) ?>
                    </strong>

                </div>

                <div class="detail-box">

                    <span>Reviewed Date</span>

                    <strong>
                        <?= h(displayDate($selectedRequest['reviewed_at'], 'd M Y H:i')) ?>
                    </strong>

                </div>

            </div>


            <div class="purpose-box">

                <strong>Purpose of Request</strong>

                <p><?= h($selectedRequest['purpose']) ?></p>

            </div>

        </section>


        <!-- REQUESTED ITEMS -->

        <section class="card">

            <div class="card-header">

                <h3>Requested Items</h3>

            </div>


            <div class="table-wrap">

                <table>

                    <thead>

                        <tr>
                            <th>#</th>
                            <th>Item Code</th>
                            <th>Item Name</th>
                            <th>Requested Qty</th>
                            <th>Approved Qty</th>
                            <th>Issued Qty</th>
                            <th>Unit</th>
                            <th>Notes</th>
                        </tr>

                    </thead>

                    <tbody>

                        <?php if (count($requestLines) > 0): ?>

                            <?php foreach ($requestLines as $index => $line): ?>

                                <tr>

                                    <td>
                                        <?= $index + 1 ?>
                                    </td>

                                    <td>
                                        <?= h($line['item_code']) ?>
                                    </td>

                                    <td>
                                        <?= h($line['item_name']) ?>
                                    </td>

                                    <td>
                                        <?= h($line['requested_quantity']) ?>
                                    </td>

                                    <td>
                                        <?= $line['approved_quantity'] !== null
                                            ? h($line['approved_quantity'])
                                            : '-' ?>
                                    </td>

                                    <td>
                                        <?= h($line['issued_quantity']) ?>
                                    </td>

                                    <td>
                                        <?= h($line['abbreviation'] ?: '-') ?>
                                    </td>

                                    <td>
                                        <?= h($line['notes'] ?: '-') ?>
                                    </td>

                                </tr>

                            <?php endforeach; ?>

                        <?php else: ?>

                            <tr>
                                <td colspan="8" class="empty">
                                    No request items found.
                                </td>
                            </tr>

                        <?php endif; ?>

                    </tbody>

                </table>

            </div>


            <?php if (!empty($selectedRequest['review_notes'])): ?>

                <div class="review-box">

                    <strong>Review Notes</strong>

                    <p>
                        <?= h($selectedRequest['review_notes']) ?>
                    </p>

                </div>

            <?php endif; ?>

        </section>


    <?php else: ?>


        <!-- MY REQUESTS HEADING -->

        <div class="page-heading">

            <h1>My Requests</h1>

            <p>
                View and track all your submitted item requests.
            </p>

        </div>


        <!-- STAFF INFORMATION -->

        <section class="card">

            <div class="card-header">

                <h3>Staff Information</h3>

            </div>

            <div class="staff-card">

                <div class="staff-detail">

                    <span>Full Name</span>

                    <strong>
                        <?= h($staff['full_name']) ?>
                    </strong>

                </div>

                <div class="staff-detail">

                    <span>Department</span>

                    <strong>
                        <?= h($staff['department'] ?: '-') ?>
                    </strong>

                </div>

                <div class="staff-detail">

                    <span>Staff ID</span>

                    <strong>
                        <?= h($staff['id']) ?>
                    </strong>

                </div>

            </div>

        </section>


        <!-- REQUEST HISTORY -->

        <section class="card">

            <div class="card-header">

                <h3>Request History</h3>

                <a href="request_items.php" class="btn btn-primary">
                    + New Request
                </a>

            </div>


            <!-- SEARCH BAR -->

            <form method="GET" action="my_requests.php" class="search-form">

                <input
                    type="text"
                    name="search"
                    class="search-input"
                    placeholder="Search request number, item, purpose, status or date..."
                    value="<?= h($search) ?>"
                >

                <button type="submit" class="search-button">
                    &#128269; Search
                </button>

                <?php if ($search !== ''): ?>

                    <a href="my_requests.php" class="clear-search">
                        Clear
                    </a>

                <?php endif; ?>

            </form>


            <?php if ($search !== ''): ?>

                <div class="search-result">
                    Search results for:
                    <strong><?= h($search) ?></strong>
                    — <?= count($requests) ?> request(s) found.
                </div>

            <?php endif; ?>


            <div class="table-wrap">

                <table>

                    <thead>

                        <tr>
                            <th>#</th>
                            <th>Request No</th>
                            <th>Request Date</th>
                            <th>Items</th>
                            <th>Purpose</th>
                            <th>Status</th>
                            <th>Reviewed Date</th>
                            <th>Action</th>
                        </tr>

                    </thead>


                    <tbody>

                        <?php if (count($requests) > 0): ?>

                            <?php foreach ($requests as $index => $request): ?>

                                <tr>

                                    <td>
                                        <?= $index + 1 ?>
                                    </td>

                                    <td class="request-no">
                                        <?= h($request['request_no']) ?>
                                    </td>

                                    <td>
                                        <?= h(displayDate($request['request_date'])) ?>
                                    </td>

                                    <td>
                                        <?= (int)$request['total_items'] ?> item(s)
                                    </td>

                                    <td>
                                        <?= h(mb_strimwidth(
                                            $request['purpose'],
                                            0,
                                            45,
                                            '...'
                                        )) ?>
                                    </td>

                                    <td>

                                        <span class="status <?= h(statusClass($request['status'])) ?>">
                                            <?= h($request['status']) ?>
                                        </span>

                                    </td>

                                    <td>
                                        <?= h(displayDate($request['reviewed_at'])) ?>
                                    </td>

                                    <td>

                                        <a
                                            href="my_requests.php?view=<?= (int)$request['id'] ?>"
                                            class="btn btn-view"
                                            title="View request details"
                                            aria-label="View request details"
                                        >
                                            &#128065;
                                        </a>

                                    </td>

                                </tr>

                            <?php endforeach; ?>

                        <?php else: ?>

                            <tr>

                                <td colspan="8">

                                    <div class="empty">

                                        <strong>
                                            <?= $search !== '' ? 'No Matching Requests' : 'No Requests Found' ?>
                                        </strong>

                                        <?php if ($search !== ''): ?>

                                            No requests matched your search. Try another keyword.

                                        <?php else: ?>

                                            You have not submitted any item requests yet.

                                            <br><br>

                                            <a href="request_items.php" class="btn btn-primary">
                                                + Create Your First Request
                                            </a>

                                        <?php endif; ?>

                                    </div>

                                </td>

                            </tr>

                        <?php endif; ?>

                    </tbody>

                </table>

            </div>

        </section>

    <?php endif; ?>

</div>

</body>
</html>
