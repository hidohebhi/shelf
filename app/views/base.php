<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= isset($title) ? e($title) : 'Shelf' ?></title>
  <link rel="stylesheet" href="/static/style.css">
</head>
<body>
  <header class="top">
    <a class="brand" href="/">Shelf</a>
    <nav>
      <a href="/">Collection</a>
      <a href="/items/new">Add item</a>
      <a href="/export.csv">Export CSV</a>
      <form method="post" action="/import/amiibo" class="inline">
        <button class="link" type="submit">Import amiibo catalog</button>
      </form>
    </nav>
  </header>
  <main><?= $content ?></main>
</body>
</html>
