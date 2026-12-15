<?php
declare(strict_types=1);

// Shared 9-step resort setup wizard used by both:
//   - admin/resort_new.php ($wizMode = 'admin')
//   - apply_resort.php     ($wizMode = 'apply')

require_once __DIR__ . '/resort_admin.php';
require_once __DIR__ . '/gallery.php';

$wizMode     = ($wizMode ?? 'admin') === 'apply' ? 'apply' : 'admin';
$isApply     = $wizMode === 'apply';
$self        = $self ?? ($isApply ? 'apply_resort.php' : 'resort_new.php');
$assetPrefix = $isApply ? '' : '../';
$staffMember = $staffMember ?? null;

$STEPS = [
    1 => ['basics',        'The basics',                     'Basics'],
    2 => ['contact',       'Contact and stay rules',         'Contact'],
    3 => ['accommodation', 'Structures, room types & rooms', 'Structures'],
    4 => ['cottages',      'Cottages (day use)',             'Cottages'],
    5 => ['pools',         'Pools',                          'Pools'],
    6 => ['services',      'Services',                       'Services'],
    7 => ['pricelist',     'Entrance fees',                  'Entrance'],
    8 => ['photos',        'Resort photos',                  'Photos'],
    9 => ['finish',        $isApply ? 'Verification & submit' : 'Finish', $isApply ? 'Verify & Submit' : 'Finish'],
];

$LISTS = [
    'cottages' => [
        'table' => 'price_item', 'pk' => 'price_item_id', 'singular' => 'Cottage', 'order' => 'sort_order, item_name', 'optional' => true,
        'fixed_category' => 'Cottage (day use)', 'where' => "category = 'Cottage (day use)'",
        'photo_field' => 'cottage_photos',
        'intro' => 'Day-use cottages guests can reserve. Skip this if the resort has no day-use cottages.',
        'fields' => [
            ['name' => 'item_name',          'label' => 'Cottage name',              'type' => 'text',   'required' => true, 'max' => 80],
            ['name' => 'price',              'label' => 'Price',                     'type' => 'number', 'required' => true, 'min' => 0, 'step' => '0.01'],
            ['name' => 'unit',               'label' => 'Per',                       'type' => 'text',   'required' => true, 'max' => 40, 'default' => 'per cottage'],
            ['name' => 'max_guests',         'label' => 'Max guests',                'type' => 'number', 'required' => true, 'int' => true, 'min' => 1, 'maxv' => 200, 'default' => 15],
            ['name' => 'quantity_available', 'label' => 'Units available',           'type' => 'number', 'required' => true, 'int' => true, 'min' => 1, 'maxv' => 200, 'default' => 5],
            ['name' => 'note',               'label' => 'Note (shown under the name)', 'type' => 'text', 'max' => 160],
            ['name' => 'cottage_photos',     'label' => 'Cottage photos (optional)', 'type' => 'file_multi'],
        ],
        'cols' => [['Photo', 'item_name', 'room_photo'], ['Name', 'item_name'], ['Price', 'price', 'money'], ['Max guests', 'max_guests'], ['Units', 'quantity_available']],
    ],
    'pools' => [
        'table' => 'pool', 'pk' => 'pool_id', 'singular' => 'Pool', 'order' => 'name', 'optional' => true,
        'intro' => 'Does the resort have a pool? Add it here. If you leave the whole-pool price empty, guests simply can’t book the pool by itself. No pool? Skip this step.',
        'fields' => [
            ['name' => 'name',         'label' => 'Name',                       'type' => 'text',   'required' => true, 'max' => 80],
            ['name' => 'max_guests',   'label' => 'Max guests at once',         'type' => 'number', 'required' => true, 'int' => true, 'min' => 1, 'maxv' => 500, 'default' => 20],
            ['name' => 'rate_per_day', 'label' => 'Whole-pool price per day',   'type' => 'number', 'min' => 0, 'step' => '0.01'],
            ['name' => 'description',  'label' => 'Short description',          'type' => 'text',   'max' => 300],
            ['name' => 'photo',        'label' => 'Pool photo (optional)',      'type' => 'file_single', 'dir' => 'pools'],
        ],
        'cols' => [['Photo', 'photo', 'image'], ['Name', 'name'], ['Max guests', 'max_guests'], ['Whole pool per day', 'rate_per_day', 'money']],
    ],
    'services' => [
        'table' => 'service', 'pk' => 'service_id', 'singular' => 'Service', 'order' => 'category, service_name', 'optional' => true,
        'intro' => 'Extras guests can add to a booking, such as breakfast, an airport pickup or an island trip. Skip this if you want to add them later.',
        'fields' => [
            ['name' => 'service_name', 'label' => 'Name',       'type' => 'text',   'required' => true, 'max' => 80],
            ['name' => 'category',     'label' => 'Category',   'type' => 'text',   'max' => 40, 'placeholder' => 'Dining, Activity, Transport…'],
            ['name' => 'unit_price',   'label' => 'Unit price', 'type' => 'number', 'required' => true, 'min' => 0, 'step' => '0.01'],
        ],
        'cols' => [['Name', 'service_name'], ['Category', 'category'], ['Unit price', 'unit_price', 'money']],
    ],
    'pricelist' => [
        'table' => 'price_item', 'pk' => 'price_item_id', 'singular' => 'Entrance fee', 'order' => 'sort_order, item_name', 'optional' => true,
        'fixed_category' => 'Entrance fee', 'where' => "category = 'Entrance fee'",
        'intro' => 'Public entrance fees for day-use visitors. Skip this if the resort has none.',
        'fields' => [
            ['name' => 'item_name', 'label' => 'Name',  'type' => 'text',   'required' => true, 'max' => 80],
            ['name' => 'price',     'label' => 'Price', 'type' => 'number', 'required' => true, 'min' => 0, 'step' => '0.01'],
            ['name' => 'unit',      'label' => 'Per',   'type' => 'text',   'required' => true, 'max' => 40, 'default' => 'per person'],
            ['name' => 'note',      'label' => 'Note (shown under the name)', 'type' => 'text', 'max' => 160],
        ],
        'cols' => [['Name', 'item_name'], ['Price', 'price', 'money'], ['Per', 'unit']],
    ],
];

