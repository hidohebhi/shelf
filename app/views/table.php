<?php if (!$items): ?>
  <p class="empty">
    <?php if ($stats['catalog'] === 0): ?>
      Nothing here yet. Import the amiibo catalog from the menu, or add a game by hand.
    <?php else: ?>
      No items match these filters.
    <?php endif; ?>
  </p>
<?php else: ?>
  <p class="count"><?= e($total) ?> item<?= $total === 1 ? '' : 's' ?></p>
  <ul class="grid">
    <?php foreach ($items as $item): $count = $counts[$item['id']] ?? []; ?>
      <li class="card <?= e($item['kind']) ?>">
        <a href="<?= e(app_url('/items/' . $item['id'])) ?>">
          <div class="thumb">
            <?php if ($image = safe_image_url($item['image_url'])): ?><img loading="lazy" src="<?= e($image) ?>" alt=""><?php endif; ?>
          </div>
          <span class="name"><?= e($item['name']) ?></span>
          <span class="meta"><?= e($item['kind'] === 'amiibo' ? $item['series'] : $item['platform']) ?></span>
        </a>
        <?php if (!empty($count['owned'])): ?>
          <span class="tag own">Owned<?= $count['owned'] > 1 ? ' x' . e($count['owned']) : '' ?></span>
        <?php elseif (!empty($count['wishlist'])): ?>
          <span class="tag wish">Wishlist</span>
        <?php endif; ?>
      </li>
    <?php endforeach; ?>
  </ul>
  <?php if ($pages > 1): ?>
    <nav class="pager">
      <?php if ($page > 1): ?><a href="<?= e(app_url('/')) ?>?<?= e($qs) ?>&amp;page=<?= e($page - 1) ?>">Previous</a><?php endif; ?>
      <span>Page <?= e($page) ?> of <?= e($pages) ?></span>
      <?php if ($page < $pages): ?><a href="<?= e(app_url('/')) ?>?<?= e($qs) ?>&amp;page=<?= e($page + 1) ?>">Next</a><?php endif; ?>
    </nav>
  <?php endif; ?>
<?php endif; ?>
