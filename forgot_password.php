<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Database connection to seeds_labo
$host    = 'localhost';
$dbname  = 'seeds_labo';
$dbuser  = 'root';
$dbpass  = '';
$charset = 'utf8mb4';

try {
    $pdo = new PDO("mysql:host={$host};dbname={$dbname};charset={$charset}", $dbuser, $dbpass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
} catch (PDOException $e) {
    die("Database connection failed: " . htmlspecialchars($e->getMessage()));
}

$step       = 'verify'; // 'verify' | 'reset' | 'done'
$errorMsg   = '';
$successMsg = '';
$token      = trim((string)($_GET['token'] ?? $_POST['token'] ?? ''));
$targetUser = null;

// Helper to normalize PH phone numbers (e.g. 0917-123-4567 -> 09171234567)
function normalizePhone(string $phone): string {
    $digits = preg_replace('/\D+/', '', $phone);
    if (str_starts_with($digits, '63') && strlen($digits) === 12) {
        $digits = '0' . substr($digits, 2);
    }
    return $digits;
}

// If token is present in URL or POST, validate it
if ($token !== '') {
    $tokenHash = hash('sha256', $token);
    $stmt = $pdo->prepare("
        SELECT id, full_name, username, position, role
        FROM users
        WHERE reset_token_hash = ?
          AND reset_expires_at > NOW()
          AND is_active = 1
        LIMIT 1
    ");
    $stmt->execute([$tokenHash]);
    $targetUser = $stmt->fetch();

    if ($targetUser) {
        $step = 'reset';
    } else {
        $errorMsg = 'This password reset link is invalid or has expired. Please verify your account again.';
        $step = 'verify';
        $token = '';
    }
}

// Handle Form Submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // STEP 1: Verify Username + Registered Contact Number
    if ($action === 'verify_account') {
        $username = trim((string)($_POST['username'] ?? ''));
        $contact  = trim((string)($_POST['contact_number'] ?? ''));

        if ($username === '' || $contact === '') {
            $errorMsg = 'Please enter both your username and registered mobile number.';
        } else {
            $stmt = $pdo->prepare("
                SELECT id, full_name, username, contact_number, is_active
                FROM users
                WHERE username = ?
                LIMIT 1
            ");
            $stmt->execute([$username]);
            $user = $stmt->fetch();

            $dbPhone    = normalizePhone((string)($user['contact_number'] ?? ''));
            $inputPhone = normalizePhone($contact);

            if (!$user || (int)$user['is_active'] !== 1) {
                $errorMsg = 'No active staff account matched those details. Contact the Municipal Agriculturist / Admin.';
            } elseif ($dbPhone === '' || $dbPhone !== $inputPhone) {
                $errorMsg = 'The mobile number does not match our staff records. If you have no number on file, ask the Admin to reset your password.';
            } else {
                // Generate secure 15-minute reset token
                $rawToken  = bin2hex(random_bytes(24));
                $tokenHash = hash('sha256', $rawToken);
                $expiresAt = date('Y-m-d H:i:s', time() + 900); // 15 mins

                $upd = $pdo->prepare("
                    UPDATE users
                    SET reset_token_hash = ?, reset_expires_at = ?
                    WHERE id = ?
                ");
                $upd->execute([$tokenHash, $expiresAt, (int)$user['id']]);

                header('Location: forgot_password.php?token=' . urlencode($rawToken));
                exit;
            }
        }
    }

    // STEP 2: Save New Password
    elseif ($action === 'reset_password' && $targetUser) {
        $newPass     = (string)($_POST['new_password'] ?? '');
        $confirmPass = (string)($_POST['confirm_password'] ?? '');

        if (strlen($newPass) < 8) {
            $errorMsg = 'New password must be at least 8 characters long.';
            $step = 'reset';
        } elseif ($newPass !== $confirmPass) {
            $errorMsg = 'Password confirmation does not match.';
            $step = 'reset';
        } else {
            $newHash = password_hash($newPass, PASSWORD_BCRYPT);

            $pdo->beginTransaction();
            $upd = $pdo->prepare("
                UPDATE users
                SET password_hash = ?,
                    reset_token_hash = NULL,
                    reset_expires_at = NULL
                WHERE id = ?
            ");
            $upd->execute([$newHash, (int)$targetUser['id']]);

            // Log security audit notification for Admin visibility
            $notif = $pdo->prepare("
                INSERT INTO notifications (notification_type, title, message)
                VALUES ('Security Audit', ?, ?)
            ");
            $notif->execute([
                "Password Reset: {$targetUser['full_name']}",
                "Staff account '{$targetUser['username']}' ({$targetUser['role']}) completed a self-service password reset."
            ]);
            $pdo->commit();

            $step = 'done';
            $successMsg = 'Your password has been updated successfully. You may now sign in with your new password.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Reset Password | OMAg Labo — Palay Seed Management System</title>
  <script src="https://cdn.tailwindcss.com"></script>
  <script src="https://unpkg.com/lucide@latest"></script>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
  <style>
    body { font-family: 'Inter', sans-serif; }
    .bg-agri-pattern {
      background-color: #064e3b;
      background-image:
        radial-gradient(at 0% 0%, rgba(16, 185, 129, 0.22) 0px, transparent 50%),
        radial-gradient(at 100% 100%, rgba(217, 119, 6, 0.18) 0px, transparent 50%);
    }
  </style>
</head>
<body class="min-h-screen bg-slate-50 text-slate-800 antialiased flex items-center justify-center p-4 sm:p-6">

  <div class="w-full max-w-5xl bg-white rounded-2xl shadow-xl shadow-slate-200/80 border border-slate-200/80 overflow-hidden grid grid-cols-1 lg:grid-cols-12 min-h-[600px]">

    <!-- Left Branding Panel -->
    <div class="lg:col-span-5 bg-agri-pattern text-white p-8 sm:p-10 flex flex-col justify-between relative overflow-hidden">
      <div class="absolute -bottom-20 -right-20 w-72 h-72 rounded-full border border-emerald-400/15 pointer-events-none"></div>
      <div class="absolute -bottom-10 -right-10 w-52 h-52 rounded-full border border-amber-400/15 pointer-events-none"></div>

      <div>
        <div class="flex items-center gap-3 mb-8">
          <div class="w-11 h-11 rounded-full bg-white/10 backdrop-blur-sm border border-white/20 flex items-center justify-center shadow-sm">
            <i data-lucide="sprout" class="w-6 h-6 text-amber-400"></i>
          </div>
          <div>
            <p class="text-[11px] font-semibold uppercase tracking-widest text-emerald-200">Municipality of Labo</p>
            <p class="text-xs text-emerald-100/80">Province of Camarines Norte</p>
          </div>
        </div>

        <div class="space-y-3 mt-10">
          <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-md text-xs font-medium bg-emerald-800/80 text-emerald-200 border border-emerald-700/60">
            <i data-lucide="key-round" class="w-3.5 h-3.5 text-amber-400"></i>
            Staff Account Recovery
          </span>
          <h1 class="text-2xl sm:text-3xl font-bold tracking-tight text-white leading-snug">
            Palay Seed Distribution &amp; Traceability System
          </h1>
          <p class="text-sm text-emerald-100/80 leading-relaxed pt-1">
            Verify your OMAg staff credentials to securely reset your account password.
          </p>
        </div>
      </div>

      <div class="pt-8 mt-8 border-t border-emerald-800/80 text-xs text-emerald-200/80 space-y-1">
        <p class="font-semibold text-white">Need Admin Assistance?</p>
        <p>If your mobile number is not registered in the system, request a manual reset from the Admin Console.</p>
      </div>
    </div>

    <!-- Right Recovery Panel -->
    <div class="lg:col-span-7 p-8 sm:p-12 flex flex-col justify-center bg-white">
      <div class="w-full max-w-md mx-auto">

        <div class="mb-6">
          <a href="login.php" class="inline-flex items-center gap-1.5 text-xs font-medium text-emerald-700 hover:text-emerald-900 mb-4 transition">
            <i data-lucide="arrow-left" class="w-3.5 h-3.5"></i>
            <span>Back to Sign In</span>
          </a>

          <?php if ($step === 'verify'): ?>
            <h2 class="text-2xl font-bold text-slate-900 tracking-tight">Forgot password?</h2>
            <p class="text-sm text-slate-500 mt-1">Enter your username and registered mobile number to verify your identity.</p>
          <?php elseif ($step === 'reset'): ?>
            <h2 class="text-2xl font-bold text-slate-900 tracking-tight">Create new password</h2>
            <p class="text-sm text-slate-500 mt-1">
              Verified account: <span class="font-semibold text-slate-800"><?= htmlspecialchars($targetUser['full_name']) ?></span>
              (<span class="uppercase text-emerald-700 font-semibold"><?= htmlspecialchars($targetUser['role']) ?></span>)
            </p>
          <?php else: ?>
            <h2 class="text-2xl font-bold text-slate-900 tracking-tight">Password updated</h2>
            <p class="text-sm text-slate-500 mt-1">Your OMAg staff credentials have been secured.</p>
          <?php endif; ?>
        </div>

        <!-- Error Alert -->
        <?php if ($errorMsg !== ''): ?>
          <div class="mb-6 p-3.5 rounded-lg bg-red-50 border border-red-200 flex items-start gap-2.5 text-sm text-red-700">
            <i data-lucide="alert-circle" class="w-4 h-4 text-red-600 shrink-0 mt-0.5"></i>
            <span><?= htmlspecialchars($errorMsg) ?></span>
          </div>
        <?php endif; ?>

        <!-- STEP 1: VERIFY IDENTITY FORM -->
        <?php if ($step === 'verify'): ?>
          <form method="POST" action="forgot_password.php" class="space-y-5">
            <input type="hidden" name="action" value="verify_account" />

            <div>
              <label for="username" class="block text-sm font-medium text-slate-700 mb-1.5">Username</label>
              <div class="relative">
                <div class="absolute inset-y-0 left-0 pl-3.5 flex items-center pointer-events-none text-slate-400">
                  <i data-lucide="user" class="w-4 h-4"></i>
                </div>
                <input
                  type="text"
                  id="username"
                  name="username"
                  required
                  value="<?= htmlspecialchars($_POST['username'] ?? '') ?>"
                  placeholder="Enter your staff username"
                  class="w-full pl-10 pr-4 py-2.5 text-sm bg-slate-50/70 border border-slate-300 rounded-lg text-slate-900 placeholder-slate-400 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700 transition"
                />
              </div>
            </div>

            <div>
              <label for="contact_number" class="block text-sm font-medium text-slate-700 mb-1.5">Registered Mobile Number</label>
              <div class="relative">
                <div class="absolute inset-y-0 left-0 pl-3.5 flex items-center pointer-events-none text-slate-400">
                  <i data-lucide="phone" class="w-4 h-4"></i>
                </div>
                <input
                  type="text"
                  id="contact_number"
                  name="contact_number"
                  required
                  value="<?= htmlspecialchars($_POST['contact_number'] ?? '') ?>"
                  placeholder="e.g., 0917-123-4567"
                  class="w-full pl-10 pr-4 py-2.5 text-sm bg-slate-50/70 border border-slate-300 rounded-lg text-slate-900 placeholder-slate-400 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700 transition"
                />
              </div>
            </div>

            <button
              type="submit"
              class="w-full py-2.5 px-4 bg-emerald-800 hover:bg-emerald-900 text-white text-sm font-semibold rounded-lg shadow-sm flex items-center justify-center gap-2 transition cursor-pointer"
            >
              <span>Verify Account</span>
              <i data-lucide="shield-check" class="w-4 h-4"></i>
            </button>
          </form>

        <!-- STEP 2: SET NEW PASSWORD FORM -->
        <?php elseif ($step === 'reset'): ?>
          <form method="POST" action="forgot_password.php" class="space-y-5">
            <input type="hidden" name="action" value="reset_password" />
            <input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>" />

            <div>
              <label for="new_password" class="block text-sm font-medium text-slate-700 mb-1.5">New Password (min. 8 characters)</label>
              <div class="relative">
                <div class="absolute inset-y-0 left-0 pl-3.5 flex items-center pointer-events-none text-slate-400">
                  <i data-lucide="lock" class="w-4 h-4"></i>
                </div>
                <input
                  type="password"
                  id="new_password"
                  name="new_password"
                  minlength="8"
                  required
                  placeholder="Enter new password"
                  class="w-full pl-10 pr-11 py-2.5 text-sm bg-slate-50/70 border border-slate-300 rounded-lg text-slate-900 placeholder-slate-400 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700 transition"
                />
                <button
                  type="button"
                  onclick="toggleField('new_password', 'eye1Open', 'eye1Closed')"
                  aria-label="Toggle password visibility"
                  class="absolute inset-y-0 right-0 pr-3.5 flex items-center text-slate-400 hover:text-slate-600 cursor-pointer"
                >
                  <i id="eye1Open" data-lucide="eye" class="w-4 h-4"></i>
                  <i id="eye1Closed" data-lucide="eye-off" class="w-4 h-4 hidden"></i>
                </button>
              </div>
            </div>

            <div>
              <label for="confirm_password" class="block text-sm font-medium text-slate-700 mb-1.5">Confirm New Password</label>
              <div class="relative">
                <div class="absolute inset-y-0 left-0 pl-3.5 flex items-center pointer-events-none text-slate-400">
                  <i data-lucide="lock-keyhole" class="w-4 h-4"></i>
                </div>
                <input
                  type="password"
                  id="confirm_password"
                  name="confirm_password"
                  minlength="8"
                  required
                  placeholder="Re-enter new password"
                  class="w-full pl-10 pr-11 py-2.5 text-sm bg-slate-50/70 border border-slate-300 rounded-lg text-slate-900 placeholder-slate-400 focus:bg-white focus:outline-none focus:ring-2 focus:ring-emerald-600/20 focus:border-emerald-700 transition"
                />
                <button
                  type="button"
                  onclick="toggleField('confirm_password', 'eye2Open', 'eye2Closed')"
                  aria-label="Toggle confirm password visibility"
                  class="absolute inset-y-0 right-0 pr-3.5 flex items-center text-slate-400 hover:text-slate-600 cursor-pointer"
                >
                  <i id="eye2Open" data-lucide="eye" class="w-4 h-4"></i>
                  <i id="eye2Closed" data-lucide="eye-off" class="w-4 h-4 hidden"></i>
                </button>
              </div>
            </div>

            <button
              type="submit"
              class="w-full py-2.5 px-4 bg-emerald-800 hover:bg-emerald-900 text-white text-sm font-semibold rounded-lg shadow-sm flex items-center justify-center gap-2 transition cursor-pointer"
            >
              <span>Save New Password</span>
              <i data-lucide="check" class="w-4 h-4"></i>
            </button>
          </form>

        <!-- STEP 3: SUCCESS STATE -->
        <?php else: ?>
          <div class="p-4 rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-900 text-sm space-y-3">
            <div class="flex items-start gap-2.5">
              <i data-lucide="check-circle-2" class="w-5 h-5 text-emerald-600 shrink-0 mt-0.5"></i>
              <p><?= htmlspecialchars($successMsg) ?></p>
            </div>
            <a href="login.php?password_reset=1" class="w-full py-2.5 px-4 bg-emerald-800 hover:bg-emerald-900 text-white text-sm font-semibold rounded-lg flex items-center justify-center gap-2 transition">
              <span>Proceed to Sign In</span>
              <i data-lucide="arrow-right" class="w-4 h-4"></i>
            </a>
          </div>
        <?php endif; ?>

        <div class="mt-8 pt-6 border-t border-slate-100 flex items-center justify-between text-xs text-slate-400">
          <span>OMAg Labo &bull; Camarines Norte</span>
          <span>Authorized Personnel Only</span>
        </div>

      </div>
    </div>
  </div>

  <script>
    lucide.createIcons();

    function toggleField(inputId, openId, closedId) {
      const input = document.getElementById(inputId);
      const openIcon = document.getElementById(openId);
      const closedIcon = document.getElementById(closedId);
      const isPassword = input.type === 'password';
      input.type = isPassword ? 'text' : 'password';
      openIcon.classList.toggle('hidden', isPassword);
      closedIcon.classList.toggle('hidden', !isPassword);
    }
  </script>
</body>
</html>