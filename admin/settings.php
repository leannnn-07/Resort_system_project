<?php
require __DIR__ . '/../includes/resort_admin.php';
require_once __DIR__ . '/../includes/payments.php';
require_once __DIR__ . '/../includes/gallery.php';

$staffMember = require_login($pdo, false, 'admin');
$self = 'settings.php';
$RID = resort_id();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? 'save_resort');
    try {
        if ($action === 'add_closure') {
            $start  = trim((string)($_POST['start_date'] ?? ''));
            $end    = trim((string)($_POST['end_date'] ?? ''));
            $reason = trim((string)($_POST['reason'] ?? ''));
            if (!valid_date($start)) {
                throw new RuntimeException('Pick a valid start date.');
            }
            if ($end === '') {
                $end = $start;
            } elseif (!valid_date($end) || $end < $start) {
                throw new RuntimeException('End date must be on or after the start date.');
            }
            if (mb_strlen($reason) > 160) {
                throw new RuntimeException('Keep the reason under 160 characters.');
            }
            $pdo->prepare('INSERT INTO resort_closure (resort_id, start_date, end_date, reason) VALUES (?, ?, ?, ?)')
                ->execute([$RID, $start, $end, $reason !== '' ? $reason : null]);
            flash('Closed date' . ($start === $end ? '' : 's') . ' saved. Guests will see the closure notice and cannot book those dates.');
        } elseif ($action === 'delete_closure') {
            $cid = (int)($_POST['closure_id'] ?? 0);
            $st = $pdo->prepare('DELETE FROM resort_closure WHERE closure_id = ? AND resort_id = ?');
            $st->execute([$cid, $RID]);
            flash($st->rowCount() ? 'Closure removed. Those dates are open for bookings again.' : 'Closure not found.');
        } elseif ($action === 'cover') {
            $cover = resort_save_cover($resort['slug']);
            if ($cover === null) {
                throw new RuntimeException('Choose a photo first.');
            }
            $pdo->prepare('UPDATE resort SET hero_image = ? WHERE resort_id = ?')->execute([$cover, $RID]);
            flash('Background photo saved.');
        } elseif ($action === 'cover_remove') {
            $old = (string)($resort['hero_image'] ?? '');
            $pdo->prepare('UPDATE resort SET hero_image = NULL WHERE resort_id = ?')->execute([$RID]);
            if (preg_match('#^resorts/[a-z0-9_\-]+\.(jpe?g|png|webp)$#i', $old) && is_file(__DIR__ . '/../assets/' . $old)) {
                @unlink(__DIR__ . '/../assets/' . $old);
            }
            flash('Background photo removed. Guests now see the colour backdrop.');
        } elseif ($action === 'gallery_upload') {
            if (!gallery_available($pdo)) {
                throw new RuntimeException('Resort photos are not set up yet.');
            }
            $have  = count(gallery_photos($pdo, $RID));
            $items = gallery_check_uploads($_FILES, $have);
            gallery_store($pdo, $RID, $items);
            flash(plural(count($items), 'photo') . ' added to resort gallery.');
        } elseif ($action === 'gallery_caption') {
            gallery_set_caption($pdo, $RID, (int)($_POST['photo_id'] ?? 0), (string)($_POST['caption'] ?? ''));
            flash('Photo caption saved.');
        } elseif ($action === 'gallery_move') {
            gallery_move($pdo, $RID, (int)($_POST['photo_id'] ?? 0), ($_POST['dir'] ?? '') === 'up' ? 'up' : 'down');
        } elseif ($action === 'gallery_remove') {
            flash(gallery_remove($pdo, $RID, (int)($_POST['photo_id'] ?? 0)) ? 'Gallery photo removed.' : 'That photo no longer exists.');
        } elseif ($action === 'toggle_resort_active') {
            $nextActive = !empty($resort['is_active']) ? 0 : 1;
            $pdo->prepare('UPDATE resort SET is_active = ? WHERE resort_id = ?')->execute([$nextActive, $RID]);
            if (function_exists('log_activity')) {
                log_activity($pdo, $staffMember, $nextActive ? 'resort.activate' : 'resort.deactivate', 'resort', $RID, ($nextActive ? 'Activated ' : 'Deactivated ') . (string)$resort['name'], $RID);
            }
            flash(
                $nextActive
                    ? 'Resort activated. Guests can now view and book it on the website.'
                    : 'Resort deactivated. It is now hidden from guests and public listings; existing bookings and admin access remain intact.'
            );
        } else {
            $d = resort_read_post($_POST);
            $d = array_merge($d, resort_qr_uploads((string)$resort['slug'], $_POST, $resort));
            $cover = resort_save_cover($resort['slug']);
            if ($cover !== null) {
                $d['hero_image'] = $cover;
            }
            $d['resort_id'] = $RID;
            $set = implode(', ', array_map(fn($k) => "$k = :$k", array_filter(array_keys($d), fn($k) => $k !== 'resort_id')));
            $pdo->prepare("UPDATE resort SET $set WHERE resort_id = :resort_id")->execute($d);
            flash('Resort settings saved.');
        }
    } catch (RuntimeException $e) {
        flash($e->getMessage(), 'error');
    }
    redirect($self);
}

