
<?php
session_start();

require_once __DIR__ . '/../config/database.php';

date_default_timezone_set('Africa/Dar_es_Salaam');

$message = '';
$message_type = '';

if (empty($_SESSION['csrf_forgot_password'])) {
    $_SESSION['csrf_forgot_password'] = bin2hex(random_bytes(32));
}

// Simple session-based protection against repeated attempts.
if (!isset($_SESSION['forgot_attempts'])) {
    $_SESSION['forgot_attempts'] = [];
}

$_SESSION['forgot_attempts'] = array_values(array_filter(
    $_SESSION['forgot_attempts'],
    function ($time) {
        return $time > time() - 900;
    }
));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $csrf = $_POST['csrf_token'] ?? '';

    if (!hash_equals($_SESSION['csrf_forgot_password'], $csrf)) {
        $message = 'Invalid request. Please refresh the page and try again.';
        $message_type = 'error';

    } elseif (count($_SESSION['forgot_attempts']) >= 5) {
        $message = 'Too many attempts. Please try again after 15 minutes.';
        $message_type = 'error';

    } else {

        $_SESSION['forgot_attempts'][] = time();

        $email = strtolower(trim($_POST['email'] ?? ''));
        $staff_no = trim($_POST['staff_no'] ?? '');
        $password = $_POST['new_password'] ?? '';
        $confirm_password = $_POST['confirm_password'] ?? '';

        if (
            $email === '' ||
            $staff_no === '' ||
            $password === '' ||
            $confirm_password === ''
        ) {
            $message = 'Please complete all fields.';
            $message_type = 'error';

        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $message = 'Please enter a valid email address.';
            $message_type = 'error';

        } elseif (strlen($password) < 8) {
            $message = 'Password must contain at least 8 characters.';
            $message_type = 'error';

        } elseif ($password !== $confirm_password) {
            $message = 'The passwords do not match.';
            $message_type = 'error';

        } else {

            try {

                // Only active STAFF accounts can use this page.
                // ADMIN and STOREKEEPER accounts are excluded.
                $stmt = $pdo->prepare("
                    SELECT
                        u.id,
                        u.staff_id
                    FROM users u
                    INNER JOIN roles r
                        ON r.id = u.role_id
                    INNER JOIN staff s
                        ON s.id = u.staff_id
                    WHERE
                        r.role_name = 'STAFF'
                        AND u.is_active = 1
                        AND s.is_active = 1
                        AND s.staff_no = :staff_no
                        AND (
                            LOWER(u.email) = :user_email
                            OR LOWER(s.email) = :staff_email
                        )
                    LIMIT 1
                ");

                $stmt->execute([
                    ':staff_no' => $staff_no,
                    ':user_email' => $email,
                    ':staff_email' => $email
                ]);

                $user = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$user) {
                    $message = 'The supplied details do not match an active Staff account.';
                    $message_type = 'error';

                } else {

                    $hashed_password = password_hash(
                        $password,
                        PASSWORD_DEFAULT
                    );

                    $update = $pdo->prepare("
                        UPDATE users
                        SET password = :password
                        WHERE id = :user_id
                        LIMIT 1
                    ");

                    $update->execute([
                        ':password' => $hashed_password,
                        ':user_id' => $user['id']
                    ]);

                    // Clear recovery attempts after success.
                    $_SESSION['forgot_attempts'] = [];

                    // Generate a fresh CSRF token.
                    $_SESSION['csrf_forgot_password'] =
                        bin2hex(random_bytes(32));

                    $message = 'Your password has been changed successfully. You can now log in.';
                    $message_type = 'success';
                }

            } catch (PDOException $e) {
                error_log('OMP Forgot Password Error: ' . $e->getMessage());

                $message = 'A system error occurred. Please contact the Administrator.';
                $message_type = 'error';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Forgot Password | OMP Stock Management</title>

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            min-height: 100vh;
            font-family: Arial, sans-serif;
            background: #f1f5f9;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
        }

        .container {
            width: 100%;
            max-width: 440px;
            background: #ffffff;
            padding: 35px;
            border-radius: 12px;
            box-shadow: 0 5px 25px rgba(0,0,0,0.08);
        }

        .logo {
            text-align: center;
            margin-bottom: 18px;
        }

        .logo img {
            width: 100px;
            height: 100px;
            object-fit: contain;
        }

        h2 {
            text-align: center;
            color: #153e63;
            margin: 0 0 8px;
            font-size: 23px;
        }

        .subtitle {
            text-align: center;
            color: #64748b;
            font-size: 13px;
            line-height: 1.6;
            margin-bottom: 25px;
        }

        .form-group {
            margin-bottom: 17px;
        }

        label {
            display: block;
            font-size: 13px;
            font-weight: 600;
            color: #334155;
            margin-bottom: 7px;
        }

        input {
            width: 100%;
            padding: 12px 13px;
            border: 1px solid #cbd5e1;
            border-radius: 7px;
            font-size: 14px;
            outline: none;
        }

        input:focus {
            border-color: #205783;
            box-shadow: 0 0 0 3px rgba(32,87,131,0.10);
        }

        .password-wrapper {
            position: relative;
        }

        .password-wrapper input {
            padding-right: 45px;
        }

        .toggle-password {
            position: absolute;
            right: 10px;
            top: 50%;
            transform: translateY(-50%);
            border: none;
            background: transparent;
            cursor: pointer;
            color: #64748b;
            padding: 5px;
        }

        .toggle-password svg {
            width: 20px;
            height: 20px;
        }

        .submit-btn {
            width: 100%;
            padding: 13px;
            border: none;
            border-radius: 7px;
            background: #153e63;
            color: white;
            font-size: 15px;
            font-weight: 600;
            cursor: pointer;
            margin-top: 5px;
        }

        .submit-btn:hover {
            background: #205783;
        }

        .message {
            padding: 12px;
            border-radius: 7px;
            font-size: 13px;
            line-height: 1.5;
            margin-bottom: 18px;
        }

        .message.error {
            background: #fee2e2;
            color: #991b1b;
        }

        .message.success {
            background: #dcfce7;
            color: #166534;
        }

        .back-link {
            text-align: center;
            margin-top: 22px;
            font-size: 13px;
        }

        .back-link a {
            color: #205783;
            text-decoration: none;
            font-weight: 600;
        }

        .back-link a:hover {
            text-decoration: underline;
        }

        .admin-note {
            margin-top: 22px;
            padding: 12px;
            background: #f1f5f9;
            border-radius: 7px;
            color: #475569;
            font-size: 12px;
            line-height: 1.6;
        }
    </style>
</head>

<body>

<div class="container">

    <div class="logo">
        <img src="../assets/images/ocgs-logo.png"
             alt="OCGS Logo"
             onerror="this.style.display='none';">
    </div>

    <h2>Forgot Password?</h2>

    <div class="subtitle">
        Enter your registered email and Staff Number
        to create a new password.
    </div>

    <?php if ($message !== ''): ?>
        <div class="message <?= htmlspecialchars($message_type) ?>">
            <?= htmlspecialchars($message) ?>

            <?php if ($message_type === 'success'): ?>
                <br><br>
                <a href="login.php">Go to Login</a>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if ($message_type !== 'success'): ?>

        <form method="POST" action="">

            <input type="hidden"
                   name="csrf_token"
                   value="<?= htmlspecialchars($_SESSION['csrf_forgot_password']) ?>">

            <div class="form-group">
                <label>Email Address</label>
                <input
                    type="email"
                    name="email"
                    placeholder="Enter your registered email"
                    autocomplete="email"
                    required
                >
            </div>

            <div class="form-group">
                <label>Staff Number</label>
                <input
                    type="text"
                    name="staff_no"
                    placeholder="Enter your Staff Number"
                    required
                >
            </div>

            <div class="form-group">
                <label>New Password</label>

                <div class="password-wrapper">
                    <input
                        type="password"
                        name="new_password"
                        id="new_password"
                        placeholder="Enter new password"
                        autocomplete="new-password"
                        required
                    >

                    <button type="button"
                            class="toggle-password"
                            onclick="togglePassword('new_password', this)"
                            aria-label="Show password">
                        <svg viewBox="0 0 24 24" fill="none"
                             stroke="currentColor" stroke-width="2">
                            <path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/>
                            <circle cx="12" cy="12" r="3"/>
                        </svg>
                    </button>
                </div>
            </div>

            <div class="form-group">
                <label>Confirm New Password</label>

                <div class="password-wrapper">
                    <input
                        type="password"
                        name="confirm_password"
                        id="confirm_password"
                        placeholder="Confirm new password"
                        autocomplete="new-password"
                        required
                    >

                    <button type="button"
                            class="toggle-password"
                            onclick="togglePassword('confirm_password', this)"
                            aria-label="Show password">
                        <svg viewBox="0 0 24 24" fill="none"
                             stroke="currentColor" stroke-width="2">
                            <path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/>
                            <circle cx="12" cy="12" r="3"/>
                        </svg>
                    </button>
                </div>
            </div>

            <button type="submit" class="submit-btn">
                RESET PASSWORD
            </button>

        </form>

    <?php endif; ?>

    <div class="admin-note">
        <strong>STOREKEEPER:</strong>
        Please contact the System Administrator to reset your password.
    </div>

    <div class="back-link">
        <a href="login.php">← Back to Login</a>
    </div>

</div>

<script>
function togglePassword(inputId, button) {
    const input = document.getElementById(inputId);

    if (input.type === 'password') {
        input.type = 'text';
        button.setAttribute('aria-label', 'Hide password');
    } else {
        input.type = 'password';
        button.setAttribute('aria-label', 'Show password');
    }
}
</script>

</body>
</html>
