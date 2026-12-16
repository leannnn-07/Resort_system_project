<?php
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/accounts.php';
require_once __DIR__ . '/includes/trips.php';
require_once __DIR__ . '/includes/payments.php';
optional_resort($pdo);

$guest = require_guest($pdo);
$gid   = (int)$guest['guest_id'];
$error = ['profile' => '', 'password' => '', 'account_status' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');

    try {
        if ($action === 'profile') {
            $last   = trim((string)($_POST['last_name'] ?? ''));
            $first  = trim((string)($_POST['first_name'] ?? ''));
            $middle = trim((string)($_POST['middle_name'] ?? ''));
            $phone  = trim((string)($_POST['phone'] ?? ''));
            if ($first === '' || mb_strlen($first) > 60 || $last === '' || mb_strlen($last) > 60 || mb_strlen($middle) > 60) {
                throw new RuntimeException('Enter your last name and first name (up to 60 characters each).');
            }
            if ($phone !== '' && !preg_match('/^[0-9+()\-\s]{7,30}$/', $phone)) {
                throw new RuntimeException('Phone numbers can only have digits, spaces, + and -.');
            }
            $pdo->prepare('UPDATE guest SET first_name = ?, middle_name = ?, last_name = ?, phone = ? WHERE guest_id = ?')
                ->execute([$first, $middle !== '' ? $middle : null, $last, $phone ?: null, $gid]);
            $_SESSION['guest_name'] = $first;
            flash('Your details are saved.');
            redirect('account.php');
        } elseif ($action === 'password') {
            if (throttle_blocked($pdo, 'account_pw', 6)) {
                throw new RuntimeException('Too many attempts. Please wait a few minutes and try again.');
            }
            $cur   = (string)($_POST['current'] ?? '');
            $pass  = (string)($_POST['password'] ?? '');
            $pass2 = (string)($_POST['password2'] ?? '');
            if (!password_verify($cur, $guest['password_hash'])) {
                throttle_fail($pdo, 'account_pw');
                throw new RuntimeException('Your current password isn’t right.');
            }
            if ($msg = password_problem($pass, $guest['email'])) {
                throw new RuntimeException($msg);
            }
            if (!hash_equals($pass, $pass2)) {
                throw new RuntimeException('The two new passwords don’t match.');
            }
            $pdo->prepare('UPDATE guest SET password_hash = ? WHERE guest_id = ?')->execute([password_hash($pass, PASSWORD_DEFAULT), $gid]);
            throttle_clear($pdo, 'account_pw');
            session_regenerate_id(true);
            flash('Your password was changed.');
            redirect('account.php');
        } elseif ($action === 'deactivate_account' || $action === 'delete_account') {
            if (throttle_blocked($pdo, 'account_pw', 6)) {
                throw new RuntimeException('Too many attempts. Please wait a few minutes and try again.');
            }
            $curPw = (string)($_POST['confirm_password'] ?? '');
            if (!password_verify($curPw, (string)$guest['password_hash'])) {
                throttle_fail($pdo, 'account_pw');
                throw new RuntimeException('Your current password isn’t right.');
            }
            throttle_clear($pdo, 'account_pw');

            if ($action === 'deactivate_account') {
                $pdo->prepare('UPDATE guest SET archived_at = NOW(), login_enabled = 0 WHERE guest_id = ?')->execute([$gid]);
                unset($_SESSION['guest_id'], $_SESSION['guest_name']);
                session_regenerate_id(true);
                flash('Your account has been deactivated.');
                redirect('login.php');
            }

            $actSt = $pdo->prepare("SELECT COUNT(*) FROM reservation WHERE guest_id = ? AND status IN ('Pending', 'Confirmed', 'Checked-in')");
            $actSt->execute([$gid]);
            if ((int)$actSt->fetchColumn() > 0) {
                throw new RuntimeException('You have active or upcoming bookings. Cancel or complete them first, or deactivate your account instead.');
            }
            $allSt = $pdo->prepare('SELECT COUNT(*) FROM reservation WHERE guest_id = ?');
            $allSt->execute([$gid]);
            if ((int)$allSt->fetchColumn() > 0) {
                throw new RuntimeException('Your account is linked to past booking records required by the resort, so it cannot be permanently deleted. You can deactivate your account instead.');
            }

            $pdo->beginTransaction();
            $pdo->prepare('DELETE FROM account_link WHERE guest_id = ?')->execute([$gid]);
            $pdo->prepare('UPDATE review SET guest_id = NULL WHERE guest_id = ?')->execute([$gid]);
            $pdo->prepare('DELETE FROM guest WHERE guest_id = ?')->execute([$gid]);
            $pdo->commit();

            unset($_SESSION['guest_id'], $_SESSION['guest_name']);
            session_regenerate_id(true);
            flash('Your account has been permanently deleted.');
            redirect('index.php');
        }
    } catch (RuntimeException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $errKey = $action === 'password'
            ? 'password'
            : (in_array($action, ['deactivate_account', 'delete_account'], true) ? 'account_status' : 'profile');
        $error[$errKey] = $e->getMessage();
        $guest = array_merge($guest, $action === 'profile' ? [
            'first_name' => $first ?? $guest['first_name'], 'middle_name' => $middle ?? ($guest['middle_name'] ?? ''), 'last_name' => $last ?? $guest['last_name'],
            'phone' => $phone ?? $guest['phone'], 'address' => $addr ?? $guest['address'], 'province' => $province ?? ($guest['province'] ?? ''),
        ] : []);
    }
}

