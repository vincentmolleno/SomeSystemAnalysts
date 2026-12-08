<?php
// contact.php — public "Contact Us" page (no sign-in required)
require_once __DIR__ . '/contact_info.php';
$c = $GROUP_CONTACT;
$hasPhone = trim($c['phone']) !== '';
$telHref  = 'tel:' . preg_replace('/[^0-9+]/', '', $c['phone']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Contact Us | <?= contact_h($c['system_name']) ?></title>
  <script src="https://cdn.tailwindcss.com"></script>
  <script src="https://unpkg.com/lucide@latest"></script>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
  <style>
    body { font-family: 'Inter', sans-serif; background: #3f8f2f url('assets/farm-bg.svg') center bottom / cover no-repeat fixed; }
    body::before { content:''; position:fixed; inset:0; z-index:0; pointer-events:none;
      background: linear-gradient(180deg, rgba(6,78,59,.25) 0%, rgba(6,78,59,.10) 45%, rgba(6,40,30,.35) 100%); }
    body > * { position: relative; z-index: 1; }
  </style>
</head>
<body class="min-h-screen text-slate-800 antialiased flex items-center justify-center p-4 sm:p-6">

  <div class="w-full max-w-2xl bg-white/95 backdrop-blur-sm rounded-2xl shadow-2xl shadow-black/30 border border-white/60 overflow-hidden">

    <div class="bg-emerald-900 text-white px-8 py-7">
      <p class="text-[11px] font-semibold uppercase tracking-widest text-emerald-200">Contact Us</p>
      <h1 class="text-2xl font-bold tracking-tight mt-1"><?= contact_h($c['system_name']) ?></h1>
      <p class="text-sm text-emerald-100/80 mt-2">Have a question, feedback, or an inquiry about the system? Reach the development team below.</p>
    </div>

    <div class="p-8 space-y-6">

      <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
        <?php if (trim($c['email']) !== ''): ?>
        <a href="mailto:<?= contact_h($c['email']) ?>" class="flex items-start gap-3 p-4 rounded-xl border border-slate-200 hover:border-emerald-600 hover:bg-emerald-50/50 transition">
          <i data-lucide="mail" class="w-5 h-5 text-emerald-700 mt-0.5 shrink-0"></i>
          <span><span class="block text-xs font-semibold uppercase tracking-wide text-slate-500">Email</span>
          <span class="block text-sm font-medium text-slate-900 break-all"><?= contact_h($c['email']) ?></span></span>
        </a>
        <?php endif; ?>

        <?php if ($hasPhone): ?>
        <a href="<?= contact_h($telHref) ?>" class="flex items-start gap-3 p-4 rounded-xl border border-slate-200 hover:border-emerald-600 hover:bg-emerald-50/50 transition">
          <i data-lucide="phone" class="w-5 h-5 text-emerald-700 mt-0.5 shrink-0"></i>
          <span><span class="block text-xs font-semibold uppercase tracking-wide text-slate-500">Phone / Mobile</span>
          <span class="block text-sm font-medium text-slate-900"><?= contact_h($c['phone']) ?></span></span>
        </a>
        <?php endif; ?>

        <?php if (trim($c['facebook']) !== ''): ?>
        <a href="<?= contact_h($c['facebook']) ?>" target="_blank" rel="noopener noreferrer" class="flex items-start gap-3 p-4 rounded-xl border border-slate-200 hover:border-emerald-600 hover:bg-emerald-50/50 transition">
          <i data-lucide="facebook" class="w-5 h-5 text-emerald-700 mt-0.5 shrink-0"></i>
          <span><span class="block text-xs font-semibold uppercase tracking-wide text-slate-500">Facebook</span>
          <span class="block text-sm font-medium text-slate-900 break-all"><?= contact_h($c['facebook']) ?></span></span>
        </a>
        <?php endif; ?>

        <?php if (trim($c['github']) !== ''): ?>
        <a href="<?= contact_h($c['github']) ?>" target="_blank" rel="noopener noreferrer" class="flex items-start gap-3 p-4 rounded-xl border border-slate-200 hover:border-emerald-600 hover:bg-emerald-50/50 transition">
          <i data-lucide="github" class="w-5 h-5 text-emerald-700 mt-0.5 shrink-0"></i>
          <span><span class="block text-xs font-semibold uppercase tracking-wide text-slate-500">GitHub</span>
          <span class="block text-sm font-medium text-slate-900 break-all"><?= contact_h($c['github']) ?></span></span>
        </a>
        <?php endif; ?>
      </div>

      <?php if (trim($c['hours']) !== ''): ?>
      <p class="text-sm text-slate-600 flex items-center gap-2">
        <i data-lucide="clock" class="w-4 h-4 text-emerald-700"></i>
        Available: <strong class="text-slate-800"><?= contact_h($c['hours']) ?></strong>
      </p>
      <?php endif; ?>

      <div>
        <h2 class="text-sm font-bold text-slate-900 mb-2">Development team</h2>
        <p class="text-xs text-slate-500 mb-3">
          <?= contact_h(implode(' • ', array_filter([$c['group_name'], $c['course'], $c['school']], 'strlen'))) ?>
        </p>
        <ul class="divide-y divide-slate-100 border border-slate-200 rounded-xl">
          <?php foreach ($c['members'] as $m): ?>
            <li class="px-4 py-3 flex flex-wrap items-center justify-between gap-2 text-sm">
              <span class="font-medium text-slate-900"><?= contact_h($m['name']) ?>
                <?php if (!empty($m['role'])): ?><span class="text-slate-400 font-normal"> — <?= contact_h($m['role']) ?></span><?php endif; ?>
              </span>
              <span class="text-xs text-slate-500">
                <?php if (!empty($m['email'])): ?><a class="text-emerald-700 hover:underline" href="mailto:<?= contact_h($m['email']) ?>"><?= contact_h($m['email']) ?></a><?php endif; ?>
                <?php if (!empty($m['email']) && !empty($m['phone'])): ?> &bull; <?php endif; ?>
                <?php if (!empty($m['phone'])): ?><?= contact_h($m['phone']) ?><?php endif; ?>
              </span>
            </li>
          <?php endforeach; ?>
        </ul>
      </div>

      <div class="pt-2 border-t border-slate-100">
        <a href="login.php" class="inline-flex items-center gap-1.5 text-sm font-medium text-emerald-700 hover:text-emerald-800 transition">
          <i data-lucide="arrow-left" class="w-4 h-4"></i> Back to Sign In
        </a>
      </div>
    </div>
  </div>

  <script>lucide.createIcons();</script>
</body>
</html>