$closures = $pdo->prepare('SELECT closure_id, start_date, end_date, reason FROM resort_closure WHERE resort_id = ? AND end_date >= ? ORDER BY start_date, closure_id');
$closures->execute([$RID, today()]);
$closures = $closures->fetchAll();
$galleryPhotos = gallery_available($pdo) ? gallery_photos($pdo, $RID) : [];
$coverRel      = (string)($resort['hero_image'] ?? '');
$hasCover      = $coverRel !== '' && is_file(__DIR__ . '/../assets/' . $coverRel);

admin_start('Resort settings', 'settings');
?>
<?php admin_head('Resort settings', (string)$resort['name'], '<a class="btn" href="../' . h(ru('landing.php')) . '" target="_blank" rel="noopener">View public page</a>'); ?>
<section class="panel">
  <div class="panel-head"><h2>Resort details</h2></div>
  <p class="panel-note">Public address: <code><?= h('landing.php?r=' . $resort['slug']) ?></code></p>
  <form method="post" enctype="multipart/form-data" class="grid-form">
    <?= csrf_field() ?>
    <?php resort_form_fields($resort); ?>
    <div class="actions wide"><button class="btn primary" type="submit" data-confirm="Save these resort settings?" data-confirm-title="Save settings" data-confirm-ok="Yes, save">Save settings</button></div>
  </form>
</section>

