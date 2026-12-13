<?php
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/booking.php';
require_once __DIR__ . '/includes/payments.php';
require_once __DIR__ . '/includes/notify.php';
require_once __DIR__ . '/includes/accounts.php';
require_resort($pdo);
require_guest_to_book($pdo);   // reserving needs an account

$payRules       = resort_payment_rules();
$dpPct          = $payRules['downpayment_percent'];
$onlinePayOn    = $payRules['enabled'];
$needsOnlinePay = $onlinePayOn && $dpPct > 0;

$acct = current_guest($pdo);
$editRef = strtoupper(trim((string)($_POST['edit'] ?? $_GET['edit'] ?? '')));
$editRef = preg_match('/^[A-Z0-9]{6,10}$/', $editRef) ? $editRef : '';
$editRes = null;
$isEdit  = false;
$editId  = 0;

$services = $pdo->query('SELECT * FROM service WHERE resort_id = ' . resort_id() . ' AND archived_at IS NULL ORDER BY category, service_name')->fetchAll();
$form = [
    'first_name' => '', 'middle_name' => '', 'last_name' => '', 'email' => '', 'phone' => '', 'address' => '', 'requests' => '',
];
$svcOn  = [];
$svcQty = [];
$error  = '';
$compValues = [];
$bookerType = 'Adult';
$discountChoice = 'none';
$claimedSeniors = 1;
$resortVoucherCode = '';
$platformVoucherCode = '';
$type = null;
$target = null;
$cottage = null;
$cottageEnt = ['adult_rate' => 0.0, 'child_rate' => 0.0, 'total' => 0.0];

