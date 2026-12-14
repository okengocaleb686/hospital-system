<?php
// signup.php - Handle user registration
require_once __DIR__ . '/db.php';
session_start();

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);
$fullName = trim($input['name'] ?? '');
$email = trim($input['email'] ?? '');
$password = $input['password'] ?? '';
$confirmPassword = $input['confirm-password'] ?? '';
$role = $input['role'] ?? '';
$terms = isset($input['terms']);

if (!$fullName || !$email || !$password || !$confirmPassword || !$role) {
    echo json_encode(['success' => false, 'message' => 'All fields are required']);
    exit;
}

if (!$terms) {
    echo json_encode(['success' => false, 'message' => 'You must agree to Terms and Conditions']);
    exit;
}

if ($password !== $confirmPassword) {
    echo json_encode(['success' => false, 'message' => 'Passwords do not match']);
    exit;
}

if (strlen($password) < 8) {
    echo json_encode(['success' => false, 'message' => 'Password must be at least 8 characters']);
    exit;
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    echo json_encode(['success' => false, 'message' => 'Invalid email format']);
    exit;
}

$validRoles = ['admin', 'doctor', 'nurse', 'staff', 'patient'];
if (!in_array($role, $validRoles)) {
    echo json_encode(['success' => false, 'message' => 'Invalid role selected']);
    exit;
}

try {
    // Check if email already exists
    $stmt = $pdo->prepare("SELECT id FROM users WHERE email = ?");
    $stmt->execute([$email]);
    if ($stmt->fetch()) {
        echo json_encode(['success' => false, 'message' => 'Email already registered']);
        exit;
    }

    // Hash password
    $passwordHash = password_hash($password, PASSWORD_DEFAULT);

    // Insert user
    $stmt = $pdo->prepare("INSERT INTO users (full_name, email, password_hash, role) VALUES (?, ?, ?, ?)");
    $stmt->execute([$fullName, $email, $passwordHash, $role]);
    $userId = $pdo->lastInsertId();

    // Auto-login after registration
    $_SESSION['user_id'] = $userId;
    $_SESSION['user_name'] = $fullName;
    $_SESSION['user_role'] = $role;
    $_SESSION['user_email'] = $email;

    $dashboards = [
        'admin' => 'admin dashboard.php',
        'doctor' => 'doctor dashboard.php',
        'nurse' => 'nurse dashboard.php',
        'staff' => 'staff dashboard.php',
        'patient' => 'patient dashboard.php'
    ];

    $redirect = $dashboards[$role] ?? 'home.html';

    echo json_encode([
        'success' => true,
        'message' => 'Account created successfully',
        'redirect' => $redirect,
        'user' => [
            'id' => $userId,
            'name' => $fullName,
            'role' => $role,
            'email' => $email
        ]
    ]);
} catch (PDOException $e) {
    error_log("Signup error: " . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'Registration failed. Please try again.']);
}
?>