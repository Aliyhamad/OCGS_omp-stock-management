
<?php
session_start();

require_once __DIR__ . '/../config/database.php';

// Authentication and authorization
if (!isset($_SESSION['user_id'])) {
    header('Location: ../auth/login.php');
    exit;
}

if (($_SESSION['role'] ?? '') !== 'ADMIN') {
    http_response_code(403);
    exit('Access denied. Administrator permission is required.');
}

// CSRF protection
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

$message = '';
$messageType = 'error';

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (
        !isset($_POST['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])
    ) {
        exit('Invalid request. Please refresh the page and try again.');
    }

    $action = $_POST['action'] ?? '';

    // ADD OR UPDATE STAFF
    if ($action === 'save') {

        $id = (int)($_POST['id'] ?? 0);
        $staff_no = trim($_POST['staff_no'] ?? '');
        $full_name = trim($_POST['full_name'] ?? '');
        $department = trim($_POST['department'] ?? '');
        $position = trim($_POST['position'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $is_active = $_POST['is_active'] ?? '';

        if (
            $full_name === '' ||
            $department === '' ||
            $position === '' ||
            $phone === '' ||
            $email === '' ||
            !in_array($is_active, ['0', '1'], true)
        ) {
            $message = 'Please fill in all required fields.';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $message = 'Please enter a valid email address.';
        } else {
            try {
                // Check duplicate Staff Number when supplied
                if ($staff_no !== '') {
                    $check = $pdo->prepare(
                        "SELECT id FROM staff
                         WHERE staff_no = :staff_no AND id != :id
                         LIMIT 1"
                    );
                    $check->execute([
                        ':staff_no' => $staff_no,
                        ':id' => $id
                    ]);

                    if ($check->fetch()) {
                        throw new Exception('This Staff Number is already registered.');
                    }
                }

                // Check duplicate email
                $checkEmail = $pdo->prepare(
                    "SELECT id FROM staff
                     WHERE email = :email AND id != :id
                     LIMIT 1"
                );
                $checkEmail->execute([
                    ':email' => $email,
                    ':id' => $id
                ]);

                if ($checkEmail->fetch()) {
                    throw new Exception('This email address is already registered.');
                }

                if ($id > 0) {
                    // UPDATE
                    $stmt = $pdo->prepare(
                        "UPDATE staff SET
                            staff_no = :staff_no,
                            full_name = :full_name,
                            department = :department,
                            position = :position,
                            phone = :phone,
                            email = :email,
                            is_active = :is_active
                         WHERE id = :id"
                    );

                    $stmt->execute([
                        ':staff_no' => $staff_no !== '' ? $staff_no : null,
                        ':full_name' => $full_name,
                        ':department' => $department,
                        ':position' => $position,
                        ':phone' => $phone,
                        ':email' => $email,
                        ':is_active' => (int)$is_active,
                        ':id' => $id
                    ]);

                    header('Location: staff.php?success=updated');
                    exit;

                } else {
                    // INSERT
                    $stmt = $pdo->prepare(
                        "INSERT INTO staff
                            (staff_no, full_name, department, position,
                             phone, email, is_active)
                         VALUES
                            (:staff_no, :full_name, :department, :position,
                             :phone, :email, :is_active)"
                    );

                    $stmt->execute([
                        ':staff_no' => $staff_no !== '' ? $staff_no : null,
                        ':full_name' => $full_name,
                        ':department' => $department,
                        ':position' => $position,
                        ':phone' => $phone,
                        ':email' => $email,
                        ':is_active' => (int)$is_active
                    ]);

                    header('Location: staff.php?success=added');
                    exit;
                }

            } catch (Exception $ex) {
                $message = $ex->getMessage();
            } catch (PDOException $ex) {
                error_log($ex->getMessage());
                $message = 'Unable to save staff details. Please check the information and try again.';
            }
        }
    }

    // DELETE STAFF
    if ($action === 'delete') {
        $deleteId = (int)($_POST['id'] ?? 0);

        if ($deleteId > 0) {
            try {
                $stmt = $pdo->prepare("DELETE FROM staff WHERE id = ?");
                $stmt->execute([$deleteId]);

                header('Location: staff.php?success=deleted');
                exit;

            } catch (PDOException $ex) {
                error_log($ex->getMessage());
                $message = 'This staff member cannot be deleted because the record may be linked to existing stock transactions.';
            }
        }
    }
}

// Success messages
if (isset($_GET['success'])) {
    $successMessages = [
        'added' => 'Staff member registered successfully.',
        'updated' => 'Staff details updated successfully.',
        'deleted' => 'Staff member deleted successfully.'
    ];

    if (isset($successMessages[$_GET['success']])) {
        $message = $successMessages[$_GET['success']];
        $messageType = 'success';
    }
}

// Search
$search = trim($_GET['search'] ?? '');

// Form mode
$mode = $_GET['mode'] ?? '';
$editStaff = null;

if ($mode === 'edit') {
    $editId = (int)($_GET['id'] ?? 0);

    $stmt = $pdo->prepare("SELECT * FROM staff WHERE id = ?");
    $stmt->execute([$editId]);
    $editStaff = $stmt->fetch();

    if (!$editStaff) {
        header('Location: staff.php');
        exit;
    }
}

// Load staff list
if ($search !== '') {
    $stmt = $pdo->prepare(
        "SELECT * FROM staff
         WHERE staff_no LIKE :search
            OR full_name LIKE :search
            OR department LIKE :search
            OR position LIKE :search
         ORDER BY id DESC"
    );
    $stmt->execute([':search' => '%' . $search . '%']);
} else {
    $stmt = $pdo->query("SELECT * FROM staff ORDER BY id DESC");
}

$staffList = $stmt->fetchAll();

// Form values
$formStaff = $editStaff ?: [
    'id' => '',
    'staff_no' => '',
    'full_name' => '',
    'department' => '',
    'position' => '',
    'phone' => '',
    'email' => '',
    'is_active' => '1'
];

// Preserve submitted values after validation errors
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save' && $message !== '') {
    $formStaff = [
        'id' => $_POST['id'] ?? '',
        'staff_no' => $_POST['staff_no'] ?? '',
        'full_name' => $_POST['full_name'] ?? '',
        'department' => $_POST['department'] ?? '',
        'position' => $_POST['position'] ?? '',
        'phone' => $_POST['phone'] ?? '',
        'email' => $_POST['email'] ?? '',
        'is_active' => $_POST['is_active'] ?? '1'
    ];
    $mode = !empty($formStaff['id']) ? 'edit' : 'add';
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>OMP | Staff Management</title>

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
            padding: 17px 30px;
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
            align-items: center;
        }

        .top-links a {
            color: white;
            text-decoration: none;
            font-size: 14px;
        }

        .top-links a:hover {
            text-decoration: underline;
        }

        .container {
            max-width: 1200px;
            margin: 28px auto;
            padding: 0 20px;
        }

        .back-link {
            display: inline-block;
            color: #17365d;
            text-decoration: none;
            font-weight: bold;
            margin-bottom: 20px;
        }

        .back-link:hover {
            text-decoration: underline;
        }

        .page-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
            margin-bottom: 20px;
        }

        .page-heading h2 {
            margin: 0;
            color: #17365d;
        }

        .card {
            background: white;
            padding: 22px;
            border-radius: 8px;
            box-shadow: 0 2px 9px rgba(0,0,0,0.07);
            margin-bottom: 22px;
        }

        .btn {
            display: inline-block;
            padding: 10px 16px;
            border: none;
            border-radius: 5px;
            text-decoration: none;
            cursor: pointer;
            font-size: 14px;
            font-weight: bold;
        }

        .btn-primary {
            background: #17365d;
            color: white;
        }

        .btn-primary:hover {
            background: #0f2744;
        }

        .btn-secondary {
            background: #6c757d;
            color: white;
        }

        .btn-success {
            background: #198754;
            color: white;
        }

        .search-form {
            display: flex;
            gap: 10px;
            margin-bottom: 18px;
            flex-wrap: wrap;
        }

        .search-form input {
            flex: 1;
            min-width: 200px;
        }

        input, select {
            width: 100%;
            padding: 11px;
            border: 1px solid #ced4da;
            border-radius: 5px;
            font-size: 14px;
            background: white;
        }

        label {
            display: block;
            font-weight: bold;
            margin-bottom: 7px;
            font-size: 14px;
        }

        .form-group {
            margin-bottom: 17px;
        }

        .required {
            color: #dc3545;
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 0 20px;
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
            padding: 13px 12px;
            border-bottom: 1px solid #e9ecef;
            text-align: left;
            font-size: 14px;
        }

        th {
            background: #f1f4f8;
            color: #17365d;
            font-weight: bold;
        }

        tr:hover td {
            background: #fafbfc;
        }

        .status {
            display: inline-block;
            padding: 5px 10px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: bold;
        }

        .active {
            background: #d1e7dd;
            color: #0f5132;
        }

        .inactive {
            background: #f8d7da;
            color: #842029;
        }

        .action-links {
            display: flex;
            gap: 8px;
            align-items: center;
        }

        .icon-btn {
            border: none;
            cursor: pointer;
            padding: 7px 9px;
            border-radius: 5px;
            font-size: 16px;
            text-decoration: none;
            display: inline-block;
        }

        .edit-btn {
            background: #fff3cd;
            color: #856404;
        }

        .delete-btn {
            background: #f8d7da;
            color: #842029;
        }

        .alert {
            padding: 13px 16px;
            border-radius: 5px;
            margin-bottom: 18px;
        }

        .alert-success {
            background: #d1e7dd;
            color: #0f5132;
        }

        .alert-error {
            background: #f8d7da;
            color: #842029;
        }

        .form-actions {
            display: flex;
            gap: 10px;
            margin-top: 8px;
        }

        .empty {
            text-align: center;
            padding: 25px;
            color: #777;
        }

        @media (max-width: 650px) {
            .top-bar {
                padding: 15px;
            }

            .container {
                padding: 0 12px;
            }

            .form-grid {
                grid-template-columns: 1fr;
            }

            .card {
                padding: 15px;
            }
        }
    </style>
</head>

<body>

<header class="top-bar">
    <h2>OMP | Staff Management</h2>

    <div class="top-links">
    <?php if (!in_array($mode, ['add', 'edit', 'view'], true)): ?>
        <a href="<?= strtoupper($_SESSION['role'] ?? $_SESSION['role_name'] ?? '') === 'STOREKEEPER'
            ? '../storekeeper/dashboard.php'
            : 'dashboard.php' ?>">Dashboard</a>
    <?php else: ?>
        <a href="stock_in.php">Back to List</a>
    <?php endif; ?>

    <a href="../auth/logout.php">Logout</a>
</div>
</header>

<div class="container">

    <?php if (in_array($mode, ['add', 'edit', 'view'], true)): ?>

    <a class="back-link" href="stock_in.php">
        ← Back to List
    </a>

    <?php else: ?>

        <a class="back-link" href="<?= strtoupper($_SESSION['role'] ?? $_SESSION['role_name'] ?? '') === 'STOREKEEPER'
            ? '../storekeeper/dashboard.php'
            : 'dashboard.php' ?>">
            ← Back to Dashboard
        </a>

    <?php endif; ?>
    <?php if ($message !== ''): ?>
        <div class="alert <?= $messageType === 'success' ? 'alert-success' : 'alert-error' ?>">
            <?= e($message) ?>
        </div>
    <?php endif; ?>

    <?php if ($mode === 'add' || $mode === 'edit'): ?>

        <div class="page-heading">
            <h2><?= $mode === 'edit' ? 'Edit Staff' : 'Add New Staff' ?></h2>
        </div>

        <div class="card">

            <form method="POST" action="staff.php">
                <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                <input type="hidden" name="action" value="save">
                <input type="hidden" name="id" value="<?= e($formStaff['id']) ?>">

                <div class="form-grid">

                    <div class="form-group">
                        <label>Staff Number</label>
                        <input
                            type="text"
                            name="staff_no"
                            value="<?= e($formStaff['staff_no']) ?>"
                            placeholder="Enter Staff Number (Optional)"
                        >
                    </div>

                    <div class="form-group">
                        <label>Full Name <span class="required">*</span></label>
                        <input
                            type="text"
                            name="full_name"
                            value="<?= e($formStaff['full_name']) ?>"
                            placeholder="Enter full name"
                            required
                        >
                    </div>

                    <div class="form-group">
                        <label>Department <span class="required">*</span></label>
                        <input
                            type="text"
                            name="department"
                            value="<?= e($formStaff['department']) ?>"
                            placeholder="Enter department"
                            required
                        >
                    </div>

                    <div class="form-group">
                        <label>Position <span class="required">*</span></label>
                        <input
                            type="text"
                            name="position"
                            value="<?= e($formStaff['position']) ?>"
                            placeholder="Enter position"
                            required
                        >
                    </div>

                    <div class="form-group">
                        <label>Phone <span class="required">*</span></label>
                        <input
                            type="tel"
                            name="phone"
                            value="<?= e($formStaff['phone']) ?>"
                            placeholder="Enter phone number"
                            required
                        >
                    </div>

                    <div class="form-group">
                        <label>Email <span class="required">*</span></label>
                        <input
                            type="email"
                            name="email"
                            value="<?= e($formStaff['email']) ?>"
                            placeholder="Enter email address"
                            required
                        >
                    </div>

                    <div class="form-group">
                        <label>Status <span class="required">*</span></label>
                        <select name="is_active" required>
                            <option value="1" <?= (string)$formStaff['is_active'] === '1' ? 'selected' : '' ?>>
                                Active
                            </option>
                            <option value="0" <?= (string)$formStaff['is_active'] === '0' ? 'selected' : '' ?>>
                                Inactive
                            </option>
                        </select>
                    </div>

                </div>

                <div class="form-actions">
                    <button type="submit" class="btn btn-success">
                        <?= $mode === 'edit' ? 'Update Staff' : 'Save Staff' ?>
                    </button>

                    <a href="staff.php" class="btn btn-secondary">Cancel</a>
                </div>

            </form>
        </div>

    <?php else: ?>

        <div class="page-heading">
            <h2>Staff List</h2>

            <a href="staff.php?mode=add" class="btn btn-primary">
                + Add New Staff
            </a>
        </div>

        <div class="card">

            <form method="GET" action="staff.php" class="search-form">
                <input
                    type="text"
                    name="search"
                    value="<?= e($search) ?>"
                    placeholder="Search Staff Number, Name, Department or Position..."
                >

                <button type="submit" class="btn btn-primary">Search</button>
                <a href="staff.php" class="btn btn-secondary">Reset</a>
            </form>

            <div class="table-wrapper">
                <table>
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Staff Number</th>
                            <th>Full Name</th>
                            <th>Department</th>
                            <th>Position</th>
                            <th>Phone</th>
                            <th>Email</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>

                    <tbody>
                    <?php if (count($staffList) > 0): ?>

                        <?php foreach ($staffList as $index => $staff): ?>
                            <tr>
                                <td><?= $index + 1 ?></td>

                                <td>
                                    <?= e($staff['staff_no'] ?: '-') ?>
                                </td>

                                <td><?= e($staff['full_name']) ?></td>
                                <td><?= e($staff['department']) ?></td>
                                <td><?= e($staff['position']) ?></td>
                                <td><?= e($staff['phone']) ?></td>
                                <td><?= e($staff['email']) ?></td>

                                <td>
                                    <?php if ((int)$staff['is_active'] === 1): ?>
                                        <span class="status active">Active</span>
                                    <?php else: ?>
                                        <span class="status inactive">Inactive</span>
                                    <?php endif; ?>
                                </td>

                                <td>
                                    <div class="action-links">

                                        <a
                                            href="staff.php?mode=edit&id=<?= (int)$staff['id'] ?>"
                                            class="icon-btn edit-btn"
                                            title="Edit Staff"
                                        >✏️</a>

                                        <form
                                            method="POST"
                                            action="staff.php"
                                            onsubmit="return confirm('Are you sure you want to delete this staff member?');"
                                            style="display:inline;"
                                        >
                                            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="id" value="<?= (int)$staff['id'] ?>">

                                            <button
                                                type="submit"
                                                class="icon-btn delete-btn"
                                                title="Delete Staff"
                                            >🗑️</button>
                                        </form>

                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>

                    <?php else: ?>
                        <tr>
                            <td colspan="9" class="empty">
                                No staff records found.
                            </td>
                        </tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>

        </div>

    <?php endif; ?>

</div>

</body>
</html>
