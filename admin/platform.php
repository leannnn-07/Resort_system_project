<?php
require_once __DIR__ . '/../includes/layout.php';

$staffMember = require_login($pdo, true);   // super admin only
$isl         = super_island_scope($staffMember);

$today  = today();
$since30 = add_days($today, -29);

$islWhere = $isl !== null ? ' AND r.island_group = :isl' : '';
$stmt = $pdo->prepare(
    "SELECT r.resort_id, r.name, r.slug, r.location, r.hero_image, r.is_active, r.island_group,
            (SELECT COUNT(*) FROM room x WHERE x.resort_id = r.resort_id AND x.archived_at IS NULL) AS rooms,
            (SELECT COUNT(*) FROM price_item pi WHERE pi.resort_id = r.resort_id AND pi.category = 'Cottage (day use)' AND pi.archived_at IS NULL) AS cottage_types,
            (SELECT COALESCE(SUM(COALESCE(pi.quantity_available, 5)), 0) FROM price_item pi WHERE pi.resort_id = r.resort_id AND pi.category = 'Cottage (day use)' AND pi.archived_at IS NULL) AS cottage_units,
            (SELECT ROUND(AVG(w.rating), 1) FROM review w WHERE w.resort_id = r.resort_id AND w.status = 'Published') AS rating,
            (SELECT COUNT(*) FROM review w WHERE w.resort_id = r.resort_id AND w.status = 'Published') AS reviews,
            (SELECT COUNT(*) FROM reservation v WHERE v.resort_id = r.resort_id AND v.status IN ('Pending','Confirmed','Checked-in')) AS active_bookings,
            (SELECT COUNT(*) FROM reservation v WHERE v.resort_id = r.resort_id) AS total_bookings,
            (SELECT COUNT(*) FROM reservation v WHERE v.resort_id = r.resort_id AND v.status = 'Cancelled') AS cancelled_bookings,
            (SELECT COUNT(*) FROM reservation v WHERE v.resort_id = r.resort_id AND v.status = 'Checked-out' AND v.check_out_date >= :d30) AS completed_30d,
            (SELECT GROUP_CONCAT(s.full_name ORDER BY s.full_name SEPARATOR ', ') FROM staff s WHERE s.resort_id = r.resort_id AND s.access = 'Admin' AND s.archived_at IS NULL) AS admins
       FROM resort r WHERE r.archived_at IS NULL$islWhere ORDER BY r.sort_order, r.name"
);
$pParams = ['d30' => $since30];
if ($isl !== null) {
    $pParams['isl'] = $isl;
}
$stmt->execute($pParams);
$rows = $stmt->fetchAll();

$tot = ['resorts' => count($rows), 'open' => 0, 'rooms' => 0, 'cottages' => 0, 'active' => 0, 'completed_30d' => 0];
foreach ($rows as $r) {
    if (!empty($r['is_active'])) {
        $tot['open']++;
    }
    $tot['rooms']         += (int)$r['rooms'];
    $tot['cottages']      += (int)$r['cottage_units'];
    $tot['active']        += (int)$r['active_bookings'];
    $tot['completed_30d'] += (int)$r['completed_30d'];
}

$guestUsers = (int)$pdo->query('SELECT COUNT(*) FROM guest WHERE archived_at IS NULL')->fetchColumn();
if ($isl !== null) {
    $prSt = $pdo->prepare("SELECT ROUND(AVG(w.rating), 1) AS avg_r, COUNT(*) AS cnt FROM review w JOIN resort r ON r.resort_id = w.resort_id WHERE w.status = 'Published' AND r.island_group = ?");
    $prSt->execute([$isl]);
    $platRatingRow = $prSt->fetch();
} else {
    $platRatingRow = $pdo->query("SELECT ROUND(AVG(rating), 1) AS avg_r, COUNT(*) AS cnt FROM review WHERE status = 'Published'")->fetch();
}
$platAvgRating = $platRatingRow['avg_r'] ?? null;
$platRevCount  = (int)($platRatingRow['cnt'] ?? 0);

admin_start('Platform overview', 'platform');
admin_head(
    $isl ? "Platform overview · $isl" : 'Platform overview',
    $isl ? "Marketplace supply, booking activity, and resort quality across $isl resorts." : 'Marketplace supply, booking activity, and resort quality across all listed resorts.',
    '<div class="act-group"><a class="btn" href="applications.php">Applications</a><a class="btn primary" href="resort_new.php">Add a resort</a></div>'
);
?>
<section class="metric-strip is-grid" aria-label="Platform totals">
  <a class="metric" href="resorts.php"><b><?= $tot['open'] ?> / <?= $tot['resorts'] ?></b><span>Listed resorts</span></a>
  <button type="button" class="metric" data-form-open="platform-rooms-modal"><b><?= (int)$tot['rooms'] ?></b><span>Rooms (<?= (int)$tot['cottages'] ?> cottages)</span></button>
  <div class="metric"><b><?= (int)$tot['active'] ?></b><span>Active bookings</span></div>
  <div class="metric"><b><?= (int)$tot['completed_30d'] ?></b><span>Completed stays (30d)</span></div>
  <a class="metric" href="users.php"><b><?= $guestUsers ?></b><span>Registered guests</span></a>
  <div class="metric"><b><?= $platAvgRating !== null ? h(number_format((float)$platAvgRating, 1)) . ' ★' : '–' ?></b><span>Platform rating (<?= $platRevCount ?>)</span></div>
