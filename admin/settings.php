<?php
require __DIR__ . '/../includes/resort_admin.php';
require_once __DIR__ . '/../includes/payments.php';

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

admin_start('Resort settings', 'settings');
?>
<?php admin_head('Resort settings', (string)$resort['name'], '<a class="btn" href="gallery.php">Resort gallery photos</a> <a class="btn" href="../' . h(ru('landing.php')) . '" target="_blank" rel="noopener">View public page</a>'); ?>
<section class="panel">
  <div class="panel-head"><h2>Resort details</h2></div>
  <p class="panel-note">Public address: <code><?= h('landing.php?r=' . $resort['slug']) ?></code></p>
  <form method="post" enctype="multipart/form-data" class="grid-form">
    <?= csrf_field() ?>
    <?php resort_form_fields($resort); ?>
    <div class="actions wide"><button class="btn primary" type="submit" data-confirm="Save these resort settings?" data-confirm-title="Save settings" data-confirm-ok="Yes, save">Save settings</button></div>
  </form>
</section>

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
