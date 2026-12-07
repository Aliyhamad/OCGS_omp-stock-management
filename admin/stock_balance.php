
<?php
session_start();

require_once __DIR__ . '/../config/database.php';

// Security: Login and role verification
if (!isset($_SESSION['user_id'])) {
    header('Location: ../auth/login.php');
    exit;
}

if (!in_array($_SESSION['role'], ['ADMIN', 'STOREKEEPER'])) {
    http_response_code(403);
    exit('Access denied.');
}

// Search
$search = trim($_GET['search'] ?? '');

try {

    $sql = "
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
                    THEN sl.quantity
                    ELSE 0
                END
            ), 0) AS total_stock_in,

            COALESCE(SUM(
                CASE
                    WHEN st.transaction_type = 'ISSUE'
                         AND st.movement = 'OUT'
                    THEN sl.quantity
                    ELSE 0
                END
            ), 0) AS total_stock_out,

            COALESCE(SUM(
                CASE
                    WHEN st.transaction_type = 'RETURN'
                         AND st.movement = 'IN'
                    THEN sl.quantity
                    ELSE 0
                END
            ), 0) AS good_returns,

            COALESCE(SUM(
                CASE
                    WHEN st.transaction_type = 'RETURN'
                         AND st.movement = 'IN'
                    THEN sl.quantity_damaged
                    ELSE 0
                END
            ), 0) AS damaged_returns,

            COALESCE(SUM(
                CASE
                    WHEN st.transaction_type = 'ADJUSTMENT'
                         AND st.movement = 'IN'
                    THEN sl.quantity
                    ELSE 0
                END
            ), 0) AS adjustment_in,

            COALESCE(SUM(
                CASE
                    WHEN st.transaction_type = 'ADJUSTMENT'
                         AND st.movement = 'OUT'
                    THEN sl.quantity
                    ELSE 0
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
            ), 0) AS current_balance,

            MAX(
                CASE
                    WHEN st.transaction_type IN ('OPENING', 'RECEIPT')
                         AND st.movement = 'IN'
                    THEN st.transaction_date
                    ELSE NULL
                END
            ) AS last_stock_in_date,

            MAX(
                CASE
                    WHEN st.transaction_type = 'ISSUE'
                         AND st.movement = 'OUT'
                    THEN st.transaction_date
                    ELSE NULL
                END
            ) AS last_stock_out_date,

            MAX(
                CASE
                    WHEN st.transaction_type = 'RETURN'
                         AND st.movement = 'IN'
                    THEN st.transaction_date
                    ELSE NULL
                END
            ) AS last_return_date

        FROM items i

        LEFT JOIN categories c
            ON c.id = i.category_id

        LEFT JOIN units u
            ON u.id = i.unit_id

        LEFT JOIN stock_transaction_lines sl
            ON sl.item_id = i.id

        LEFT JOIN stock_transactions st
            ON st.id = sl.transaction_id
            AND st.status = 'POSTED'

        WHERE
            i.item_code LIKE :search_code
            OR i.item_name LIKE :search_name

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

    $stmt = $pdo->prepare($sql);

    $searchValue = '%' . $search . '%';

    $stmt->execute([
        ':search_code' => $searchValue,
        ':search_name' => $searchValue
    ]);

    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {
    error_log($e->getMessage());
    die('Imeshindikana kupata taarifa za Stock Balance. Tafadhali wasiliana na administrator.');
}

// Number formatting
function formatQuantity($value) {
    return number_format((float)$value, 3, '.', ',');
}

// Date formatting
function formatDate($date) {
    if (empty($date)) {
        return '-';
    }

    return date('d/m/Y', strtotime($date));
}

// Stock status
function getStockStatus($balance, $minimum) {

    if ($balance <= 0) {
        return [
            'label' => 'Out of Stock',
            'class' => 'status-out'
        ];
    }

    if ($balance <= $minimum) {
        return [
            'label' => 'Low Stock',
            'class' => 'status-low'
        ];
    }

    return [
        'label' => 'Available',
        'class' => 'status-available'
    ];
}

?>

