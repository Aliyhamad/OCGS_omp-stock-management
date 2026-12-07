<?php
session_start();

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/permissions.php';

omp_require_roles(['STAFF']);

date_default_timezone_set('Africa/Dar_es_Salaam');

function h($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function qty($value) {
    return number_format((float)$value, 3);
}

$fullName = $_SESSION['full_name'] ?? 'Staff Member';
$staffId = (int)($_SESSION['staff_id'] ?? 0);

if ($staffId <= 0) {
    session_unset();
    session_destroy();
    header('Location: ../auth/login.php');
    exit;
}

$staff = null;

$stats = [
    'issue_transactions' => 0,
    'issued_lines' => 0,
    'total_quantity_issued' => 0
];

$recentIssues = [];
$databaseError = false;

try {

    // Get logged-in Staff information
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
        ':staff_id' => $staffId
    ]);

    $staff = $staffStmt->fetch(PDO::FETCH_ASSOC);

    if (!$staff) {
        session_unset();
        session_destroy();

        header('Location: ../auth/login.php');
        exit;
    }

    $fullName = $staff['full_name'];

    /*
     * Staff statistics:
     * Only transactions and quantities issued to this Staff member.
     * No general stock balance is calculated or displayed.
     */

    $statsStmt = $pdo->prepare("
        SELECT
            COUNT(DISTINCT st.id) AS issue_transactions,
            COUNT(sl.id) AS issued_lines,
            COALESCE(SUM(sl.quantity), 0) AS total_quantity_issued
        FROM stock_transaction_lines sl
        INNER JOIN stock_transactions st
            ON st.id = sl.transaction_id
        WHERE sl.issued_to_staff_id = :staff_id
          AND st.transaction_type = 'ISSUE'
          AND st.movement = 'OUT'
          AND st.status = 'POSTED'
    ");

    $statsStmt->execute([
        ':staff_id' => $staffId
    ]);

    $statsData = $statsStmt->fetch(PDO::FETCH_ASSOC);

    if ($statsData) {
        $stats['issue_transactions'] =
            (int)$statsData['issue_transactions'];

        $stats['issued_lines'] =
            (int)$statsData['issued_lines'];

        $stats['total_quantity_issued'] =
            (float)$statsData['total_quantity_issued'];
    }

    // Recent items issued to this Staff member only
    $recentStmt = $pdo->prepare("
        SELECT
            st.transaction_no,
            st.transaction_date,
            i.item_code,
            i.item_name,
            u.abbreviation,
            sl.quantity
        FROM stock_transaction_lines sl
        INNER JOIN stock_transactions st
            ON st.id = sl.transaction_id
        INNER JOIN items i
            ON i.id = sl.item_id
        LEFT JOIN units u
            ON u.id = i.unit_id
        WHERE sl.issued_to_staff_id = :staff_id
          AND st.transaction_type = 'ISSUE'
          AND st.movement = 'OUT'
          AND st.status = 'POSTED'
        ORDER BY st.transaction_date DESC, st.id DESC, sl.id DESC
        LIMIT 8
    ");

    $recentStmt->execute([
        ':staff_id' => $staffId
    ]);

    $recentIssues = $recentStmt->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $e) {

    error_log('OMP Staff Dashboard Error: ' . $e->getMessage());

    $databaseError = true;
}


// Staff-only sidebar menu
$menuGroups = [

    'MAIN MENU' => [
        [
            'title' => 'Dashboard',
            'url' => 'staff_dashboard.php',
            'icon' => '▦'
        ],
    ],

    'STAFF SERVICES' => [
        [
            'title' => 'Request Items',
            'url' => 'request_items.php',
            'icon' => '＋'
        ],
        [
            'title' => 'My Requests',
            'url' => 'my_requests.php',
            'icon' => '▤'
        ],
        [
            'title' => 'My Issue History',
            'url' => '../admin/issue_history.php',
            'icon' => '↗'
        ],
        [
            'title' => 'My Profile',
            'url' => 'profile.php',
            'icon' => '♙'
        ],
    ]

];

?>

<!DOCTYPE html>
<html lang="en">

<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>OMP | Staff Dashboard</title>

<style>
* {
    box-sizing: border-box;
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
    margin: 0;
    font-family: Arial, Helvetica, sans-serif;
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
    margin: 0;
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

/* COLLAPSED SIDEBAR */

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

/* MAIN CONTENT */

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

.topbar-left {
    display: flex;
    align-items: center;
    gap: 16px;
}

.toggle-btn {
    border: 0;
    background: transparent;

    color: #17365d;

    font-size: 23px;
    cursor: pointer;

    padding: 6px;
}

.page-title {
    font-size: 17px;
    font-weight: bold;
    color: #17365d;
}

.user-info {
    display: flex;
    flex-direction: column;

    text-align: right;
    gap: 4px;

    font-size: 13px;
    color: #17365d;
}

.user-info span {
    font-size: 11px;
    color: #8190a5;
}

/* CONTENT */

.content {
    padding: 28px 30px;
}

.container {
    max-width: 1250px;
    margin: 0 auto;
    padding: 0;
}

.welcome {
    display: flex;
    justify-content: space-between;
    align-items: center;

    flex-wrap: wrap;
    gap: 12px;

    margin-bottom: 22px;
}

.welcome h2 {
    margin: 0 0 7px;
    color: #17365d;
}

.welcome p {
    margin: 0;
    color: #64748b;
    font-size: 14px;
}

/* STATISTICS */

.stat-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));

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

