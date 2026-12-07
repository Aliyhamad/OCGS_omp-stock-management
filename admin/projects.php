

<?php

session_start();

require_once __DIR__ . '/../config/database.php';

// Check login and administrator permission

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

$allowedStatuses = ['Active', 'Completed', 'On Hold'];

// Handle Add, Update and Delete

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (

        !isset($_POST['csrf_token']) ||

        !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])

    ) {

        exit('Invalid request. Please refresh the page and try again.');

    }

    $action = $_POST['action'] ?? '';

    // ADD OR UPDATE PROJECT

    if ($action === 'save') {

        $id = (int)($_POST['id'] ?? 0);
        $project_name = trim($_POST['project_name'] ?? '');
        $start_date = trim($_POST['start_date'] ?? '');
        $end_date = trim($_POST['end_date'] ?? '');
        $status = trim($_POST['status'] ?? '');
        $description = trim($_POST['description'] ?? '');

        if (
            $project_name === '' ||
            $start_date === '' ||
            $end_date === '' ||
            !in_array($status, $allowedStatuses, true)
        ) {
            $message = 'Please fill in all required fields.';
        } elseif (
            !preg_match('/^\d{4}-\d{2}-\d{2}$/', $start_date) ||
            !preg_match('/^\d{4}-\d{2}-\d{2}$/', $end_date) ||
            !checkdate((int)substr($start_date, 5, 2), (int)substr($start_date, 8, 2), (int)substr($start_date, 0, 4)) ||
            !checkdate((int)substr($end_date, 5, 2), (int)substr($end_date, 8, 2), (int)substr($end_date, 0, 4))
        ) {
            $message = 'Please enter valid project dates.';
        } elseif ($end_date < $start_date) {
            $message = 'End Date cannot be earlier than Start Date.';
        } else {
            try {
                if ($id > 0) {
                    // Project Code is permanent and cannot be changed during editing.
                    $stmt = $pdo->prepare(
                        "UPDATE projects SET
                            project_name = :project_name,
                            start_date = :start_date,
                            end_date = :end_date,
                            status = :status,
                            description = :description
                         WHERE id = :id"
                    );
                    $stmt->execute([
                        ':project_name' => $project_name,
                        ':start_date' => $start_date,
                        ':end_date' => $end_date,
                        ':status' => $status,
                        ':description' => $description,
                        ':id' => $id
                    ]);

                    header('Location: projects.php?success=updated');
                    exit;
                } else {
                    // Insert with a temporary unique value, then use the
                    // auto-increment ID to create a permanent Project Code.
                    $pdo->beginTransaction();

                    $temporaryCode = 'TMP' . bin2hex(random_bytes(6));

                    $stmt = $pdo->prepare(
                        "INSERT INTO projects
                            (project_code, project_name, start_date, end_date, status, description)
                         VALUES
                            (:project_code, :project_name, :start_date, :end_date, :status, :description)"
                    );
                    $stmt->execute([
                        ':project_code' => $temporaryCode,
                        ':project_name' => $project_name,
                        ':start_date' => $start_date,
                        ':end_date' => $end_date,
                        ':status' => $status,
                        ':description' => $description
                    ]);

                    $newId = (int)$pdo->lastInsertId();
                    $generatedCode = 'PRJ-' . str_pad((string)$newId, 4, '0', STR_PAD_LEFT);

                    $updateCode = $pdo->prepare(
                        "UPDATE projects SET project_code = :project_code WHERE id = :id"
                    );
                    $updateCode->execute([
                        ':project_code' => $generatedCode,
                        ':id' => $newId
                    ]);

                    $pdo->commit();

                    header('Location: projects.php?success=added');
                    exit;
                }
            } catch (PDOException $ex) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log($ex->getMessage());
                $message = 'Unable to save project. Please check the information and try again.';
            } catch (Exception $ex) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $message = $ex->getMessage();
            }
        }
    }

    // DELETE PROJECT

    if ($action === 'delete') {

        $deleteId = (int)($_POST['id'] ?? 0);

        if ($deleteId > 0) {

            try {

                $stmt = $pdo->prepare("DELETE FROM projects WHERE id = ?");

                $stmt->execute([$deleteId]);

                header('Location: projects.php?success=deleted');

                exit;

            } catch (PDOException $ex) {

                error_log($ex->getMessage());

                $message = 'This project cannot be deleted because it may be linked to existing stock records.';

            }

        }

    }

}

