<?php
require __DIR__ . '/includes/layout.php';
require __DIR__ . '/includes/booking.php';
require_once __DIR__ . '/includes/gallery.php';
require_once __DIR__ . '/includes/reviews.php';
require_resort($pdo);

$exScope   = (string)($_GET['exclusive'] ?? '');
$cottageId = (int)($_GET['cottage'] ?? 0);
$id        = (int)($_GET['id'] ?? 0);
$isEx      = in_array($exScope, ['Resort', 'Building', 'Pool'], true);
$isCottage = !$isEx && $cottageId > 0;

$loggedIn = (int)($_SESSION['guest_id'] ?? 0) > 0;
$arrow    = fn(string $d) => '<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="' . $d . '"/></svg>';

if ($isEx) {
    $RID        = resort_id();
    $exTargetId = $exScope === 'Resort' ? $RID : (int)($_GET['target'] ?? 0);
    $in         = isset($_GET['check_in']) ? (string)$_GET['check_in'] : add_days(today(), 1);
    $defaultOut = $exScope === 'Pool'
        ? (valid_date($in) ? add_days($in, 1) : add_days(today(), 2))
        : (valid_date($in) ? add_days($in, 2) : add_days(today(), 3));
    $out        = isset($_GET['check_out']) ? (string)$_GET['check_out'] : $defaultOut;

    $ex = exclusive_target($pdo, $exScope, $exTargetId, $in, $out);
    if (!$ex) {
        redirect(ru('rooms.php'));
    }

    $title    = (string)$ex['name'];
    $cap      = max(1, (int)$ex['capacity']);
    $rate     = (float)$ex['rate'];
    $isPool   = $exScope === 'Pool';
    $unit     = $isPool ? 'per day' : 'per night';
    $stLbl    = !empty($ex['is_single_unit']) ? (string)($ex['structure_type'] ?? 'Unit') : 'Entire building';
    $kindLbl  = ['Resort' => 'Entire resort', 'Building' => $stLbl, 'Pool' => 'Entire pool'][$exScope];
    $bookVerb = ['Resort' => 'Book entire resort', 'Building' => (!empty($ex['is_single_unit']) ? 'Book ' . $stLbl : 'Book entire building'), 'Pool' => 'Book entire pool'][$exScope];

    $adults   = max(1, (int)($_GET['adults'] ?? min(4, $cap)));
    $children = max(0, (int)($_GET['children'] ?? 0));
    $guests   = $adults + $children;

    $problems = validate_stay($in, $out, $adults, $children, $cap);
    $n        = !$problems ? nights($in, $out) : 1;
    $ok       = !$problems && $ex['free'] && $guests <= $cap && ($isPool || !empty($ex['is_single_unit']) || count($ex['rooms']) > 0);

    // Group included rooms by room type
    $roomGroups = [];
    $roomsByBuilding = [];
    foreach ($ex['rooms'] as $rm) {
        $rtId = (int)$rm['room_type_id'];
        $bId  = (int)($rm['building_id'] ?? 0);
        $roomsByBuilding[$bId][] = $rm;
        if (!isset($roomGroups[$rtId])) {
            $rtPhotos = room_photos((string)$rm['type_name']);
            $roomGroups[$rtId] = [
                'room_type_id'     => $rtId,
                'type_name'        => (string)$rm['type_name'],
                'type_description' => trim((string)($rm['type_description'] ?? '')),
                'max_occupancy'    => (int)$rm['max_occupancy'],
                'base_rate'        => (float)$rm['base_rate'],
                'photo'            => $rtPhotos ? $rtPhotos[0]['url'] : resort_hero(),
                'rooms'            => [],
            ];
        }
        $roomGroups[$rtId]['rooms'][] = $rm;
    }

    $allCottages = $exScope === 'Resort' ? $ex['cottages'] : cottage_availability($pdo, $in);
    if ($exScope === 'Resort') {
        $allPools = $ex['pools'];
    } else {
        $pSt = $pdo->prepare('SELECT * FROM pool WHERE resort_id = ? AND archived_at IS NULL ORDER BY pool_id');
        $pSt->execute([$RID]);
        $allPools = $pSt->fetchAll();
    }
    $sSt = $pdo->prepare('SELECT * FROM service WHERE resort_id = ? AND archived_at IS NULL ORDER BY category, service_name');
    $sSt->execute([$RID]);
    $allServices = $sSt->fetchAll();

    // Assemble deduplicated photo gallery showing everything included
    $photos     = [];
    $seenPhotos = [];
    $pushPhoto  = function (string $u) use (&$photos, &$seenPhotos): void {
        $u = trim($u);
        if ($u === '' || isset($seenPhotos[$u])) {
            return;
        }
        $seenPhotos[$u] = true;
        $photos[] = ['url' => $u, 'fit' => 'cover', 'portrait' => false];
    };

    $pushPhoto((string)($ex['photo'] ?? ''));
    if ($exScope === 'Resort') {
        $pushPhoto(resort_hero());
        foreach (gallery_photos($pdo, $RID) as $gp) {
            $pushPhoto(gallery_url($gp));
        }
        foreach ($ex['buildings'] as $b) {
            $pushPhoto(exclusive_photo_url($b['photo'] ?? null));
        }
        foreach ($ex['pools'] as $pl) {
            $pushPhoto(exclusive_photo_url($pl['photo'] ?? null));
            foreach (room_photos((string)$pl['name']) as $rp) {
                $pushPhoto($rp['url']);
            }
        }
        foreach ($roomGroups as $rg) {
            foreach (room_photos($rg['type_name']) as $rp) {
                $pushPhoto($rp['url']);
            }
        }
        foreach ($allCottages as $ct) {
            foreach (room_photos((string)$ct['item_name']) as $rp) {
                $pushPhoto($rp['url']);
            }
        }
    } elseif ($exScope === 'Building') {
        foreach (room_photos($title) as $rp) {
            $pushPhoto($rp['url']);
        }
        foreach ($roomGroups as $rg) {
            foreach (room_photos($rg['type_name']) as $rp) {
                $pushPhoto($rp['url']);
            }
        }
        if (!$photos) {
            $pushPhoto(resort_hero());
        }
    } else {
        foreach (room_photos($title) as $rp) {
            $pushPhoto($rp['url']);
        }
        if (!$photos) {
            $pushPhoto(resort_hero());
        }
    }

    $totalCotUnits = array_sum(array_map(fn($c) => max(1, (int)($c['quantity_available'] ?? 1)), $allCottages));
    if ($exScope === 'Resort') {
        $sleepsLine = plural(count($ex['rooms']), 'room')
            . ($totalCotUnits > 0 ? ' · ' . plural($totalCotUnits, 'cottage') : '')
            . (count($ex['pools']) > 0 ? ' · ' . plural(count($ex['pools']), 'pool') : '')
            . ' · Up to ' . $cap . ' guests';
    } elseif ($exScope === 'Building') {
        $sleepsLine = !empty($ex['is_single_unit'])
            ? ('Sleeps up to ' . $cap . ' guests')
            : (plural(count($ex['rooms']), 'room') . ' in this building · Sleeps up to ' . $cap . ' guests');
    } else {
        $sleepsLine = 'Private pool access · Up to ' . $cap . ' guests';
    }

    $paras = [];
    if ($exScope === 'Resort') {
        $rDesc = trim((string)($resort['description'] ?? ''));
        if ($rDesc !== '') {
            foreach (preg_split('/\R{2,}/', $rDesc) ?: [] as $pr) {
                if (trim($pr) !== '') $paras[] = trim($pr);
            }
        }
        $paras[] = 'Reserving the entire resort gives your group exclusive, private access to every overnight room, building, day-use cottage, and swimming pool on the property.';
    } elseif ($exScope === 'Building') {
        if (trim((string)$ex['info']) !== '') {
            $paras[] = trim((string)$ex['info']);
        }
        $paras[] = 'Book every room inside ' . $title . ' together under one reservation so your family, company, or group has the entire wing to yourselves.';
    } else {
        if (trim((string)$ex['info']) !== '') {
            $paras[] = trim((string)$ex['info']);
        }
        $paras[] = 'Reserve ' . $title . ' exclusively for your group—ideal for private celebrations, family gatherings, and team events.';
    }

    $exOpts = exclusive_options($pdo, $in, $out);
    $otherExLinks = [];
    if ($exScope !== 'Resort' && !empty($exOpts['Resort']) && $exOpts['Resort']['rooms']) {
        $otherExLinks[] = [
            'href'  => ru('room.php?exclusive=Resort&target=' . (int)$exOpts['Resort']['id']),
            'label' => 'Entire resort: ' . $exOpts['Resort']['name'],
            'price' => money($exOpts['Resort']['rate']) . '/night',
        ];
    }
    foreach ($exOpts['Building'] as $ob) {
        if ($exScope === 'Building' && (int)$ob['id'] === (int)$ex['id']) continue;
        $otherExLinks[] = [
            'href'  => ru('room.php?exclusive=Building&target=' . (int)$ob['id']),
            'label' => $ob['name'] . ' (building)',
            'price' => money($ob['rate']) . '/night',
        ];
    }
    foreach ($exOpts['Pool'] as $op) {
        if ($exScope === 'Pool' && (int)$op['id'] === (int)$ex['id']) continue;
        $otherExLinks[] = [
            'href'  => ru('room.php?exclusive=Pool&target=' . (int)$op['id']),
            'label' => $op['name'] . ' (pool)',
            'price' => money($op['rate']) . '/day',
        ];
    }

    $itemRev = item_reviews($pdo, $RID, $exScope, $exTargetId);

    site_start($title . ' · ' . $kindLbl, 'rooms', 'room-detail');
    ?>
<div class="page-head">
  <div>
    <p class="rd-kicker"><?= h($kindLbl) ?></p>
    <h1><?= h($title) ?></h1>
    <p class="rd-rating"><?= rating_line($itemRev['stats'], '#reviews') ?></p>
  </div>
</div>

<div class="rd">
  <section class="rd-gallery" aria-label="Photos of <?= h($title) ?>" data-gallery>
    <?php if ($photos): ?>
      <div class="rd-main">
        <img src="<?= h($photos[0]['url']) ?>" alt="<?= h($title) ?>, photo 1 of <?= count($photos) ?>" data-main>
        <?php if (count($photos) > 1): ?>
          <button type="button" class="rd-nav prev" data-prev aria-label="Previous photo"><?= $arrow('M15 6l-6 6 6 6') ?></button>
          <button type="button" class="rd-nav next" data-next aria-label="Next photo"><?= $arrow('M9 6l6 6-6 6') ?></button>
          <span class="rd-count" data-count>1 / <?= count($photos) ?></span>
          <button type="button" class="rd-all" data-showall><?= icon('photos', 16) ?> Show all <?= count($photos) ?> photos</button>
        <?php endif; ?>
      </div>
      <?php foreach ($photos as $i => $p): ?>
        <a href="<?= h($p['url']) ?>" data-lightbox="room" data-room-photo hidden><img src="<?= h($p['url']) ?>" alt="<?= h($title) ?>, photo <?= $i + 1 ?> of <?= count($photos) ?>"></a>
      <?php endforeach; ?>
      <?php if (count($photos) > 1): ?>
      <div class="rd-thumbs">
        <?php foreach ($photos as $i => $p): ?>
          <button type="button" class="rd-thumb<?= $i === 0 ? ' is-on' : '' ?>" data-thumb="<?= $i ?>" data-src="<?= h($p['url']) ?>" aria-label="Show photo <?= $i + 1 ?>"<?= $i === 0 ? ' aria-current="true"' : '' ?>>
            <img src="<?= h($p['url']) ?>" alt="" loading="lazy">
          </button>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    <?php else: ?>
      <div class="rd-main no-photo" role="img" aria-label="No photo yet"></div>
    <?php endif; ?>
  </section>

  <aside class="rd-aside">
    <section class="panel rd-book" id="book" aria-label="Book <?= h($title) ?>">
      <p class="rd-kicker"><?= h($kindLbl) ?></p>
      <p class="rd-price"><strong><?= h(money($rate)) ?></strong> <small><?= h($unit) ?></small></p>
      <p class="muted rd-sleeps"><?= h($sleepsLine) ?></p>

      <form method="get" action="checkout.php" class="rd-form" data-stay data-room-form data-exclusive="1" data-cap="<?= $cap ?>" data-live="1" data-self="<?= h(ru('room.php')) ?>">
        <?= rhidden() ?>
        <input type="hidden" name="exclusive" value="<?= h($exScope) ?>" data-self-only>
        <input type="hidden" name="scope" value="<?= h($exScope) ?>">
        <input type="hidden" name="target" value="<?= (int)$ex['id'] ?>">
        <label><span><?= $isPool ? 'Start date' : 'Check-in' ?></span>
          <input type="date" name="check_in" value="<?= h($in) ?>" min="<?= h(today()) ?>" max="<?= h(add_days(today(), (int)$config['max_advance_days'])) ?>" required>
        </label>
        <label><span><?= $isPool ? 'End date' : 'Check-out' ?> <em class="nights" data-nights></em></span>
          <input type="date" name="check_out" value="<?= h($out) ?>" min="<?= h(add_days(today(), 1)) ?>" required>
        </label>
        <label class="rd-wide"><span>Guests (max <?= $cap ?>)</span>
          <input type="number" name="adults" value="<?= $guests ?>" min="1" max="<?= $cap ?>" step="1" required>
        </label>
        <input type="hidden" name="children" value="0">

        <?php if ($problems): ?>
          <div class="notice error rd-wide" role="alert"><?= h($problems[0]) ?></div>
        <?php elseif ($ok): ?>
          <div class="rp-result rd-wide" role="status">
            <p class="rp-result-line"><strong>Available</strong> for <?= h(fdate($in)) ?> to <?= h(fdate($out)) ?>.</p>
            <p class="muted"><?= h($kindLbl) ?> · <?= h(plural($n, $isPool ? 'day' : 'night')) ?> · <?= h(plural($guests, 'guest')) ?></p>
            <p class="rp-total-line">Total <strong class="rp-total"><?= h(money($rate * $n)) ?></strong></p>
          </div>
        <?php else:
          $vac = ($guests <= $cap && !$isPool) ? next_vacant_dates($pdo, $exScope, $exTargetId, $in, $n) : null;
        ?>
          <div class="notice error rd-wide" role="alert">
            <?= h($ex['why'] ?: ($guests > $cap ? 'Holds up to ' . $cap . ' guests.' : 'Not available for those dates. Try other dates.')) ?>
            <?php if ($vac):
              $vacUrl = ru('room.php?exclusive=' . urlencode($exScope) . ($exScope !== 'Resort' ? '&target=' . $exTargetId : '') . '&check_in=' . urlencode($vac['in']) . '&check_out=' . urlencode($vac['out']) . '&adults=' . $guests);
            ?>
              <div style="margin-top:6px">
                Next vacant: <a href="<?= h($vacUrl) ?>" style="font-weight:700;text-decoration:underline"><?= h(fdate($vac['in'])) ?> – <?= h(fdate($vac['out'])) ?></a> (<?= h(plural($n, 'night')) ?>)
              </div>
            <?php endif; ?>
          </div>
        <?php endif; ?>

        <div class="rd-actions rd-wide">
          <button class="btn primary" type="submit"<?= $ok ? '' : ' disabled' ?>><?= h($bookVerb) ?></button>
          <?= str_replace('<button class="btn"', '<button class="btn"' . ($ok ? '' : ' disabled'), trip_add_button()) ?>
        </div>
      </form>

      <?php
        $rPayOn = !empty($config['online_payment_enabled']);
        $rDpPct = $rPayOn ? (int)($config['downpayment_percent'] ?? 50) : 0;
      ?>
      <p class="muted rd-fine"><?= $rDpPct >= 100
        ? '100% GCash/Maya payment required.'
        : ($rDpPct > 0
            ? $rDpPct . '% GCash/Maya downpayment to confirm · balance at resort.'
            : 'Pay at the resort' . ($rPayOn ? ' or via GCash/Maya.' : '.')) ?></p>
    </section>
  </aside>

  <section class="rd-details">
    <h2>About <?= h($exScope === 'Resort' ? $title : 'this ' . strtolower($exScope)) ?></h2>
    <?php foreach ($paras as $para): ?><p><?= h($para) ?></p><?php endforeach; ?>

    <dl class="facts rd-facts">
      <dt>Booking type</dt><dd><?= h($kindLbl) ?> (private / exclusive)</dd>
      <dt>Capacity</dt><dd>Up to <?= $cap ?> guests</dd>
      <dt>Rate</dt><dd><?= h(money($rate)) ?> <?= h($unit) ?></dd>
      <?php if (!$isPool): ?>
        <dt>Rooms included</dt><dd><?= h(plural(count($ex['rooms']), 'room')) ?><?= count($roomGroups) > 0 ? ' across ' . h(plural(count($roomGroups), 'room type')) : '' ?></dd>
      <?php endif; ?>
      <?php if ($exScope === 'Resort' && $totalCotUnits > 0): ?>
        <dt>Cottages included</dt><dd><?= h(plural($totalCotUnits, 'day-use cottage')) ?> (<?= h(plural(count($allCottages), 'style')) ?>)</dd>
      <?php endif; ?>
      <?php if ($exScope === 'Resort' && count($ex['pools']) > 0): ?>
        <dt>Pools included</dt><dd><?= h(plural(count($ex['pools']), 'swimming pool')) ?></dd>
      <?php endif; ?>
      <?php if (!$isPool): ?>
        <dt>Check-in</dt><dd>From <?= h($config['checkin_time']) ?></dd>
        <dt>Check-out</dt><dd>By <?= h($config['checkout_time']) ?></dd>
      <?php endif; ?>
    </dl>

    <div class="rd-inclusions">
      <?php if ($exScope === 'Resort' && count($ex['buildings']) > 0): ?>
      <div class="rd-inc-section">
        <div class="rd-inc-head">
          <h3>Buildings &amp; wings included (<?= count($ex['buildings']) ?>)</h3>
          <p class="muted">Every building and room wing across the resort is reserved for your group.</p>
        </div>
        <div class="rd-inc-grid">
          <?php foreach ($ex['buildings'] as $b):
              $bId    = (int)$b['building_id'];
              $bRooms = $roomsByBuilding[$bId] ?? [];
              $bCap   = array_sum(array_column($bRooms, 'max_occupancy'));
              $bPhoto = exclusive_photo_url($b['photo'] ?? null);
              if ($bPhoto === '') {
                  $bp = room_photos((string)$b['name']);
                  $bPhoto = $bp ? $bp[0]['url'] : resort_hero();
              }
              $bHref = $bRooms ? ru('room.php?exclusive=Building&target=' . $bId) : '';
          ?>
          <article class="rd-inc-card">
            <?php if ($bHref !== ''): ?>
              <a class="rd-inc-photo<?= $bPhoto === '' ? ' no-photo' : '' ?>" href="<?= h($bHref) ?>"<?= $bPhoto !== '' ? ' style="background-image:url(\'' . h($bPhoto) . '\')"' : '' ?> aria-label="View <?= h($b['name']) ?>"></a>
            <?php else: ?>
              <div class="rd-inc-photo<?= $bPhoto === '' ? ' no-photo' : '' ?>"<?= $bPhoto !== '' ? ' style="background-image:url(\'' . h($bPhoto) . '\')"' : '' ?>></div>
            <?php endif; ?>
            <div class="rd-inc-body">
              <div class="rd-inc-top">
                <h4><?= $bHref !== '' ? '<a href="' . h($bHref) . '">' . h($b['name']) . '</a>' : h($b['name']) ?></h4>
                <span class="rd-inc-pill">Included</span>
              </div>
              <p class="muted rd-inc-meta"><?= $bRooms ? h(plural(count($bRooms), 'room') . ' · Sleeps up to ' . $bCap) : 'Resort facility' ?></p>
              <?php if (trim((string)($b['description'] ?? '')) !== ''): ?>
                <p class="rd-inc-desc"><?= h($b['description']) ?></p>
              <?php endif; ?>
              <?php if ($bHref !== ''): ?>
                <a class="rd-inc-link" href="<?= h($bHref) ?>">Inspect building &rarr;</a>
              <?php endif; ?>
            </div>
          </article>
          <?php endforeach; ?>
        </div>
      </div>
      <?php endif; ?>

      <?php if (!$isPool && $roomGroups): ?>
      <div class="rd-inc-section">
        <div class="rd-inc-head">
          <h3><?= $exScope === 'Resort' ? 'Overnight rooms &amp; stays included' : 'Rooms inside ' . h($title) ?> (<?= count($ex['rooms']) ?>)</h3>
          <p class="muted"><?= $exScope === 'Resort'
              ? 'All overnight rooms and villas below are held exclusively for your group. Click any stay to view its full room photos and layout.'
              : 'Every room listed below is inside ' . h($title) . ' and included in your whole-building booking.' ?></p>
        </div>
        <div class="rd-inc-grid">
          <?php foreach ($roomGroups as $rg):
              $rtHref = ru('room.php?id=' . (int)$rg['room_type_id']);
              $rNums  = array_map(function ($rm) use ($exScope) {
                  $lbl = '#' . $rm['room_number'];
                  if ($exScope === 'Building' && !empty($rm['floor'])) {
                      $lbl .= ' (Flr ' . (int)$rm['floor'] . ')';
                  } elseif ($exScope === 'Resort' && !empty($rm['building_name'])) {
                      $lbl .= ' · ' . $rm['building_name'];
                  }
                  return $lbl;
              }, $rg['rooms']);
          ?>
          <article class="rd-inc-card">
            <a class="rd-inc-photo<?= $rg['photo'] === '' ? ' no-photo' : '' ?>" href="<?= h($rtHref) ?>"<?= $rg['photo'] !== '' ? ' style="background-image:url(\'' . h($rg['photo']) . '\')"' : '' ?> aria-label="View <?= h($rg['type_name']) ?>"></a>
            <div class="rd-inc-body">
              <div class="rd-inc-top">
                <h4><a href="<?= h($rtHref) ?>"><?= h($rg['type_name']) ?></a></h4>
                <span class="rd-inc-pill"><?= h(plural(count($rg['rooms']), 'room')) ?></span>
              </div>
              <p class="muted rd-inc-meta">Sleeps up to <?= (int)$rg['max_occupancy'] ?> per room · Regular rate <?= h(money($rg['base_rate'])) ?>/night</p>
              <?php if ($rg['type_description'] !== ''): ?>
                <p class="rd-inc-desc"><?= h($rg['type_description']) ?></p>
              <?php endif; ?>
              <div class="rd-inc-tags">
                <?php foreach (array_slice($rNums, 0, 8) as $rn): ?>
                  <span class="rd-inc-tag"><?= h($rn) ?></span>
                <?php endforeach; ?>
                <?php if (count($rNums) > 8): ?>
                  <span class="rd-inc-tag">+<?= count($rNums) - 8 ?> more</span>
                <?php endif; ?>
              </div>
              <a class="rd-inc-link" href="<?= h($rtHref) ?>">View room details &amp; photos &rarr;</a>
            </div>
          </article>
          <?php endforeach; ?>
        </div>
      </div>
      <?php endif; ?>

      <?php if ($allCottages): ?>
      <div class="rd-inc-section">
        <div class="rd-inc-head">
          <h3><?= $exScope === 'Resort' ? 'Day-use cottages included (' . $totalCotUnits . ')' : 'Day-use cottages at ' . h($config['resort']) ?></h3>
          <p class="muted"><?= $exScope === 'Resort'
              ? 'All open-air and shaded day-use cottages across the resort are yours for dining, lounging, and group activities.'
              : 'Need shaded hangout space by the water? You can also explore or add individual day-use cottages below.' ?></p>
        </div>
        <div class="rd-inc-grid">
          <?php foreach ($allCottages as $ct):
              $ctPhotos = room_photos((string)$ct['item_name']);
              $ctCover  = $ctPhotos ? $ctPhotos[0]['url'] : resort_hero();
              $ctHref   = ru('room.php?cottage=' . (int)$ct['price_item_id']);
              $ctQty    = max(1, (int)($ct['quantity_available'] ?? 1));
              $ctCap    = max(1, (int)($ct['max_guests'] ?? 15));
              $ctNote   = trim((string)($ct['note'] ?? ''));
          ?>
          <article class="rd-inc-card">
            <a class="rd-inc-photo<?= $ctCover === '' ? ' no-photo' : '' ?>" href="<?= h($ctHref) ?>"<?= $ctCover !== '' ? ' style="background-image:url(\'' . h($ctCover) . '\')"' : '' ?> aria-label="View <?= h($ct['item_name']) ?>"></a>
            <div class="rd-inc-body">
              <div class="rd-inc-top">
                <h4><a href="<?= h($ctHref) ?>"><?= h($ct['item_name']) ?></a></h4>
                <span class="rd-inc-pill"><?= $exScope === 'Resort' ? h(plural($ctQty, 'unit') . ' included') : h(money($ct['price'])) ?></span>
              </div>
              <p class="muted rd-inc-meta">Up to <?= $ctCap ?> guests per cottage<?= $exScope === 'Resort' ? ' · Value ' . h(money($ct['price'])) . ' ' . h($ct['unit'] ?: 'each') : ' · ' . h($ct['unit'] ?: 'per cottage') ?></p>
              <?php if ($ctNote !== ''): ?>
                <p class="rd-inc-desc"><?= h($ctNote) ?></p>
              <?php endif; ?>
              <a class="rd-inc-link" href="<?= h($ctHref) ?>">View cottage details &rarr;</a>
            </div>
          </article>
          <?php endforeach; ?>
        </div>
      </div>
      <?php endif; ?>

      <?php if (!$isPool && $allPools): ?>
      <div class="rd-inc-section">
        <div class="rd-inc-head">
          <h3><?= $exScope === 'Resort' ? 'Swimming pools included (' . count($allPools) . ')' : 'Swimming pools at ' . h($config['resort']) ?></h3>
          <p class="muted"><?= $exScope === 'Resort'
              ? 'Every swimming pool on the property is reserved exclusively for your guests.'
              : 'Guests staying in ' . h($title) . ' enjoy access to the resort pools (or book a pool privately when available).' ?></p>
        </div>
        <div class="rd-inc-grid">
          <?php foreach ($allPools as $pl):
              $plPhoto = exclusive_photo_url($pl['photo'] ?? null);
              if ($plPhoto === '') {
                  $pp = room_photos((string)$pl['name']);
                  $plPhoto = $pp ? $pp[0]['url'] : resort_hero();
              }
              $plRate = (float)($pl['rate_per_day'] ?? 0);
              $plHref = $plRate > 0 ? ru('room.php?exclusive=Pool&target=' . (int)$pl['pool_id']) : '';
          ?>
          <article class="rd-inc-card">
            <?php if ($plHref !== ''): ?>
              <a class="rd-inc-photo<?= $plPhoto === '' ? ' no-photo' : '' ?>" href="<?= h($plHref) ?>"<?= $plPhoto !== '' ? ' style="background-image:url(\'' . h($plPhoto) . '\')"' : '' ?> aria-label="View <?= h($pl['name']) ?>"></a>
            <?php else: ?>
              <div class="rd-inc-photo<?= $plPhoto === '' ? ' no-photo' : '' ?>"<?= $plPhoto !== '' ? ' style="background-image:url(\'' . h($plPhoto) . '\')"' : '' ?>></div>
            <?php endif; ?>
            <div class="rd-inc-body">
              <div class="rd-inc-top">
                <h4><?= $plHref !== '' ? '<a href="' . h($plHref) . '">' . h($pl['name']) . '</a>' : h($pl['name']) ?></h4>
                <span class="rd-inc-pill"><?= $exScope === 'Resort' ? 'Included' : ($plRate > 0 ? h(money($plRate)) . '/day private' : 'Resort pool') ?></span>
              </div>
              <p class="muted rd-inc-meta">Up to <?= (int)$pl['max_guests'] ?> guests in the water</p>
              <?php if (trim((string)($pl['description'] ?? '')) !== ''): ?>
                <p class="rd-inc-desc"><?= h($pl['description']) ?></p>
              <?php endif; ?>
              <?php if ($plHref !== ''): ?>
                <a class="rd-inc-link" href="<?= h($plHref) ?>">View pool details &rarr;</a>
              <?php endif; ?>
            </div>
          </article>
          <?php endforeach; ?>
        </div>
      </div>
      <?php endif; ?>

      <?php if ($allServices): ?>
      <div class="rd-inc-section">
        <div class="rd-inc-head">
          <h3>Optional add-ons &amp; resort services</h3>
          <p class="muted">You can add any of these extras during checkout.</p>
        </div>
        <div class="rd-svc-grid">
          <?php foreach ($allServices as $sv): ?>
            <div class="rd-svc-item">
              <div>
                <strong><?= h($sv['service_name']) ?></strong>
                <?php if (trim((string)($sv['category'] ?? '')) !== ''): ?>
                  <small class="muted"><?= h($sv['category']) ?></small>
                <?php endif; ?>
              </div>
              <span class="rd-svc-price"><?= h(money($sv['unit_price'])) ?></span>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
      <?php endif; ?>
    </div>

    <?= item_reviews_section($itemRev, ru('reviews.php')) ?>

    <?php if ($otherExLinks): ?>
    <div class="rp-others">
      <span class="muted">Other whole-place options</span>
      <?php foreach ($otherExLinks as $ol): ?>
        <a href="<?= h($ol['href']) ?>"><?= h($ol['label']) ?> <small><?= h($ol['price']) ?></small></a>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
  </section>
</div>
<?php
    site_end();
    exit;
}

