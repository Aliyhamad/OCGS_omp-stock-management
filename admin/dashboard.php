
<?php
session_start();

require_once __DIR__ . '/../config/database.php';

// --------------------------------------------------
// SECURITY
// --------------------------------------------------

if (!isset($_SESSION['user_id'])) {
    header('Location: ../auth/login.php');
    exit;
}

if (($_SESSION['role'] ?? '') !== 'ADMIN') {
    http_response_code(403);
    exit('Access denied. You do not have permission to view this page.');
}

date_default_timezone_set('Africa/Dar_es_Salaam');

// --------------------------------------------------
// HELPER FUNCTIONS
// --------------------------------------------------

function h($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function numberValue($value) {
    return number_format((float)$value);
}

function quantityValue($value) {
    return number_format((float)$value, 3);
}

function displayDate($date) {
    return $date ? date('d/m/Y', strtotime($date)) : '-';
}

$fullName = $_SESSION['full_name'] ?? 'Administrator';
$email = $_SESSION['email'] ?? '';

// --------------------------------------------------
// DASHBOARD DATA
// --------------------------------------------------

$stats = [
    'categories' => 0,
    'units' => 0,
    'items' => 0,
    'staff' => 0,
    'projects' => 0,
    'oc_records' => 0,
    'users' => 0,

    'stock_in' => 0,
    'stock_out' => 0,
    'stock_return' => 0,
    'stock_adjustment' => 0,

    'pending_requests' => 0,

    'available_items' => 0,
    'low_stock' => 0,
    'out_of_stock' => 0,

    'total_balance' => 0,
    'draft_transactions' => 0,
    'posted_transactions' => 0
    
];

$recentTransactions = [];
$databaseError = false;

try {

    // ----------------------------------------------
    // MASTER DATA COUNTS
    // ----------------------------------------------

    $masterQueries = [
        'categories' => "SELECT COUNT(*) FROM categories",
        'units' => "SELECT COUNT(*) FROM units",
        'items' => "SELECT COUNT(*) FROM items",
        'staff' => "SELECT COUNT(*) FROM staff",
        'projects' => "SELECT COUNT(*) FROM projects",
        'oc_records' => "SELECT COUNT(*) FROM oc_records",
        'users' => "SELECT COUNT(*) FROM users"
    ];

    foreach ($masterQueries as $key => $sql) {
        $stats[$key] = (int)$pdo->query($sql)->fetchColumn();
    }

    // ----------------------------------------------
    // STOCK TRANSACTION COUNTS
    // POSTED TRANSACTIONS ONLY
    // ----------------------------------------------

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
        ",

        'draft_transactions' => "
            SELECT COUNT(*)
            FROM stock_transactions
            WHERE status = 'DRAFT'
        ",

        'posted_transactions' => "
            SELECT COUNT(*)
            FROM stock_transactions
            WHERE status = 'POSTED'
        ",
        
    ];

    foreach ($transactionQueries as $key => $sql) {
        $stats[$key] = (int)$pdo->query($sql)->fetchColumn();
    }

        // ----------------------------------------------
        // STAFF REQUEST COUNTS
        // ----------------------------------------------

        $requestSql = "
            SELECT COUNT(*)
            FROM stock_requests
            WHERE status = 'PENDING'
        ";

        $stats['pending_requests'] = (int)$pdo
            ->query($requestSql)
            ->fetchColumn();


    // ----------------------------------------------
    // STOCK BALANCE SUMMARY
    // ----------------------------------------------

    $balanceSql = "
        SELECT
            COUNT(*) AS total_items,

            COALESCE(SUM(balance), 0) AS total_balance,

            SUM(
                CASE
                    WHEN balance <= 0 THEN 1
                    ELSE 0
                END
            ) AS out_of_stock,

            SUM(
                CASE
                    WHEN balance > 0
                    AND balance <= minimum_stock
                    THEN 1
                    ELSE 0
                END
            ) AS low_stock,

            SUM(
                CASE
                    WHEN balance > minimum_stock
                    THEN 1
                    ELSE 0
                END
            ) AS available_items

        FROM (
            SELECT
                i.id,
                i.minimum_stock,

                COALESCE(
                    SUM(
                        CASE
                            WHEN st.movement = 'IN'
                            THEN sl.quantity

                            WHEN st.movement = 'OUT'
                            THEN -sl.quantity

                            ELSE 0
                        END
                    ),
                    0
                ) AS balance

            FROM items i

            LEFT JOIN stock_transaction_lines sl
                ON sl.item_id = i.id

            LEFT JOIN stock_transactions st
                ON st.id = sl.transaction_id
                AND st.status = 'POSTED'

            GROUP BY
                i.id,
                i.minimum_stock

        ) AS item_balances
    ";

    $balanceData = $pdo->query($balanceSql)->fetch(PDO::FETCH_ASSOC);

    if ($balanceData) {
        $stats['total_balance'] = (float)$balanceData['total_balance'];
        $stats['available_items'] = (int)$balanceData['available_items'];
        $stats['low_stock'] = (int)$balanceData['low_stock'];
        $stats['out_of_stock'] = (int)$balanceData['out_of_stock'];
    }

    // ----------------------------------------------
    // RECENT STOCK TRANSACTIONS
    // ----------------------------------------------

    $recentSql = "
        SELECT
            st.id,
            st.transaction_no,
            st.transaction_type,
            st.movement,
            st.transaction_date,
            st.source_type,
            st.status,
            st.issued_by,

            p.project_code,
            p.project_name,

            COUNT(sl.id) AS total_lines,

            GROUP_CONCAT(
                DISTINCT i.item_name
                ORDER BY i.item_name
                SEPARATOR ', '
            ) AS item_names

        FROM stock_transactions st

        LEFT JOIN stock_transaction_lines sl
            ON sl.transaction_id = st.id

        LEFT JOIN items i
            ON i.id = sl.item_id

        LEFT JOIN projects p
            ON p.id = st.project_id

        GROUP BY
            st.id,
            st.transaction_no,
            st.transaction_type,
            st.movement,
            st.transaction_date,
            st.source_type,
            st.status,
            st.issued_by,
            p.project_code,
            p.project_name

        ORDER BY st.created_at DESC, st.id DESC

        LIMIT 8
    ";

    $recentTransactions = $pdo->query($recentSql)->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {

    error_log('OMP Dashboard Error: ' . $e->getMessage());
    $databaseError = true;
}

// --------------------------------------------------
// MENU LINKS
// --------------------------------------------------

$menuGroups = [

    'MAIN MENU' => [
        [
            'title' => 'Dashboard',
            'url' => 'dashboard.php',
            'icon' => '▦'
        ],
        [
            'title' => 'Items Management',
            'url' => 'items.php',
            'icon' => '▣'
        ],
        [
            'title' => 'Categories',
            'url' => 'categories.php',
            'icon' => '▤'
        ],
        [
            'title' => 'Units',
            'url' => 'units.php',
            'icon' => '◫'
        ]
    ],

    'STOCK OPERATIONS' => [
        [
            'title' => 'Stock In',
            'url' => 'stock_in.php',
            'icon' => '↓'
        ],
        [
            'title' => 'Stock Out',
            'url' => 'stock_out.php',
            'icon' => '↑'
        ],
           [
        'title' => 'Staff Requests',
        'url' => 'stock_out.php?tab=requests',
        'icon' => '▤'
        ],
        [
            'title' => 'Stock Return',
            'url' => 'stock_return.php',
            'icon' => '↩'
        ],
        [
            'title' => 'Stock Adjustment',
            'url' => 'stock_adjustment.php',
            'icon' => '±'
        ],
        [
            'title' => 'Stock Balance',
            'url' => 'stock_balance.php',
            'icon' => '▥'
        ]
    ],

    'MANAGEMENT' => [
        [
            'title' => 'Staff Management',
            'url' => 'staff.php',
            'icon' => '♙'
        ],
        [
            'title' => 'Projects',
            'url' => 'projects.php',
            'icon' => '▧'
        ],
        [
            'title' => 'OC Records',
            'url' => 'oc_records.php',
            'icon' => '▦'
        ]
    ],

    'REPORTS' => [
        [
            'title' => 'Reports',
            'url' => 'reports.php',
            'icon' => '▥'
        ]
    ],
    
    'SYSTEM' => [
    [
        'title' => 'System Settings',
        'url' => 'settings.php',
        'icon' => '⚙'
    ]
]
];

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>OMP | Administrator Dashboard</title>

<style>

* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
    font-family: Arial, Helvetica, sans-serif;
}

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

