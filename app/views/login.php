<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Log in to Shelf</title>
  <link rel="stylesheet" href="<?= e(app_url('/static/style.css')) ?>">
</head>
<body>
  <main class="auth">
    <h1>Log in to Shelf</h1>
    <?php if (!empty($error)): ?><p class="notice"><?= e($error) ?></p><?php endif; ?>
    <form method="post" action="<?= e(app_url('/login')) ?>">
      <?= $csrf ?>
      <label>Username <input type="text" name="username" value="admin" autocomplete="username" readonly></label>
      <label>Password <input type="password" name="password" autocomplete="current-password" required></label>
      <button type="submit">Log in</button>
    </form>
    <p class="meta">HTTP does not encrypt passwords or session traffic. Use HTTPS beyond a trusted, isolated LAN.</p>
  </main>
</body>
</html>
