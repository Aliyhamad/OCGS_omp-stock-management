<?php
session_start();

require_once __DIR__ . '/../config/database.php';

// Admin only
$role = strtoupper(trim($_SESSION['role_name'] ?? $_SESSION['role'] ?? ''));
if (!isset($_SESSION['user_id']) || $role !== 'ADMIN') {
    header('Location: ../auth/login.php');
    exit;
}

$message = '';
$messageType = 'success';
$editUser = null;
$formStaffId = 0;

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function generateUsername(PDO $pdo, string $email, int $excludeId = 0): string
{
    $base = strtolower(trim(explode('@', $email)[0]));
    $base = preg_replace('/[^a-z0-9._-]/', '', $base);
    if ($base === '') {
        $base = 'user';
    }

    $username = $base;
    $counter = 1;

    while (true) {
        $sql = 'SELECT id FROM users WHERE username = ?';
        $params = [$username];
        if ($excludeId > 0) {
            $sql .= ' AND id <> ?';
            $params[] = $excludeId;
        }
        $check = $pdo->prepare($sql);
        $check->execute($params);
        if (!$check->fetch()) {
            return $username;
        }
        $username = $base . $counter;
        $counter++;
    }
}

// Roles available to create/manage (Admin is excluded)
$roleStmt = $pdo->query("SELECT id, role_name FROM roles
    WHERE UPPER(role_name) NOT IN ('ADMIN', 'ADMINISTRATOR')
    ORDER BY role_name");
$roles = $roleStmt->fetchAll(PDO::FETCH_ASSOC);

$staffStmt = $pdo->query("SELECT id, staff_no, full_name, department, email, is_active
    FROM staff ORDER BY full_name");
$allStaff = $staffStmt->fetchAll(PDO::FETCH_ASSOC);

$staffById = [];
foreach ($allStaff as $staffRow) {
    $staffById[(int)$staffRow['id']] = $staffRow;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], (string)$_POST['csrf_token'])) {
        die('Invalid security token. Please refresh the page.');
    }

    $action = $_POST['action'] ?? '';

    if ($action === 'save_user') {
        $userId = (int)($_POST['user_id'] ?? 0);
        $fullName = trim($_POST['full_name'] ?? '');
        $email = strtolower(trim($_POST['email'] ?? ''));
        $roleId = (int)($_POST['role_id'] ?? 0);
        $staffId = (int)($_POST['staff_id'] ?? 0);
        $password = (string)($_POST['password'] ?? '');
        $isActive = isset($_POST['is_active']) ? 1 : 0;
        $formStaffId = $staffId;

        if ($roleId <= 0) {
            $message = 'Tafadhali chagua Role.';
            $messageType = 'error';
        } else {
            $roleCheck = $pdo->prepare("SELECT id, role_name FROM roles WHERE id = ?
                AND UPPER(role_name) NOT IN ('ADMIN', 'ADMINISTRATOR')");
            $roleCheck->execute([$roleId]);
            $selectedRole = $roleCheck->fetch(PDO::FETCH_ASSOC);

            if (!$selectedRole) {
                $message = 'Role uliyochagua si sahihi.';
                $messageType = 'error';
            } else {
                $selectedRoleName = strtoupper(trim($selectedRole['role_name']));

                // STAFF account details come from the selected staff record, not from typed form values.
                if ($selectedRoleName === 'STAFF') {
                    if ($staffId <= 0 || !isset($staffById[$staffId])) {
                        $message = 'Tafadhali chagua Staff aliyesajiliwa.';
                        $messageType = 'error';
                    } elseif ((int)$staffById[$staffId]['is_active'] !== 1) {
                        $message = 'Staff huyu si Active. Tafadhali chagua Staff Active.';
                        $messageType = 'error';
                    } else {
                        $fullName = trim($staffById[$staffId]['full_name']);
                        $email = strtolower(trim((string)$staffById[$staffId]['email']));
                        if ($fullName === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                            $message = 'Staff huyu hana jina au email sahihi kwenye Staff Management.';
                            $messageType = 'error';
                        }
                    }
                } else {
                    $staffId = 0;
                    if ($fullName === '' || $email === '') {
                        $message = 'Tafadhali jaza Full Name na Email.';
                        $messageType = 'error';
                    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                        $message = 'Email uliyoingiza si sahihi.';
                        $messageType = 'error';
                    }
                }

                if ($message === '') {
                    if ($userId === 0 && $password === '') {
                        $message = 'Tafadhali weka password kwa mtumiaji mpya.';
                        $messageType = 'error';
                    } else {
                        // Do not allow one staff record to be linked to multiple user accounts.
                        if ($selectedRoleName === 'STAFF') {
                            $staffAccountCheck = $pdo->prepare('SELECT id FROM users WHERE staff_id = ? AND id <> ? LIMIT 1');
                            $staffAccountCheck->execute([$staffId, $userId]);
                            if ($staffAccountCheck->fetch()) {
                                $message = 'Staff huyu tayari ana akaunti ya mfumo.';
                                $messageType = 'error';
                            }
                        }

                        if ($message === '') {
                            $emailCheck = $pdo->prepare('SELECT id FROM users WHERE email = ? AND id <> ? LIMIT 1');
                            $emailCheck->execute([$email, $userId]);
                            if ($emailCheck->fetch()) {
                                $message = 'Email hii tayari imetumika kwenye akaunti nyingine.';
                                $messageType = 'error';
                            }
                        }

                        if ($message === '') {
                            try {
                                if ($userId > 0) {
                                    if ($userId === (int)$_SESSION['user_id']) {
                                        throw new Exception('Huwezi kubadilisha akaunti yako kupitia ukurasa huu.');
                                    }

                                    $targetCheck = $pdo->prepare("SELECT u.id, r.role_name FROM users u
                                        LEFT JOIN roles r ON r.id = u.role_id WHERE u.id = ?");
                                    $targetCheck->execute([$userId]);
                                    $target = $targetCheck->fetch(PDO::FETCH_ASSOC);
                                    if (!$target) {
                                        throw new Exception('Mtumiaji hakupatikana.');
                                    }
                                    if (in_array(strtoupper($target['role_name'] ?? ''), ['ADMIN', 'ADMINISTRATOR'], true)) {
                                        throw new Exception('Akaunti ya Admin haiwezi kubadilishwa hapa.');
                                    }

                                    $username = generateUsername($pdo, $email, $userId);
                                    if ($password !== '') {
                                        $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
                                        $stmt = $pdo->prepare('UPDATE users SET role_id = ?, staff_id = ?, full_name = ?, username = ?, email = ?, password = ?, is_active = ?, updated_at = NOW() WHERE id = ?');
                                        $stmt->execute([$roleId, $selectedRoleName === 'STAFF' ? $staffId : null, $fullName, $username, $email, $hashedPassword, $isActive, $userId]);
                                    } else {
                                        $stmt = $pdo->prepare('UPDATE users SET role_id = ?, staff_id = ?, full_name = ?, username = ?, email = ?, is_active = ?, updated_at = NOW() WHERE id = ?');
                                        $stmt->execute([$roleId, $selectedRoleName === 'STAFF' ? $staffId : null, $fullName, $username, $email, $isActive, $userId]);
                                    }
                                    $message = 'Taarifa za mtumiaji zimebadilishwa vizuri.';
                                } else {
                                    $username = generateUsername($pdo, $email);
                                    $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
                                    $stmt = $pdo->prepare('INSERT INTO users (role_id, staff_id, full_name, username, email, password, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), NOW())');
                                    $stmt->execute([$roleId, $selectedRoleName === 'STAFF' ? $staffId : null, $fullName, $username, $email, $hashedPassword, $isActive]);
                                    $message = 'Mtumiaji mpya ameongezwa vizuri.';
                                }
                            } catch (PDOException $ex) {
                                error_log($ex->getMessage());
                                $message = 'Imeshindikana kuhifadhi akaunti. Hakikisha email na Staff hawajatumika kwenye akaunti nyingine.';
                                $messageType = 'error';
                            } catch (Exception $ex) {
                                $message = $ex->getMessage();
                                $messageType = 'error';
                            }
                        }
                    }
                }
            }
        }
    }

    elseif ($action === 'toggle_user') {
        $userId = (int)($_POST['user_id'] ?? 0);
        if ($userId === (int)$_SESSION['user_id']) {
            $message = 'Huwezi kusimamisha akaunti yako mwenyewe.';
            $messageType = 'error';
        } else {
            $targetCheck = $pdo->prepare("SELECT r.role_name FROM users u LEFT JOIN roles r ON r.id = u.role_id WHERE u.id = ?");
            $targetCheck->execute([$userId]);
            $targetRole = strtoupper((string)$targetCheck->fetchColumn());
            if (in_array($targetRole, ['ADMIN', 'ADMINISTRATOR'], true)) {
                $message = 'Akaunti ya Admin haiwezi kubadilishwa hapa.';
                $messageType = 'error';
            } else {
                $stmt = $pdo->prepare('UPDATE users SET is_active = IF(is_active = 1, 0, 1), updated_at = NOW() WHERE id = ?');
                $stmt->execute([$userId]);
                $message = $stmt->rowCount() > 0 ? 'Hali ya akaunti imebadilishwa.' : 'Mtumiaji hakupatikana.';
                if ($stmt->rowCount() === 0) $messageType = 'error';
            }
        }
    }

    elseif ($action === 'delete_user') {
        $userId = (int)($_POST['user_id'] ?? 0);
        if ($userId <= 0) {
            $message = 'Mtumiaji aliyechaguliwa si sahihi.';
            $messageType = 'error';
        } elseif ($userId === (int)$_SESSION['user_id']) {
            $message = 'Huwezi kufuta akaunti yako mwenyewe.';
            $messageType = 'error';
        } else {
            try {
                $targetStmt = $pdo->prepare('SELECT u.id, r.role_name FROM users u LEFT JOIN roles r ON u.role_id = r.id WHERE u.id = ?');
                $targetStmt->execute([$userId]);
                $targetUser = $targetStmt->fetch(PDO::FETCH_ASSOC);
                if (!$targetUser) {
                    $message = 'Mtumiaji hakupatikana.';
                    $messageType = 'error';
                } elseif (in_array(strtoupper($targetUser['role_name'] ?? ''), ['ADMIN', 'ADMINISTRATOR'], true)) {
                    $message = 'Akaunti ya Admin haiwezi kufutwa hapa.';
                    $messageType = 'error';
                } else {
                    $transactionCheck = $pdo->prepare('SELECT COUNT(*) FROM stock_transactions WHERE created_by = ? OR posted_by = ?');
                    $transactionCheck->execute([$userId, $userId]);
                    if ((int)$transactionCheck->fetchColumn() > 0) {
                        $message = 'Mtumiaji huyu ana historia ya stock transactions. Akaunti haiwezi kufutwa; tumia Suspend User.';
                        $messageType = 'error';
                    } else {
                        $deleteStmt = $pdo->prepare('DELETE FROM users WHERE id = ?');
                        $deleteStmt->execute([$userId]);
                        $message = $deleteStmt->rowCount() > 0 ? 'Akaunti ya mtumiaji imefutwa vizuri.' : 'Mtumiaji hakupatikana.';
                        if ($deleteStmt->rowCount() === 0) $messageType = 'error';
                    }
                }
            } catch (PDOException $ex) {
                $message = 'Akaunti haiwezi kufutwa kwa sababu imeunganishwa na rekodi nyingine. Tumia Suspend User.';
                $messageType = 'error';
            }
        }
    }

    $_SESSION['users_message'] = $message;
    $_SESSION['users_message_type'] = $messageType;
    header('Location: users.php');
    exit;
}

if (isset($_SESSION['users_message'])) {
    $message = $_SESSION['users_message'];
    $messageType = $_SESSION['users_message_type'] ?? 'success';
    unset($_SESSION['users_message'], $_SESSION['users_message_type']);
}

if (isset($_GET['edit'])) {
    $editId = (int)$_GET['edit'];
    $stmt = $pdo->prepare('SELECT id, role_id, staff_id, full_name, username, email, is_active FROM users WHERE id = ?');
    $stmt->execute([$editId]);
    $editUser = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$editUser) {
        $message = 'Mtumiaji hakupatikana.';
        $messageType = 'error';
    } else {
        $formStaffId = (int)($editUser['staff_id'] ?? 0);
    }
}

