
<?php

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/**
 * OMP Role Permissions
 * Huthibitisha login na role ya mtumiaji.
 */

function omp_require_roles(array $allowed_roles): void
{
    // Hakikisha mtumiaji ameingia
    if (!isset($_SESSION['user_id'])) {
        header('Location: ../auth/login.php');
        exit;
    }

    // Pata role ya mtumiaji
    $role = strtoupper(trim(
        $_SESSION['role_name'] ?? $_SESSION['role'] ?? ''
    ));

    // Zuia mtumiaji asiye na ruhusa
    if (!in_array($role, $allowed_roles, true)) {
        header('Location: dashboard.php');
        exit;
    }
}
