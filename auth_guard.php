<?php
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

function requireLoggedInJson(): array {
    if (!isset($_SESSION['user_id'], $_SESSION['role'])) {
        http_response_code(401);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Authentication required. Please log in first.']);
        exit;
    }

    return [
        'id'        => (int)$_SESSION['user_id'],
        'full_name' => (string)($_SESSION['full_name'] ?? 'OMAg Labo User'),
        'role'      => (string)$_SESSION['role'],
    ];
}

function requireRoleJson(array $allowedRoles): array {
    $user = requireLoggedInJson();
    if (!in_array($user['role'], $allowedRoles, true)) {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode([
            'error' => 'Access denied for role "' . $user['role'] . '".'
        ]);
        exit;
    }
    return $user;
}