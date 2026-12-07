
<?php
session_start();

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/permissions.php';

omp_require_roles(['STAFF']);

date_default_timezone_set('Africa/Dar_es_Salaam');

function h($value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

$staffId = (int)($_SESSION['staff_id'] ?? 0);
$fullName = $_SESSION['full_name'] ?? 'Staff Member';

if ($staffId <= 0) {
    session_unset();
    session_destroy();
    header('Location: ../auth/login.php');
    exit;
}

$staff = null;
$pageError = '';

try {
    $stmt = $pdo->prepare("
        SELECT
            id,
            staff_no,
            full_name,
            department,
            position,
            phone,
            email,
            is_active,
            created_at
        FROM staff
        WHERE id = :staff_id
        LIMIT 1
    ");

    $stmt->execute([
        ':staff_id' => $staffId
    ]);

    $staff = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$staff) {
        session_unset();
        session_destroy();
        header('Location: ../auth/login.php');
        exit;
    }

    // Prevent inactive staff from continuing to use the portal.
    if ((int)$staff['is_active'] !== 1) {
        session_unset();
        session_destroy();
        header('Location: ../auth/login.php');
        exit;
    }

    $fullName = $staff['full_name'];

} catch (Throwable $e) {
    error_log('OMP Staff Profile Error: ' . $e->getMessage());
    $pageError = 'Unable to load your profile information. Please contact the Administrator.';
}

// Staff sidebar menu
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

<title>My Profile | OMP Stock Management</title>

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
    max-width: 1100px;
    margin: 0 auto;
}

.page-heading {
    margin-bottom: 22px;
}

.page-heading h2 {
    color: #17365d;
    margin: 0 0 7px;
    font-size: 22px;
}

.page-heading p {
    color: #64748b;
    font-size: 13px;
    margin: 0;
}

/* PROFILE HEADER */

.profile-header {
    background: white;
    padding: 25px;
    border-radius: 9px;
    box-shadow: 0 2px 9px rgba(0,0,0,.06);
    display: flex;
    align-items: center;
    gap: 20px;
    margin-bottom: 22px;
}

.profile-avatar {
    width: 75px;
    height: 75px;
    min-width: 75px;
    border-radius: 50%;
    background: #e8eef5;
    color: #17365d;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 30px;
    font-weight: bold;
}

.profile-header h3 {
    color: #17365d;
    margin: 0 0 7px;
    font-size: 20px;
}

.profile-header p {
    margin: 0;
    color: #64748b;
    font-size: 13px;
}

.status {
    display: inline-block;
    margin-top: 10px;
    padding: 6px 12px;
    border-radius: 20px;
    background: #e7f6ec;
    color: #198754;
    font-size: 11px;
    font-weight: bold;
}

/* PROFILE DETAILS */

.card {
    background: white;
    padding: 24px;
    border-radius: 9px;
    box-shadow: 0 2px 9px rgba(0,0,0,.06);
    margin-bottom: 22px;
}

.section-title {
    color: #17365d;
    font-size: 17px;
    margin: 0 0 20px;
    padding-bottom: 13px;
    border-bottom: 1px solid #e9eef4;
}

.profile-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 20px;
}

.profile-field {
    padding: 14px 15px;
    border: 1px solid #e7edf4;
    border-radius: 7px;
    background: #fbfcfe;
    min-width: 0;
}

.profile-field label {
    display: block;
    color: #8190a5;
    font-size: 11px;
    margin-bottom: 8px;
    text-transform: uppercase;
    letter-spacing: .5px;
}

.profile-field strong {
    display: block;
    color: #243447;
    font-size: 14px;
    overflow-wrap: anywhere;
}

.notice {
    background: #edf3f9;
    border: 1px solid #d6e2ef;
    color: #385574;
    border-radius: 7px;
    padding: 15px 17px;
    line-height: 1.6;
    font-size: 12px;
    margin-top: 20px;
}