$pageMode = isset($_GET['edit']) ? 'edit' : ((($_GET['mode'] ?? '') === 'add') ? 'add' : 'list');

$userStmt = $pdo->query('SELECT u.id, u.staff_id, u.full_name, u.username, u.email, u.is_active, u.last_login, u.created_at, r.role_name FROM users u LEFT JOIN roles r ON u.role_id = r.id ORDER BY u.created_at DESC');
$users = $userStmt->fetchAll(PDO::FETCH_ASSOC);

// On validation error, keep the submitted form values.
$formFullName = $editUser['full_name'] ?? '';
$formEmail = $editUser['email'] ?? '';
$formRoleId = (int)($editUser['role_id'] ?? 0);
$formIsActive = isset($editUser) ? (int)$editUser['is_active'] : 1;
$formPasswordRequired = !$editUser;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_user' && $message !== '') {
    $formFullName = $_POST['full_name'] ?? '';
    $formEmail = $_POST['email'] ?? '';
    $formRoleId = (int)($_POST['role_id'] ?? 0);
    $formStaffId = (int)($_POST['staff_id'] ?? 0);
    $formIsActive = isset($_POST['is_active']) ? 1 : 0;
    $formPasswordRequired = empty($_POST['user_id']);
}
?>
<!DOCTYPE html>
<html lang="sw">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>User Management | OMP</title>
<style>
*{box-sizing:border-box}body{margin:0;background:#f4f6f9;font-family:Arial,sans-serif;color:#263238}.topbar{background:#17365d;color:white;padding:16px 25px;display:flex;justify-content:space-between;align-items:center;gap:15px;flex-wrap:wrap}.topbar h2{margin:0;font-size:21px}.topbar a{color:white;text-decoration:none;background:#294d77;padding:9px 14px;border-radius:5px;margin-left:6px;font-size:14px}.container{max-width:1250px;margin:25px auto;padding:0 18px}.card{background:white;padding:22px;border-radius:10px;box-shadow:0 2px 8px rgba(0,0,0,.06);margin-bottom:22px}.card h3{margin-top:0;color:#17365d}.form-grid{display:grid;grid-template-columns:repeat(2,1fr);gap:17px}.form-group label{display:block;font-weight:bold;margin-bottom:7px;font-size:14px}.form-group input,.form-group select{width:100%;padding:11px;border:1px solid #ccd3dc;border-radius:5px;font-size:14px}.form-group input[readonly]{background:#f3f5f8;color:#56616d}.checkbox-row{margin-top:18px}.checkbox-row label{display:inline-flex;align-items:center;gap:8px}.btn{border:none;padding:11px 18px;border-radius:5px;cursor:pointer;font-weight:bold;text-decoration:none;display:inline-block;font-size:14px}.btn-primary{background:#17365d;color:white}.btn-secondary{background:#e5e9ef;color:#263238}.form-actions{margin-top:20px;display:flex;gap:10px}.message{padding:13px 16px;border-radius:6px;margin-bottom:20px}.message.success{background:#e5f5e9;color:#216e39}.message.error{background:#fde8e8;color:#a12626}.table-wrap{overflow-x:auto}table{width:100%;border-collapse:collapse;min-width:900px}th,td{padding:13px 11px;border-bottom:1px solid #e6e9ee;text-align:left;font-size:14px}th{background:#f3f5f8;color:#17365d}.status{padding:5px 9px;border-radius:20px;font-size:12px;font-weight:bold}.active{background:#e2f5e8;color:#20743b}.inactive{background:#fde8e8;color:#a12626}.actions{display:flex;gap:7px;align-items:center}.actions form{margin:0}.icon-btn{border:none;border-radius:5px;padding:8px 10px;cursor:pointer;text-decoration:none;font-size:16px;display:inline-block}.edit-btn{background:#e6efff;color:#174a91}.toggle-btn{background:#fff1d6;color:#805600}.delete-btn{background:#fde8e8;color:#a12626}.empty{text-align:center;padding:25px;color:#777}.help{font-size:12px;color:#687581;margin-top:6px}@media(max-width:700px){.form-grid{grid-template-columns:1fr}.topbar{padding:15px}.container{margin-top:15px}.card{padding:16px}}
</style>
</head>
<body>
<div class="topbar"><h2>OMP | User Management</h2>
<div><a href="dashboard.php">← Dashboard</a><a href="../auth/logout.php">Logout</a></div></div>
<div class="container">
    
<?php if ($message !== ''): ?><div class="message <?= e($messageType) ?>"><?= e($message) ?></div><?php endif; ?>

<?php if ($pageMode === 'add' || $pageMode === 'edit'): ?>
    <div class="page-heading" style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:18px">
        <h2 style="margin:0;color:#17365d"><?= $pageMode === 'edit' ? 'Edit User' : 'Add New User' ?></h2>
        <a href="users.php" class="btn btn-secondary">← Back to User List</a>
    </div>

    <div class="card">
        <?php if (!$roles): ?>
            <div class="message error">Hakuna role nyingine zaidi ya Admin kwenye table roles.</div>
        <?php else: ?>
        <form method="POST" action="users.php" id="userForm">
            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
            <input type="hidden" name="action" value="save_user">
            <input type="hidden" name="user_id" value="<?= e($editUser['id'] ?? 0) ?>">
            <div class="form-grid">
                <div class="form-group"><label>Role *</label><select name="role_id" id="role_id" required><option value="">-- Select Role --</option><?php foreach ($roles as $r): ?><option value="<?= e($r['id']) ?>" data-role="<?= e(strtoupper($r['role_name'])) ?>" <?= $formRoleId === (int)$r['id'] ? 'selected' : '' ?>><?= e($r['role_name']) ?></option><?php endforeach; ?></select></div>
                <div class="form-group" id="staffGroup"><label>Link Staff Record *</label><select name="staff_id" id="staff_id"><option value="">-- Select Staff --</option><?php foreach ($allStaff as $s): ?><?php if ((int)$s['is_active'] === 1 || (int)$s['id'] === $formStaffId): ?><option value="<?= (int)$s['id'] ?>" data-name="<?= e($s['full_name']) ?>" data-email="<?= e($s['email']) ?>" data-active="<?= (int)$s['is_active'] ?>" <?= $formStaffId === (int)$s['id'] ? 'selected' : '' ?>><?= e(($s['staff_no'] ? $s['staff_no'] . ' - ' : '') . $s['full_name'] . ($s['department'] ? ' | ' . $s['department'] : '') . ((int)$s['is_active'] !== 1 ? ' (Inactive)' : '')) ?></option><?php endif; ?><?php endforeach; ?></select><div class="help">Staff account lazima iunganishwe na Staff aliyesajiliwa na aliye Active.</div></div>
                <div class="form-group"><label>Full Name *</label><input type="text" name="full_name" id="full_name" required value="<?= e($formFullName) ?>"></div>
                <div class="form-group"><label>Email *</label><input type="email" name="email" id="email" required value="<?= e($formEmail) ?>"></div>
                <div class="form-group"><label>Password <?= $editUser ? '(Leave blank to keep current)' : '*' ?></label><input type="password" name="password" <?= $formPasswordRequired ? 'required' : '' ?> autocomplete="new-password"></div>
            </div>
            <div class="checkbox-row"><label><input type="checkbox" name="is_active" value="1" <?= $formIsActive === 1 ? 'checked' : '' ?>> Account Active</label></div>
            <div class="form-actions"><button type="submit" class="btn btn-primary"><?= $editUser ? 'Save Changes' : 'Create User' ?></button><a href="users.php" class="btn btn-secondary">Cancel</a></div>
        </form>
        <?php endif; ?>
    </div>

<?php else: ?>
    <div class="page-heading" style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:18px">
        <h2 style="margin:0;color:#17365d">Registered Users</h2>
        <a href="users.php?mode=add" class="btn btn-primary">+ Add User</a>
    </div>

    <div class="card">
        <div class="table-wrap"><table><thead><tr><th>#</th><th>Full Name</th><th>Email</th><th>Role</th><th>Linked Staff</th><th>Status</th><th>Last Login</th><th>Action</th></tr></thead><tbody>
        <?php if ($users): foreach ($users as $index => $user): ?><tr><td><?= $index + 1 ?></td><td><?= e($user['full_name']) ?></td><td><?= e($user['email']) ?></td><td><?= e($user['role_name'] ?? '-') ?></td><td><?= !empty($user['staff_id']) && isset($staffById[(int)$user['staff_id']]) ? e($staffById[(int)$user['staff_id']]['full_name']) : '—' ?></td><td><?php if ((int)$user['is_active'] === 1): ?><span class="status active">Active</span><?php else: ?><span class="status inactive">Suspended</span><?php endif; ?></td><td><?= $user['last_login'] ? e($user['last_login']) : 'Never' ?></td><td><div class="actions"><a class="icon-btn edit-btn" href="users.php?edit=<?= (int)$user['id'] ?>" title="Edit User">✎</a><?php if ((int)$user['id'] !== (int)$_SESSION['user_id']): ?><form method="POST" action="users.php" onsubmit="return confirm('Are you sure you want to change this account status?');"><input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>"><input type="hidden" name="action" value="toggle_user"><input type="hidden" name="user_id" value="<?= (int)$user['id'] ?>"><button type="submit" class="icon-btn toggle-btn" title="<?= (int)$user['is_active'] === 1 ? 'Suspend User' : 'Activate User' ?>"><?= (int)$user['is_active'] === 1 ? '⏸' : '▶' ?></button></form><form method="POST" action="users.php" onsubmit="return confirm('Una uhakika unataka kufuta akaunti hii? Kitendo hiki hakiwezi kurejeshwa.');"><input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>"><input type="hidden" name="action" value="delete_user"><input type="hidden" name="user_id" value="<?= (int)$user['id'] ?>"><button type="submit" class="icon-btn delete-btn" title="Delete User">🗑</button></form><?php endif; ?></div></td></tr><?php endforeach; else: ?><tr><td colspan="8" class="empty">No users found.</td></tr><?php endif; ?>
        </tbody></table></div>
    </div>
<?php endif; ?>
</div>
<script>
(function(){
 const roleSelect=document.getElementById('role_id');
 const staffSelect=document.getElementById('staff_id');
 const staffGroup=document.getElementById('staffGroup');
 const nameInput=document.getElementById('full_name');
 const emailInput=document.getElementById('email');
 function syncStaffFields(){
   if(!roleSelect||!staffSelect)return;
   const option=roleSelect.options[roleSelect.selectedIndex];
   const isStaff=option && option.dataset.role==='STAFF';
   staffGroup.style.display=isStaff?'block':'none';
   staffSelect.required=!!isStaff;
   if(isStaff){
     nameInput.readOnly=true; emailInput.readOnly=true;
     const staffOption=staffSelect.options[staffSelect.selectedIndex];
     if(staffOption && staffOption.value){nameInput.value=staffOption.dataset.name||'';emailInput.value=staffOption.dataset.email||'';}
   }else{
     nameInput.readOnly=false;emailInput.readOnly=false;
   }
 }
 if(roleSelect && staffSelect && staffGroup && nameInput && emailInput){
   roleSelect.addEventListener('change',function(){if(roleSelect.options[roleSelect.selectedIndex].dataset.role==='STAFF'){staffSelect.value='';nameInput.value='';emailInput.value='';}syncStaffFields();});
   staffSelect.addEventListener('change',function(){const o=staffSelect.options[staffSelect.selectedIndex];if(o&&o.value){nameInput.value=o.dataset.name||'';emailInput.value=o.dataset.email||'';}else{nameInput.value='';emailInput.value='';}});
   syncStaffFields();
 }
})();
</script>
</body>
</html>
