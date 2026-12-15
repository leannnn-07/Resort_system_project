<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/payments.php';
require_once __DIR__ . '/notifications.php';

/**
 * Validate a stay request. Returns a list of error messages (empty = valid).
 */
function validate_stay(string $in, string $out, int $adults, int $children, ?int $maxGuests = null): array
{
    global $config;
    $errors = [];

    if (!valid_date($in) || !valid_date($out)) {
        return ['Choose both a check-in and a check-out date.'];
    }
    if ($in < today()) {
        $errors[] = 'Check-in can’t be in the past.';
    }
    if ($out <= $in) {
        $errors[] = 'Check-out must be after check-in.';
    } else {
        $n = nights($in, $out);
        if ($n < $config['min_nights']) {
            $errors[] = 'The minimum stay is ' . plural((int)$config['min_nights'], 'night') . '.';
        }
        if ($n > $config['max_nights']) {
            $errors[] = 'The maximum stay is ' . plural((int)$config['max_nights'], 'night') . '. For longer stays, contact us.';
        }
    }
    if ($in > add_days(today(), (int)$config['max_advance_days'])) {
        $errors[] = 'We take bookings up to ' . plural((int)$config['max_advance_days'], 'day') . ' ahead.';
    }
    if ($adults < 1) {
        $errors[] = 'At least one adult is required.';
    }
    if ($children < 0) {
        $errors[] = 'Children can’t be negative.';
    }
    $limit = $maxGuests ?? (int)$config['max_guests_per_booking'];
    if ($adults + $children > $limit) {
        $errors[] = $maxGuests !== null
            ? 'This booking holds up to ' . plural($limit, 'guest') . '. Reduce the group size.'
            : 'For groups larger than ' . $limit . ' guests, please contact us.';
    }
    if (!$errors && resort_id() > 0 && isset($GLOBALS['pdo'])) {
        $scopeHint = ($maxGuests !== null && $out === add_days($in, 1)) ? 'Cottage' : 'Rooms';
        if ($cl = resort_closed_for_stay($GLOBALS['pdo'], resort_id(), $in, $out, $scopeHint)) {
            $errors[] = ($config['resort'] ?? 'This resort') . ' is closed on ' . resort_closure_label($cl) . '. Please choose other dates.';
        }
    }
    return $errors;
}

/** Format a resort_closure row as "Dec 25, 2026" or "Dec 25 to Dec 27, 2026" (with optional reason). */
function resort_closure_label(array $c, bool $withReason = true): string
{
    $s = (string)($c['start_date'] ?? '');
    $e = (string)($c['end_date'] ?? $s);
    $dateTxt = ($s === $e || $e === '') ? fdate($s) : (fdate($s) . ' to ' . fdate($e));
    $reason = trim((string)($c['reason'] ?? ''));
    return ($withReason && $reason !== '') ? ($dateTxt . ' (' . $reason . ')') : $dateTxt;
}

/** Active or upcoming closure dates for a resort (end_date >= $from). */
function resort_upcoming_closures(PDO $pdo, int $resortId, ?string $from = null): array
{
    if ($resortId <= 0) {
        return [];
    }
    try {
        $st = $pdo->prepare('SELECT closure_id, start_date, end_date, reason FROM resort_closure WHERE resort_id = ? AND end_date >= ? ORDER BY start_date, closure_id');
        $st->execute([$resortId, $from ?? today()]);
        return $st->fetchAll();
    } catch (Throwable $e) {
        return [];
    }
}