body {
    background: var(--background);
    color: var(--text);
}

/* SIDEBAR */

.sidebar {
    width: var(--sidebar-width);
    height: 100vh;
    background: var(--primary);
    color: white;
    position: fixed;
    left: 0;
    top: 0;
    z-index: 1000;
    transition: width .3s ease, transform .3s ease;
    display: flex;
    flex-direction: column;
    overflow: hidden;
}

.sidebar-header {
    height: 75px;
    min-height: 75px;
    padding: 0 22px;
    display: flex;
    align-items: center;
    gap: 13px;
    border-bottom: 1px solid rgba(255,255,255,.12);
    white-space: nowrap;
}

.logo {
    width: 38px;
    height: 38px;
    min-width: 38px;
    background: white;
    color: var(--primary);
    display: flex;
    align-items: center;
    justify-content: center;
    border-radius: 9px;
    font-size: 17px;
    font-weight: bold;
}

.logo-text h2 {
    font-size: 19px;
    letter-spacing: 1px;
}

.logo-text p {
    font-size: 10px;
    color: #c8d8e8;
    margin-top: 3px;
}

.sidebar-menu {
    padding: 0 12px 15px;
    flex: 1;
    overflow-y: auto;
}

.menu-label {
    padding: 23px 12px 11px;
    font-size: 10px;
    color: #a9bfd4;
    letter-spacing: 1.4px;
    white-space: nowrap;
}

