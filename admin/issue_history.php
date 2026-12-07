
<?php
session_start();

require_once __DIR__ . '/../config/database.php';

date_default_timezone_set('Africa/Dar_es_Salaam');

// Check login
if (!isset($_SESSION['user_id'])) {
    header('Location: ../auth/login.php');
    exit;
}

// Get user role
$role = strtoupper(trim(
    $_SESSION['role_name'] ?? $_SESSION['role'] ?? ''
));

// Allow Admin, Storekeeper and Staff
if (!in_array($role, ['ADMIN', 'STOREKEEPER', 'STAFF'], true)) {
    http_response_code(403);
    exit('Access denied.');
}

// Staff must have linked staff ID
$staffId = (int)($_SESSION['staff_id'] ?? 0);

if ($role === 'STAFF' && $staffId <= 0) {
    http_response_code(403);
    exit('Staff account is not properly linked.');
}

function e($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

// Search
$search = trim($_GET['search'] ?? '');

$params = [];

// Only posted Stock Out / Issue transactions
$sql = "
    SELECT
        st.id AS transaction_id,
        st.transaction_no,
        st.transaction_date,
        st.source_type,
        st.reference_no,
        st.notes AS transaction_notes,

        stl.id AS line_id,
        stl.quantity,
        stl.quantity_damaged,
        stl.notes AS line_notes,

        i.item_code,
        i.item_name,

        u.abbreviation AS unit_name,

        s.id AS staff_id,
        s.full_name,
        s.department,

        p.project_code,
        p.project_name

    FROM stock_transactions st

    INNER JOIN stock_transaction_lines stl
        ON stl.transaction_id = st.id

    INNER JOIN items i
        ON i.id = stl.item_id

    LEFT JOIN units u
        ON u.id = i.unit_id

    LEFT JOIN staff s
        ON s.id = stl.issued_to_staff_id

    LEFT JOIN projects p
        ON p.id = st.project_id

    WHERE st.status = 'POSTED'
      AND st.movement = 'OUT'
      AND st.transaction_type = 'ISSUE'
";

// Staff sees only their own issued items
if ($role === 'STAFF') {
    $sql .= " AND stl.issued_to_staff_id = :staff_id";
    $params[':staff_id'] = $staffId;
}

// Search filters
if ($search !== '') {
    $sql .= "
        AND (
            st.transaction_no LIKE :search1
            OR i.item_code LIKE :search2
            OR i.item_name LIKE :search3
            OR s.full_name LIKE :search4
            OR s.department LIKE :search5
            OR p.project_name LIKE :search6
            OR p.project_code LIKE :search7
            OR st.source_type LIKE :search8
        )
    ";

    $keyword = '%' . $search . '%';

    for ($n = 1; $n <= 8; $n++) {
        $params[':search' . $n] = $keyword;
    }
}

$sql .= "
    ORDER BY st.transaction_date DESC, st.id DESC, stl.id DESC
";

try {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $history = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $ex) {
    error_log($ex->getMessage());
    exit('Unable to load issue history. Please check the database structure.');
}

// Dashboard link according to role
if ($role === 'ADMIN') {
    $dashboardUrl = '../admin/dashboard.php';
} elseif ($role === 'STOREKEEPER') {
    $dashboardUrl = '../storekeeper/dashboard.php';
} else {
    $dashboardUrl = '../staff/staff_dashboard.php';
}

// Logout link
$logoutUrl = '../auth/logout.php';
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Issue History | OMP</title>

<style>
* {
    box-sizing: border-box;
}

body {
    margin: 0;
    padding: 25px;
    background: #f4f6f9;
    font-family: Arial, sans-serif;
    color: #333;
}

.container {
    max-width: 1450px;
    margin: auto;
}

.topbar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
    margin-bottom: 20px;
}

.topbar a {
    text-decoration: none;
    padding: 9px 15px;
    border-radius: 5px;
    color: white;
    font-size: 13px;
}

.back {
    background: #17365d;
}

.logout {
    background: #dc3545;
}

.card {
    background: white;
    padding: 22px;
    border-radius: 8px;
    box-shadow: 0 2px 8px rgba(0,0,0,.06);
}

h2 {
    margin-top: 0;
    color: #17365d;
}

