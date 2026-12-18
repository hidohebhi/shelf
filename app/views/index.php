<?php if ($msg !== ''): ?><p class="notice"><?= e($msg) ?></p><?php endif; ?>

<section class="stats">
  <div><a href="<?= e(app_url('/?status=owned')) ?>"><b><?= e($stats['owned']) ?></b> owned</a></div>
  <div><a href="<?= e(app_url('/?status=wishlist')) ?>"><b><?= e($stats['wishlist']) ?></b> on wishlist</a></div>
  <div><b>$<?= number_format($stats['spent'], 2) ?></b> spent</div>
  <div><b><?= e($stats['catalog']) ?></b> in catalog</div>
</section>

<form id="filters" class="filters" method="get" action="<?= e(app_url('/')) ?>">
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
  const homeUrl = <?= json_encode(app_url('/'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES) ?>;
  let timer;
  async function refresh() {
    const params = new URLSearchParams(new FormData(form));
    const res = await fetch(homeUrl + '?' + params + '&partial=1');
    box.innerHTML = await res.text();
    history.replaceState(null, '', homeUrl + '?' + params);
  }
  form.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(refresh, 250); });
</script>
