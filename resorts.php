<?php
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/reviews.php';
require_once __DIR__ . '/includes/booking.php';
expire_unpaid_bookings($pdo);
$allStats = review_stats_all($pdo);
$closedTodayIds = [];
try {
    $ctRows = $pdo->prepare('SELECT DISTINCT resort_id FROM resort_closure WHERE start_date <= ? AND end_date >= ?');
    $ctRows->execute([today(), today()]);
    $closedTodayIds = array_flip(array_map('intval', $ctRows->fetchAll(PDO::FETCH_COLUMN)));
} catch (Throwable $e) {}

$resorts = $pdo->query(
    "SELECT r.*,
            (SELECT MIN(p.price) FROM price_item p WHERE p.resort_id = r.resort_id AND p.category = 'Cottage (day use)' AND p.archived_at IS NULL) AS cottage_from,
            (SELECT COUNT(*) FROM price_item p WHERE p.resort_id = r.resort_id AND p.category = 'Cottage (day use)' AND p.archived_at IS NULL) AS cottages,
            (SELECT MIN(t.base_rate) FROM room_type t WHERE t.resort_id = r.resort_id AND t.archived_at IS NULL) AS from_rate,
            (SELECT COUNT(*) FROM room x WHERE x.resort_id = r.resort_id AND x.status <> 'Maintenance' AND x.archived_at IS NULL) AS rooms,
            (SELECT COUNT(*) FROM pool p WHERE p.resort_id = r.resort_id AND p.archived_at IS NULL) AS pools,
            (SELECT COUNT(*) FROM building b WHERE b.resort_id = r.resort_id AND b.archived_at IS NULL) AS buildings
       FROM resort r WHERE r.is_active = 1 AND r.archived_at IS NULL ORDER BY r.sort_order, r.name"
)->fetchAll();

// The search bar lives in the page header (see site_start), on top of every resorts page.
$q         = trim((string)($_GET['q'] ?? ''));
$loc       = trim((string)($_GET['loc'] ?? ''));
$near      = !empty($_GET['near']) || $loc === '__near__';
$guestLoc  = guest_saved_location($pdo);
$destOpts  = destination_options($pdo);
$activeLoc = $near ? ($guestLoc['city'] !== '' ? $guestLoc['city'] : $guestLoc['province']) : $loc;
$isFuzzy   = false;

if ($q !== '') {
    $scored = [];
    $hasDirect = false;
    foreach ($resorts as $r) {
        $sc = resort_search_score($r, $q);
        if ($sc > 0) {
            if ($sc >= 45) {
                $hasDirect = true;
            }
            $r['_score'] = $sc;
            $scored[] = $r;
        }
    }
    if ($hasDirect) {
        $scored = array_values(array_filter($scored, fn($r) => $r['_score'] >= 45));
    } elseif ($scored) {
        $isFuzzy = true;
    }
    usort($scored, fn($a, $b) => ($b['_score'] <=> $a['_score']) ?: ((int)$a['sort_order'] <=> (int)$b['sort_order']));
    $resorts = $scored;
}
if ($activeLoc !== '') {
    $resorts = array_values(array_filter($resorts, fn($r) => resort_matches_location($r, $activeLoc)));
}
$isFiltered = $q !== '' || $activeLoc !== '' || $near;

// Sort: the site's own order (default), best rated first, or by name. Resorts with no reviews always come after rated ones.
$sorts = ['default' => 'Featured', 'rating' => 'Top rated', 'name' => 'Name, A to Z', 'name_desc' => 'Name, Z to A'];
$sort = array_key_exists((string)($_GET['sort'] ?? ''), $sorts) ? (string)$_GET['sort'] : 'default';
if ($sort !== 'default') {
    $avg = fn($r) => $allStats[(int)$r['resort_id']]['avg'] ?? null;
    $cnt = fn($r) => $allStats[(int)$r['resort_id']]['count'] ?? 0;
    usort($resorts, function ($a, $b) use ($sort, $avg, $cnt) {
        if ($sort === 'rating') {
            $x = $avg($a); $y = $avg($b);
            if (($x === null) !== ($y === null)) { return $x === null ? 1 : -1; }
            if ($x !== $y) { return $y <=> $x; }
            if ($cnt($a) !== $cnt($b)) { return $cnt($b) <=> $cnt($a); }
            return strcasecmp($a['name'], $b['name']);
        }
        return $sort === 'name' ? strcasecmp($a['name'], $b['name']) : strcasecmp($b['name'], $a['name']);
    });
}

$in       = add_days(today(), 1);
$out      = add_days(today(), 3);
$adults   = 2;
$children = 0;