if ($isCottage) {
    $stmt = $pdo->prepare("SELECT * FROM price_item WHERE price_item_id = ? AND resort_id = ? AND category = 'Cottage (day use)' AND archived_at IS NULL");
    $stmt->execute([$cottageId, resort_id()]);
    $cot = $stmt->fetch();
    if (!$cot) {
        redirect(ru('rooms.php'));
    }

    $title  = (string)$cot['item_name'];
    $cap    = max(1, (int)($cot['max_guests'] ?? 15));
    $rate   = (float)$cot['price'];
    $unit   = trim((string)($cot['unit'] ?? '')) ?: 'per cottage';
    $noun   = 'cottage';
    $photos = room_photos($title);
    if (!$photos) {
        $hero = resort_hero();
        if ($hero !== '') {
            $photos = [['url' => $hero, 'fit' => 'cover', 'portrait' => false]];
        }
    }

    $noteText = trim((string)($cot['note'] ?? ''));
    $paras    = $noteText !== '' ? [$noteText] : ['Single day-use cottage at ' . $config['resort'] . '. Ideal for families, friends, and weekend outings.'];

    $in       = isset($_GET['check_in']) ? (string)$_GET['check_in'] : add_days(today(), 1);
    $out      = valid_date($in) ? add_days($in, 1) : add_days(today(), 2);
    $adults   = max(1, (int)($_GET['adults'] ?? min(4, $cap)));
    $children = max(0, (int)($_GET['children'] ?? 0));
    $guests   = $adults + $children;

    $problems = validate_stay($in, $out, $adults, $children, $cap);
    $ent      = cottage_entrance_total($pdo, resort_id(), $adults, $children);
    $totalEst = round($rate + $ent['total'], 2);
    $free     = 0;
    if (!$problems) {
        $ct   = cottage_target($pdo, $cottageId, $in);
        $free = $ct ? (int)$ct['free_qty'] : 0;
    }
    $ok = !$problems && $free > 0;

    $others = $pdo->prepare("SELECT price_item_id, item_name, price FROM price_item WHERE price_item_id <> ? AND resort_id = ? AND category = 'Cottage (day use)' AND archived_at IS NULL ORDER BY sort_order, price");
    $others->execute([$cottageId, resort_id()]);
    $others = $others->fetchAll();

    $itemRev = item_reviews($pdo, resort_id(), 'Cottage', $cottageId);

    site_start($title, 'rooms', 'room-detail');
    ?>
<div class="page-head">
  <div>
    <h1><?= h($title) ?></h1>
    <p class="rd-rating"><?= rating_line($itemRev['stats'], '#reviews') ?></p>
  </div>
</div>

<div class="rd">
  <section class="rd-gallery" aria-label="Photos of <?= h($title) ?>" data-gallery>
    <?php if ($photos): ?>
      <div class="rd-main">
        <img src="<?= h($photos[0]['url']) ?>" alt="<?= h($title) ?>, photo 1 of <?= count($photos) ?>" data-main>
        <?php if (count($photos) > 1): ?>
          <button type="button" class="rd-nav prev" data-prev aria-label="Previous photo"><?= $arrow('M15 6l-6 6 6 6') ?></button>
          <button type="button" class="rd-nav next" data-next aria-label="Next photo"><?= $arrow('M9 6l6 6-6 6') ?></button>
          <span class="rd-count" data-count>1 / <?= count($photos) ?></span>
          <button type="button" class="rd-all" data-showall><?= icon('photos', 16) ?> Show all <?= count($photos) ?> photos</button>
        <?php endif; ?>
      </div>
      <?php foreach ($photos as $i => $p): ?>
        <a href="<?= h($p['url']) ?>" data-lightbox="room" data-room-photo hidden><img src="<?= h($p['url']) ?>" alt="<?= h($title) ?>, photo <?= $i + 1 ?> of <?= count($photos) ?>"></a>
      <?php endforeach; ?>
      <?php if (count($photos) > 1): ?>
      <div class="rd-thumbs">
        <?php foreach ($photos as $i => $p): ?>
          <button type="button" class="rd-thumb<?= $i === 0 ? ' is-on' : '' ?>" data-thumb="<?= $i ?>" data-src="<?= h($p['url']) ?>" aria-label="Show photo <?= $i + 1 ?>"<?= $i === 0 ? ' aria-current="true"' : '' ?>>
            <img src="<?= h($p['url']) ?>" alt="" loading="lazy">
          </button>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    <?php else: ?>
      <div class="rd-main no-photo" role="img" aria-label="No photo yet"></div>
    <?php endif; ?>
  </section>

  <aside class="rd-aside">
    <section class="panel rd-book" id="book" aria-label="Book <?= h($title) ?>">
      <p class="rd-price"><strong><?= h(money($rate)) ?></strong> <small><?= h($unit) ?></small></p>
      <p class="muted rd-sleeps">Day use · Up to <?= $cap ?> guests</p>

      <form method="get" action="checkout.php" class="rd-form" data-room-form data-cap="<?= $cap ?>" data-live="1" data-self="<?= h(ru('room.php')) ?>">
        <?= rhidden() ?>
        <input type="hidden" name="cottage" value="<?= $cottageId ?>" data-self-only>
        <input type="hidden" name="scope" value="Cottage">
        <input type="hidden" name="target" value="<?= $cottageId ?>">
        <input type="hidden" name="check_out" value="<?= h($out) ?>">
        <label class="rd-wide"><span>Visit date</span>
          <input type="date" name="check_in" value="<?= h($in) ?>" min="<?= h(today()) ?>" max="<?= h(add_days(today(), (int)$config['max_advance_days'])) ?>" required>
        </label>
        <label class="rd-wide"><span>Guests</span>
          <input type="number" name="adults" value="<?= $guests ?>" min="1" max="<?= $cap ?>" step="1" required>
        </label>
        <input type="hidden" name="children" value="0">

        <?php if ($problems): ?>
          <div class="notice error rd-wide" role="alert"><?= h($problems[0]) ?></div>
        <?php elseif ($ok): ?>
          <div class="rp-result rd-wide" role="status">
            <p class="rp-result-line"><strong><?= h($free <= 2 ? 'Only ' . plural($free, 'cottage') . ' left' : 'Available') ?></strong> on <?= h(fdate($in)) ?>.</p>
            <p class="muted">1 cottage · Day use · <?= h(plural($guests, 'guest')) ?><?= $ent['total'] > 0.004 ? ' (+ ' . h(money($ent['total'])) . ' entrance)' : '' ?></p>
            <p class="rp-total-line">Total <strong class="rp-total"><?= h(money($totalEst)) ?></strong></p>
          </div>
        <?php else: ?>
          <div class="notice error rd-wide" role="alert">
            Sorry, <?= h($title) ?> is fully booked on <?= h(fdate($in)) ?>. Try another date or look at other cottages below.
          </div>
        <?php endif; ?>

        <div class="rd-actions rd-wide">
          <button class="btn primary" type="submit"<?= $ok ? '' : ' disabled' ?>>Book cottage</button>
          <?= str_replace('<button class="btn"', '<button class="btn"' . ($ok ? '' : ' disabled'), trip_add_button()) ?>
        </div>
      </form>

      <?php
        $rPayOn = !empty($config['online_payment_enabled']);
        $rDpPct = $rPayOn ? (int)($config['downpayment_percent'] ?? 50) : 0;
      ?>
      <p class="muted rd-fine"><?= $rDpPct >= 100
        ? '100% GCash/Maya payment required.'
        : ($rDpPct > 0
            ? $rDpPct . '% GCash/Maya downpayment to confirm · balance at resort.'
            : 'Pay at the resort' . ($rPayOn ? ' or via GCash/Maya.' : '.')) ?></p>
    </section>
  </aside>

  <section class="rd-details">
    <h2>About this cottage</h2>
    <?php foreach ($paras as $para): ?><p><?= h($para) ?></p><?php endforeach; ?>
    <dl class="facts rd-facts">
      <dt>Capacity</dt><dd>Up to <?= $cap ?> guests</dd>
      <dt>Rate</dt><dd><?= h(money($rate)) ?> <?= h($unit) ?></dd>
      <?php if ($ent['total'] > 0.004): ?>
        <dt>Entrance fee</dt><dd><?= h(money($ent['adult_rate'])) ?> per guest</dd>
      <?php endif; ?>
      <dt>Type</dt><dd>Single cottage · Day use</dd>
    </dl>

    <?= item_reviews_section($itemRev, ru('reviews.php')) ?>

    <?php if ($others): ?>
    <div class="rp-others">
      <span class="muted">Other cottages</span>
      <?php foreach ($others as $o): ?>
        <a href="<?= h(ru('room.php?cottage=' . (int)$o['price_item_id'])) ?>"><?= h($o['item_name']) ?> <small><?= h(money($o['price'])) ?></small></a>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
  </section>
</div>
<?php
    site_end();
    exit;
}