if (!function_exists('wiz_read')) {
    function wiz_read(array $fields, array $post): array
    {
        $data = [];
        foreach ($fields as $f) {
            if (in_array($f['type'] ?? '', ['file_multi', 'file_single'], true)) {
                continue;
            }
            $v = trim((string)($post[$f['name']] ?? ''));
            $label = mb_strtolower($f['label']);
            if (!empty($f['required']) && $v === '') {
                throw new RuntimeException($f['label'] . ' is required.');
            }
            if ($v !== '' && isset($f['max']) && mb_strlen($v) > $f['max']) {
                throw new RuntimeException('Keep the ' . $label . ' under ' . $f['max'] . ' characters.');
            }
            if ($v !== '' && $f['type'] === 'number') {
                if (!is_numeric($v) || (!empty($f['int']) && !ctype_digit($v))) {
                    throw new RuntimeException('The ' . $label . ' must be ' . (!empty($f['int']) ? 'a whole number.' : 'a number.'));
                }
                if (isset($f['min']) && (float)$v < $f['min']) {
                    throw new RuntimeException('The ' . $label . ' can’t be less than ' . $f['min'] . '.');
                }
                if (isset($f['maxv']) && (float)$v > $f['maxv']) {
                    throw new RuntimeException('The ' . $label . ' can’t be more than ' . $f['maxv'] . '.');
                }
            }
            if ($v !== '' && $f['type'] === 'select' && !in_array($v, $f['options'], true)) {
                throw new RuntimeException($f['label'] . ' isn’t a valid choice.');
            }
            $data[$f['name']] = $v === '' ? null : $v;
        }
        return $data;
    }

    function wiz_room_numbers(string $text): array
    {
        $out = [];
        foreach (preg_split('/[\s,;]+/', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $tok) {
            if (preg_match('/^(\d{1,6})-(\d{1,6})$/', $tok, $m)) {
                [$a, $b] = [(int)$m[1], (int)$m[2]];
                if ($b < $a || $b - $a > 99) {
                    throw new RuntimeException('“' . $tok . '” isn’t a usable range. Use something like 101-110 (up to 100 rooms).');
                }
                $pad = (strlen($m[1]) > 1 && $m[1][0] === '0') ? strlen($m[1]) : 0;
                for ($i = $a; $i <= $b; $i++) {
                    $out[] = $pad ? str_pad((string)$i, $pad, '0', STR_PAD_LEFT) : (string)$i;
                }
            } elseif (preg_match('/^[A-Za-z0-9]{1,10}$/', $tok)) {
                $out[] = $tok;
            } else {
                throw new RuntimeException('“' . mb_strimwidth($tok, 0, 20, '…') . '” isn’t a valid room number. Use letters and numbers only (up to 10 characters).');
            }
        }
        $out = array_values(array_unique($out));
        if (!$out) {
            throw new RuntimeException('Enter at least one room number.');
        }
        if (count($out) > 100) {
            throw new RuntimeException('Add up to 100 rooms at a time.');
        }
        foreach ($out as $n) {
            if (strlen($n) > 10) {
                throw new RuntimeException('Room numbers can be at most 10 characters.');
            }
        }
        return $out;
    }

    function wiz_count(PDO $pdo, string $table, int $rid): int
    {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM $table WHERE resort_id = ?");
        $stmt->execute([$rid]);
        return (int)$stmt->fetchColumn();
    }

    function wiz_save_single_photo(string $field, string $dirName, string $resortSlug, int $rid): ?string
    {
        $bf = $_FILES[$field] ?? null;
        if (!$bf || ($bf['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        if (in_array($bf['error'] ?? 0, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || ($bf['size'] ?? 0) > 8 * 1024 * 1024) {
            throw new RuntimeException('Photo must be under 8 MB.');
        }
        if (($bf['error'] ?? 0) !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Could not upload the photo.');
        }
        $inf = @getimagesize($bf['tmp_name']);
        $ext = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'][$inf[2] ?? 0] ?? null;
        if (!$ext) {
            throw new RuntimeException('Use JPG, PNG, or WebP photos only.');
        }
        $targetDir = __DIR__ . '/../assets/' . $dirName;
        if (!is_dir($targetDir) && !mkdir($targetDir, 0755, true)) {
            throw new RuntimeException('Could not create the photos folder.');
        }
        $fileName = ($resortSlug !== '' ? $resortSlug : ('resort-' . $rid)) . '-' . uniqid() . '.' . $ext;
        if (!move_uploaded_file($bf['tmp_name'], $targetDir . '/' . $fileName)) {
            return null;
        }
        return $dirName . '/' . $fileName;
    }

    function wiz_save_multi_photos(?array $up, string $resortSlug, string $itemName): void
    {
        if (!$up || !is_array($up['name'] ?? null) || $resortSlug === '' || $itemName === '') {
            return;
        }
        $newSlug = slugify($itemName);
        if ($newSlug === '') {
            return;
        }
        $roomDir  = __DIR__ . '/../assets/rooms/' . $resortSlug;
        $existing = is_dir($roomDir) ? (glob($roomDir . '/' . $newSlug . '-*') ?: []) : [];
        $nextNum  = 1;
        foreach ($existing as $ep) {
            if (preg_match('/^' . preg_quote($newSlug, '/') . '-(\d+)\.(jpe?g|png|webp)$/i', basename($ep), $em)) {
                $nextNum = max($nextNum, (int)$em[1] + 1);
            }
        }
        foreach ($up['name'] as $idx => $_) {
            $err = $up['error'][$idx] ?? UPLOAD_ERR_NO_FILE;
            if ($err === UPLOAD_ERR_NO_FILE) { continue; }
            if (in_array($err, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || ($up['size'][$idx] ?? 0) > 8 * 1024 * 1024) {
                throw new RuntimeException('Each photo must be under 8 MB.');
            }
            if ($err !== UPLOAD_ERR_OK) {
                throw new RuntimeException('One of the photos could not be uploaded.');
            }
            $inf = @getimagesize($up['tmp_name'][$idx]);
            $ext = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'][$inf[2] ?? 0] ?? null;
            if (!$ext) {
                throw new RuntimeException('Use JPG, PNG, or WebP photos only.');
            }
            if (!is_dir($roomDir) && !mkdir($roomDir, 0755, true)) {
                throw new RuntimeException('Could not create the photos folder.');
            }
            move_uploaded_file($up['tmp_name'][$idx], $roomDir . '/' . $newSlug . '-' . $nextNum . '.' . $ext);
            $nextNum++;
        }
    }

    function wiz_save_verification_doc(?array $up, string $prefix, string $label): string
    {
        if (!$up || !is_array($up) || (int)($up['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Upload a photo or PDF of your ' . $label . '.');
        }
        if ((int)($up['size'] ?? 0) > 8 * 1024 * 1024) {
            throw new RuntimeException($label . ' file must be under 8 MB.');
        }
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime  = (string)$finfo->file((string)$up['tmp_name']);
        $extMap = [
            'image/jpeg'      => 'jpg',
            'image/png'       => 'png',
            'image/webp'      => 'webp',
            'application/pdf' => 'pdf',
        ];
        if (!isset($extMap[$mime])) {
            throw new RuntimeException('Upload a JPG, PNG, WebP image or PDF document for your ' . $label . '.');
        }
        $dir = __DIR__ . '/../uploads/permits';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $fileName = $prefix . '-' . bin2hex(random_bytes(8)) . '.' . $extMap[$mime];
        if (!@move_uploaded_file((string)$up['tmp_name'], $dir . '/' . $fileName)) {
            throw new RuntimeException('Could not save the uploaded ' . $label . '. Please try again.');
        }
        return $fileName;
    }

    function wiz_field(array $f, array $vals): void
    {
        $name = h($f['name']);
        $val = h($vals[$f['name']] ?? ($f['default'] ?? ''));
        $req = !empty($f['required']) ? ' required' : '';
        $wide = in_array($f['type'], ['file_multi', 'file_single'], true) ? ' class="wide"' : '';
        echo '<label' . $wide . '><span>' . h($f['label']) . '</span>';
        if ($f['type'] === 'file_multi') {
            echo '<input type="file" name="' . $name . '[]" accept="image/jpeg,image/png,image/webp" multiple>';
        } elseif ($f['type'] === 'file_single') {
            echo '<input type="file" name="' . $name . '" accept="image/jpeg,image/png,image/webp">';
        } elseif ($f['type'] === 'select') {
            echo '<select name="' . $name . '"' . $req . '>';
            foreach ($f['options'] as $o) {
                echo '<option value="' . h($o) . '"' . (($vals[$f['name']] ?? '') === $o ? ' selected' : '') . '>' . h($o) . '</option>';
            }
            echo '</select>';
        } elseif ($f['type'] === 'number') {
            echo '<input type="number" name="' . $name . '" value="' . $val . '"' . $req
               . ' min="' . h($f['min'] ?? 0) . '"' . (isset($f['maxv']) ? ' max="' . h($f['maxv']) . '"' : '') . ' step="' . h($f['step'] ?? '1') . '" inputmode="decimal">';
        } else {
            echo '<input name="' . $name . '" value="' . $val . '"' . $req . ' maxlength="' . (int)($f['max'] ?? 120) . '"'
               . (!empty($f['placeholder']) ? ' placeholder="' . h($f['placeholder']) . '"' : '') . '>';
        }
        echo '</label>';
    }
}

// ---------- Which resort are we setting up? ----------
$appId = 0;
if ($isApply) {
    if (isset($_GET['new']) && $_GET['new'] === '1') {
        unset($_SESSION['apply_wizard']);
    }
    $sessWiz = is_array($_SESSION['apply_wizard'] ?? null) ? $_SESSION['apply_wizard'] : [];
    $rid     = (int)($sessWiz['resort_id'] ?? 0);
    $appId   = (int)($sessWiz['app_id'] ?? 0);
    if ($rid > 0 && $appId > 0) {
        $chkApp = $pdo->prepare("SELECT * FROM resort_application WHERE app_id = ? AND created_resort_id = ? AND status = 'Draft'");
        $chkApp->execute([$appId, $rid]);
        $appRow = $chkApp->fetch();
        $res    = $appRow ? resort_by_id($pdo, $rid) : null;
        if (!$res || !$appRow) {
            unset($_SESSION['apply_wizard']);
            $rid   = 0;
            $appId = 0;
        }
    } else {
        $rid   = 0;
        $appId = 0;
        $res   = null;
    }
} else {
    $rid = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
    $res = $rid > 0 ? resort_by_id($pdo, $rid) : null;
    if ($rid > 0 && !$res) {
        flash('That resort no longer exists.', 'error');
        redirect('resorts.php');
    }
}

$step = (int)($_GET['step'] ?? $_POST['step'] ?? 1);
$step = ($res && isset($STEPS[$step])) ? $step : 1;
$key  = $STEPS[$step][0];
$L    = $LISTS[$key] ?? null;
$form = [];
$to   = fn(int $n): string => $isApply ? ($self . '?step=' . $n) : ($self . '?id=' . $rid . '&step=' . $n);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$_POST && !$_FILES && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    flash('Those files are too big to send at once (the limit is ' . review_size_label(review_media_limits()['post_bytes']) . ' for everything together). Upload fewer files at a time.', 'error');
    redirect($res ? $to($step) : $self);
}

// ---------- Save ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($step === 1) {
            $d = resort_read_post($_POST + ['checkin_time' => $res['checkin_time'] ?? '2:00 PM', 'checkout_time' => $res['checkout_time'] ?? '12:00 NN']);
            if ($isApply && stripos((string)($_POST['loc_city'] ?? ''), 'Zamboanga') === false) {
                throw new RuntimeException('Only resorts located in Zamboanga City can apply right now.');
            }
            $igPost   = ucfirst(strtolower(trim((string)($_POST['loc_island_group'] ?? ''))));
            $islGroup = in_array($igPost, ['Luzon', 'Visayas', 'Mindanao'], true)
                ? $igPost
                : infer_island_group($d['region'], $d['province'], $d['location']);
            if (!$isApply) {
                $myIsl = super_island_scope($staffMember);
                if ($myIsl !== null && $islGroup !== $myIsl) {
                    throw new RuntimeException("You can only create or edit resorts located in $myIsl.");
                }
            }
            if (!$res) {
                $slug  = unique_slug($pdo, (string)$d['name']);
                $cover = resort_save_cover($slug);
                $pdo->beginTransaction();
                $pdo->prepare('INSERT INTO resort (slug, name, tagline, description, location, province, region, island_group, latitude, longitude, theme, hero_image, is_active, sort_order)
                               VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, (SELECT COALESCE(MAX(r.sort_order), 0) + 1 FROM resort r))')
                    ->execute([$slug, $d['name'], $d['tagline'], $d['description'], $d['location'], $d['province'], $d['region'], $islGroup, $d['latitude'], $d['longitude'], $d['theme'], $cover]);
                $rid = (int)$pdo->lastInsertId();
                if ($isApply) {
                    $guestId = (int)($_SESSION['guest_id'] ?? 0);
                    $pdo->prepare(
                        "INSERT INTO resort_application
                            (resort_name, island_group, region, province, location, description, contact_name, contact_email, contact_phone, password_hash, guest_id, status, created_resort_id)
                         VALUES (?, ?, ?, ?, ?, ?, '', '', '', '', ?, 'Draft', ?)"
                    )->execute([$d['name'], $islGroup, $d['region'], $d['province'], $d['location'], $d['description'], $guestId > 0 ? $guestId : null, $rid]);
                    $appId = (int)$pdo->lastInsertId();
                    $_SESSION['apply_wizard'] = ['app_id' => $appId, 'resort_id' => $rid];
                    flash('“' . $d['name'] . '” draft started. Complete the remaining steps and submit your business permit & ID on the last step.');
                } else {
                    flash('“' . $d['name'] . '” is saved as a hidden draft. It only goes live when you finish the last step.');
                }
                $pdo->commit();
            } else {
                $cover = resort_save_cover($res['slug']);
                $vals = [$d['name'], $d['tagline'], $d['description'], $d['location'], $d['province'], $d['region'], $islGroup, $d['latitude'], $d['longitude'], $d['theme']];
                if ($cover !== null) {
                    $vals[] = $cover;
                }
                $vals[] = $rid;
                $pdo->prepare('UPDATE resort SET name = ?, tagline = ?, description = ?, location = ?, province = ?, region = ?, island_group = ?, latitude = ?, longitude = ?, theme = ?' . ($cover !== null ? ', hero_image = ?' : '') . ' WHERE resort_id = ?')->execute($vals);
                if ($isApply && $appId > 0) {
                    $pdo->prepare('UPDATE resort_application SET resort_name = ?, island_group = ?, region = ?, province = ?, location = ?, description = ? WHERE app_id = ?')
                        ->execute([$d['name'], $islGroup, $d['region'], $d['province'], $d['location'], $d['description'], $appId]);
                }
                flash('Saved.');
            }
            redirect($isApply ? ($self . '?step=2') : ($self . '?id=' . $rid . '&step=2'));
        }

        if (!$res) {
            redirect($self);
        }

        if ($step === 2) {
            $d = resort_read_post($_POST + [
                'name'     => $res['name'],
                'location' => $res['location'],
                'province' => $res['province'],
            ]);
            $pdo->prepare('UPDATE resort SET contact_email = ?, contact_phone = ?, checkin_time = ?, checkout_time = ?, free_cancel_days = ?, cancellation_fee_percent = ?, allow_cancellation = ?, online_payment_enabled = ?, downpayment_percent = ?, gcash_name = ?, gcash_number = ?, maya_name = ?, maya_number = ? WHERE resort_id = ?')
                ->execute([$d['contact_email'], $d['contact_phone'], $d['checkin_time'], $d['checkout_time'], $d['free_cancel_days'], $d['cancellation_fee_percent'], $d['allow_cancellation'], $d['online_payment_enabled'], $d['downpayment_percent'], $d['gcash_name'], $d['gcash_number'], $d['maya_name'], $d['maya_number'], $rid]);
            if ($isApply && $appId > 0) {
                $pdo->prepare('UPDATE resort_application SET contact_email = ?, contact_phone = ? WHERE app_id = ?')
                    ->execute([(string)($d['contact_email'] ?? ''), (string)($d['contact_phone'] ?? ''), $appId]);
            }
            flash('Saved.');
            redirect($to(3));
        }

        if ($key === 'accommodation') {
            $bFields = [
                ['name' => 'name',        'label' => 'Name',              'type' => 'text', 'required' => true, 'max' => 80],
                ['name' => 'description', 'label' => 'Short description', 'type' => 'text', 'max' => 300],
            ];
            $tFields = [
                ['name' => 'type_name',     'label' => 'Name',              'type' => 'text',   'required' => true, 'max' => 60],
                ['name' => 'max_occupancy', 'label' => 'Max guests',        'type' => 'number', 'required' => true, 'int' => true, 'min' => 1, 'maxv' => 50, 'default' => 2],
                ['name' => 'base_rate',     'label' => 'Rate per night',    'type' => 'number', 'required' => true, 'min' => 0, 'step' => '0.01'],
                ['name' => 'description',   'label' => 'Short description', 'type' => 'text',   'max' => 300],
            ];
            if ($action === 'add_building') {
                $data  = wiz_read($bFields, $_POST);
                $sType = trim((string)($_POST['structure_type'] ?? 'Building'));
                if ($sType === '' || mb_strlen($sType) > 40) {
                    throw new RuntimeException('Enter a structure type under 40 characters (e.g. Building, Nipa Hut, Resthouse).');
                }
                $bMode = (string)($_POST['booking_mode'] ?? 'multi_room') === 'single_unit' ? 'single_unit' : 'multi_room';
                $exRate = trim((string)($_POST['exclusive_rate'] ?? ''));
                $maxG   = (int)($_POST['max_guests'] ?? 4);
                if ($bMode === 'single_unit') {
                    if ($exRate === '' || !is_numeric($exRate) || (float)$exRate <= 0) {
                        throw new RuntimeException('Enter a nightly rate greater than 0 for a single standalone unit.');
                    }
                    if ($maxG < 1 || $maxG > 100) {
                        throw new RuntimeException('Max guests must be between 1 and 100.');
                    }
                }
                $bPhotoPath = wiz_save_single_photo('photo', 'buildings', (string)($res['slug'] ?? ''), $rid);
                $pdo->prepare('INSERT INTO building (resort_id, name, structure_type, booking_mode, exclusive_rate, max_guests, description, photo) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                    ->execute([$rid, $data['name'], $sType, $bMode, ($exRate !== '' && is_numeric($exRate)) ? (float)$exRate : null, max(1, $maxG), $data['description'], $bPhotoPath]);
                flash(h($sType) . ' added.');
                redirect($to($step));
            } elseif ($action === 'remove_building') {
                $pdo->prepare('DELETE FROM building WHERE building_id = ? AND resort_id = ?')->execute([(int)($_POST['item'] ?? 0), $rid]);
                flash('Building removed.');
                redirect($to($step));
            } elseif ($action === 'add_type') {
                $data = wiz_read($tFields, $_POST);
                $tBid = (int)($_POST['building_id'] ?? 0);
                $okTB = $pdo->prepare('SELECT COUNT(*) FROM building WHERE building_id = ? AND resort_id = ?');
                $okTB->execute([$tBid, $rid]);
                if ($tBid <= 0 || !(int)$okTB->fetchColumn()) {
                    throw new RuntimeException('Choose a building for this room type.');
                }
                $pdo->prepare('INSERT INTO room_type (resort_id, building_id, type_name, max_occupancy, base_rate, description) VALUES (?, ?, ?, ?, ?, ?)')
                    ->execute([$rid, $tBid, $data['type_name'], $data['max_occupancy'], $data['base_rate'], $data['description']]);
                wiz_save_multi_photos($_FILES['room_photos'] ?? null, (string)($res['slug'] ?? ''), (string)$data['type_name']);
                flash('Room type added.');
                redirect($to($step));
            } elseif ($action === 'remove_type') {
                $pdo->prepare('DELETE FROM room_type WHERE room_type_id = ? AND resort_id = ?')->execute([(int)($_POST['item'] ?? 0), $rid]);
                flash('Room type removed.');
                redirect($to($step));
            } elseif ($action === 'add_rooms') {
                $bid = (int)($_POST['building_id'] ?? 0);
                $okB = $pdo->prepare('SELECT COUNT(*) FROM building WHERE building_id = ? AND resort_id = ?');
                $okB->execute([$bid, $rid]);
                if ($bid <= 0 || !(int)$okB->fetchColumn()) {
                    throw new RuntimeException('Choose a building.');
                }
                $tStmtCheck = $pdo->prepare('SELECT room_type_id, building_id FROM room_type WHERE room_type_id = ? AND resort_id = ?');
                $tStmtCheck->execute([(int)($_POST['room_type_id'] ?? 0), $rid]);
                $tRowCheck = $tStmtCheck->fetch();
                if (!$tRowCheck) {
                    throw new RuntimeException('Choose a room type.');
                }
                $tExpectedBid = (int)($tRowCheck['building_id'] ?? 0);
                if ($tExpectedBid > 0 && $bid !== $tExpectedBid) {
                    throw new RuntimeException('That room type belongs to a different building.');
                }
                $floor = trim((string)($_POST['floor'] ?? '1'));
                if (!preg_match('/^-?\d{1,2}$/', $floor)) {
                    throw new RuntimeException('The floor must be a whole number.');
                }
                $numbers = wiz_room_numbers((string)($_POST['numbers'] ?? ''));
                $have = $pdo->prepare('SELECT room_number FROM room WHERE resort_id = ?');
                $have->execute([$rid]);
                $taken = array_flip(array_map('mb_strtolower', $have->fetchAll(PDO::FETCH_COLUMN)));
                $new = array_values(array_filter($numbers, fn($n) => !isset($taken[mb_strtolower($n)])));
                $skipped = array_values(array_diff($numbers, $new));
                if (!$new) {
                    throw new RuntimeException('Those room numbers already exist in this resort.');
                }
                $ins = $pdo->prepare('INSERT INTO room (resort_id, building_id, room_type_id, room_number, floor, status) VALUES (?, ?, ?, ?, ?, ?)');
                $pdo->beginTransaction();
                foreach ($new as $n) {
                    $ins->execute([$rid, $bid, (int)$_POST['room_type_id'], $n, (int)$floor, 'Available']);
                }
                $pdo->commit();
                flash(plural(count($new), 'room') . ' added' . ($skipped ? '. Skipped because they already exist: ' . implode(', ', $skipped) : '.'));
                redirect($to($step));
            } elseif ($action === 'remove_room') {
                $pdo->prepare('DELETE FROM room WHERE room_id = ? AND resort_id = ?')->execute([(int)($_POST['item'] ?? 0), $rid]);
                flash('Room removed.');
                redirect($to($step));
            }
        }

        if ($L && $action === 'add') {
            $data = wiz_read($L['fields'], $_POST);
            foreach ($L['fields'] as $lf) {
                if (($lf['type'] ?? '') === 'file_single' && !empty($lf['dir'])) {
                    $savedSingle = wiz_save_single_photo($lf['name'], $lf['dir'], (string)($res['slug'] ?? ''), $rid);
                    if ($savedSingle !== null) {
                        $data[$lf['name']] = $savedSingle;
                    }
                }
            }
            if (!empty($L['fixed_category'])) {
                $data['category'] = $L['fixed_category'];
            }
            if ($L['table'] === 'price_item') {
                $data['sort_order'] = wiz_count($pdo, 'price_item', $rid) + 1;
            }
            $cols = array_keys($data);
            $pdo->prepare('INSERT INTO ' . $L['table'] . ' (resort_id, ' . implode(', ', $cols) . ') VALUES (?, ' . implode(', ', array_fill(0, count($cols), '?')) . ')')
                ->execute(array_merge([$rid], array_values($data)));
            if (!empty($L['photo_field']) && !empty($res['slug']) && !empty($data['item_name'])) {
                wiz_save_multi_photos($_FILES[$L['photo_field']] ?? null, (string)$res['slug'], (string)$data['item_name']);
            }
            flash($L['singular'] . ' added. Add another, or continue when you are done.');
            redirect($to($step));
        }

        if ($L && $action === 'remove') {
            $table = $L['table'];
            $pk    = $L['pk'];
            $pdo->prepare("DELETE FROM $table WHERE $pk = ? AND resort_id = ?")->execute([(int)($_POST['item'] ?? 0), $rid]);
            flash('Removed.');
            redirect($to($step));
        }

        if ($key === 'photos') {
            if (!gallery_available($pdo)) {
                throw new RuntimeException('Resort photos are not set up yet. Run database/upgrade_resort_photos.sql once.');
            }
            if ($action === 'upload') {
                $items = gallery_check_uploads($_FILES, wiz_count($pdo, 'resort_photo', $rid));
                gallery_store($pdo, $rid, $items);
                flash(plural(count($items), 'photo') . ' added. Add more, or continue when you are done.');
                redirect($to($step));
            }
            if ($action === 'remove') {
                flash(gallery_remove($pdo, $rid, (int)($_POST['item'] ?? 0)) ? 'Photo removed.' : 'That photo no longer exists.');
                redirect($to($step));
            }
        }

        if ($key === 'finish') {
            if ($isApply && $action === 'submit_application') {
                $cLast  = trim((string)($_POST['contact_last_name'] ?? ''));
                $cFirst = trim((string)($_POST['contact_first_name'] ?? ''));
                $cMid   = trim((string)($_POST['contact_middle_name'] ?? ''));
                $cPhone = trim((string)($_POST['contact_phone'] ?? ''));
                $cEmail = mb_strtolower(trim((string)($_POST['contact_email'] ?? '')));
                $pass   = (string)($_POST['password'] ?? '');
                $pType  = trim((string)($_POST['permit_type'] ?? ''));
                $pNum   = trim((string)($_POST['permit_number'] ?? ''));
                $idType = trim((string)($_POST['valid_id_type'] ?? ''));

                $permitTypes = ["Mayor's / Business Permit", 'DTI Registration', 'SEC Registration', 'DOT Accreditation'];
                $idTypes     = ['PhilSys / National ID', "Driver's License", 'Passport', 'UMID', 'PRC ID', 'Postal ID', "Voter's ID"];

                if ($cLast === '' || $cFirst === '' || mb_strlen($cLast) > 60 || mb_strlen($cFirst) > 60 || mb_strlen($cMid) > 60) {
                    throw new RuntimeException('Enter the owner or manager’s last name and first name.');
                }
                if ($cPhone === '' || mb_strlen($cPhone) > 40) {
                    throw new RuntimeException('Enter a valid contact phone number.');
                }
                if ($cEmail === '' || mb_strlen($cEmail) > 120 || !filter_var($cEmail, FILTER_VALIDATE_EMAIL)) {
                    throw new RuntimeException('Enter a valid email address for your Resort Admin login.');
                }
                if (strlen($pass) < 8) {
                    throw new RuntimeException('Password must be at least 8 characters.');
                }
                if (!in_array($pType, $permitTypes, true)) {
                    throw new RuntimeException('Select a valid business permit or registration type.');
                }
                if ($pNum === '' || mb_strlen($pNum) > 80) {
                    throw new RuntimeException('Enter your business permit or registration number.');
                }
                if (!in_array($idType, $idTypes, true)) {
                    throw new RuntimeException('Select a valid government ID type.');
                }

                $dupStaff = $pdo->prepare('SELECT COUNT(*) FROM staff WHERE LOWER(email) = LOWER(?) AND archived_at IS NULL');
                $dupStaff->execute([$cEmail]);
                if ((int)$dupStaff->fetchColumn() > 0) {
                    throw new RuntimeException('That email is already linked to a staff or admin account.');
                }
                $dupApp = $pdo->prepare("SELECT COUNT(*) FROM resort_application WHERE LOWER(contact_email) = LOWER(?) AND status = 'Pending' AND app_id <> ?");
                $dupApp->execute([$cEmail, $appId]);
                if ((int)$dupApp->fetchColumn() > 0) {
                    throw new RuntimeException('An application with that email is already pending review.');
                }

                $permitFile = wiz_save_verification_doc($_FILES['permit_file'] ?? null, 'permit', 'business permit');
                $validIdFile = wiz_save_verification_doc($_FILES['valid_id_file'] ?? null, 'valid-id', 'valid government ID');
                $fullName = format_full_name($cFirst, $cMid, $cLast);

                $pdo->beginTransaction();
                $pdo->prepare('UPDATE resort SET contact_email = ?, contact_phone = ?, is_active = 0 WHERE resort_id = ?')
                    ->execute([$cEmail, $cPhone, $rid]);
                $pdo->prepare(
                    "UPDATE resort_application
                        SET contact_name = ?, contact_first_name = ?, contact_middle_name = ?, contact_last_name = ?,
                            contact_email = ?, contact_phone = ?, password_hash = ?,
                            permit_type = ?, permit_number = ?, permit_file = ?,
                            valid_id_type = ?, valid_id_file = ?,
                            status = 'Pending'
                      WHERE app_id = ?"
                )->execute([
                    $fullName, $cFirst, $cMid !== '' ? $cMid : null, $cLast,
                    $cEmail, $cPhone, password_hash($pass, PASSWORD_DEFAULT),
                    $pType, $pNum, $permitFile,
                    $idType, $validIdFile,
                    $appId,
                ]);
                $pdo->commit();

                unset($_SESSION['apply_wizard']);
                redirect($self . '?submitted=' . $appId);
            }

            if (!$isApply && ($action === 'finish' || $action === 'draft')) {
                if ($action === 'draft') {
                    flash('Draft saved. Pick it up again any time from All resorts.');
                    redirect('resorts.php');
                }
                $mLast  = trim((string)($_POST['mgr_last_name'] ?? ''));
                $mFirst = trim((string)($_POST['mgr_first_name'] ?? ''));
                $mMid   = trim((string)($_POST['mgr_middle_name'] ?? ''));
                $mName  = ($mFirst !== '' || $mLast !== '') ? format_full_name($mFirst, $mMid, $mLast) : '';
                $mEmail = strtolower(trim((string)($_POST['mgr_email'] ?? '')));
                $mPass  = (string)($_POST['mgr_password'] ?? '');
                $wantsAdmin = $mLast !== '' || $mFirst !== '' || $mEmail !== '' || $mPass !== '';
                if ($wantsAdmin && ($mLast === '' || $mFirst === '' || !filter_var($mEmail, FILTER_VALIDATE_EMAIL) || strlen($mPass) < 8)) {
                    throw new RuntimeException('For a resort admin account give a last name, first name, valid email, and password of at least 8 characters.');
                }
                $pdo->beginTransaction();
                $pdo->prepare('UPDATE resort SET is_active = ? WHERE resort_id = ?')->execute([empty($_POST['is_active']) ? 0 : 1, $rid]);
                if ($wantsAdmin) {
                    $pdo->prepare('INSERT INTO staff (resort_id, full_name, first_name, middle_name, last_name, role, access, email, password_hash) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
                        ->execute([$rid, $mName, $mFirst, $mMid !== '' ? $mMid : null, $mLast, 'Resort admin', 'Admin', $mEmail, password_hash($mPass, PASSWORD_DEFAULT)]);
                }
                $pdo->commit();
                $_SESSION['admin_resort'] = $rid;
                flash('“' . $res['name'] . '” is set up' . (empty($_POST['is_active']) ? ' and kept hidden for now. Turn on “Open for bookings” in Settings when you are ready.' : ' and open for bookings.'));
                redirect('index.php?resort=' . $rid);
            }
        }
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $form = $_POST;
        $code = (int)($e->errorInfo[1] ?? 0);
        flash($code === 1062
            ? ($key === 'finish' ? 'That email is already used by another staff account.' : 'That one already exists in this resort. Use a different name or number.')
            : ($code === 1451 ? 'That is used by other data (for example rooms), so it can’t be removed yet. Remove those first.' : 'The database rejected that change. Check the values and try again.'), 'error');
    } catch (RuntimeException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $form = $_POST;
        flash($e->getMessage(), 'error');
    }
}

// ---------- Show the step ----------
$title = $isApply
    ? ($res ? 'Set up ' . $res['name'] : 'List your resort')
    : ($res ? 'Set up ' . $res['name'] : 'Add a resort');

if ($isApply) {
    site_start($title, 'apply', 'apply-wizard');
    ?>
<div class="ph-back-row">
  <a class="btn sm page-back" href="resorts.php">&larr; Back to resorts</a>
  <?php if ($res): ?><a class="btn sm" href="<?= h($self) ?>?new=1">Start a new application</a><?php endif; ?>
</div>
<header class="admin-head">
  <div>
    <h1><?= h($title) ?></h1>
    <p class="muted">Step <?= $step ?> of <?= count($STEPS) ?>: <?= h($STEPS[$step][1]) ?></p>
  </div>
</header>
<?php
} else {
    admin_start($title, 'resorts');
    ?>
<div class="ph-back-row"><a class="btn sm page-back" href="<?= h(back_url('resorts.php', ['resort_new.php'])) ?>">&larr; Back</a></div>
<?php
    admin_head($title, 'Step ' . $step . ' of ' . count($STEPS) . ': ' . $STEPS[$step][1]);
}
?>
<nav class="wiz-steps" aria-label="Setup steps" style="--n:<?= count($STEPS) ?>">
  <div class="wiz-bar" aria-hidden="true"><i style="width:<?= round(($step - 1) / (count($STEPS) - 1) * 100, 3) ?>%"></i></div>
  <ol>
    <?php foreach ($STEPS as $n => [$k, $t, $short]):
        $state = $n < $step ? 'done' : ($n === $step ? 'current' : 'todo');
        $inner = '<span class="wiz-dot">' . ($state === 'done' ? '✓' : $n) . '</span><span class="wiz-label">' . h($short) . '</span>'; ?>
      <li class="<?= $state ?>"<?= $state === 'current' ? ' aria-current="step"' : '' ?>>
        <?= ($res && $n !== $step) ? '<a href="' . h($to($n)) . '" title="' . h($t) . '">' . $inner . '</a>' : $inner ?>
      </li>
    <?php endforeach; ?>
  </ol>
</nav>

<?php
$hid = $res ? '<input type="hidden" name="id" value="' . (int)$rid . '">' : '';
$stepField = '<input type="hidden" name="step" value="' . $step . '">';
$back = $step > 1 ? '<a class="btn" href="' . h($to($step - 1)) . '">&larr; Previous step</a>' : '';
$next = $step < count($STEPS) ? $STEPS[$step + 1][1] : '';

if ($step === 1):
    $v = fn(string $k, string $def = '') => h($form[$k] ?? $res[$k] ?? $def);
    $locParts = isset($form['loc_city'])
        ? ['city' => $form['loc_city'] ?? '', 'barangay' => $form['loc_barangay'] ?? '', 'street' => $form['loc_street'] ?? '', 'house' => $form['loc_house'] ?? '']
        : address_parse((string)($res['location'] ?? ''));
    $cover = $res['hero_image'] ?? ''; ?>
<section class="panel wiz-panel">
  <div class="panel-head"><h2>Name your resort</h2></div>
  <p class="panel-note">Start with the basics. <?= $isApply ? 'Your resort stays hidden until you complete the application and an administrator approves it.' : 'Everything here can be changed later in Settings. The resort stays hidden from guests until you finish the last step.' ?></p>
  <form method="post" enctype="multipart/form-data" class="grid-form">
    <?= csrf_field() ?><?= $hid ?><?= $stepField ?>
    <label class="wide"><span>Resort name</span><input placeholder="e.g. Hannah’s Nature Camp" name="name" value="<?= $v('name') ?>" maxlength="80" required autofocus></label>
    <fieldset class="cancel-terms wide">
      <legend>Complete resort address <small class="muted">(City, Barangay, Street / Drive, House / Lot no.)</small></legend>
      <p class="muted" style="margin:0 0 10px;font-size:13px">Make sure the resort is within <strong>Zamboanga City</strong>.</p>
      <?= address_fields_html($locParts, 'loc_', true, false) ?>
      <?php resort_map_picker_fields($form ?: ($res ?: [])); ?>
    </fieldset>
    <label class="wide"><span>Tagline</span><input placeholder="e.g. Rest by the lake" name="tagline" value="<?= $v('tagline') ?>" maxlength="160"></label>
    <label class="wide"><span>About the resort</span><textarea name="description" rows="5" maxlength="1000"><?= $v('description') ?></textarea></label>
    <label><span>Colour theme</span>
      <select name="theme">
        <?php foreach (RESORT_THEMES as $k => $_): ?><option value="<?= h($k) ?>"<?= ($form['theme'] ?? $res['theme'] ?? 'ocean') === $k ? ' selected' : '' ?>><?= h(ucfirst($k)) ?></option><?php endforeach; ?>
      </select>
    </label>
    <label><span>Background photo (JPG, PNG or WebP, under 8 MB)</span><input type="file" name="hero" accept="image/jpeg,image/png,image/webp"></label>
    <?php if ($cover !== '' && is_file(__DIR__ . '/../assets/' . $cover)): ?>
      <p class="wide wiz-cover"><img src="<?= h($assetPrefix) ?>assets/<?= h($cover) ?>?v=<?= (int)filemtime(__DIR__ . '/../assets/' . $cover) ?>" alt="Current background photo"><span class="muted">Current background photo. Choose a new file to replace it.</span></p>
    <?php endif; ?>
    <div class="actions wide wiz-actions"><span></span><button class="btn primary" type="submit"><?= $res ? 'Save and continue' : 'Create and continue' ?> →</button></div>
  </form>
</section>

<?php elseif ($step === 2):
    $v = fn(string $k, string $def = '') => h($form[$k] ?? $res[$k] ?? $def); ?>
<section class="panel wiz-panel">
  <div class="panel-head"><h2>Contact and stay rules</h2></div>
  <p class="panel-note">How guests reach the resort, and the times and cancellation rule shown on their booking. All optional except the times.</p>
  <form method="post" class="grid-form">
    <?= csrf_field() ?><?= $hid ?><?= $stepField ?>
    <label><span>Contact email</span><input placeholder="e.g. hello@yourresort.com" type="email" name="contact_email" value="<?= $v('contact_email') ?>" maxlength="120"></label>
    <label><span>Contact phone</span><input placeholder="e.g. 0917 123 4567" name="contact_phone" value="<?= $v('contact_phone') ?>" maxlength="40"></label>
    <label><span>Check-in time</span><input placeholder="e.g. 2:00 PM" name="checkin_time" value="<?= $v('checkin_time', '2:00 PM') ?>" maxlength="20" required></label>
    <label><span>Check-out time</span><input placeholder="e.g. 12:00 NN" name="checkout_time" value="<?= $v('checkout_time', '12:00 NN') ?>" maxlength="20" required></label>
    <?php resort_cancel_fields($res ?? [], $v); ?>
    <?php resort_payment_fields($res ?? [], $v); ?>
    <div class="actions wide wiz-actions"><?= $back ?: '<span></span>' ?><button class="btn primary" type="submit">Save and continue →</button></div>
  </form>
</section>

<?php elseif ($L):
    $extraWhere = !empty($L['where']) ? (' AND ' . $L['where']) : '';
    $stmt = $pdo->prepare('SELECT * FROM ' . $L['table'] . ' WHERE resort_id = ?' . $extraWhere . ' ORDER BY ' . $L['order']);
    $stmt->execute([$rid]);
    $items = $stmt->fetchAll(); ?>
<section class="panel wiz-panel">
  <div class="panel-head"><h2>Add <?= h(mb_strtolower($L['singular'])) ?></h2><?= $L['optional'] ? '<span class="badge">Optional</span>' : '' ?></div>
  <p class="panel-note"><?= h($L['intro']) ?></p>
  <?php $hasWizUpload = !empty($L['fields']) && (bool)array_filter($L['fields'], fn($f) => in_array($f['type'] ?? '', ['file_multi', 'file_single'], true)); ?>
  <form method="post"<?= $hasWizUpload ? ' enctype="multipart/form-data"' : '' ?> class="grid-form">
    <?= csrf_field() ?><?= $hid ?><?= $stepField ?><input type="hidden" name="action" value="add">
    <?php foreach ($L['fields'] as $f) { wiz_field($f, $form); } ?>
    <div class="actions wide"><button class="btn primary" type="submit">Add <?= h(mb_strtolower($L['singular'])) ?></button></div>
  </form>
</section>

<section class="panel wiz-panel">
  <div class="panel-head"><h2>Added so far <small class="muted">(<?= count($items) ?>)</small></h2></div>
  <?php if (!$items): ?>
    <p class="muted">Nothing yet.<?= $L['optional'] ? ' You can skip this step.' : '' ?></p>
  <?php else: ?>
  <div class="table-scroll">
    <table>
      <thead><tr><?php foreach ($L['cols'] as $c): ?><th><?= h($c[0]) ?></th><?php endforeach; ?><th class="right">Actions</th></tr></thead>
      <tbody>
      <?php foreach ($items as $it): ?>
        <tr>
          <?php foreach ($L['cols'] as $c): $cell = $it[$c[1]] ?? null; $fmt = $c[2] ?? ''; ?>
            <?php if ($fmt === 'room_photo'):
              $phs = room_photos((string)$cell, (string)($res['slug'] ?? ''));
            ?>
              <td><?= $phs ? '<img class="res-thumb" src="' . h($assetPrefix . $phs[0]['url']) . '" alt="' . h((string)$cell) . '" width="52" height="38" style="object-fit:cover;border-radius:4px">' : '<span class="muted">-</span>' ?></td>
            <?php elseif ($fmt === 'image'): ?>
              <td><?= ($cell !== null && $cell !== '' && is_file(__DIR__ . '/../assets/' . $cell)) ? '<img class="res-thumb" src="' . h($assetPrefix) . 'assets/' . h($cell) . '" alt="" width="52" height="38" style="object-fit:cover;border-radius:4px">' : '<span class="muted">-</span>' ?></td>
            <?php else: ?>
              <td><?= $cell === null || $cell === '' ? '<span class="muted">-</span>' : h($fmt === 'money' ? money($cell) : $cell) ?></td>
            <?php endif; ?>
          <?php endforeach; ?>
          <td class="row-actions">
            <div class="act-group">
              <form method="post">
                <?= csrf_field() ?><?= $hid ?><?= $stepField ?><input type="hidden" name="action" value="remove"><input type="hidden" name="item" value="<?= (int)$it[$L['pk']] ?>">
                <button class="btn sm danger" type="submit" data-confirm="Are you sure you want to remove this <?= h(mb_strtolower($L['singular'])) ?>?" data-confirm-title="Remove <?= h(mb_strtolower($L['singular'])) ?>" data-confirm-ok="Yes, remove it" data-confirm-tone="danger">Remove</button>
              </form>
            </div>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</section>
<div class="wiz-nav"><?= $back ?><a class="btn primary" href="<?= h($to($step + 1)) ?>"><?= (!$items && $L['optional']) ? 'Skip for now' : 'Next: ' . h($next) ?> →</a></div>

<?php elseif ($key === 'accommodation'):
    $bStmt = $pdo->prepare('SELECT * FROM building WHERE resort_id = ? ORDER BY name');
    $bStmt->execute([$rid]);
    $buildingsList = $bStmt->fetchAll();

    $multiBuildings = array_values(array_filter($buildingsList, fn($b) => ($b['booking_mode'] ?? 'multi_room') !== 'single_unit'));

    $tStmt = $pdo->prepare('SELECT t.*, b.name AS building_name FROM room_type t LEFT JOIN building b ON b.building_id = t.building_id WHERE t.resort_id = ? ORDER BY t.base_rate, t.type_name');
    $tStmt->execute([$rid]);
    $typesList = $tStmt->fetchAll();

    $rStmt = $pdo->prepare('SELECT r.room_id, r.room_number, r.floor, b.building_id, b.name AS building, t.room_type_id, t.type_name, t.base_rate, t.max_occupancy
                              FROM room r
                              JOIN building b ON b.building_id = r.building_id
                              JOIN room_type t ON t.room_type_id = r.room_type_id
                             WHERE r.resort_id = ?
                             ORDER BY b.name, t.base_rate, t.type_name, r.floor, r.room_number
                             LIMIT 300');
    $rStmt->execute([$rid]);
    $rooms = $rStmt->fetchAll();

    $roomTree = [];
    foreach ($buildingsList as $bRow) {
        $roomTree[(int)$bRow['building_id']] = ['row' => $bRow, 'types' => []];
    }
    foreach ($rooms as $rm) {
        $bid = (int)$rm['building_id'];
        $tid = (int)$rm['room_type_id'];
        if (!isset($roomTree[$bid]['types'][$tid])) {
            $roomTree[$bid]['types'][$tid] = [
                'type_name'     => $rm['type_name'],
                'base_rate'     => $rm['base_rate'],
                'max_occupancy' => $rm['max_occupancy'],
                'rooms'         => [],
            ];
        }
        $roomTree[$bid]['types'][$tid]['rooms'][] = $rm;
    }
?>
<section class="panel wiz-panel">
  <div class="panel-head"><h2>1 · Structures / Buildings <small class="muted">(<?= count($buildingsList) ?>)</small></h2></div>
  <p class="panel-note">Add multi-room buildings (e.g. “Main Wing”) or standalone units (e.g. “Nipa Hut 1”, “Resthouse”, “Beach Villa”).</p>
  <form method="post" enctype="multipart/form-data" class="grid-form">
    <?= csrf_field() ?><?= $hid ?><?= $stepField ?><input type="hidden" name="action" value="add_building">
    <label><span>Name</span><input name="name" maxlength="80" placeholder="e.g. Main Building, Nipa Hut 1, Resthouse" required></label>
    <label><span>Structure type</span>
      <input name="structure_type" list="wiz-struct-types" value="Building" maxlength="40" placeholder="Building, Nipa Hut, Resthouse, Villa…" required>
      <datalist id="wiz-struct-types">
        <option value="Building">
        <option value="Nipa Hut">
        <option value="Resthouse">
        <option value="Villa">
        <option value="Cabana">
        <option value="Casita">
      </datalist>
    </label>
    <label class="wide"><span>Booking setup</span>
      <select name="booking_mode" id="wiz-bldg-mode">
        <option value="multi_room">Has multiple rooms (create Room types &amp; Rooms inside it)</option>
        <option value="single_unit">Single standalone unit (booked whole, no sub-rooms needed)</option>
      </select>
    </label>
    <label>
      <span id="wiz-ex-rate-lbl">Whole-building rate per night <small class="muted">(optional)</small></span>
      <input type="number" name="exclusive_rate" id="wiz-ex-rate" min="0" step="0.01" placeholder="Optional, e.g. 12000.00">
    </label>
    <label id="wiz-single-max-wrap" hidden><span>Max guests</span><input type="number" name="max_guests" value="4" min="1" max="100" step="1"></label>
    <label class="wide"><span>Short description <small class="muted">(optional)</small></span><input name="description" maxlength="300" placeholder="e.g. Near the beachfront"></label>
    <label class="wide"><span>Photo <small class="muted">(optional, JPG/PNG/WebP)</small></span><input type="file" name="photo" accept="image/jpeg,image/png,image/webp"></label>
    <div class="actions wide"><button class="btn primary" type="submit">Add structure</button></div>
  </form>
  <script>
  (function () {
    var mSel = document.getElementById('wiz-bldg-mode');
    var maxWrap = document.getElementById('wiz-single-max-wrap');
    var rateLbl = document.getElementById('wiz-ex-rate-lbl');
    var rateIn = document.getElementById('wiz-ex-rate');
    if (mSel && maxWrap) {
      function sync() {
        var isSingle = (mSel.value === 'single_unit');
        maxWrap.hidden = !isSingle;
        if (rateLbl) rateLbl.innerHTML = isSingle ? 'Rate per night' : 'Whole-building rate per night <small class="muted">(optional)</small>';
        if (rateIn) {
          rateIn.required = isSingle;
          rateIn.placeholder = isSingle ? 'e.g. 3500.00' : 'Optional, e.g. 12000.00';
        }
      }
      mSel.addEventListener('change', sync);
      sync();
    }
  })();
  </script>
  <?php if ($buildingsList): ?>
    <div style="display:flex;flex-wrap:wrap;gap:8px;margin-top:12px">
      <?php foreach ($buildingsList as $b):
        $isSU = ($b['booking_mode'] ?? 'multi_room') === 'single_unit';
      ?>
        <form method="post" style="display:inline-flex;align-items:center;gap:6px;padding:4px 10px;border:1px solid var(--line, #e2e8f0);border-radius:6px;background:#f8fafc">
          <?= csrf_field() ?><?= $hid ?><?= $stepField ?><input type="hidden" name="action" value="remove_building"><input type="hidden" name="item" value="<?= (int)$b['building_id'] ?>">
          <span>
            <strong><?= h($b['name']) ?></strong>
            <small class="muted"> · <?= h($b['structure_type'] ?? 'Building') ?><?= $isSU ? (' · Single unit · ' . h(money((float)($b['exclusive_rate'] ?? 0))) . '/night · ' . (int)($b['max_guests'] ?? 4) . ' pax') : (' · Multi-room' . ((float)($b['exclusive_rate'] ?? 0) > 0 ? ' · Whole: ' . h(money((float)$b['exclusive_rate'])) . '/night' : '')) ?></small>
          </span>
          <button type="submit" class="btn sm danger" style="padding:2px 6px" data-confirm="Remove <?= h($b['name']) ?>?" data-confirm-title="Remove structure" data-confirm-ok="Remove" data-confirm-tone="danger">&times;</button>
        </form>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>

<section class="panel wiz-panel">
  <div class="panel-head"><h2>2 · Room types <small class="muted">(<?= count($typesList) ?>)</small></h2></div>
  <p class="panel-note">Define the room categories and nightly rates inside your multi-room buildings.</p>
  <?php if (!$multiBuildings): ?>
    <p class="panel-note">Add a <strong>Multi-room</strong> building above to create room types, or skip to the next step if you only have single standalone units.</p>
  <?php else: ?>
  <form method="post" enctype="multipart/form-data" class="grid-form">
    <?= csrf_field() ?><?= $hid ?><?= $stepField ?><input type="hidden" name="action" value="add_type">
    <label><span>Room type name</span><input name="type_name" maxlength="60" placeholder="e.g. Deluxe Sea View" required></label>
    <label><span>Building</span>
      <select name="building_id" required>
        <?php foreach ($multiBuildings as $b): ?>
          <option value="<?= (int)$b['building_id'] ?>"><?= h($b['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label><span>Max guests</span><input type="number" name="max_occupancy" value="2" min="1" max="50" step="1" required></label>
    <label><span>Rate per night</span><input type="number" name="base_rate" min="0" step="0.01" placeholder="2500.00" required></label>
    <label class="wide"><span>Short description <small class="muted">(optional)</small></span><input name="description" maxlength="300" placeholder="e.g. Queen bed, balcony"></label>
    <label class="wide"><span>Room photos <small class="muted">(optional, multiple JPG/PNG/WebP)</small></span><input type="file" name="room_photos[]" accept="image/jpeg,image/png,image/webp" multiple></label>
    <div class="actions wide"><button class="btn primary" type="submit">Add room type</button></div>
  </form>
  <?php endif; ?>
  <?php if ($typesList): ?>
    <div style="display:flex;flex-wrap:wrap;gap:8px;margin-top:12px">
      <?php foreach ($typesList as $t): ?>
        <form method="post" style="display:inline-flex;align-items:center;gap:6px;padding:4px 10px;border:1px solid var(--line, #e2e8f0);border-radius:6px;background:#f8fafc">
          <?= csrf_field() ?><?= $hid ?><?= $stepField ?><input type="hidden" name="action" value="remove_type"><input type="hidden" name="item" value="<?= (int)$t['room_type_id'] ?>">
          <span><strong><?= h($t['type_name']) ?></strong> · <?= h($t['building_name'] ?? 'Standalone') ?> · <?= h(money($t['base_rate'])) ?> · <?= (int)$t['max_occupancy'] ?> pax</span>
          <button type="submit" class="btn sm danger" style="padding:2px 6px" data-confirm="Remove room type <?= h($t['type_name']) ?>?" data-confirm-title="Remove room type" data-confirm-ok="Remove" data-confirm-tone="danger">&times;</button>
        </form>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>

<section class="panel wiz-panel">
  <div class="panel-head"><h2>3 · Add rooms <small class="muted">(<?= count($rooms) ?>)</small></h2></div>
  <?php if (!$multiBuildings || !$typesList): ?>
    <p class="panel-note">Add a <strong>Multi-room building</strong> and a <strong>Room type</strong> above to assign individual rooms.</p>
  <?php else: ?>
    <p class="panel-note">Assign room numbers to a Building and its Room type. Use commas or dashes: <code>101, 102, 105-110</code>.</p>
    <form method="post" class="grid-form">
      <?= csrf_field() ?><?= $hid ?><?= $stepField ?><input type="hidden" name="action" value="add_rooms">
      <label><span>Building</span>
        <select name="building_id" id="wiz-room-bldg" required>
          <?php foreach ($multiBuildings as $b): ?><option value="<?= (int)$b['building_id'] ?>"<?= (int)($form['building_id'] ?? 0) === (int)$b['building_id'] ? ' selected' : '' ?>><?= h($b['name']) ?></option><?php endforeach; ?>
        </select>
      </label>
      <label><span>Room type</span>
        <select name="room_type_id" id="wiz-room-type" required>
          <?php foreach ($typesList as $t): ?>
            <option value="<?= (int)$t['room_type_id'] ?>" data-building-id="<?= (int)($t['building_id'] ?? 0) ?>"<?= (int)($form['room_type_id'] ?? 0) === (int)$t['room_type_id'] ? ' selected' : '' ?>><?= h($t['type_name']) ?> (<?= h(money($t['base_rate'])) ?>)</option>
          <?php endforeach; ?>
        </select>
      </label>
      <label><span>Floor</span><input type="number" name="floor" value="<?= h($form['floor'] ?? '1') ?>" min="-9" max="99" step="1" required></label>
      <label class="wide"><span>Room numbers</span><input name="numbers" value="<?= h($form['numbers'] ?? '') ?>" placeholder="101, 102, 105-110" required></label>
      <div class="actions wide"><button class="btn primary" type="submit">Add rooms</button></div>
    </form>
    <script>
    (function () {
      var bSel = document.getElementById('wiz-room-bldg');
      var tSel = document.getElementById('wiz-room-type');
      if (!bSel || !tSel) return;
      var allOpts = [].slice.call(tSel.querySelectorAll('option'));
      function filterTypes() {
        var bid = bSel.value === '' ? '0' : bSel.value;
        var firstVisible = null;
        var selectedStillVisible = false;
        allOpts.forEach(function (opt) {
          var match = (opt.getAttribute('data-building-id') || '0') === bid;
          opt.hidden = !match;
          opt.disabled = !match;
          if (match) {
            if (!firstVisible) firstVisible = opt;
            if (opt.selected) selectedStillVisible = true;
          }
        });
        if (!selectedStillVisible) {
          tSel.value = firstVisible ? firstVisible.value : '';
        }
      }
      bSel.addEventListener('change', filterTypes);
      filterTypes();
    })();
    </script>
  <?php endif; ?>

  <?php if ($rooms): ?>
    <div style="margin-top:16px;padding-top:14px;border-top:1px solid var(--line, #e2e8f0)">
      <h3 style="margin:0 0 10px;font-size:.95rem">Structure (Building &rarr; Room Type &rarr; Rooms)</h3>
      <div style="display:flex;flex-direction:column;gap:12px">
        <?php foreach ($roomTree as $bNode): if (empty($bNode['types'])) continue; ?>
          <div style="border:1px solid var(--line, #e2e8f0);border-radius:8px;padding:10px 14px;background:#fafaf8">
            <strong style="font-size:1rem"><?= h($bNode['row']['name']) ?></strong>
            <div style="margin-top:8px;padding-left:14px;border-left:2px solid var(--line-strong, #cbd5e1);display:flex;flex-direction:column;gap:8px">
              <?php foreach ($bNode['types'] as $tNode): ?>
                <div>
                  <div style="font-size:.9rem;margin-bottom:4px">
                    <strong><?= h($tNode['type_name']) ?></strong>
                    <span class="muted"> · <?= h(money($tNode['base_rate'])) ?>/night · <?= (int)$tNode['max_occupancy'] ?> pax</span>
                  </div>
                  <div style="display:flex;flex-wrap:wrap;gap:6px;padding-left:10px">
                    <?php foreach ($tNode['rooms'] as $rm): ?>
                      <form method="post" style="display:inline-flex;align-items:center;gap:4px;padding:2px 8px;border:1px solid var(--line, #e2e8f0);border-radius:5px;background:#fff;font-size:12.5px">
                        <?= csrf_field() ?><?= $hid ?><?= $stepField ?><input type="hidden" name="action" value="remove_room"><input type="hidden" name="item" value="<?= (int)$rm['room_id'] ?>">
                        <span>#<?= h($rm['room_number']) ?> <small class="muted">(F<?= (int)$rm['floor'] ?>)</small></span>
                        <button type="submit" style="border:0;background:none;color:#b91c1c;cursor:pointer;padding:0 2px;font-weight:700" title="Remove room" data-confirm="Remove room <?= h($rm['room_number']) ?>?" data-confirm-title="Remove room" data-confirm-ok="Remove" data-confirm-tone="danger">&times;</button>
                      </form>
                    <?php endforeach; ?>
                  </div>
                </div>
              <?php endforeach; ?>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
  <?php endif; ?>
</section>
<div class="wiz-nav"><?= $back ?><a class="btn primary" href="<?= h($to($step + 1)) ?>"><?= $rooms ? 'Next: ' . h($next) : 'Skip for now' ?> →</a></div>

<?php elseif ($key === 'photos'):
    $galOn = gallery_available($pdo);
    $gp = gallery_photos($pdo, $rid);
    $lim = review_media_limits(); ?>
<section class="panel wiz-panel">
  <div class="panel-head"><h2>Add photos</h2><span class="badge">Optional</span></div>
  <p class="panel-note">These show on the resort's See photos page. JPG, PNG or WebP, up to <?= h(review_size_label($lim['photo_bytes'])) ?> each, <?= GALLERY_MAX_AT_ONCE ?> at a time.</p>
  <?php if (!$galOn): ?>
    <p class="notice error" role="status">Resort photos are not set up yet. Run <code>database/upgrade_resort_photos.sql</code> once, then come back to this step.</p>
  <?php else: ?>
  <form method="post" enctype="multipart/form-data" class="stack">
    <?= csrf_field() ?><?= $hid ?><?= $stepField ?><input type="hidden" name="action" value="upload">
    <label><span>Photos</span><input type="file" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple required></label>
    <div class="actions"><button class="btn primary" type="submit">Upload photos</button></div>
  </form>
  <?php endif; ?>
</section>

<section class="panel wiz-panel">
  <div class="panel-head"><h2>Added so far <small class="muted">(<?= count($gp) ?>)</small></h2></div>
  <?php if (!$gp): ?>
    <p class="muted">No photos yet. You can skip this step and add them later.</p>
  <?php else: ?>
  <div class="gal-admin">
    <?php foreach ($gp as $i => $p): ?>
      <figure class="gal-card">
        <a href="<?= h(gallery_url($p, false, $assetPrefix)) ?>" target="_blank" rel="noopener"><img src="<?= h(gallery_url($p, true, $assetPrefix)) ?>" alt="Photo <?= $i + 1 ?>" loading="lazy"></a>
        <form method="post">
          <?= csrf_field() ?><?= $hid ?><?= $stepField ?><input type="hidden" name="action" value="remove"><input type="hidden" name="item" value="<?= (int)$p['photo_id'] ?>">
          <button class="btn sm danger" type="submit" data-confirm="Are you sure you want to remove this photo?" data-confirm-title="Remove photo" data-confirm-ok="Yes, remove it" data-confirm-tone="danger">Remove</button>
        </form>
      </figure>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</section>
<div class="wiz-nav"><?= $back ?><a class="btn primary" href="<?= h($to($step + 1)) ?>"><?= $gp ? 'Next: ' . h($next) : 'Skip for now' ?> →</a></div>

<?php else:   // step 9: finish / verification & submit
    $cottageCount = (int)$pdo->query("SELECT COUNT(*) FROM price_item WHERE resort_id = $rid AND category = 'Cottage (day use)'")->fetchColumn();
    $entranceCount = (int)$pdo->query("SELECT COUNT(*) FROM price_item WHERE resort_id = $rid AND category = 'Entrance fee'")->fetchColumn();
    $counts = [
        ['Structures / Buildings', wiz_count($pdo, 'building', $rid), 3],
        ['Room types',             wiz_count($pdo, 'room_type', $rid), 3],
        ['Rooms',                  wiz_count($pdo, 'room', $rid), 3],
        ['Cottages (day use)',     $cottageCount, 4],
        ['Pools',                  wiz_count($pdo, 'pool', $rid), 5],
        ['Services',               wiz_count($pdo, 'service', $rid), 6],
        ['Entrance fees',          $entranceCount, 7],
        ['Resort photos',          gallery_available($pdo) ? wiz_count($pdo, 'resort_photo', $rid) : 0, 8],
    ];
    $roomCount = $counts[2][1];
?>
<section class="panel wiz-panel">
  <div class="panel-head"><h2>Review your resort setup</h2></div>
  <p class="panel-note"><strong><?= h($res['name']) ?></strong><?= $res['location'] ? ' · ' . h($res['location']) : '' ?>. Click any line to go back and edit it.</p>
  <ul class="wiz-summary">
    <li><a href="<?= h($to(1)) ?>">Basics</a><span><?= !empty($res['hero_image']) ? 'Background photo added' : 'No background photo yet' ?></span></li>
    <li><a href="<?= h($to(2)) ?>">Contact &amp; rules</a><span><?= ($res['contact_email'] || $res['contact_phone']) ? h(trim(($res['contact_email'] ?? '') . ' ' . ($res['contact_phone'] ?? ''))) : 'No contact details yet' ?></span></li>
    <?php foreach ($counts as [$label, $n, $go]): ?>
      <li><a href="<?= h($to($go)) ?>"><?= h($label) ?></a><span><?= $n ?></span></li>
    <?php endforeach; ?>
  </ul>
  <?php if ($roomCount === 0 && $counts[0][1] === 0 && $cottageCount === 0): ?>
    <p class="notice error" role="status">You haven’t added any rooms, standalone units, or cottages yet. You can still submit and add them later after approval.</p>
  <?php endif; ?>
</section>

<?php if ($isApply):
    $prefillLast  = '';
    $prefillFirst = '';
    $prefillMid   = '';
    $prefillEmail = (string)($res['contact_email'] ?? '');
    $guestId = (int)($_SESSION['guest_id'] ?? 0);
    if ($guestId > 0) {
        $gSt = $pdo->prepare('SELECT first_name, middle_name, last_name, email FROM guest WHERE guest_id = ? AND archived_at IS NULL');
        $gSt->execute([$guestId]);
        if ($gRow = $gSt->fetch()) {
            $prefillFirst = (string)$gRow['first_name'];
            $prefillMid   = (string)($gRow['middle_name'] ?? '');
            $prefillLast  = (string)$gRow['last_name'];
            if ($prefillEmail === '') {
                $prefillEmail = (string)$gRow['email'];
            }
        }
    }
    $permitTypes = ["Mayor's / Business Permit", 'DTI Registration', 'SEC Registration', 'DOT Accreditation'];
    $idTypes     = ['PhilSys / National ID', "Driver's License", 'Passport', 'UMID', 'PRC ID', 'Postal ID', "Voter's ID"];
?>
<section class="panel wiz-panel">
  <div class="panel-head"><h2>Owner verification &amp; admin account</h2></div>
  <p class="panel-note">Provide your owner/manager details, business permit, and a valid government ID. Once approved by our platform team, your resort goes live and you can sign in using the email and password below.</p>
  <form method="post" enctype="multipart/form-data" class="grid-form">
    <?= csrf_field() ?><?= $hid ?><?= $stepField ?><input type="hidden" name="action" value="submit_application">

    <h3 class="wide form-section">Owner / manager &amp; Resort Admin login</h3>
    <label><span>Last name *</span><input name="contact_last_name" value="<?= h($form['contact_last_name'] ?? $prefillLast) ?>" maxlength="60" placeholder="e.g. Santos" required></label>
    <label><span>First name *</span><input name="contact_first_name" value="<?= h($form['contact_first_name'] ?? $prefillFirst) ?>" maxlength="60" placeholder="e.g. Maria" required></label>
    <label><span>Middle name <small class="muted">(optional)</small></span><input name="contact_middle_name" value="<?= h($form['contact_middle_name'] ?? $prefillMid) ?>" maxlength="60" placeholder="e.g. Cruz"></label>
    <label><span>Contact phone *</span><input name="contact_phone" value="<?= h($form['contact_phone'] ?? ($res['contact_phone'] ?? '')) ?>" maxlength="40" placeholder="e.g. 0917 123 4567" required></label>
    <label><span>Resort Admin email *</span><input type="email" name="contact_email" value="<?= h($form['contact_email'] ?? $prefillEmail) ?>" maxlength="120" placeholder="admin@yourresort.com" required></label>
    <label><span>Resort Admin password *</span><input type="password" name="password" minlength="8" autocomplete="new-password" placeholder="At least 8 characters" required></label>

    <h3 class="wide form-section">Business permit / registration</h3>
    <label><span>Permit / registration type *</span>
      <select name="permit_type" required>
        <?php $selPermit = (string)($form['permit_type'] ?? $permitTypes[0]); ?>
        <?php foreach ($permitTypes as $pt): ?>
          <option value="<?= h($pt) ?>"<?= $selPermit === $pt ? ' selected' : '' ?>><?= h($pt) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label><span>Permit / registration number *</span><input name="permit_number" value="<?= h($form['permit_number'] ?? '') ?>" maxlength="80" placeholder="e.g. BP-2026-04192" required></label>
    <label class="wide"><span>Upload business permit (JPG, PNG, WebP, or PDF, max 8 MB) *</span><input type="file" name="permit_file" accept="image/jpeg,image/png,image/webp,application/pdf" required></label>

    <h3 class="wide form-section">Owner / manager valid government ID</h3>
    <label><span>Valid ID type *</span>
      <select name="valid_id_type" required>
        <?php $selId = (string)($form['valid_id_type'] ?? $idTypes[0]); ?>
        <?php foreach ($idTypes as $it): ?>
          <option value="<?= h($it) ?>"<?= $selId === $it ? ' selected' : '' ?>><?= h($it) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label><span>Upload valid ID (JPG, PNG, WebP, or PDF, max 8 MB) *</span><input type="file" name="valid_id_file" accept="image/jpeg,image/png,image/webp,application/pdf" required></label>

    <div class="actions wide wiz-actions">
      <?= $back ?>
      <button class="btn primary" type="submit">Submit resort application →</button>
    </div>
  </form>
</section>

<?php else:
    $openDefault = $form ? !empty($form['is_active']) : $roomCount > 0; ?>
<section class="panel wiz-panel">
  <div class="panel-head"><h2>Go live</h2></div>
  <form method="post" class="grid-form">
    <?= csrf_field() ?><?= $hid ?><?= $stepField ?>
    <label class="check wide"><input type="checkbox" name="is_active" value="1"<?= $openDefault ? ' checked' : '' ?>><span>Open for bookings and show this resort on the resort directory</span></label>
    <h3 class="wide form-section">First resort admin account <small>(optional)</small></h3>
    <label><span>Last name</span><input name="mgr_last_name" placeholder="e.g. Flores" maxlength="60" value="<?= h($form['mgr_last_name'] ?? '') ?>"></label>
    <label><span>First name</span><input name="mgr_first_name" placeholder="e.g. Dan" maxlength="60" value="<?= h($form['mgr_first_name'] ?? '') ?>"></label>
    <label><span>Middle name <small>(optional)</small></span><input name="mgr_middle_name" placeholder="e.g. Reyes" maxlength="60" value="<?= h($form['mgr_middle_name'] ?? '') ?>"></label>
    <label><span>Email (for logging in)</span><input type="email" name="mgr_email" placeholder="e.g. manager@yourresort.com" maxlength="120" value="<?= h($form['mgr_email'] ?? '') ?>"></label>
    <label><span>Password</span><input type="password" name="mgr_password" autocomplete="new-password" minlength="8" placeholder="Min. 8 characters"></label>
    <div class="actions wide wiz-actions">
      <?= $back ?>
      <span class="wiz-end">
        <button class="btn" type="submit" name="action" value="draft">Save as draft and exit</button>
        <button class="btn primary" type="submit" name="action" value="finish" data-confirm="Finish setting up this resort? You can still change everything afterwards." data-confirm-title="Finish setup" data-confirm-ok="Yes, finish">Finish setup</button>
      </span>
    </div>
  </form>
</section>
<?php endif; ?>
<?php endif; ?>
<?php
if ($isApply) {
    site_end();
} else {
    admin_end();
}
