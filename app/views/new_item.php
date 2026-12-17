<a class="back" href="<?= e(app_url('/')) ?>">Back to collection</a>
<h1>Add an item</h1>
<p class="meta">Use this for games, or for anything missing from the imported catalog.</p>
<form method="post" action="<?= e(app_url('/items')) ?>" class="copy-form">
  <?= csrf_field() ?>
  <label>Type
    <select name="kind"><option value="game">Game</option><option value="amiibo">Amiibo</option></select>
  </label>
  <label>Name <input name="name" required></label>
  <label>Platform
    <input name="platform" list="platforms" placeholder="Switch">
    <datalist id="platforms"><option>Switch</option><option>3DS</option><option>Wii U</option><option>Wii</option><option>DS</option></datalist>
  </label>
  <label>Series <input name="series" placeholder="Super Mario"></label>
  <button type="submit">Add item</button>
</form>