$stmt = $pdo->prepare('SELECT * FROM room_type WHERE room_type_id = ? AND resort_id = ? AND archived_at IS NULL');
$stmt->execute([$id, resort_id()]);
$type = $stmt->fetch();
if (!$type) {
    redirect(ru('rooms.php'));
}

$cap    = (int)$type['max_occupancy'];
$noun   = stripos($type['type_name'], 'cottage') !== false ? 'cottage' : 'room';
$photos = room_photos($type['type_name']);
if (!$photos) {
    // No photos uploaded for this type yet: show the resort's main picture instead (or a colour block).
    $hero = resort_hero();
    if ($hero !== '') {
        $photos = [['url' => $hero, 'fit' => 'cover', 'portrait' => false]];
    }
}

$text  = trim((string)($type['details'] ?? '')) !== '' ? (string)$type['details'] : (string)$type['description'];
$paras = array_values(array_filter(array_map('trim', preg_split('/\R{2,}/', $text) ?: [])));

// Looking at the room is open to everyone. Availability is shown for guests who are logged in; a visitor
// who presses Book now or Add to trip is asked to log in or create an account first (checkout does that).
$in       = isset($_GET['check_in'])  ? (string)$_GET['check_in']  : add_days(today(), 1);
$out      = isset($_GET['check_out']) ? (string)$_GET['check_out'] : add_days(today(), 3);
$adults   = max(1, (int)($_GET['adults'] ?? min(2, $cap)));
$children = max(0, (int)($_GET['children'] ?? 0));
$guests   = $adults + $children;
$need     = rooms_needed($guests, $cap);