.subtitle {
    color: #777;
    font-size: 13px;
    margin-bottom: 20px;
}

.search-form {
    display: flex;
    gap: 8px;
    margin-bottom: 20px;
    flex-wrap: wrap;
}

.search-form input {
    flex: 1;
    min-width: 220px;
    padding: 11px;
    border: 1px solid #ccc;
    border-radius: 5px;
    font-size: 14px;
}

.search-form button {
    background: #17365d;
    color: white;
    border: none;
    padding: 10px 20px;
    border-radius: 5px;
    cursor: pointer;
}

.search-form a {
    background: #6c757d;
    color: white;
    padding: 10px 15px;
    border-radius: 5px;
    text-decoration: none;
    font-size: 13px;
}

.table-wrap {
    width: 100%;
    overflow-x: auto;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 1050px;
}

th, td {
    padding: 12px 10px;
    border-bottom: 1px solid #eee;
    text-align: left;
    font-size: 13px;
}

th {
    background: #17365d;
    color: white;
    white-space: nowrap;
}

tr:hover {
    background: #f8faff;
}

.badge {
    display: inline-block;
    background: #e5f3eb;
    color: #18743c;
    padding: 5px 9px;
    border-radius: 12px;
    font-size: 11px;
    font-weight: bold;
}

.empty {
    text-align: center;
    padding: 30px;
    color: #777;
}

.count {
    margin-bottom: 15px;
    color: #555;
    font-size: 13px;
}

@media(max-width: 600px) {
    body {
        padding: 12px;
    }

    .card {
        padding: 14px;
    }
}
</style>
</head>

<body>

<div class="container">

    <div class="topbar">
        <a href="<?= e($dashboardUrl) ?>" class="back">
            ← Back to Dashboard
        </a>

        <a href="<?= e($logoutUrl) ?>" class="logout"
           onclick="return confirm('Are you sure you want to logout?')">
            Logout
        </a>
    </div>

    <div class="card">

        <h2>Issue History</h2>

        <div class="subtitle">
            View records of items issued from the OMP store.
        </div>

        <form method="GET" class="search-form">

            <input
                type="text"
                name="search"
                placeholder="Search transaction, item, staff or project..."
                value="<?= e($search) ?>"
            >

            <button type="submit">
                Search
            </button>

            <?php if ($search !== ''): ?>
                <a href="issue_history.php">Clear</a>
            <?php endif; ?>

        </form>

        <div class="count">
            Total Records: <strong><?= count($history) ?></strong>
        </div>

        <div class="table-wrap">

            <table>

                <thead>
                    <tr>
                        <th>#</th>
                        <th>Transaction No.</th>
                        <th>Issue Date</th>
                        <th>Item Code</th>
                        <th>Item Name</th>
                        <th>Quantity Issued</th>
                        <th>Staff</th>
                        <th>Department</th>
                        <th>Source</th>
                        <th>Project</th>
                        <th>Reference</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (!empty($history)): ?>

                    <?php foreach ($history as $index => $row): ?>

                        <tr>
                            <td><?= $index + 1 ?></td>

                            <td>
                                <strong><?= e($row['transaction_no']) ?></strong>
                            </td>

                            <td>
                                <?= e(date('d-m-Y', strtotime($row['transaction_date']))) ?>
                            </td>

                            <td><?= e($row['item_code']) ?></td>

                            <td><?= e($row['item_name']) ?></td>

                            <td>
                                <?= e($row['quantity']) ?>
                                <?= e($row['unit_name']) ?>
                            </td>

                            <td>
                                <?= e($row['full_name'] ?: 'Not assigned') ?>
                            </td>

                            <td>
                                <?= e($row['department'] ?: '-') ?>
                            </td>

                            <td>
                                <?= e($row['source_type'] ?: '-') ?>
                            </td>

                            <td>
                                <?= e($row['project_name'] ?: '-') ?>
                            </td>

                            <td>
                                <?= e($row['reference_no'] ?: '-') ?>
                            </td>
                        </tr>

                    <?php endforeach; ?>

                <?php else: ?>

                    <tr>
                        <td colspan="11" class="empty">
                            No issue history records found.
                        </td>
                    </tr>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

    </div>

</div>

</body>
</html>
