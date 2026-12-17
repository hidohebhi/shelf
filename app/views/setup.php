<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Set up Shelf</title>
  <link rel="stylesheet" href="<?= e(app_url('/static/style.css')) ?>">
</head>
<body>
  <main class="auth">
    <h1>Set up Shelf</h1>
    <p>Setup is open until the first admin password is created. Complete setup while this host is LAN-only.</p>
    <p>Choose a password with at least 12 characters. Passwords are stored as a one-way hash.</p>
    <p><strong>HTTP does not encrypt passwords or session traffic.</strong> Use HTTPS before using Shelf beyond a trusted, isolated LAN.</p>
    <?php if (!empty($error)): ?><p class="notice"><?= e($error) ?></p><?php endif; ?>
    <form method="post" action="<?= e(app_url('/setup')) ?>">
      <?= $csrf ?>
      <label>Password <input type="password" name="password" minlength="12" maxlength="72" autocomplete="new-password" required></label>
      <label>Confirm password <input type="password" name="confirm_password" minlength="12" maxlength="72" autocomplete="new-password" required></label>
      <button type="submit">Create admin account</button>
    </form>
  </main>
</body>
</html>