if ($editRef !== '') {
    $eStmt = $pdo->prepare(
        "SELECT v.*, g.first_name, g.middle_name, g.last_name, g.email, g.phone, g.address,
                (SELECT b.name FROM building b WHERE b.building_id = v.building_id) AS building_name,
                (SELECT p.name FROM reservation_pool rp JOIN pool p ON p.pool_id = rp.pool_id WHERE rp.reservation_id = v.reservation_id LIMIT 1) AS pool_name
           FROM reservation v JOIN guest g ON g.guest_id = v.guest_id
          WHERE v.booking_ref = ? AND v.resort_id = ?"
    );
    $eStmt->execute([$editRef, resort_id()]);
    $editRes = $eStmt->fetch() ?: null;
    $canOwn  = $editRes && (!empty($_SESSION['grants'][$editRef]) || ($acct && (int)$acct['guest_id'] === (int)$editRes['guest_id']));
    if (!$canOwn) {
        flash('That booking could not be opened for editing.', 'error');
        redirect('booking.php?ref=' . urlencode($editRef));
    }
    $editId = (int)$editRes['reservation_id'];
    if ($editRes['status'] !== 'Pending' || amount_paid($pdo, $editId) > 0.004 || pending_payment_amount($pdo, $editId) > 0.004) {
        redirect('payment.php?ref=' . urlencode($editRef));
    }
    $_SESSION['grants'][$editRef] = true;
    $isEdit    = true;
    $scope     = (string)$editRes['booking_scope'];
    $isCottage = $scope === 'Cottage';
    $isEx      = in_array($scope, ['Building', 'Pool', 'Resort'], true);
    $in        = (string)$editRes['check_in_date'];
    $out       = (string)$editRes['check_out_date'];
    $adults    = (int)$editRes['num_adults'];
    $children  = (int)$editRes['num_children'];
    $guests    = $adults + $children;
    $targetId  = 0;
    $typeId    = 0;
    $roomsReq  = 1;

    if ($isCottage) {
        $rcStmt = $pdo->prepare(
            'SELECT rc.*, COALESCE(p.max_guests, 15) AS max_guests
               FROM reservation_cottage rc
               LEFT JOIN price_item p ON p.price_item_id = rc.price_item_id
              WHERE rc.reservation_id = ? LIMIT 1'
        );
        $rcStmt->execute([$editId]);
        $rc = $rcStmt->fetch();
        $targetId = (int)($rc['price_item_id'] ?? 0);
        $cottage = [
            'id'       => $targetId,
            'name'     => (string)($rc['cottage_name'] ?? 'Cottage'),
            'rate'     => (float)($rc['cottage_rate'] ?? 0),
            'capacity' => (int)($rc['max_guests'] ?? max(15, $guests)),
            'free'     => true,
        ];
        $cottageEnt = cottage_entrance_total($pdo, resort_id(), $adults, $children);
        $n          = 1;
        $roomTotal  = round($cottage['rate'] + $cottageEnt['total'], 2);
        $maxGuests  = max(1, (int)$cottage['capacity']);
    } elseif ($isEx) {
        $n = max(1, nights($in, $out));
        $svcSumStmt = $pdo->prepare('SELECT COALESCE(SUM(price_charged), 0) FROM reservation_service WHERE reservation_id = ?');
        $svcSumStmt->execute([$editId]);
        $roomTotal = max(0.0, round((float)$editRes['total_amount'] - (float)$svcSumStmt->fetchColumn(), 2));
        $exCap = 0;
        if ($scope === 'Pool') {
            $pCapStmt = $pdo->prepare('SELECT COALESCE(SUM(p.max_guests), 0) FROM reservation_pool rp JOIN pool p ON p.pool_id = rp.pool_id WHERE rp.reservation_id = ?');
            $pCapStmt->execute([$editId]);
            $exCap = (int)$pCapStmt->fetchColumn();
        } else {
            $rCapStmt = $pdo->prepare("SELECT COALESCE(SUM(t.max_occupancy), 0) FROM reservation_room rr JOIN room r ON r.room_id = rr.room_id JOIN room_type t ON t.room_type_id = r.room_type_id WHERE rr.reservation_id = ? AND r.status <> 'Maintenance'");
            $rCapStmt->execute([$editId]);
            $exCap = (int)$rCapStmt->fetchColumn();
        }
        $target = [
            'name'     => (string)($editRes['building_name'] ?: $editRes['pool_name'] ?: $config['resort']),
            'capacity' => max($guests, $exCap, 1),
            'rate'     => round($roomTotal / $n, 2),
            'free'     => true,
        ];
        $maxGuests = (int)$target['capacity'];
    } else {
        $rrStmt = $pdo->prepare(
            'SELECT t.*, COUNT(*) AS qty, SUM(rr.rate_applied) AS nightly_sum
               FROM reservation_room rr
               JOIN room r ON r.room_id = rr.room_id
               JOIN room_type t ON t.room_type_id = r.room_type_id
              WHERE rr.reservation_id = ?
              GROUP BY t.room_type_id LIMIT 1'
        );
        $rrStmt->execute([$editId]);
        $type = $rrStmt->fetch() ?: ['room_type_id' => 0, 'type_name' => 'Room', 'base_rate' => 0, 'max_occupancy' => max(2, $guests)];
        $typeId    = (int)$type['room_type_id'];
        $roomsReq  = max(1, (int)($type['qty'] ?? 1));
        $n         = max(1, nights($in, $out));
        $roomTotal = round((float)($type['nightly_sum'] ?? 0) * $n, 2);
        $maxGuests = max($guests, $roomsReq * (int)$type['max_occupancy']);
    }

    $form = [
        'first_name'  => (string)$editRes['first_name'],
        'middle_name' => (string)($editRes['middle_name'] ?? ''),
        'last_name'   => (string)$editRes['last_name'],
        'email'       => (string)$editRes['email'],
        'phone'       => (string)($editRes['phone'] ?? ''),
        'address'     => (string)($editRes['address'] ?? ''),
        'requests'    => (string)($editRes['special_requests'] ?? ''),
    ];
    $bookerType = clean_booker_type((string)($editRes['booker_type'] ?? 'Adult'));
    $claimedSeniors = max(1, (int)($editRes['claimed_senior_count'] ?: 1));
    $resortVoucherCode = (string)($editRes['resort_voucher_code'] ?? '');
    $platformVoucherCode = (string)($editRes['platform_voucher_code'] ?? '');
    if (!empty($editRes['discount_type'])) {
        if ($editRes['discount_type'] === 'Special' && !empty($editRes['discount_offer_id'])) {
            $discountChoice = 'Special:' . (int)$editRes['discount_offer_id'];
        } elseif (in_array($editRes['discount_type'], ['Senior', 'PWD'], true)) {
            $discountChoice = (string)$editRes['discount_type'];
        }
    }
    $existingSvcs = $pdo->prepare('SELECT service_id, quantity FROM reservation_service WHERE reservation_id = ?');
    $existingSvcs->execute([$editId]);
    foreach ($existingSvcs->fetchAll() as $es) {
        $svcOn[(int)$es['service_id']]  = 1;
        $svcQty[(int)$es['service_id']] = (int)$es['quantity'];
    }
    $compValues = companion_values(load_companions($pdo, $editId));
    $hid = ['edit' => $editRef];
} else {
    $scope    = (string)($_POST['scope'] ?? $_GET['scope'] ?? 'Rooms');
    $scope    = isset(BOOKING_SCOPES[$scope]) ? $scope : 'Rooms';
    $isCottage = $scope === 'Cottage';
    $isEx     = in_array($scope, ['Building', 'Pool', 'Resort'], true);   // a whole resort, building or pool
    $targetId = (int)($_POST['target'] ?? $_GET['target'] ?? 0);
    $typeId   = (int)($_POST['type'] ?? $_GET['type'] ?? 0);
    $roomsReq = (int)($_POST['rooms'] ?? $_GET['rooms'] ?? 1);
    $in       = (string)($_POST['check_in'] ?? $_GET['check_in'] ?? '');
    $out      = (string)($_POST['check_out'] ?? $_GET['check_out'] ?? '');
    if ($isCottage && valid_date($in)) {
        $out = add_days($in, 1);
    }
    $adults   = (int)($_POST['adults'] ?? $_GET['adults'] ?? 0);
    $children = (int)($_POST['children'] ?? $_GET['children'] ?? 0);
    $guests   = $adults + $children;

    // If the guest hit browser Back from Step 2 (payment.php), seamlessly reopen their just-created unpaid booking in edit mode.
    $tryRecentEdit = function () use ($pdo, $scope, $in, $resort): void {
        $last = $_SESSION['last_booking'] ?? null;
        if (!$last || time() - (int)($last['at'] ?? 0) > 600 || empty($last['ref'])) {
            return;
        }
        $chk = $pdo->prepare("SELECT reservation_id, booking_ref FROM reservation WHERE booking_ref = ? AND resort_id = ? AND booking_scope = ? AND check_in_date = ? AND status = 'Pending'");
        $chk->execute([$last['ref'], resort_id(), $scope, $in]);
        $row = $chk->fetch();
        if ($row && amount_paid($pdo, (int)$row['reservation_id']) <= 0.004 && pending_payment_amount($pdo, (int)$row['reservation_id']) <= 0.004) {
            redirect('checkout.php?r=' . rawurlencode((string)$resort['slug']) . '&edit=' . rawurlencode($row['booking_ref']));
        }
    };

    function back_to_search(string $message, string $in, string $out, int $adults, int $children): never
    {
        global $isEx, $isCottage;
        flash($message, 'error');
        $params = ['check_in' => $in, 'adults' => max(1, $adults), 'children' => max(0, $children)];
        if ($isCottage) {
            $params['mode'] = 'cottage';
        } else {
            $params['mode'] = 'rooms';
            $params['check_out'] = $out;
        }
        redirect(ru($isEx ? 'exclusive.php' : 'search.php') . '&' . http_build_query($params));
    }

    // ---------- Validate the selection ----------
    $problems = validate_stay($in, $out, $adults, $children, ($isEx || $isCottage) ? 5000 : null);
    if ($problems) {
        back_to_search($problems[0], $in, $out, $adults, $children);
    }

    if ($isCottage) {
        $cottage = cottage_target($pdo, $targetId, $in);
        if (!$cottage || !$cottage['free']) {
            $tryRecentEdit();
            back_to_search($cottage ? ($cottage['why'] ?: 'That cottage is no longer available.') : 'Choose a cottage to book.', $in, $out, $adults, $children);
        }
        $problems = validate_stay($in, $out, $adults, $children, (int)$cottage['capacity']);
        if ($problems) {
            back_to_search($problems[0], $in, $out, $adults, $children);
        }
        $roomsReq   = 1;
        $n          = 1;
        $cottageEnt = cottage_entrance_total($pdo, resort_id(), $adults, $children);
        $roomTotal  = round($cottage['rate'] + $cottageEnt['total'], 2);
        $maxGuests  = max(1, (int)$cottage['capacity']);
    } elseif ($isEx) {
        $target = exclusive_target($pdo, $scope, $targetId, $in, $out);
        if (!$target || !$target['free']) {
            $tryRecentEdit();
            back_to_search($target ? ($target['why'] ?: 'That is no longer available for your dates.') : 'Choose what you want to book.', $in, $out, $adults, $children);
        }
        $problems = validate_stay($in, $out, $adults, $children, (int)$target['capacity']);
        if ($problems) {
            back_to_search($problems[0], $in, $out, $adults, $children);
        }
        $roomsReq  = 1;
        $n         = nights($in, $out);
        $roomTotal = $target['rate'] * $n;
        $maxGuests = max(1, (int)$target['capacity']);
    } else {
        $stmt = $pdo->prepare('SELECT * FROM room_type WHERE room_type_id = ? AND resort_id = ?');
        $stmt->execute([$typeId, resort_id()]);
        $type = $stmt->fetch();
        if (!$type) {
            back_to_search('Choose a room to reserve.', $in, $out, $adults, $children);
        }

        $need = rooms_needed($guests, (int)$type['max_occupancy']);
        $free = count(available_rooms($pdo, $in, $out, $typeId));
        $maxPick = min($free, (int)$config['max_rooms_per_booking']);
        if ($free === 0 || $need > $maxPick) {
            $tryRecentEdit();
            back_to_search('That room type is no longer available for your dates.', $in, $out, $adults, $children);
        }
        $roomsReq = min(max($roomsReq, $need), $maxPick);

        $n         = nights($in, $out);
        $roomTotal = (float)$type['base_rate'] * $n * $roomsReq;
        $maxGuests = max($guests, $roomsReq * (int)$type['max_occupancy']);
    }
    $hid = ['type' => $typeId, 'rooms' => $roomsReq, 'check_in' => $in, 'check_out' => $out, 'adults' => $adults, 'children' => $children,
            'scope' => $scope, 'target' => $targetId];

    // Signed-in guests: fill in their details, and their email is already verified.
    if ($acct) {
        $form['first_name']  = $acct['first_name'];
        $form['middle_name'] = (string)($acct['middle_name'] ?? '');
        $form['last_name']   = $acct['last_name'];
        $form['email']       = $acct['email'];
        $form['phone']       = (string)($acct['phone'] ?? '');
        $form['address']     = (string)($acct['address'] ?? '');
    }
}

// ---------- Email verification state ----------
$verifyOn = !empty($config['verify_email']);
$sig      = implode('|', [resort_id(), $scope, $targetId, $typeId, $roomsReq, $in, $out, $adults, $children]);
$pending  = $isEdit ? null : ($_SESSION['pending_booking'] ?? null);
if ($pending && ($pending['sig'] ?? '') !== $sig) {
    unset($_SESSION['pending_booking']);   // the guest changed their selection: start over
    $pending = null;
}
$notice = '';

