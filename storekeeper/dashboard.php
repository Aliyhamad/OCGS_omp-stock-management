<?php
session_start();

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/permissions.php';

omp_require_roles(['STOREKEEPER']);

date_default_timezone_set('Africa/Dar_es_Salaam');

function h($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function qty($value) {
    return number_format((float)$value, 3);
}

$fullName = $_SESSION['full_name'] ?? 'Storekeeper';

$stats = [
    'pending_requests' => 0,
    'stock_in' => 0,
    'stock_out' => 0,
    'stock_return' => 0,
    'stock_adjustment' => 0,
    'low_stock' => 0,
    'out_of_stock' => 0,
    'total_balance' => 0
];

$recentTransactions = [];
$databaseError = false;

try {
    $transactionQueries = [
        'stock_in' => "
            SELECT COUNT(*)
            FROM stock_transactions
            WHERE status = 'POSTED'
              AND transaction_type IN ('OPENING', 'RECEIPT')
              AND movement = 'IN'
        ",
        'stock_out' => "
            SELECT COUNT(*)
            FROM stock_transactions
            WHERE status = 'POSTED'
              AND transaction_type = 'ISSUE'
              AND movement = 'OUT'
        ",
        'stock_return' => "
            SELECT COUNT(*)
            FROM stock_transactions
            WHERE status = 'POSTED'
              AND transaction_type = 'RETURN'
              AND movement = 'IN'
        ",
        'stock_adjustment' => "
            SELECT COUNT(*)
            FROM stock_transactions
            WHERE status = 'POSTED'
              AND transaction_type = 'ADJUSTMENT'
        "
    ];

    foreach ($transactionQueries as $key => $sql) {
        $stats[$key] = (int)$pdo->query($sql)->fetchColumn();
    }

    // ----------------------------------------------
    // PENDING STAFF REQUESTS
    // ----------------------------------------------

    $requestSql = "
        SELECT COUNT(*)
        FROM stock_requests
        WHERE status = 'PENDING'
    ";

    $stats['pending_requests'] = (int)$pdo
        ->query($requestSql)
        ->fetchColumn();

    $balanceSql = "
        SELECT
            COALESCE(SUM(balance), 0) AS total_balance,
            COALESCE(SUM(CASE WHEN balance <= 0 THEN 1 ELSE 0 END), 0) AS out_of_stock,
            COALESCE(SUM(
                CASE
                    WHEN balance > 0 AND balance <= minimum_stock THEN 1
                    ELSE 0
                END
            ), 0) AS low_stock
        FROM (
            SELECT
                i.id,
                i.minimum_stock,
                COALESCE(SUM(
                    CASE
                        WHEN st.movement = 'IN' THEN sl.quantity
                        WHEN st.movement = 'OUT' THEN -sl.quantity
                        ELSE 0
                    END
                ), 0) AS balance
            FROM items i
            LEFT JOIN stock_transaction_lines sl ON sl.item_id = i.id
            LEFT JOIN stock_transactions st
                ON st.id = sl.transaction_id
               AND st.status = 'POSTED'
            WHERE i.is_active = 1
            GROUP BY i.id, i.minimum_stock
        ) AS balances
    ";

    $balanceData = $pdo->query($balanceSql)->fetch(PDO::FETCH_ASSOC);

    if ($balanceData) {
        $stats['total_balance'] = (float)$balanceData['total_balance'];
        $stats['low_stock'] = (int)$balanceData['low_stock'];
        $stats['out_of_stock'] = (int)$balanceData['out_of_stock'];
    }

    $recentSql = "
        SELECT
            st.id,
            st.transaction_no,
            st.transaction_type,
            st.movement,
            st.transaction_date,
            st.source_type,
            st.status,
            COALESCE(SUM(sl.quantity), 0) AS total_quantity
        FROM stock_transactions st
        LEFT JOIN stock_transaction_lines sl ON sl.transaction_id = st.id
        WHERE st.status IN ('POSTED', 'DRAFT')
        GROUP BY
            st.id,
            st.transaction_no,
            st.transaction_type,
            st.movement,
            st.transaction_date,
            st.source_type,
            st.status
        ORDER BY st.id DESC
        LIMIT 8
    ";

    $recentTransactions = $pdo->query($recentSql)->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $e) {
    error_log('OMP Storekeeper Dashboard Error: ' . $e->getMessage());
    $databaseError = true;
}

$transactionLabels = [
    'OPENING' => 'Opening Stock',
    'RECEIPT' => 'Stock In',
    'ISSUE' => 'Stock Out',
    'RETURN' => 'Stock Return',
    'ADJUSTMENT' => 'Stock Adjustment'
];

// Sidebar menu for Storekeeper only
$menuGroups = [
    'MAIN MENU' => [
        ['title' => 'Dashboard', 'url' => 'dashboard.php', 'icon' => '▦'],
    ],
    'STOCK OPERATIONS' => [
        ['title' => 'Staff Requests', 'url' => '../admin/stock_out.php?tab=requests', 'icon' => '▤'],
        ['title' => 'Stock In', 'url' => '../admin/stock_in.php', 'icon' => '↓'],
        ['title' => 'Stock Out', 'url' => '../admin/stock_out.php', 'icon' => '↑'],
        ['title' => 'Stock Return', 'url' => '../admin/stock_return.php', 'icon' => '↩'],
        ['title' => 'Stock Adjustment', 'url' => '../admin/stock_adjustment.php', 'icon' => '±'],
        ['title' => 'Stock Balance', 'url' => '../admin/stock_balance.php', 'icon' => '▥'],
        ['title' => 'Reports', 'url' => '../admin/reports.php', 'icon' => '▤'],
    ]
];

?>

<!DOCTYPE html>
<html lang="sw">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>OMP | Storekeeper Dashboard</title>

<style>

* { box-sizing: border-box; }

/* FOOTER */

.footer {
    text-align: center;
    padding: 22px;
    color: #9aa7b6;
    font-size: 11px;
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

.container {
    max-width: 1250px;
    margin: 28px auto;
    padding: 0 20px;
}

.welcome {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 12px;
    margin-bottom: 22px;
}

.welcome h2 { margin: 0 0 7px; color: #17365d; }
.welcome p { margin: 0; color: #64748b; font-size: 14px; }

.card {
    background: white;
    padding: 22px;
    border-radius: 8px;
    box-shadow: 0 2px 9px rgba(0,0,0,.07);
    margin-bottom: 22px;
}

.section-title {
    color: #17365d;
    margin: 0 0 18px;
    font-size: 18px;
}

.stat-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 16px;
    margin-bottom: 22px;
}

.stat-card {
    background: white;
    border-radius: 8px;
    padding: 20px;
    box-shadow: 0 2px 9px rgba(0,0,0,.06);
    border-left: 4px solid #17365d;
}

.stat-card.warning { border-left-color: #dc3545; }
.stat-card.success { border-left-color: #198754; }
.stat-card h3 {
    margin: 0 0 12px;
    font-size: 14px;
    color: #64748b;
    font-weight: normal;
}
.stat-card .number {
    color: #17365d;
    font-size: 27px;
    font-weight: bold;
}
.stat-card.warning .number { color: #dc3545; }

.quick-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 14px;
}

.quick-link {
    display: flex;
    align-items: center;
    gap: 14px;
    padding: 16px;
    border: 1px solid #e2e8f0;
    border-radius: 7px;
    text-decoration: none;
    color: #17365d;
    background: #fff;
    transition: background .15s, border-color .15s;
}
.quick-link:hover { background: #f1f5f9; border-color: #b8c7d9; }

.quick-icon {
    width: 42px;
    height: 42px;
    display: flex;
    align-items: center;
    justify-content: center;
    background: #e8eef5;
    border-radius: 8px;
    font-size: 21px;
    flex-shrink: 0;
}
.quick-link strong { display: block; margin-bottom: 5px; font-size: 14px; }
.quick-link small { color: #64748b; font-size: 12px; }

.table-wrapper { width: 100%; overflow-x: auto; }

table { width: 100%; border-collapse: collapse; min-width: 760px; }
th, td {
    padding: 12px;
    border-bottom: 1px solid #e9ecef;
    text-align: left;
    font-size: 13px;
}
th { background: #f1f4f8; color: #17365d; }

.status {
    display: inline-block;
    padding: 5px 9px;
    border-radius: 20px;
    font-size: 11px;
    font-weight: bold;
}
.status-posted { background: #d1e7dd; color: #0f5132; }
.status-draft { background: #fff3cd; color: #856404; }

.alert {
    padding: 13px 16px;
    border-radius: 5px;
    margin-bottom: 18px;
}
.alert-error { background: #f8d7da; color: #842029; }

.empty { text-align: center; padding: 25px; color: #777; }

@media (max-width: 900px) {
    .stat-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .quick-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@media (max-width: 600px) {
    .top-bar { padding: 15px; }
    .container { padding: 0 12px; }
    .stat-grid, .quick-grid { grid-template-columns: 1fr; }
    .card { padding: 15px; }
}

/* Sidebar layout matching the OMP Administrator dashboard */
:root {
    --sidebar-width: 260px;
    --sidebar-small: 76px;
    --primary: #153e63;
    --primary-light: #205783;
    --background: #f4f7fb;
    --text: #243447;
    --muted: #8190a5;
    --border: #e7edf4;
}
body { background: var(--background); color: var(--text); }
.sidebar {
    width: var(--sidebar-width); height: 100vh; background: var(--primary); color: white;
    position: fixed; left: 0; top: 0; z-index: 1000; transition: width .3s ease, transform .3s ease;
    display: flex; flex-direction: column; overflow: hidden;
}
.sidebar-header {
    height: 75px; min-height: 75px; padding: 0 22px; display: flex; align-items: center;
    gap: 13px; border-bottom: 1px solid rgba(255,255,255,.12); white-space: nowrap;
}
.logo {
    width: 38px; height: 38px; min-width: 38px; background: white; color: var(--primary);
    display: flex; align-items: center; justify-content: center; border-radius: 9px;
    font-size: 17px; font-weight: bold;
}
.logo-text h2 { font-size: 19px; letter-spacing: 1px; margin: 0; }
.logo-text p { font-size: 10px; color: #c8d8e8; margin-top: 3px; }
.sidebar-menu { padding: 0 12px 15px; flex: 1; overflow-y: auto; }
.menu-label { padding: 23px 12px 11px; font-size: 10px; color: #a9bfd4; letter-spacing: 1.4px; white-space: nowrap; }
.menu-link {
    display: flex; align-items: center; gap: 15px; padding: 12px; margin-bottom: 5px;
    color: #d8e5f1; text-decoration: none; border-radius: 7px; font-size: 13px;
    white-space: nowrap; transition: .2s;
}
.menu-link:hover, .menu-link.active { background: var(--primary-light); color: white; }
.menu-icon { width: 24px; min-width: 24px; text-align: center; font-size: 18px; }
.sidebar-footer { padding: 12px; border-top: 1px solid rgba(255,255,255,.12); }
.sidebar.collapsed { width: var(--sidebar-small); }
.sidebar.collapsed .logo-text, .sidebar.collapsed .menu-label, .sidebar.collapsed .menu-text { display: none; }
.sidebar.collapsed .sidebar-header { padding: 0 19px; }
.sidebar.collapsed .menu-link { justify-content: center; padding: 14px 8px; }
.sidebar.collapsed .sidebar-footer { padding: 12px; }
.main { margin-left: var(--sidebar-width); min-height: 100vh; transition: margin-left .3s ease; }
.main.expanded { margin-left: var(--sidebar-small); }
.topbar {
    height: 75px; background: white; border-bottom: 1px solid var(--border); display: flex;
    align-items: center; justify-content: space-between; padding: 0 30px; position: sticky;
    top: 0; z-index: 100;
}
.topbar-left { display: flex; align-items: center; gap: 16px; }
.toggle-btn { border: 0; background: transparent; color: #17365d; font-size: 23px; cursor: pointer; padding: 6px; }
.page-title { font-size: 17px; font-weight: bold; color: #17365d; }
.user-info { display: flex; flex-direction: column; text-align: right; gap: 4px; font-size: 13px; color: #17365d; }
.user-info span { font-size: 11px; color: #8190a5; }
.content { padding: 28px 30px; }
.container { max-width: 1250px; margin: 0 auto; padding: 0; }
.mobile-overlay { display: none; }
@media (max-width: 900px) {
    .sidebar { width: var(--sidebar-width); transform: translateX(-100%); }
    .sidebar.mobile-open { transform: translateX(0); }
    .main, .main.expanded { margin-left: 0; }
    .mobile-overlay.show { display: block; position: fixed; inset: 0; background: rgba(0,0,0,.35); z-index: 900; }
    .sidebar.collapsed { width: var(--sidebar-width); }
    .sidebar.collapsed .logo-text, .sidebar.collapsed .menu-label, .sidebar.collapsed .menu-text { display: block; }
    .topbar { padding: 0 15px; }
    .content { padding: 20px 15px; }
}

</style>
</head>

<body>

<aside class="sidebar" id="sidebar">
    <div class="sidebar-header">
        <div class="logo">OMP</div>
        <div class="logo-text">
            <h2>OMP SYSTEM</h2>
            <p>STOCK MANAGEMENT</p>
        </div>
    </div>

    <nav class="sidebar-menu">
        <?php foreach ($menuGroups as $groupName => $links): ?>
            <div class="menu-label"><?= h($groupName) ?></div>
            <?php foreach ($links as $link): ?>
                <a href="<?= h($link['url']) ?>"
                   class="menu-link <?= $link['title'] === 'Dashboard' ? 'active' : '' ?>"
                   title="<?= h($link['title']) ?>">
                    <span class="menu-icon"><?= h($link['icon']) ?></span>
                    <span class="menu-text"><?= h($link['title']) ?></span>
                </a>
            <?php endforeach; ?>
        <?php endforeach; ?>
    </nav>

    <div class="sidebar-footer">
        <a href="../auth/logout.php" class="menu-link" title="Logout">
            <span class="menu-icon">⇥</span>
            <span class="menu-text">Logout</span>
        </a>
    </div>
</aside>

<div class="mobile-overlay" id="overlay"></div>

<div class="main" id="main">
    <header class="topbar">
        <div class="topbar-left">
            <button class="toggle-btn" id="toggleBtn" type="button" aria-label="Toggle sidebar">☰</button>
            <div class="page-title">Storekeeper Dashboard</div>
        </div>
        <div class="topbar-right">
            <div class="user-info">
                <strong><?= h($fullName) ?></strong>
                <span>Storekeeper</span>
            </div>
        </div>
    </header>

    <div class="content">
        <main class="container">

    <div class="welcome">
        <div>
            <h2>Karibu, <?= h($fullName) ?></h2>
            <p>Storekeeper Dashboard — Ofisi ya Mtakwimu Pemba</p>
        </div>
        <p><?= date('d/m/Y') ?></p>
    </div>

    <?php if ($databaseError): ?>
        <div class="alert alert-error">
            Imeshindikana kupata baadhi ya taarifa kutoka database. Tafadhali wasiliana na Administrator.
        </div>
    <?php endif; ?>

    <div class="stat-grid">
        <a href="../admin/stock_out.php?tab=requests" class="stat-card warning" style="text-decoration:none; display:block;">

            <h3>Pending Staff Requests</h3>

            <div class="number">
                <?= number_format($stats['pending_requests']) ?>
            </div>

            <small style="color:#64748b; display:block; margin-top:8px;">
                Requests waiting for review
            </small>

        </a>
        <div class="stat-card success">
            <h3>Stock In Transactions</h3>
            <div class="number"><?= number_format($stats['stock_in']) ?></div>
        </div>

        <div class="stat-card">
            <h3>Stock Out Transactions</h3>
            <div class="number"><?= number_format($stats['stock_out']) ?></div>
        </div>

        <div class="stat-card">
            <h3>Stock Return Transactions</h3>
            <div class="number"><?= number_format($stats['stock_return']) ?></div>
        </div>

        <div class="stat-card">
            <h3>Stock Adjustments</h3>
            <div class="number"><?= number_format($stats['stock_adjustment']) ?></div>
        </div>

        <div class="stat-card">
            <h3>Total Available Quantity</h3>
            <div class="number"><?= qty($stats['total_balance']) ?></div>
        </div>

        <div class="stat-card warning">
            <h3>Low Stock Items</h3>
            <div class="number"><?= number_format($stats['low_stock']) ?></div>
        </div>

        <div class="stat-card warning">
            <h3>Out of Stock Items</h3>
            <div class="number"><?= number_format($stats['out_of_stock']) ?></div>
        </div>
    </div>

    <section class="card">
        <h3 class="section-title">Shughuli za Stoo</h3>

        <div class="quick-grid">
            <a class="quick-link"
                href="../admin/stock_out.php?tab=requests">

                    <span class="quick-icon">📋</span>

                    <span>
                        <strong>Staff Requests</strong>
                        <small>Review and process staff item requests</small>
                    </span>

           </a>

            <a class="quick-link" href="../admin/stock_in.php">
                <span class="quick-icon">📥</span>
                <span><strong>Stock In</strong><small>Ingiza bidhaa stoo</small></span>
            </a>

            <a class="quick-link" href="../admin/stock_out.php">
                <span class="quick-icon">📤</span>
                <span><strong>Stock Out</strong><small>Toa bidhaa stoo</small></span>
            </a>

            <a class="quick-link" href="../admin/stock_return.php">
                <span class="quick-icon">↩️</span>
                <span><strong>Stock Return</strong><small>Rejesha bidhaa</small></span>
            </a>

            <a class="quick-link" href="../admin/stock_adjustment.php">
                <span class="quick-icon">⚖️</span>
                <span><strong>Stock Adjustment</strong><small>Rekebisha salio</small></span>
            </a>

            <a class="quick-link" href="../admin/stock_balance.php">
                <span class="quick-icon">📦</span>
                <span><strong>Stock Balance</strong><small>Angalia salio la stoo</small></span>
            </a>

            <a class="quick-link" href="../admin/reports.php">
                <span class="quick-icon">📊</span>
                <span><strong>Reports</strong><small>Ripoti za stoo</small></span>
            </a>
        </div>
    </section>

    <section class="card">
        <h3 class="section-title">Miamala ya Hivi Karibuni</h3>

        <div class="table-wrapper">
            <table>
                <thead>
                    <tr>
                        <th>Transaction No.</th>
                        <th>Transaction Type</th>
                        <th>Date</th>
                        <th>Source</th>
                        <th>Total Quantity</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                <?php if ($recentTransactions): ?>
                    <?php foreach ($recentTransactions as $row): ?>
                        <tr>
                            <td><?= h($row['transaction_no']) ?></td>
                            <td><?= h($transactionLabels[$row['transaction_type']] ?? $row['transaction_type']) ?></td>
                            <td><?= h(date('d/m/Y', strtotime($row['transaction_date']))) ?></td>
                            <td><?= h($row['source_type']) ?></td>
                            <td><?= qty($row['total_quantity']) ?></td>
                            <td>
                                <?php if ($row['status'] === 'POSTED'): ?>
                                    <span class="status status-posted">Posted</span>
                                <?php else: ?>
                                    <span class="status status-draft">Draft</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="6" class="empty">Hakuna miamala iliyopatikana.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

</main>
          <footer class="footer">
            &copy; <?= date('Y') ?> OMP. All Rights Reserved.
        </footer>
    </div>
</div>

<script>
const sidebar = document.getElementById('sidebar');
const main = document.getElementById('main');
const toggleBtn = document.getElementById('toggleBtn');
const overlay = document.getElementById('overlay');

toggleBtn.addEventListener('click', function () {
    if (window.innerWidth <= 900) {
        sidebar.classList.toggle('mobile-open');
        overlay.classList.toggle('show');
    } else {
        sidebar.classList.toggle('collapsed');
        main.classList.toggle('expanded');
    }
});

overlay.addEventListener('click', function () {
    sidebar.classList.remove('mobile-open');
    overlay.classList.remove('show');
});

document.querySelectorAll('.sidebar-menu a').forEach(function (link) {
    link.addEventListener('click', function () {
        if (window.innerWidth <= 900) {
            sidebar.classList.remove('mobile-open');
            overlay.classList.remove('show');
        }
    });
});
</script>

</body>
</html>
