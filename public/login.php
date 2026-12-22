<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';
use AcePortal\Auth;

$error = null;
$portal = (string)($_GET['portal'] ?? $_POST['portal'] ?? 'customer');
if (!in_array($portal, ['customer', 'agency'], true)) $portal = 'customer';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $portal = (string)($_POST['portal'] ?? 'customer');
    $portal = in_array($portal, ['customer', 'agency'], true) ? $portal : 'customer';
    if (Auth::attempt((string)($_POST['email'] ?? ''), (string)($_POST['password'] ?? ''), $portal)) {
        redirect($portal === 'agency' ? '/agency/index.php' : '/customer/index.php');
    }
    $error = 'Invalid credentials, or account not allowed on this login tab.';
}
$flash = getFlash();
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Ace Insurance Portal — Sign In</title>
<link rel="stylesheet" href="<?=e(appUrl('/assets/app.css?v=20261222-2'))?>">
</head>
<body class="auth-page agency-auth-page">
<div class="agency-auth-layout">
  <?php require __DIR__ . '/auth/_brand-panel.php'; ?>

  <div class="auth-card agency-auth-card">
    <header class="auth-header">
      <div class="shield" aria-hidden="true">◆</div>
      <h1>Ace Insurance</h1>
      <p>Sign in to your account</p>
    </header>
    <div class="auth-tabs">
      <a class="<?=$portal === 'customer' ? 'active' : ''?>" href="?portal=customer">♙ Customer Login</a>
      <a class="<?=$portal === 'agency' ? 'active' : ''?>" href="?portal=agency">▦ Agency Login</a>
    </div>
    <div class="auth-body">
      <?php if ($error): ?><div class="alert error"><?=e($error)?></div><?php endif; ?>
      <?php if ($flash): ?><div class="alert <?=e($flash['type'])?>"><?=e($flash['message'])?></div><?php endif; ?>
      <form method="post">
        <input type="hidden" name="_csrf" value="<?=e(csrfToken())?>">
        <input type="hidden" name="portal" value="<?=e($portal)?>">
        <label>Email Address<input type="email" name="email" required autocomplete="username"></label>
        <label>Password
          <span class="password-input-wrap">
            <input id="login-password" type="password" name="password" required autocomplete="current-password">
            <button class="password-toggle" type="button" data-password-toggle aria-label="Show password" aria-controls="login-password" aria-pressed="false">
              <svg data-eye-icon viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"></path><circle cx="12" cy="12" r="3"></circle></svg>
              <svg data-eye-off-icon viewBox="0 0 24 24" aria-hidden="true" focusable="false" hidden><path d="m3 3 18 18"></path><path d="M10.6 6.2A10.8 10.8 0 0 1 12 6c6.4 0 10 6 10 6a15.8 15.8 0 0 1-3.1 3.7"></path><path d="M6.2 6.2C3.5 8 2 12 2 12s3.6 6 10 6c1.2 0 2.3-.2 3.3-.6"></path><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"></path></svg>
            </button>
          </span>
        </label>
        <button class="btn primary full" type="submit">Sign In</button>
      </form>
      <?php if ($portal === 'customer'): ?>
        <div class="auth-links">
          <a href="<?=e(appUrl('/auth/signup.php'))?>">Create Account</a>
          <a href="<?=e(appUrl('/auth/forgot-password.php'))?>">Forgot Password?</a>
        </div>
      <?php else: ?>
        <p class="muted small">Agency administrators and staff use this login. Staff cannot access admin activity logs.</p>
      <?php endif; ?>
    </div>
  </div>
</div>
<script>
(() => {
  const passwordInput = document.getElementById('login-password');
  const toggle = document.querySelector('[data-password-toggle]');
  if (!passwordInput || !toggle) return;

  const eyeIcon = toggle.querySelector('[data-eye-icon]');
  const eyeOffIcon = toggle.querySelector('[data-eye-off-icon]');

  toggle.addEventListener('click', () => {
    const showPassword = passwordInput.type === 'password';
    passwordInput.type = showPassword ? 'text' : 'password';
    toggle.setAttribute('aria-pressed', showPassword ? 'true' : 'false');
    toggle.setAttribute('aria-label', showPassword ? 'Hide password' : 'Show password');
    if (eyeIcon) eyeIcon.hidden = showPassword;
    if (eyeOffIcon) eyeOffIcon.hidden = !showPassword;
  });
})();
</script>
</body>
</html>