.alert-error {
    background: #fff1f0;
    border: 1px solid #ffd2cf;
    color: #a12622;
    border-radius: 7px;
    padding: 15px;
}

/* RESPONSIVE */

.mobile-overlay {
    display: none;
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

    .topbar {
        padding: 0 15px;
    }

    .content {
        padding: 20px 15px;
    }
}

@media (max-width: 600px) {
    .profile-grid {
        grid-template-columns: 1fr;
    }

    .profile-header {
        padding: 18px;
    }

    .profile-avatar {
        width: 60px;
        height: 60px;
        min-width: 60px;
        font-size: 24px;
    }

    .card {
        padding: 17px;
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
                    class="menu-link <?= $link['title'] === 'My Profile' ? 'active' : '' ?>"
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
        <a href="../auth/logout.php" class="menu-link" title="Logout">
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
            >☰</button>

            <div class="page-title">
                My Profile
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

            <div class="page-heading">
                <h2>My Profile</h2>
                <p>View your personal and employment information registered in OMP.</p>
            </div>

            <?php if ($pageError !== ''): ?>

                <div class="alert-error">
                    <?= h($pageError) ?>
                </div>

            <?php elseif ($staff): ?>

                <!-- PROFILE HEADER -->

                <section class="profile-header">

                    <div class="profile-avatar">
                        <?= h(strtoupper(substr(trim($staff['full_name']), 0, 1))) ?>
                    </div>

                    <div>
                        <h3><?= h($staff['full_name']) ?></h3>

                        <p>
                            <?= h($staff['position'] ?: 'Position not provided') ?>
                            |
                            <?= h($staff['department'] ?: 'Department not provided') ?>
                        </p>

                        <span class="status">
                            ACTIVE ACCOUNT
                        </span>
                    </div>

                </section>

                <!-- PERSONAL INFORMATION -->

                <section class="card">

                    <h3 class="section-title">
                        Personal Information
                    </h3>

                    <div class="profile-grid">

                        <div class="profile-field">
                            <label>Staff ID</label>
                            <strong><?= h($staff['id']) ?></strong>
                        </div>

                        <div class="profile-field">
                            <label>Staff Number</label>
                            <strong>
                                <?= h($staff['staff_no'] ?: 'Not provided') ?>
                            </strong>
                        </div>

                        <div class="profile-field">
                            <label>Full Name</label>
                            <strong><?= h($staff['full_name']) ?></strong>
                        </div>

                        <div class="profile-field">
                            <label>Department</label>
                            <strong>
                                <?= h($staff['department'] ?: 'Not provided') ?>
                            </strong>
                        </div>

                        <div class="profile-field">
                            <label>Position</label>
                            <strong>
                                <?= h($staff['position'] ?: 'Not provided') ?>
                            </strong>
                        </div>

                        <div class="profile-field">
                            <label>Phone Number</label>
                            <strong>
                                <?= h($staff['phone'] ?: 'Not provided') ?>
                            </strong>
                        </div>

                        <div class="profile-field">
                            <label>Email Address</label>
                            <strong>
                                <?= h($staff['email'] ?: 'Not provided') ?>
                            </strong>
                        </div>

                        <div class="profile-field">
                            <label>Account Status</label>
                            <strong>Active</strong>
                        </div>

                        <div class="profile-field">
                            <label>Registered Date</label>
                            <strong>
                                <?= !empty($staff['created_at'])
                                    ? h(date('d M Y', strtotime($staff['created_at'])))
                                    : 'Not available' ?>
                            </strong>
                        </div>

                    </div>

                    <div class="notice">
                        <strong>Important:</strong>
                        This profile displays information registered by the
                        OMP Administrator. If any information is incorrect
                        or needs to be updated, please contact the Administrator.
                    </div>

                </section>

            <?php endif; ?>

        </main>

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
</script>

</body>
</html>
