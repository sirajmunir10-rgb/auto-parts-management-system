
<?php
session_start();

require_once __DIR__ . '/../config/database.php';

// LOGOUT ACTIVITY
// Session destroy hone se pehle log save karein.
if (!empty($_SESSION['user_id'])) {
    log_activity(
        $pdo,
        'LOGOUT',
        'Logout kiya'
    );
}

// CLEAR SESSION DATA
$_SESSION = [];

// DELETE SESSION COOKIE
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

// DESTROY SESSION
session_destroy();

// REDIRECT TO LOGIN
header("Location: login.php");
exit;