.stat-card.success {
    border-left-color: #198754;
}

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

/* CARDS */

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

/* QUICK LINKS */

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

    background: white;

    transition: background .15s, border-color .15s;
}

.quick-link:hover {
    background: #f1f5f9;
    border-color: #b8c7d9;
}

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

.quick-link strong {
    display: block;
    margin-bottom: 5px;
    font-size: 14px;
}

.quick-link small {
    color: #64748b;
    font-size: 12px;
}

/* TABLE */

.table-wrapper {
    width: 100%;
    overflow-x: auto;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 650px;
}

th,
td {
    padding: 12px;

    border-bottom: 1px solid #e9ecef;

    text-align: left;
    font-size: 13px;
}

th {
    background: #f1f4f8;
    color: #17365d;
}

.empty {
    text-align: center;
    padding: 25px;
    color: #777;
}

/* ERROR */

.alert {
    padding: 13px 16px;
    border-radius: 5px;
    margin-bottom: 18px;
}

.alert-error {
    background: #f8d7da;
    color: #842029;
}

/* RESPONSIVE */

.mobile-overlay {
    display: none;
}

@media (max-width: 900px) {

    .stat-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    .quick-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }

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

    .topbar {
        padding: 0 15px;
    }

    .content {
        padding: 20px 15px;
    }
}

@media (max-width: 600px) {

    .stat-grid,
    .quick-grid {
        grid-template-columns: 1fr;
    }

    .card {
        padding: 15px;
    }

   
}
 /* FOOTER */

.footer {
    text-align: center;
    padding: 22px;
    color: #9aa7b6;
    font-size: 11px;
}
</style>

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

                    <span class="menu-icon">
                        <?= h($link['icon']) ?>
                    </span>

                    <span class="menu-text">
                        <?= h($link['title']) ?>
                    </span>

                </a>

            <?php endforeach; ?>

        <?php endforeach; ?>

    </nav>

    <div class="sidebar-footer">

        <a
            href="../auth/logout.php"
            class="menu-link"
            title="Logout"
        >

            <span class="menu-icon">⇥</span>

            <span class="menu-text">Logout</span>

        </a>

    </div>

</aside>

<div class="mobile-overlay" id="overlay"></div>


<!-- MAIN -->