.menu-link {
    display: flex;
    align-items: center;
    gap: 15px;
    padding: 12px;
    margin-bottom: 5px;
    color: #d8e5f1;
    text-decoration: none;
    border-radius: 7px;
    font-size: 13px;
    white-space: nowrap;
    transition: .2s;
}

.menu-link:hover,
.menu-link.active {
    background: var(--primary-light);
    color: white;
}

.menu-icon {
    width: 24px;
    min-width: 24px;
    text-align: center;
    font-size: 18px;
}

.sidebar-footer {
    padding: 12px;
    border-top: 1px solid rgba(255,255,255,.12);
}

.sidebar.collapsed {
    width: var(--sidebar-small);
}

.sidebar.collapsed .logo-text,
.sidebar.collapsed .menu-label,
.sidebar.collapsed .menu-text {
    display: none;
}

.sidebar.collapsed .sidebar-header {
    padding: 0 19px;
}

.sidebar.collapsed .menu-link {
    justify-content: center;
    padding: 14px 8px;
}

.sidebar.collapsed .sidebar-footer {
    padding: 12px;
}

/* MAIN */

.main {
    margin-left: var(--sidebar-width);
    min-height: 100vh;
    transition: margin-left .3s ease;
}

.main.expanded {
    margin-left: var(--sidebar-small);
}

/* TOPBAR */

.topbar {
    height: 75px;
    background: white;
    border-bottom: 1px solid var(--border);
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 0 30px;
    position: sticky;
    top: 0;
    z-index: 100;
}

.topbar-left,
.topbar-right {
    display: flex;
    align-items: center;
    gap: 18px;
}

.toggle-btn {
    border: none;
    background: #f0f4f8;
    width: 40px;
    height: 40px;
    border-radius: 7px;
    cursor: pointer;
    font-size: 20px;
    color: var(--primary);
}

.toggle-btn:hover {
    background: #e2eaf3;
}

.page-title {
    font-size: 18px;
    font-weight: bold;
    color: var(--primary);
}

.user-info {
    text-align: right;
}

.user-info strong {
    display: block;
    font-size: 13px;
}

.user-info span {
    display: block;
    color: var(--muted);
    font-size: 11px;
    margin-top: 4px;
}

.user-avatar {
    width: 39px;
    height: 39px;
    border-radius: 50%;
    background: #e4edf6;
    color: var(--primary);
    display: flex;
    align-items: center;
    justify-content: center;
    font-weight: bold;
}

/* CONTENT */

.content {
    padding: 28px 30px;
    max-width: 1600px;
    margin: auto;
}

.welcome {
    margin-bottom: 25px;
}

.welcome h1 {
    font-size: 23px;
    margin-bottom: 8px;
    color: #1d3550;
}

.welcome p {
    color: var(--muted);
    font-size: 13px;
}

