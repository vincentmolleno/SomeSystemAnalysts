<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/contact_info.php';

// Handle logout directly without needing a separate logout.php file
if (isset($_GET['action']) && $_GET['action'] === 'logout') {
    $_SESSION = [];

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

    session_destroy();
    header('Location: login.php?logged_out=1');
    exit;
}

$OMAG_LOGO = 'omag_logo.jpg';
$LGU_LOGO  = 'lgu_labo.jpg';
function logo_img(string $src, string $alt, string $fallbackIcon): string {
    $s = htmlspecialchars($src, ENT_QUOTES); $a = htmlspecialchars($alt, ENT_QUOTES);
    return '<span class="relative inline-flex w-16 h-16 shrink-0 items-center justify-center rounded-full bg-white shadow-sm ring-1 ring-slate-200 overflow-hidden">'
         . '<i data-lucide="' . $fallbackIcon . '" class="w-6 h-6 text-emerald-700"></i>'
         . '<img src="' . $s . '" alt="' . $a . '" class="absolute inset-0 h-full w-full object-contain bg-white p-0.5" onerror="this.remove()"></span>';
}
$loggedOut = isset($_GET['logged_out']) && $_GET['logged_out'] === '1';
$serverError = isset($_GET['error']) ? trim((string) $_GET['error']) : '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Sign In | OMAg Labo — Palay Seed Management System</title>
  <script src="https://cdn.tailwindcss.com"></script>
  <script src="https://unpkg.com/lucide@latest"></script>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
  <style>
    body {
      font-family: 'Inter', sans-serif;
      background: #3f8f2f url('assets/farm-bg.svg') center bottom / cover no-repeat fixed;
    }
    body::before {
      content: ''; position: fixed; inset: 0; z-index: 0; pointer-events: none;
      background: linear-gradient(180deg, rgba(6,78,59,.25) 0%, rgba(6,78,59,.10) 45%, rgba(6,40,30,.35) 100%);
    }
    body > * { position: relative; z-index: 1; }
  </style>
