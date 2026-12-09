<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/accounts.php';

$resort = null; // Platform-level public page

$prefillFirst  = '';
$prefillMiddle = '';
$prefillLast   = '';
$prefillEmail  = '';
$guestId       = (int)($_SESSION['guest_id'] ?? 0);
if ($guestId > 0) {
    $gSt = $pdo->prepare('SELECT first_name, middle_name, last_name, email FROM guest WHERE guest_id = ? AND archived_at IS NULL');
    $gSt->execute([$guestId]);
    if ($gRow = $gSt->fetch()) {
        $prefillFirst  = (string)$gRow['first_name'];
        $prefillMiddle = (string)($gRow['middle_name'] ?? '');
        $prefillLast   = (string)$gRow['last_name'];
        $prefillEmail  = (string)$gRow['email'];
    }
}

$old = [
    'resort_name'         => '',
    'island_group'        => 'Luzon',
    'region'              => '',
    'province'            => '',
    'location'            => '',
    'description'         => '',
    'contact_last_name'   => $prefillLast,
    'contact_first_name'  => $prefillFirst,
    'contact_middle_name' => $prefillMiddle,
    'contact_phone'       => '',
    'contact_email'       => $prefillEmail,
    'permit_type'         => "Mayor's / Business Permit",
    'permit_number'       => '',
];
$permitTypes = [
    "Mayor's / Business Permit",
    'DTI Registration',
    'SEC Registration',
    'DOT Accreditation',
];
$locParts = address_parse('', '');
$submittedId     = 0;
$submittedIsland = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    foreach (array_keys($old) as $k) {
        $old[$k] = trim((string)($_POST[$k] ?? ''));
    }
    $old['location'] = address_compose($_POST, 'loc_', 'location');
    $old['province'] = trim((string)($_POST['loc_province'] ?? $old['province']));
    $igPost = trim((string)($_POST['loc_island_group'] ?? $old['island_group'] ?? ''));
    $old['island_group'] = $igPost !== '' ? ucfirst(strtolower($igPost)) : infer_island_group($old['region'], $old['province'], $old['location']);
    $locParts = [
        'island_group' => $old['island_group'],
        'province'     => $old['province'],
        'city'         => trim((string)($_POST['loc_city'] ?? '')),
        'barangay'     => trim((string)($_POST['loc_barangay'] ?? '')),
        'street'       => trim((string)($_POST['loc_street'] ?? '')),
        'house'        => trim((string)($_POST['loc_house'] ?? '')),
    ];
    $password = (string)($_POST['password'] ?? '');

    try {
        if ($old['resort_name'] === '' || mb_strlen($old['resort_name']) > 100) {
            throw new RuntimeException('Enter your resort name (under 100 characters).');
        }
        if (!in_array($old['island_group'], ['Luzon', 'Visayas', 'Mindanao'], true)) {
            throw new RuntimeException('Choose an island group (Luzon, Visayas, or Mindanao).');
        }
        if ($old['province'] === '' || mb_strlen($old['province']) > 80) {
            throw new RuntimeException('Choose or enter the province where your resort is located.');
        }
        if ($old['location'] === '' || mb_strlen($old['location']) > 220) {
            throw new RuntimeException('Enter your complete resort address (under 220 characters).');
        }
        if ($old['contact_last_name'] === '' || $old['contact_first_name'] === '' || mb_strlen($old['contact_last_name']) > 60 || mb_strlen($old['contact_first_name']) > 60 || mb_strlen($old['contact_middle_name']) > 60) {
            throw new RuntimeException('Enter the owner or manager’s last name and first name.');
        }
        $contactFullName = format_full_name($old['contact_first_name'], $old['contact_middle_name'], $old['contact_last_name']);
        if ($old['contact_phone'] === '' || mb_strlen($old['contact_phone']) > 40) {
            throw new RuntimeException('Enter a valid contact phone number.');
        }
        $email = mb_strtolower($old['contact_email']);
        if ($email === '' || mb_strlen($email) > 120 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Enter a valid email address for your Resort Admin login.');
        }
        if (strlen($password) < 8) {
            throw new RuntimeException('Password must be at least 8 characters.');
        }
        if (!in_array($old['permit_type'], $permitTypes, true)) {
            throw new RuntimeException('Select a valid business permit or registration type.');
        }
        if ($old['permit_number'] === '' || mb_strlen($old['permit_number']) > 80) {
            throw new RuntimeException('Enter your business permit or registration number.');
        }

        $up = $_FILES['permit_file'] ?? null;
        if (!$up || !is_array($up) || (int)($up['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Upload a photo or PDF of your business permit / registration certificate.');
        }
        if ((int)($up['size'] ?? 0) > 8 * 1024 * 1024) {
            throw new RuntimeException('Permit file must be under 8 MB.');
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
            throw new RuntimeException('Upload a JPG, PNG, WebP image or PDF document for your business permit.');
        }
        $permitDir = __DIR__ . '/uploads/permits';
        if (!is_dir($permitDir) && !mkdir($permitDir, 0755, true)) {
            throw new RuntimeException('Could not prepare upload folder.');
        }
        $permitFilename = 'permit-' . bin2hex(random_bytes(8)) . '.' . $extMap[$mime];
        if (!move_uploaded_file((string)$up['tmp_name'], $permitDir . '/' . $permitFilename)) {
            throw new RuntimeException('Could not save your uploaded permit file.');
        }

        $dupStaff = $pdo->prepare('SELECT COUNT(*) FROM staff WHERE LOWER(email) = LOWER(?) AND archived_at IS NULL');
        $dupStaff->execute([$email]);
        if ((int)$dupStaff->fetchColumn() > 0) {
            throw new RuntimeException('A staff or resort admin account already uses that email. Please use a different email.');
        }

        $dupApp = $pdo->prepare("SELECT COUNT(*) FROM resort_application WHERE LOWER(contact_email) = LOWER(?) AND status = 'Pending'");
        $dupApp->execute([$email]);
        if ((int)$dupApp->fetchColumn() > 0) {
            throw new RuntimeException('You already have a pending resort application under this email.');
        }

        $hash = password_hash($password, PASSWORD_DEFAULT);
        $ins = $pdo->prepare(
            'INSERT INTO resort_application (resort_name, island_group, region, province, location, description, contact_name, contact_first_name, contact_middle_name, contact_last_name, contact_email, contact_phone, password_hash, permit_type, permit_number, permit_file, guest_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $ins->execute([
            $old['resort_name'],
            $old['island_group'],
            $old['region'] !== '' ? $old['region'] : null,
            $old['province'],
            $old['location'],
            $old['description'] !== '' ? $old['description'] : null,
            $contactFullName,
            $old['contact_first_name'],
            $old['contact_middle_name'] !== '' ? $old['contact_middle_name'] : null,
            $old['contact_last_name'],
            $email,
            $old['contact_phone'],
            $hash,
            $old['permit_type'],
            $old['permit_number'],
            $permitFilename,
            $guestId > 0 ? $guestId : null,
        ]);
        $submittedId     = (int)$pdo->lastInsertId();
        $submittedIsland = $old['island_group'];
    } catch (RuntimeException $e) {
        flash($e->getMessage(), 'error');
    }
}