$stmt = $pdo->prepare(
    "SELECT v.reservation_id, v.booking_ref, v.booking_scope, v.check_in_date, v.check_out_date, v.status, v.source, v.total_amount, v.required_downpayment, v.num_guests,
            " . (trips_ready($pdo) ? 'v.trip_code' : 'NULL') . " AS trip_code,
            rs.name AS resort_name, rs.allow_cancellation, rs.free_cancel_days, rs.cancellation_fee_percent, rs.online_payment_enabled,
            (SELECT COALESCE(SUM(CASE p.payment_status WHEN 'Paid' THEN p.amount WHEN 'Refunded' THEN -p.amount ELSE 0 END), 0) FROM payment p WHERE p.reservation_id = v.reservation_id) AS paid,
            (SELECT COALESCE(SUM(p.amount), 0) FROM payment p WHERE p.reservation_id = v.reservation_id AND p.payment_status = 'Pending') AS pending_paid,
            CASE WHEN v.booking_scope = 'Rooms' THEN
              (SELECT GROUP_CONCAT(DISTINCT t.type_name ORDER BY t.type_name SEPARATOR ', ')
                 FROM reservation_room rr JOIN room r ON r.room_id = rr.room_id JOIN room_type t ON t.room_type_id = r.room_type_id
                WHERE rr.reservation_id = v.reservation_id)
            ELSE " . ROOMS_LABEL_SQL . " END AS rooms
       FROM reservation v JOIN resort rs ON rs.resort_id = v.resort_id WHERE v.guest_id = ? ORDER BY v.check_in_date DESC, v.reservation_id DESC"
);
$stmt->execute([$gid]);
$bookings = $stmt->fetchAll();

$today          = today();
$activeBookings = [];
$unpaidBookings = [];
foreach ($bookings as $b) {
    $_SESSION['grants'][$b['booking_ref']] = true;
    if (in_array($b['status'], ['Pending', 'Confirmed', 'Checked-in'], true) && $b['check_out_date'] >= $today) {
        $activeBookings[] = $b;
    }
    if ($b['status'] === 'Pending' && ((float)$b['total_amount'] - (float)$b['paid']) > 0.004 && (float)($b['pending_paid'] ?? 0) <= 0.004) {
        $unpaidBookings[] = $b;
    }
}
$activeCnt     = count($activeBookings);
$unpaidCnt     = count($unpaidBookings);
$totalBookings = count($bookings);
$hasMore       = $totalBookings > 5;
$fullName      = format_full_name((string)$guest['first_name'], (string)($guest['middle_name'] ?? ''), (string)$guest['last_name']);