/** Create the booking, email the guest, and go to Step 2 (Payment) or Step 3 (Confirmed). */
function finish_booking(PDO $pdo, array $data): never
{
    global $onlinePayOn;
    // A double click or a re-sent form must not create the same booking twice: reuse the one just made in this session.
    $fp = hash('sha256', json_encode([resort_id(), $data['scope'], $data['target_id'], $data['type_id'], $data['rooms'] ?? 1, $data['check_in'],
                                      $data['check_out'], $data['adults'], $data['children'], $data['email'], $data['first_name'], $data['last_name']]));
    $last = $_SESSION['last_booking'] ?? null;
    if ($last && $last['fp'] === $fp && time() - $last['at'] < 300) {
        $same = $pdo->prepare("SELECT reservation_id, required_downpayment FROM reservation WHERE booking_ref = ? AND status <> 'Cancelled'");
        $same->execute([$last['ref']]);
        if ($existing = $same->fetch()) {
            $_SESSION['grants'][$last['ref']] = true;
            unset($_SESSION['pending_booking']);
            $goPay = $onlinePayOn && (float)$existing['required_downpayment'] > 0.004 && amount_paid($pdo, (int)$existing['reservation_id']) <= 0.004 && pending_payment_amount($pdo, (int)$existing['reservation_id']) <= 0.004;
            redirect(($goPay ? 'payment.php?ref=' : 'booking.php?ref=') . urlencode($last['ref']));
        }
    }
    $result = create_online_booking($pdo, $data);
    $_SESSION['last_booking'] = ['fp' => $fp, 'ref' => $result['ref'], 'at' => time()];
    unset($_SESSION['pending_booking']);
    $_SESSION['grants'][$result['ref']] = true;
    $_SESSION['just_booked'] = $result['ref'];
    send_booking_email($pdo, $result['id'], 'received');

    if ($onlinePayOn && ($result['required_downpayment'] ?? 0) > 0.004) {
        flash('Booking ' . $result['ref'] . ' created! Complete Step 2 below by sending your GCash or Maya payment and uploading your screenshot.');
        redirect('payment.php?ref=' . urlencode($result['ref']));
    }

    flash('Thank you. Your booking request is in.');
    redirect('booking.php?ref=' . urlencode($result['ref']));
}

/** Email a fresh code and store its hash in the session. Throws RuntimeException on failure. */
function start_verification(PDO $pdo, array $data, string $sig): void
{
    if (throttle_blocked($pdo, 'verify_send', 5)) {
        throw new RuntimeException('Too many codes requested. Please wait a few minutes and try again.');
    }
    $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $salt = bin2hex(random_bytes(8));
    if (!send_verification_email($data['email'], $data['first_name'], $code)) {
        throw new RuntimeException('We couldn’t send an email to that address. Check it and try again, or contact us.');
    }
    throttle_fail($pdo, 'verify_send');   // counts every send
    $_SESSION['pending_booking'] = [
        'sig' => $sig, 'data' => $data, 'salt' => $salt, 'hash' => hash('sha256', $salt . $code),
        'expires' => time() + 600, 'sent_at' => time(), 'tries' => 0,
    ];
}

