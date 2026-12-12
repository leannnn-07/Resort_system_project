<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/layout.php';

$staffMember = require_login($pdo, true);
if (!is_main_super($staffMember)) {
    flash('Only the main super admin can open platform settings.', 'error');
    redirect('platform.php');
}
$self = 'platform_settings.php';

$acctStmt = $pdo->prepare('SELECT staff_id, full_name, first_name, middle_name, last_name, email, role FROM staff WHERE staff_id = ?');
$acctStmt->execute([(int)$staffMember['staff_id']]);
$superAcct = $acctStmt->fetch() ?: [
    'staff_id'    => (int)$staffMember['staff_id'],
    'full_name'   => (string)($staffMember['full_name'] ?? ''),
    'first_name'  => '',
    'middle_name' => '',
    'last_name'   => '',
    'email'       => '',
    'role'        => (string)($staffMember['role'] ?? 'Platform Administrator'),
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? 'save_platform');

    try {
        if ($action === 'save_account') {
            $lastName  = trim((string)($_POST['last_name'] ?? ''));
            $firstName = trim((string)($_POST['first_name'] ?? ''));
            $midName   = trim((string)($_POST['middle_name'] ?? ''));
            $fullName  = format_full_name($firstName, $midName, $lastName);
            $email     = strtolower(trim((string)($_POST['email'] ?? '')));
            $role      = trim((string)($_POST['role'] ?? ''));
            $newPass   = (string)($_POST['new_password'] ?? '');
            $confPass  = (string)($_POST['confirm_password'] ?? '');

            if ($lastName === '' || $firstName === '' || mb_strlen($lastName) > 60 || mb_strlen($firstName) > 60 || mb_strlen($midName) > 60) {
                throw new RuntimeException('Enter your first name and last name (each under 60 characters).');
            }
            if ($email === '' || mb_strlen($email) > 120 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('Enter a valid sign-in email address.');
            }
            if ($role === '' || mb_strlen($role) > 60) {
                throw new RuntimeException('Enter your job title (under 60 characters).');
            }

            $dup = $pdo->prepare('SELECT COUNT(*) FROM staff WHERE email = ? AND staff_id <> ?');
            $dup->execute([$email, (int)$superAcct['staff_id']]);
            if ((int)$dup->fetchColumn() > 0) {
                throw new RuntimeException('Another staff account already uses that email address.');
            }

            if ($newPass !== '' || $confPass !== '') {
                if (strlen($newPass) < 8) {
                    throw new RuntimeException('New password must be at least 8 characters.');
                }
                if (!hash_equals($newPass, $confPass)) {
                    throw new RuntimeException('New password and confirmation do not match.');
                }
                $hash = password_hash($newPass, PASSWORD_DEFAULT);
                $pdo->prepare('UPDATE staff SET full_name = ?, first_name = ?, middle_name = ?, last_name = ?, email = ?, role = ?, password_hash = ? WHERE staff_id = ?')
                    ->execute([$fullName, $firstName, $midName !== '' ? $midName : null, $lastName, $email, $role, $hash, (int)$superAcct['staff_id']]);
                unset($_SESSION['default_password']);
                flash('Super admin profile and password updated.');
                audit_log($pdo, $staffMember, 'super_profile_update', 'Updated Super admin profile and password', 'staff', (int)$superAcct['staff_id']);
            } else {
                $pdo->prepare('UPDATE staff SET full_name = ?, first_name = ?, middle_name = ?, last_name = ?, email = ?, role = ? WHERE staff_id = ?')
                    ->execute([$fullName, $firstName, $midName !== '' ? $midName : null, $lastName, $email, $role, (int)$superAcct['staff_id']]);
                flash('Super admin profile saved.');
                audit_log($pdo, $staffMember, 'super_profile_update', 'Updated Super admin profile', 'staff', (int)$superAcct['staff_id']);
            }
            redirect($self);
        }

        // Save platform details, landing page background photo, and booking limits
        $platformName  = trim((string)($_POST['platform_name'] ?? ''));
        $tagline       = trim((string)($_POST['platform_tagline'] ?? ''));
        $description   = trim((string)($_POST['platform_description'] ?? ''));
        $heroTitle     = trim((string)($_POST['platform_hero_title'] ?? ''));
        $heroSubtitle  = trim((string)($_POST['platform_hero_subtitle'] ?? ''));
        $contactEmail  = trim((string)($_POST['platform_email'] ?? ''));
        $contactPhone  = trim((string)($_POST['platform_phone'] ?? ''));
        $officeAddress = address_compose($_POST, 'paddr_', 'platform_address');
        $maxAdvance    = trim((string)($_POST['max_advance_days'] ?? '365'));
        $maxNights     = trim((string)($_POST['max_nights'] ?? '30'));
        $maxRooms      = trim((string)($_POST['max_rooms_per_booking'] ?? '4'));
        $verifyEmail   = !empty($_POST['verify_email']) ? '1' : '0';

        if ($platformName === '' || mb_strlen($platformName) > 80) {
            throw new RuntimeException('Enter a platform name under 80 characters.');
        }
        if (mb_strlen($tagline) > 160) {
            throw new RuntimeException('Keep the platform tagline under 160 characters.');
        }
        if (mb_strlen($description) > 1000) {
            throw new RuntimeException('Keep the platform description under 1000 characters.');
        }
        if (mb_strlen($heroTitle) > 160) {
            throw new RuntimeException('Keep the landing hero headline under 160 characters.');
        }
        if (mb_strlen($heroSubtitle) > 280) {
            throw new RuntimeException('Keep the landing hero subtitle under 280 characters.');
        }
        if ($contactEmail !== '' && (mb_strlen($contactEmail) > 120 || !filter_var($contactEmail, FILTER_VALIDATE_EMAIL))) {
            throw new RuntimeException('Enter a valid platform contact email.');
        }
        if (mb_strlen($contactPhone) > 40) {
            throw new RuntimeException('Keep the contact phone under 40 characters.');
        }
        if (mb_strlen($officeAddress) > 200) {
            throw new RuntimeException('Keep the office address under 200 characters.');
        }
        if (!ctype_digit($maxAdvance) || (int)$maxAdvance < 1 || (int)$maxAdvance > 730) {
            throw new RuntimeException('Max advance booking days must be between 1 and 730.');
        }
        if (!ctype_digit($maxNights) || (int)$maxNights < 1 || (int)$maxNights > 90) {
            throw new RuntimeException('Max nights per stay must be between 1 and 90.');
        }
        if (!ctype_digit($maxRooms) || (int)$maxRooms < 1 || (int)$maxRooms > 20) {
            throw new RuntimeException('Max rooms per online booking must be between 1 and 20.');
        }

        // Handle landing page background photo upload / reset / removal
        $heroImageVal = trim((string)($config['platform_hero_image'] ?? ''));
        $file = $_FILES['landing_photo'] ?? null;
        if ($file && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            if (in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $file['size'] > 8 * 1024 * 1024) {
                throw new RuntimeException('That photo is too big. Use a picture under 8 MB.');
            }
            if ($file['error'] !== UPLOAD_ERR_OK) {
                throw new RuntimeException('The landing photo could not be uploaded. Please try again.');
            }
            $info = @getimagesize($file['tmp_name']);
            $ext  = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'][$info[2] ?? 0] ?? null;
            if (!$ext) {
                throw new RuntimeException('Use a JPG, PNG, or WebP picture for the landing page.');
            }
            $dir = __DIR__ . '/../assets/platform';
            if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
                throw new RuntimeException('Could not save the photo: assets/platform is not writable.');
            }
            $name = 'landing-hero.' . $ext;
            if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $name)) {
                throw new RuntimeException('Could not save the uploaded landing photo.');
            }
            foreach (glob($dir . '/landing-hero.*') ?: [] as $old) {
                if (basename($old) !== $name) {
                    @unlink($old);
                }
            }
            clearstatcache();
            $heroImageVal = 'platform/' . $name;
        } elseif (!empty($_POST['restore_default_photo'])) {
            $heroImageVal = '';
        } elseif (!empty($_POST['remove_landing_photo'])) {
            $dir = __DIR__ . '/../assets/platform';
            foreach (glob($dir . '/landing-hero.*') ?: [] as $old) {
                @unlink($old);
            }
            clearstatcache();
            // If a custom upload existed, revert to default landing.jpg (if present); otherwise suppress default too.
            $wasCustom    = ($heroImageVal !== '' && $heroImageVal !== 'none');
            $hasDefault   = is_file(__DIR__ . '/../assets/landing.jpg');
            $heroImageVal = ($wasCustom && $hasDefault) ? '' : ($hasDefault ? 'none' : '');
        }

        $pairs = [
            'platform_name'          => $platformName,
            'platform_tagline'       => $tagline,
            'platform_description'   => $description,
            'platform_hero_title'    => $heroTitle,
            'platform_hero_subtitle' => $heroSubtitle,
            'platform_hero_image'    => $heroImageVal,
            'platform_email'         => $contactEmail,
            'platform_phone'         => $contactPhone,
            'platform_address'       => $officeAddress,
            'max_advance_days'       => (string)(int)$maxAdvance,
            'max_nights'             => (string)(int)$maxNights,
            'max_rooms_per_booking'  => (string)(int)$maxRooms,
            'verify_email'           => $verifyEmail,
        ];
        foreach ($pairs as $k => $val) {
            platform_setting_set($pdo, $k, $val);
        }
        audit_log($pdo, $staffMember, 'platform_settings', 'Updated platform settings');
        flash('Platform settings saved.');
    } catch (RuntimeException $e) {
        flash($e->getMessage(), 'error');
    }
    redirect($self);
}