$problems = validate_stay($in, $out, $adults, $children);
$free = $n = 0;
if (!$problems) {
    $n = nights($in, $out);
    $free = count(available_rooms($pdo, $in, $out, $id));
}
$maxPick = min($free, (int)$config['max_rooms_per_booking']);
$ok = !$problems && ($free >= $need && $need <= $maxPick);
if (!$problems && $need > (int)$config['max_rooms_per_booking']) {
    $ok = false;
}

$others = $pdo->prepare('SELECT room_type_id, type_name, base_rate FROM room_type WHERE room_type_id <> ? AND resort_id = ? AND archived_at IS NULL ORDER BY base_rate');
$others->execute([$id, resort_id()]);
$others = $others->fetchAll();

$itemRev = item_reviews($pdo, resort_id(), 'RoomType', $id);

site_start($type['type_name'], 'rooms', 'room-detail');
?>
<div class="page-head">
  <div>
    <h1><?= h($type['type_name']) ?></h1>
    <p class="rd-rating"><?= rating_line($itemRev['stats'], '#reviews') ?></p>
  </div>
</div>

<div class="rd">
  <section class="rd-gallery" aria-label="Photos of the <?= h($type['type_name']) ?>" data-gallery>
    <?php if ($photos): ?>
      <div class="rd-main">
        <img src="<?= h($photos[0]['url']) ?>" alt="<?= h($type['type_name']) ?>, photo 1 of <?= count($photos) ?>" data-main>
        <?php if (count($photos) > 1): ?>
          <button type="button" class="rd-nav prev" data-prev aria-label="Previous photo"><?= $arrow('M15 6l-6 6 6 6') ?></button>
          <button type="button" class="rd-nav next" data-next aria-label="Next photo"><?= $arrow('M9 6l6 6-6 6') ?></button>
          <span class="rd-count" data-count>1 / <?= count($photos) ?></span>
          <button type="button" class="rd-all" data-showall><?= icon('photos', 16) ?> Show all <?= count($photos) ?> photos</button>
        <?php endif; ?>
      </div>
      <?php foreach ($photos as $i => $p): ?>
        <a href="<?= h($p['url']) ?>" data-lightbox="room" data-room-photo hidden><img src="<?= h($p['url']) ?>" alt="<?= h($type['type_name']) ?>, photo <?= $i + 1 ?> of <?= count($photos) ?>"></a>
      <?php endforeach; ?>
      <?php if (count($photos) > 1): ?>
      <div class="rd-thumbs">
        <?php foreach ($photos as $i => $p): ?>
          <button type="button" class="rd-thumb<?= $i === 0 ? ' is-on' : '' ?>" data-thumb="<?= $i ?>" data-src="<?= h($p['url']) ?>" aria-label="Show photo <?= $i + 1 ?>"<?= $i === 0 ? ' aria-current="true"' : '' ?>>
            <img src="<?= h($p['url']) ?>" alt="" loading="lazy">
          </button>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    <?php else: ?>
      <div class="rd-main no-photo" role="img" aria-label="No photo yet"></div>
    <?php endif; ?>
  </section>

  <aside class="rd-aside">
    <section class="panel rd-book" id="book" aria-label="Book <?= h($type['type_name']) ?>">
      <p class="rd-price"><strong><?= h(money($type['base_rate'])) ?></strong> <small>per <?= $noun ?> per night</small></p>
      <p class="muted rd-sleeps">Sleeps up to <?= $cap ?> per <?= $noun ?></p>

      <form method="get" action="checkout.php" class="rd-form" data-stay data-room-form data-cap="<?= $cap ?>" data-live="1" data-self="<?= h(ru('room.php')) ?>">
        <?= rhidden() ?>
        <input type="hidden" name="id" value="<?= $id ?>" data-self-only>
        <input type="hidden" name="type" value="<?= $id ?>">
        <input type="hidden" name="rooms" value="<?= $need ?>" data-rooms>
        <label><span>Check-in</span>
          <input type="date" name="check_in" value="<?= h($in) ?>" min="<?= h(today()) ?>" max="<?= h(add_days(today(), (int)$config['max_advance_days'])) ?>" required>
        </label>
        <label><span>Check-out <em class="nights" data-nights></em></span>
          <input type="date" name="check_out" value="<?= h($out) ?>" min="<?= h(add_days(today(), 1)) ?>" required>
        </label>
        <label class="rd-wide"><span>Guests</span>
          <input type="number" name="adults" value="<?= $guests ?>" min="1" max="20" step="1" required>
        </label>
        <input type="hidden" name="children" value="0">

        <?php if ($problems): ?>
          <div class="notice error rd-wide" role="alert"><?= h($problems[0]) ?></div>
        <?php elseif ($ok): ?>
          <div class="rp-result rd-wide" role="status">
            <p class="rp-result-line"><strong><?= h($free <= 3 ? 'Only ' . plural($free, $noun) . ' left' : 'Available') ?></strong> for <?= h(fdate($in)) ?> to <?= h(fdate($out)) ?>.</p>
            <p class="muted"><?= h(plural($need, $noun)) ?> for <?= h(plural($n, 'night')) ?> · <?= h(plural($guests, 'guest')) ?></p>
            <p class="rp-total-line">Total <strong class="rp-total"><?= h(money((float)$type['base_rate'] * $n * $need)) ?></strong></p>
          </div>
        <?php else:
          $vacType = ($need <= (int)$config['max_rooms_per_booking'])
            ? next_vacant_dates($pdo, 'room_type', (int)$type['room_type_id'], $in, $n, max(1, $need))
            : null;
        ?>
          <div class="notice error rd-wide" role="alert">
            <?php if ($need > (int)$config['max_rooms_per_booking']): ?>
              Your group of <?= $guests ?> would need <?= h(plural($need, $noun)) ?>, more than the <?= (int)$config['max_rooms_per_booking'] ?> we take in one online booking. Try booking the whole place, or contact us.
            <?php elseif ($free === 0): ?>
              Sorry, the <?= h($type['type_name']) ?> is fully booked for those dates. Try other dates, or look at another stay below.
            <?php else: ?>
              Your group of <?= $guests ?> needs <?= h(plural($need, $noun)) ?>, but only <?= h(plural($free, $noun)) ?> <?= $free === 1 ? 'is' : 'are' ?> free for those dates. Try other dates, or look at another stay below.
            <?php endif; ?>
            <?php if ($vacType):
              $vacTypeUrl = ru('room.php?id=' . (int)$type['room_type_id'] . '&check_in=' . urlencode($vacType['in']) . '&check_out=' . urlencode($vacType['out']) . '&adults=' . $adults . '&children=' . $children);
            ?>
              <div style="margin-top:6px">
                Next vacant: <a href="<?= h($vacTypeUrl) ?>" style="font-weight:700;text-decoration:underline"><?= h(fdate($vacType['in'])) ?> – <?= h(fdate($vacType['out'])) ?></a> (<?= h(plural($n, 'night')) ?>)
              </div>
            <?php endif; ?>
          </div>
        <?php endif; ?>

        <div class="rd-actions rd-wide">
          <button class="btn primary" type="submit"<?= $ok ? '' : ' disabled' ?>>Book now</button>
          <?= str_replace('<button class="btn"', '<button class="btn"' . ($ok ? '' : ' disabled'), trip_add_button()) ?>
        </div>
      </form>

      <?php
        $rPayOn = !empty($config['online_payment_enabled']);
        $rDpPct = $rPayOn ? (int)($config['downpayment_percent'] ?? 50) : 0;
      ?>
      <p class="muted rd-fine"><?= $rDpPct >= 100
        ? '100% GCash/Maya payment required.'
        : ($rDpPct > 0
            ? $rDpPct . '% GCash/Maya downpayment to confirm · balance at resort.'
            : 'Pay at the resort' . ($rPayOn ? ' or via GCash/Maya.' : '.')) ?></p>
    </section>
  </aside>

  <section class="rd-details">
    <h2>About this <?= $noun ?></h2>
    <?php foreach ($paras as $para): ?><p><?= h($para) ?></p><?php endforeach; ?>
    <dl class="facts rd-facts">
      <dt>Sleeps</dt><dd>Up to <?= $cap ?> guests per <?= $noun ?></dd>
      <dt>Rate</dt><dd><?= h(money($type['base_rate'])) ?> per night</dd>
      <dt>Check-in</dt><dd>From <?= h($config['checkin_time']) ?></dd>
      <dt>Check-out</dt><dd>By <?= h($config['checkout_time']) ?></dd>
    </dl>

    <?= item_reviews_section($itemRev, ru('reviews.php')) ?>

    <div class="rp-others">
      <span class="muted">Other stays</span>
      <?php foreach ($others as $o): ?>
        <a href="<?= h(ru('room.php?id=' . (int)$o['room_type_id'])) ?>"><?= h($o['type_name']) ?> <small><?= h(money($o['base_rate'])) ?></small></a>
      <?php endforeach; ?>
    </div>
  </section>
</div>
<?php site_end();