// ---------- Submit ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? 'details');

    try {
        if ($action === 'details') {
            foreach ($form as $k => $_) {
                $form[$k] = trim((string)($_POST[$k] ?? ''));
            }
            $form['address'] = (string)($acct['address'] ?? '');
            if ($acct) {
                $form['email'] = $acct['email'];   // an account's email is fixed and already verified
            }
            $svcOn  = (array)($_POST['svc_on'] ?? []);
            $svcQty = (array)($_POST['svc_qty'] ?? []);
            $ct = array_values((array)($_POST['comp_type'] ?? []));
            $cf = array_values((array)($_POST['comp_first'] ?? []));
            $cm = array_values((array)($_POST['comp_middle'] ?? []));
            $cl = array_values((array)($_POST['comp_last'] ?? []));
            $postedComps = isset($_POST['comp_present']) ? max(count($ct), count($cf), count($cl)) : count(companion_slots($adults, $children));
            $compValues = [];
            for ($i = 0; $i < $postedComps; $i++) {
                $compValues[$i] = [
                    'type'        => (string)($ct[$i] ?? 'Adult'),
                    'first_name'  => trim((string)($cf[$i] ?? '')),
                    'middle_name' => trim((string)($cm[$i] ?? '')),
                    'last_name'   => trim((string)($cl[$i] ?? '')),
                ];
            }

            if ($form['first_name'] === '' || mb_strlen($form['first_name']) > 60 || $form['last_name'] === '' || mb_strlen($form['last_name']) > 60 || mb_strlen($form['middle_name']) > 60) {
                throw new RuntimeException('Enter your first and last name.');
            }
            if (!filter_var($form['email'], FILTER_VALIDATE_EMAIL) || mb_strlen($form['email']) > 120) {
                throw new RuntimeException('Enter a valid email address.');
            }
            if (!preg_match('/^[0-9+()\-\s]{7,30}$/', $form['phone'])) {
                throw new RuntimeException('Enter a phone number we can reach you on (digits, spaces, + and - only).');
            }
            if (mb_strlen($form['address']) > 200) {
                throw new RuntimeException('Keep the address under 200 characters.');
            }
            if (mb_strlen($form['requests']) > 500) {
                throw new RuntimeException('Special requests can be up to 500 characters.');
            }
            if (empty($_POST['terms'])) {
                throw new RuntimeException('Please accept the booking terms to continue.');
            }

            $chosen = [];
            $chosenAddonSum = 0.0;
            foreach ($services as $s) {
                $sid = (int)$s['service_id'];
                if (!empty($svcOn[$sid])) {
                    $q = (int)($svcQty[$sid] ?? 1);
                    if ($q < 1 || $q > 20) {
                        throw new RuntimeException('Service quantities must be between 1 and 20.');
                    }
                    $chosen[$sid] = $q;
                    $chosenAddonSum += (float)$s['unit_price'] * $q;
                }
            }

            $bookerType = clean_booker_type($_POST['booker_type'] ?? 'Adult');
            $companions = parse_companions($_POST, $adults, $children, true, $maxGuests);
            [$numAdults, $numChildren] = party_counts($bookerType, $companions, $adults, $children, true);
            $adults   = $numAdults;
            $children = $numChildren;
            $guests   = $adults + $children;
            if ($isCottage) {
                $cottageEnt = cottage_entrance_total($pdo, resort_id(), $adults, $children);
                $roomTotal  = round($cottage['rate'] + $cottageEnt['total'], 2);
            }

            $estGross = round($roomTotal + $chosenAddonSum, 2);
            $resortVoucherCode   = normalize_voucher_code((string)($_POST['resort_voucher_code'] ?? ''));
            $platformVoucherCode = normalize_voucher_code((string)($_POST['platform_voucher_code'] ?? ''));
            $guestIdForVoucher = $acct ? (int)$acct['guest_id'] : 0;
            $resortVoucher   = validate_voucher_code($pdo, $resortVoucherCode, 'resort', resort_id(), $in, $estGross, $isEdit ? $editId : 0, true, $guestIdForVoucher);
            $platformVoucher = validate_voucher_code($pdo, $platformVoucherCode, 'platform', resort_id(), $in, $estGross, $isEdit ? $editId : 0, true, $guestIdForVoucher);

            $discountChoice = (string)($_POST['discount_choice'] ?? 'none');
            $claimedSeniors = max(1, min($guests, (int)($_POST['claimed_senior_count'] ?? 1)));
            $discountData = parse_discount_application(
                $pdo,
                resort_id(),
                $in,
                $discountChoice,
                $guests,
                $claimedSeniors
            );

            if ($isEdit && $editRes) {
                $pdo->beginTransaction();
                try {
                    $pdo->prepare('UPDATE guest SET first_name = ?, middle_name = ?, last_name = ?, phone = ? WHERE guest_id = ?')
                        ->execute([$form['first_name'], $form['middle_name'] !== '' ? $form['middle_name'] : null, $form['last_name'], $form['phone'] ?: null, (int)$editRes['guest_id']]);
                    $pdo->prepare('UPDATE reservation SET num_adults = ?, num_children = ?, booker_type = ?, special_requests = ? WHERE reservation_id = ?')
                        ->execute([$numAdults, $numChildren, $bookerType, $form['requests'] !== '' ? $form['requests'] : null, $editId]);
                    if ($isCottage) {
                        $pdo->prepare('UPDATE reservation_cottage SET entrance_total = ? WHERE reservation_id = ?')
                            ->execute([$cottageEnt['total'], $editId]);
                    }

                    $pdo->prepare('DELETE FROM reservation_service WHERE reservation_id = ?')->execute([$editId]);
                    if ($chosen) {
                        $priceStmt = $pdo->prepare('SELECT unit_price FROM service WHERE service_id = ? AND resort_id = ?');
                        $insSvc = $pdo->prepare('INSERT INTO reservation_service (reservation_id, service_id, service_date, quantity, price_charged) VALUES (?, ?, ?, ?, ?)');
                        foreach ($chosen as $sid => $qty) {
                            $priceStmt->execute([(int)$sid, resort_id()]);
                            $unit = $priceStmt->fetchColumn();
                            if ($unit !== false) {
                                $insSvc->execute([$editId, (int)$sid, $in, (int)$qty, (float)$unit * (int)$qty]);
                            }
                        }
                    }

                    $pdo->prepare('DELETE FROM reservation_companion WHERE reservation_id = ?')->execute([$editId]);
                    save_companions($pdo, $editId, $companions);
                    apply_reservation_vouchers($pdo, $editId, $resortVoucher, $platformVoucher);
                    apply_reservation_discount_data($pdo, $editId, $discountData);
                    recalc_total($pdo, $editId);
                    $grossSub = reservation_gross_subtotal($pdo, $editId);
                    $vDedRowStmt = $pdo->prepare('SELECT COALESCE(resort_voucher_amount, 0) + COALESCE(platform_voucher_amount, 0) FROM reservation WHERE reservation_id = ?');
                    $vDedRowStmt->execute([$editId]);
                    $baseForDp = round(max(0.0, $grossSub - (float)$vDedRowStmt->fetchColumn()), 2);
                    $newReqDp  = $onlinePayOn ? calc_downpayment($baseForDp, $dpPct) : 0.0;
                    $pdo->prepare('UPDATE reservation SET required_downpayment = ? WHERE reservation_id = ?')
                        ->execute([$newReqDp, $editId]);
                    $pdo->commit();
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw new RuntimeException('Could not save your updated details. Please try again.');
                }
                if ($onlinePayOn && $newReqDp > 0.004) {
                    flash('Details updated for ' . $editRef . '. Continue with Step 2 below.');
                    redirect('payment.php?ref=' . urlencode($editRef));
                }
                flash('Details updated for ' . $editRef . '.');
                redirect('booking.php?ref=' . urlencode($editRef));
            }

            $data = [
                'scope' => $scope, 'target_id' => $targetId, 'type_id' => $typeId, 'rooms' => $roomsReq,
                'check_in' => $in, 'check_out' => $out, 'adults' => $adults, 'children' => $children,
                'first_name' => $form['first_name'], 'middle_name' => $form['middle_name'], 'last_name' => $form['last_name'],
                'email' => strtolower($form['email']), 'phone' => $form['phone'], 'address' => $form['address'],
                'requests' => $form['requests'], 'services' => $chosen, 'companions' => $companions, 'booker_type' => $bookerType,
                'resort_voucher' => $resortVoucher, 'platform_voucher' => $platformVoucher,
                'discount' => $discountData,
            ];

            if ($verifyOn && empty($_SESSION['verified_emails'][$data['email']])) {
                start_verification($pdo, $data, $sig);
                $pending = $_SESSION['pending_booking'];
            } else {
                finish_booking($pdo, $data);
            }
        } elseif (!$pending && in_array($action, ['verify', 'resend', 'edit'], true)) {
            $last = $_SESSION['last_booking'] ?? null;
            if ($last && time() - $last['at'] < 300) {
                $_SESSION['grants'][$last['ref']] = true;
                redirect('booking.php?ref=' . urlencode($last['ref']));   // the code was already used and the booking exists
            }
            throw new RuntimeException('That verification has expired. Please enter your details again.');
        } elseif ($pending && $action === 'verify') {
            $entered = preg_replace('/\D/', '', (string)($_POST['code'] ?? ''));
            if (time() > $pending['expires']) {
                throw new RuntimeException('That code has expired. Send a new one.');
            }
            if ($pending['tries'] >= 5 || throttle_blocked($pdo, 'verify_fail', 10)) {
                throw new RuntimeException('Too many wrong codes. Send a new code and try again.');
            }
            if (!hash_equals($pending['hash'], hash('sha256', $pending['salt'] . $entered))) {
                $_SESSION['pending_booking']['tries']++;
                throttle_fail($pdo, 'verify_fail');
                $left = 5 - $_SESSION['pending_booking']['tries'];
                $pending = $_SESSION['pending_booking'];
                throw new RuntimeException('That code isn’t right.' . ($left > 0 ? ' ' . plural($left, 'try', 'tries') . ' left.' : ' Send a new code.'));
            }
            throttle_clear($pdo, 'verify_fail');
            $_SESSION['verified_emails'][$pending['data']['email']] = true;
            try {
                finish_booking($pdo, $pending['data']);
            } catch (RuntimeException $e) {
                // Email is verified but the booking failed (for example the room was just taken): back to the form.
                $d = $pending['data'];
                $form = ['first_name' => $d['first_name'], 'middle_name' => (string)($d['middle_name'] ?? ''), 'last_name' => $d['last_name'], 'email' => $d['email'],
                         'phone' => $d['phone'], 'address' => $d['address'], 'requests' => $d['requests']];
                $compValues = companion_values($d['companions'] ?? []);
                $bookerType = $d['booker_type'] ?? 'Adult';
                $resortVoucherCode   = (string)($d['resort_voucher']['code'] ?? '');
                $platformVoucherCode = (string)($d['platform_voucher']['code'] ?? '');
                foreach ($d['services'] ?? [] as $sid => $q) {
                    $svcOn[$sid] = 1;
                    $svcQty[$sid] = $q;
                }
                unset($_SESSION['pending_booking']);
                $pending = null;
                throw $e;
            }
        } elseif ($pending && $action === 'resend') {
            if (time() - $pending['sent_at'] < 60) {
                throw new RuntimeException('Please wait a minute before asking for another code.');
            }
            start_verification($pdo, $pending['data'], $sig);
            $pending = $_SESSION['pending_booking'];
            $notice  = 'We sent you a new code.';
        } elseif ($pending && $action === 'edit') {
            $d = $pending['data'];
            $form = ['first_name' => $d['first_name'], 'middle_name' => (string)($d['middle_name'] ?? ''), 'last_name' => $d['last_name'], 'email' => $d['email'],
                     'phone' => $d['phone'], 'address' => $d['address'], 'requests' => $d['requests']];
            $compValues = companion_values($d['companions'] ?? []);
            $bookerType = $d['booker_type'] ?? 'Adult';
            $resortVoucherCode   = (string)($d['resort_voucher']['code'] ?? '');
            $platformVoucherCode = (string)($d['platform_voucher']['code'] ?? '');
            foreach ($d['services'] as $sid => $q) {
                $svcOn[$sid] = 1;
                $svcQty[$sid] = $q;
            }
            unset($_SESSION['pending_booking']);
            $pending = null;
        }
    } catch (RuntimeException $e) {
        $error = $e->getMessage();
    }
}
$step = $pending ? 'verify' : 'details';
$addonSum = 0.0;
if ($pending) {
    foreach ($services as $s) {
        $q = (int)($pending['data']['services'][(int)$s['service_id']] ?? 0);
        $addonSum += (float)$s['unit_price'] * $q;
    }
} elseif ($svcOn) {
    foreach ($services as $s) {
        $sid = (int)$s['service_id'];
        if (!empty($svcOn[$sid])) {
            $addonSum += (float)$s['unit_price'] * max(1, (int)($svcQty[$sid] ?? 1));
        }
    }
}