site_start('Book a resort in the Philippines', 'all', 'platform');

// Build hero slideshow only on the unfiltered directory view; filtered searches jump straight to clean results.
$heroSlides = [];
if (!$isFiltered):
foreach ($resorts as $r) {
    $hf = (string)($r['hero_image'] ?? '');
    if ($hf !== '' && preg_match('#^[a-z0-9_\-]+(/[a-z0-9_\-.]+)?\.(jpe?g|png|webp)$#i', $hf) && is_file(__DIR__ . '/assets/' . $hf)) {
        $heroSlides[] = [
            'url'      => 'assets/' . $hf . '?v=' . filemtime(__DIR__ . '/assets/' . $hf),
            'name'     => (string)$r['name'],
            'location' => address_short((string)($r['location'] ?? ''), (string)($r['province'] ?? '')),
            'href'     => 'landing.php?r=' . rawurlencode((string)$r['slug']),
        ];
    }
    if (count($heroSlides) >= 5) {
        break;
    }
}
if (count($heroSlides) < 5) {
    try {
        $gStmt = $pdo->query(
            "SELECT rp.resort_id, rp.file_name, rp.caption, r.name, r.slug, r.location
               FROM resort_photo rp
               JOIN resort r ON r.resort_id = rp.resort_id
              WHERE r.is_active = 1
              ORDER BY rp.sort_order, rp.photo_id
              LIMIT 12"
        );
        foreach ($gStmt->fetchAll() as $gp) {
            if (count($heroSlides) >= 5) {
                break;
            }
            $fn = basename((string)$gp['file_name']);
            $rel = 'uploads/gallery/' . (int)$gp['resort_id'] . '/' . $fn;
            if ($fn !== '' && is_file(__DIR__ . '/' . $rel)) {
                $heroSlides[] = [
                    'url'      => $rel . '?v=' . filemtime(__DIR__ . '/' . $rel),
                    'name'     => (string)$gp['name'],
                    'location' => (string)($gp['caption'] ?: address_short((string)($gp['location'] ?? ''), (string)($gp['province'] ?? ''))),
                    'href'     => 'landing.php?r=' . rawurlencode((string)$gp['slug']),
                ];
            }
        }
    } catch (Throwable $e) {
        // Gallery table optional
    }
}
if (!$heroSlides && is_file(__DIR__ . '/assets/landing.jpg')) {
    $heroSlides[] = [
        'url'      => 'assets/landing.jpg?v=' . filemtime(__DIR__ . '/assets/landing.jpg'),
        'name'     => $config['platform'],
        'location' => 'Philippines',
        'href'     => 'resorts.php#resorts',
    ];
}
endif;
?>
<?php if (!$isFiltered): ?>
<section class="hero-slider" data-hero-slider data-interval="5500" aria-label="Featured resorts">
  <div class="hs-slides">
    <?php foreach ($heroSlides as $i => $sl): ?>
      <div class="hs-slide<?= $i === 0 ? ' is-active' : '' ?>"
           style="background-image:url('<?= h($sl['url']) ?>')"
           data-name="<?= h($sl['name']) ?>"
           data-loc="<?= h($sl['location']) ?>"
           data-href="<?= h($sl['href']) ?>"
           aria-hidden="<?= $i === 0 ? 'false' : 'true' ?>"></div>
    <?php endforeach; ?>
  </div>
  <div class="hs-scrim" aria-hidden="true"></div>

  <?php if (count($heroSlides) > 1): ?>
    <button type="button" class="hs-nav hs-prev" data-hs-prev aria-label="Previous photo">
      <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="15 18 9 12 15 6"/></svg>
    </button>
    <button type="button" class="hs-nav hs-next" data-hs-next aria-label="Next photo">
      <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="9 18 15 12 9 6"/></svg>
    </button>
  <?php endif; ?>

  <div class="hs-inner">
    <div class="hs-head">
      <div>
        <h1>Find a resort cottage</h1>
        <p class="hs-sub">Pick a date and group size to see available cottages and rooms across the Philippines.</p>
      </div>
      <?php if ($heroSlides): ?>
        <a class="hs-credit" data-hs-credit href="<?= h($heroSlides[0]['href']) ?>">
          <strong data-hs-name><?= h($heroSlides[0]['name']) ?></strong>
          <span data-hs-loc><?= h($heroSlides[0]['location']) ?></span>
        </a>
      <?php endif; ?>
    </div>

    <?php if (count($heroSlides) > 1): ?>
    <div class="hs-bars" role="tablist" aria-label="Choose slide">
      <?php foreach ($heroSlides as $i => $sl): ?>
        <button type="button" class="hs-bar<?= $i === 0 ? ' is-active' : '' ?>" data-hs-go="<?= $i ?>" role="tab" aria-selected="<?= $i === 0 ? 'true' : 'false' ?>" aria-label="<?= h($sl['name']) ?>">
          <span><i></i></span>
        </button>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
  </div>