<section class="panel" style="margin-top:1.5rem" id="resort-gallery">
  <div class="panel-head" style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap">
    <h2 style="margin:0">Resort photos &amp; gallery</h2>
    <div class="act-group">
      <a class="btn sm" href="../<?= h(ru('photos.php')) ?>" target="_blank" rel="noopener">View public gallery</a>
    </div>
  </div>

  <!-- 1. Background / Cover Photo -->
  <div style="margin-top:12px;padding:14px 16px;border:1px solid var(--mg-line,#cbd5e1);border-radius:6px;background:var(--mg-paper,#f8fafc)">
    <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:10px">
      <div>
        <h3 style="margin:0;font-size:15px">Background photo</h3>
        <small class="muted">The main hero backdrop behind your resort’s landing page (separate from gallery photos).</small>
      </div>
      <div class="act-group">
        <button type="button" class="btn sm" data-form-open="settings-cover-modal"><?= $hasCover ? 'Change background photo' : 'Add background photo' ?></button>
        <?php if ($hasCover): ?>
          <form method="post" style="margin:0">
            <?= csrf_field() ?><input type="hidden" name="action" value="cover_remove">
            <button class="btn sm danger" type="submit" data-confirm="Remove the background photo?" data-confirm-title="Remove background photo" data-confirm-ok="Yes, remove" data-confirm-tone="danger">Remove</button>
          </form>
        <?php endif; ?>
      </div>
    </div>
    <?php if ($hasCover): ?>
      <img src="../assets/<?= h($coverRel) ?>?v=<?= (int)filemtime(__DIR__ . '/../assets/' . $coverRel) ?>" alt="Current background photo" style="width:100%;max-width:360px;height:140px;object-fit:cover;border-radius:4px;border:1px solid var(--mg-line-strong,#cbd5e1);display:block">
    <?php else: ?>
      <p class="muted" style="margin:0">No background photo set yet. Guests see your resort’s colour theme backdrop.</p>
    <?php endif; ?>
  </div>

  <hr style="margin:20px 0;border:0;border-top:1px solid var(--mg-line-strong,#cbd5e1)">

  <!-- 2. Resort Gallery Photos -->
  <div>
    <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:8px">
      <div>
        <h3 style="margin:0;font-size:15px">Gallery photos (<?= count($galleryPhotos) ?>)</h3>
        <small class="muted">Shown in the 3-photo strip and <strong>See all photos</strong> on your public resort page.</small>
      </div>
      <button type="button" class="btn sm primary" data-form-open="settings-gallery-upload-modal">Upload gallery photos</button>
    </div>
    <?php if (!$galleryPhotos): ?>
      <p class="empty" style="margin:8px 0 0">No gallery photos yet. <button type="button" class="link-btn" data-form-open="settings-gallery-upload-modal">Upload photos</button>.</p>
    <?php else: ?>
      <div class="gal-admin">
        <?php foreach ($galleryPhotos as $i => $gp): ?>
          <figure class="gal-card">
            <a href="<?= h(gallery_url($gp, false, '../')) ?>" target="_blank" rel="noopener"><img src="<?= h(gallery_url($gp, true, '../')) ?>" alt="<?= h((string)($gp['caption'] ?: 'Photo ' . ($i + 1))) ?>" loading="lazy"></a>
            <form method="post" class="gal-caption">
              <?= csrf_field() ?><input type="hidden" name="action" value="gallery_caption"><input type="hidden" name="photo_id" value="<?= (int)$gp['photo_id'] ?>">
              <input name="caption" value="<?= h((string)$gp['caption']) ?>" maxlength="120" placeholder="Caption (optional)" aria-label="Caption for photo <?= $i + 1 ?>">
              <button class="btn sm" type="submit">Save</button>
            </form>
            <div class="gal-tools">
              <span class="muted"><?= $i + 1 ?> of <?= count($galleryPhotos) ?></span>
              <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="gallery_move"><input type="hidden" name="photo_id" value="<?= (int)$gp['photo_id'] ?>"><input type="hidden" name="dir" value="up">
                <button class="btn sm" type="submit" aria-label="Move earlier" title="Move earlier"<?= $i === 0 ? ' disabled' : '' ?>>&larr;</button></form>
              <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="gallery_move"><input type="hidden" name="photo_id" value="<?= (int)$gp['photo_id'] ?>"><input type="hidden" name="dir" value="down">
                <button class="btn sm" type="submit" aria-label="Move later" title="Move later"<?= $i === count($galleryPhotos) - 1 ? ' disabled' : '' ?>>&rarr;</button></form>
              <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="gallery_remove"><input type="hidden" name="photo_id" value="<?= (int)$gp['photo_id'] ?>">
                <button class="btn sm danger" type="submit" data-confirm="Remove this gallery photo?" data-confirm-title="Remove photo" data-confirm-ok="Yes, remove it" data-confirm-tone="danger">Remove</button></form>
            </div>
          </figure>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</section>

<div class="modal" id="settings-cover-modal" data-form-modal role="dialog" aria-modal="true" aria-labelledby="scm-title">
  <div class="modal-card form-card narrow-card">
    <div class="modal-head"><h2 id="scm-title"><?= $hasCover ? 'Change background photo' : 'Add background photo' ?></h2><button type="button" class="modal-x" data-modal-close aria-label="Close">&times;</button></div>
    <form method="post" enctype="multipart/form-data" class="stack">
      <?= csrf_field() ?><input type="hidden" name="action" value="cover">
      <label><span><?= $hasCover ? 'Replace with' : 'Choose a photo' ?> (JPG, PNG or WebP, under 8 MB)</span><input type="file" name="hero" accept="image/jpeg,image/png,image/webp" required></label>
      <div class="modal-actions"><button class="btn" type="button" data-modal-close>Cancel</button><button class="btn primary" type="submit">Save background photo</button></div>
    </form>
  </div>
</div>

<div class="modal" id="settings-gallery-upload-modal" data-form-modal role="dialog" aria-modal="true" aria-labelledby="sgu-title">
  <div class="modal-card form-card narrow-card">
    <div class="modal-head"><h2 id="sgu-title">Upload gallery photos</h2><button type="button" class="modal-x" data-modal-close aria-label="Close">&times;</button></div>
    <form method="post" enctype="multipart/form-data" class="stack">
      <?= csrf_field() ?><input type="hidden" name="action" value="gallery_upload">
      <label><span>Photos</span><input type="file" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple required></label>
      <div class="modal-actions"><button class="btn" type="button" data-modal-close>Cancel</button><button class="btn primary" type="submit">Upload</button></div>
    </form>
  </div>