// Success messages

if (isset($_GET['success'])) {

    $successMessages = [

        'added' => 'Project registered successfully.',

        'updated' => 'Project details updated successfully.',

        'deleted' => 'Project deleted successfully.'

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

$editProject = null;

if ($mode === 'edit') {

    $editId = (int)($_GET['id'] ?? 0);

    $stmt = $pdo->prepare("SELECT * FROM projects WHERE id = ?");

    $stmt->execute([$editId]);

    $editProject = $stmt->fetch();

    if (!$editProject) {

        header('Location: projects.php');

        exit;

    }

}

// Load projects

if ($search !== '') {

    $stmt = $pdo->prepare(

        "SELECT * FROM projects

         WHERE project_code LIKE :search

            OR project_name LIKE :search

            OR status LIKE :search

         ORDER BY id DESC"

    );

    $stmt->execute([

        ':search' => '%' . $search . '%'

    ]);

} else {

    $stmt = $pdo->query("SELECT * FROM projects ORDER BY id DESC");

}

$projectList = $stmt->fetchAll();

// Default form values

$formProject = $editProject ?: [

    'id' => '',

    'project_code' => '',

    'project_name' => '',

    'start_date' => '',

    'end_date' => '',

    'status' => 'Active',

    'description' => ''

];

// Preserve submitted values after validation errors

if (

    $_SERVER['REQUEST_METHOD'] === 'POST' &&

    ($_POST['action'] ?? '') === 'save' &&

    $message !== ''

) {

    $formProject = [

        'id' => $_POST['id'] ?? '',

        'project_code' => !empty($_POST['id']) ? ($editProject['project_code'] ?? '') : '',

        'project_name' => $_POST['project_name'] ?? '',

        'start_date' => $_POST['start_date'] ?? '',

        'end_date' => $_POST['end_date'] ?? '',

        'status' => $_POST['status'] ?? 'Active',

        'description' => $_POST['description'] ?? ''

    ];

    $mode = !empty($formProject['id']) ? 'edit' : 'add';

}

?>

<!DOCTYPE html>

<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>OMP | Projects Management</title>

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

        input, select, textarea {

            width: 100%;

            padding: 11px;

            border: 1px solid #ced4da;

            border-radius: 5px;

            font-size: 14px;

            background: white;

            font-family: inherit;

        }

        textarea {

            resize: vertical;

            min-height: 90px;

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

        .full-width {

            grid-column: 1 / -1;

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

        .status-active {

            background: #d1e7dd;

            color: #0f5132;

        }

        .status-completed {

            background: #cfe2ff;

            color: #084298;

        }

        .status-hold {

            background: #fff3cd;

            color: #856404;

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

            .full-width {

                grid-column: auto;

            }

            .card {

                padding: 15px;

            }

        }

    </style>

</head>

<body>

<header class="top-bar">

    <h2>OMP | Projects Management</h2>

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

            <h2>

                <?= $mode === 'edit' ? 'Edit Project' : 'Add New Project' ?>

            </h2>

        </div>

        <div class="card">

            <form method="POST" action="projects.php">

                <input

                    type="hidden"

                    name="csrf_token"

                    value="<?= e($_SESSION['csrf_token']) ?>"

                >

                <input type="hidden" name="action" value="save">

                <input

                    type="hidden"

                    name="id"

                    value="<?= e($formProject['id']) ?>"

                >

                <div class="form-grid">

                    <div class="form-group">

                        <label>

                            Project Code <span class="required">*</span>

                        </label>

                        <input
                                type="text"
                                value="<?= e($formProject['project_code']) ?>"
                                placeholder="Generated automatically when saved"
                                readonly
                        >
                        <small style="color:#6c757d;">Project Code will be generated automatically by the system.</small>

                    </div>

                    <div class="form-group">

                        <label>

                            Project Name <span class="required">*</span>

                        </label>

                        <input

                            type="text"

                            name="project_name"

                            value="<?= e($formProject['project_name']) ?>"

                            placeholder="Enter project name"

                            required

                        >

                    </div>

                    <div class="form-group">

                        <label>

                            Start Date <span class="required">*</span>

                        </label>

                        <input

                            type="date"

                            name="start_date"

                            value="<?= e($formProject['start_date']) ?>"

                            required

                        >

                    </div>

                    <div class="form-group">

                        <label>

                            End Date <span class="required">*</span>

                        </label>

                        <input

                            type="date"

                            name="end_date"

                            value="<?= e($formProject['end_date']) ?>"

                            required

                        >

                    </div>

                    <div class="form-group">

                        <label>

                            Project Status <span class="required">*</span>

                        </label>

                        <select name="status" required>

                            <option value="Active"

                                <?= $formProject['status'] === 'Active' ? 'selected' : '' ?>>

                                Active

                            </option>

                            <option value="Completed"

                                <?= $formProject['status'] === 'Completed' ? 'selected' : '' ?>>

                                Completed

                            </option>

                            <option value="On Hold"

                                <?= $formProject['status'] === 'On Hold' ? 'selected' : '' ?>>

                                On Hold

                            </option>

                        </select>

                    </div>

                    <div class="form-group full-width">

                        <label>Description</label>

                        <textarea

                            name="description"

                            placeholder="Enter project description (Optional)"

                        ><?= e($formProject['description']) ?></textarea>

                    </div>

                </div>

                <div class="form-actions">

                    <button type="submit" class="btn btn-success">

                        <?= $mode === 'edit' ? 'Update Project' : 'Save Project' ?>

                    </button>

                    <a href="projects.php" class="btn btn-secondary">

                        Cancel

                    </a>

                </div>

            </form>

        </div>

    <?php else: ?>

        <div class="page-heading">

            <h2>Projects List</h2>

            <a href="projects.php?mode=add" class="btn btn-primary">

                + Add New Project

            </a>

        </div>

        <div class="card">

            <form method="GET" action="projects.php" class="search-form">

                <input

                    type="text"

                    name="search"

                    value="<?= e($search) ?>"

                    placeholder="Search Project Code, Name or Status..."

                >

                <button type="submit" class="btn btn-primary">

                    Search

                </button>

                <a href="projects.php" class="btn btn-secondary">

                    Reset

                </a>

            </form>

            <div class="table-wrapper">

                <table>

                    <thead>

                        <tr>

                            <th>#</th>

                            <th>Project Code</th>

                            <th>Project Name</th>

                            <th>Start Date</th>

                            <th>End Date</th>

                            <th>Status</th>

                            <th>Description</th>

                            <th>Action</th>

                        </tr>

                    </thead>

                    <tbody>

                    <?php if (count($projectList) > 0): ?>

                        <?php foreach ($projectList as $index => $project): ?>

                            <tr>

                                <td><?= $index + 1 ?></td>

                                <td><?= e($project['project_code']) ?></td>

                                <td><?= e($project['project_name']) ?></td>

                                <td><?= e($project['start_date']) ?></td>

                                <td><?= e($project['end_date']) ?></td>

                                <td>

                                    <?php if ($project['status'] === 'Active'): ?>

                                        <span class="status status-active">

                                            Active

                                        </span>

                                    <?php elseif ($project['status'] === 'Completed'): ?>

                                        <span class="status status-completed">

                                            Completed

                                        </span>

                                    <?php else: ?>

                                        <span class="status status-hold">

                                            On Hold

                                        </span>

                                    <?php endif; ?>

                                </td>

                                <td><?= e($project['description']) ?></td>

                                <td>

                                    <div class="action-links">

                                        <a

                                            href="projects.php?mode=edit&id=<?= (int)$project['id'] ?>"

                                            class="icon-btn edit-btn"

                                            title="Edit Project"

                                        >✏️</a>

                                        <form

                                            method="POST"

                                            action="projects.php"

                                            onsubmit="return confirm('Are you sure you want to delete this project?');"

                                            style="display:inline;"

                                        >

                                            <input

                                                type="hidden"

                                                name="csrf_token"

                                                value="<?= e($_SESSION['csrf_token']) ?>"

                                            >

                                            <input

                                                type="hidden"

                                                name="action"

                                                value="delete"

                                            >

                                            <input

                                                type="hidden"

                                                name="id"

                                                value="<?= (int)$project['id'] ?>"

                                            >

                                            <button

                                                type="submit"

                                                class="icon-btn delete-btn"

                                                title="Delete Project"

                                            >🗑️</button>

                                        </form>

                                    </div>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <tr>

                            <td colspan="8" class="empty">

                                No projects found.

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
