<?php
require __DIR__ . '/includes/layout.php';
require __DIR__ . '/includes/booking.php';
require_once __DIR__ . '/includes/reviews.php';
require_once __DIR__ . '/includes/gallery.php';
require_resort($pdo);

$in       = add_days(today(), 1);
$out      = add_days(today(), 3);
$adults   = 2;
$children = 0;

$RID       = resort_id();
$exclusive = exclusive_options($pdo, $in, $out);
$types     = $pdo->query("SELECT * FROM room_type WHERE resort_id = $RID AND archived_at IS NULL ORDER BY base_rate")->fetchAll();
$prices    = $pdo->query("SELECT * FROM price_item WHERE resort_id = $RID AND archived_at IS NULL ORDER BY category, sort_order, item_name")->fetchAll();
$cottages  = cottage_availability($pdo, $in);
$entrance  = array_values(array_filter($prices, fn($p) => $p['category'] === 'Entrance fee'));
$fromRate = $types ? (float)$types[0]['base_rate'] : 0;

$allGallery = gallery_photos($pdo, $RID);
$strip      = array_slice($allGallery, 0, 4);
$rStats   = review_stats($pdo, $RID);
$rLatest  = $pdo->query("SELECT * FROM review WHERE resort_id = $RID AND status = 'Published' ORDER BY (comment IS NULL OR comment = ''), created_at DESC, review_id DESC LIMIT 3")->fetchAll();
$allStats = review_stats_all($pdo);
$curProv  = trim((string)($resort['province'] ?? ''));
$curCity  = resort_city($resort);
$otherStmt = $pdo->prepare(
    "SELECT r.*,
            (SELECT MIN(p.price) FROM price_item p WHERE p.resort_id = r.resort_id AND p.category = 'Cottage (day use)' AND p.archived_at IS NULL) AS cottage_from,
            (SELECT COUNT(*) FROM price_item p WHERE p.resort_id = r.resort_id AND p.category = 'Cottage (day use)' AND p.archived_at IS NULL) AS cottages,
            (SELECT MIN(t.base_rate) FROM room_type t WHERE t.resort_id = r.resort_id AND t.archived_at IS NULL) AS from_rate,
            (SELECT COUNT(*) FROM room x WHERE x.resort_id = r.resort_id AND x.status <> 'Maintenance' AND x.archived_at IS NULL) AS rooms,
            (SELECT COUNT(*) FROM pool p WHERE p.resort_id = r.resort_id AND p.archived_at IS NULL) AS pools
       FROM resort r
      WHERE r.is_active = 1 AND r.archived_at IS NULL AND r.resort_id <> ?
      ORDER BY (? <> '' AND COALESCE(r.province, '') = ?) DESC,
               (? <> '' AND r.location LIKE ?) DESC,
               r.sort_order, r.name
      LIMIT 6"
);
$cityLike = '%' . addcslashes($curCity, '%_\\') . '%';
$otherStmt->execute([$RID, $curProv, $curProv, $curCity, $cityLike]);
$otherResorts = $otherStmt->fetchAll();

