<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= isset($title) ? e($title) : 'Shelf' ?></title>
  <link rel="stylesheet" href="<?= e(app_url('/static/style.css')) ?>">
</head>
<body>
  <header class="top">
    <a class="brand" href="<?= e(app_url('/')) ?>">Shelf</a>
    <nav>
      <a href="<?= e(app_url('/')) ?>">Collection</a>
      <a href="<?= e(app_url('/items/new')) ?>">Add item</a>
      <a href="<?= e(app_url('/export.csv')) ?>">Export CSV</a>
      <a href="<?= e(app_url('/password')) ?>">Change password</a>
      <form method="post" action="<?= e(app_url('/logout')) ?>" class="inline">
        <?= csrf_field() ?>
        <button class="link" type="submit">Log out</button>
      </form>
      <form method="post" action="<?= e(app_url('/import/amiibo')) ?>" class="inline">
        <?= csrf_field() ?>
        <button class="link" type="submit">Import amiibo catalog</button>
      </form>
    </nav>
  </header>
  <main><?= $content ?></main>
</body>
</html>