site_start('List your resort', 'apply', 'apply-page');
?>
<section class="page-head apply-head">
  <div>
    <h1>List your resort</h1>
    <p class="page-sub">Apply to list your property on <?= h($config['platform']) ?>. Our regional team reviews and approves new resorts across Luzon, Visayas, and Mindanao.</p>
  </div>
</section>

<?php if ($submittedId > 0): ?>
<section class="panel apply-panel apply-success">
  <span class="badge pending">Application #<?= $submittedId ?> submitted</span>
  <h2>We received your resort application</h2>
  <p class="muted">
    Thank you, <strong><?= h(format_full_name($old['contact_first_name'], $old['contact_middle_name'], $old['contact_last_name'])) ?></strong>. Your application for <strong><?= h($old['resort_name']) ?></strong>
    has been routed to our <strong><?= h($submittedIsland) ?></strong> regional admin team for review.
  </p>
  <p class="muted">
    Once approved, your Resort Admin account (<strong><?= h($old['contact_email']) ?></strong>) will be activated automatically and you can sign in to set up your rooms, photos, and pricing.
  </p>
  <div class="apply-actions">
    <a class="btn primary" href="resorts.php">Browse resorts</a>
    <a class="btn" href="index.php">Back to home</a>
  </div>
</section>
<?php else: ?>
<section class="panel apply-panel">
  <form method="post" enctype="multipart/form-data" class="grid-form" autocomplete="off">
    <?= csrf_field() ?>

    <label class="wide"><span>Resort name</span>
      <input name="resort_name" value="<?= h($old['resort_name']) ?>" maxlength="100" required placeholder="e.g. Coral Cove Beach Resort">
    </label>

    <fieldset class="cancel-terms wide">
      <legend>Complete resort address <small class="muted">(Island group, Province, City / Municipality, Barangay, Street / Drive, House / Lot no.)</small></legend>
      <?= address_fields_html($locParts, 'loc_', true, true) ?>
    </fieldset>

    <label class="wide"><span>About your resort <small class="muted">(optional)</small></span>
      <textarea name="description" rows="3" maxlength="1000" placeholder="Briefly describe your beachfront, rooms, cottages, or pools…"><?= h($old['description']) ?></textarea>
    </label>

    <label><span>Owner / Manager last name</span>
      <input name="contact_last_name" value="<?= h($old['contact_last_name']) ?>" maxlength="60" required placeholder="e.g. Santos">
    </label>

    <label><span>Owner / Manager first name</span>
      <input name="contact_first_name" value="<?= h($old['contact_first_name']) ?>" maxlength="60" required placeholder="e.g. Maria">
    </label>

    <label><span>Middle name <small class="muted">(optional)</small></span>
      <input name="contact_middle_name" value="<?= h($old['contact_middle_name']) ?>" maxlength="60" placeholder="e.g. Reyes">
    </label>

    <label><span>Contact phone</span>
      <input name="contact_phone" value="<?= h($old['contact_phone']) ?>" maxlength="40" required placeholder="e.g. 0917 123 4567">
    </label>

    <label><span>Resort Admin sign-in email</span>
      <input type="email" name="contact_email" value="<?= h($old['contact_email']) ?>" maxlength="120" required placeholder="e.g. admin@yourresort.com">
    </label>

    <label><span>Resort Admin password</span>
      <input type="password" name="password" minlength="8" required autocomplete="new-password" placeholder="At least 8 characters">
    </label>

    <fieldset class="cancel-terms wide">
      <legend>Business verification <small class="muted">(reviewed by our admin team — not shown publicly)</small></legend>
      <div class="grid-form two-col">
        <label><span>Permit / Registration type</span>
          <select name="permit_type" required>
            <?php foreach ($permitTypes as $pt): ?>
              <option value="<?= h($pt) ?>"<?= $old['permit_type'] === $pt ? ' selected' : '' ?>><?= h($pt) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label><span>Permit / Registration number</span>
          <input name="permit_number" value="<?= h($old['permit_number']) ?>" maxlength="80" required placeholder="e.g. BP-2026-01425">
        </label>
        <label class="wide"><span>Upload business permit or certificate <small class="muted">(JPG, PNG, WebP or PDF, max 8 MB)</small></span>
          <input type="file" name="permit_file" accept="image/jpeg,image/png,image/webp,application/pdf" required>
        </label>
      </div>
    </fieldset>

    <div class="actions wide">
      <button class="btn primary" type="submit">Submit resort application</button>
    </div>
  </form>
</section>
<?php endif; ?>

<?php site_end(); ?>