site_start('Welcome', '', 'landing bleed');
?>
<section class="landing-hero">
  <div class="lh-copy">
    <?php
      $heroClosures = resort_upcoming_closures($pdo, $RID);
      $heroClosedToday = null;
      foreach ($heroClosures as $hc) {
          if ($hc['start_date'] <= today() && $hc['end_date'] >= today()) {
              $heroClosedToday = $hc;
              break;
          }
      }
      if ($heroClosedToday): ?>
        <p class="lh-closed-pill" role="status">
          <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
          <span>Closed today · <?= h(resort_closure_label($heroClosedToday)) ?></span>
        </p>
      <?php elseif ($heroClosures): ?>
        <p class="lh-closed-pill is-upcoming" role="status">
          <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
          <span>Closed on <?= h(resort_closure_label($heroClosures[0])) ?></span>
        </p>
      <?php endif; ?>
    <h1><?= h($config['resort']) ?></h1>
    <p class="hero-rating"><?= rating_line($rStats, ru('reviews.php')) ?></p>
    <p class="lead"><?= h($config['tagline']) ?></p>
    <?php if (!empty($resort['location'])):
        $hasCoords = isset($resort['latitude'], $resort['longitude']) && $resort['latitude'] !== null && $resort['longitude'] !== null;
        $lat       = $hasCoords ? (float)$resort['latitude'] : null;
        $lng       = $hasCoords ? (float)$resort['longitude'] : null;
        $mapQuery  = trim($config['resort'] . ', ' . (string)$resort['location'] . (!empty($resort['province']) ? ', ' . $resort['province'] : '') . ', Philippines');
        $dirDest   = $hasCoords ? ($lat . ',' . $lng) : $mapQuery;
        $dirUrl    = 'https://www.google.com/maps/dir/?api=1&destination=' . rawurlencode($dirDest);
        $gmapsPin  = 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($dirDest);
        if ($hasCoords) {
            $osmEmbed = 'https://www.openstreetmap.org/export/embed.html?bbox=' . ($lng - 0.01) . '%2C' . ($lat - 0.008) . '%2C' . ($lng + 0.01) . '%2C' . ($lat + 0.008) . '&layer=mapnik&marker=' . $lat . '%2C' . $lng;
            $osmUrl   = 'https://www.openstreetmap.org/?mlat=' . $lat . '&mlon=' . $lng . '#map=16/' . $lat . '/' . $lng;
        } else {
            $osmEmbed = 'https://maps.google.com/maps?q=' . rawurlencode($mapQuery) . '&t=&z=15&ie=UTF8&iwloc=&output=embed';
            $osmUrl   = 'https://www.openstreetmap.org/search?query=' . rawurlencode($mapQuery);
        }
    ?>
    <p class="lh-address">
      <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/></svg>
      <span><?= h($resort['location']) ?></span>
      <button type="button" class="lh-map-btn" data-map-open aria-haspopup="dialog">View in maps</button>
    </p>
    <?php endif; ?>
    <?php if ($strip): ?>
    <div class="lh-strip">
      <?php foreach ($strip as $ph): ?>
        <a href="<?= h(gallery_url($ph)) ?>" data-lightbox="home"><img src="<?= h(gallery_url($ph, true)) ?>" alt="<?= h((string)($ph['caption'] ?: 'Photo of ' . $config['resort'])) ?>" loading="lazy" decoding="async"></a>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <p class="lh-actions"><button type="button" class="btn" data-form-open="resort-photos-modal">See all photos<?= count($allGallery) > 0 ? ' (' . count($allGallery) . ')' : '' ?></button></p>
  </div>

  <?php require __DIR__ . '/includes/search_form.php'; ?>
</section>

<?= resort_closure_banner_html($pdo, $RID) ?>

<?= exclusive_cards($exclusive, null, 2) ?>

<?php if ($types): ?>
<section class="block">
  <div class="block-head">
    <h2>Overnight rooms &amp; stays</h2>
  </div>
  <?= capped_list(array_map('room_card', $types), 2) ?>
</section>
<?php endif; ?>

<?php if ($cottages): ?>
<section class="block" id="cottages">
  <div class="block-head">
    <h2>Day-use cottages</h2>
  </div>
  <?= capped_list(array_map(fn($c) => cottage_card($c, $in, $adults, $children), $cottages), 2) ?>
</section>
<?php endif; ?>