$currentHeroUrl = platform_hero_url('../');
$storedHero     = trim((string)($config['platform_hero_image'] ?? ''));
$isCustomHero   = ($storedHero !== '' && $storedHero !== 'none' && is_file(__DIR__ . '/../assets/' . $storedHero));
$hasDefaultFile = is_file(__DIR__ . '/../assets/landing.jpg');

admin_start('Platform settings', 'platform_settings');
?>
<?php admin_head('Settings', 'Platform branding, main landing page background, booking rules & Super admin profile', '<a class="btn" href="../index.php" target="_blank" rel="noopener">View landing page</a>'); ?>

<section class="panel">
  <div class="panel-head"><h2>Platform information &amp; landing page</h2></div>
  <p class="panel-note">Controls the platform name, public contact details, booking rules, and the hero background photo on the main landing page (<code>index.php</code>).</p>

  <form method="post" enctype="multipart/form-data" class="grid-form">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save_platform">

    <label><span>Platform name</span>
      <input name="platform_name" value="<?= h((string)($config['platform'] ?? 'Vista')) ?>" maxlength="80" required placeholder="e.g. Vista">
    </label>
    <label><span>Platform tagline</span>
      <input name="platform_tagline" value="<?= h((string)($config['platform_tagline'] ?? '')) ?>" maxlength="160" placeholder="e.g. Zamboanga City beach resorts &amp; cottages in one place">
    </label>
    <label class="wide"><span>About the platform</span>
      <textarea name="platform_description" rows="2" maxlength="1000" placeholder="Short description shown in the platform footer or directory"><?= h((string)($config['platform_description'] ?? '')) ?></textarea>
    </label>

    <label><span>Support / contact email</span>
      <input type="email" name="platform_email" value="<?= h((string)($config['platform_email'] ?? '')) ?>" maxlength="120" placeholder="e.g. support@vista.ph">
    </label>
    <label><span>Support / contact phone</span>
      <input name="platform_phone" value="<?= h((string)($config['platform_phone'] ?? '')) ?>" maxlength="40" placeholder="e.g. +63 917 000 0000">
    </label>
    <fieldset class="cancel-terms wide">
      <legend>Office / headquarters address <small class="muted">(optional — Province, City / Municipality, Barangay, Street / Drive, House / Lot no.)</small></legend>
      <?= address_fields_html(address_parse((string)($config['platform_address'] ?? '')), 'paddr_', false, true) ?>
    </fieldset>

    <fieldset class="cancel-terms wide">
      <legend>Main landing page hero &amp; background photo</legend>
      <div class="grid-form">
        <label class="wide"><span>Hero headline <small class="muted">(leave blank to use default editorial headline)</small></span>
          <input name="platform_hero_title" value="<?= h((string)($config['platform_hero_title'] ?? '')) ?>" maxlength="160" placeholder="Zamboanga City’s coast, open for your date.">
        </label>
        <label class="wide"><span>Hero subtitle <small class="muted">(leave blank to use live resort count subtitle)</small></span>
          <input name="platform_hero_subtitle" value="<?= h((string)($config['platform_hero_subtitle'] ?? '')) ?>" maxlength="280" placeholder="Compare live day-use cottages and overnight rooms across Zamboanga City resorts—pay direct with GCash or Maya.">
        </label>
        <label class="wide"><span>Landing page background photo (JPG, PNG or WebP, under 8 MB)</span>
          <input type="file" name="landing_photo" accept="image/jpeg,image/png,image/webp" id="landing-photo-input">
        </label>

        <div class="wide" id="landing-photo-preview-wrap"<?= $currentHeroUrl === '' ? ' hidden' : '' ?>>
          <p class="wiz-cover" style="margin:0">
            <img id="landing-photo-preview" src="<?= h($currentHeroUrl) ?>" alt="Landing page background preview" style="max-width:320px;width:100%;height:180px;object-fit:cover;border-radius:10px;border:1px solid var(--line,#e2e8f0)">
            <span class="muted" id="landing-photo-caption">
              <?php if ($isCustomHero): ?>
                Custom landing page photo active. Choose a new file above to replace it.
              <?php else: ?>
                Default landing page photo active (<code>assets/landing.jpg</code>). Upload a picture above to replace it.
              <?php endif; ?>
            </span>
          </p>
        </div>

        <?php if ($isCustomHero): ?>
          <label class="check wide">
            <input type="checkbox" name="remove_landing_photo" value="1">
            <span><?= $hasDefaultFile ? 'Remove custom photo and revert to default landing background' : 'Remove custom landing background photo' ?></span>
          </label>
        <?php elseif ($storedHero === 'none' && $hasDefaultFile): ?>
          <label class="check wide">
            <input type="checkbox" name="restore_default_photo" value="1">
            <span>Restore default landing page background photo (<code>assets/landing.jpg</code>)</span>
          </label>
        <?php elseif ($currentHeroUrl !== ''): ?>
          <label class="check wide">
            <input type="checkbox" name="remove_landing_photo" value="1">
            <span>Hide default landing background photo (use first active resort’s cover photo instead)</span>
          </label>
        <?php endif; ?>
      </div>
    </fieldset>

    <fieldset class="cancel-terms wide">
      <legend>Platform booking &amp; security rules</legend>
      <div class="grid-form">
        <label><span>Max advance booking days</span>
          <input type="number" name="max_advance_days" value="<?= (int)($config['max_advance_days'] ?? 365) ?>" min="1" max="730" step="1" required>
        </label>
        <label><span>Max nights per stay</span>
          <input type="number" name="max_nights" value="<?= (int)($config['max_nights'] ?? 30) ?>" min="1" max="90" step="1" required>
        </label>
        <label><span>Max rooms per online booking</span>
          <input type="number" name="max_rooms_per_booking" value="<?= (int)($config['max_rooms_per_booking'] ?? 4) ?>" min="1" max="20" step="1" required>
        </label>
        <label class="check wide">
          <input type="checkbox" name="verify_email" value="1"<?= !empty($config['verify_email']) ? ' checked' : '' ?>>
          <span>Require 6-digit email verification code when guests create an account or book</span>
        </label>
      </div>
    </fieldset>

    <div class="actions wide">
      <button class="btn primary" type="submit">Save platform settings</button>
    </div>
  </form>
