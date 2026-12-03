<?php
require_once 'config/session.php';

// Log logout activity before destroying session
if (isLoggedIn()) {
    logUserActivity('logout', "User logged out");
}

$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $cookie = session_get_cookie_params();
    setcookie(session_name(), '', [
        'expires' => time() - 42000,
        'path' => $cookie['path'],
        'domain' => $cookie['domain'],
        'secure' => $cookie['secure'],
        'httponly' => $cookie['httponly'],
        'samesite' => $cookie['samesite'] ?? 'Lax',
    ]);
}
session_destroy();
header('Location: login.php' . (isset($_GET['switch']) ? '?switched=1' : ''));
exit();
?>