site_start('My account', 'account');
?>
<section class="panel acct-hero">
  <div class="acct-id">
    <span class="acct-avatar" aria-hidden="true"><?= h(initials($fullName)) ?></span>
    <div class="acct-meta">
      <h1><?= h(format_name_inv((string)$guest['last_name'], (string)$guest['first_name'], (string)($guest['middle_name'] ?? ''))) ?></h1>
      <p class="muted"><?= h($guest['email']) ?><?= !empty($guest['phone']) ? ' · ' . h($guest['phone']) : '' ?></p>
    </div>
  </div>
  <?php if ($staffLink = link_to_staff($pdo, (int)$guest['guest_id'])):
      $switchLbl = $staffLink['resort_id'] === null ? 'Switch to super admin' : (($staffLink['access'] ?? '') === 'Admin' ? 'Switch to admin account' : 'Switch to staff account');
  ?>
  <div class="head-actions">
    <form method="post" action="<?= h(ru('switch_staff.php')) ?>"><?= csrf_field() ?><button class="btn primary" type="submit"><?= h($switchLbl) ?></button></form>
  </div>
  <?php endif; ?>
</section>

<div class="acct-stats" aria-label="Booking overview">
  <button type="button" class="acct-stat" data-form-open="acct-modal-all">
    <b><?= $totalBookings ?></b>
    <span>Total bookings</span>
  </button>
  <button type="button" class="acct-stat" data-form-open="acct-modal-active">
    <b><?= $activeCnt ?></b>
    <span>Upcoming &amp; active</span>
  </button>
  <button type="button" class="acct-stat" data-form-open="acct-modal-unpaid">
    <b><?= $unpaidCnt ?></b>
    <span>Awaiting payment</span>
  </button>
</div>

<section class="panel flush acct-bookings" id="bookings">
  <div class="acct-sec-head">
    <div>
      <h2>My bookings</h2>
      <p class="muted" id="acct-count-note">
        <?= $hasMore ? 'Showing 5 of ' . $totalBookings . ' bookings' : h(plural($totalBookings, 'booking')) ?>
      </p>
    </div>
    <a class="btn sm primary" href="resorts.php">Book a cottage</a>
  </div>

  <?php
$statModals = [
    ['id' => 'acct-modal-all',    'title' => 'All bookings (' . $totalBookings . ')',          'empty' => 'You haven’t booked any stay yet.',     'rows' => $bookings],
    ['id' => 'acct-modal-active', 'title' => 'Upcoming & active (' . $activeCnt . ')',         'empty' => 'No upcoming or active bookings.',      'rows' => $activeBookings],
    ['id' => 'acct-modal-unpaid', 'title' => 'Awaiting payment (' . $unpaidCnt . ')',          'empty' => 'No bookings awaiting payment.',        'rows' => $unpaidBookings],
];
foreach ($statModals as $sm):
?>
<div class="modal" id="<?= h($sm['id']) ?>" data-form-modal role="dialog" aria-modal="true" aria-labelledby="<?= h($sm['id']) ?>-title">
  <div class="modal-card form-card" style="max-width:720px;width:94vw">
    <div class="modal-head">
      <h2 id="<?= h($sm['id']) ?>-title"><?= h($sm['title']) ?></h2>
      <button type="button" class="modal-x" data-modal-close aria-label="Close">&times;</button>
    </div>
    <?php if (!$sm['rows']): ?>
      <p class="muted" style="margin:0 0 12px"><?= h($sm['empty']) ?></p>
    <?php else: ?>
      <div class="table-scroll" style="max-height:60vh;overflow:auto">
        <table>
          <thead>
            <tr>
              <th>Reference</th>
              <th>Resort &amp; stay</th>
              <th>Date</th>
              <th>Status</th>
              <th class="right">Amount</th>
              <th class="right"><span class="sr-only">Action</span></th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($sm['rows'] as $b):
              $isCot    = ($b['booking_scope'] ?? '') === 'Cottage';
              $balance  = max(0.0, round((float)$b['total_amount'] - (float)$b['paid'], 2));
              $hasPend  = (float)($b['pending_paid'] ?? 0) > 0.004;
              $needsPay = $b['status'] === 'Pending' && ($b['source'] ?? '') === 'Online'
                       && $balance > 0.004 && !$hasPend
                       && (int)($b['online_payment_enabled'] ?? 1) === 1;
              $viewUrl  = 'booking.php?ref=' . urlencode($b['booking_ref']);
            ?>
              <tr>
                <td class="nowrap"><strong><?= h($b['booking_ref']) ?></strong></td>
                <td><strong><?= h($b['resort_name']) ?></strong><?php if (!empty($b['rooms'])): ?><br><small class="muted"><?= h($b['rooms']) ?></small><?php endif; ?></td>
                <td class="nowrap"><?= h(fdate($b['check_in_date'])) ?><?= $isCot ? '<br><small class="muted">Day use</small>' : '<br><small class="muted">to ' . h(fdate($b['check_out_date'])) . '</small>' ?></td>
                <td class="nowrap"><?= badge($b['status']) ?></td>
                <td class="right nowrap"><?= h(money((float)$b['total_amount'])) ?></td>
                <td class="right nowrap">
                  <?php if ($needsPay): ?>
                    <a class="btn sm primary" href="payment.php?ref=<?= urlencode($b['booking_ref']) ?>">Pay</a>
                  <?php else: ?>
                    <a class="btn sm" href="<?= h($viewUrl) ?>">View</a>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
    <div class="modal-actions">
      <button class="btn" type="button" data-modal-close>Close</button>
    </div>
  </div>
