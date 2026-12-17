<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Change password - Shelf</title>
  <link rel="stylesheet" href="<?= e(app_url('/static/style.css')) ?>">
</head>
<body>
  <main class="auth">
    <h1>Change password</h1>
    <?php if (($_GET['changed'] ?? '') === '1'): ?><p class="notice">Password changed.</p><?php endif; ?>
    <?php if (!empty($error)): ?><p class="notice"><?= e($error) ?></p><?php endif; ?>
    <form method="post" action="<?= e(app_url('/password')) ?>">
      <?= $csrf ?>
      <label>Current password <input type="password" name="current_password" autocomplete="current-password" required></label>
      <label>New password <input type="password" name="password" minlength="12" maxlength="72" autocomplete="new-password" required></label>
      <label>Confirm new password <input type="password" name="confirm_password" minlength="12" maxlength="72" autocomplete="new-password" required></label>
      <button type="submit">Update password</button>
    </form>
    <p><a href="<?= e(app_url('/')) ?>">Back to collection</a></p>
  </main>
</body>
</html>
