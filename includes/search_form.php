<?php
/**
 * Cottage-first search form (single unified bar matching the site's native search-card design).
 * Expects: $in, $out, $adults, $children, $formId (optional), $action (optional), $searchMode (optional: 'cottage'|'rooms').
 */
$action     = $action ?? 'search.php';
$allowMode  = $action === 'search.php';
$validModes = ['all', 'cottage', 'rooms', 'units', 'building', 'pool'];
$rawMode    = (string)($searchMode ?? ($_GET['mode'] ?? 'cottage'));
$searchMode = $allowMode ? (in_array($rawMode, $validModes, true) ? $rawMode : 'cottage') : 'rooms';
$isDayMode  = in_array($searchMode, ['cottage', 'pool'], true);
$isCotMode  = $isDayMode;
$showDest   = false;
?>
<form method="get" action="<?= h($action) ?>" class="search-card<?= $isDayMode ? ' is-cottage' : '' ?>" data-stay id="<?= h($formId ?? 'book') ?>">
  <?= rhidden() ?>
  <?php if ($allowMode): ?>
  <label><span>Type</span>
    <select name="mode" data-mode-select>
      <option value="all"<?= $searchMode === 'all' ? ' selected' : '' ?>>All stays &amp; day use</option>
      <option value="cottage"<?= $searchMode === 'cottage' ? ' selected' : '' ?>>Cottage (Day use)</option>
      <option value="rooms"<?= $searchMode === 'rooms' ? ' selected' : '' ?>>Overnight room</option>
      <option value="units"<?= $searchMode === 'units' ? ' selected' : '' ?>>Standalone units &amp; Villas</option>
      <option value="building"<?= $searchMode === 'building' ? ' selected' : '' ?>>Whole building / Resort</option>
      <option value="pool"<?= $searchMode === 'pool' ? ' selected' : '' ?>>Private pool (Day use)</option>
    </select>
  </label>
  <?php endif; ?>
  <label><span data-in-label><?= $isCotMode ? 'Visit date' : 'Check-in' ?></span>
    <input type="date" name="check_in" value="<?= h($in) ?>" min="<?= h(today()) ?>" max="<?= h(add_days(today(), (int)$config['max_advance_days'])) ?>" required>
  </label>
  <label data-out-wrap<?= $isCotMode ? ' hidden' : '' ?>><span>Check-out <em class="nights" data-nights></em></span>
    <input type="date" name="check_out" value="<?= h($out) ?>" min="<?= h(add_days(today(), 1)) ?>"<?= $isCotMode ? ' disabled' : ' required' ?>>
  </label>
  <label><span>Guests</span>
    <input type="number" name="adults" value="<?= max(1, (int)$adults + (int)$children) ?>" min="1" max="50" step="1" required>
  </label>
  <input type="hidden" name="children" value="0">
  <button class="btn primary" type="submit" data-search-btn><?= $isCotMode ? 'Find cottages' : 'Check rooms' ?></button>
</form>