</div>
<?php endforeach; ?>

<?php if ($hasMore): ?>
  <div class="acct-search-bar" id="acct-search-bar" hidden>
    <input type="search" id="acct-search-input" placeholder="Search by reference, resort, cottage/room, or status…" aria-label="Search bookings" autocomplete="off">
    <button type="button" class="btn sm" id="acct-collapse-btn">Show less</button>
  </div>
  <?php endif; ?>

  <?php if (!$bookings): ?>
    <div class="acct-empty">
      <p class="muted">You haven’t booked any stay yet.</p>
      <a class="btn primary" href="resorts.php">Browse resorts &amp; cottages</a>
    </div>
  <?php else: ?>
  <div class="table-scroll">
    <table>
      <thead>
        <tr>
          <th>Reference</th>
          <th>Resort &amp; stay</th>
          <th>Date</th>
          <th class="num">Guests</th>
          <th>Status</th>
          <th class="right">Total</th>
          <th class="right"><span class="sr-only">Actions</span></th>
        </tr>
      </thead>
      <tbody id="acct-bookings-body">
      <?php foreach ($bookings as $idx => $b):
          $pol      = cancel_policy($b, (float)$b['paid']);
          $hasPend  = (float)($b['pending_paid'] ?? 0) > 0.004;
          $balance  = max(0.0, round((float)$b['total_amount'] - (float)$b['paid'], 2));
          $needsPay = $b['status'] === 'Pending' && ($b['source'] ?? '') === 'Online'
                   && $balance > 0.004
                   && !$hasPend
                   && (int)($b['online_payment_enabled'] ?? 1) === 1;
          $isCot    = ($b['booking_scope'] ?? '') === 'Cottage';
          $isExtra  = $idx >= 5;
          $statusWord = ($b['status'] === 'Pending' && (float)$b['paid'] > 0.004 && $balance > 0.004)
              ? 'Downpayment paid'
              : (string)$b['status'];
          $searchHay = strtolower($b['booking_ref'] . ' ' . $b['resort_name'] . ' ' . ($b['rooms'] ?? '') . ' ' . $statusWord . ' ' . ($b['trip_code'] ?? ''));
      ?>
        <tr data-booking-row<?= $isExtra ? ' data-extra-booking hidden' : '' ?> data-search="<?= h($searchHay) ?>">
          <td class="nowrap">
            <strong><?= h($b['booking_ref']) ?></strong>
            <?php if (!empty($b['trip_code'])): ?><br><a class="muted" style="font-size:12px" href="trip_booked.php?code=<?= urlencode($b['trip_code']) ?>">Trip <?= h($b['trip_code']) ?></a><?php endif; ?>
          </td>
          <td>
            <strong><?= h($b['resort_name']) ?></strong>
            <br><small class="muted"><?= h($b['rooms'] ?? '') ?></small>
          </td>
          <td class="nowrap">
            <?php if ($isCot): ?>
              <?= h(fdate($b['check_in_date'])) ?><br><small class="muted">Day use</small>
            <?php else: ?>
              <?= h(fdate($b['check_in_date'])) ?><br><small class="muted">to <?= h(fdate($b['check_out_date'])) ?></small>
            <?php endif; ?>
          </td>
          <td class="num"><?= (int)$b['num_guests'] ?></td>
          <td><?= reservation_status_badge($b, (float)$b['paid']) ?></td>
          <td class="num">
            <strong><?= h(money($b['total_amount'])) ?></strong>
            <?php if ($balance > 0.004 && (float)$b['paid'] > 0.004 && $b['status'] !== 'Cancelled'): ?>
              <br><small class="muted">Bal: <?= h(money($balance)) ?></small>
            <?php endif; ?>
          </td>
          <td class="row-actions acct-actions">
            <div class="acct-btns">
              <?php if ($needsPay): ?><a class="btn sm primary" href="payment.php?ref=<?= urlencode($b['booking_ref']) ?>"><?= (float)$b['paid'] > 0.004 ? 'Pay balance' : 'Pay now' ?></a><?php endif; ?>
              <a class="btn sm" href="booking.php?ref=<?= urlencode($b['booking_ref']) ?>">View</a>
              <?php if ($b['status'] === 'Checked-out'): ?><a class="btn sm" href="booking.php?ref=<?= urlencode($b['booking_ref']) ?>#review">Review</a><?php endif; ?>
              <?php if ($pol['can']): ?>
                <form method="post" action="booking.php">
                  <?= csrf_field() ?>
                  <input type="hidden" name="ref" value="<?= h($b['booking_ref']) ?>">
                  <input type="hidden" name="action" value="cancel">
                  <input type="hidden" name="back" value="account">
                  <button class="btn sm danger" type="submit" data-confirm="Cancel booking <?= h($b['booking_ref']) ?> at <?= h($b['resort_name']) ?>? This can’t be undone." data-confirm-title="Cancel booking" data-confirm-ok="Yes, cancel booking" data-confirm-cancel="Keep booking" data-confirm-tone="danger">Cancel</button>
                </form>
              <?php elseif ($pol['active']): ?>
                <button class="btn sm danger is-locked" type="button" aria-haspopup="dialog"
                        data-notice="<?= h($pol['note']) ?>"
                        data-notice-title="Can’t cancel <?= h($b['booking_ref']) ?> online" data-notice-ok="Got it">Cancel</button>
              <?php endif; ?>
            </div>
            <?php if ($pol['active']): ?><small class="acct-note <?= $pol['can'] ? 'is-open' : 'is-closed' ?>"><?= h($pol['short']) ?></small><?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <p class="empty" id="acct-no-match" hidden>No bookings match your search.</p>
  </div>

  <?php
