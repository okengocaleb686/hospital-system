<?php
// auth.php - Authentication check for protected pages
require_once __DIR__ . '/db.php';
session_start();

function requireAuth($allowedRoles = null) {
    if (!isset($_SESSION['user_id'])) {
        header('Location: index.html');
        exit;
    }

    if ($allowedRoles && !in_array($_SESSION['user_role'], $allowedRoles)) {
        http_response_code(403);
        die('Access denied');
    }

    return [
        'id' => $_SESSION['user_id'],
        'name' => $_SESSION['user_name'],
        'role' => $_SESSION['user_role'],
        'email' => $_SESSION['user_email']
    ];
}

function isLoggedIn() {
    return isset($_SESSION['user_id']);
}

function getCurrentUser() {
    if (!isLoggedIn()) return null;
    return [
        'id' => $_SESSION['user_id'],
        'name' => $_SESSION['user_name'],
        'role' => $_SESSION['user_role'],
        'email' => $_SESSION['user_email']
    ];
}
?>