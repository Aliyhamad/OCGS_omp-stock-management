
<?php
session_start();

require_once __DIR__ . '/../config/database.php';

// Admin only
if (!isset($_SESSION['user_id'])) {
    header('Location: ../auth/login.php');
    exit;
}

$role = strtoupper($_SESSION['role_name'] ?? $_SESSION['role'] ?? '');

if ($role !== 'ADMIN') {
    http_response_code(403);
    exit('Access denied. Administrator only.');
}

// Escape output
function h($value)
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

// Default settings
$defaults = [
    'institution_name'          => 'Ofisi ya Mtakwimu Pemba',
    'institution_abbreviation' => 'OMP',
    'office_department'        => 'Store / Inventory',
    'contact_email'            => '',
    'phone_number'              => '',
    'timezone'                  => 'Africa/Dar_es_Salaam',
    'date_format'               => 'd/m/Y',
    'report_title'              => 'OMP STOCK MANAGEMENT REPORT',
    'report_footer'             => 'Ofisi ya Mtakwimu Pemba',
    'default_stock_alert'       => '5'
];

$settings = $defaults;
$message = '';
$messageType = '';

// CSRF token
if (empty($_SESSION['settings_csrf'])) {
    $_SESSION['settings_csrf'] = bin2hex(random_bytes(32));
}

// Load settings from database
try {
    $stmt = $pdo->query("
        SELECT setting_key, setting_value
        FROM settings
    ");

    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        if (array_key_exists($row['setting_key'], $settings)) {
            $settings[$row['setting_key']] = $row['setting_value'];
        }
    }
} catch (PDOException $e) {
    error_log('OMP Settings Load Error: ' . $e->getMessage());

    $message = 'Imeshindikana kusoma mipangilio ya mfumo.';
    $messageType = 'error';
}

// Save settings
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = $_POST['csrf_token'] ?? '';

    if (
        !is_string($csrfToken) ||
        !hash_equals($_SESSION['settings_csrf'], $csrfToken)
    ) {
        $message = 'Ombi lako halijathibitishwa. Tafadhali refresh page.';
        $messageType = 'error';
    } else {
        $submitted = [];

        foreach ($defaults as $key => $defaultValue) {
            $submitted[$key] = trim((string)($_POST[$key] ?? ''));
        }

        if (
            $submitted['institution_name'] === '' ||
            $submitted['institution_abbreviation'] === '' ||
            $submitted['report_title'] === ''
        ) {
            $message = 'Jaza Institution Name, Abbreviation na Report Title.';
            $messageType = 'error';
        } elseif (
            $submitted['contact_email'] !== '' &&
            !filter_var($submitted['contact_email'], FILTER_VALIDATE_EMAIL)
        ) {
            $message = 'Email uliyoingiza si sahihi.';
            $messageType = 'error';
        } elseif (
            !is_numeric($submitted['default_stock_alert']) ||
            (float)$submitted['default_stock_alert'] < 0
        ) {
            $message = 'Stock Alert lazima iwe namba isiyopungua sifuri.';
            $messageType = 'error';
        } elseif (
            !in_array(
                $submitted['date_format'],
                ['d/m/Y', 'Y-m-d', 'd-m-Y'],
                true
            )
        ) {
            $message = 'Date Format uliyochagua si sahihi.';
            $messageType = 'error';
        } elseif (
            !in_array(
                $submitted['timezone'],
                ['Africa/Dar_es_Salaam', 'UTC'],
                true
            )
        ) {
            $message = 'Timezone uliyochagua si sahihi.';
            $messageType = 'error';
        } else {
            try {
                $pdo->beginTransaction();

                $saveStmt = $pdo->prepare("
                    INSERT INTO settings (setting_key, setting_value)
                    VALUES (:setting_key, :setting_value)
                    ON DUPLICATE KEY UPDATE
                        setting_value = VALUES(setting_value)
                ");

                foreach ($submitted as $key => $value) {
                    $saveStmt->execute([
                        ':setting_key'   => $key,
                        ':setting_value' => $value
                    ]);
                }

                $pdo->commit();

                $settings = $submitted;

                $message = 'System Settings zimehifadhiwa vizuri.';
                $messageType = 'success';

                // Renew CSRF token
                $_SESSION['settings_csrf'] = bin2hex(random_bytes(32));

            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                error_log('OMP Settings Save Error: ' . $e->getMessage());

                $message = 'Imeshindikana kuhifadhi mipangilio. Tafadhali jaribu tena.';
                $messageType = 'error';
            }
        }

        // Keep submitted values visible if validation fails
        if ($messageType === 'error' && isset($submitted)) {
            $settings = array_merge($settings, $submitted);
        }
    }
}

