
<?php
session_start();

require_once __DIR__ . '/../config/database.php';

// --------------------------------------------------
// REDIRECT LOGGED-IN USERS
// --------------------------------------------------

function omp_login_redirect(string $role): void
{
    $role = strtoupper(trim($role));

    if ($role === 'ADMIN') {
        header('Location: ../admin/dashboard.php');
        exit;
    }

    if ($role === 'STOREKEEPER') {
        header('Location: ../storekeeper/dashboard.php');
        exit;
    }

    if ($role === 'STAFF') {
        header('Location: ../staff/staff_dashboard.php');
        exit;
    }

    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();

        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            $params['secure'],
            $params['httponly']
        );
    }

    session_destroy();

    header('Location: login.php');
    exit;
}

// Redirect already logged-in users.
if (isset($_SESSION['user_id'])) {
    omp_login_redirect(
        $_SESSION['role'] ?? $_SESSION['role_name'] ?? ''
    );
}

// --------------------------------------------------
// LOGIN PROCESS
// --------------------------------------------------

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $email = strtolower(trim($_POST['email'] ?? ''));
    $password = $_POST['password'] ?? '';

    if (
        !filter_var($email, FILTER_VALIDATE_EMAIL) ||
        $password === ''
    ) {
        $error = 'Please enter a valid email address and password.';
    } else {

        try {

            $stmt = $pdo->prepare("
                SELECT
                    u.id,
                    u.staff_id,
                    u.full_name,
                    u.email,
                    u.password,
                    u.is_active,
                    r.role_name,
                    s.is_active AS staff_is_active

                FROM users u

                INNER JOIN roles r
                    ON r.id = u.role_id

                LEFT JOIN staff s
                    ON s.id = u.staff_id

                WHERE u.email = :email

                LIMIT 1
            ");

            $stmt->execute([
                'email' => $email
            ]);

            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            if (
                !$user ||
                !password_verify($password, $user['password'])
            ) {

                $error = 'Email or password is incorrect.';

            } elseif ((int)$user['is_active'] !== 1) {

                $error = 'Your account has been suspended. Please contact the Administrator.';

            } else {

                $role = strtoupper(
                    trim($user['role_name'] ?? '')
                );

                if (
                    $role === 'STAFF' &&
                    (
                        empty($user['staff_id']) ||
                        $user['staff_is_active'] === null ||
                        (int)$user['staff_is_active'] !== 1
                    )
                ) {

                    $error = 'Your account is not linked to an active staff record. Please contact the Administrator.';

                } elseif (
                    !in_array(
                        $role,
                        ['ADMIN', 'STOREKEEPER', 'STAFF'],
                        true
                    )
                ) {

                    $error = 'Your account does not have permission to login.';

                } else {

                    session_regenerate_id(true);

                    $_SESSION['user_id'] = (int)$user['id'];
                    $_SESSION['full_name'] = $user['full_name'];
                    $_SESSION['email'] = $user['email'];
                    $_SESSION['role'] = $role;
                    $_SESSION['role_name'] = $role;

                    if ($role === 'STAFF') {
                        $_SESSION['staff_id'] = (int)$user['staff_id'];
                    } else {
                        unset($_SESSION['staff_id']);
                    }

                    $updateLogin = $pdo->prepare("
                        UPDATE users
                        SET last_login = NOW()
                        WHERE id = ?
                    ");

                    $updateLogin->execute([
                        (int)$user['id']
                    ]);

                    omp_login_redirect($role);
                }
            }

        } catch (PDOException $e) {

            error_log('OMP login error: ' . $e->getMessage());

            $error = 'Unable to login at the moment. Please try again.';
        }
    }
}

function h($value): string
{
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}
?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>OMP | Secure Login</title>

<style>

* {
    box-sizing: border-box;
    margin: 0;
    padding: 0;
    font-family: Arial, Helvetica, sans-serif;
}

body {
    min-height: 100vh;
    background: linear-gradient(135deg, #eaf0f7, #f5f8fc);
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 20px;
    color: #243447;
}

.login-card {
    width: 100%;
    max-width: 430px;
    background: #ffffff;
    padding: 38px;
    border-radius: 14px;
    box-shadow: 0 12px 40px rgba(21, 62, 99, 0.10);
    border: 1px solid #e7edf4;
}

/* BRAND */

.brand {
    text-align: center;
    margin-bottom: 30px;
}

.logo {
    width: 105px;
    height: 105px;
    object-fit: contain;
    display: block;
    margin: 0 auto 17px;
}

.brand h1 {
    color: #153e63;
    font-size: 27px;
    letter-spacing: 1px;
    margin-bottom: 8px;
}

.brand p {
    color: #64748b;
    font-size: 13px;
    line-height: 1.7;
}

/* FORM */

.form-title {
    color: #153e63;
    font-size: 19px;
    margin-bottom: 7px;
}

.form-description {
    color: #8190a5;
    font-size: 12px;
    margin-bottom: 23px;
    line-height: 1.5;
}

.form-group {
    margin-bottom: 19px;
}

label {
    display: block;
    margin-bottom: 8px;
    color: #334155;
    font-size: 13px;
    font-weight: bold;
}

.input-wrapper {
    position: relative;
}

input {
    width: 100%;
    padding: 13px 14px;
    border: 1px solid #cbd5e1;
    border-radius: 7px;
    font-size: 14px;
    outline: none;
    background: #ffffff;
    color: #243447;
}

input:focus {
    border-color: #205783;
    box-shadow: 0 0 0 3px rgba(32, 87, 131, 0.09);
}

.password-input {
    padding-right: 48px;
}

/* PASSWORD EYE ICON */

.password-toggle {
    position: absolute;
    right: 10px;
    top: 50%;
    transform: translateY(-50%);
    width: 32px;
    height: 32px;
    display: flex;
    align-items: center;
    justify-content: center;
    border: none;
    background: transparent;
    color: #64748b;
    cursor: pointer;
    border-radius: 5px;
    padding: 5px;
}

.password-toggle:hover {
    background: #f0f4f8;
    color: #153e63;
}

.password-toggle svg {
    width: 20px;
    height: 20px;
    fill: none;
    stroke: currentColor;
    stroke-width: 1.8;
    stroke-linecap: round;
    stroke-linejoin: round;
}

/* FORGOT PASSWORD */

.forgot-password {
    display: block;
    text-align: right;
    margin-top: -7px;
    margin-bottom: 22px;
}

.forgot-password a {
    color: #205783;
    text-decoration: none;
    font-size: 12px;
    font-weight: bold;
}

.forgot-password a:hover {
    text-decoration: underline;
}

/* LOGIN BUTTON */

.login-button {
    width: 100%;
    padding: 14px;
    background: #153e63;
    color: white;
    border: none;
    border-radius: 7px;
    font-size: 14px;
    font-weight: bold;
    cursor: pointer;
    transition: .2s;
}

.login-button:hover {
    background: #205783;
}

/* ERROR */

.error {
    background: #fee2e2;
    color: #991b1b;
    padding: 12px;
    border-radius: 7px;
    font-size: 12px;
    margin-bottom: 20px;
    line-height: 1.5;
    border: 1px solid #fecaca;
}

/* FOOTER */

.footer {
    text-align: center;
    color: #94a3b8;
    font-size: 11px;
    margin-top: 27px;
    line-height: 1.7;
}

.footer strong {
    color: #64748b;
}

/* MOBILE */

@media (max-width: 480px) {

    .login-card {
        padding: 27px 22px;
    }

    .logo {
        width: 90px;
        height: 90px;
    }

    .brand h1 {
        font-size: 24px;
    }
}

</style>

</head>

<body>

<div class="login-card">

    <!-- OCGS BRAND -->

    <div class="brand">

        <img
            src="../assets/images/ocgs.png"
            alt="OCGS Official Logo"
            class="logo"
        >

    

        <p>
            Stock Management System </p>
        <p>
            Office of the Chief Government Statistician - Pemba
        </p>

    </div>

    <!-- LOGIN FORM -->

    <?php if ($error !== ''): ?>

        <div class="error">
            <?= h($error) ?>
        </div>

    <?php endif; ?>

    <form method="POST" action="">

        <div class="form-group">

            <label for="email">Email Address</label>

            <input
                type="email"
                id="email"
                name="email"
                placeholder="Enter your email address"
                autocomplete="username"
                value="<?= h($_POST['email'] ?? '') ?>"
                required
            >

        </div>

        <div class="form-group">

            <label for="password">Password</label>

            <div class="input-wrapper">

                <input
                    type="password"
                    id="password"
                    name="password"
                    class="password-input"
                    placeholder="Enter your password"
                    autocomplete="current-password"
                    required
                >

                <button
                    type="button"
                    class="password-toggle"
                    id="togglePassword"
                    aria-label="Show password"
                    aria-pressed="false"
                    title="Show password"
                >

                    <!-- Eye icon -->
                    <svg
                        id="eyeIcon"
                        viewBox="0 0 24 24"
                        aria-hidden="true"
                    >
                        <path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7-10-7-10-7z"/>
                        <circle cx="12" cy="12" r="3"/>
                    </svg>

                    <!-- Eye off icon -->
                    <svg
                        id="eyeOffIcon"
                        viewBox="0 0 24 24"
                        aria-hidden="true"
                        style="display:none;"
                    >
                        <path d="M3 3l18 18"/>
                        <path d="M10.6 10.6a2 2 0 0 0 2.8 2.8"/>
                        <path d="M9.9 5.2A10.8 10.8 0 0 1 12 5c6.4 0 10 7 10 7a16 16 0 0 1-3.1 3.9"/>
                        <path d="M6.2 6.2C3.5 8.1 2 12 2 12s3.6 7 10 7c1.2 0 2.3-.3 3.3-.7"/>
                    </svg>

                </button>

            </div>

        </div>

        <div class="forgot-password">

            <a href="forgot_password.php">
                Forgot Password?
            </a>

        </div>

        <button
            type="submit"
            class="login-button"
        >
            LOGIN
        </button>

    </form>

    <div class="footer">

        &copy; <?= date('Y') ?> OMP. All Rights Reserved.

    </div>

</div>

<script>

// SHOW / HIDE PASSWORD USING EYE ICON

const passwordInput = document.getElementById('password');
const togglePassword = document.getElementById('togglePassword');
const eyeIcon = document.getElementById('eyeIcon');
const eyeOffIcon = document.getElementById('eyeOffIcon');

togglePassword.addEventListener('click', function () {

    const isPasswordHidden = passwordInput.type === 'password';

    if (isPasswordHidden) {

        passwordInput.type = 'text';

        eyeIcon.style.display = 'none';
        eyeOffIcon.style.display = 'block';

        togglePassword.setAttribute('aria-label', 'Hide password');
        togglePassword.setAttribute('title', 'Hide password');
        togglePassword.setAttribute('aria-pressed', 'true');

    } else {

        passwordInput.type = 'password';

        eyeIcon.style.display = 'block';
        eyeOffIcon.style.display = 'none';

        togglePassword.setAttribute('aria-label', 'Show password');
        togglePassword.setAttribute('title', 'Show password');
        togglePassword.setAttribute('aria-pressed', 'false');

    }

});

</script>

</body>
</html>
