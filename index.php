<?php
session_start();

if (!isset($_SESSION['user_id'], $_SESSION['role'])) {
    header('Location: login.php');
    exit;
}

$roleRoutes = [
    'admin_agriculturist' => 'admin_dashboard.php',
    'seed_inspector'      => 'seed_inspector_dashboard.php',
    'field_technician'    => 'field_technician_dashboard.php',
];

$target = $roleRoutes[$_SESSION['role']] ?? 'login.php';
header('Location: ' . $target);
exit;