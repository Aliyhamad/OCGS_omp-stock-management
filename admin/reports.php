
<?php
session_start();

require_once __DIR__ . '/../config/database.php';

// Security
if (!isset($_SESSION['user_id'])) {
    header('Location: ../auth/login.php');
    exit;
}

if (!in_array($_SESSION['role'], ['ADMIN', 'STOREKEEPER'])) {
    http_response_code(403);
    exit('Access denied.');
}

date_default_timezone_set('Africa/Dar_es_Salaam');

// --------------------------------------------------
// HELPER FUNCTIONS
// --------------------------------------------------

function h($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function qty($value) {
    return number_format((float)$value, 3, '.', ',');
}

function displayDate($date) {
    return $date ? date('d/m/Y', strtotime($date)) : '-';
}

// --------------------------------------------------
// FILTERS
// --------------------------------------------------

$reportType = $_GET['report_type'] ?? 'movement';

$allowedTypes = [
    'stock_in',
    'stock_out',
    'return',
    'adjustment',
    'balance',
    'movement'
];

if (!in_array($reportType, $allowedTypes, true)) {
    $reportType = 'movement';
}

$fromDate = $_GET['from_date'] ?? date('Y-m-01');
$toDate = $_GET['to_date'] ?? date('Y-m-d');

$itemId = (int)($_GET['item_id'] ?? 0);
$sourceType = $_GET['source_type'] ?? '';
$projectId = (int)($_GET['project_id'] ?? 0);
$staffId = (int)($_GET['staff_id'] ?? 0);

$export = $_GET['export'] ?? '';

// Validate dates
$dateError = '';

$validFromDate = DateTime::createFromFormat('Y-m-d', $fromDate);
$validToDate = DateTime::createFromFormat('Y-m-d', $toDate);

if (
    !$validFromDate ||
    $validFromDate->format('Y-m-d') !== $fromDate ||
    !$validToDate ||
    $validToDate->format('Y-m-d') !== $toDate ||
    $fromDate > $toDate
) {
    $dateError = 'Tafadhali chagua tarehe sahihi.';
    $fromDate = date('Y-m-01');
    $toDate = date('Y-m-d');
}

// --------------------------------------------------
// LOAD FILTER OPTIONS
// --------------------------------------------------

try {

    $itemsList = $pdo->query("
        SELECT id, item_code, item_name
        FROM items
        ORDER BY item_name ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $projectsList = $pdo->query("
        SELECT id, project_code, project_name
        FROM projects
        ORDER BY project_name ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $staffList = $pdo->query("
        SELECT id, staff_no, full_name
        FROM staff
        ORDER BY full_name ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {
    error_log($e->getMessage());
    die('Imeshindikana kupata taarifa za filters.');
}

// --------------------------------------------------
// REPORT TITLES
// --------------------------------------------------

$reportTitles = [
    'stock_in' => 'Stock In Report',
    'stock_out' => 'Stock Out Report',
    'return' => 'Stock Return Report',
    'adjustment' => 'Stock Adjustment Report',
    'balance' => 'Stock Balance Report',
    'movement' => 'Full Stock Movement Report'
];

$reportTitle = $reportTitles[$reportType];

// --------------------------------------------------
// BUILD REPORT QUERY
// --------------------------------------------------

$rows = [];
$totalRecords = 0;
$totalQuantity = 0;

try {

    $params = [
        ':from_date' => $fromDate,
        ':to_date' => $toDate
    ];

    // Common transaction filters
    $conditions = [
        "st.status = 'POSTED'",
        "st.transaction_date >= :from_date",
        "st.transaction_date <= :to_date"
    ];

    if ($itemId > 0) {
        $conditions[] = "sl.item_id = :item_id";
        $params[':item_id'] = $itemId;
    }

    if (in_array($sourceType, ['OC', 'PROJECT', 'UNKNOWN'], true)) {
        $conditions[] = "st.source_type = :source_type";
        $params[':source_type'] = $sourceType;
    }

    if ($projectId > 0) {
        $conditions[] = "st.project_id = :project_id";
        $params[':project_id'] = $projectId;
    }

    if ($staffId > 0) {
        $conditions[] = "
            COALESCE(sl.issued_to_staff_id, original_line.issued_to_staff_id)
            = :staff_id
        ";
        $params[':staff_id'] = $staffId;
    }

    // Report type conditions
    if ($reportType === 'stock_in') {
        $conditions[] = "
            st.transaction_type IN ('OPENING', 'RECEIPT')
            AND st.movement = 'IN'
        ";
    }

    if ($reportType === 'stock_out') {
        $conditions[] = "
            st.transaction_type = 'ISSUE'
            AND st.movement = 'OUT'
        ";
    }

    if ($reportType === 'return') {
        $conditions[] = "
            st.transaction_type = 'RETURN'
            AND st.movement = 'IN'
        ";
    }

    if ($reportType === 'adjustment') {
        $conditions[] = "
            st.transaction_type = 'ADJUSTMENT'
        ";
    }

    if ($reportType === 'balance') {

        // Balance is calculated up to the selected ending date.
        $balanceConditions = [
            "st.status = 'POSTED'",
            "st.transaction_date <= :balance_date"
        ];

        $balanceParams = [
            ':balance_date' => $toDate
        ];

        if ($itemId > 0) {
            $balanceConditions[] = "i.id = :item_id";
            $balanceParams[':item_id'] = $itemId;
        }

        if (in_array($sourceType, ['OC', 'PROJECT', 'UNKNOWN'], true)) {
            $balanceConditions[] = "st.source_type = :source_type";
            $balanceParams[':source_type'] = $sourceType;
        }

        if ($projectId > 0) {
            $balanceConditions[] = "st.project_id = :project_id";
            $balanceParams[':project_id'] = $projectId;
        }

        $balanceSql = "
            SELECT
                i.id,
                i.item_code,
                i.item_name,
                c.category_name,
                u.unit_name,
                u.abbreviation,
                i.minimum_stock,

                COALESCE(SUM(
                    CASE
                        WHEN st.transaction_type IN ('OPENING', 'RECEIPT')
                             AND st.movement = 'IN'
                        THEN sl.quantity ELSE 0
                    END
                ), 0) AS total_stock_in,

                COALESCE(SUM(
                    CASE
                        WHEN st.transaction_type = 'ISSUE'
                             AND st.movement = 'OUT'
                        THEN sl.quantity ELSE 0
                    END
                ), 0) AS total_stock_out,

                COALESCE(SUM(
                    CASE
                        WHEN st.transaction_type = 'RETURN'
                             AND st.movement = 'IN'
                        THEN sl.quantity ELSE 0
                    END
                ), 0) AS good_returns,

                COALESCE(SUM(
                    CASE
                        WHEN st.transaction_type = 'RETURN'
                             AND st.movement = 'IN'
                        THEN sl.quantity_damaged ELSE 0
                    END
                ), 0) AS damaged_returns,

                COALESCE(SUM(
                    CASE
                        WHEN st.transaction_type = 'ADJUSTMENT'
                             AND st.movement = 'IN'
                        THEN sl.quantity ELSE 0
                    END
                ), 0) AS adjustment_in,

                COALESCE(SUM(
                    CASE
                        WHEN st.transaction_type = 'ADJUSTMENT'
                             AND st.movement = 'OUT'
                        THEN sl.quantity ELSE 0
                    END
                ), 0) AS adjustment_out,

                COALESCE(SUM(
                    CASE
                        WHEN st.movement = 'IN'
                        THEN sl.quantity
                        WHEN st.movement = 'OUT'
                        THEN -sl.quantity
                        ELSE 0
                    END
                ), 0) AS current_balance

            FROM items i

            LEFT JOIN categories c
                ON c.id = i.category_id

            LEFT JOIN units u
                ON u.id = i.unit_id

            LEFT JOIN stock_transaction_lines sl
                ON sl.item_id = i.id

            LEFT JOIN stock_transactions st
                ON st.id = sl.transaction_id
                AND " . implode(' AND ', $balanceConditions) . "

            GROUP BY
                i.id,
                i.item_code,
                i.item_name,
                c.category_name,
                u.unit_name,
                u.abbreviation,
                i.minimum_stock

            ORDER BY i.item_name ASC
        ";

        $stmt = $pdo->prepare($balanceSql);
        $stmt->execute($balanceParams);

        $allBalances = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($allBalances as $balanceRow) {

            if (
                $sourceType === '' &&
                $projectId === 0
            ) {
                $rows[] = $balanceRow;
                continue;
            }

            if ((float)$balanceRow['current_balance'] >= 0) {
                $rows[] = $balanceRow;
            }
        }

    } else {

        $sql = "
            SELECT
                st.id AS transaction_id,
                st.transaction_no,
                st.transaction_type,
                st.movement,
                st.transaction_date,
                st.source_type,
                st.issued_by,
                st.reference_no,
                st.notes AS transaction_notes,
                st.project_id,

                p.project_code,
                p.project_name,

                sl.id AS line_id,
                sl.quantity,
                sl.quantity_damaged,
                sl.notes AS line_notes,

                i.item_code,
                i.item_name,

                u.abbreviation,
                u.unit_name,

                COALESCE(
                    recipient.staff_no,
                    original_staff.staff_no
                ) AS staff_no,

                COALESCE(
                    recipient.full_name,
                    original_staff.full_name
                ) AS staff_name,

                COALESCE(
                    recipient.department,
                    original_staff.department
                ) AS department

            FROM stock_transactions st

            INNER JOIN stock_transaction_lines sl
                ON sl.transaction_id = st.id

            INNER JOIN items i
                ON i.id = sl.item_id

            LEFT JOIN units u
                ON u.id = i.unit_id

            LEFT JOIN projects p
                ON p.id = st.project_id

            LEFT JOIN stock_transaction_lines original_line
                ON original_line.id = sl.return_of_line_id

            LEFT JOIN staff recipient
                ON recipient.id = sl.issued_to_staff_id

            LEFT JOIN staff original_staff
                ON original_staff.id = original_line.issued_to_staff_id

            WHERE " . implode(' AND ', $conditions) . "

            ORDER BY st.transaction_date DESC, st.id DESC
        ";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    $totalRecords = count($rows);

    foreach ($rows as $row) {

        if ($reportType === 'balance') {
            $totalQuantity += (float)$row['current_balance'];
        } elseif ($reportType === 'return') {
            $totalQuantity +=
                (float)$row['quantity'] +
                (float)$row['quantity_damaged'];
        } else {
            $totalQuantity += (float)$row['quantity'];
        }
    }

} catch (PDOException $e) {
    error_log($e->getMessage());
    die('Imeshindikana kutengeneza ripoti. Tafadhali hakikisha database ina taarifa sahihi.');
}

// --------------------------------------------------
// EXCEL EXPORT (CSV - OPENS IN MICROSOFT EXCEL)
// --------------------------------------------------

if ($export === 'excel') {

    $filename = 'OMP_' . $reportType . '_' . date('Ymd_His') . '.csv';

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');

    // Excel UTF-8 support
    echo "\xEF\xBB\xBF";

    $output = fopen('php://output', 'w');

    if ($reportType === 'balance') {

        fputcsv($output, [
            'Item Code',
            'Item Name',
            'Category',
            'Unit',
            'Total Stock In',
            'Total Stock Out',
            'Good Returns',
            'Damaged Returns',
            'Adjustment In',
            'Adjustment Out',
            'Current Balance',
            'Minimum Stock'
        ]);

        foreach ($rows as $row) {

            fputcsv($output, [
                $row['item_code'],
                $row['item_name'],
                $row['category_name'],
                $row['abbreviation'] ?: $row['unit_name'],
                $row['total_stock_in'],
                $row['total_stock_out'],
                $row['good_returns'],
                $row['damaged_returns'],
                $row['adjustment_in'],
                $row['adjustment_out'],
                $row['current_balance'],
                $row['minimum_stock']
            ]);
        }

    } else {

        fputcsv($output, [
            'Transaction No',
            'Transaction Type',
            'Date',
            'Item Code',
            'Item Name',
            'Quantity',
            'Damaged Quantity',
            'Unit',
            'Source',
            'Project Code',
            'Project Name',
            'Staff Number',
            'Staff Name',
            'Department',
            'Issued By',
            'Reference Number',
            'Notes'
        ]);

        foreach ($rows as $row) {

            fputcsv($output, [
                $row['transaction_no'],
                $row['transaction_type'],
                $row['transaction_date'],
                $row['item_code'],
                $row['item_name'],
                $row['quantity'],
                $row['quantity_damaged'],
                $row['abbreviation'] ?: $row['unit_name'],
                $row['source_type'],
                $row['project_code'],
                $row['project_name'],
                $row['staff_no'],
                $row['staff_name'],
                $row['department'],
                $row['issued_by'],
                $row['reference_no'],
                $row['line_notes'] ?: $row['transaction_notes']
            ]);
        }
    }

    fclose($output);
    exit;
}

// --------------------------------------------------
// EXPORT / PRINT URL
// --------------------------------------------------

$exportParams = $_GET;
unset($exportParams['export']);

$excelUrl = 'reports.php?' . http_build_query(
    array_merge($exportParams, ['export' => 'excel'])
);

?>

<!DOCTYPE html>
<html lang="en">
<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Reports | OMP</title>

<style>

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    font-family: Arial, Helvetica, sans-serif;
    background: #f4f6f9;
    color: #333;
}

.top-bar {
    background: #17365d;
    color: white;
    padding: 15px 25px;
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
    max-width: 1350px;
    margin: 25px auto;
    padding: 0 18px;
}

.back-link {
    display: inline-block;
    color: #17365d;
    text-decoration: none;
    margin-bottom: 18px;
    font-weight: bold;
}

.page-heading {
    color: #17365d;
    margin: 0 0 20px;
    font-size: 25px;
}

.card {
    background: white;
    padding: 22px;
    border-radius: 8px;
    box-shadow: 0 2px 8px rgba(0,0,0,0.07);
    margin-bottom: 20px;
}

.filter-grid {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 15px;
}

.form-group {
    display: flex;
    flex-direction: column;
    gap: 7px;
}

.form-group label {
    font-size: 13px;
    font-weight: bold;
    color: #444;
}

.form-group input,
.form-group select {
    width: 100%;
    padding: 10px;
    border: 1px solid #ccc;
    border-radius: 5px;
    font-size: 14px;
    background: white;
}

.filter-actions {
    display: flex;
    gap: 10px;
    margin-top: 18px;
    flex-wrap: wrap;
}

.btn {
    display: inline-block;
    padding: 10px 16px;
    border: none;
    border-radius: 5px;
    text-decoration: none;
    cursor: pointer;
    font-size: 14px;
}

.btn-primary {
    background: #17365d;
    color: white;
}

.btn-secondary {
    background: #6c757d;
    color: white;
}

.btn-excel {
    background: #198754;
    color: white;
}

.btn-print {
    background: #495057;
    color: white;
}

.summary-grid {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 15px;
    margin-bottom: 18px;
}

.summary-box {
    background: #f4f6f9;
    padding: 16px;
    border-radius: 6px;
}

.summary-box span {
    color: #666;
    font-size: 13px;
}

.summary-box h3 {
    color: #17365d;
    margin: 8px 0 0;
    font-size: 22px;
}

.report-heading {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 12px;
    margin-bottom: 15px;
}

.report-heading h2 {
    margin: 0;
    color: #17365d;
    font-size: 20px;
}

.export-buttons {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
}

.table-wrapper {
    width: 100%;
    overflow-x: auto;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 1000px;
}

th, td {
    padding: 11px 9px;
    border-bottom: 1px solid #e5e5e5;
    text-align: left;
    font-size: 12px;
    white-space: nowrap;
}

th {
    background: #17365d;
    color: white;
}

tbody tr:hover {
    background: #f7f9fc;
}

.empty-message {
    text-align: center;
    padding: 25px;
    color: #777;
}

.error-message {
    background: #f8d7da;
    color: #721c24;
    padding: 12px;
    border-radius: 5px;
    margin-bottom: 15px;
}

.report-meta {
    color: #666;
    font-size: 13px;
    margin-bottom: 15px;
}

.status {
    display: inline-block;
    padding: 5px 8px;
    border-radius: 4px;
    font-size: 11px;
    font-weight: bold;
}

.available {
    background: #d4edda;
    color: #155724;
}

.low {
    background: #fff3cd;
    color: #856404;
}

.out {
    background: #f8d7da;
    color: #721c24;
}

@media(max-width: 950px) {
    .filter-grid {
        grid-template-columns: repeat(2, 1fr);
    }
}

@media(max-width: 600px) {
    .filter-grid,
    .summary-grid {
        grid-template-columns: 1fr;
    }

    .card {
        padding: 14px;
    }
}

@media print {

    body {
        background: white;
    }

    .top-bar,
    .back-link,
    .filter-card,
    .export-buttons {
        display: none !important;
    }

    .container {
        max-width: 100%;
        margin: 0;
        padding: 0;
    }

    .card {
        box-shadow: none;
        padding: 0;
    }

    table {
        min-width: 0;
    }

    th, td {
        font-size: 9px;
        padding: 6px 4px;
    }

    th {
        background: #ddd !important;
        color: black !important;
        print-color-adjust: exact;
    }
}

</style>

</head>

<body>

<div class="top-bar">

    <h2>OMP Stock Management System</h2>

    <div class="top-links">
        <a href="dashboard.php">Dashboard</a>
        <a href="../auth/logout.php">Logout</a>
    </div>

</div>

<div class="container">

    <a class="back-link" href="<?= strtoupper($_SESSION['role'] ?? $_SESSION['role_name'] ?? '') === 'STOREKEEPER'
        ? '../storekeeper/dashboard.php'
        : 'dashboard.php' ?>">
        ← Back to Dashboard
    </a>


    <h1 class="page-heading">Stock Reports</h1>

    <!-- FILTERS -->

    <div class="card filter-card">

        <form method="GET" action="reports.php">

            <div class="filter-grid">

                <div class="form-group">
                    <label>Report Type</label>

                    <select name="report_type">

                        <?php foreach ($reportTitles as $key => $title): ?>

                            <option
                                value="<?= h($key) ?>"
                                <?= $reportType === $key ? 'selected' : '' ?>
                            >
                                <?= h($title) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>
                </div>

                <div class="form-group">
                    <label>From Date</label>

                    <input
                        type="date"
                        name="from_date"
                        value="<?= h($fromDate) ?>"
                        required
                    >
                </div>

                <div class="form-group">
                    <label>To Date</label>

                    <input
                        type="date"
                        name="to_date"
                        value="<?= h($toDate) ?>"
                        required
                    >
                </div>

                <div class="form-group">
                    <label>Item</label>

                    <select name="item_id">

                        <option value="0">All Items</option>

                        <?php foreach ($itemsList as $item): ?>

                            <option
                                value="<?= (int)$item['id'] ?>"
                                <?= $itemId === (int)$item['id'] ? 'selected' : '' ?>
                            >
                                <?= h($item['item_code'] . ' - ' . $item['item_name']) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>
                </div>

                <div class="form-group">
                    <label>Source</label>

                    <select name="source_type">

                        <option value="">All Sources</option>

                        <option value="OC" <?= $sourceType === 'OC' ? 'selected' : '' ?>>
                            OC
                        </option>

                        <option value="PROJECT" <?= $sourceType === 'PROJECT' ? 'selected' : '' ?>>
                            Project
                        </option>

                        <option value="UNKNOWN" <?= $sourceType === 'UNKNOWN' ? 'selected' : '' ?>>
                            Unknown
                        </option>

                    </select>
                </div>

                <div class="form-group">
                    <label>Project</label>

                    <select name="project_id">

                        <option value="0">All Projects</option>

                        <?php foreach ($projectsList as $project): ?>

                            <option
                                value="<?= (int)$project['id'] ?>"
                                <?= $projectId === (int)$project['id'] ? 'selected' : '' ?>
                            >
                                <?= h($project['project_code'] . ' - ' . $project['project_name']) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>
                </div>

                <div class="form-group">
                    <label>Staff</label>

                    <select name="staff_id">

                        <option value="0">All Staff</option>

                        <?php foreach ($staffList as $staff): ?>

                            <option
                                value="<?= (int)$staff['id'] ?>"
                                <?= $staffId === (int)$staff['id'] ? 'selected' : '' ?>
                            >
                                <?= h($staff['staff_no'] . ' - ' . $staff['full_name']) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>
                </div>

            </div>

            <div class="filter-actions">

                <button type="submit" class="btn btn-primary">
                    Generate Report
                </button>

                <a href="reports.php" class="btn btn-secondary">
                    Reset
                </a>

            </div>

        </form>

    </div>

    <?php if ($dateError): ?>

        <div class="error-message">
            <?= h($dateError) ?>
        </div>

    <?php endif; ?>

    <!-- REPORT RESULTS -->

    <div class="card">

        <div class="report-heading">

            <h2><?= h($reportTitle) ?></h2>

            <div class="export-buttons">

                <a href="<?= h($excelUrl) ?>" class="btn btn-excel">
                    &#128196; Export Excel
                </a>

                <button
                    type="button"
                    class="btn btn-print"
                    onclick="window.print()"
                >
                    &#128424; Export PDF / Print
                </button>

            </div>

        </div>

        <div class="report-meta">
            Reporting Period:
            <?= h(displayDate($fromDate)) ?>
            -
            <?= h(displayDate($toDate)) ?>
            | Generated:
            <?= date('d/m/Y H:i') ?>
        </div>

        <div class="summary-grid">

            <div class="summary-box">
                <span>Total Records / Items</span>
                <h3><?= number_format($totalRecords) ?></h3>
            </div>

            <div class="summary-box">
                <span>
                    <?= $reportType === 'balance' ? 'Total Current Balance' : 'Total Quantity' ?>
                </span>
                <h3><?= qty($totalQuantity) ?></h3>
            </div>

        </div>

        <div class="table-wrapper">

            <table>

                <thead>

                <?php if ($reportType === 'balance'): ?>

                    <tr>
                        <th>Na.</th>
                        <th>Item Code</th>
                        <th>Item Name</th>
                        <th>Category</th>
                        <th>Unit</th>
                        <th>Stock In</th>
                        <th>Stock Out</th>
                        <th>Good Return</th>
                        <th>Damaged Return</th>
                        <th>Adjustment In</th>
                        <th>Adjustment Out</th>
                        <th>Balance</th>
                        <th>Minimum</th>
                        <th>Status</th>
                    </tr>

                <?php else: ?>

                    <tr>
                        <th>Na.</th>
                        <th>Transaction No.</th>
                        <th>Date</th>
                        <th>Type</th>
                        <th>Item Code</th>
                        <th>Item Name</th>
                        <th>Quantity</th>
                        <th>Damaged</th>
                        <th>Unit</th>
                        <th>Source</th>
                        <th>Project</th>
                        <th>Staff</th>
                        <th>Issued By</th>
                        <th>Reference</th>
                        <th>Notes</th>
                    </tr>

                <?php endif; ?>

                </thead>

                <tbody>

                <?php if (count($rows) > 0): ?>

                    <?php foreach ($rows as $index => $row): ?>

                        <?php if ($reportType === 'balance'): ?>

                            <?php
                                $balance = (float)$row['current_balance'];
                                $minimum = (float)$row['minimum_stock'];

                                if ($balance <= 0) {
                                    $statusLabel = 'Out of Stock';
                                    $statusClass = 'out';
                                } elseif ($balance <= $minimum) {
                                    $statusLabel = 'Low Stock';
                                    $statusClass = 'low';
                                } else {
                                    $statusLabel = 'Available';
                                    $statusClass = 'available';
                                }
                            ?>

                            <tr>

                                <td><?= $index + 1 ?></td>
                                <td><?= h($row['item_code']) ?></td>
                                <td><?= h($row['item_name']) ?></td>
                                <td><?= h($row['category_name'] ?? '-') ?></td>
                                <td><?= h($row['abbreviation'] ?: $row['unit_name'] ?: '-') ?></td>
                                <td><?= qty($row['total_stock_in']) ?></td>
                                <td><?= qty($row['total_stock_out']) ?></td>
                                <td><?= qty($row['good_returns']) ?></td>
                                <td><?= qty($row['damaged_returns']) ?></td>
                                <td><?= qty($row['adjustment_in']) ?></td>
                                <td><?= qty($row['adjustment_out']) ?></td>
                                <td><strong><?= qty($balance) ?></strong></td>
                                <td><?= qty($minimum) ?></td>

                                <td>
                                    <span class="status <?= $statusClass ?>">
                                        <?= h($statusLabel) ?>
                                    </span>
                                </td>

                            </tr>

                        <?php else: ?>

                            <tr>

                                <td><?= $index + 1 ?></td>
                                <td><?= h($row['transaction_no']) ?></td>
                                <td><?= h(displayDate($row['transaction_date'])) ?></td>
                                <td><?= h($row['transaction_type']) ?></td>
                                <td><?= h($row['item_code']) ?></td>
                                <td><?= h($row['item_name']) ?></td>
                                <td><?= qty($row['quantity']) ?></td>
                                <td><?= qty($row['quantity_damaged']) ?></td>
                                <td><?= h($row['abbreviation'] ?: $row['unit_name'] ?: '-') ?></td>
                                <td><?= h($row['source_type']) ?></td>
                                <td>
                                    <?= h(
                                        $row['project_code']
                                        ? $row['project_code'] . ' - ' . $row['project_name']
                                        : '-'
                                    ) ?>
                                </td>
                                <td>
                                    <?= h(
                                        $row['staff_no']
                                        ? $row['staff_no'] . ' - ' . $row['staff_name']
                                        : '-'
                                    ) ?>
                                </td>
                                <td><?= h($row['issued_by'] ?: '-') ?></td>
                                <td><?= h($row['reference_no'] ?: '-') ?></td>
                                <td><?= h($row['line_notes'] ?: $row['transaction_notes'] ?: '-') ?></td>

                            </tr>

                        <?php endif; ?>

                    <?php endforeach; ?>

                <?php else: ?>

                    <tr>
                        <td
                            colspan="<?= $reportType === 'balance' ? 14 : 15 ?>"
                            class="empty-message"
                        >
                            Hakuna taarifa zilizopatikana kwa filters ulizochagua.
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