$statModals = [
    ['id' => 'acct-modal-all',    'title' => 'All bookings (' . $totalBookings . ')',          'empty' => 'You haven’t booked any stay yet.',     'rows' => $bookings],
    ['id' => 'acct-modal-active', 'title' => 'Upcoming & active (' . $activeCnt . ')',         'empty' => 'No upcoming or active bookings.',      'rows' => $activeBookings],
    ['id' => 'acct-modal-unpaid', 'title' => 'Awaiting payment (' . $unpaidCnt . ')',          'empty' => 'No bookings awaiting payment.',        'rows' => $unpaidBookings],
];
foreach ($statModals as $sm):
?>
<div class="modal" id="<?= h($sm['id']) ?>" data-form-modal role="dialog" aria-modal="true" aria-labelledby="<?= h($sm['id']) ?>-title">
  <div class="modal-card form-card" style="max-width:720px;width:94vw">
    <div class="modal-head">
      <h2 id="<?= h($sm['id']) ?>-title"><?= h($sm['title']) ?></h2>
      <button type="button" class="modal-x" data-modal-close aria-label="Close">&times;</button>
    </div>
    <?php if (!$sm['rows']): ?>
      <p class="muted" style="margin:0 0 12px"><?= h($sm['empty']) ?></p>
    <?php else: ?>
      <div class="table-scroll" style="max-height:60vh;overflow:auto">
        <table>
          <thead>
            <tr>
              <th>Reference</th>
              <th>Resort &amp; stay</th>
              <th>Date</th>
              <th>Status</th>
              <th class="right">Amount</th>
              <th class="right"><span class="sr-only">Action</span></th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($sm['rows'] as $b):
              $isCot    = ($b['booking_scope'] ?? '') === 'Cottage';
              $balance  = max(0.0, round((float)$b['total_amount'] - (float)$b['paid'], 2));
              $hasPend  = (float)($b['pending_paid'] ?? 0) > 0.004;
              $needsPay = $b['status'] === 'Pending' && ($b['source'] ?? '') === 'Online'
                       && $balance > 0.004 && !$hasPend
                       && (int)($b['online_payment_enabled'] ?? 1) === 1;
              $viewUrl  = 'booking.php?ref=' . urlencode($b['booking_ref']);
            ?>
              <tr>
                <td class="nowrap"><strong><?= h($b['booking_ref']) ?></strong></td>
                <td><strong><?= h($b['resort_name']) ?></strong><?php if (!empty($b['rooms'])): ?><br><small class="muted"><?= h($b['rooms']) ?></small><?php endif; ?></td>
                <td class="nowrap"><?= h(fdate($b['check_in_date'])) ?><?= $isCot ? '<br><small class="muted">Day use</small>' : '<br><small class="muted">to ' . h(fdate($b['check_out_date'])) . '</small>' ?></td>
                <td class="nowrap"><?= badge($b['status']) ?></td>
                <td class="right nowrap"><?= h(money((float)$b['total_amount'])) ?></td>
                <td class="right nowrap">
                  <?php if ($needsPay): ?>
                    <a class="btn sm primary" href="payment.php?ref=<?= urlencode($b['booking_ref']) ?>">Pay</a>
                  <?php else: ?>
                    <a class="btn sm" href="<?= h($viewUrl) ?>">View</a>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
    <div class="modal-actions">
      <button class="btn" type="button" data-modal-close>Close</button>
    </div>
  </div>