</section>

<div class="hs-search-wrap">
  <?php require __DIR__ . '/includes/search_form.php'; ?>
</div>
<?php endif; ?>

<section class="block" id="resorts">
  <div class="block-head" style="margin-bottom:10px">
    <div>
      <h2><?php
        if ($near && $activeLoc !== '') {
            echo 'Resorts in ' . h($activeLoc) . ' (your location)';
        } elseif ($activeLoc !== '') {
            echo 'Resorts in ' . h($destOpts[$activeLoc] ?? $activeLoc);
        } elseif ($q !== '') {
            echo ($isFuzzy ? 'Closest matches for “' : 'Resorts matching “') . h($q) . '”';
        } else {
            echo 'Explore resorts across the Philippines';
        }
      ?></h2>
      <?php if ($isFiltered): ?>
        <p class="muted" style="margin:4px 0 0;font-size:13.5px"><?= h(plural(count($resorts), 'resort')) ?> found<?= $isFuzzy ? ' (showing closest match)' : '' ?></p>
      <?php endif; ?>
    </div>
  </div>
  <form class="list-tools" method="get" action="resorts.php#resorts">
    <?php if ($q !== ''): ?><input type="hidden" name="q" value="<?= h($q) ?>"><?php endif; ?>
    <div class="sort-pick"><span>Destination</span>
      <?= destination_combo_html($destOpts, $near ? '' : $loc, ['auto_submit' => true]) ?>
    </div>
    <?php if ($guestLoc['label'] !== ''): ?>
      <label class="check" style="margin:0 4px">
        <input type="checkbox" name="near" value="1" onchange="this.form.submit()"<?= $near ? ' checked' : '' ?>>
        <span>Only in my location (<?= h($guestLoc['label']) ?>)</span>
      </label>
    <?php endif; ?>
    <label class="sort-pick"><span>Sort by</span>
      <select name="sort" onchange="this.form.submit()" aria-label="Sort resorts">
        <?php foreach ($sorts as $k => $label): ?><option value="<?= h($k) ?>"<?= $k === $sort ? ' selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?>
      </select>
    </label>
    <?php if ($q !== '' || $loc !== '' || $near || $sort !== 'default'): ?><a class="btn sm" href="resorts.php#resorts">Reset</a><?php endif; ?>
    <noscript><button class="btn sm" type="submit">Apply</button></noscript>
  </form>
  <?php if (!$resorts): ?>
    <p class="empty"><?= $near && $activeLoc !== '' ? 'No resorts listed in ' . h($activeLoc) . ' yet. ' : 'No resorts match. ' ?><a href="resorts.php#resorts">Show all Philippine resorts</a></p>
  <?php endif; ?>
  <div class="type-list">
    <?php foreach ($resorts as $r):
        $theme = RESORT_THEMES[$r['theme']] ?? RESORT_THEMES['ocean'];
        $hero  = (preg_match('#^[a-z0-9_\-]+(/[a-z0-9_\-.]+)?\.(jpe?g|png|webp)$#i', (string)$r['hero_image']) && is_file(__DIR__ . '/assets/' . $r['hero_image'])) ? 'assets/' . $r['hero_image'] . '?v=' . filemtime(__DIR__ . '/assets/' . $r['hero_image']) : '';
        $url   = 'landing.php?r=' . rawurlencode($r['slug']);
        $shortLoc = address_short((string)($r['location'] ?? ''), (string)($r['province'] ?? ''));
        ?>
    <article class="type-row has-photo">
      <a class="tr-photo<?= $hero === '' ? ' no-photo' : '' ?>" href="<?= h($url) ?>" style="<?= $hero !== '' ? 'background-image:url(\'' . h($hero) . '\')' : 'background-image:' . h($theme[1]) ?>" aria-label="Open <?= h($r['name']) ?>"></a>
      <div>
        <p class="muted" style="margin:0 0 2px;font-size:13px">
          <?= $shortLoc !== '' ? '<strong>' . h($shortLoc) . '</strong> · ' : '' ?><?= rating_line($allStats[(int)$r['resort_id']] ?? [], ru('reviews.php', $r['slug'])) ?><?= isset($closedTodayIds[(int)$r['resort_id']]) ? ' · <span class="badge closed-today">Closed today</span>' : '' ?>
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
<?php site_end();
