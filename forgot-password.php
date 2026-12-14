<?php
// forgot-password.php - Handle password reset request
require_once __DIR__ . '/db.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);
$email = trim($input['email'] ?? '');

if (!$email) {
    echo json_encode(['success' => false, 'message' => 'Email is required']);
    exit;
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    echo json_encode(['success' => false, 'message' => 'Invalid email format']);
    exit;
}

try {
    // Check if user exists
    $stmt = $pdo->prepare("SELECT id, full_name, role FROM users WHERE email = ?");
    $stmt->execute([$email]);
    $user = $stmt->fetch();

    // Always return success for security (don't reveal if email exists)
    if ($user) {
        // Generate reset token (in production, use a more secure method)
        $token = bin2hex(random_bytes(32));
        $expires = date('Y-m-d H:i:s', strtotime('+1 hour'));

        // Store token in database (you'd need a password_resets table)
        // For now, just log it
        error_log("Password reset token for {$email}: {$token} (expires: {$expires})");
        
        // In production, send email with reset link
        // mail($email, 'Password Reset', "Click here to reset: yourdomain.com/reset-password.php?token={$token}");
    }

    // Always return success message for security
    echo json_encode([
        'success' => true,
        'message' => 'If an account with that email exists, a password reset link has been sent.',
        'redirect' => 'index.html'
    ]);
} catch (PDOException $e) {
    error_log("Forgot password error: " . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'Request failed. Please try again.']);
}
?>