.section-heading {
    font-size: 16px;
    margin-bottom: 15px;
    color: #34495e;
}

/* STATISTICS */

.stats-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 16px;
    margin-bottom: 28px;
}

.stat-card {
    background: white;
    border: 1px solid var(--border);
    border-radius: 10px;
    padding: 18px;
    display: flex;
    align-items: center;
    gap: 14px;
    text-decoration: none;
    color: inherit;
    min-width: 0;
    transition: .2s;
}

.stat-card:hover {
    transform: translateY(-3px);
    box-shadow: 0 7px 20px rgba(20,50,80,.08);
}

.stat-icon {
    width: 45px;
    height: 45px;
    min-width: 45px;
    border-radius: 9px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 21px;
}

.stat-info {
    min-width: 0;
}

.stat-info span {
    display: block;
    font-size: 12px;
    color: var(--muted);
    margin-bottom: 6px;
}

.stat-info h3 {
    font-size: 23px;
    color: #253c54;
}

.blue {
    background: #e8f0fa;
    color: #245784;
}

.green {
    background: #e5f5ec;
    color: #198754;
}

.orange {
    background: #fff2df;
    color: #bd7915;
}

.red {
    background: #fde9e9;
    color: #c0392b;
}

.purple {
    background: #f0eafd;
    color: #7051b5;
}

.teal {
    background: #e2f5f3;
    color: #16877b;
}

/* MODULE CARDS */

.module-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 15px;
    margin-bottom: 28px;
}

.module-card {
    background: white;
    border: 1px solid var(--border);
    border-radius: 9px;
    padding: 18px;
    text-decoration: none;
    color: inherit;
    transition: .2s;
    display: block;
}

.module-card:hover {
    border-color: #b9cde0;
    transform: translateY(-3px);
    box-shadow: 0 7px 20px rgba(20,50,80,.06);
}

.module-icon {
    width: 40px;
    height: 40px;
    border-radius: 8px;
    background: #edf3f9;
    color: var(--primary);
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 21px;
    margin-bottom: 13px;
}

.module-card h3 {
    font-size: 14px;
    margin-bottom: 7px;
    color: #253c54;
}

.module-card p {
    font-size: 11px;
    color: var(--muted);
    line-height: 1.5;
}

/* STOCK STATUS */

.stock-status-grid {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 15px;
    margin-bottom: 28px;
}

.stock-status-card {
    background: white;
    border: 1px solid var(--border);
    border-radius: 9px;
    padding: 18px;
    text-decoration: none;
    color: inherit;
    display: block;
    transition: .2s;
}

.stock-status-card:hover {
    transform: translateY(-2px);
    box-shadow: 0 6px 18px rgba(20,50,80,.06);
}

.stock-status-card span {
    display: block;
    font-size: 12px;
    color: var(--muted);
    margin-bottom: 8px;
}

.stock-status-card h3 {
    font-size: 25px;
}

.stock-status-card p {
    font-size: 11px;
    margin-top: 7px;
    color: var(--muted);
}

/* RECENT TRANSACTIONS */

.panel {
    background: white;
    border: 1px solid var(--border);
    border-radius: 9px;
    padding: 20px;
    margin-bottom: 25px;
}

.panel-heading {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    margin-bottom: 16px;
    flex-wrap: wrap;
}

.panel-heading h2 {
    font-size: 16px;
    color: #34495e;
}

.view-all {
    color: var(--primary);
    text-decoration: none;
    font-size: 12px;
    font-weight: bold;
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
    padding: 12px 10px;
    border-bottom: 1px solid #edf0f4;
    text-align: left;
    font-size: 12px;
}

th {
    background: #f5f7fa;
    color: #526477;
    font-size: 11px;
}

tbody tr:hover {
    background: #f8fafc;
}

.status {
    display: inline-block;
    padding: 5px 9px;
    border-radius: 20px;
    font-size: 10px;
    font-weight: bold;
}

.status-posted {
    background: #e3f5e9;
    color: #18733c;
}

.status-draft {
    background: #fff3cd;
    color: #856404;
}

.status-void {
    background: #f8d7da;
    color: #842029;
}

.type-label {
    font-weight: bold;
    color: #34536f;
}

.empty-message {
    text-align: center;
    padding: 25px;
    color: var(--muted);
}

