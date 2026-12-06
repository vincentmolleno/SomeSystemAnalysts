<?php
if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.use_strict_mode', '1');
    session_start();
}

header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');

// Only allow POST requests
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: login.php');
    exit;
}

// Simple session-based brute-force protection (5 failed attempts = 60s lockout)
$maxAttempts    = 5;
$lockoutSeconds = 60;
$_SESSION['login_failures'] ??= ['count' => 0, 'locked_until' => 0];

if ((int)$_SESSION['login_failures']['locked_until'] > time()) {
    $remaining = (int)$_SESSION['login_failures']['locked_until'] - time();
    header('Location: login.php?error=' . urlencode("Too many failed attempts. Please wait {$remaining} seconds and try again."));
    exit;
}

// Database configuration for seeds_labo
$host    = 'localhost';
$dbname  = 'seeds_labo';
$dbuser  = 'root';
$dbpass  = '';
$charset = 'utf8mb4';

$dsn = "mysql:host={$host};dbname={$dbname};charset={$charset}";
$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
];

try {
    $pdo = new PDO($dsn, $dbuser, $dbpass, $options);
} catch (PDOException $e) {
    error_log('Database connection error: ' . $e->getMessage());
    header('Location: login.php?error=' . urlencode('Unable to connect to the database. Please contact the system administrator.'));
    exit;
}

$username = trim((string)($_POST['username'] ?? ''));
$password = (string)($_POST['password'] ?? '');

if ($username === '' || $password === '') {
    header('Location: login.php?error=' . urlencode('Please enter both your username and password.'));
    exit;
}

try {
    $stmt = $pdo->prepare('
        SELECT id, full_name, position, role, username, password_hash, is_active
        FROM users
        WHERE username = :username
        LIMIT 1
    ');
    $stmt->execute([':username' => $username]);
    $user = $stmt->fetch();

    // Dummy hash prevents timing differences when a username does not exist
    $dummyHash = '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi';
    $hashToCheck = ($user && !empty($user['password_hash'])) ? $user['password_hash'] : $dummyHash;
    $passwordOk = password_verify($password, $hashToCheck);

    if ($user && (int)$user['is_active'] === 1 && $passwordOk) {
        // Reset failed attempt counter on successful login
        $_SESSION['login_failures'] = ['count' => 0, 'locked_until' => 0];

        session_regenerate_id(true);

        $_SESSION['user_id']   = (int)$user['id'];
        $_SESSION['full_name'] = $user['full_name'];
        $_SESSION['position']  = $user['position'];
        $_SESSION['role']      = $user['role'];
        $_SESSION['username']  = $user['username'];
        $_SESSION['logged_in'] = true;

        // Extend session cookie lifetime if "Keep me signed in" is checked
        if (!empty($_POST['remember'])) {
            $params  = session_get_cookie_params();
            $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443);

            setcookie(
                session_name(),
                session_id(),
                [
                    'expires'  => time() + (60 * 60 * 24 * 14), // 14 days
                    'path'     => $params['path'] ?: '/',
                    'domain'   => $params['domain'] ?: '',
                    'secure'   => $isHttps,
                    'httponly' => true,
                    'samesite' => 'Lax',
                ]
            );
        }

        // Role-based dashboard redirect
        switch ($user['role']) {
            case 'admin':
                header('Location: admin_dashboard.php');
                exit;
            case 'agriculturist':
                header('Location: agriculturist_dashboard.php');
                exit;
            case 'encoder':
                header('Location: encoder_dashboard.php');
                exit;
            default:
                $_SESSION = [];
                session_destroy();
                header('Location: login.php?error=' . urlencode('Your account role is not authorized for dashboard access.'));
                exit;
        }
    }

    // Record failed attempt
    $_SESSION['login_failures']['count'] = (int)$_SESSION['login_failures']['count'] + 1;
    if ($_SESSION['login_failures']['count'] >= $maxAttempts) {
        $_SESSION['login_failures']['locked_until'] = time() + $lockoutSeconds;
        $_SESSION['login_failures']['count'] = 0;
        header('Location: login.php?error=' . urlencode("Too many failed attempts. Please wait {$lockoutSeconds} seconds and try again."));
        exit;
    }

    header('Location: login.php?error=' . urlencode('Invalid username or password.'));
    exit;

} catch (PDOException $e) {
    error_log('Login query error: ' . $e->getMessage());
    header('Location: login.php?error=' . urlencode('An unexpected error occurred while signing in.'));
    exit;
}