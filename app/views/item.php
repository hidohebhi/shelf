<?php
$title = $item['name'] . ' - Shelf';
$details = array_filter([
    ucfirst($item['kind']),
    $item['platform'],
    $item['series'],
], static fn($value): bool => $value !== null && $value !== '');
?>
<a class="back" href="<?= e(app_url('/')) ?>">Back to collection</a>

<?php if ($artworkMessage): ?><p class="notice"><?= e($artworkMessage) ?></p><?php endif; ?>

<section class="detail">
  <div class="thumb big <?= e($item['kind']) ?>">
    <?php if ($image = safe_image_url($item['image_url'])): ?><img src="<?= e($image) ?>" alt=""><?php endif; ?>
  </div>
  <div>
    <h1><?= e($item['name']) ?></h1>
    <p class="meta"><?= e(implode(', ', $details)) ?></p>
    <?php if ($item['kind'] === 'game' && trim((string)($item['image_url'] ?? '')) === ''): ?>
      <form method="post" action="<?= e(app_url('/items/' . $item['id'] . '/lookup-artwork')) ?>">
        <?= csrf_field() ?>
        <button type="submit">Look up cover artwork</button>
      </form>
    <?php endif; ?>
    <?php if ($item['external_id'] === null): ?>
      <form method="post" action="<?= e(app_url('/items/' . $item['id'] . '/delete')) ?>" class="inline"
            onsubmit="return confirm('Delete this item and all its copies?')">
        <?= csrf_field() ?>
        <button class="link danger" type="submit">Delete item</button>
      </form>
    <?php endif; ?>
  </div>
</section>

<h2>Your copies</h2>
<?php if ($copies): ?>
  <ul class="copies">
    <?php foreach ($copies as $copy):
      $copyDetails = array_filter([
          $copy['condition'] ? ucfirst($copy['condition']) : null,
          $copy['price'] !== null ? '$' . number_format((float)$copy['price'], 2) : null,
          $copy['purchase_date'],
          $copy['notes'],
      ], static fn($value): bool => $value !== null && $value !== '');
    ?>
      <li>
        <span class="tag <?= $copy['status'] === 'owned' ? 'own' : 'wish' ?>"><?= e(ucfirst($copy['status'])) ?></span>
        <span><?= e($copyDetails ? implode(', ', $copyDetails) : 'No details') ?></span>
        <span class="actions">
          <?php if ($copy['status'] === 'wishlist'): ?>
            <form method="post" action="<?= e(app_url('/copies/' . $copy['id'] . '/own')) ?>" class="inline"><?= csrf_field() ?><button class="link" type="submit">Mark as owned</button></form>
          <?php endif; ?>
          <form method="post" action="<?= e(app_url('/copies/' . $copy['id'] . '/delete')) ?>" class="inline"><?= csrf_field() ?><button class="link danger" type="submit">Remove</button></form>
        </span>
        <?php if ($copy['status'] === 'wishlist'): ?>
          <div class="estimate-control">
            <a href="<?= e($ebaySearchUrl) ?>" target="_blank" rel="noopener noreferrer">Search eBay</a>
            <form method="post" action="<?= e(app_url('/copies/' . $copy['id'] . '/estimate')) ?>" class="estimate-form">
              <?= csrf_field() ?>
              <label>Estimated price
                <input name="estimate" type="number" min="0" step="0.01" inputmode="decimal"
                       value="<?= $copy['estimated_price'] !== null ? e(number_format((float)$copy['estimated_price'], 2, '.', '')) : '' ?>">
              </label>
              <button type="submit">Save estimate</button>
              <button class="secondary" type="submit" name="clear" value="true">Clear</button>
            </form>
          </div>
        <?php endif; ?>
      </li>
    <?php endforeach; ?>
  </ul>
<?php else: ?>
  <p class="empty">You haven't added a copy or wishlist entry for this yet.</p>
<?php endif; ?>

<form method="post" action="<?= e(app_url('/items/' . $item['id'] . '/copies')) ?>" class="copy-form">
  <?= csrf_field() ?>
  <h3>Add a copy</h3>
  <label>Status
    <select name="status"><option value="owned">Owned</option><option value="wishlist">Wishlist</option></select>
  </label>
  <label>Estimated price (wishlist) <input name="estimated_price" type="number" min="0" step="0.01" inputmode="decimal"></label>
  <label>Condition
    <select name="condition"><option value="">Not set</option><?php foreach ($conditions as $condition): ?><option value="<?= e($condition) ?>"><?= e(ucfirst($condition)) ?></option><?php endforeach; ?></select>
  </label>
  <label>Price paid <input name="price" inputmode="decimal" placeholder="0.00"></label>
  <label>Purchase date <input name="purchase_date" type="date"></label>
  <label class="wide">Notes <input name="notes" placeholder="Where you bought it, edition, etc."></label>
  <button type="submit">Add copy</button>
</form>

<?php if ($item['kind'] === 'amiibo' || $links): ?>
  <h2><?= $item['kind'] === 'amiibo' ? 'Games that support this amiibo' : 'Amiibo that work with this game' ?></h2>
  <?php if ($links): ?>
    <p class="count">You own <?= e($ownedLinks) ?> of <?= e(count($links)) ?>.</p>
    <ul class="links">
      <?php foreach ($links as $link): ?>
        <li>
          <a href="<?= e(app_url('/items/' . $link['id'])) ?>"><?= e($link['name']) ?></a>
          <span class="meta"><?= e($link['platform'] ?: ($link['series'] ?? '')) ?></span>
          <?php if ($link['owned']): ?><span class="tag own">Owned</span><?php endif; ?>
          <?php if ($link['usage']): ?><div class="usage"><?= e($link['usage']) ?></div><?php endif; ?>
        </li>
      <?php endforeach; ?>
    </ul>
  <?php else: ?>
    <p class="empty">No compatibility data for this item.</p>
  <?php endif; ?>
<?php endif; ?>