.error-message {
    background: #f8d7da;
    color: #721c24;
    padding: 13px;
    border-radius: 7px;
    margin-bottom: 20px;
    font-size: 13px;
}

/* FOOTER */

.footer {
    text-align: center;
    padding: 22px;
    color: #9aa7b6;
    font-size: 11px;
}

/* MOBILE */

.mobile-overlay {
    display: none;
}

@media (max-width: 1150px) {
    .stats-grid,
    .module-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}

@media (max-width: 900px) {

    .sidebar {
        width: var(--sidebar-width);
        transform: translateX(-100%);
    }

    .sidebar.mobile-open {
        transform: translateX(0);
    }

    .main,
    .main.expanded {
        margin-left: 0;
    }

    .mobile-overlay.show {
        display: block;
        position: fixed;
        inset: 0;
        background: rgba(0,0,0,.35);
        z-index: 900;
    }

    .sidebar.collapsed {
        width: var(--sidebar-width);
    }

    .sidebar.collapsed .logo-text,
    .sidebar.collapsed .menu-label,
    .sidebar.collapsed .menu-text {
        display: block;
    }
}

@media (max-width: 600px) {

    .stats-grid,
    .module-grid,
    .stock-status-grid {
        grid-template-columns: 1fr;
    }

    .content {
        padding: 20px 15px;
    }

    .topbar {
        padding: 0 15px;
    }

    .user-info {
        display: none;
    }

    .page-title {
        font-size: 14px;
    }

    .welcome h1 {
        font-size: 20px;
    }
}

</style>

</head>

<body>

<!-- SIDEBAR -->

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

            <div class="menu-label">
                <?= h($groupName) ?>
            </div>

            <?php foreach ($links as $link): ?>

                <a
                    href="<?= h($link['url']) ?>"
                    class="menu-link <?= $link['title'] === 'Dashboard' ? 'active' : '' ?>"
                    title="<?= h($link['title']) ?>"
                >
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

<!-- MAIN CONTENT -->

