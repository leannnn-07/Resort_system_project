<?php
require_once __DIR__ . '/../includes/layout.php';

$staffMember = require_login($pdo, true);   // super admin only
$rid = (int)($_GET['id'] ?? 0);
if ($rid <= 0) {
    flash('Resort not found.', 'error');
    redirect('platform.php');
}

$st = $pdo->prepare(
    "SELECT r.*,
            (SELECT COUNT(*) FROM room x WHERE x.resort_id = r.resort_id AND x.archived_at IS NULL) AS rooms_cnt,
            (SELECT COUNT(*) FROM room_type rt WHERE rt.resort_id = r.resort_id AND rt.archived_at IS NULL) AS room_types_cnt,
            (SELECT COUNT(*) FROM building b WHERE b.resort_id = r.resort_id AND b.archived_at IS NULL) AS buildings_cnt,
            (SELECT COUNT(*) FROM pool p WHERE p.resort_id = r.resort_id AND p.archived_at IS NULL) AS pools_cnt,
            (SELECT COUNT(*) FROM price_item pi WHERE pi.resort_id = r.resort_id AND pi.category = 'Cottage (day use)' AND pi.archived_at IS NULL) AS cottage_types_cnt,
            (SELECT COALESCE(SUM(COALESCE(pi.quantity_available, 5)), 0) FROM price_item pi WHERE pi.resort_id = r.resort_id AND pi.category = 'Cottage (day use)' AND pi.archived_at IS NULL) AS cottage_units_cnt,
            (SELECT ROUND(AVG(w.rating), 1) FROM review w WHERE w.resort_id = r.resort_id AND w.status = 'Published') AS rating,
            (SELECT COUNT(*) FROM review w WHERE w.resort_id = r.resort_id AND w.status = 'Published') AS reviews_cnt,
            (SELECT COUNT(*) FROM reservation v WHERE v.resort_id = r.resort_id AND v.status IN ('Pending','Confirmed','Checked-in')) AS active_bookings,
            (SELECT COUNT(*) FROM reservation v WHERE v.resort_id = r.resort_id) AS total_bookings,
            (SELECT COUNT(*) FROM reservation v WHERE v.resort_id = r.resort_id AND v.status = 'Cancelled') AS cancelled_bookings
       FROM resort r
      WHERE r.resort_id = ? AND r.archived_at IS NULL
      LIMIT 1"
);
$st->execute([$rid]);
$r = $st->fetch();
if (!$r) {
    flash('Resort not found or archived.', 'error');
    redirect('platform.php');
}

$adminsSt = $pdo->prepare(
    "SELECT staff_id, full_name, username, email, phone, is_active, created_at
       FROM staff
      WHERE resort_id = ? AND access = 'Admin' AND archived_at IS NULL
      ORDER BY full_name"
);
$adminsSt->execute([$rid]);
$admins = $adminsSt->fetchAll();

$totB   = (int)$r['total_bookings'];
$canB   = (int)$r['cancelled_bookings'];
$canPct = $totB > 0 ? round(($canB / $totB) * 100, 1) : 0.0;

admin_start($r['name'] . ' — Resort details', 'platform');
admin_head(
    $r['name'],
    'Read-only resort profile & supply overview (operations are managed by the resort’s own admin).',
    '<div class="act-group">'
    . '<a class="btn" href="platform.php">&larr; Platform overview</a>'
    . '<a class="btn primary" href="../landing.php?r=' . h(rawurlencode((string)$r['slug'])) . '" target="_blank" rel="noopener">View site</a>'
    . '</div>'
);
?>
<section class="metric-strip is-grid" aria-label="Resort summary">
  <div class="metric"><b><?= (int)$r['rooms_cnt'] ?></b><span>Rooms (<?= (int)$r['room_types_cnt'] ?> types)</span></div>
  <div class="metric"><b><?= (int)$r['cottage_units_cnt'] ?></b><span>Cottages (<?= (int)$r['cottage_types_cnt'] ?> types)</span></div>
  <div class="metric"><b><?= (int)$r['active_bookings'] ?></b><span>Active bookings</span></div>
  <div class="metric"><b><?= $r['rating'] !== null ? h(number_format((float)$r['rating'], 1)) . ' ★' : '–' ?></b><span>Rating (<?= (int)$r['reviews_cnt'] ?> reviews)</span></div>
  <div class="metric"><b><?= h($canPct) ?>%</b><span>Cancellation rate</span></div>
</section>

<div class="grid-form two-col" style="margin-top:16px;align-items:start">
  <section class="panel">
    <h2 style="margin:0 0 12px;font-size:16px">Resort details</h2>
    <dl class="facts">
      <dt>Status</dt>
      <dd><?= badge($r['is_active'] ? 'Open' : 'Hidden') ?></dd>
      <dt>Address</dt>
      <dd><?= h(address_short((string)$r['location']) ?: (string)($r['location'] ?? '—')) ?></dd>
      <dt>Tagline</dt>
      <dd><?= !empty($r['tagline']) ? h((string)$r['tagline']) : '<span class="muted">—</span>' ?></dd>
      <dt>Public slug</dt>
      <dd><code class="ref-code"><?= h((string)$r['slug']) ?></code></dd>
      <dt>Contact email</dt>
      <dd><?= !empty($r['contact_email']) ? h((string)$r['contact_email']) : '<span class="muted">—</span>' ?></dd>
      <dt>Contact phone</dt>
      <dd><?= !empty($r['contact_phone']) ? h((string)$r['contact_phone']) : '<span class="muted">—</span>' ?></dd>
      <dt>Facilities</dt>
      <dd><?= h(plural((int)$r['buildings_cnt'], 'building')) ?> · <?= h(plural((int)$r['pools_cnt'], 'pool')) ?></dd>
      <dt>Total bookings</dt>
      <dd><?= $totB ?> <small class="muted">(<?= $canB ?> cancelled)</small></dd>
    </dl>
  </section>

  <section class="panel">
    <h2 style="margin:0 0 12px;font-size:16px">Resort administrators (<?= count($admins) ?>)</h2>
    <?php if (!$admins): ?>
      <p class="empty" style="margin:0">No resort admin accounts assigned yet.</p>
    <?php else: ?>
      <div class="table-scroll">
        <table>
          <thead>
            <tr>
              <th>Name</th>
              <th>Username</th>
              <th>Contact</th>
              <th>Status</th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($admins as $a): ?>
            <tr>
              <td><strong><?= h($a['full_name']) ?></strong></td>
              <td><code class="ref-code"><?= h($a['username']) ?></code></td>
              <td>
                <?= !empty($a['email']) ? h((string)$a['email']) : '<span class="muted">—</span>' ?>
                <?php if (!empty($a['phone'])): ?><br><small class="muted"><?= h((string)$a['phone']) ?></small><?php endif; ?>
              </td>
              <td class="nowrap"><span class="badge <?= (int)$a['is_active'] ? 'yes' : 'no' ?>"><?= (int)$a['is_active'] ? 'Active' : 'Disabled' ?></span></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>
</div>
<?php admin_end();