</div>
<?php endforeach; ?>

<?php if ($hasMore): ?>
  <div class="acct-more-bar" id="acct-more-bar">
    <button type="button" class="btn" id="acct-see-more">See more (<?= $totalBookings - 5 ?> more booking<?= $totalBookings - 5 === 1 ? '' : 's' ?>)</button>
  </div>
  <?php endif; ?>
  <?php endif; ?>
</section>

<div class="acct-settings">
  <section class="panel stack" id="profile">
    <div class="acct-card-head">
      <h2>My details</h2>
      <p class="muted">Used to prefill your bookings faster.</p>
    </div>
    <?php if ($error['profile']): ?><div class="notice error" role="alert"><?= h($error['profile']) ?></div><?php endif; ?>
    <form method="post" class="stack">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="profile">
      <div class="grid-form two-col">
        <label><span>Last name</span><input placeholder="Santos" name="last_name" value="<?= h($guest['last_name']) ?>" maxlength="60" required></label>
        <label><span>First name</span><input placeholder="Maria" name="first_name" value="<?= h($guest['first_name']) ?>" maxlength="60" required></label>
        <label><span>Middle name <small class="muted">(optional)</small></span><input placeholder="Cruz" name="middle_name" value="<?= h((string)($guest['middle_name'] ?? '')) ?>" maxlength="60"></label>
        <label><span>Phone</span><input placeholder="0917 123 4567" type="tel" name="phone" value="<?= h($guest['phone'] ?? '') ?>" maxlength="30"></label>
        <label class="wide"><span>Email</span><input value="<?= h($guest['email']) ?>" disabled></label>
      </div>
      <div class="actions"><button class="btn primary" type="submit">Save details</button></div>
    </form>
  </section>

  <section class="panel stack" id="password">
    <div class="acct-card-head">
      <h2>Change password</h2>
      <p class="muted">Use at least 8 characters.</p>
    </div>
    <?php if ($error['password']): ?><div class="notice error" role="alert"><?= h($error['password']) ?></div><?php endif; ?>
    <form method="post" class="stack">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="password">
      <label><span>Current password</span>
        <span class="pw-wrap">
          <input placeholder="Current password" type="password" name="current" maxlength="72" autocomplete="current-password" required>
          <button type="button" class="pw-toggle" data-pw-toggle aria-label="Show password" aria-pressed="false">Show</button>
        </span>
      </label>
      <label><span>New password</span>
        <span class="pw-wrap">
          <input placeholder="Min. 8 characters" type="password" name="password" minlength="8" maxlength="72" autocomplete="new-password" required>
          <button type="button" class="pw-toggle" data-pw-toggle aria-label="Show password" aria-pressed="false">Show</button>
        </span>
      </label>
      <label><span>Confirm new password</span>
        <span class="pw-wrap">
          <input placeholder="Repeat new password" type="password" name="password2" minlength="8" maxlength="72" autocomplete="new-password" required>
          <button type="button" class="pw-toggle" data-pw-toggle aria-label="Show password" aria-pressed="false">Show</button>
        </span>
      </label>
      <div class="actions"><button class="btn primary" type="submit" data-confirm="Change your password now?" data-confirm-title="Change password" data-confirm-ok="Yes, change it">Update password</button></div>
    </form>
  </section>