</div>

<section class="panel" style="margin-top:1.5rem" id="closures">
  <div class="panel-head"><h2>Closed dates (Non-operating days)</h2></div>
  <p class="panel-note">Mark specific dates or date ranges when the resort is closed (for maintenance, private events, or holidays). The resort stays visible on the website with a closure notice and blocks online bookings for those dates.</p>

  <form method="post" class="grid-form">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="add_closure">
    <label><span>Closed from</span><input type="date" name="start_date" min="<?= h(today()) ?>" value="<?= h(today()) ?>" required></label>
    <label><span>Closed until <small class="muted">(optional, same day if blank)</small></span><input type="date" name="end_date" min="<?= h(today()) ?>"></label>
    <label class="wide"><span>Reason <small class="muted">(optional, shown to guests)</small></span><input name="reason" maxlength="160" placeholder="e.g. Scheduled maintenance, Private event, Typhoon advisory"></label>
    <div class="actions wide"><button class="btn primary" type="submit">Add closed date</button></div>
  </form>

  <?php if ($closures): ?>
  <div class="table-scroll" style="margin-top:16px">
    <table>
      <thead>
        <tr>
          <th>Date(s)</th>
          <th>Reason</th>
          <th class="right">Action</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($closures as $cl):
          $dLabel = ($cl['start_date'] === $cl['end_date']) ? fdate($cl['start_date']) : (fdate($cl['start_date']) . ' to ' . fdate($cl['end_date']));
      ?>
        <tr>
          <td><strong><?= h($dLabel) ?></strong><?= ($cl['start_date'] <= today() && $cl['end_date'] >= today()) ? ' <span class="badge pending">Closed today</span>' : '' ?></td>
          <td><?= !empty($cl['reason']) ? h($cl['reason']) : '<span class="muted">No reason stated</span>' ?></td>
          <td class="row-actions">
            <form method="post" style="margin:0">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="delete_closure">
              <input type="hidden" name="closure_id" value="<?= (int)$cl['closure_id'] ?>">
              <button class="btn sm danger" type="submit">Reopen / Remove</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php else: ?>
    <p class="muted" style="margin:12px 0 0">No upcoming closed dates scheduled.</p>
  <?php endif; ?>
</section>

<?php $resortIsActive = !empty($resort['is_active']); ?>
<section class="panel" style="margin-top:1.5rem" id="listing-status">
  <div class="panel-head" style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap">
    <h2 style="margin:0">Resort listing status</h2>
    <span class="badge <?= $resortIsActive ? 'yes' : 'no' ?>"><?= $resortIsActive ? 'Active · Visible to guests' : 'Deactivated · Hidden from guests' ?></span>
  </div>
  <p class="panel-note">
    <?php if ($resortIsActive): ?>
      Deactivating hides <strong><?= h($resort['name']) ?></strong> from public listings and pauses new online bookings. Existing reservations, payments, and your admin access remain intact, and you can reactivate anytime.
    <?php else: ?>
      <strong><?= h($resort['name']) ?></strong> is currently deactivated and hidden from public listings. Reactivate it whenever you are ready to accept new bookings again.
    <?php endif; ?>
  </p>
  <form method="post" style="margin-top:12px">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="toggle_resort_active">
    <?php if ($resortIsActive): ?>
      <button class="btn danger" type="submit"
              data-confirm="Deactivate <?= h($resort['name']) ?>? Guests will no longer see it in public listings or make new bookings until you reactivate it. Existing bookings are kept."
              data-confirm-title="Deactivate resort"
              data-confirm-ok="Yes, deactivate"
              data-confirm-tone="danger">Deactivate resort</button>
    <?php else: ?>
      <button class="btn primary" type="submit"
              data-confirm="Reactivate <?= h($resort['name']) ?> so guests can see it and book online again?"
              data-confirm-title="Activate resort"
              data-confirm-ok="Yes, activate">Activate resort</button>
    <?php endif; ?>
  </form>
</section>
<?php admin_end();