<!DOCTYPE html>
<html lang="en">
<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Stock Balance | OMP</title>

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
            flex-wrap: wrap;
        }

        .top-links a {
            color: white;
            text-decoration: none;
            font-size: 14px;
        }

        .container {
            max-width: 1250px;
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
            margin: 0 0 18px;
            font-size: 25px;
        }

        .card {
            background: white;
            padding: 22px;
            border-radius: 8px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.07);
            margin-bottom: 20px;
        }

        .search-form {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
            margin-bottom: 18px;
        }

        .search-form input {
            flex: 1;
            min-width: 220px;
            padding: 11px;
            border: 1px solid #ccc;
            border-radius: 5px;
            font-size: 14px;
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

        .table-wrapper {
            width: 100%;
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 750px;
        }

        th, td {
            padding: 12px 10px;
            border-bottom: 1px solid #e5e5e5;
            text-align: left;
            font-size: 13px;
        }

        th {
            background: #17365d;
            color: white;
        }

        tbody tr:hover {
            background: #f7f9fc;
        }

        .number {
            text-align: right;
        }

        .status {
            display: inline-block;
            padding: 6px 9px;
            border-radius: 4px;
            font-size: 12px;
            font-weight: bold;
            white-space: nowrap;
        }

        .status-available {
            background: #d4edda;
            color: #155724;
        }

        .status-low {
            background: #fff3cd;
            color: #856404;
        }

        .status-out {
            background: #f8d7da;
            color: #721c24;
        }

        .balance {
            font-weight: bold;
        }

        .balance-low {
            color: #c0392b;
        }

        .balance-normal {
            color: #198754;
        }

        .action-btn {
            background: #17365d;
            color: white;
            border: none;
            padding: 7px 11px;
            border-radius: 4px;
            cursor: pointer;
            font-size: 15px;
        }

        .action-btn:hover {
            background: #24558d;
        }

        .details-row {
            display: none;
            background: #f7f9fc;
        }

        .details-row.show {
            display: table-row;
        }

        .details-container {
            padding: 18px;
        }

        .details-title {
            color: #17365d;
            font-size: 15px;
            margin: 0 0 14px;
        }

        .details-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 12px;
        }

        .detail-box {
            background: white;
            border: 1px solid #e5e5e5;
            border-radius: 5px;
            padding: 12px;
        }

        .detail-label {
            display: block;
            color: #777;
            font-size: 12px;
            margin-bottom: 7px;
        }

        .detail-value {
            font-weight: bold;
            font-size: 14px;
            color: #333;
        }

        .date-value {
            color: #17365d;
        }

        .record-count {
            color: #666;
            font-size: 13px;
            margin-bottom: 12px;
        }

        .empty-message {
            text-align: center;
            padding: 25px;
            color: #777;
        }

        @media(max-width: 900px) {
            .details-grid {
                grid-template-columns: repeat(2, 1fr);
            }
        }

        @media(max-width: 650px) {
            .top-bar {
                padding: 15px;
            }

            .container {
                margin: 18px auto;
            }

            .card {
                padding: 14px;
            }

            .details-grid {
                grid-template-columns: 1fr;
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

    <h1 class="page-heading">Stock Balance</h1>

    <div class="card">

        <form method="GET" class="search-form">

            <input
                type="text"
                name="search"
                placeholder="Search Item Code or Item Name..."
                value="<?= htmlspecialchars($search) ?>"
            >

            <button type="submit" class="btn btn-primary">
                Search
            </button>

            <a href="stock_balance.php" class="btn btn-secondary">
                Reset
            </a>

        </form>

        <div class="record-count">
            Total Items: <?= count($items) ?>
        </div>

        <div class="table-wrapper">

            <table>

                <thead>

                    <tr>
                        <th>Na.</th>
                        <th>Item Code</th>
                        <th>Item Name</th>
                        <th>Unit</th>
                        <th class="number">Current Balance</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>

                </thead>

                <tbody>

                <?php if (count($items) > 0): ?>

                    <?php foreach ($items as $index => $item): ?>

                        <?php
                            $balance = (float)$item['current_balance'];
                            $minimum = (float)$item['minimum_stock'];

                            $status = getStockStatus($balance, $minimum);

                            $balanceClass = ($balance <= $minimum)
                                ? 'balance-low'
                                : 'balance-normal';

                            $detailId = 'details-' . (int)$item['id'];
                        ?>

                        <tr>

                            <td><?= $index + 1 ?></td>

                            <td>
                                <?= htmlspecialchars($item['item_code']) ?>
                            </td>

                            <td>
                                <?= htmlspecialchars($item['item_name']) ?>
                            </td>

                            <td>
                                <?= htmlspecialchars(
                                    $item['abbreviation']
                                    ?: $item['unit_name']
                                    ?: '-'
                                ) ?>
                            </td>

                            <td class="number balance <?= $balanceClass ?>">
                                <?= formatQuantity($balance) ?>
                            </td>

                            <td>
                                <span class="status <?= $status['class'] ?>">
                                    <?= $status['label'] ?>
                                </span>
                            </td>

                            <td>
                                <button
                                    type="button"
                                    class="action-btn"
                                    title="View Stock Details"
                                    onclick="toggleDetails('<?= $detailId ?>', this)"
                                >
                                    <span>&#128065;</span>
                                </button>
                            </td>

                        </tr>

                        <!-- Detailed Information -->

                        <tr id="<?= $detailId ?>" class="details-row">

                            <td colspan="7">

                                <div class="details-container">

                                    <h3 class="details-title">
                                        Stock Details -
                                        <?= htmlspecialchars($item['item_name']) ?>
                                    </h3>

                                    <div class="details-grid">

                                        <div class="detail-box">
                                            <span class="detail-label">
                                                Item Code
                                            </span>
                                            <span class="detail-value">
                                                <?= htmlspecialchars($item['item_code']) ?>
                                            </span>
                                        </div>

                                        <div class="detail-box">
                                            <span class="detail-label">
                                                Category
                                            </span>
                                            <span class="detail-value">
                                                <?= htmlspecialchars($item['category_name'] ?? '-') ?>
                                            </span>
                                        </div>

                                        <div class="detail-box">
                                            <span class="detail-label">
                                                Total Stock In
                                            </span>
                                            <span class="detail-value">
                                                <?= formatQuantity($item['total_stock_in']) ?>
                                            </span>
                                        </div>

                                        <div class="detail-box">
                                            <span class="detail-label">
                                                Last Stock In Date
                                            </span>
                                            <span class="detail-value date-value">
                                                <?= formatDate($item['last_stock_in_date']) ?>
                                            </span>
                                        </div>

                                        <div class="detail-box">
                                            <span class="detail-label">
                                                Total Stock Out
                                            </span>
                                            <span class="detail-value">
                                                <?= formatQuantity($item['total_stock_out']) ?>
                                            </span>
                                        </div>

                                        <div class="detail-box">
                                            <span class="detail-label">
                                                Last Stock Out Date
                                            </span>
                                            <span class="detail-value date-value">
                                                <?= formatDate($item['last_stock_out_date']) ?>
                                            </span>
                                        </div>

                                        <div class="detail-box">
                                            <span class="detail-label">
                                                Good Returns
                                            </span>
                                            <span class="detail-value">
                                                <?= formatQuantity($item['good_returns']) ?>
                                            </span>
                                        </div>

                                        <div class="detail-box">
                                            <span class="detail-label">
                                                Damaged Returns
                                            </span>
                                            <span class="detail-value">
                                                <?= formatQuantity($item['damaged_returns']) ?>
                                            </span>
                                        </div>

                                        <div class="detail-box">
                                            <span class="detail-label">
                                                Last Return Date
                                            </span>
                                            <span class="detail-value date-value">
                                                <?= formatDate($item['last_return_date']) ?>
                                            </span>
                                        </div>

                                        <div class="detail-box">
                                            <span class="detail-label">
                                                Adjustment In
                                            </span>
                                            <span class="detail-value">
                                                <?= formatQuantity($item['adjustment_in']) ?>
                                            </span>
                                        </div>

                                        <div class="detail-box">
                                            <span class="detail-label">
                                                Adjustment Out
                                            </span>
                                            <span class="detail-value">
                                                <?= formatQuantity($item['adjustment_out']) ?>
                                            </span>
                                        </div>

                                        <div class="detail-box">
                                            <span class="detail-label">
                                                Minimum Stock
                                            </span>
                                            <span class="detail-value">
                                                <?= formatQuantity($item['minimum_stock']) ?>
                                            </span>
                                        </div>

                                        <div class="detail-box">
                                            <span class="detail-label">
                                                Current Balance
                                            </span>
                                            <span class="detail-value">
                                                <?= formatQuantity($balance) ?>
                                            </span>
                                        </div>

                                    </div>

                                </div>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php else: ?>

                    <tr>
                        <td colspan="7" class="empty-message">
                            Hakuna bidhaa zilizopatikana.
                        </td>
                    </tr>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

    </div>

</div>

<script>

function toggleDetails(id, button) {

    const row = document.getElementById(id);

    if (row.classList.contains('show')) {

        row.classList.remove('show');
        button.innerHTML = '&#128065;';
        button.title = 'View Stock Details';

    } else {

        row.classList.add('show');
        button.innerHTML = '&#128064;';
        button.title = 'Hide Stock Details';

    }

}

</script>

</body>
</html>
