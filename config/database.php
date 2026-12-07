
<?php

// OMP DATABASE CONFIGURATION

$host = 'localhost';
$dbname = 'omp_stock';
$username = 'root';
$password = '1234';

try {

    $pdo = new PDO(
        "mysql:host=$host;dbname=$dbname;charset=utf8mb4",
        $username,
        $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false
        ]
    );

} catch (PDOException $e) {

    error_log("OMP Database Error: " . $e->getMessage());

    http_response_code(500);
    exit("OMP cannot connect to the database. Please contact the administrator.");

}