/** Return the first resort_closure row overlapping a stay, or null when open. */
function resort_closed_for_stay(PDO $pdo, int $resortId, string $in, string $out, string $scope = 'Rooms'): ?array
{
    if ($resortId <= 0 || !valid_date($in)) {
        return null;
    }
    try {
        if ($scope === 'Cottage' || !valid_date($out) || $out <= $in) {
            $st = $pdo->prepare('SELECT closure_id, start_date, end_date, reason FROM resort_closure WHERE resort_id = ? AND start_date <= ? AND end_date >= ? ORDER BY start_date LIMIT 1');
            $st->execute([$resortId, $in, $in]);
        } else {
            // Closed if any night of the stay (in .. out-1) falls inside [start_date, end_date].
            $lastNight = add_days($out, -1);
            $st = $pdo->prepare('SELECT closure_id, start_date, end_date, reason FROM resort_closure WHERE resort_id = ? AND start_date <= ? AND end_date >= ? ORDER BY start_date LIMIT 1');
            $st->execute([$resortId, $lastNight, $in]);
        }
        return $st->fetch() ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

/** Render a prominent high-contrast closure alert if the resort is closed today or has upcoming closed dates. */
function resort_closure_banner_html(PDO $pdo, int $resortId): string
{
    $closures = resort_upcoming_closures($pdo, $resortId);
    if (!$closures) {
        return '';
    }
    $today = today();
    $closedToday = null;
    $parts = [];
    foreach ($closures as $c) {
        if ($c['start_date'] <= $today && $c['end_date'] >= $today && $closedToday === null) {
            $closedToday = $c;
        }
        $parts[] = h(resort_closure_label($c));
    }
    $isToday = $closedToday !== null;
    $badge   = $isToday ? 'Closed today' : 'Upcoming closure';
    $title   = $isToday
        ? 'This resort is temporarily closed today (' . h(resort_closure_label($closedToday)) . ').'
        : 'This resort will not operate on: ' . implode(' · ', array_slice($parts, 0, 3)) . (count($parts) > 3 ? '…' : '') . '.';
    $sub     = $isToday
        ? 'Online bookings and day-use visits are paused for closed dates. You can still browse rooms or pick another open date.'
        : 'Online bookings overlapping these dates are blocked. Please choose other dates.';

    return '<div class="closure-alert' . ($isToday ? ' is-today' : '') . '" role="alert">'
         . '<span class="ca-ico" aria-hidden="true">'
         . '<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>'
         . '</span>'
         . '<div class="ca-body">'
         . '<span class="ca-pill">' . $badge . '</span>'
         . '<p class="ca-title">' . $title . '</p>'
         . '<p class="ca-sub">' . $sub . '</p>'
         . '</div>'
         . '</div>';
}

/** Sub-query fragment: rooms that overlap the stay (params :d_in, :d_out). */
const OVERLAP_SQL = "SELECT rr.room_id FROM reservation_room rr
                       JOIN reservation v ON v.reservation_id = rr.reservation_id
                      WHERE v.status <> 'Cancelled'
                        AND v.check_in_date < :d_out AND v.check_out_date > :d_in";

/** Room types with how many rooms of each are free for the stay. */
function room_type_availability(PDO $pdo, string $in, string $out): array
{
    $stmt = $pdo->prepare(
        "SELECT t.room_type_id, t.type_name, t.description, t.max_occupancy, t.base_rate,
                COUNT(r.room_id) AS free_rooms
           FROM room_type t
           LEFT JOIN room r ON r.room_type_id = t.room_type_id
                           AND r.status <> 'Maintenance'
                           AND r.archived_at IS NULL
                           AND r.room_id NOT IN (" . OVERLAP_SQL . ")
          WHERE t.resort_id = :rid AND t.archived_at IS NULL
          GROUP BY t.room_type_id, t.type_name, t.description, t.max_occupancy, t.base_rate
          ORDER BY t.base_rate"
    );
    $stmt->execute(['d_in' => $in, 'd_out' => $out, 'rid' => resort_id()]);
    return $stmt->fetchAll();
}

/**
 * Auto-cancel stale unpaid online pending bookings (older than $hours with zero Paid/Pending payments)
 * so abandoned holds don't block room/cottage inventory. Throttled to once every 5 minutes per session.
 */
function expire_unpaid_bookings(PDO $pdo, int $hours = 24): int
{
    $now = time();
    if (isset($_SESSION['last_expire_check']) && ($now - (int)$_SESSION['last_expire_check']) < 300) {
        return 0;
    }
    $_SESSION['last_expire_check'] = $now;
    try {
        $st = $pdo->prepare(
            "UPDATE reservation v
                SET v.status = 'Cancelled'
              WHERE v.status = 'Pending'
                AND COALESCE(v.source, 'Online') = 'Online'
                AND v.created_at < DATE_SUB(NOW(), INTERVAL ? HOUR)
                AND NOT EXISTS (
                    SELECT 1 FROM payment p
                     WHERE p.reservation_id = v.reservation_id
                       AND p.payment_status IN ('Paid', 'Pending')
                )"
        );
        $st->execute([$hours]);
        return $st->rowCount();
    } catch (Throwable $e) {
        return 0;
    }
}

/** Free rooms for the stay, optionally limited to one room type. */
function available_rooms(PDO $pdo, string $in, string $out, ?int $typeId = null): array
{
    expire_unpaid_bookings($pdo);
    $sql = "SELECT r.room_id, r.room_number, r.floor, t.type_name, t.max_occupancy, t.base_rate
              FROM room r
              JOIN room_type t ON t.room_type_id = r.room_type_id
              LEFT JOIN building b ON b.building_id = r.building_id
             WHERE r.status <> 'Maintenance' AND t.status <> 'Maintenance'
               AND (b.building_id IS NULL OR b.status <> 'Maintenance')
               AND r.archived_at IS NULL AND t.archived_at IS NULL AND r.resort_id = :rid
               AND r.room_id NOT IN (" . OVERLAP_SQL . ")";
    $params = ['d_in' => $in, 'd_out' => $out, 'rid' => resort_id()];
    if ($typeId !== null) {
        $sql .= ' AND r.room_type_id = :type';
        $params['type'] = $typeId;
    }
    $stmt = $pdo->prepare($sql . ' ORDER BY t.base_rate, r.room_number');
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function rooms_needed(int $guests, int $maxOccupancy): int
{
    return max(1, (int)ceil($guests / max(1, $maxOccupancy)));
}

function new_booking_ref(PDO $pdo): string
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $check = $pdo->prepare('SELECT COUNT(*) FROM reservation WHERE booking_ref = ?');
    do {
        $ref = '';
        for ($i = 0; $i < 8; $i++) {
            $ref .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        $check->execute([$ref]);
    } while ((int)$check->fetchColumn() > 0);
    return $ref;
}

// ---------- Whole resort / whole building / whole pool / single cottage ----------
const BOOKING_SCOPES = ['Rooms' => 'Rooms', 'Cottage' => 'Cottage', 'Building' => 'Entire building', 'Pool' => 'Entire pool', 'Resort' => 'Entire resort'];

/** Entrance fees per adult and child from price_item (category = 'Entrance fee'). */
function resort_entrance_rates(PDO $pdo, int $resortId): array
{
    $stmt = $pdo->prepare("SELECT item_name, price FROM price_item WHERE resort_id = ? AND category = 'Entrance fee' AND archived_at IS NULL ORDER BY sort_order, price_item_id");
    $stmt->execute([$resortId]);
    $adult = 0.0;
    $child = 0.0;
    foreach ($stmt->fetchAll() as $row) {
        $name = strtolower((string)$row['item_name']);
        if ($adult === 0.0 && str_contains($name, 'adult')) {
            $adult = (float)$row['price'];
        } elseif ($child === 0.0 && str_contains($name, 'child')) {
            $child = (float)$row['price'];
        }
    }
    return ['adult' => $adult, 'child' => $child];
}

/** Calculate total entrance fees for arriving guests on a cottage visit. */
function cottage_entrance_total(PDO $pdo, int $resortId, int $adults, int $children): array
{
    $rates = resort_entrance_rates($pdo, $resortId);
    $total = round($rates['adult'] * max(0, $adults) + $rates['child'] * max(0, $children), 2);
    return ['adult_rate' => $rates['adult'], 'child_rate' => $rates['child'], 'total' => $total];
}

/** All day-use cottages of the current resort with live availability for $visitDate (YYYY-MM-DD). */
function cottage_availability(PDO $pdo, string $visitDate, ?int $cottageId = null): array
{
    $rid = resort_id();
    $sql = "SELECT p.price_item_id, p.item_name, p.note, p.price, p.unit, p.status,
                   COALESCE(p.max_guests, 15) AS max_guests,
                   COALESCE(p.quantity_available, 5) AS quantity_available,
                   COALESCE((
                     SELECT SUM(rc.quantity)
                       FROM reservation_cottage rc
                       JOIN reservation v ON v.reservation_id = rc.reservation_id
                      WHERE rc.price_item_id = p.price_item_id
                        AND v.status <> 'Cancelled'
                        AND v.check_in_date <= :d1 AND v.check_out_date > :d2
                   ), 0) AS booked
              FROM price_item p
             WHERE p.resort_id = :rid
               AND p.category = 'Cottage (day use)'
               AND p.archived_at IS NULL";
    $params = ['d1' => $visitDate, 'd2' => $visitDate, 'rid' => $rid];
    if ($cottageId !== null) {
        $sql .= ' AND p.price_item_id = :cid';
        $params['cid'] = $cottageId;
    } else {
        $sql .= " AND p.status <> 'Maintenance'";
    }
    $sql .= ' ORDER BY p.sort_order, p.price, p.item_name';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
    foreach ($rows as &$r) {
        $r['max_guests']         = max(1, (int)$r['max_guests']);
        $r['quantity_available'] = max(1, (int)$r['quantity_available']);
        $r['booked']             = (int)$r['booked'];
        $r['free']               = (($r['status'] ?? 'Active') === 'Maintenance') ? 0 : max(0, $r['quantity_available'] - $r['booked']);
    }
    unset($r);
    return $rows;
}

/** Lookup a single cottage and whether at least 1 unit is free on $visitDate. */
function cottage_target(PDO $pdo, int $cottageId, string $visitDate): ?array
{
    $rows = cottage_availability($pdo, $visitDate, $cottageId);
    if (!$rows) {
        return null;
    }
    $c = $rows[0];
    return [
        'scope'    => 'Cottage',
        'id'       => (int)$c['price_item_id'],
        'name'     => (string)$c['item_name'],
        'note'     => (string)($c['note'] ?? ''),
        'rate'     => (float)$c['price'],
        'unit'     => (string)$c['unit'],
        'capacity' => (int)$c['max_guests'],
        'free_qty' => (int)$c['free'],
        'free'     => (int)$c['free'] > 0 && (($c['status'] ?? 'Active') !== 'Maintenance'),
        'why'      => (($c['status'] ?? 'Active') === 'Maintenance') ? 'Currently suspended / under maintenance.' : ((int)$c['free'] > 0 ? '' : 'Fully booked for this date.'),
    ];
}

/** Room ids and pool ids that are already taken for the stay (any resort: ids are unique). */
function busy_ids(PDO $pdo, string $in, string $out): array
{
    $p = ['d_in' => $in, 'd_out' => $out];
    $stmt = $pdo->prepare(OVERLAP_SQL);
    $stmt->execute($p);
    $rooms = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    $stmt = $pdo->prepare("SELECT rp.pool_id FROM reservation_pool rp JOIN reservation v ON v.reservation_id = rp.reservation_id
                            WHERE v.status <> 'Cancelled' AND v.check_in_date < :d_out AND v.check_out_date > :d_in");
    $stmt->execute($p);
    $pools = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    $stmt = $pdo->prepare("SELECT DISTINCT building_id FROM reservation
                            WHERE building_id IS NOT NULL AND status <> 'Cancelled'
                              AND check_in_date < :d_out AND check_out_date > :d_in");
    $stmt->execute($p);
    $buildings = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    return ['rooms' => $rooms, 'pools' => $pools, 'buildings' => $buildings];
}

/**
 * What a whole-resort, whole-building or whole-pool booking would take, and whether it is free.
 * Returns ['scope','id','name','rooms'=>[room rows],'pools'=>[pool rows],'rate'(per night),'capacity','free'(bool),'why'(string)]
 * or null when the target does not exist in this resort.
 */
function exclusive_target(PDO $pdo, string $scope, int $id, string $in, string $out): ?array
{
    $rid = resort_id();
    $busy = busy_ids($pdo, $in, $out);
    $roomStmt = fn(string $extra, array $args) => (function () use ($pdo, $rid, $extra, $args) {
        $st = $pdo->prepare("SELECT r.room_id, r.room_number, r.floor, r.building_id, r.room_type_id,
                                    t.type_name, t.description AS type_description, t.max_occupancy, t.base_rate,
                                    b.name AS building_name
                               FROM room r
                               JOIN room_type t ON t.room_type_id = r.room_type_id
                               LEFT JOIN building b ON b.building_id = r.building_id
                              WHERE r.resort_id = ? AND r.status <> 'Maintenance' AND t.status <> 'Maintenance' AND (b.building_id IS NULL OR b.status <> 'Maintenance') AND r.archived_at IS NULL AND t.archived_at IS NULL $extra ORDER BY r.room_id");
        $st->execute(array_merge([$rid], $args));
        return $st->fetchAll();
    })();
    $poolStmt = function (string $extra, array $args) use ($pdo, $rid) {
        $st = $pdo->prepare("SELECT * FROM pool WHERE resort_id = ? AND archived_at IS NULL $extra ORDER BY pool_id");
        $st->execute(array_merge([$rid], $args));
        return $st->fetchAll();
    };
    // Rooms under maintenance are not sold or counted, but a whole-building/resort booking still holds them so nobody else can book them mid-stay.
    $holdStmt = function (string $extra, array $args) use ($pdo, $rid) {
        $st = $pdo->prepare("SELECT room_id FROM room WHERE resort_id = ? AND status = 'Maintenance' AND archived_at IS NULL $extra ORDER BY room_id");
        $st->execute(array_merge([$rid], $args));
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    };
    $t = ['scope' => $scope, 'id' => $id, 'name' => '', 'rooms' => [], 'hold' => [], 'pools' => [], 'buildings' => [], 'cottages' => [], 'rate' => 0.0, 'capacity' => 0, 'free' => false, 'why' => '', 'info' => '', 'photo' => ''];

    if ($scope === 'Building') {
        $st = $pdo->prepare('SELECT * FROM building WHERE building_id = ? AND resort_id = ? AND archived_at IS NULL');
        $st->execute([$id, $rid]);
        $b = $st->fetch();
        if (!$b) { return null; }
        if (($b['status'] ?? 'Active') === 'Maintenance') {
            $t['name'] = $b['name'];
            $t['why']  = 'This building is currently suspended / under maintenance.';
            return $t;
        }
        $t['name']           = $b['name'];
        $t['structure_type'] = (string)($b['structure_type'] ?? 'Building');
        $t['is_single_unit'] = ($b['booking_mode'] ?? 'multi_room') === 'single_unit';
        $t['info']           = (string)$b['description'];
        $t['photo']          = exclusive_photo_url($b['photo'] ?? null);
        $t['rooms']          = $t['is_single_unit'] ? [] : $roomStmt('AND r.building_id = ?', [$id]);
        $t['hold']           = $holdStmt('AND building_id = ?', [$id]);
        $t['rate']           = (float)($b['exclusive_rate'] ?? 0);
        if (!$t['is_single_unit'] && $t['rate'] <= 0) {
            $t['rate'] = (float)array_sum(array_column($t['rooms'], 'base_rate'));
        }
        if ($t['is_single_unit']) {
            $t['capacity'] = max(1, (int)($b['max_guests'] ?? 4));
        }
    } elseif ($scope === 'Pool') {
        $rows = $poolStmt('AND pool_id = ?', [$id]);
        if (!$rows || (float)($rows[0]['rate_per_day'] ?? 0) <= 0) { return null; }   // no price = the pool isn't offered whole
        if (($rows[0]['status'] ?? 'Active') === 'Maintenance') {
            $t['name'] = $rows[0]['name'];
            $t['why']  = 'This pool is currently suspended / under maintenance.';
            return $t;
        }
        $t['name']     = $rows[0]['name'];
        $t['info']     = (string)$rows[0]['description'];
        $t['photo']    = exclusive_photo_url($rows[0]['photo'] ?? null);
        $t['pools']    = $rows;
        $t['rate']     = (float)$rows[0]['rate_per_day'];
        $t['capacity'] = (int)$rows[0]['max_guests'];
    } elseif ($scope === 'Resort') {
        $st = $pdo->prepare('SELECT * FROM resort WHERE resort_id = ?');
        $st->execute([$rid]);
        $r = $st->fetch();
        if (!$r) { return null; }
        $bSt = $pdo->prepare('SELECT * FROM building WHERE resort_id = ? AND archived_at IS NULL ORDER BY name');
        $bSt->execute([$rid]);
        $t['name']      = $r['name'];
        $t['photo']     = exclusive_photo_url($r['hero_image'] ?? null);
        $t['rooms']     = $roomStmt('', []);
        $t['hold']      = $holdStmt('', []);
        $t['pools']     = $poolStmt('', []);
        $t['buildings'] = $bSt->fetchAll();
        $t['cottages']  = cottage_availability($pdo, $in);
        $t['rate']      = (float)($r['exclusive_rate'] ?? 0);
        if ($t['rate'] <= 0) { $t['rate'] = (float)array_sum(array_column($t['rooms'], 'base_rate')); }
        $t['info']      = 'Every room, cottage and pool, for your group only.';
    } else {
        return null;
    }
    if ($scope !== 'Pool' && empty($t['is_single_unit'])) {
        $t['capacity'] = (int)array_sum(array_column($t['rooms'], 'max_occupancy'));
    }
    if (!empty($t['is_single_unit'])) {
        if ($t['rate'] <= 0) {
            $t['why'] = 'No nightly rate set yet.';
            return $t;
        }
        if (in_array($id, $busy['buildings'] ?? [], true)) {
            $t['why'] = 'Already booked for those dates.';
        } else {
            $t['free'] = true;
        }
        return $t;
    }
    if ($scope !== 'Pool' && !$t['rooms']) {
        $t['why'] = 'Nothing here can be booked right now.';
        return $t;
    }
    $roomBusy = array_intersect(array_column($t['rooms'], 'room_id'), $busy['rooms']);
    $poolBusy = array_intersect(array_column($t['pools'], 'pool_id'), $busy['pools']);
    if ($scope === 'Pool' && $poolBusy) {
        $t['why'] = 'Already booked for those dates.';
    } elseif ($roomBusy || $poolBusy) {
        $t['why'] = $scope === 'Resort'
            ? 'Some rooms or pools are already booked for those dates.'
            : 'Some rooms in it are already booked for those dates.';
    } else {
        $t['free'] = true;
    }
    return $t;
}

/** Every whole-resort / whole-building / whole-pool option for the stay, for the booking pages. */
function exclusive_options(PDO $pdo, string $in, string $out): array
{
    $rid = resort_id();
    $opts = ['Resort' => null, 'Building' => [], 'Pool' => []];
    $opts['Resort'] = exclusive_target($pdo, 'Resort', $rid, $in, $out);
    $st = $pdo->prepare('SELECT building_id FROM building WHERE resort_id = ? AND archived_at IS NULL ORDER BY name');
    $st->execute([$rid]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $bid) {
        $t = exclusive_target($pdo, 'Building', (int)$bid, $in, $out);
        if ($t && ($t['rooms'] || !empty($t['is_single_unit']))) { $opts['Building'][] = $t; }
    }
    $st = $pdo->prepare('SELECT pool_id FROM pool WHERE resort_id = ? AND archived_at IS NULL ORDER BY name');
    $st->execute([$rid]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $pid) {
        $t = exclusive_target($pdo, 'Pool', (int)$pid, $in, $out);
        if ($t) { $opts['Pool'][] = $t; }
    }
    return $opts;
}

/** Find the next available check-in / check-out date pair for a stay length (searches up to 60 days ahead). */
function next_vacant_dates(PDO $pdo, string $scope, int $id, string $fromIn, int $nights, int $needRooms = 1): ?array
{
    $nights = max(1, $nights);
    $start  = max(today(), $fromIn);
    for ($d = 1; $d <= 60; $d++) {
        $candIn  = add_days($start, $d);
        $candOut = add_days($candIn, $nights);
        if ($scope === 'room_type') {
            if (count(available_rooms($pdo, $candIn, $candOut, $id)) >= max(1, $needRooms)) {
                return ['in' => $candIn, 'out' => $candOut];
            }
        } else {
            $t = exclusive_target($pdo, $scope, $id, $candIn, $candOut);
            if ($t && !empty($t['free'])) {
                return ['in' => $candIn, 'out' => $candOut];
            }
        }
    }
    return null;
}

/** Write the room and pool lines of an exclusive booking. A flat nightly price is split across the rooms (cents balanced). */
function save_exclusive_lines(PDO $pdo, int $reservationId, array $t): void
{
    if ($t['rooms']) {
        $n = count($t['rooms']);
        $each = floor($t['rate'] / $n * 100) / 100;
        $last = round($t['rate'] - $each * ($n - 1), 2);
        $ins = $pdo->prepare('INSERT INTO reservation_room (reservation_id, room_id, rate_applied) VALUES (?, ?, ?)');
        foreach ($t['rooms'] as $i => $room) {
            $ins->execute([$reservationId, $room['room_id'], $i === $n - 1 ? $last : $each]);
        }
    }
    foreach ($t['hold'] ?? [] as $roomId) {
        $pdo->prepare('INSERT INTO reservation_room (reservation_id, room_id, rate_applied) VALUES (?, ?, 0)')->execute([$reservationId, $roomId]);
    }
    if ($t['pools']) {
        $ins = $pdo->prepare('INSERT INTO reservation_pool (reservation_id, pool_id, rate_applied) VALUES (?, ?, ?)');
        foreach ($t['pools'] as $pool) {
            // A pool booking is priced by the pool; inside a resort booking the pool is included.
            $ins->execute([$reservationId, $pool['pool_id'], $t['scope'] === 'Pool' ? $t['rate'] : 0]);
        }
    }
}

/** Short text for what a reservation covers: "Cottage: Beach Cottage", "Entire resort", "Entire building: Main Building", "Entire pool: Main Pool", or "Rooms". */
function scope_label(array $res): string
{
    $s = (string)($res['booking_scope'] ?? 'Rooms');
    return match ($s) {
        'Cottage'  => 'Cottage' . (!empty($res['cottage_name']) ? ': ' . $res['cottage_name'] : ''),
        'Resort'   => 'Entire resort',
        'Building' => 'Entire building' . (!empty($res['building_name']) ? ': ' . $res['building_name'] : ''),
        'Pool'     => 'Entire pool' . (!empty($res['pool_name']) ? ': ' . $res['pool_name'] : ''),
        default    => 'Rooms',
    };
}

// ---------- Other guests staying on a reservation ----------
/** Guest types. Each person is only asked to pick a type, never an exact age (Philippine senior citizens are 60+). */
const GUEST_TYPES = ['Adult' => [18, 59], 'Senior' => [60, 120], 'Child' => [0, 17]];

/** The booker is an adult or a senior, never a child. Anything else becomes 'Adult'. */
function clean_booker_type(mixed $value): string
{
    return in_array($value, ['Adult', 'Senior'], true) ? $value : 'Adult';
}

/** Default type of each person besides the booker: adults-1 adults, then the children. */
function companion_slots(int $adults, int $children): array
{
    $slots = [];
    for ($i = 2; $i <= $adults; $i++) {
        $slots[] = 'Adult';
    }
    for ($i = 1; $i <= $children; $i++) {
        $slots[] = 'Child';
    }
    return $slots;
}

/**
 * Read and validate the other guests from posted form data (comp_type[], comp_first[], comp_middle[], comp_last[]).
 * Supports dynamically added/removed companion rows up to $maxGuests total party size (1 primary booker + up to $maxGuests - 1 companions).
 * The guest chooses each person's type (Adult, Senior or Child). No exact age is asked.
 * With $required every active companion row must have first & last name filled in; otherwise empty rows are skipped.
 * Returns [['type', 'first_name', 'middle_name', 'last_name'], ...]. Throws RuntimeException.
 */
function parse_companions(array $post, int $adults, int $children, bool $required = true, ?int $maxGuests = null): array
{
    $types  = array_values((array)($post['comp_type'] ?? []));
    $first  = array_values((array)($post['comp_first'] ?? []));
    $middle = array_values((array)($post['comp_middle'] ?? []));
    $last   = array_values((array)($post['comp_last'] ?? []));
    $postedCount = max(count($types), count($first), count($last));
    $slots  = companion_slots($adults, $children);
    // If comp_present flag is posted (or companion arrays were posted), use the posted row count; otherwise fall back to initial slot count.
    $hasDynamic = isset($post['comp_present']) || $postedCount > 0;
    $rowCount = $hasDynamic ? $postedCount : count($slots);
    if ($maxGuests !== null && $maxGuests >= 1 && $rowCount > $maxGuests - 1) {
        throw new RuntimeException('This booking allows up to ' . plural($maxGuests, 'guest') . ' in total.');
    }

    $out = [];
    for ($i = 0; $i < $rowCount; $i++) {
        $label = 'Guest ' . ($i + 2) . ' (Companion ' . ($i + 1) . ')';
        $defaultType = $slots[$i] ?? 'Adult';
        $type  = (string)($types[$i] ?? $defaultType);
        if (!isset(GUEST_TYPES[$type])) {
            throw new RuntimeException("Choose adult, senior or child for $label.");
        }
        $f = trim((string)($first[$i] ?? ''));
        $m = trim((string)($middle[$i] ?? ''));
        $l = trim((string)($last[$i] ?? ''));
        if (!$required && $f === '' && $l === '') {
            continue;
        }
        if ($f === '' || $l === '' || mb_strlen($f) > 60 || mb_strlen($l) > 60 || mb_strlen($m) > 60) {
            throw new RuntimeException("Enter the full name (first and last name) of $label.");
        }
        $out[] = ['type' => $type, 'first_name' => $f, 'middle_name' => $m, 'last_name' => $l];
    }
    return $out;
}

/** How many of each type are in the party: ['Adult' => n, 'Senior' => n, 'Child' => n]. */
function type_counts(string $bookerType, array $companions): array
{
    $c = ['Adult' => 0, 'Senior' => 0, 'Child' => 0];
    $c[clean_booker_type($bookerType)]++;
    foreach ($companions as $p) {
        if (isset($c[$p['type'] ?? $p['guest_type'] ?? ''])) {
            $c[$p['type'] ?? $p['guest_type']]++;
        }
    }
    return $c;
}

/**
 * num_adults / num_children for the reservation. Seniors count as adults.
 * When companions are provided (or dynamically adjusted), derive the counts from the booker + companions;
 * otherwise keep the fallback $adults / $children when $allowResize is false.
 */
function party_counts(string $bookerType, array $companions, int $adults, int $children, bool $allowResize = true): array
{
    if (!$allowResize && count($companions) !== $adults + $children - 1) {
        return [$adults, $children];
    }
    $c = type_counts($bookerType, $companions);
    return [max(1, $c['Adult'] + $c['Senior']), max(0, $c['Child'])];
}

/** Party text for a reservation row ($res needs num_adults, num_children, num_guests, booker_type) and its companions. */
function party_text(array $res, array $companions): string
{
    if (count($companions) + 1 === (int)$res['num_guests']) {
        return party_summary(type_counts((string)($res['booker_type'] ?? 'Adult'), $companions));
    }
    return party_summary(['Adult' => (int)$res['num_adults'], 'Senior' => 0, 'Child' => (int)$res['num_children']]);
}

/** "2 adults, 1 senior, 1 child" */
function party_summary(array $counts): string
{
    $parts = [];
    foreach (['Adult' => ['adult', 'adults'], 'Senior' => ['senior', 'seniors'], 'Child' => ['child', 'children']] as $t => [$one, $many]) {
        if ($counts[$t] > 0) {
            $parts[] = plural($counts[$t], $one, $many);
        }
    }
    return implode(', ', $parts);
}

function save_companions(PDO $pdo, int $reservationId, array $list): void
{
    // No age is collected. The age column is optional (database/upgrade_no_age.sql); an older table that
    // still requires it gets 0 so bookings keep working until the upgrade is run.
    $ins = $pdo->prepare('INSERT INTO reservation_companion (reservation_id, guest_type, first_name, middle_name, last_name) VALUES (?, ?, ?, ?, ?)');
    $old = null;
    foreach ($list as $c) {
        $mid = trim((string)($c['middle_name'] ?? ''));
        $midVal = $mid !== '' ? $mid : null;
        try {
            $ins->execute([$reservationId, $c['type'], $c['first_name'], $midVal, $c['last_name']]);
        } catch (PDOException $e) {
            $old ??= $pdo->prepare('INSERT INTO reservation_companion (reservation_id, guest_type, first_name, last_name, age) VALUES (?, ?, ?, ?, 0)');
            $old->execute([$reservationId, $c['type'], $c['first_name'], $c['last_name']]);
        }
    }
}

function load_companions(PDO $pdo, int $reservationId): array
{
    try {
        $stmt = $pdo->prepare('SELECT guest_type, first_name, middle_name, last_name FROM reservation_companion
                                WHERE reservation_id = ? ORDER BY companion_id');
        $stmt->execute([$reservationId]);
        return $stmt->fetchAll();
    } catch (PDOException $e) {
        return [];   // table not created yet (run database/upgrade_companions.sql)
    }
}

/** Turn parsed companions back into form values (used to refill the form). */
function companion_values(array $companions): array
{
    return array_map(fn($c) => [
        'type'        => $c['type'] ?? $c['guest_type'] ?? 'Adult',
        'first_name'  => (string)($c['first_name'] ?? ''),
        'middle_name' => (string)($c['middle_name'] ?? ''),
        'last_name'   => (string)($c['last_name'] ?? ''),
    ], $companions);
}

/** "I am an: Adult / Senior citizen" choice for the person making the booking. */
function booker_type_field(string $value = 'Adult', string $label = 'You are'): string
{
    $value = clean_booker_type($value);
    return '<label><span>' . h($label) . '</span><select name="booker_type">'
         . '<option value="Adult"' . ($value === 'Adult' ? ' selected' : '') . '>Adult (18 to 59)</option>'
         . '<option value="Senior"' . ($value === 'Senior' ? ' selected' : '') . '>Senior citizen (60+)</option>'
         . '</select></label>';
}

/**
 * Form rows for the other guests (companions): for each person a type (adult, senior or child), last name, first name, and optional middle name.
 * Includes "+ Add another guest" and "Remove" buttons so the user or staff can dynamically add/remove companions up to $maxGuests total guests.
 * $values = previously entered rows (type, first_name, middle_name, last_name), in slot order.
 */
function companion_fields(int $adults, int $children, array $values = [], bool $required = true, string $ns = '', int $maxGuests = 0): string
{
    $slots = companion_slots($adults, $children);
    if (count($values) > count($slots)) {
        for ($k = count($slots); $k < count($values); $k++) {
            $slots[] = $values[$k]['type'] ?? 'Adult';
        }
    }
    $initTotal = 1 + count($slots);
    $maxTotal  = $maxGuests > 0 ? max($initTotal, $maxGuests) : max($initTotal, 15);
    $maxComps  = max(0, $maxTotal - 1);
    $req       = $required ? ' required' : '';
    $presName  = $ns === '' ? 'comp_present' : $ns . '[comp_present]';
    // $ns = '' keeps the plain names (comp_type[0]); a namespace such as stay[ab12] gives stay[ab12][comp_type][0], so one page can hold several stays.
    $name = fn(string $field, string|int $i): string => $ns === '' ? $field . '[' . $i . ']' : $ns . '[' . $field . '][' . $i . ']';

    $renderRow = function (int|string $idx, int|string $guestNo, int|string $compNo, string $type, array $v) use ($name, $req): string {
        $opts = '';
        foreach (array_keys(GUEST_TYPES) as $t) {
            $opts .= '<option value="' . $t . '"' . ($t === $type ? ' selected' : '') . '>'
                   . ($t === 'Senior' ? 'Senior (60+)' : ($t === 'Child' ? 'Child (0–17)' : 'Adult (18–59)')) . '</option>';
        }
        return '<fieldset class="companion" data-comp-row>'
             . '<legend><span data-comp-legend>Guest ' . h((string)$guestNo) . ' · Companion ' . h((string)$compNo) . '</span> '
             . '<button type="button" class="link-btn comp-remove-btn" data-comp-remove aria-label="Remove guest" style="margin-left:8px;font-size:11.5px;color:#b91c1c;text-transform:none;letter-spacing:0">Remove</button></legend>'
             . '<div class="grid-form">'
             . '<label><span>Type</span><select name="' . h($name('comp_type', $idx)) . '" data-field="comp_type" class="comp-type">' . $opts . '</select></label>'
             . '<label><span>Last name</span><input name="' . h($name('comp_last', $idx)) . '" data-field="comp_last" value="' . h((string)($v['last_name'] ?? '')) . '" placeholder="Last name" maxlength="60"' . $req . '></label>'
             . '<label><span>First name</span><input name="' . h($name('comp_first', $idx)) . '" data-field="comp_first" value="' . h((string)($v['first_name'] ?? '')) . '" placeholder="First name" maxlength="60"' . $req . '></label>'
             . '<label><span>Middle name <small class="muted">(optional)</small></span><input name="' . h($name('comp_middle', $idx)) . '" data-field="comp_middle" value="' . h((string)($v['middle_name'] ?? '')) . '" placeholder="Middle name" maxlength="60"></label>'
             . '</div></fieldset>';
    };

    $html = '<div class="companion-manager" data-companion-manager data-max-guests="' . $maxTotal . '" data-ns="' . h($ns) . '" data-required="' . ($required ? '1' : '0') . '">'
          . '<input type="hidden" name="' . h($presName) . '" value="1">'
          . '<div class="comp-head" style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;margin:14px 0 8px">'
          . '<h2 style="margin:0;font-size:15px">Other guests / Companions <small class="muted">(<span data-comp-count>' . count($slots) . '</span> companion' . (count($slots) === 1 ? '' : 's') . ' · <span data-total-guests>' . (1 + count($slots)) . '</span> of ' . $maxTotal . ' max guests)</small></h2>'
          . '<button type="button" class="btn sm" data-comp-add' . (count($slots) >= $maxComps ? ' hidden' : '') . '>+ Add another guest</button>'
          . '</div>'
          . '<div class="companions" data-comp-list>';

    foreach ($slots as $i => $defaultType) {
        $v    = $values[$i] ?? [];
        $type = isset(GUEST_TYPES[$v['type'] ?? '']) ? $v['type'] : $defaultType;
        $html .= $renderRow($i, $i + 2, $i + 1, $type, $v);
    }

    $html .= '</div>'
          . '<p class="muted" data-comp-empty style="margin:4px 0 8px;font-size:13px"' . (count($slots) > 0 ? ' hidden' : '') . '>Only the primary guest is currently listed. Click <strong>+ Add another guest</strong> to add companions (up to ' . $maxTotal . ' total guests).</p>'
          . '<template data-comp-template>' . $renderRow('__IDX__', '__GNO__', '__CNO__', 'Adult', []) . '</template>'
          . '</div>';
    return $html;
}

/**
 * Create an online booking: picks free rooms of the chosen type automatically.
 * $d keys: type_id, rooms, check_in, check_out, adults, children, first_name, last_name,
 *          email, phone, address, requests, services (service_id => qty)
 * Returns ['id' => int, 'ref' => string]. Throws RuntimeException with a guest-friendly message.
 */
function create_online_booking(PDO $pdo, array $d): array
{
    try {
        // READ COMMITTED: after waiting for a lock we must see what the other booking just saved.
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $pdo->beginTransaction();
        $made = create_booking_rows($pdo, $d);
        $pdo->commit();
        return $made;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($e instanceof RuntimeException) {
            throw $e;
        }
        error_log('[resort] booking failed: ' . $e);
        throw new RuntimeException('Something went wrong while saving your booking. Please try again.');
    }
}

/**
 * The work of create_online_booking(), WITHOUT starting or ending the transaction, so a trip can create
 * several bookings (at different resorts) inside one transaction: either every stay is booked or none.
 * The caller starts the transaction and must have called resort_apply() for the resort being booked.
 */
function create_booking_rows(PDO $pdo, array $d): array
{
    global $config;

    $scope = (string)($d['scope'] ?? 'Rooms');
    if (!isset(BOOKING_SCOPES[$scope])) {
        throw new RuntimeException('Choose what you want to book.');
    }
    $isCottage = $scope === 'Cottage';
    $exclusive = in_array($scope, ['Building', 'Pool', 'Resort'], true);
    $rooms  = (int)($d['rooms'] ?? 1);
    $guests = $d['adults'] + $d['children'];
    $target = null;
    $cottage = null;
    $cottageEntrance = 0.0;
    $buildingId = null;
    if ($isCottage) {
        $d['check_out'] = add_days($d['check_in'], 1);
    }
    if (!$exclusive && !$isCottage && ($rooms < 1 || $rooms > $config['max_rooms_per_booking'])) {
        throw new RuntimeException('You can book 1 to ' . (int)$config['max_rooms_per_booking'] . ' rooms at a time.');
    }
    $errors = validate_stay($d['check_in'], $d['check_out'], $d['adults'], $d['children'], ($exclusive || $isCottage) ? 5000 : null);
    if ($errors) {
        throw new RuntimeException($errors[0]);
    }

    {
        if ($isCottage) {
            $targetId = (int)($d['target_id'] ?? 0);
            // Lock this cottage's price_item row so two guests racing for the last cottage get one winner.
            $lock = $pdo->prepare("SELECT price_item_id FROM price_item WHERE price_item_id = ? AND resort_id = ? AND category = 'Cottage (day use)' FOR UPDATE");
            $lock->execute([$targetId, resort_id()]);
            if (!$lock->fetchColumn()) {
                throw new RuntimeException('That cottage isn’t available any more. Please search again.');
            }
            $cottage = cottage_target($pdo, $targetId, $d['check_in']);
            if (!$cottage || !$cottage['free']) {
                throw new RuntimeException('Sorry, that cottage is fully booked for your date. Pick another cottage or date.');
            }
            if ($guests > $cottage['capacity']) {
                throw new RuntimeException('This cottage holds up to ' . plural($cottage['capacity'], 'guest') . '. Reduce guests or pick a larger cottage.');
            }
            $cottageEntrance = cottage_entrance_total($pdo, resort_id(), (int)$d['adults'], (int)$d['children'])['total'];
        } elseif ($exclusive) {
            // Lock every room (and pool) this booking touches, in a fixed order, then check again.
            $rid = resort_id();
            $targetId = (int)($d['target_id'] ?? 0);
            $pre = exclusive_target($pdo, $scope, $targetId, $d['check_in'], $d['check_out']);
            if (!$pre) {
                throw new RuntimeException('That option isn’t available any more. Please search again.');
            }
            if ($pre['rooms']) {
                $ids = array_merge(array_column($pre['rooms'], 'room_id'), $pre['hold'] ?? []);
                $pdo->query('SELECT room_id FROM room WHERE room_id IN (' . implode(',', array_map('intval', $ids)) . ') ORDER BY room_id FOR UPDATE')->fetchAll();
            }
            if ($pre['pools']) {
                $ids = array_column($pre['pools'], 'pool_id');
                $pdo->query('SELECT pool_id FROM pool WHERE pool_id IN (' . implode(',', array_map('intval', $ids)) . ') ORDER BY pool_id FOR UPDATE')->fetchAll();
            }
            $target = exclusive_target($pdo, $scope, $targetId, $d['check_in'], $d['check_out']);
            if (!$target || !$target['free']) {
                throw new RuntimeException('Sorry, that was just taken for your dates. Please search again.');
            }
            $errors = validate_stay($d['check_in'], $d['check_out'], $d['adults'], $d['children'], $target['capacity']);
            if ($errors) {
                throw new RuntimeException($errors[0]);
            }
            $buildingId = $scope === 'Building' ? $targetId : null;
        } else {
            $stmt = $pdo->prepare('SELECT * FROM room_type WHERE room_type_id = ? AND resort_id = ?');
            $stmt->execute([$d['type_id'], resort_id()]);
            $type = $stmt->fetch();
            if (!$type) {
                throw new RuntimeException('That room type isn’t available any more. Please search again.');
            }
            if ($rooms * (int)$type['max_occupancy'] < $guests) {
                throw new RuntimeException('Your group of ' . $guests . ' needs more space. Add rooms or choose a bigger room type.');
            }

            // Lock this type's rooms so two guests can't take the same room at once.
            $lock = $pdo->prepare("SELECT room_id FROM room WHERE room_type_id = ? AND status <> 'Maintenance' ORDER BY room_id FOR UPDATE");
            $lock->execute([$d['type_id']]);
            $lock->fetchAll();
            $free = available_rooms($pdo, $d['check_in'], $d['check_out'], (int)$d['type_id']);
            if (count($free) < $rooms) {
                throw new RuntimeException(count($free) === 0
                    ? 'Sorry, that room type was just taken for your dates. Please search again.'
                    : 'Only ' . plural(count($free), 'room') . ' of that type left for your dates. Lower the number of rooms or search again.');
            }
        }

        // Guest record: reuse by email, fill in blanks.
        $requests = trim((string)($d['requests'] ?? ''));
        $midVal = trim((string)($d['middle_name'] ?? ''));
        $midVal = $midVal !== '' ? $midVal : null;
        $stmt = $pdo->prepare('SELECT guest_id, first_name, middle_name, last_name, phone, address FROM guest WHERE email = ?');
        $stmt->execute([$d['email']]);
        $guest = $stmt->fetch();
        if ($guest) {
            $guestId = (int)$guest['guest_id'];
            // Requests nobody has confirmed yet hold rooms: stop one email from tying up the whole resort.
            $open = $pdo->prepare("SELECT COUNT(*) FROM reservation WHERE guest_id = ? AND resort_id = ? AND source = 'Online' AND status = 'Pending' AND check_out_date >= ?");
            $open->execute([$guestId, resort_id(), today()]);
            if ((int)$open->fetchColumn() >= 5) {
                throw new RuntimeException('You already have 5 booking requests waiting for confirmation. Please wait for the resort to confirm them, or cancel one first.');
            }
            // Same email, different name (for example a family sharing one address): keep the name on the booking.
            if (mb_strtolower($guest['first_name'] . ' ' . $guest['last_name']) !== mb_strtolower($d['first_name'] . ' ' . $d['last_name'])) {
                $requests = mb_substr('Booked under the name ' . format_full_name($d['first_name'], $midVal, $d['last_name']) . '. ' . $requests, 0, 500);
            }
            if (empty($guest['phone']) || empty($guest['address']) || ($midVal !== null && empty($guest['middle_name']))) {
                $pdo->prepare('UPDATE guest SET middle_name = COALESCE(middle_name, ?), phone = COALESCE(phone, ?), address = COALESCE(address, ?) WHERE guest_id = ?')
                    ->execute([$midVal, $d['phone'] ?: null, $d['address'] ?: null, $guestId]);
            }
        } else {
            $pdo->prepare('INSERT INTO guest (first_name, middle_name, last_name, email, phone, address) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$d['first_name'], $midVal, $d['last_name'], $d['email'], $d['phone'] ?: null, $d['address'] ?: null]);
            $guestId = (int)$pdo->lastInsertId();
        }

        $ref = new_booking_ref($pdo);
        $bookerType = clean_booker_type($d['booker_type'] ?? 'Adult');
        [$numAdults, $numChildren] = party_counts($bookerType, $d['companions'] ?? [], $d['adults'], $d['children']);
        $pdo->prepare(
            "INSERT INTO reservation (resort_id, booking_ref, guest_id, staff_id, booking_date, check_in_date, check_out_date,
                                      num_adults, num_children, booker_type, special_requests, source, status, booking_scope, building_id)
             VALUES (?, ?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, 'Online', 'Pending', ?, ?)"
        )->execute([resort_id(), $ref, $guestId, today(), $d['check_in'], $d['check_out'], $numAdults, $numChildren, $bookerType, $requests ?: null, $scope, $buildingId]);
        $reservationId = (int)$pdo->lastInsertId();

        if ($isCottage) {
            $pdo->prepare(
                'INSERT INTO reservation_cottage (reservation_id, price_item_id, cottage_name, cottage_rate, entrance_total, quantity)
                 VALUES (?, ?, ?, ?, ?, 1)'
            )->execute([$reservationId, $cottage['id'], $cottage['name'], $cottage['rate'], $cottageEntrance]);
        } elseif ($exclusive) {
            save_exclusive_lines($pdo, $reservationId, $target);
        } else {
            $ins = $pdo->prepare('INSERT INTO reservation_room (reservation_id, room_id, rate_applied) VALUES (?, ?, ?)');
            foreach (array_slice($free, 0, $rooms) as $room) {
                $ins->execute([$reservationId, $room['room_id'], $type['base_rate']]);
            }
        }

        $price = $pdo->prepare('SELECT unit_price FROM service WHERE service_id = ? AND resort_id = ' . resort_id());
        $insSvc = $pdo->prepare(
            'INSERT INTO reservation_service (reservation_id, service_id, service_date, quantity, price_charged) VALUES (?, ?, ?, ?, ?)'
        );
        foreach ($d['services'] as $serviceId => $qty) {
            $qty = (int)$qty;
            if ($qty < 1) {
                continue;
            }
            $price->execute([(int)$serviceId]);
            $unit = $price->fetchColumn();
            if ($unit === false) {
                continue;
            }
            $insSvc->execute([$reservationId, (int)$serviceId, $d['check_in'], $qty, (float)$unit * $qty]);
        }

        save_companions($pdo, $reservationId, $d['companions'] ?? []);
        if (!empty($d['resort_voucher']) || !empty($d['platform_voucher'])) {
            apply_reservation_vouchers($pdo, $reservationId, $d['resort_voucher'] ?? null, $d['platform_voucher'] ?? null);
        }
        if (!empty($d['discount']) && is_array($d['discount'])) {
            apply_reservation_discount_data($pdo, $reservationId, $d['discount']);
        }
        recalc_total($pdo, $reservationId);

        // Snapshot required downpayment from the discounted total (including claimed Senior/PWD); reverts if counter ID check fails.
        $vDedStmt = $pdo->prepare('SELECT total_amount FROM reservation WHERE reservation_id = ?');
        $vDedStmt->execute([$reservationId]);
        $totalAmount = (float)($vDedStmt->fetchColumn() ?: 0.0);
        $payRules    = resort_payment_rules();
        $reqDp       = $payRules['enabled'] ? calc_downpayment($totalAmount, $payRules['downpayment_percent']) : 0.0;
        $pdo->prepare('UPDATE reservation SET required_downpayment = ? WHERE reservation_id = ?')
            ->execute([$reqDp, $reservationId]);

        if (empty($d['skip_notif'])) {
            $whatLabel = $isCottage
                ? ('Cottage: ' . $cottage['name'])
                : ($exclusive
                    ? scope_label(['booking_scope' => $scope, 'building_name' => $target['name'] ?? '', 'pool_name' => $target['name'] ?? ''])
                    : ($type['type_name'] . ' × ' . $rooms));
            $gName = trim($d['first_name'] . ' ' . $d['last_name']);
            $datesLabel = $isCottage
                ? date('M j', strtotime($d['check_in']))
                : (date('M j', strtotime($d['check_in'])) . '–' . date('M j', strtotime($d['check_out'])));
            $vTags = [];
            if (!empty($d['resort_voucher']['code'])) {
                $vTags[] = 'Resort voucher ' . $d['resort_voucher']['code'];
            }
            if (!empty($d['platform_voucher']['code'])) {
                $vTags[] = 'Platform voucher ' . $d['platform_voucher']['code'];
            }
            if (!empty($d['discount']['type']) && $d['discount']['type'] !== 'none') {
                $vTags[] = 'Discount claim (' . ($d['discount']['label'] ?? $d['discount']['type']) . ')';
            }
            $discNotice = $vTags ? (' · ' . implode(' · ', $vTags)) : '';
            add_staff_notification(
                $pdo,
                resort_id(),
                $reservationId,
                'booking',
                ($isCottage ? 'New cottage booking · ' : 'New booking · ') . $ref,
                $gName . ' · ' . $whatLabel . ' (' . $datesLabel . ')' . $discNotice,
                'reservation_view.php?id=' . $reservationId
            );
        }

        return ['id' => $reservationId, 'ref' => $ref, 'total' => $totalAmount, 'required_downpayment' => $reqDp];
    }
}

// ---------- Over-the-Counter Discounts (RA 9994 Senior Citizen / PWD Pro-Rated + Special Offers — No ID Photo Upload) ----------
const STATUTORY_DISCOUNT_PERCENT = 20.0;

/** Active special discount offers created by Superadmin (resort_id IS NULL) or Resort Admin for $resortId and optional $stayDate. */
function active_special_discounts(PDO $pdo, int $resortId, ?string $stayDate = null): array
{
    try {
        $sql = 'SELECT * FROM resort_discount
                 WHERE is_active = 1 AND archived_at IS NULL
                   AND (resort_id IS NULL OR resort_id = :rid)';
        $params = ['rid' => $resortId];
        if ($stayDate !== null && valid_date($stayDate)) {
            $sql .= ' AND (start_date IS NULL OR start_date <= :d1) AND (end_date IS NULL OR end_date >= :d2)';
            $params['d1'] = $stayDate;
            $params['d2'] = $stayDate;
        }
        $sql .= ' ORDER BY resort_id IS NULL ASC, percent_off DESC, discount_id DESC';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Parse and validate a guest's over-the-counter discount claim on checkout.
 * No ID photo upload or ID number is collected online; staff/admin/superadmin verify over the counter and approve.
 * $choice: '' / 'none', 'Senior', 'PWD', or 'Special:<discount_id>'.
 */
function parse_discount_application(
    PDO $pdo,
    int $resortId,
    string $stayDate,
    string $choice,
    int $totalGuests = 1,
    int $claimedSeniorCount = 1
): array {
    $choice = trim($choice);
    if ($choice === '' || $choice === 'none') {
        return [
            'type'                       => null,
            'label'                      => null,
            'percent'                    => 0.0,
            'status'                     => null,
            'offer_id'                   => null,
            'has_senior_claim'           => 0,
            'claimed_senior_count'       => 0,
            'senior_verification_status' => null,
        ];
    }

    if ($choice === 'Senior' || $choice === 'PWD') {
        $claimed = max(1, min(max(1, $totalGuests), $claimedSeniorCount));
        $label = $choice === 'Senior'
            ? ('Senior Citizen Discount (' . plural($claimed, 'senior') . ' · 20% + VAT-exempt share)')
            : ('PWD Discount (' . plural($claimed, 'guest') . ' · 20% + VAT-exempt share)');
        return [
            'type'                       => $choice,
            'label'                      => $label,
            'percent'                    => STATUTORY_DISCOUNT_PERCENT,
            'status'                     => 'Pending',
            'offer_id'                   => null,
            'has_senior_claim'           => 1,
            'claimed_senior_count'       => $claimed,
            'senior_verification_status' => 'pending',
        ];
    }

    if (preg_match('/^Special:(\d+)$/', $choice)) {
        throw new RuntimeException('Special discount offers have been replaced by promo vouchers. Please use a voucher code instead.');
    }

    throw new RuntimeException('Please choose a valid discount option.');
}

/** Save parsed discount claim columns onto a reservation row (before recalc_total). Never stores any ID image or ID number. */
function apply_reservation_discount_data(PDO $pdo, int $reservationId, array $disc): void
{
    $pdo->prepare(
        'UPDATE reservation
            SET discount_type = ?,
                discount_label = ?,
                discount_percent = ?,
                discount_status = ?,
                discount_id_image = NULL,
                id_image_path = NULL,
                osca_or_gov_id_number = NULL,
                discount_offer_id = ?,
                has_senior_claim = ?,
                claimed_senior_count = ?,
                senior_verification_status = ?
          WHERE reservation_id = ?'
    )->execute([
        $disc['type'] ?? null,
        $disc['label'] ?? null,
        (float)($disc['percent'] ?? 0.0),
        $disc['status'] ?? null,
        $disc['offer_id'] ?? null,
        (int)($disc['has_senior_claim'] ?? 0),
        (int)($disc['claimed_senior_count'] ?? 0),
        $disc['senior_verification_status'] ?? null,
        $reservationId,
    ]);
}

/**
 * Staff, Resort Admin, or Superadmin approves or rejects a reservation's discount over the counter upon verifying.
 * No ID photo or ID number is stored.
 */
function staff_decide_discount(
    PDO $pdo,
    int $reservationId,
    array $staffMember,
    string $decision,
    string $note = '',
    array $overTheCounter = []
): array {
    $note = trim($note);
    if (mb_strlen($note) > 255) {
        throw new RuntimeException('Keep the discount note under 255 characters.');
    }
    $st = $pdo->prepare('SELECT * FROM reservation WHERE reservation_id = ?');
    $st->execute([$reservationId]);
    $res = $st->fetch();
    if (!$res) {
        throw new RuntimeException('Reservation not found.');
    }
    if (in_array($res['status'], ['Cancelled', 'Checked-out'], true)) {
        throw new RuntimeException('Cannot change discounts on a ' . strtolower($res['status']) . ' reservation.');
    }
    if (empty($res['discount_type']) && empty($res['has_senior_claim'])) {
        throw new RuntimeException('No discount has been applied to this reservation.');
    }

    $totalGuests   = max(1, (int)($res['num_guests'] ?? ((int)$res['num_adults'] + (int)$res['num_children'])));
    $isSeniorClaim = (int)($res['has_senior_claim'] ?? 0) === 1 || in_array($res['discount_type'], ['Senior', 'PWD'], true);
    $newStatus     = $decision === 'approve' ? 'Approved' : 'Rejected';
    $srStatus      = $decision === 'approve' ? 'verified' : 'rejected';
    $approverName  = trim((string)($staffMember['full_name'] ?? 'Staff'));

    $verifiedCount   = 0;
    $physicalPresent = 0;
    $overpayRes      = trim((string)($overTheCounter['overpayment_resolution'] ?? ($res['overpayment_resolution'] ?? '')));

    if ($isSeniorClaim && $decision === 'approve') {
        $physicalPresent = 1;
        $verifiedCount   = max(1, min($totalGuests, (int)($overTheCounter['verified_senior_count'] ?? ($res['claimed_senior_count'] ?: 1))));
    }

    $label = (string)($res['discount_label'] ?? '');
    if ($isSeniorClaim && $decision === 'approve') {
        $prefix = ($res['discount_type'] ?? 'Senior') === 'PWD' ? 'PWD Discount' : 'Senior Citizen Discount';
        $label  = $prefix . ' (' . plural($verifiedCount, ($res['discount_type'] ?? 'Senior') === 'PWD' ? 'guest' : 'senior') . ' verified · 20% + VAT-exempt share)';
    }

    $pdo->prepare(
        'UPDATE reservation
            SET discount_status = ?,
                discount_label = ?,
                discount_id_image = NULL,
                id_image_path = NULL,
                osca_or_gov_id_number = NULL,
                senior_verification_status = ?,
                verified_senior_count = ?,
                senior_physical_present = ?,
                overpayment_resolution = ?,
                discount_verified_at = NOW(),
                discount_verified_by = ?,
                discount_approver_name = ?,
                discount_note = ?
          WHERE reservation_id = ?'
    )->execute([
        $newStatus,
        $label !== '' ? $label : null,
        $isSeniorClaim ? $srStatus : null,
        $verifiedCount,
        $physicalPresent,
        $overpayRes !== '' ? $overpayRes : null,
        (int)($staffMember['staff_id'] ?? 0) ?: null,
        $approverName !== '' ? $approverName : null,
        $note !== '' ? $note : null,
        $reservationId,
    ]);

    recalc_total($pdo, $reservationId);

    $st->execute([$reservationId]);
    return $st->fetch() ?: $res;
}


// ---------- Resort Vouchers (Resort Admin) & Platform Vouchers (Superadmin Only) ----------

/** Clean and uppercase a voucher code. */
function normalize_voucher_code(string $raw): string
{
    return strtoupper(trim($raw));
}

/** Human-readable discount label for a voucher row, e.g. "15% off (max ₱500.00)" or "₱500.00 off". */
function voucher_value_label(array $v): string
{
    if (($v['discount_kind'] ?? 'percent') === 'fixed') {
        return money((float)$v['discount_value']) . ' off';
    }
    $pct = rtrim(rtrim(number_format((float)$v['discount_value'], 2, '.', ''), '0'), '.');
    $lbl = $pct . '% off';
    $cap = isset($v['max_discount']) && $v['max_discount'] !== null ? (float)$v['max_discount'] : 0.0;
    if ($cap > 0.004) {
        $lbl .= ' (max ' . money($cap) . ')';
    }
    return $lbl;
}

/** Human-readable eligibility requirement label for a voucher row, or '' when none. */
function voucher_requirement_label(array $v): string
{
    $type = (string)($v['req_type'] ?? 'none');
    if ($type === '' || $type === 'none') {
        return '';
    }
    $opMap = ['<' => '<', '<=' => '≤', '>' => '>', '>=' => '≥'];
    $op    = $opMap[(string)($v['req_operator'] ?? '>=')] ?? '≥';
    $val   = (float)($v['req_value'] ?? 0.0);
    if ($type === 'booking_count') {
        return 'Bookings ' . $op . ' ' . (int)round($val);
    }
    return 'Total spent ' . $op . ' ' . money($val);
}

/**
 * Compute a guest's historical spend and non-cancelled booking count for voucher eligibility.
 * Resort vouchers scope to $resortId; platform vouchers ($resortId === null) scope across all resorts.
 */
function guest_voucher_metrics(PDO $pdo, int $guestId, ?int $resortId = null, int $excludeReservationId = 0): array
{
    $out = ['total_spent' => 0.0, 'booking_count' => 0];
    if ($guestId <= 0) {
        return $out;
    }
    try {
        $where = "r.guest_id = ? AND r.status <> 'Cancelled' AND r.reservation_id <> ?";
        $params = [$guestId, $excludeReservationId];
        if ($resortId !== null && $resortId > 0) {
            $where .= ' AND r.resort_id = ?';
            $params[] = $resortId;
        }
        $cntSt = $pdo->prepare("SELECT COUNT(*) FROM reservation r WHERE {$where}");
        $cntSt->execute($params);
        $out['booking_count'] = (int)$cntSt->fetchColumn();

        $paySt = $pdo->prepare(
            "SELECT COALESCE(SUM(CASE p.payment_status WHEN 'Paid' THEN p.amount WHEN 'Refunded' THEN -p.amount ELSE 0 END), 0)
               FROM payment p
               JOIN reservation r ON r.reservation_id = p.reservation_id
              WHERE {$where}"
        );
        $paySt->execute($params);
        $out['total_spent'] = round((float)$paySt->fetchColumn(), 2);
    } catch (Throwable $e) {
        // Ignore if tables not ready
    }
    return $out;
}

/**
 * Evaluate whether $guestId satisfies a voucher's eligibility requirement (if any).
 * Returns ['ok' => bool, 'message' => string, 'actual' => float|int].
 */
function voucher_meets_requirement(PDO $pdo, array $v, int $guestId, int $excludeReservationId = 0): array
{
    $type = (string)($v['req_type'] ?? 'none');
    if ($type === '' || $type === 'none') {
        return ['ok' => true, 'message' => '', 'actual' => 0.0];
    }
    $code = (string)($v['code'] ?? '');
    if ($guestId <= 0) {
        return [
            'ok'      => false,
            'message' => 'Sign in to an eligible guest account to use voucher "' . $code . '".',
            'actual'  => 0.0,
        ];
    }
    $scopeResortId = !empty($v['resort_id']) ? (int)$v['resort_id'] : null;
    $metrics       = guest_voucher_metrics($pdo, $guestId, $scopeResortId, $excludeReservationId);
    $op            = (string)($v['req_operator'] ?? '>=');
    $target        = round((float)($v['req_value'] ?? 0.0), 2);
    $actual        = $type === 'booking_count'
        ? (float)$metrics['booking_count']
        : round((float)$metrics['total_spent'], 2);

    $ok = match ($op) {
        '<'     => $actual < $target,
        '<='    => $actual <= $target,
        '>'     => $actual > $target,
        '>='    => $actual >= $target,
        default => $actual >= $target,
    };
    if ($ok) {
        return ['ok' => true, 'message' => '', 'actual' => $actual];
    }

    $opWords = ['<' => 'less than', '<=' => 'at most', '>' => 'more than', '>=' => 'at least'];
    $opPhrase = $opWords[$op] ?? 'at least';
    $scopePhrase = $scopeResortId ? 'at this resort' : 'on the platform';
    if ($type === 'booking_count') {
        $msg = sprintf(
            'Voucher "%s" requires %s %d booking(s) %s (your current count: %d).',
            $code,
            $opPhrase,
            (int)round($target),
            $scopePhrase,
            (int)round($actual)
        );
    } else {
        $msg = sprintf(
            'Voucher "%s" requires your total amount spent %s to be %s %s (your current total: %s).',
            $code,
            $scopePhrase,
            $opPhrase,
            money($target),
            money($actual)
        );
    }
    return ['ok' => false, 'message' => $msg, 'actual' => $actual];
}

/** Parse and validate voucher eligibility requirement fields from an admin POST payload. */
function parse_voucher_requirement_post(array $post): array
{
    $reqType = (string)($post['req_type'] ?? 'none');
    if (!in_array($reqType, ['none', 'total_spent', 'booking_count'], true)) {
        $reqType = 'none';
    }
    $reqOp = (string)($post['req_operator'] ?? '>=');
    if (!in_array($reqOp, ['<', '<=', '>', '>='], true)) {
        $reqOp = '>=';
    }
    $reqValRaw = trim((string)($post['req_value'] ?? ''));
    if ($reqType === 'none') {
        return ['req_type' => 'none', 'req_operator' => '>=', 'req_value' => 0.0];
    }
    if ($reqValRaw === '' || !is_numeric($reqValRaw) || (float)$reqValRaw < 0) {
        throw new RuntimeException('Enter a valid non-negative requirement threshold.');
    }
    $reqVal = $reqType === 'booking_count'
        ? (float)max(0, (int)round((float)$reqValRaw))
        : round(max(0.0, (float)$reqValRaw), 2);
    if ($reqType === 'total_spent' && $reqVal > 10000000) {
        throw new RuntimeException('Requirement amount cannot exceed ₱10,000,000.');
    }
    return ['req_type' => $reqType, 'req_operator' => $reqOp, 'req_value' => $reqVal];
}

/** Parse optional max_discount cap for percentage vouchers from admin POST payload. */
function parse_voucher_max_discount_post(array $post, string $kind): ?float
{
    if ($kind !== 'percent') {
        return null;
    }
    $raw = trim((string)($post['max_discount'] ?? ''));
    if ($raw === '') {
        return null;
    }
    if (!is_numeric($raw) || (float)$raw <= 0) {
        throw new RuntimeException('Max discount cap must be greater than zero, or leave blank for no cap.');
    }
    $cap = round((float)$raw, 2);
    if ($cap > 500000) {
        throw new RuntimeException('Max discount cap cannot exceed ₱500,000.');
    }
    return $cap;
}

/** Number of non-cancelled reservations that have redeemed $voucherId. */
function voucher_used_count(PDO $pdo, int $voucherId, int $excludeReservationId = 0): int
{
    try {
        $st = $pdo->prepare(
            "SELECT COUNT(*) FROM reservation
              WHERE status <> 'Cancelled'
                AND reservation_id <> ?
                AND (resort_voucher_id = ? OR platform_voucher_id = ?)"
        );
        $st->execute([$excludeReservationId, $voucherId, $voucherId]);
        return (int)$st->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * Return active vouchers grouped into ['resort' => [...], 'platform' => [...]] for checkout display / staff pickers.
 * When $publicOnly = true, only vouchers marked is_public = 1 are returned (guests can still type secret codes manually).
 */
function active_vouchers_for_checkout(PDO $pdo, ?int $resortId, ?string $stayDate = null, bool $publicOnly = true, int $guestId = 0): array
{
    $out = ['resort' => [], 'platform' => []];
    try {
        $sql = 'SELECT * FROM voucher WHERE is_active = 1 AND archived_at IS NULL';
        $params = [];
        if ($publicOnly) {
            $sql .= ' AND is_public = 1';
        }
        if ($resortId !== null && $resortId > 0) {
            $sql .= ' AND (resort_id IS NULL OR resort_id = :rid)';
            $params['rid'] = $resortId;
        } else {
            $sql .= ' AND resort_id IS NULL';
        }
        if ($stayDate !== null && valid_date($stayDate)) {
            $sql .= ' AND (start_date IS NULL OR start_date <= :d1) AND (end_date IS NULL OR end_date >= :d2)';
            $params['d1'] = $stayDate;
            $params['d2'] = $stayDate;
        }
        $sql .= ' ORDER BY resort_id IS NULL ASC, discount_value DESC, voucher_id DESC';
        $st = $pdo->prepare($sql);
        $st->execute($params);
        foreach ($st->fetchAll() as $v) {
            if ($v['max_uses'] !== null && voucher_used_count($pdo, (int)$v['voucher_id']) >= (int)$v['max_uses']) {
                continue;
            }
            $v['req_label'] = voucher_requirement_label($v);
            if ($v['req_label'] !== '' && $guestId > 0) {
                $chk = voucher_meets_requirement($pdo, $v, $guestId);
                $v['req_met']     = $chk['ok'];
                $v['req_message'] = $chk['message'];
            } else {
                $v['req_met']     = $v['req_label'] === '' || $guestId <= 0;
                $v['req_message'] = '';
            }
            if ($v['resort_id'] === null) {
                $out['platform'][] = $v;
            } else {
                $out['resort'][] = $v;
            }
        }
    } catch (Throwable $e) {
        // Table not ready yet
    }
    return $out;
}

/**
 * Validate a typed or selected voucher code for $expectedScope ('resort' or 'platform').
 * Returns the voucher row or null when $code is blank. Throws RuntimeException with a clear message if invalid.
 */
function validate_voucher_code(
    PDO $pdo,
    string $code,
    string $expectedScope,
    int $resortId,
    string $stayDate,
    float $grossSubtotal = 0.0,
    int $excludeReservationId = 0,
    bool $enforceMinSpend = true,
    int $guestId = 0
): ?array {
    $code = normalize_voucher_code($code);
    if ($code === '') {
        return null;
    }
    $st = $pdo->prepare('SELECT * FROM voucher WHERE code = ? AND archived_at IS NULL LIMIT 1');
    $st->execute([$code]);
    $v = $st->fetch();
    if (!$v) {
        throw new RuntimeException('Voucher code "' . $code . '" is not valid or no longer exists.');
    }
    if ($expectedScope === 'platform' && $v['resort_id'] !== null) {
        throw new RuntimeException('"' . $code . '" is a Resort Voucher, not a Platform Voucher. Enter it in the Resort Voucher field instead.');
    }
    if ($expectedScope === 'resort') {
        if ($v['resort_id'] === null) {
            throw new RuntimeException('"' . $code . '" is a Platform Voucher. Enter it in the Platform Voucher field instead.');
        }
        if ((int)$v['resort_id'] !== $resortId) {
            throw new RuntimeException('Resort voucher "' . $code . '" belongs to another resort and cannot be used here.');
        }
    }
    if (!(int)$v['is_active']) {
        throw new RuntimeException('Voucher "' . $code . '" is currently inactive.');
    }
    if (!empty($v['start_date']) && valid_date($stayDate) && $stayDate < $v['start_date']) {
        throw new RuntimeException('Voucher "' . $code . '" is only valid starting ' . fdate((string)$v['start_date']) . '.');
    }
    if (!empty($v['end_date']) && valid_date($stayDate) && $stayDate > $v['end_date']) {
        throw new RuntimeException('Voucher "' . $code . '" expired on ' . fdate((string)$v['end_date']) . '.');
    }
    if ($v['max_uses'] !== null && voucher_used_count($pdo, (int)$v['voucher_id'], $excludeReservationId) >= (int)$v['max_uses']) {
        throw new RuntimeException('Voucher "' . $code . '" has already reached its maximum redemption limit.');
    }
    if ($enforceMinSpend && (float)$v['min_spend'] > 0.004 && $grossSubtotal + 0.004 < (float)$v['min_spend']) {
        throw new RuntimeException('Voucher "' . $code . '" requires a minimum booking subtotal of ' . money((float)$v['min_spend']) . '.');
    }
    if (($v['req_type'] ?? 'none') !== 'none' && ($v['req_type'] ?? '') !== '') {
        $reqCheck = voucher_meets_requirement($pdo, $v, $guestId, $excludeReservationId);
        if (!$reqCheck['ok']) {
            throw new RuntimeException($reqCheck['message']);
        }
    }
    return $v;
}

/** Persist validated Resort Voucher and/or Platform Voucher references on a reservation (before recalc_total). */
function apply_reservation_vouchers(PDO $pdo, int $reservationId, ?array $resortVoucher, ?array $platformVoucher): void
{
    $pdo->prepare(
        'UPDATE reservation
            SET resort_voucher_id   = ?,
                resort_voucher_code = ?,
                platform_voucher_id   = ?,
                platform_voucher_code = ?
          WHERE reservation_id = ?'
    )->execute([
        $resortVoucher ? (int)$resortVoucher['voucher_id'] : null,
        $resortVoucher ? (string)$resortVoucher['code'] : null,
        $platformVoucher ? (int)$platformVoucher['voucher_id'] : null,
        $platformVoucher ? (string)$platformVoucher['code'] : null,
        $reservationId,
    ]);
}