</section>

<section class="panel flush" data-dt-scope>
  <?php if (!$rows): ?>
    <p class="empty">No resorts yet. <a href="resort_new.php">Add the first resort</a>.</p>
  <?php else: ?>
  <div class="dt-toolbar" data-dt-toolbar>
    <input type="search" data-dt-q placeholder="Filter resorts, admins, or locations…" aria-label="Filter resorts table" maxlength="80" autocomplete="off">
    <select data-dt-col="6" aria-label="Filter by resort status">
      <option value="">All statuses</option>
      <option value="Open">Open</option>
      <option value="Hidden">Hidden</option>
    </select>
    <span class="dt-count muted" data-dt-count></span>
    <button type="button" class="btn sm" data-dt-reset hidden>Reset</button>
  </div>
  <div class="table-scroll">
    <table>
      <thead>
        <tr>
          <th>Resort</th>
          <th>Resort admin</th>
          <th class="num">Inventory</th>
          <th class="num" title="Average of public guest reviews">Rating</th>
          <th class="num" title="Pending, confirmed and checked-in">Active bookings</th>
          <th class="num" title="Share of bookings cancelled">Cancellation %</th>
          <th>Status</th>
          <th class="right">Actions</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($rows as $r):
          $rid = (int)$r['resort_id'];
          $totB = (int)$r['total_bookings'];
          $canB = (int)$r['cancelled_bookings'];
          $canPct = $totB > 0 ? round(($canB / $totB) * 100, 1) : 0.0;
      ?>
        <tr>
          <td class="col-primary">
            <div class="res-cell">
              <?= admin_thumb_html($r['hero_image'] ?? null, (string)$r['name']) ?>
              <div class="res-cell-body">
                <strong><a href="index.php?resort=<?= $rid ?>&amp;support=1"><?= h($r['name']) ?></a></strong>
                <small class="muted-line" title="<?= h((string)$r['location']) ?>"><?= h(address_short((string)$r['location']) ?: (string)$r['location']) ?></small>
              </div>
            </div>
          </td>
          <td class="wrap"><?= $r['admins'] ? h($r['admins']) : '<span class="muted">None yet</span>' ?></td>
          <td class="num"><?= (int)$r['rooms'] ?> <small class="muted">rooms</small> · <?= (int)$r['cottage_units'] ?> <small class="muted">cot.</small></td>
          <td class="num"><?= $r['rating'] !== null ? '<strong>' . h($r['rating']) . '</strong> <small class="muted">(' . (int)$r['reviews'] . ')</small>' : '<span class="muted">–</span>' ?></td>
          <td class="num"><strong><?= (int)$r['active_bookings'] ?></strong></td>
          <td class="num"><span class="badge <?= $canPct >= 25 ? 'no' : ($canPct > 0 ? 'pending' : 'open') ?>"><?= h($canPct) ?>%</span></td>
          <td class="nowrap"><?= badge($r['is_active'] ? 'Open' : 'Hidden') ?></td>
          <td class="row-actions">
            <div class="act-group">
              <a class="btn sm" href="index.php?resort=<?= $rid ?>&amp;support=1">Manage</a>
              <a class="btn sm" href="../landing.php?r=<?= h(rawurlencode((string)$r['slug'])) ?>" target="_blank" rel="noopener">View site</a>
            </div>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</section>

<!-- Modal: Rooms & Cottages across resorts -->
<div class="modal" id="platform-rooms-modal" data-form-modal role="dialog" aria-modal="true" aria-labelledby="prm-t">
  <div class="modal-card form-card wide-card">
    <div class="modal-head">
      <h2 id="prm-t">Rooms &amp; cottages by resort (<?= (int)$tot['rooms'] ?> rooms · <?= (int)$tot['cottages'] ?> cottages)</h2>
      <button type="button" class="modal-x" data-modal-close aria-label="Close">&times;</button>
    </div>
    <div class="table-scroll">
      <table>
        <thead><tr><th>Resort</th><th class="num">Rooms</th><th class="num">Cottages</th><th class="right">Actions</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): $rid = (int)$r['resort_id']; ?>
          <tr>
            <td><strong><?= h($r['name']) ?></strong><small class="muted-line" title="<?= h((string)$r['location']) ?>"><?= h(address_short((string)$r['location']) ?: (string)$r['location']) ?></small></td>
            <td class="num"><?= (int)$r['rooms'] ?></td>
            <td class="num"><?= (int)$r['cottage_units'] ?> <small class="muted">(<?= (int)$r['cottage_types'] ?> types)</small></td>
            <td class="row-actions">
              <div class="act-group">
                <a class="btn sm" href="rooms.php?resort=<?= $rid ?>&amp;support=1">Rooms</a>
                <a class="btn sm" href="pricelist.php?resort=<?= $rid ?>&amp;support=1">Cottages</a>
              </div>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <div class="modal-actions" style="margin-top:16px"><button class="btn" type="button" data-modal-close>Close</button></div>
  </div>
</div>

<?php admin_end();