site_start('Your details', 'rooms', 'no-nav');
?>
<div class="page-head has-back">
  <div class="ph-left">
    <?php
      if ($isEx) {
          $backUrl = ru('room.php?' . http_build_query([
              'exclusive' => $scope, 'target' => (int)($target['id'] ?? $targetId ?? 0),
              'check_in' => $in, 'check_out' => $out, 'adults' => $adults, 'children' => $children,
          ]));
          $backLbl = 'Back to ' . strtolower($scope);
      } elseif ($isCottage) {
          $backUrl = ru('search.php') . '&' . http_build_query(['mode' => 'cottage', 'check_in' => $in, 'adults' => $adults, 'children' => $children]);
          $backLbl = 'Back to cottages';
      } else {
          $backUrl = ru('search.php') . '&' . http_build_query(['mode' => 'rooms', 'check_in' => $in, 'check_out' => $out, 'adults' => $adults, 'children' => $children]);
          $backLbl = 'Back to rooms';
      }
    ?>
    <a class="btn sm page-back" href="<?= h(back_url($backUrl)) ?>">&larr; Back</a>
    <h1>Your details</h1>
  </div>
</div>
<?= booking_steps(1, ($isEdit && $needsOnlinePay) ? [2 => 'payment.php?ref=' . rawurlencode($editRef)] : []) ?>

<?php if ($error): ?><div class="notice error" role="alert"><?= h($error) ?></div><?php endif; ?>