</div>

<section class="panel stack" id="account-status" style="margin-top:20px">
  <div class="acct-card-head">
    <h2>Deactivate or delete account</h2>
    <p class="muted">Deactivating disables login while keeping your booking history. Deleting permanently removes your account (available when you have no booking records).</p>
  </div>
  <?php if ($error['account_status']): ?><div class="notice error" role="alert"><?= h($error['account_status']) ?></div><?php endif; ?>
  <div class="actions" style="display:flex;flex-wrap:wrap;gap:10px">
    <button type="button" class="btn" data-form-open="acct-deactivate-modal">Deactivate account</button>
    <button type="button" class="btn danger" data-form-open="acct-delete-modal">Delete account</button>
  </div>
</section>

<div class="modal" id="acct-deactivate-modal" data-form-modal role="dialog" aria-modal="true" aria-labelledby="acct-deact-title">
  <div class="modal-card form-card narrow-card">
    <div class="modal-head">
      <h2 id="acct-deact-title">Deactivate account</h2>
      <button type="button" class="modal-x" data-modal-close aria-label="Close">&times;</button>
    </div>
    <form method="post" class="stack">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="deactivate_account">
      <p class="muted" style="margin:0">You will be signed out and won’t be able to log in unless your account is restored. Existing booking records stay intact.</p>
      <label><span>Current password</span>
        <input type="password" name="confirm_password" maxlength="72" autocomplete="current-password" required placeholder="Enter your password to confirm">
      </label>
      <div class="modal-actions">
        <button type="button" class="btn" data-modal-close>Cancel</button>
        <button type="submit" class="btn primary">Deactivate account</button>
      </div>
    </form>
  </div>
</div>

<div class="modal" id="acct-delete-modal" data-form-modal role="dialog" aria-modal="true" aria-labelledby="acct-del-title">
  <div class="modal-card form-card narrow-card">
    <div class="modal-head">
      <h2 id="acct-del-title">Delete account permanently</h2>
      <button type="button" class="modal-x" data-modal-close aria-label="Close">&times;</button>
    </div>
    <form method="post" class="stack">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="delete_account">
      <p class="muted" style="margin:0">This permanently removes your account and cannot be undone.</p>
      <label><span>Current password</span>
        <input type="password" name="confirm_password" maxlength="72" autocomplete="current-password" required placeholder="Enter your password to confirm">
      </label>
      <div class="modal-actions">
        <button type="button" class="btn" data-modal-close>Cancel</button>
        <button type="submit" class="btn danger">Yes, delete permanently</button>
      </div>
    </form>
  </div>
</div>

<div class="acct-logout-bar">
  <form method="post" action="<?= h(ru('logout.php')) ?>"><?= csrf_field() ?><button class="btn" type="submit" data-confirm="Are you sure you want to log out?" data-confirm-title="Log out" data-confirm-ok="Yes, log out">Log out</button></form>
</div>