</head>
<body class="min-h-screen text-slate-800 antialiased flex items-center justify-center p-4 sm:p-6">

  <main class="w-full max-w-sm bg-white rounded-2xl shadow-2xl shadow-black/30 px-7 py-9 sm:px-9">

    <!-- Logos + system name -->
    <header class="flex flex-col items-center text-center mb-7">
      <div class="flex items-center gap-3 mb-4">
        <?= logo_img($LGU_LOGO, 'Municipality of Labo seal', 'landmark') ?>
        <?= logo_img($OMAG_LOGO, 'OMAg logo', 'sprout') ?>
      </div>
      <h1 class="text-lg font-semibold tracking-tight text-slate-900 leading-snug">
        Palay Seed Management &amp; Traceability System
      </h1>
    </header>

    <!-- Logged Out Confirmation Banner -->
    <?php if ($loggedOut): ?>
      <div id="loggedOutAlert" class="mb-5 px-3 py-2.5 rounded-lg bg-emerald-50 border border-emerald-200 flex items-center gap-2 text-sm text-emerald-800">
        <i data-lucide="check-circle-2" class="w-4 h-4 text-emerald-600 shrink-0"></i>
        <span>You have been signed out.</span>
      </div>
    <?php endif; ?>

    <!-- Error Alert (client validation or ?error=...) -->
    <div id="errorAlert" class="<?= $serverError !== '' ? '' : 'hidden' ?> mb-5 px-3 py-2.5 rounded-lg bg-red-50 border border-red-200 flex items-center gap-2 text-sm text-red-700">
      <i data-lucide="alert-circle" class="w-4 h-4 text-red-600 shrink-0"></i>
      <span id="errorMessage"><?= htmlspecialchars($serverError !== '' ? $serverError : 'Invalid username or password.') ?></span>
    </div>

    <!-- Login Form -->
    <form id="loginForm" action="login_process.php" method="POST" class="space-y-4" novalidate>

      <div>
        <label for="username" class="block text-sm font-medium text-slate-700 mb-1.5">Username</label>
        <div class="relative">
          <div class="absolute inset-y-0 left-0 pl-3.5 flex items-center pointer-events-none text-slate-400">
            <i data-lucide="user" class="w-4 h-4"></i>
          </div>
          <input
            type="text" id="username" name="username" required autofocus
            autocomplete="username" placeholder="Username"
            class="w-full pl-10 pr-4 py-2.5 text-sm bg-slate-50 border border-slate-300 rounded-lg text-slate-900 placeholder-slate-400 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700 transition"
          />
        </div>
      </div>

      <div>
        <div class="flex items-center justify-between mb-1.5">
          <label for="password" class="block text-sm font-medium text-slate-700">Password</label>
          <a href="forgot_password.php" class="text-xs font-medium text-emerald-700 hover:text-emerald-800 transition"></a>
        </div>
        <div class="relative">
          <div class="absolute inset-y-0 left-0 pl-3.5 flex items-center pointer-events-none text-slate-400">
            <i data-lucide="lock" class="w-4 h-4"></i>
          </div>
          <input
            type="password" id="password" name="password" required
            autocomplete="current-password" placeholder="Password"
            class="w-full pl-10 pr-11 py-2.5 text-sm bg-slate-50 border border-slate-300 rounded-lg text-slate-900 placeholder-slate-400 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700 transition"
          />
          <button
            type="button" id="togglePassword" aria-label="Toggle password visibility"
            class="absolute inset-y-0 right-0 pr-3.5 flex items-center text-slate-400 hover:text-slate-600 transition cursor-pointer"
          >
            <i id="eyeIcon" data-lucide="eye" class="w-4 h-4"></i>
          </button>
        </div>
      </div>

      <label class="inline-flex items-center gap-2 cursor-pointer select-none">
        <input type="checkbox" name="remember" class="w-4 h-4 rounded border-slate-300 text-emerald-700 focus:ring-emerald-600/30" />
        <span class="text-sm text-slate-600">Keep me signed in</span>
      </label>

      <button
        type="submit" id="submitBtn"
        class="w-full py-2.5 px-4 bg-emerald-800 hover:bg-emerald-900 active:bg-emerald-950 text-white text-sm font-semibold rounded-lg shadow-sm flex items-center justify-center gap-2 transition duration-150 cursor-pointer"
      >
        <span>Sign In</span>
        <i data-lucide="arrow-right" class="w-4 h-4"></i>
      </button>
    </form>

    <!-- Contact -->
    <p class="mt-7 text-center text-xs text-slate-400">
      Need help? <a href="contact.php" class="font-medium text-emerald-700 hover:text-emerald-800 transition">Contact the development team</a>
    </p>

  </main>

  <script>
    lucide.createIcons();

    // Password visibility toggle
    const togglePassword = document.getElementById('togglePassword');
    const passwordInput = document.getElementById('password');
    const eyeIcon = document.getElementById('eyeIcon');

    togglePassword.addEventListener('click', () => {
      const isPassword = passwordInput.type === 'password';
      passwordInput.type = isPassword ? 'text' : 'password';
      eyeIcon.setAttribute('data-lucide', isPassword ? 'eye-off' : 'eye');
      lucide.createIcons();
    });

    // Basic client-side empty check
    const loginForm = document.getElementById('loginForm');
    const errorAlert = document.getElementById('errorAlert');
    const errorMessage = document.getElementById('errorMessage');

    loginForm.addEventListener('submit', (e) => {
      const username = document.getElementById('username').value.trim();
      const password = passwordInput.value.trim();
      if (!username || !password) {
        e.preventDefault();
        errorMessage.textContent = 'Please enter both your username and password.';
        errorAlert.classList.remove('hidden');
      }
    });
  </script>
</body>
</html>