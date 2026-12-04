<?php
declare(strict_types=1);

session_start();

require_once __DIR__ . '/db.php';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$roleDestinations = [
    'admin_agriculturist' => 'admin_dashboard.php',
    'seed_inspector'      => 'seed_inspector_dashboard.php',
    'field_technician'    => 'field_technician_dashboard.php',
];

$error           = '';
$loggedOutNotice = isset($_GET['logged_out']);
$submittedEmail  = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = (string)($_POST['csrf_token'] ?? '');
    $submittedEmail = trim((string)($_POST['email'] ?? ''));
    $password       = (string)($_POST['password'] ?? '');

    if (!hash_equals($_SESSION['csrf_token'], $submittedToken)) {
        $error = 'Invalid security token. Please refresh and try again.';
    } elseif ($submittedEmail === '' || $password === '') {
        $error = 'Please enter your email address and password.';
    } else {
        try {
            $stmt = $pdo->prepare("
                SELECT id, full_name, position_title, email, password_hash, role, is_active
                FROM users
                WHERE email = :email
                LIMIT 1
            ");
            $stmt->execute(['email' => $submittedEmail]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$user || (int)$user['is_active'] !== 1 || !password_verify($password, (string)$user['password_hash'])) {
                $error = 'Invalid email address or password.';
            } else {
                session_regenerate_id(true);
                $_SESSION['user_id']        = (int)$user['id'];
                $_SESSION['full_name']      = (string)$user['full_name'];
                $_SESSION['position_title'] = (string)($user['position_title'] ?? '');
                $_SESSION['email']          = (string)$user['email'];
                $_SESSION['role']           = (string)$user['role'];
                $_SESSION['csrf_token']     = bin2hex(random_bytes(32));

                $destination = $roleDestinations[$user['role']] ?? 'index.php';
                header('Location: ' . $destination);
                exit;
            }
        } catch (Throwable $e) {
            $error = 'Unable to sign in right now. Please try again.';
        }
    }
}