<div class="main" id="main">

    <!-- TOPBAR -->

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
                Staff Dashboard
            </div>

        </div>

        <div class="user-info">

            <strong><?= h($fullName) ?></strong>

            <span>Staff</span>

        </div>

    </header>


    <!-- CONTENT -->

    <div class="content">

        <main class="container">

            <!-- WELCOME -->

            <div class="welcome">

                <div>

                    <h2>
                        Karibu, <?= h($fullName) ?>
                    </h2>

                    <p>
                        Staff Dashboard — Ofisi ya Mtakwimu Pemba
                    </p>

                </div>

                <p>
                    <?= date('d/m/Y') ?>
                </p>

            </div>


            <?php if ($databaseError): ?>

                <div class="alert alert-error">

                    Imeshindikana kupata baadhi ya taarifa kutoka database.
                    Tafadhali wasiliana na Administrator.

                </div>

            <?php else: ?>


                <!-- STAFF STATISTICS -->

                <div class="stat-grid">

                    <div class="stat-card success">

                        <h3>My Issue Transactions</h3>

                        <div class="number">
                            <?= number_format($stats['issue_transactions']) ?>
                        </div>

                    </div>


                    <div class="stat-card">

                        <h3>Items Issued to Me</h3>

                        <div class="number">
                            <?= number_format($stats['issued_lines']) ?>
                        </div>

                    </div>


                    <div class="stat-card">

                        <h3>Total Quantity Issued to Me</h3>

                        <div class="number">
                            <?= qty($stats['total_quantity_issued']) ?>
                        </div>

                    </div>

                </div>


                <!-- STAFF SERVICES -->

                <section class="card">

                    <h3 class="section-title">
                        Staff Services
                    </h3>

                    <div class="quick-grid">

                        <a
                            class="quick-link"
                            href="request_items.php"
                        >

                            <span class="quick-icon">
                                📝
                            </span>

                            <span>
                                <strong>Request Items</strong>
                                <small>Submit a request for office items</small>
                            </span>

                        </a>


                        <a
                            class="quick-link"
                            href="my_requests.php"
                        >

                            <span class="quick-icon">
                                📋
                            </span>

                            <span>
                                <strong>My Requests</strong>
                                <small>View your requests and their status</small>
                            </span>

                        </a>


                        <a
                            class="quick-link"
                            href="../admin/issue_history.php"
                        >

                            <span class="quick-icon">
                                📦
                            </span>

                            <span>
                                <strong>My Issue History</strong>
                                <small>View items issued to you</small>
                            </span>

                        </a>


                        <a
                            class="quick-link"
                            href="profile.php"
                        >

                            <span class="quick-icon">
                                👤
                            </span>

                            <span>
                                <strong>My Profile</strong>
                                <small>View your staff information</small>
                            </span>

                        </a>

                    </div>

                </section>


                <!-- RECENT ITEMS ISSUED TO THIS STAFF -->

                <section class="card">

                    <h3 class="section-title">
                        My Recent Issued Items
                    </h3>

                    <div class="table-wrapper">

                        <table>

                            <thead>

                                <tr>
                                    <th>Transaction No.</th>
                                    <th>Date</th>
                                    <th>Item Code</th>
                                    <th>Item Name</th>
                                    <th>Quantity Issued</th>
                                </tr>

                            </thead>

                            <tbody>

                            <?php if ($recentIssues): ?>

                                <?php foreach ($recentIssues as $row): ?>

                                    <tr>

                                        <td>
                                            <?= h($row['transaction_no']) ?>
                                        </td>

                                        <td>
                                            <?= h(date(
                                                'd/m/Y',
                                                strtotime($row['transaction_date'])
                                            )) ?>
                                        </td>

                                        <td>
                                            <?= h($row['item_code']) ?>
                                        </td>

                                        <td>
                                            <?= h($row['item_name']) ?>
                                        </td>

                                        <td>
                                            <?= qty($row['quantity']) ?>
                                            <?= h($row['abbreviation']) ?>
                                        </td>

                                    </tr>

                                <?php endforeach; ?>

                            <?php else: ?>

                                <tr>

                                    <td colspan="5" class="empty">
                                        No items have been issued to you yet.
                                    </td>

                                </tr>

                            <?php endif; ?>

                            </tbody>

                        </table>

                    </div>

                </section>

            <?php endif; ?>

        </main>

        <footer class="footer">
            &copy; <?= date('Y') ?> OMP. All Rights Reserved.
        </footer>

    </div>

</div>


<!-- SIDEBAR SCRIPT -->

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