<div class="checkout">
  <?php if ($step === 'verify'): $pe = $pending['data']['email']; ?>
  <section class="panel stack" id="verify-panel">
    <h2>Check your email</h2>
    <p>We sent a 6-digit code to <strong><?= h($pe) ?></strong>. Enter it to finish your booking request. It works for 10 minutes.</p>
    <?php if ($notice): ?><div class="notice" role="status"><?= h($notice) ?></div><?php endif; ?>
    <?php if (($config['mail']['driver'] ?? 'log') !== 'smtp'): ?>
      <div class="notice" role="status">Test mode: no email was actually sent. Open <code>storage/mail.log</code> to read the code. Set up SMTP in <code>config.php</code> to send real emails.</div>
    <?php endif; ?>
    <form method="post" class="stack">
      <?= csrf_field() ?><?= rhidden() ?>
      <?php foreach ($hid as $k => $v): ?>
        <input type="hidden" name="<?= h($k) ?>" value="<?= h($v) ?>">
      <?php endforeach; ?>
      <input type="hidden" name="action" value="verify">
      <label><span>Verification code</span>
        <input name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]{6,7}" maxlength="7" placeholder="123456" required autofocus>
      </label>
      <div class="actions"><button class="btn primary" type="submit"<?= $needsOnlinePay ? '' : ' data-confirm="Send your booking request to the resort now?" data-confirm-title="Request booking" data-confirm-ok="Yes, send request"' ?>><?= $needsOnlinePay ? 'Verify and continue to payment →' : 'Verify and request booking' ?></button></div>
    </form>
    <div class="actions">
      <form method="post">
        <?= csrf_field() ?><?= rhidden() ?>
        <?php foreach ($hid as $k => $v): ?>
          <input type="hidden" name="<?= h($k) ?>" value="<?= h($v) ?>">
        <?php endforeach; ?>
        <input type="hidden" name="action" value="resend">
        <button class="btn" type="submit">Send a new code</button>
      </form>
      <form method="post">
        <?= csrf_field() ?><?= rhidden() ?>
        <?php foreach ($hid as $k => $v): ?>
          <input type="hidden" name="<?= h($k) ?>" value="<?= h($v) ?>">
        <?php endforeach; ?>
        <input type="hidden" name="action" value="edit">
        <button class="btn" type="submit">Use a different email</button>
      </form>
    </div>
  </section>
  <?php else: ?>
  <?php if (!$acct): $back = urlencode('checkout.php?' . ($_SERVER['QUERY_STRING'] ?? '')); ?>
  <p class="notice" role="note" style="margin-bottom:12px">Have an account? <a href="<?= h(ru('login.php?next=' . $back)) ?>">Log in</a> to fill in your details, or <a href="<?= h(ru('register.php?next=' . $back)) ?>">create one</a>. You can also continue as a guest.</p>
  <?php endif; ?>
  <form method="post" class="panel pay-form ck-form" id="checkout-form">
    <?= csrf_field() ?><?= rhidden() ?>
    <input type="hidden" name="action" value="details">
    <?php foreach ($hid as $k => $v): ?><input type="hidden" name="<?= h($k) ?>" value="<?= h($v) ?>"><?php endforeach; ?>

    <div class="pay-section">
      <div class="pay-sec-head">
        <span class="pay-sec-num">1</span>
        <div>
          <h2 class="pay-sec-title">Guest details</h2>
          <p class="pay-sec-sub">Format: Last name, First name. Used on your booking confirmation.</p>
        </div>
      </div>
      <div class="grid-form three-col-mix">
        <label><span>Last name</span><input placeholder="e.g. Santos" name="last_name" value="<?= h($form['last_name']) ?>" maxlength="60" autocomplete="family-name" required></label>
        <label><span>First name</span><input placeholder="e.g. Maria" name="first_name" value="<?= h($form['first_name']) ?>" maxlength="60" autocomplete="given-name" required></label>
        <label><span>Middle name <small class="muted">(optional)</small></span><input placeholder="e.g. Cruz" name="middle_name" value="<?= h($form['middle_name']) ?>" maxlength="60" autocomplete="additional-name"></label>
      </div>
      <div class="grid-form three-col-mix" style="margin-top:12px">
        <label><span>Email</span><input placeholder="e.g. maria@example.com" type="email" name="email" value="<?= h($form['email']) ?>" maxlength="120" autocomplete="email" required<?= $acct ? ' readonly' : '' ?>></label>
        <label><span>Phone</span><input placeholder="e.g. 0917 123 4567" type="tel" name="phone" value="<?= h($form['phone']) ?>" maxlength="30" autocomplete="tel" required></label>
        <?= booker_type_field($bookerType) ?>
      </div>
      <?php if ($isCottage): ?>
        <p class="ck-stay-note">1× <?= h($cottage['name']) ?> · <span data-summary-guests><?= h(plural($guests, 'guest')) ?></span> arriving (up to <?= (int)$cottage['capacity'] ?> guests).</p>
      <?php elseif ($isEx): ?>
        <p class="ck-stay-note"><?= h(BOOKING_SCOPES[$scope]) ?> · up to <?= (int)$target['capacity'] ?> guests.</p>
      <?php else: ?>
        <p class="ck-stay-note"><?= h($type['type_name']) ?> × <?= $roomsReq ?> · sleeps up to <?= (int)$maxGuests ?> guests.</p>
      <?php endif; ?>
      <?= companion_fields($adults, $children, $compValues, true, '', $maxGuests) ?>
    </div>

    <div class="pay-section">
      <div class="pay-sec-head">
        <span class="pay-sec-num">2</span>
        <div>
          <h2 class="pay-sec-title">Add-ons &amp; requests <small class="muted">(optional)</small></h2>
          <p class="pay-sec-sub">Customize your visit or let the resort know about special needs.</p>
        </div>
      </div>
      <?php if ($services): ?>
      <div class="addon-pick">
        <?php foreach ($services as $s): $sid = (int)$s['service_id']; ?>
          <div class="addon-row">
            <label class="check">
              <input type="checkbox" name="svc_on[<?= $sid ?>]" value="1" data-price="<?= h($s['unit_price']) ?>" <?= !empty($svcOn[$sid]) ? 'checked' : '' ?>>
              <span><?= h($s['service_name']) ?> <small class="muted"><?= h(money($s['unit_price'])) ?></small></span>
            </label>
            <input type="number" name="svc_qty[<?= $sid ?>]" value="<?= (int)($svcQty[$sid] ?? 1) ?>" min="1" max="20" aria-label="Quantity for <?= h($s['service_name']) ?>">
          </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
      <label style="margin-top:<?= $services ? '14px' : '0' ?>"><span>Special requests</span>
        <textarea name="requests" rows="2" maxlength="500" placeholder="Optional: late arrival, celebration, dietary needs…"><?= h($form['requests']) ?></textarea>
      </label>
    </div>

    <?php
      $guestIdForVoucher = $acct ? (int)$acct['guest_id'] : 0;
      $specialOffers   = active_special_discounts($pdo, resort_id(), $in);
      $publicVouchers  = active_vouchers_for_checkout($pdo, resort_id(), $in, true, $guestIdForVoucher);
      $allLiveVouchers = active_vouchers_for_checkout($pdo, resort_id(), $in, false, $guestIdForVoucher);
      $voucherJsMap    = ['resort' => [], 'platform' => []];
      foreach (['resort', 'platform'] as $vScope) {
          foreach ($allLiveVouchers[$vScope] as $vv) {
              if (isset($vv['req_met']) && !$vv['req_met']) {
                  continue;
              }
              $voucherJsMap[$vScope][$vv['code']] = [
                  'code'      => (string)$vv['code'],
                  'title'     => (string)$vv['title'],
                  'kind'         => (string)$vv['discount_kind'],
                  'value'        => (float)$vv['discount_value'],
                  'max_discount' => !empty($vv['max_discount']) ? (float)$vv['max_discount'] : 0.0,
                  'min_spend'    => (float)$vv['min_spend'],
              ];
          }
      }
    ?>
    <div class="pay-section">
      <div class="pay-sec-head">
        <span class="pay-sec-num">3</span>
        <div>
          <h2 class="pay-sec-title">Vouchers &amp; Over-the-Counter Discounts <small class="muted">(optional)</small></h2>
          <p class="pay-sec-sub">Redeem a <strong>Resort Voucher</strong> (from <?= h($config['resort']) ?>) and/or a <strong>Platform Voucher</strong> (from <?= h($config['platform']) ?>), or declare an over-the-counter Senior Citizen (RA 9994), PWD, or Special Offer discount.</p>
        </div>
      </div>

      <div class="grid-form two-col" style="margin-bottom:14px">
        <div>
          <label><span>Resort voucher code <small class="muted">(optional)</small></span>
            <input type="text" name="resort_voucher_code" id="resort-voucher-code" value="<?= h($resortVoucherCode) ?>" maxlength="30" placeholder="e.g. SUMMER10" style="text-transform:uppercase" autocapitalize="characters" autocomplete="off">
          </label>
          <?php if ($publicVouchers['resort']): ?>
          <div class="voucher-chips" aria-label="Available resort vouchers">
            <?php foreach ($publicVouchers['resort'] as $rv):
              $rvLocked = empty($rv['req_met']);
              $rvReqLbl = (string)($rv['req_label'] ?? '');
            ?>
              <button type="button" class="voucher-chip<?= $rvLocked ? ' is-locked' : '' ?>" data-voucher-pick="resort-voucher-code" data-code="<?= h($rv['code']) ?>"<?= $rvLocked ? ' disabled title="' . h((string)($rv['req_message'] ?? '')) . '"' : '' ?>>
                <strong><?= h($rv['code']) ?></strong> · <?= h(voucher_value_label($rv)) ?><?= (float)$rv['min_spend'] > 0.004 ? ' (min ' . h(money($rv['min_spend'])) . ')' : '' ?><?= $rvReqLbl !== '' ? ' · ' . h($rvReqLbl) : '' ?><?= $rvLocked ? ' (Not eligible)' : '' ?>
              </button>
            <?php endforeach; ?>
          </div>
          <?php endif; ?>
        </div>
        <div>
          <label><span>Platform voucher code <small class="muted">(optional)</small></span>
            <input type="text" name="platform_voucher_code" id="platform-voucher-code" value="<?= h($platformVoucherCode) ?>" maxlength="30" placeholder="e.g. ZAMBO15" style="text-transform:uppercase" autocapitalize="characters" autocomplete="off">
          </label>
          <?php if ($publicVouchers['platform']): ?>
          <div class="voucher-chips" aria-label="Available platform vouchers">
            <?php foreach ($publicVouchers['platform'] as $pv):
              $pvLocked = empty($pv['req_met']);
              $pvReqLbl = (string)($pv['req_label'] ?? '');
            ?>
              <button type="button" class="voucher-chip is-platform<?= $pvLocked ? ' is-locked' : '' ?>" data-voucher-pick="platform-voucher-code" data-code="<?= h($pv['code']) ?>"<?= $pvLocked ? ' disabled title="' . h((string)($pv['req_message'] ?? '')) . '"' : '' ?>>
                <strong><?= h($pv['code']) ?></strong> · <?= h(voucher_value_label($pv)) ?><?= (float)$pv['min_spend'] > 0.004 ? ' (min ' . h(money($pv['min_spend'])) . ')' : '' ?><?= $pvReqLbl !== '' ? ' · ' . h($pvReqLbl) : '' ?><?= $pvLocked ? ' (Not eligible)' : '' ?>
              </button>
            <?php endforeach; ?>
          </div>
          <?php endif; ?>
        </div>
      </div>

      <label><span>Over-the-counter discount / claim type</span>
        <select name="discount_choice" id="discount-choice" data-discount-select>
          <option value="none" data-pct="0" data-is-statutory="0"<?= $discountChoice === 'none' ? ' selected' : '' ?>>No discount (regular rate)</option>
          <option value="Senior" data-pct="<?= h((string)STATUTORY_DISCOUNT_PERCENT) ?>" data-is-statutory="1"<?= $discountChoice === 'Senior' ? ' selected' : '' ?>>Senior Citizen Discount — RA 9994 (20% off + 12% VAT-exempt pro-rated share · verified over the counter)</option>
          <option value="PWD" data-pct="<?= h((string)STATUTORY_DISCOUNT_PERCENT) ?>" data-is-statutory="1"<?= $discountChoice === 'PWD' ? ' selected' : '' ?>>PWD Discount (20% off + 12% VAT-exempt pro-rated share · verified over the counter)</option>
          <?php foreach ($specialOffers as $of):
              $ofVal = 'Special:' . (int)$of['discount_id'];
              $ofPct = rtrim(rtrim(number_format((float)$of['percent_off'], 2, '.', ''), '0'), '.');
          ?>
            <option value="<?= h($ofVal) ?>" data-pct="<?= h((string)$of['percent_off']) ?>" data-is-statutory="0"<?= $discountChoice === $ofVal ? ' selected' : '' ?>>
              <?= h($of['title']) ?> (<?= h($ofPct) ?>% off original price<?= !empty($of['note']) ? ' · ' . h($of['note']) : '' ?>)
            </option>
          <?php endforeach; ?>
        </select>
      </label>

      <div id="discount-id-wrap" style="margin-top:12px"<?= in_array($discountChoice, ['Senior', 'PWD'], true) ? '' : ' hidden' ?>>
        <label><span>Number of Senior / PWD occupants <small class="muted">(out of <span data-max-pax><?= (int)$guests ?></span> total guests)</small></span>
          <input type="number" name="claimed_senior_count" id="claimed-senior-count" value="<?= min($guests, max(1, $claimedSeniors)) ?>" min="1" max="<?= max(1, $guests) ?>" step="1">
        </label>
        <p class="muted" style="margin:6px 0 0;font-size:13px">No ID upload needed online. Simply present the Senior Citizen / PWD card over the counter upon arrival so staff, admin, or superadmin can approve the discount.</p>
      </div>
    </div>

    <div class="ck-terms-box">
      <label class="check terms" style="margin:0">
        <input type="checkbox" name="terms" value="1" <?= ($isEdit || !empty($_POST['terms'])) ? 'checked' : '' ?> required>
        <span><?= $needsOnlinePay
          ? 'I agree to the ' . $dpPct . '% GCash/Maya downpayment on the next step.'
          : 'I accept the booking terms.' ?> <?= $config['allow_cancellation'] ? 'Free cancellation up to ' . h(plural((int)$config['free_cancel_days'], 'day')) . ' before check-in.' : 'Contact the resort to cancel.' ?></span>
      </label>
    </div>

    <?php
      $needCodeStep = !$isEdit && $verifyOn && !($acct && !empty($_SESSION['verified_emails'][strtolower($acct['email'])]));
      $btnText = $isEdit
          ? ($needsOnlinePay ? 'Save & continue to payment →' : 'Save details')
          : ($needCodeStep
              ? 'Continue'
              : ($needsOnlinePay ? 'Continue to payment →' : 'Request booking'));
    ?>
    <div class="actions pay-submit-row">
      <button class="btn primary" type="submit" id="checkout-submit"<?= ($needCodeStep || $needsOnlinePay) ? '' : ' data-confirm="Send your booking request to the resort now?" data-confirm-title="Request booking" data-confirm-ok="Yes, send request"' ?>><?= h($btnText) ?></button>
      <span class="ck-trust-note"><svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6z"/><path d="M9 12l2 2 4-4"/></svg> Direct resort verification</span>
    </div>
  </form>
  <?php endif; ?>

  <aside class="panel summary-card is-fintech" aria-label="Booking summary">
    <div class="sum-head">
      <span class="sum-eyebrow"><?= $isCottage ? 'Day-use cottage' : 'Overnight stay' ?></span>
      <h2><?= h($config['resort']) ?></h2>
      <?php if (!empty($resort['location'])): ?><p class="sum-addr"><?= h($resort['location']) ?></p><?php endif; ?>
    </div>
    <?php $sp = $type ? room_photos($type['type_name']) : []; ?>
    <?php if ($sp): ?><div class="sc-photo" style="background-image:url('<?= h($sp[0]['url']) ?>')"></div><?php endif; ?>
    <dl class="facts">
      <?php if ($isCottage): ?><dt>Cottage</dt><dd><?= h($cottage['name']) ?> × 1</dd>
      <?php elseif ($isEx): ?><dt>Booking</dt><dd><?= h(scope_label(['booking_scope' => $scope, 'building_name' => $target['name'], 'pool_name' => $target['name']])) ?></dd>
      <?php else: ?><dt>Room</dt><dd><?= h($type['type_name']) ?> × <?= $roomsReq ?></dd><?php endif; ?>
      <?php if ($isCottage): ?>
        <dt>Visit date</dt><dd><?= h(fdate($in)) ?> <span class="muted">(Day use)</span></dd>
      <?php else: ?>
        <dt>Check-in</dt><dd><?= h(fdate($in)) ?><br><span class="muted">from <?= h($config['checkin_time']) ?></span></dd>
        <dt>Check-out</dt><dd><?= h(fdate($out)) ?><br><span class="muted">by <?= h($config['checkout_time']) ?></span></dd>
        <dt>Nights</dt><dd><?= $n ?></dd>
      <?php endif; ?>
      <dt>Guests</dt><dd data-summary-guests><?= h(plural($guests, 'guest')) ?></dd>
    </dl>
    <?php
      $initTotal     = $roomTotal + $addonSum;
      $initDp        = $needsOnlinePay ? calc_downpayment($initTotal, $dpPct) : 0.0;
      $initDueResort = max(0.0, round($initTotal - $initDp, 2));
    ?>
    <dl class="facts totals">
      <?php if ($isCottage): ?>
        <dt>Cottage (× 1)</dt><dd class="num"><?= h(money($cottage['rate'])) ?></dd>
        <dt id="ent-row-lbl"<?= $cottageEnt['total'] > 0.004 ? '' : ' hidden' ?>>Entrance (<span data-summary-guests><?= h(plural($guests, 'guest')) ?></span>)</dt>
        <dd class="num" id="ent-row-val"<?= $cottageEnt['total'] > 0.004 ? '' : ' hidden' ?>><?= h(money($cottageEnt['total'])) ?></dd>
      <?php else: ?>
        <dt><?= $isEx ? 'Price' : 'Rooms' ?></dt><dd class="num"><?= h(money($roomTotal)) ?></dd>
      <?php endif; ?>
      <dt>Add-ons</dt><dd class="num" id="addon-total"><?= h(money($addonSum)) ?></dd>
      <dt id="rv-est-label" hidden>Resort voucher</dt><dd class="num" id="rv-est-val" hidden>−<?= h(money(0)) ?></dd>
      <dt id="pv-est-label" hidden>Platform voucher</dt><dd class="num" id="pv-est-val" hidden>−<?= h(money(0)) ?></dd>
      <dt id="disc-est-label" hidden>Est. discount <small class="muted">(pending approval)</small></dt><dd class="num" id="disc-est-val" hidden>−<?= h(money(0)) ?></dd>
      <dt>Original total</dt><dd class="num strong" id="grand-total"><?= h(money($initTotal)) ?></dd>
      <dt id="net-est-label" hidden>Total after voucher / discount</dt><dd class="num strong" id="net-est-val" hidden><?= h(money($initTotal)) ?></dd>
    </dl>
    <?php if ($needsOnlinePay): ?>
    <div class="sum-highlight">
      <div class="sum-hi-row">
        <span>Next step (<?= $dpPct ?>% downpayment)</span>
        <strong id="due-now"><?= h(money($initDp)) ?></strong>
      </div>
      <div class="sum-hi-sub">
        <span>Balance at resort</span>
        <span id="due-resort"><?= h(money($initDueResort)) ?></span>
      </div>
    </div>
    <?php endif; ?>
    <p class="muted sum-foot-note" id="summary-pay-note">
      <?= $needsOnlinePay ? 'Next step: Send via GCash or Maya and upload screenshot.' : ($onlinePayOn ? 'Pay at the resort or via GCash / Maya.' : 'Pay at the resort.') ?>
    </p>
  </aside>