<div class="main" id="main">

    <header class="topbar">

        <div class="topbar-left">

            <button
                class="toggle-btn"
                id="toggleBtn"
                type="button"
                aria-label="Toggle sidebar"
            >
                ☰
            </button>

            <div class="page-title">
                Administrator Dashboard
            </div>

        </div>

        <div class="topbar-right">

            <div class="user-info">
                <strong><?= h($fullName) ?></strong>
                <span>Administrator</span>
            </div>

            <div class="user-avatar">
                <?= h(strtoupper(substr($fullName, 0, 1))) ?>
            </div>

        </div>

    </header>

    <main class="content">

        <section class="welcome">

            <h1>Welcome Back, <?= h($fullName) ?></h1>

            <p>
                OMP Stock Management System Overview |
                <?= date('d F Y') ?>
            </p>

        </section>

        <?php if ($databaseError): ?>

            <div class="error-message">
                Imeshindikana kupata baadhi ya taarifa za dashboard.
                Tafadhali hakikisha database imeunganishwa vizuri.
            </div>

        <?php endif; ?>

        <!-- MASTER DATA -->

        <h2 class="section-heading">
            System Records
        </h2>

        <section class="stats-grid">

            <a href="categories.php" class="stat-card">

                <div class="stat-icon blue">▤</div>

                <div class="stat-info">
                    <span>Categories</span>
                    <h3><?= numberValue($stats['categories']) ?></h3>
                </div>

            </a>

            <a href="units.php" class="stat-card">

                <div class="stat-icon purple">◫</div>

                <div class="stat-info">
                    <span>Units</span>
                    <h3><?= numberValue($stats['units']) ?></h3>
                </div>

            </a>

            <a href="items.php" class="stat-card">

                <div class="stat-icon blue">▣</div>

                <div class="stat-info">
                    <span>Registered Items</span>
                    <h3><?= numberValue($stats['items']) ?></h3>
                </div>

            </a>

            <a href="staff.php" class="stat-card">

                <div class="stat-icon teal">♙</div>

                <div class="stat-info">
                    <span>Registered Staff</span>
                    <h3><?= numberValue($stats['staff']) ?></h3>
                </div>

            </a>

            <a href="projects.php" class="stat-card">

                <div class="stat-icon purple">▧</div>

                <div class="stat-info">
                    <span>Projects</span>
                    <h3><?= numberValue($stats['projects']) ?></h3>
                </div>

            </a>

            <a href="oc_records.php" class="stat-card">

                <div class="stat-icon orange">▦</div>

                <div class="stat-info">
                    <span>OC Records</span>
                    <h3><?= numberValue($stats['oc_records']) ?></h3>
                </div>

            </a>

            <div class="stat-card">

                <div class="stat-icon blue">♧</div>

                <div class="stat-info">
                    <span>System Users</span>
                    <h3><?= numberValue($stats['users']) ?></h3>
                </div>

            </div>

            <a href="stock_balance.php" class="stat-card">

                <div class="stat-icon green">▥</div>

                <div class="stat-info">
                    <span>Total Available Quantity</span>
                    <h3><?= quantityValue($stats['total_balance']) ?></h3>
                </div>

            </a>

        </section>

        <!-- STOCK OPERATIONS -->

        <h2 class="section-heading">
            Stock Operations
        </h2>

        <section class="stats-grid">

            <a href="stock_in.php" class="stat-card">

                <div class="stat-icon green">↓</div>

                <div class="stat-info">
                    <span>Posted Stock In</span>
                    <h3><?= numberValue($stats['stock_in']) ?></h3>
                </div>

            </a>

            <a href="stock_out.php" class="stat-card">

                <div class="stat-icon orange">↑</div>

                <div class="stat-info">
                    <span>Posted Stock Out</span>
                    <h3><?= numberValue($stats['stock_out']) ?></h3>
                </div>

            </a>

                    <!-- STAFF REQUESTS -->
            <a href="stock_out.php?tab=requests" class="stat-card">
                <div class="stat-icon orange">▤</div>
                <div class="stat-info">
                    <span>Pending Staff Requests</span>
                    <h3><?= numberValue($stats['pending_requests']) ?></h3>
                </div>
            </a>

            <a href="stock_return.php" class="stat-card">

                <div class="stat-icon teal">↩</div>

                <div class="stat-info">
                    <span>Posted Stock Returns</span>
                    <h3><?= numberValue($stats['stock_return']) ?></h3>
                </div>

            </a>

            <a href="stock_adjustment.php" class="stat-card">

                <div class="stat-icon purple">±</div>

                <div class="stat-info">
                    <span>Posted Adjustments</span>
                    <h3><?= numberValue($stats['stock_adjustment']) ?></h3>
                </div>

            </a>

        </section>

        <!-- STOCK STATUS -->

        <h2 class="section-heading">
            Current Stock Status
        </h2>

        <section class="stock-status-grid">

            <a href="stock_balance.php" class="stock-status-card">

                <span>Available Items</span>

                <h3 style="color:#198754;">
                    <?= numberValue($stats['available_items']) ?>
                </h3>

                <p>Items above minimum stock level</p>

            </a>

            <a href="stock_balance.php" class="stock-status-card">

                <span>Low Stock Warning</span>

                <h3 style="color:#bd7915;">
                    <?= numberValue($stats['low_stock']) ?>
                </h3>

                <p>Items at or below minimum stock level</p>

            </a>

            <a href="stock_balance.php" class="stock-status-card">

                <span>Out of Stock</span>

                <h3 style="color:#c0392b;">
                    <?= numberValue($stats['out_of_stock']) ?>
                </h3>

                <p>Items with zero or negative balance</p>

            </a>

        </section>

        <!-- QUICK ACCESS -->

        <h2 class="section-heading">
            Quick Access
        </h2>

        <section class="module-grid">

            <a href="items.php" class="module-card">
                <div class="module-icon">▣</div>
                <h3>Items Management</h3>
                <p>Register and manage all stock items.</p>
            </a>

            <a href="stock_in.php" class="module-card">
                <div class="module-icon">↓</div>
                <h3>Stock In</h3>
                <p>Record received items and replenishments.</p>
            </a>

            <a href="stock_out.php" class="module-card">
                <div class="module-icon">↑</div>
                <h3>Stock Out</h3>
                <p>Record items issued to staff.</p>
            </a>

            <a href="stock_return.php" class="module-card">
                <div class="module-icon">↩</div>
                <h3>Stock Return</h3>
                <p>Record good and damaged returned items.</p>
            </a>

            <a href="stock_adjustment.php" class="module-card">
                <div class="module-icon">±</div>
                <h3>Stock Adjustment</h3>
                <p>Correct stock differences and quantities.</p>
            </a>

            <a href="stock_balance.php" class="module-card">
                <div class="module-icon">▥</div>
                <h3>Stock Balance</h3>
                <p>View current stock quantities and status.</p>
            </a>

            <a href="staff.php" class="module-card">
                <div class="module-icon">♙</div>
                <h3>Staff Management</h3>
                <p>Manage registered staff information.</p>
            </a>

            <a href="reports.php" class="module-card">
                <div class="module-icon">▤</div>
                <h3>Reports</h3>
                <p>Generate and export stock reports.</p>
            </a>

        </section>

        <!-- RECENT TRANSACTIONS -->

        <section class="panel">

            <div class="panel-heading">

                <h2>Recent Stock Transactions</h2>

                <a href="reports.php" class="view-all">
                    View Reports →
                </a>

            </div>

            <div class="table-wrapper">

                <table>

                    <thead>
                        <tr>
                            <th>Transaction No.</th>
                            <th>Date</th>
                            <th>Type</th>
                            <th>Movement</th>
                            <th>Items</th>
                            <th>Source</th>
                            <th>Project</th>
                            <th>Status</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php if (!empty($recentTransactions)): ?>

                        <?php foreach ($recentTransactions as $transaction): ?>

                            <?php
                                $statusClass = 'status-draft';

                                if ($transaction['status'] === 'POSTED') {
                                    $statusClass = 'status-posted';
                                } elseif ($transaction['status'] === 'VOID') {
                                    $statusClass = 'status-void';
                                }
                            ?>

                            <tr>

                                <td>
                                    <strong>
                                        <?= h($transaction['transaction_no']) ?>
                                    </strong>
                                </td>

                                <td>
                                    <?= h(displayDate($transaction['transaction_date'])) ?>
                                </td>

                                <td class="type-label">
                                    <?= h($transaction['transaction_type']) ?>
                                </td>

                                <td>
                                    <?= h($transaction['movement']) ?>
                                </td>

                                <td>
                                    <?= numberValue($transaction['total_lines']) ?>
                                    item(s)
                                </td>

                                <td>
                                    <?= h($transaction['source_type'] ?: '-') ?>
                                </td>

                                <td>
                                    <?= h(
                                        $transaction['project_code']
                                        ? $transaction['project_code'] . ' - ' .
                                          $transaction['project_name']
                                        : '-'
                                    ) ?>
                                </td>

                                <td>
                                    <span class="status <?= $statusClass ?>">
                                        <?= h($transaction['status']) ?>
                                    </span>
                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <tr>
                            <td colspan="8" class="empty-message">
                                Hakuna transaction zilizopatikana.
                            </td>
                        </tr>

                    <?php endif; ?>

                    </tbody>

                </table>

            </div>

        </section>

        <!-- SYSTEM SUMMARY -->

        <section class="panel">

            <div class="panel-heading">
                <h2>System Transaction Summary</h2>
            </div>

            <div class="stats-grid" style="margin-bottom:0;">

                <div class="stat-card">

                    <div class="stat-icon green">✓</div>

                    <div class="stat-info">
                        <span>Posted Transactions</span>
                        <h3><?= numberValue($stats['posted_transactions']) ?></h3>
                    </div>

                </div>

                <div class="stat-card">

                    <div class="stat-icon orange">◷</div>

                    <div class="stat-info">
                        <span>Draft Transactions</span>
                        <h3><?= numberValue($stats['draft_transactions']) ?></h3>
                    </div>

                </div>

            </div>

        </section>

        <section class="panel">

            <h2 style="font-size:14px; color:#153e63; margin-bottom:8px;">
                OMP Stock Management System
            </h2>

            <p style="font-size:12px; color:#8190a5; line-height:1.7;">
                Official Stock Management System for the Office of the
                Chief Government Statistician - Pemba.
            </p>

        </section>

    </main>

    <footer class="footer">
        &copy; <?= date('Y') ?> OMP. All Rights Reserved.
    </footer>

</div>

<script>

// SIDEBAR CONTROLS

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

// CLOSE MOBILE SIDEBAR AFTER NAVIGATION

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