<?php if ($entrance): ?>
<section class="block">
  <div class="block-head">
    <h2>Entrance fees</h2>
    <a href="<?= h(ru('pricelist.php')) ?>">See price list</a>
  </div>
  <div class="panel">
    <ul class="price-rows">
      <?php foreach ($entrance as $r): ?>
        <li>
          <span class="pr-name"><?= h($r['item_name']) ?><?php if (!empty($r['note'])): ?><small class="muted"><?= h($r['note']) ?></small><?php endif; ?></span>
          <span class="pr-amt"><?php if ((float)$r['price'] === 0.0): ?><b>Free</b><?php else: ?><b><?= h(money($r['price'])) ?></b><small class="muted"><?= h($r['unit']) ?></small><?php endif; ?></span>
        </li>
      <?php endforeach; ?>
    </ul>
  </div>
</section>
<?php endif; ?>

<?php if ($rLatest): ?>
<section class="block" id="reviews">
  <div class="block-head"><h2>What guests say</h2><a href="<?= h(ru('reviews.php')) ?>">See all <?= h(plural($rStats['count'], 'review')) ?></a></div>
  <div class="review-list"><?php $rMedia = review_media_map($pdo, $rLatest); $rBooked = review_booked_map($pdo, $rLatest); foreach ($rLatest as $r) { $ridKey = (int)$r['review_id']; echo review_card($r, $rMedia[$ridKey] ?? [], $rBooked[$ridKey] ?? ''); } ?></div>
</section>
<?php endif; ?>

<?php if ($otherResorts): ?>
<section class="block" id="more-resorts">
  <div class="block-head"><h2>You may also like</h2><a href="resorts.php">All resorts</a></div>
  <div class="type-list">
    <?php foreach ($otherResorts as $r):
        $theme = RESORT_THEMES[$r['theme']] ?? RESORT_THEMES['ocean'];
        $hero  = (preg_match('#^[a-z0-9_\-]+(/[a-z0-9_\-.]+)?\.(jpe?g|png|webp)$#i', (string)$r['hero_image']) && is_file(__DIR__ . '/assets/' . $r['hero_image'])) ? 'assets/' . $r['hero_image'] . '?v=' . filemtime(__DIR__ . '/assets/' . $r['hero_image']) : '';
        $url   = 'landing.php?r=' . rawurlencode($r['slug']);
        $shortLoc = address_short((string)($r['location'] ?? ''), (string)($r['province'] ?? ''));
    ?>
    <article class="type-row has-photo">
      <a class="tr-photo<?= $hero === '' ? ' no-photo' : '' ?>" href="<?= h($url) ?>" style="<?= $hero !== '' ? 'background-image:url(\'' . h($hero) . '\')' : 'background-image:' . h($theme[1]) ?>" aria-label="Open <?= h($r['name']) ?>"></a>
      <div>
        <p class="muted" style="margin:0 0 2px;font-size:13px">
          <?= $shortLoc !== '' ? '<strong>' . h($shortLoc) . '</strong> · ' : '' ?><?= rating_line($allStats[(int)$r['resort_id']] ?? [], ru('reviews.php', $r['slug'])) ?>
        </p>
        <h2><a href="<?= h($url) ?>"><?= h($r['name']) ?></a></h2>
        <?php if (!empty($r['tagline'])): ?><p><?= h($r['tagline']) ?></p><?php endif; ?>
        <p class="muted"><?= (int)$r['cottages'] > 0 ? h(plural((int)$r['cottages'], 'cottage type')) . ' · ' : '' ?><?= h(plural((int)$r['rooms'], 'room')) ?> · <?= h(plural((int)$r['pools'], 'pool')) ?></p>
      </div>
      <div class="type-side">
        <p class="price"><?php if ($r['cottage_from'] !== null): ?><small>Cottages from</small> <?= h(money($r['cottage_from'])) ?><?php elseif ($r['from_rate'] !== null): ?><small>From</small> <?= h(money($r['from_rate'])) ?> <small>per night</small><?php endif; ?></p>
        <div class="reserve">
          <a class="btn primary" href="<?= h($url) ?>">View resort</a>
        </div>
      </div>
    </article>
    <?php endforeach; ?>
  </div>
</section>
<?php endif; ?>

