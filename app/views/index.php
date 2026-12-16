<?php if ($msg !== ''): ?><p class="notice"><?= e($msg) ?></p><?php endif; ?>

<section class="stats">
  <div><b><?= e($stats['owned']) ?></b> owned</div>
  <div><b><?= e($stats['wishlist']) ?></b> on wishlist</div>
  <div><b>$<?= number_format($stats['spent'], 2) ?></b> spent</div>
  <div><b><?= e($stats['catalog']) ?></b> in catalog</div>
</section>

<form id="filters" class="filters" method="get" action="/">
  <input type="search" name="q" value="<?= e($q) ?>" placeholder="Search by name or series" aria-label="Search">
  <select name="kind" aria-label="Type">
    <option value="">Amiibo and games</option>
    <option value="amiibo" <?= $kind === 'amiibo' ? 'selected' : '' ?>>Amiibo</option>
    <option value="game" <?= $kind === 'game' ? 'selected' : '' ?>>Games</option>
  </select>
  <select name="status" aria-label="Status">
    <option value="">Any status</option>
    <option value="owned" <?= $status === 'owned' ? 'selected' : '' ?>>Owned</option>
    <option value="wishlist" <?= $status === 'wishlist' ? 'selected' : '' ?>>Wishlist</option>
    <option value="missing" <?= $status === 'missing' ? 'selected' : '' ?>>Not tracked yet</option>
  </select>
  <button type="submit">Filter</button>
</form>

<div id="results"><?php require __DIR__ . '/table.php'; ?></div>

<script>
  const form = document.getElementById('filters');
  const box = document.getElementById('results');
  let timer;
  async function refresh() {
    const params = new URLSearchParams(new FormData(form));
    const res = await fetch('/?' + params + '&partial=1');
    box.innerHTML = await res.text();
    history.replaceState(null, '', '/?' + params);
  }
  form.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(refresh, 250); });
</script>
