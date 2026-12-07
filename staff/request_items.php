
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
| Verify Staff Account
|--------------------------------------------------------------------------
*/
$staff_id = (int)($_SESSION['staff_id'] ?? 0);

if ($staff_id <= 0) {
    session_unset();
    session_destroy();
    header('Location: ../auth/login.php');
    exit;
}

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
    | Load Active Items
    |--------------------------------------------------------------------------
    */
    $itemStmt = $pdo->query("
        SELECT
            i.id,
            i.item_code,
            i.item_name,
            u.abbreviation
        FROM items i
        LEFT JOIN units u ON u.id = i.unit_id
        WHERE i.is_active = 1
        ORDER BY i.item_name ASC
    ");

    $items = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {
    error_log('OMP Request Items Load Error: ' . $e->getMessage());
    die('Unable to load request form. Please contact the system administrator.');
}

/*
|--------------------------------------------------------------------------
| CSRF Token
|--------------------------------------------------------------------------
*/
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$csrf_token = $_SESSION['csrf_token'];

/*
|--------------------------------------------------------------------------
| Form Defaults
|--------------------------------------------------------------------------
*/
$error = '';

$success = (
    isset($_GET['success']) &&
    $_GET['success'] === '1'
);

$success_request_no = $_GET['request_no'] ?? '';

$today = date('Y-m-d');
$request_date = $today;
$purpose = '';

$form_items = [
    [
        'item_id' => '',
        'quantity' => '',
        'notes' => ''
    ]
];

/*
|--------------------------------------------------------------------------
| Submit Request
|--------------------------------------------------------------------------
*/
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $posted_token = $_POST['csrf_token'] ?? '';

    if (
        !is_string($posted_token) ||
        !hash_equals($csrf_token, $posted_token)
    ) {
        $error = 'Invalid form session. Please refresh the page and try again.';

    } else {

        $request_date = trim($_POST['request_date'] ?? '');
        $purpose = trim($_POST['purpose'] ?? '');

        $item_ids = $_POST['item_id'] ?? [];
        $quantities = $_POST['requested_quantity'] ?? [];
        $line_notes = $_POST['line_notes'] ?? [];

        if (
            !is_array($item_ids) ||
            !is_array($quantities) ||
            !is_array($line_notes)
        ) {
            $error = 'Invalid request details.';

        } elseif ($request_date === '') {
            $error = 'Please select the request date.';

        } elseif (
            !preg_match('/^\d{4}-\d{2}-\d{2}$/', $request_date) ||
            !checkdate(
                (int)substr($request_date, 5, 2),
                (int)substr($request_date, 8, 2),
                (int)substr($request_date, 0, 4)
            )
        ) {
            $error = 'Please select a valid request date.';

        } elseif ($request_date > $today) {
            $error = 'Request date cannot be in the future.';

        } elseif ($purpose === '') {
            $error = 'Please enter the purpose of this request.';

        } elseif (count($item_ids) === 0) {
            $error = 'Please add at least one item.';

        } elseif (
            count($item_ids) !== count($quantities) ||
            count($item_ids) !== count($line_notes)
        ) {
            $error = 'Invalid request details. Please check the item rows.';

        } else {

            $request_lines = [];
            $used_items = [];
            $line_count = count($item_ids);

            // Preserve submitted values if validation fails
            $form_items = [];

            for ($i = 0; $i < $line_count; $i++) {
                $form_items[] = [
                    'item_id' => $item_ids[$i] ?? '',
                    'quantity' => $quantities[$i] ?? '',
                    'notes' => $line_notes[$i] ?? ''
                ];
            }

            if ($line_count > 50) {
                $error = 'You can request a maximum of 50 items at a time.';
            }

            /*
            |--------------------------------------------------------------------------
            | Validate Request Lines
            |--------------------------------------------------------------------------
            */
            if ($error === '') {

                for ($i = 0; $i < $line_count; $i++) {

                    $item_id = (int)($item_ids[$i] ?? 0);

                    $quantity_raw = trim(
                        (string)($quantities[$i] ?? '')
                    );

                    $note = trim(
                        (string)($line_notes[$i] ?? '')
                    );

                    if ($item_id <= 0) {
                        $error = 'Please select an item on every row.';
                        break;
                    }

                    if (
                        $quantity_raw === '' ||
                        !is_numeric($quantity_raw) ||
                        (float)$quantity_raw <= 0
                    ) {
                        $error = 'Requested quantity must be greater than zero.';
                        break;
                    }

                    $quantity = round((float)$quantity_raw, 2);

                    if (
                        $quantity <= 0 ||
                        $quantity > 9999999999
                    ) {
                        $error = 'Please enter a valid quantity.';
                        break;
                    }

                    if (isset($used_items[$item_id])) {
                        $error = 'Please select each item only once. You can increase its quantity instead.';
                        break;
                    }

                    if (strlen($note) > 255) {
                        $error = 'Item notes cannot exceed 255 characters.';
                        break;
                    }

                    $used_items[$item_id] = true;

                    $request_lines[] = [
                        'item_id' => $item_id,
                        'quantity' => $quantity,
                        'notes' => $note
                    ];
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Save Request and Request Lines
            |--------------------------------------------------------------------------
            */
            if ($error === '') {

                try {

                    $pdo->beginTransaction();

                    // Confirm Staff is still active
                    $checkStaff = $pdo->prepare("
                        SELECT id
                        FROM staff
                        WHERE id = :staff_id
                          AND is_active = 1
                        FOR UPDATE
                    ");

                    $checkStaff->execute([
                        ':staff_id' => $staff_id
                    ]);

                    if (!$checkStaff->fetchColumn()) {
                        throw new Exception(
                            'Your staff account is not active.'
                        );
                    }

                    // Confirm every selected item is active
                    $checkItem = $pdo->prepare("
                        SELECT id
                        FROM items
                        WHERE id = :item_id
                          AND is_active = 1
                        LIMIT 1
                    ");

                    foreach ($request_lines as $line) {

                        $checkItem->execute([
                            ':item_id' => $line['item_id']
                        ]);

                        if (!$checkItem->fetchColumn()) {
                            throw new Exception(
                                'One of the selected items is no longer active. Please refresh the page.'
                            );
                        }
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | Generate OMP Request Number
                    |--------------------------------------------------------------------------
                    | First insert uses a temporary unique number.
                    | After insertion, use the generated database ID.
                    | Example: ID 1 = OCGSRQ0001
                    |--------------------------------------------------------------------------
                    */
                    $temporary_no = 'TMP-' . strtoupper(bin2hex(random_bytes(10)));

                    // Insert Request Header
                    $insertRequest = $pdo->prepare("
                        INSERT INTO stock_requests (
                            request_no,
                            staff_id,
                            request_date,
                            purpose,
                            status
                        ) VALUES (
                            :request_no,
                            :staff_id,
                            :request_date,
                            :purpose,
                            'PENDING'
                        )
                    ");

                    $insertRequest->execute([
                        ':request_no' => $temporary_no,
                        ':staff_id' => $staff_id,
                        ':request_date' => $request_date,
                        ':purpose' => $purpose
                    ]);

                    // Get newly created request ID
                    $request_id = (int)$pdo->lastInsertId();

                    // Create final request number
                    $request_no = 'OCGSRQ-' . str_pad(
                        (string)$request_id,
                        4,
                        '0',
                        STR_PAD_LEFT
                    );

                    // Update temporary number to final number
                    $updateRequestNo = $pdo->prepare("
                        UPDATE stock_requests
                        SET request_no = :request_no
                        WHERE id = :request_id
                    ");

                    $updateRequestNo->execute([
                        ':request_no' => $request_no,
                        ':request_id' => $request_id
                    ]);

                    // Insert Request Items
                    $insertLine = $pdo->prepare("
                        INSERT INTO stock_request_lines (
                            request_id,
                            item_id,
                            requested_quantity,
                            notes
                        ) VALUES (
                            :request_id,
                            :item_id,
                            :quantity,
                            :notes
                        )
                    ");

                    foreach ($request_lines as $line) {

                        $insertLine->execute([
                            ':request_id' => $request_id,
                            ':item_id' => $line['item_id'],
                            ':quantity' => $line['quantity'],
                            ':notes' => (
                                $line['notes'] !== ''
                                ? $line['notes']
                                : null
                            )
                        ]);
                    }

                    $pdo->commit();

                    header(
                        'Location: request_items.php?success=1&request_no=' .
                        urlencode($request_no)
                    );

                    exit;

                } catch (Throwable $e) {

                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }

                    error_log(
                        'OMP Request Submission Error: ' . $e->getMessage()
                    );

                    $error = $e->getMessage();

                    if ($error === '') {
                        $error = 'Unable to submit your request. Please try again.';
                    }
                }
            }
        }
    }
}

/*
|--------------------------------------------------------------------------
| Prepare Item Options
|--------------------------------------------------------------------------
*/
$itemOptions = '';

foreach ($items as $item) {

    $label = $item['item_code'] . ' - ' . $item['item_name'];

    if (!empty($item['abbreviation'])) {
        $label .= ' (' . $item['abbreviation'] . ')';
    }

    $itemOptions .= '<option value="' . (int)$item['id'] . '">' .
        h($label) .
        '</option>';
}
?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Request Items | OMP</title>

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

/* FORM */

.form-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 20px;
}

.form-group {
    margin-bottom: 18px;
}

.form-group.full {
    grid-column: 1 / -1;
}

label {
    display: block;
    font-size: 13px;
    font-weight: bold;
    margin-bottom: 8px;
    color: #344054;
}

input,
select,
textarea {
    width: 100%;
    padding: 11px 12px;
    border: 1px solid #d7dee8;
    border-radius: 6px;
    font-size: 14px;
    background: white;
    color: #263238;
}

input:focus,
select:focus,
textarea:focus {
    outline: none;
    border-color: #315f91;
    box-shadow: 0 0 0 2px rgba(49,95,145,.1);
}

input[readonly] {
    background: #f5f7fa;
    color: #64748b;
}

textarea {
    min-height: 105px;
    resize: vertical;
}

.muted {
    color: #718096;
    font-size: 12px;
    margin-top: 7px;
}

/* TABLE */

.table-wrap {
    width: 100%;
    overflow-x: auto;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 700px;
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
    vertical-align: middle;
}

td input,
td select {
    min-width: 100px;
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

.btn-primary:disabled {
    opacity: .55;
    cursor: not-allowed;
}

.btn-secondary {
    background: #e8edf4;
    color: #17365d;
}

.btn-secondary:hover {
    background: #dce5ef;
}

.btn-danger {
    background: #fdecec;
    color: #b42318;
    padding: 9px 12px;
}

.btn-danger:hover {
    background: #fbdada;
}

.actions {
    display: flex;
    justify-content: flex-end;
    gap: 12px;
    flex-wrap: wrap;
    margin-top: 22px;
}

/* ALERTS */

.alert {
    padding: 14px 16px;
    border-radius: 7px;
    margin-bottom: 20px;
    font-size: 14px;
}

.alert-success {
    background: #e8f7ee;
    color: #176b3b;
    border: 1px solid #bce7cb;
}

.alert-error {
    background: #fdecec;
    color: #a32121;
    border: 1px solid #f5c6c6;
}

.request-number {
    display: inline-block;
    margin-top: 7px;
    padding: 6px 10px;
    background: white;
    border: 1px solid #bce7cb;
    border-radius: 5px;
    font-weight: bold;
    letter-spacing: .5px;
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

    .form-grid {
        grid-template-columns: 1fr;
        gap: 0;
    }

    .form-group.full {
        grid-column: auto;
    }

    .staff-card {
        grid-template-columns: 1fr;
    }

    .card {
        padding: 17px;
    }

    .page-heading h1 {
        font-size: 22px;
    }

    .actions {
        flex-direction: column;
    }

    .actions button {
        width: 100%;
    }
}

</style>

</head>

<body>

<!-- TOP HEADER -->

<div class="header">

    <h2>OMP | Request Items</h2>

    <div>
        <a href="staff_dashboard.php">Dashboard</a>
        <a href="../auth/logout.php">Logout</a>
    </div>

</div>

<div class="container">

    <!-- BACK TO DASHBOARD -->

    <div class="top-bar">

        <a href="staff_dashboard.php">
            ← Back to Dashboard
        </a>

    </div>

    <!-- PAGE HEADING -->

    <div class="page-heading">

        <h1>Request Items</h1>

        <p>
            Submit a request for office items.
        </p>

    </div>

    <!-- SUCCESS MESSAGE -->

    <?php if ($success): ?>

        <div class="alert alert-success">

            Your request has been submitted successfully.

            <br>

            Request Number:

            <span class="request-number">
                <?= h($success_request_no) ?>
            </span>

            <br><br>

            Status: <strong>Pending</strong>

            <br>

            Your request is waiting for review by the Administrator/Storekeeper.

        </div>

    <?php endif; ?>

    <!-- ERROR MESSAGE -->

    <?php if ($error !== ''): ?>

        <div class="alert alert-error">
            <?= h($error) ?>
        </div>

    <?php endif; ?>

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

    <!-- REQUEST FORM -->

    <form method="POST" action="request_items.php">

        <input
            type="hidden"
            name="csrf_token"
            value="<?= h($csrf_token) ?>"
        >

        <!-- REQUEST DETAILS -->

        <section class="card">

            <div class="card-header">
                <h3>Request Details</h3>
            </div>

            <div class="form-grid">

                <div class="form-group">

                    <label for="request_date">
                        Request Date *
                    </label>

                    <input
                        type="date"
                        id="request_date"
                        name="request_date"
                        value="<?= h($request_date) ?>"
                        max="<?= h($today) ?>"
                        required
                    >

                </div>

                <div class="form-group">

                    <label for="request_status">
                        Request Status
                    </label>

                    <input
                        type="text"
                        id="request_status"
                        value="Pending"
                        readonly
                    >

                    <p class="muted">
                        Your request will be reviewed by the Storekeeper/Admin.
                    </p>

                </div>

                <div class="form-group full">

                    <label for="purpose">
                        Purpose of Request *
                    </label>

                    <textarea
                        id="purpose"
                        name="purpose"
                        placeholder="Explain why you need these items..."
                        required
                    ><?= h($purpose) ?></textarea>

                </div>

            </div>

        </section>

        <!-- REQUESTED ITEMS -->

        <section class="card">

            <div class="card-header">

                <h3>Requested Items</h3>

                <button
                    type="button"
                    class="btn btn-secondary"
                    onclick="addItemRow()"
                >
                    + Add Item
                </button>

            </div>

            <div class="table-wrap">

                <table>

                    <thead>

                        <tr>
                            <th style="width:40%">Item *</th>
                            <th style="width:20%">Quantity *</th>
                            <th style="width:30%">Notes</th>
                            <th style="width:10%">Action</th>
                        </tr>

                    </thead>

                    <tbody id="itemsBody">

                        <?php foreach ($form_items as $formItem): ?>

                            <tr>

                                <td>

                                    <select name="item_id[]" required>

                                        <option value="">
                                            Select Item
                                        </option>

                                        <?php foreach ($items as $item): ?>

                                            <option
                                                value="<?= (int)$item['id'] ?>"
                                                <?= (
                                                    (string)$formItem['item_id'] ===
                                                    (string)$item['id']
                                                ) ? 'selected' : '' ?>
                                            >

                                                <?= h($item['item_code']) ?>
                                                -
                                                <?= h($item['item_name']) ?>

                                                <?php if (!empty($item['abbreviation'])): ?>
                                                    (<?= h($item['abbreviation']) ?>)
                                                <?php endif; ?>

                                            </option>

                                        <?php endforeach; ?>

                                    </select>

                                </td>

                                <td>

                                    <input
                                        type="number"
                                        name="requested_quantity[]"
                                        min="0.01"
                                        step="0.01"
                                        placeholder="Quantity"
                                        value="<?= h($formItem['quantity']) ?>"
                                        required
                                    >

                                </td>

                                <td>

                                    <input
                                        type="text"
                                        name="line_notes[]"
                                        maxlength="255"
                                        placeholder="Optional"
                                        value="<?= h($formItem['notes']) ?>"
                                    >

                                </td>

                                <td>

                                    <button
                                        type="button"
                                        class="btn btn-danger"
                                        title="Remove item"
                                        onclick="removeItemRow(this)"
                                    >
                                        ✕
                                    </button>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    </tbody>

                </table>

            </div>

            <?php if (count($items) === 0): ?>

                <div class="alert alert-error" style="margin-top:20px">

                    No active items are currently available for selection.

                    Please contact the Storekeeper/Admin.

                </div>

            <?php endif; ?>

            <div class="actions">

                <button
                    type="submit"
                    class="btn btn-primary"
                    <?= count($items) === 0 ? 'disabled' : '' ?>
                >
                    Submit Request
                </button>

            </div>

        </section>

    </form>

</div>

<script>

/*
|--------------------------------------------------------------------------
| Add Item Row
|--------------------------------------------------------------------------
*/

const itemOptions = <?= json_encode(
    $itemOptions,
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
) ?>;

function addItemRow() {

    const tbody = document.getElementById('itemsBody');

    const newRow = document.createElement('tr');

    newRow.innerHTML = `
        <td>
            <select name="item_id[]" required>
                <option value="">Select Item</option>
                ${itemOptions}
            </select>
        </td>

        <td>
            <input
                type="number"
                name="requested_quantity[]"
                min="0.01"
                step="0.01"
                placeholder="Quantity"
                required
            >
        </td>

        <td>
            <input
                type="text"
                name="line_notes[]"
                maxlength="255"
                placeholder="Optional"
            >
        </td>

        <td>
            <button
                type="button"
                class="btn btn-danger"
                title="Remove item"
                onclick="removeItemRow(this)"
            >
                ✕
            </button>
        </td>
    `;

    tbody.appendChild(newRow);
}

/*
|--------------------------------------------------------------------------
| Remove Item Row
|--------------------------------------------------------------------------
*/

function removeItemRow(button) {

    const tbody = document.getElementById('itemsBody');

    const rows = tbody.querySelectorAll('tr');

    if (rows.length <= 1) {

        const row = button.closest('tr');

        row.querySelector('select').selectedIndex = 0;

        row.querySelectorAll('input').forEach(function(input) {
            input.value = '';
        });

        return;
    }

    button.closest('tr').remove();
}

</script>

</body>
</html>