<?php
$statModals = [
    ['id' => 'acct-modal-all',    'title' => 'All bookings (' . $totalBookings . ')',          'empty' => 'You haven’t booked any stay yet.',     'rows' => $bookings],
    ['id' => 'acct-modal-active', 'title' => 'Upcoming & active (' . $activeCnt . ')',         'empty' => 'No upcoming or active bookings.',      'rows' => $activeBookings],
    ['id' => 'acct-modal-unpaid', 'title' => 'Awaiting payment (' . $unpaidCnt . ')',          'empty' => 'No bookings awaiting payment.',        'rows' => $unpaidBookings],
];
foreach ($statModals as $sm):
?>
<div class="modal" id="<?= h($sm['id']) ?>" data-form-modal role="dialog" aria-modal="true" aria-labelledby="<?= h($sm['id']) ?>-title">
  <div class="modal-card form-card" style="max-width:720px;width:94vw">
    <div class="modal-head">
      <h2 id="<?= h($sm['id']) ?>-title"><?= h($sm['title']) ?></h2>
      <button type="button" class="modal-x" data-modal-close aria-label="Close">&times;</button>
    </div>
    <?php if (!$sm['rows']): ?>
      <p class="muted" style="margin:0 0 12px"><?= h($sm['empty']) ?></p>
    <?php else: ?>
      <div class="table-scroll" style="max-height:60vh;overflow:auto">
        <table>
          <thead>
            <tr>
              <th>Reference</th>
              <th>Resort &amp; stay</th>
              <th>Date</th>
              <th>Status</th>
              <th class="right">Amount</th>
              <th class="right"><span class="sr-only">Action</span></th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($sm['rows'] as $b):
              $isCot    = ($b['booking_scope'] ?? '') === 'Cottage';
              $balance  = max(0.0, round((float)$b['total_amount'] - (float)$b['paid'], 2));
              $hasPend  = (float)($b['pending_paid'] ?? 0) > 0.004;
              $needsPay = $b['status'] === 'Pending' && ($b['source'] ?? '') === 'Online'
                       && $balance > 0.004 && !$hasPend
                       && (int)($b['online_payment_enabled'] ?? 1) === 1;
              $viewUrl  = 'booking.php?ref=' . urlencode($b['booking_ref']);
            ?>
              <tr>
                <td class="nowrap"><strong><?= h($b['booking_ref']) ?></strong></td>
                <td><strong><?= h($b['resort_name']) ?></strong><?php if (!empty($b['rooms'])): ?><br><small class="muted"><?= h($b['rooms']) ?></small><?php endif; ?></td>
                <td class="nowrap"><?= h(fdate($b['check_in_date'])) ?><?= $isCot ? '<br><small class="muted">Day use</small>' : '<br><small class="muted">to ' . h(fdate($b['check_out_date'])) . '</small>' ?></td>
                <td class="nowrap"><?= badge($b['status']) ?></td>
                <td class="right nowrap"><?= h(money((float)$b['total_amount'])) ?></td>
                <td class="right nowrap">
                  <?php if ($needsPay): ?>
                    <a class="btn sm primary" href="payment.php?ref=<?= urlencode($b['booking_ref']) ?>">Pay</a>
                  <?php else: ?>
                    <a class="btn sm" href="<?= h($viewUrl) ?>">View</a>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
    <div class="modal-actions">
      <button class="btn" type="button" data-modal-close>Close</button>
    </div>
  </div>
</div>
<?php endforeach; ?>

<?php if ($hasMore): ?>
<script>
(function () {
  var seeMore = document.getElementById('acct-see-more');
  var moreBar = document.getElementById('acct-more-bar');
  var searchBar = document.getElementById('acct-search-bar');
  var searchIn = document.getElementById('acct-search-input');
  var collapseBtn = document.getElementById('acct-collapse-btn');
  var countNote = document.getElementById('acct-count-note');
  var noMatch = document.getElementById('acct-no-match');
  var rows = [].slice.call(document.querySelectorAll('#acct-bookings-body tr[data-booking-row]'));
  var total = rows.length;
  var expanded = false;

  function applyFilter() {
    var q = (searchIn ? searchIn.value : '').trim().toLowerCase();
    var shown = 0;
    rows.forEach(function (tr, i) {
      var visible = expanded
        ? (q === '' || (tr.dataset.search || '').indexOf(q) !== -1)
        : (i < 5);
      tr.hidden = !visible;
      if (visible) shown++;
    });
    if (noMatch) noMatch.hidden = !(expanded && shown === 0);
    if (countNote) {
      countNote.textContent = expanded
        ? (q !== '' ? 'Showing ' + shown + ' of ' + total + ' bookings' : 'Showing all ' + total + ' bookings')
        : ('Showing 5 of ' + total + ' bookings');
    }
  }

  if (seeMore) {
    seeMore.addEventListener('click', function () {
      expanded = true;
      if (moreBar) moreBar.hidden = true;
      if (searchBar) searchBar.hidden = false;
      applyFilter();
      if (searchIn) searchIn.focus();
    });
  }
  if (collapseBtn) {
    collapseBtn.addEventListener('click', function () {
      expanded = false;
      if (searchIn) searchIn.value = '';
      if (searchBar) searchBar.hidden = true;
      if (moreBar) moreBar.hidden = false;
      applyFilter();
    });
  }
  if (searchIn) {
    searchIn.addEventListener('input', applyFilter);
  }
})();
</script>
<?php endif; ?>
<?php site_end();