</div>

<script>
(function () {
  var cur = <?= json_encode($config['currency'], JSON_UNESCAPED_UNICODE) ?>;
  var isCottage = <?= json_encode($isCottage) ?>;
  var cottageBaseRate = <?= json_encode($isCottage ? (float)$cottage['rate'] : 0.0) ?>;
  var adultEntRate = <?= json_encode($isCottage ? (float)$cottageEnt['adult_rate'] : 0.0) ?>;
  var childEntRate = <?= json_encode($isCottage ? (float)$cottageEnt['child_rate'] : 0.0) ?>;
  var roomTotal = <?= json_encode($roomTotal) ?>;
  var totalGuests = <?= json_encode(max(1, (int)$guests)) ?>;
  var needsDp = <?= json_encode($needsOnlinePay) ?>;
  var dpPct = <?= json_encode($dpPct) ?>;
  var rows = document.querySelectorAll('.addon-row');
  var addonEl = document.getElementById('addon-total');
  var grandEl = document.getElementById('grand-total');
  var dueNowEl = document.getElementById('due-now');
  var dueResEl = document.getElementById('due-resort');
  var discSel = document.getElementById('discount-choice');
  var discWrap = document.getElementById('discount-id-wrap');
  var srCountIn = document.getElementById('claimed-senior-count');
  var voucherMap = <?= json_encode($voucherJsMap ?? ['resort' => [], 'platform' => []], JSON_UNESCAPED_UNICODE) ?>;
  var rvIn = document.getElementById('resort-voucher-code');
  var pvIn = document.getElementById('platform-voucher-code');
  var rvLblEl = document.getElementById('rv-est-label');
  var rvValEl = document.getElementById('rv-est-val');
  var pvLblEl = document.getElementById('pv-est-label');
  var pvValEl = document.getElementById('pv-est-val');
  var discLblEl = document.getElementById('disc-est-label');
  var discValEl = document.getElementById('disc-est-val');
  var netLblEl = document.getElementById('net-est-label');
  var netValEl = document.getElementById('net-est-val');
  var entLblEl = document.getElementById('ent-row-lbl');
  var entValEl = document.getElementById('ent-row-val');
  var bookerTypeSel = document.querySelector('select[name="booker_type"]');
  if (!grandEl) return;

  function fmt(v) { return cur + v.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }

  function calcVoucher(v, gross) {
    if (!v || gross <= 0.004) return 0;
    if (v.min_spend > 0.004 && gross + 0.004 < v.min_spend) return 0;
    if (v.kind === 'fixed') return Math.round(Math.min(gross * 0.90, v.value) * 100) / 100;
    var amt = Math.round(gross * Math.min(90, v.value)) / 100;
    if (v.max_discount && v.max_discount > 0.004) amt = Math.min(amt, Math.round(v.max_discount * 100) / 100);
    return amt;
  }

  function recalcPartyAndSenior(autoSelectSenior) {
    var compTypeSels = document.querySelectorAll('select.comp-type');
    var adultsCnt = 1; // primary booker is Adult or Senior
    var childCnt = 0;
    var sr = 0;
    if (bookerTypeSel && bookerTypeSel.value === 'Senior') sr++;
    compTypeSels.forEach(function (s) {
      if (s.value === 'Child') {
        childCnt++;
      } else {
        adultsCnt++;
        if (s.value === 'Senior') sr++;
      }
    });
    totalGuests = Math.max(1, adultsCnt + childCnt);
    var guestLabel = totalGuests + (totalGuests === 1 ? ' guest' : ' guests');
    document.querySelectorAll('[data-summary-guests]').forEach(function (el) { el.textContent = guestLabel; });
    document.querySelectorAll('[data-max-pax]').forEach(function (el) { el.textContent = String(totalGuests); });
    if (srCountIn) {
      srCountIn.max = String(totalGuests);
      if (parseInt(srCountIn.value, 10) > totalGuests) {
        srCountIn.value = String(totalGuests);
      }
    }
    if (isCottage) {
      var entSum = Math.round((adultsCnt * adultEntRate + childCnt * childEntRate) * 100) / 100;
      roomTotal = Math.round((cottageBaseRate + entSum) * 100) / 100;
      if (entLblEl && entValEl) {
        entLblEl.hidden = entSum <= 0.004;
        entValEl.hidden = entSum <= 0.004;
        entValEl.textContent = fmt(entSum);
      }
    }
    if (autoSelectSenior && sr > 0 && srCountIn) {
      srCountIn.value = String(Math.min(totalGuests, sr));
      if (discSel && discSel.value === 'none') {
        discSel.value = 'Senior';
      }
    }
    update();
  }

  if (bookerTypeSel) bookerTypeSel.addEventListener('change', function () { recalcPartyAndSenior(true); });
  document.addEventListener('companions:change', function () { recalcPartyAndSenior(true); });

  function update() {
    var sum = 0;
    rows.forEach(function (row) {
      var box = row.querySelector('input[type="checkbox"]');
      var qty = row.querySelector('input[type="number"]');
      if (box && box.checked) sum += (+box.dataset.price) * Math.max(1, Math.min(20, +(qty ? qty.value : 1) || 1));
    });
    var total = Math.round((roomTotal + sum) * 100) / 100;
    if (addonEl) addonEl.textContent = fmt(sum);
    grandEl.textContent = fmt(total);

    var maxVCap = Math.round(total * 90) / 100;
    var rvCode = rvIn ? rvIn.value.trim().toUpperCase() : '';
    var pvCode = pvIn ? pvIn.value.trim().toUpperCase() : '';
    var rvObj = (voucherMap.resort && rvCode) ? voucherMap.resort[rvCode] : null;
    var pvObj = (voucherMap.platform && pvCode) ? voucherMap.platform[pvCode] : null;
    var rvAmt = Math.min(maxVCap, calcVoucher(rvObj, total));
    var pvAmt = Math.min(Math.max(0, Math.round((maxVCap - rvAmt) * 100) / 100), calcVoucher(pvObj, total));
    var afterVouchers = Math.max(0, Math.round((total - rvAmt - pvAmt) * 100) / 100);

    if (rvLblEl && rvValEl) {
      var showRv = rvAmt > 0.004;
      rvLblEl.hidden = !showRv;
      rvValEl.hidden = !showRv;
      if (showRv) {
        rvLblEl.textContent = 'Resort voucher (' + rvCode + ')';
        rvValEl.textContent = '−' + fmt(rvAmt);
      }
    }
    if (pvLblEl && pvValEl) {
      var showPv = pvAmt > 0.004;
      pvLblEl.hidden = !showPv;
      pvValEl.hidden = !showPv;
      if (showPv) {
        pvLblEl.textContent = 'Platform voucher (' + pvCode + ')';
        pvValEl.textContent = '−' + fmt(pvAmt);
      }
    }

    var pct = 0;
    var isStatutory = false;
    var val = discSel ? discSel.value : 'none';
    if (discSel && discSel.selectedOptions && discSel.selectedOptions[0]) {
      var opt = discSel.selectedOptions[0];
      pct = parseFloat(opt.getAttribute('data-pct') || '0') || 0;
      isStatutory = opt.getAttribute('data-is-statutory') === '1';
    }
    if (discWrap) discWrap.hidden = !isStatutory;

    var discAmt = 0;
    var netTotal = afterVouchers;
    var srCnt = srCountIn ? Math.max(1, Math.min(totalGuests, parseInt(srCountIn.value, 10) || 1)) : 1;

    if (val === 'Senior' || val === 'PWD') {
      var vatExcl = afterVouchers / 1.12;
      var perPax = vatExcl / totalGuests;
      var srShare = (perPax * 0.80) * srCnt;
      var regShare = (perPax * 1.12) * (totalGuests - srCnt);
      netTotal = Math.round((srShare + regShare) * 100) / 100;
      discAmt = Math.max(0, Math.round((afterVouchers - netTotal) * 100) / 100);
    } else if (pct > 0) {
      discAmt = Math.round(afterVouchers * pct) / 100;
      netTotal = Math.max(0, Math.round((afterVouchers - discAmt) * 100) / 100);
    }

    if (discLblEl && discValEl && netLblEl && netValEl) {
      var showDisc = discAmt > 0.004;
      var showNet = showDisc || rvAmt > 0.004 || pvAmt > 0.004;
      discLblEl.hidden = !showDisc;
      discValEl.hidden = !showDisc;
      netLblEl.hidden = !showNet;
      netValEl.hidden = !showNet;
      if (showDisc) {
        discValEl.textContent = '−' + fmt(discAmt) + (isStatutory ? ' (' + srCnt + '/' + totalGuests + ' pax pro-rated)' : ' (' + pct + '%)');
      }
      if (showNet) {
        netValEl.textContent = fmt(netTotal);
      }
    }

    if (needsDp && dueNowEl && dueResEl) {
      var dpAmt = dpPct >= 100 ? afterVouchers : Math.round(afterVouchers * dpPct) / 100;
      dueNowEl.textContent = fmt(dpAmt);
      var balAfterApproval = Math.round((netTotal - dpAmt) * 100) / 100;
      dueResEl.textContent = balAfterApproval < -0.004
        ? (fmt(0) + ' (' + fmt(Math.abs(balAfterApproval)) + ' refund/credit at check-in)')
        : fmt(Math.max(0, balAfterApproval));
    }
  }
  rows.forEach(function (row) {
    row.querySelectorAll('input').forEach(function (i) { i.addEventListener('input', update); i.addEventListener('change', update); });
  });
  if (rvIn) { rvIn.addEventListener('input', update); rvIn.addEventListener('change', update); }
  if (pvIn) { pvIn.addEventListener('input', update); pvIn.addEventListener('change', update); }
  document.addEventListener('click', function (e) {
    var chip = e.target.closest ? e.target.closest('[data-voucher-pick]') : null;
    if (!chip) return;
    var targetIn = document.getElementById(chip.getAttribute('data-voucher-pick'));
    if (!targetIn) return;
    var code = chip.getAttribute('data-code') || '';
    targetIn.value = targetIn.value.trim().toUpperCase() === code ? '' : code;
    update();
  });
  if (discSel) discSel.addEventListener('change', update);
  if (srCountIn) {
    srCountIn.addEventListener('input', update);
    srCountIn.addEventListener('change', update);
  }
  update();
})();
</script>
<?php site_end();