<?php if (!empty($resort['location'])): ?>
<div class="map-modal" id="resort-map-modal" role="dialog" aria-modal="true" aria-labelledby="map-modal-title" hidden>
  <div class="map-modal-card">
    <div class="map-modal-head">
      <div>
        <h2 id="map-modal-title"><?= h($config['resort']) ?></h2>
        <p class="muted" style="margin:2px 0 0;font-size:13.5px"><?= h($resort['location']) ?><?= !empty($resort['province']) ? ', ' . h($resort['province']) : '' ?><?= $hasCoords ? ' · ' . number_format($lat, 5) . ', ' . number_format($lng, 5) : '' ?></p>
      </div>
      <button type="button" class="map-modal-close" data-map-close aria-label="Close map">&times;</button>
    </div>
    <div class="map-modal-frame">
      <iframe data-src="<?= h($osmEmbed) ?>" title="Map of <?= h($config['resort']) ?>" loading="lazy" referrerpolicy="no-referrer-when-downgrade" allowfullscreen></iframe>
    </div>
    <div class="map-modal-foot">
      <a class="btn primary" href="<?= h($dirUrl) ?>" target="_blank" rel="noopener">Get directions &rarr;</a>
      <a class="btn" href="<?= h($gmapsPin) ?>" target="_blank" rel="noopener">Open in Google Maps</a>
      <a class="btn" href="<?= h($osmUrl) ?>" target="_blank" rel="noopener">Open in OpenStreetMap</a>
    </div>
  </div>
</div>
<script>
(function () {
  var modal = document.getElementById('resort-map-modal');
  if (!modal) return;
  var frame = modal.querySelector('iframe[data-src]');
  var openBtns = document.querySelectorAll('[data-map-open]');
  var closeBtns = modal.querySelectorAll('[data-map-close]');
  function openMap() {
    if (frame && !frame.getAttribute('src')) {
      frame.setAttribute('src', frame.getAttribute('data-src') || '');
    }
    modal.hidden = false;
    document.body.style.overflow = 'hidden';
    var closeBtn = modal.querySelector('[data-map-close]');
    if (closeBtn) closeBtn.focus();
  }
  function closeMap() {
    modal.hidden = true;
    document.body.style.overflow = '';
  }
  openBtns.forEach(function (b) { b.addEventListener('click', openMap); });
  closeBtns.forEach(function (b) { b.addEventListener('click', closeMap); });
  modal.addEventListener('click', function (e) { if (e.target === modal) closeMap(); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !modal.hidden) closeMap(); });
})();
</script>
<?php endif; ?>

<div class="modal" id="resort-photos-modal" data-form-modal role="dialog" aria-modal="true" aria-labelledby="resort-photos-title">
  <div class="modal-card form-card" style="max-width:920px;width:94vw">
    <div class="modal-head">
      <h2 id="resort-photos-title">Photos of <?= h($config['resort']) ?></h2>
      <button type="button" class="modal-x" data-modal-close aria-label="Close">&times;</button>
    </div>
    <?php if (!$allGallery): ?>
      <p class="muted" style="margin:8px 0 16px">No photos yet. Please check back soon.</p>
    <?php else: ?>
      <div class="gallery-grid" style="max-height:68vh;overflow:auto;padding-right:4px">
        <?php foreach ($allGallery as $p): ?>
          <a class="gal-item" href="<?= h(gallery_url($p)) ?>" data-lightbox="resort-gallery">
            <img src="<?= h(gallery_url($p, true)) ?>" alt="<?= h((string)($p['caption'] ?: 'Photo of ' . $config['resort'])) ?>" loading="lazy" decoding="async">
            <?php if (!empty($p['caption'])): ?><span><?= h($p['caption']) ?></span><?php endif; ?>
          </a>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
    <div class="modal-actions">
      <button class="btn" type="button" data-modal-close>Close</button>
    </div>
  </div>
</div>

<?php site_end();