$hasActiveSession = isset($_SESSION['user_id'], $_SESSION['role']) && isset($roleDestinations[$_SESSION['role']]);
$activeDashboard  = $hasActiveSession ? $roleDestinations[$_SESSION['role']] : '';
$activeFullName   = $hasActiveSession ? (string)($_SESSION['full_name'] ?? '') : '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Sign In — OMAg Labo</title>
  <link rel="preconnect" href="https://fonts.googleapis.com" />
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet" />
  <script src="https://cdn.tailwindcss.com"></script>
  <script>
    tailwind.config = {
      theme: {
        extend: {
          fontFamily: {
            sans: ['Inter', 'system-ui', '-apple-system', 'sans-serif'],
          },
        },
      },
    };
  </script>
  <style>
    .brand-panel-bg {
      background-color: #052e26;
      background-image:
        radial-gradient(circle at 15% 15%, rgba(16, 185, 129, 0.18), transparent 45%),
        radial-gradient(circle at 85% 85%, rgba(245, 158, 11, 0.12), transparent 42%),
        linear-gradient(160deg, #06382e 0%, #04241e 100%);
    }
    .subtle-grid {
      background-image: linear-gradient(to right, rgba(255, 255, 255, 0.035) 1px, transparent 1px),
                        linear-gradient(to bottom, rgba(255, 255, 255, 0.035) 1px, transparent 1px);
      background-size: 28px 28px;
    }
  </style>
</head>
<body class="min-h-screen bg-[#eef2f6] text-slate-800 antialiased flex items-center justify-center p-4 sm:p-6 lg:p-10">
  <div class="w-full max-w-5xl bg-white rounded-3xl shadow-[0_24px_60px_-15px_rgba(15,23,42,0.16)] ring-1 ring-slate-200/90 overflow-hidden grid grid-cols-1 lg:grid-cols-12">

    <!-- Left Brand & Seal Panel -->
    <section class="lg:col-span-5 brand-panel-bg text-white p-8 sm:p-10 flex flex-col justify-between relative overflow-hidden">
      <div class="subtle-grid absolute inset-0 pointer-events-none"></div>

      <!-- Circular Seal & Title Block -->
      <div class="relative z-10 space-y-6">
        <div class="flex items-center gap-4">
          <div class="w-20 h-20 sm:w-24 sm:h-24 rounded-full bg-white p-1.5 shadow-xl ring-4 ring-emerald-400/25 flex items-center justify-center shrink-0 overflow-hidden">
            <img
              src="omag_logo.jpg"
              alt="Office of the Municipal Agriculturist — Labo, Camarines Norte"
              class="w-full h-full object-cover rounded-full"
              onerror="this.classList.add('hidden'); document.getElementById('logo-fallback').classList.remove('hidden');"
            />
            <span id="logo-fallback" class="hidden text-emerald-950 font-extrabold text-xl tracking-tight">OMAg</span>
          </div>

          <div class="min-w-0">
            <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[10px] font-bold uppercase tracking-[0.14em] bg-amber-400/15 text-amber-300 border border-amber-300/25">
              Municipality of Labo
            </span>
            <p class="text-xs text-emerald-200/80 mt-2 font-medium">
              Camarines Norte • Region V
            </p>
          </div>
        </div>

        <div class="space-y-3 pt-1">
          <h1 class="text-2xl sm:text-[26px] font-extrabold leading-[1.18] tracking-tight text-white">
            Office of the Municipal Agriculturist
          </h1>
          <p class="text-sm leading-relaxed text-emerald-100/80">
          </p>
        </div>

        <!-- Compact Municipal Coverage Strip -->
        <div class="grid grid-cols-2 gap-3 pt-2">
          <div class="rounded-2xl bg-white/[0.06] border border-white/10 px-3.5 py-3 backdrop-blur-xs">
            <div class="text-base font-extrabold text-white tracking-tight">52 Barangays</div>
            <div class="text-[11px] text-emerald-200/75 mt-0.5">2,860.19 ha rice area</div>
          </div>
          <div class="rounded-2xl bg-white/[0.06] border border-white/10 px-3.5 py-3 backdrop-blur-xs">
            <div class="text-base font-extrabold text-amber-300 tracking-tight">3,063 RSBSA</div>
            <div class="text-[11px] text-emerald-200/75 mt-0.5">Registered growers</div>
          </div>
        </div>
      </div>

      <!-- Footer Strip -->
      <div class="relative z-10 pt-6 mt-8 border-t border-white/10 flex items-center justify-between text-xs text-emerald-200/75">
        <span class="font-medium">LGU Labo Operations Portal</span>
        <span class="inline-flex items-center gap-1.5 text-emerald-300 font-semibold">
          <span class="h-2 w-2 rounded-full bg-emerald-400"></span>
          Online
        </span>
      </div>
    </section>

    <!-- Right Sign-In Panel -->
    <section class="lg:col-span-7 p-8 sm:p-12 lg:p-14 flex flex-col justify-center bg-white">
      <div class="max-w-md w-full mx-auto space-y-7">
        <div class="space-y-1.5">
          <div class="text-[11px] font-bold uppercase tracking-[0.14em] text-emerald-700">
            Workspace Authentication
          </div>
          <h2 class="text-2xl sm:text-[30px] font-extrabold text-slate-900 tracking-tight leading-tight">
            Sign In
          </h2>
          <p class="text-sm text-slate-500">
            Enter your authorized OMAg Labo account credentials to continue.
          </p>
        </div>

        <?php if ($loggedOutNotice): ?>
          <div class="bg-emerald-50/90 border border-emerald-200/90 text-emerald-900 rounded-xl px-4 py-3 text-xs sm:text-sm font-medium">
            You have signed out of your session.
          </div>
        <?php endif; ?>

        <?php if ($error !== ''): ?>
          <div class="bg-red-50 border border-red-200 text-red-700 rounded-xl px-4 py-3 text-xs sm:text-sm font-semibold" role="alert">
            <?= htmlspecialchars($error) ?>
          </div>
        <?php endif; ?>

        <form method="POST" action="login.php" class="space-y-5">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>" />

          <div class="space-y-1.5">
            <label for="email" class="block text-[11px] font-bold uppercase tracking-[0.12em] text-slate-600">
              Email Address
            </label>
            <input
              id="email"
              name="email"
              type="email"
              required
              autocomplete="username"
              value="<?= htmlspecialchars($submittedEmail) ?>"
              placeholder="name@omaglabo.gov.ph"
              class="w-full h-11 rounded-xl border border-slate-300 bg-slate-50/60 focus:bg-white px-4 text-sm text-slate-900 placeholder-slate-400 focus:outline-none focus:ring-4 focus:ring-emerald-700/15 focus:border-emerald-700 transition"
            />
          </div>

          <div class="space-y-1.5">
            <div class="flex items-center justify-between">
              <label for="password" class="block text-[11px] font-bold uppercase tracking-[0.12em] text-slate-600">
                Password
              </label>
              <button
                type="button"
                id="toggle-pw-btn"
                onclick="togglePasswordVisibility()"
                class="text-xs font-semibold text-emerald-700 hover:text-emerald-900 transition cursor-pointer"
              >
                Show
              </button>
            </div>
            <input
              id="password"
              name="password"
              type="password"
              required
              autocomplete="current-password"
              placeholder="Enter your password"
              class="w-full h-11 rounded-xl border border-slate-300 bg-slate-50/60 focus:bg-white px-4 text-sm text-slate-900 placeholder-slate-400 focus:outline-none focus:ring-4 focus:ring-emerald-700/15 focus:border-emerald-700 transition"
            />
          </div>

          <button
            type="submit"
            class="w-full h-11 bg-[#065f46] hover:bg-[#044e3a] active:bg-[#033e2e] text-white font-bold text-sm rounded-xl shadow-md shadow-emerald-950/10 transition cursor-pointer"
          >
            Sign In to Workspace
          </button>
        </form>

        <div class="pt-5 border-t border-slate-100 flex flex-wrap items-center justify-between gap-2 text-xs text-slate-500">
          <?php if ($hasActiveSession): ?>
            <span>
              Active session: <strong class="text-slate-700"><?= htmlspecialchars($activeFullName) ?></strong> •
              <a href="<?= htmlspecialchars($activeDashboard) ?>" class="font-semibold text-emerald-700 hover:underline">Dashboard</a> /
              <a href="logout.php" class="font-semibold text-slate-600 hover:text-red-700 hover:underline">Sign out</a>
            </span>
          <?php else: ?>
            <span>Authorized personnel only</span>
          <?php endif; ?>

          <a href="barangay_feedback.php" class="font-semibold text-emerald-700 hover:text-emerald-900 hover:underline">
            Barangay Seed Feedback &rarr;
          </a>
        </div>
      </div>
    </section>

  </div>

  <script>
    function togglePasswordVisibility() {
      const input = document.getElementById('password');
      const btn = document.getElementById('toggle-pw-btn');
      const isHidden = input.type === 'password';
      input.type = isHidden ? 'text' : 'password';
      btn.textContent = isHidden ? 'Hide' : 'Show';
    }
  </script>
</body>
</html>