// Apply selected timezone
if (in_array(
    $settings['timezone'],
    ['Africa/Dar_es_Salaam', 'UTC'],
    true
)) {
    date_default_timezone_set($settings['timezone']);
}

$userName = $_SESSION['full_name'] ?? 'Administrator';
$userEmail = $_SESSION['email'] ?? '';
?>
<!DOCTYPE html>
<html lang="sw">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>System Configuration | OMP</title>

    <link rel="stylesheet"
          href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">

    <style>
        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        body {
            font-family: "Segoe UI", Arial, sans-serif;
            background: #f3f6fb;
            color: #263445;
        }

        .topbar {
            min-height: 76px;
            background: #ffffff;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            padding: 15px 30px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.05);
            border-bottom: 1px solid #e9edf3;
        }

        .top-left {
            display: flex;
            align-items: center;
            gap: 14px;
        }

        .brand-icon {
            width: 43px;
            height: 43px;
            background: #17365d;
            color: #ffffff;
            border-radius: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 20px;
        }

        .top-title h1 {
            font-size: 19px;
            color: #17365d;
            margin-bottom: 4px;
        }

        .top-title p {
            font-size: 12px;
            color: #8491a2;
        }

        .top-actions {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .top-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 9px;
            padding: 11px 16px;
            border-radius: 7px;
            text-decoration: none;
            font-size: 13px;
            font-weight: 600;
            transition: 0.2s;
            white-space: nowrap;
        }

        .btn-back {
            background: #eaf0f8;
            color: #17365d;
        }

        .btn-back:hover {
            background: #dce7f5;
        }

        .btn-logout {
            background: #fff0f0;
            color: #b42323;
        }

        .btn-logout:hover {
            background: #ffe0e0;
        }

        .container {
            max-width: 1150px;
            margin: 0 auto;
            padding: 30px 22px;
        }

        .page-heading {
            margin-bottom: 25px;
        }

        .page-heading h2 {
            color: #17365d;
            font-size: 25px;
            margin-bottom: 8px;
        }

        .page-heading p {
            color: #748195;
            font-size: 14px;
            line-height: 1.6;
        }

        .message {
            padding: 14px 17px;
            border-radius: 8px;
            margin-bottom: 20px;
            font-size: 14px;
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .message.success {
            background: #e8f7ee;
            color: #187443;
            border: 1px solid #b8e6cb;
        }

        .message.error {
            background: #fff0f0;
            color: #b42323;
            border: 1px solid #f0c2c2;
        }

        .settings-card {
            background: #ffffff;
            border-radius: 12px;
            box-shadow: 0 4px 18px rgba(25, 45, 75, 0.05);
            margin-bottom: 22px;
            overflow: hidden;
            border: 1px solid #edf0f5;
        }

        .card-header {
            padding: 20px 24px;
            border-bottom: 1px solid #edf0f5;
            display: flex;
            align-items: center;
            gap: 13px;
        }

        .card-icon {
            width: 42px;
            height: 42px;
            background: #eaf0f8;
            color: #17365d;
            border-radius: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 17px;
            flex-shrink: 0;
        }

        .card-header h3 {
            color: #17365d;
            font-size: 16px;
            margin-bottom: 5px;
        }

        .card-header p {
            color: #8994a4;
            font-size: 12px;
        }

        .card-body {
            padding: 24px;
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 20px;
        }

        .form-group {
            display: flex;
            flex-direction: column;
            gap: 8px;
        }

        .form-group.full {
            grid-column: 1 / -1;
        }

        label {
            color: #46566b;
            font-size: 13px;
            font-weight: 600;
        }

        input,
        select,
        textarea {
            width: 100%;
            padding: 12px 13px;
            border: 1px solid #dce3ec;
            border-radius: 7px;
            font-size: 14px;
            color: #263445;
            background: #ffffff;
            outline: none;
            font-family: inherit;
        }

        input:focus,
        select:focus,
        textarea:focus {
            border-color: #4677b5;
            box-shadow: 0 0 0 3px rgba(70,119,181,0.10);
        }

        textarea {
            resize: vertical;
            min-height: 95px;
        }

        .help-text {
            color: #8a96a6;
            font-size: 12px;
            line-height: 1.5;
        }

        .form-actions {
            display: flex;
            justify-content: flex-end;
            gap: 12px;
            margin-top: 25px;
        }

        .btn {
            border: none;
            border-radius: 7px;
            padding: 12px 20px;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 9px;
        }

        .btn-primary {
            background: #17365d;
            color: #ffffff;
        }

        .btn-primary:hover {
            background: #244c7b;
        }

        .footer-note {
            text-align: center;
            color: #9aa4b2;
            font-size: 12px;
            padding: 25px 0 10px;
        }

        @media (max-width: 700px) {
            .topbar {
                align-items: flex-start;
                flex-direction: column;
                padding: 18px;
            }

            .top-actions {
                width: 100%;
            }

            .top-btn {
                flex: 1;
            }

            .container {
                padding: 22px 14px;
            }

            .form-grid {
                grid-template-columns: 1fr;
            }

            .form-group.full {
                grid-column: auto;
            }

            .card-body {
                padding: 18px;
            }

            .card-header {
                padding: 18px;
            }

            .form-actions {
                flex-direction: column;
            }

            .form-actions .btn {
                width: 100%;
            }

            .page-heading h2 {
                font-size: 22px;
            }
        }
    </style>
</head>

<body>

<header class="topbar">
    <div class="top-left">
        <div class="brand-icon">
            <i class="fa-solid fa-gear"></i>
        </div>

        <div class="top-title">
            <h1>System Configuration</h1>
            <p>OMP Stock Management System</p>
        </div>
    </div>

    <div class="top-actions">
        <a href="dashboard.php" class="top-btn btn-back">
            <i class="fa-solid fa-arrow-left"></i>
            Back to Dashboard
        </a>

        <a href="../auth/logout.php" class="top-btn btn-logout">
            <i class="fa-solid fa-right-from-bracket"></i>
            Logout
        </a>
    </div>
</header>

<main class="container">

    <div class="page-heading">
        <h2>System Configuration</h2>
        <p>
            Configure institution information, regional preferences,
            stock alerts and report appearance.
        </p>
    </div>

    <?php if ($message !== ''): ?>
        <div class="message <?= h($messageType) ?>">
            <i class="fa-solid <?= $messageType === 'success'
                ? 'fa-circle-check'
                : 'fa-circle-exclamation' ?>"></i>

            <?= h($message) ?>
        </div>
    <?php endif; ?>

    <form method="POST" action="settings.php">

        <input type="hidden"
               name="csrf_token"
               value="<?= h($_SESSION['settings_csrf']) ?>">

        <!-- Institution Information -->
        <section class="settings-card">

            <div class="card-header">
                <div class="card-icon">
                    <i class="fa-solid fa-building"></i>
                </div>

                <div>
                    <h3>Institution Information</h3>
                    <p>Taarifa za taasisi na ofisi</p>
                </div>
            </div>

            <div class="card-body">
                <div class="form-grid">

                    <div class="form-group">
                        <label for="institution_name">
                            Institution Name *
                        </label>

                        <input type="text"
                               id="institution_name"
                               name="institution_name"
                               value="<?= h($settings['institution_name']) ?>"
                               required
                               maxlength="200">
                    </div>

                    <div class="form-group">
                        <label for="institution_abbreviation">
                            Institution Abbreviation *
                        </label>

                        <input type="text"
                               id="institution_abbreviation"
                               name="institution_abbreviation"
                               value="<?= h($settings['institution_abbreviation']) ?>"
                               required
                               maxlength="50">
                    </div>

                    <div class="form-group">
                        <label for="office_department">
                            Office / Department
                        </label>

                        <input type="text"
                               id="office_department"
                               name="office_department"
                               value="<?= h($settings['office_department']) ?>"
                               maxlength="150">
                    </div>

                    <div class="form-group">
                        <label for="contact_email">
                            Contact Email
                        </label>

                        <input type="email"
                               id="contact_email"
                               name="contact_email"
                               value="<?= h($settings['contact_email']) ?>"
                               maxlength="150">
                    </div>

                    <div class="form-group">
                        <label for="phone_number">
                            Phone Number
                        </label>

                        <input type="text"
                               id="phone_number"
                               name="phone_number"
                               value="<?= h($settings['phone_number']) ?>"
                               maxlength="50">
                    </div>

                </div>
            </div>
        </section>

        <!-- Regional Settings -->
        <section class="settings-card">

            <div class="card-header">
                <div class="card-icon">
                    <i class="fa-solid fa-calendar-days"></i>
                </div>

                <div>
                    <h3>Regional Settings</h3>
                    <p>Muundo wa tarehe na muda wa mfumo</p>
                </div>
            </div>

            <div class="card-body">
                <div class="form-grid">

                    <div class="form-group">
                        <label for="timezone">Timezone</label>

                        <select id="timezone" name="timezone">
                            <option value="Africa/Dar_es_Salaam"
                                <?= $settings['timezone'] === 'Africa/Dar_es_Salaam'
                                    ? 'selected' : '' ?>>
                                Africa/Dar es Salaam (Tanzania)
                            </option>

                            <option value="UTC"
                                <?= $settings['timezone'] === 'UTC'
                                    ? 'selected' : '' ?>>
                                UTC
                            </option>
                        </select>
                    </div>

                    <div class="form-group">
                        <label for="date_format">Date Format</label>

                        <select id="date_format" name="date_format">
                            <option value="d/m/Y"
                                <?= $settings['date_format'] === 'd/m/Y'
                                    ? 'selected' : '' ?>>
                                DD/MM/YYYY
                            </option>

                            <option value="Y-m-d"
                                <?= $settings['date_format'] === 'Y-m-d'
                                    ? 'selected' : '' ?>>
                                YYYY-MM-DD
                            </option>

                            <option value="d-m-Y"
                                <?= $settings['date_format'] === 'd-m-Y'
                                    ? 'selected' : '' ?>>
                                DD-MM-YYYY
                            </option>
                        </select>
                    </div>

                </div>
            </div>
        </section>

        <!-- Stock Settings -->
        <section class="settings-card">

            <div class="card-header">
                <div class="card-icon">
                    <i class="fa-solid fa-boxes-stacked"></i>
                </div>

                <div>
                    <h3>Stock Settings</h3>
                    <p>Mipangilio ya tahadhari ya bidhaa</p>
                </div>
            </div>

            <div class="card-body">
                <div class="form-grid">

                    <div class="form-group">
                        <label for="default_stock_alert">
                            Default Stock Alert
                        </label>

                        <input type="number"
                               id="default_stock_alert"
                               name="default_stock_alert"
                               min="0"
                               step="0.001"
                               value="<?= h($settings['default_stock_alert']) ?>">

                        <span class="help-text">
                            Kiwango cha tahadhari cha jumla.
                            Minimum Stock ya kila item inaweza kutofautiana.
                        </span>
                    </div>

                </div>
            </div>
        </section>

        <!-- Reports Settings -->
        <section class="settings-card">

            <div class="card-header">
                <div class="card-icon">
                    <i class="fa-solid fa-file-invoice"></i>
                </div>

                <div>
                    <h3>Reports Settings</h3>
                    <p>Taarifa zitakazoonekana kwenye reports</p>
                </div>
            </div>

            <div class="card-body">
                <div class="form-grid">

                    <div class="form-group full">
                        <label for="report_title">
                            Report Title *
                        </label>

                        <input type="text"
                               id="report_title"
                               name="report_title"
                               value="<?= h($settings['report_title']) ?>"
                               required
                               maxlength="200">
                    </div>

                    <div class="form-group full">
                        <label for="report_footer">
                            Report Footer
                        </label>

                        <textarea id="report_footer"
                                  name="report_footer"
                                  maxlength="500"><?= h($settings['report_footer']) ?></textarea>
                    </div>

                </div>
            </div>
        </section>

        <div class="form-actions">
            <button type="submit" class="btn btn-primary">
                <i class="fa-solid fa-floppy-disk"></i>
                Save Settings
            </button>
        </div>

    </form>

    <div class="footer-note">
        OMP Stock Management System &copy; <?= date('Y') ?>
    </div>

</main>

</body>
</html>
