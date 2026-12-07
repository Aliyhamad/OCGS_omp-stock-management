
<?php
session_start();

require_once __DIR__ . '/../config/database.php';

// Check whether administrator already exists
$check = $pdo->prepare("
    SELECT COUNT(*)
    FROM users u
    INNER JOIN roles r ON u.role_id = r.id
    WHERE r.role_name = 'ADMIN'
");
$check->execute();

$adminExists = (int) $check->fetchColumn();

if ($adminExists > 0) {
    exit("Administrator already exists. Setup is closed.");
}

// Generate CSRF token
if (empty($_SESSION['setup_token'])) {
    $_SESSION['setup_token'] = bin2hex(random_bytes(32));
}

$message = '';
$success = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $token = $_POST['csrf_token'] ?? '';

    if (!hash_equals($_SESSION['setup_token'], $token)) {
        exit("Invalid request. Please refresh the page.");
    }

    $fullName = trim($_POST['full_name'] ?? '');
    $email = strtolower(trim($_POST['email'] ?? ''));
    $password = $_POST['password'] ?? '';
    $confirm = $_POST['confirm_password'] ?? '';

    if ($fullName === '' || $email === '') {

        $message = "Please fill in all required fields.";

    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {

        $message = "Please enter a valid email address.";

    } elseif (strlen($password) < 8) {

        $message = "Password must have at least 8 characters.";

    } elseif ($password !== $confirm) {

        $message = "Passwords do not match.";

    } else {

        try {

            $pdo->beginTransaction();

            // Check administrator again
            $check = $pdo->prepare("
                SELECT COUNT(*)
                FROM users u
                INNER JOIN roles r ON u.role_id = r.id
                WHERE r.role_name = 'ADMIN'
            ");
            $check->execute();

            if ((int)$check->fetchColumn() > 0) {
                throw new Exception("Administrator already exists.");
            }

            // Check duplicate email
            $emailCheck = $pdo->prepare("
                SELECT id FROM users WHERE email = ?
            ");
            $emailCheck->execute([$email]);

            if ($emailCheck->fetch()) {
                throw new Exception("This email address is already registered.");
            }

            // Get administrator role
            $roleQuery = $pdo->prepare("
                SELECT id FROM roles WHERE role_name = 'ADMIN'
            ");
            $roleQuery->execute();

            $roleId = $roleQuery->fetchColumn();

            if (!$roleId) {
                throw new Exception("ADMIN role was not found.");
            }

            // Secure password
            $hashedPassword = password_hash(
                $password,
                PASSWORD_DEFAULT
            );

            // Create administrator
            $insert = $pdo->prepare("
                INSERT INTO users
                (role_id, full_name, email, password)
                VALUES (?, ?, ?, ?)
            ");

            $insert->execute([
                $roleId,
                $fullName,
                $email,
                $hashedPassword
            ]);

            $pdo->commit();

            unset($_SESSION['setup_token']);

            $success = true;
            $message = "Administrator account created successfully!";

        } catch (Throwable $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log("OMP Admin Setup Error: " . $e->getMessage());

            $message = $e->getMessage();
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">

<title>OMP - Administrator Setup</title>

<style>

* {
    box-sizing: border-box;
}

body {
    font-family: Arial, sans-serif;
    background: #f1f5f9;
    display: flex;
    justify-content: center;
    align-items: center;
    min-height: 100vh;
    margin: 0;
}

.container {
    background: white;
    padding: 30px;
    width: 400px;
    max-width: calc(100% - 30px);
    border-radius: 12px;
    box-shadow: 0 4px 20px rgba(0,0,0,.08);
}

h2 {
    color: #163b65;
    text-align: center;
}

.subtitle {
    text-align: center;
    color: #64748b;
    margin-bottom: 25px;
}

input {
    width: 100%;
    padding: 12px;
    margin: 8px 0 18px;
    border: 1px solid #cbd5e1;
    border-radius: 6px;
    font-size: 14px;
}

button {
    width: 100%;
    padding: 14px;
    background: #163b65;
    color: white;
    border: none;
    border-radius: 6px;
    cursor: pointer;
    font-size: 15px;
    font-weight: bold;
}

button:hover {
    background: #24558a;
}

.message {
    padding: 12px;
    margin-bottom: 18px;
    border-radius: 6px;
    background: #eff6ff;
    color: #163b65;
}

label {
    font-size: 14px;
    font-weight: bold;
}

</style>

</head>

<body>

<div class="container">

<h2>OMP Administrator Setup</h2>

<p class="subtitle">
Created your first administrator account
</p>

<?php if ($message !== ''): ?>

<div class="message">
<?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?>
</div>

<?php endif; ?>

<?php if (!$success && $adminExists === 0): ?>

<form method="POST">

<input
    type="hidden"
    name="csrf_token"
    value="<?= htmlspecialchars($_SESSION['setup_token'], ENT_QUOTES, 'UTF-8') ?>"
>

<label>Full Name</label>

<input
    type="text"
    name="full_name"
    placeholder="Enter full name"
    maxlength="150"
    required
>

<label>Email Address</label>

<input
    type="email"
    name="email"
    placeholder="Enter email address"
    maxlength="150"
    required
>

<label>Password (Minimum 8 Characters)</label>

<input
    type="password"
    name="password"
    placeholder="Create your password"
    minlength="8"
    required
>

<label>Confirm Password</label>

<input
    type="password"
    name="confirm_password"
    placeholder="Confirm your password"
    minlength="8"
    required
>

<button type="submit">
Create Administrator
</button>

</form>

<?php endif; ?>

</div>

</body>
</html>