</section>

<section class="panel" style="margin-top:1.5rem">
  <div class="panel-head"><h2>Super admin account</h2></div>
  <p class="panel-note">Update your own Super admin name, job title, sign-in email, or password.</p>

  <form method="post" class="grid-form" autocomplete="off">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save_account">

    <label><span>Last name</span>
      <input name="last_name" value="<?= h((string)($superAcct['last_name'] ?? '')) ?>" maxlength="60" required>
    </label>
    <label><span>First name</span>
      <input name="first_name" value="<?= h((string)($superAcct['first_name'] ?? '')) ?>" maxlength="60" required>
    </label>
    <label><span>Middle name <small class="muted">(optional)</small></span>
      <input name="middle_name" value="<?= h((string)($superAcct['middle_name'] ?? '')) ?>" maxlength="60">
    </label>
    <label><span>Sign-in email</span>
      <input type="email" name="email" value="<?= h((string)$superAcct['email']) ?>" maxlength="120" required>
    </label>
    <label><span>Job title</span>
      <input name="role" value="<?= h((string)$superAcct['role']) ?>" maxlength="60" required placeholder="e.g. Platform Administrator">
    </label>
    <label><span>Access level</span>
      <input value="Full platform access (Super admin)" readonly tabindex="-1" style="background:#f8fafc;color:#475569;cursor:default">
    </label>
    <label><span>New password <small class="muted">(leave blank to keep current)</small></span>
      <input type="password" name="new_password" minlength="8" autocomplete="new-password" placeholder="At least 8 characters">
    </label>
    <label><span>Confirm new password</span>
      <input type="password" name="confirm_password" minlength="8" autocomplete="new-password" placeholder="Re-enter new password">
    </label>

    <div class="actions wide">
      <button class="btn primary" type="submit">Update Super admin account</button>
    </div>
  </form>
</section>

<script>
(function () {
  var inp = document.getElementById('landing-photo-input');
  var wrap = document.getElementById('landing-photo-preview-wrap');
  var img = document.getElementById('landing-photo-preview');
  var cap = document.getElementById('landing-photo-caption');
  if (!inp || !wrap || !img) return;
  inp.addEventListener('change', function () {
    var f = inp.files && inp.files[0];
    if (!f) return;
    var reader = new FileReader();
    reader.onload = function (ev) {
      img.src = String(ev.target.result || '');
      wrap.hidden = false;
      if (cap) cap.textContent = 'Selected new landing photo (' + f.name + '). Click "Save platform settings" to apply.';
    };
    reader.readAsDataURL(f);
  });
})();
</script>
<?php admin_end();
