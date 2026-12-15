<?php
declare(strict_types=1);

require_once __DIR__ . '/layout.php';

/** Turn a resort name into a unique URL slug ("Blue Bay Resort" -> "blue-bay-resort"). */
function unique_slug(PDO $pdo, string $name): string
{
    $base = slugify($name);
    $base = $base !== '' ? substr($base, 0, 50) : 'resort';
    $slug = $base;
    $check = $pdo->prepare('SELECT COUNT(*) FROM resort WHERE slug = ?');
    for ($i = 2; ; $i++) {
        $check->execute([$slug]);
        if ((int)$check->fetchColumn() === 0 && !in_array($slug, ['admin', 'assets', 'includes', 'storage', 'database'], true)) {
            return $slug;
        }
        $slug = $base . '-' . $i;
    }
}

/** Read and validate the resort form. Returns the column values. Throws RuntimeException. */
function resort_read_post(array $post): array
{
    $d = [];
    $rules = [
        'name' => [true, 80], 'tagline' => [false, 160], 'description' => [false, 1000],
        'contact_email' => [false, 120], 'contact_phone' => [false, 40], 'checkin_time' => [true, 20], 'checkout_time' => [true, 20],
    ];
    foreach ($rules as $k => [$required, $max]) {
        $v = trim((string)($post[$k] ?? ''));
        if ($required && $v === '') {
            throw new RuntimeException('Fill in the ' . str_replace('_', ' ', $k) . '.');
        }
        if (mb_strlen($v) > $max) {
            throw new RuntimeException('Keep the ' . str_replace('_', ' ', $k) . ' under ' . $max . ' characters.');
        }
        $d[$k] = $v === '' ? null : $v;
    }
    // Complete resort address in inverted pyramid format: City, Barangay, Street/Drive, House/Lot/Bldg. no. + Province/Region
    if (array_key_exists('loc_city', $post) || array_key_exists('loc_barangay', $post) || array_key_exists('loc_street', $post)) {
        $lp = trim((string)($post['loc_province'] ?? ''));
        $lc = trim((string)($post['loc_city'] ?? ''));
        $lb = trim((string)($post['loc_barangay'] ?? ''));
        $ls = trim((string)($post['loc_street'] ?? ''));
        if ($lc === '' || $lb === '' || $ls === '') {
            throw new RuntimeException('Provide the resort’s complete address: City / Municipality, Barangay, and Street / Drive are required.');
        }
        $loc = address_compose($post, 'loc_', 'location');
        $d['province'] = $lp !== '' ? $lp : null;
    } else {
        $loc = trim((string)($post['location'] ?? ''));
        if ($loc === '') {
            throw new RuntimeException('Provide the resort’s complete address.');
        }
        $lp = trim((string)($post['province'] ?? ''));
        $d['province'] = $lp !== '' ? $lp : null;
    }
    if (mb_strlen($loc) > 220) {
        throw new RuntimeException('Keep the resort address under 220 characters.');
    }
    if ($d['province'] !== null && mb_strlen($d['province']) > 80) {
        throw new RuntimeException('Keep the province under 80 characters.');
    }
    $reg = trim((string)($post['region'] ?? ''));
    $d['region'] = $reg !== '' ? mb_substr($reg, 0, 80) : null;
    foreach (['latitude' => 90.0, 'longitude' => 180.0] as $gk => $maxAbs) {
        $gv = trim((string)($post[$gk] ?? ''));
        if ($gv !== '') {
            if (!is_numeric($gv) || abs((float)$gv) > $maxAbs) {
                throw new RuntimeException(ucfirst($gk) . ' must be a valid coordinate between -' . $maxAbs . ' and ' . $maxAbs . '.');
            }
            $d[$gk] = round((float)$gv, 6);
        } else {
            $d[$gk] = null;
        }
    }
    $d['location'] = $loc;
    if ($d['contact_email'] !== null && !filter_var($d['contact_email'], FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('Enter a valid contact email.');
    }
    $theme = (string)($post['theme'] ?? 'ocean');
    $d['theme'] = isset(RESORT_THEMES[$theme]) ? $theme : 'ocean';
    $days = (string)($post['free_cancel_days'] ?? '2');
    if (!ctype_digit($days) || (int)$days > 60) {
        throw new RuntimeException('Free cancellation days must be a whole number from 0 to 60.');
    }
    $d['free_cancel_days'] = (int)$days;
    $cfee = trim((string)($post['cancellation_fee_percent'] ?? '0'));
    if (!ctype_digit($cfee) || (int)$cfee > 100) {
        throw new RuntimeException('Cancellation fee percentage must be a whole number from 0 to 100.');
    }
    $d['cancellation_fee_percent'] = (int)$cfee;
    $d['allow_cancellation'] = (string)($post['allow_cancellation'] ?? '1') === '0' ? 0 : 1;
    $d['online_payment_enabled'] = (string)($post['online_payment_enabled'] ?? '1') === '0' ? 0 : 1;
    $dp = trim((string)($post['downpayment_percent'] ?? '50'));
    if (!ctype_digit($dp) || (int)$dp < 0 || (int)$dp > 100) {
        throw new RuntimeException('Required downpayment percentage must be a whole number from 0 to 100.');
    }
    $d['downpayment_percent'] = (int)$dp;
    foreach (['gcash_name' => 100, 'gcash_number' => 30, 'maya_name' => 100, 'maya_number' => 30] as $pk => $pmax) {
        $pv = trim((string)($post[$pk] ?? ''));
        if (mb_strlen($pv) > $pmax) {
            throw new RuntimeException('Keep the ' . str_replace('_', ' ', $pk) . ' under ' . $pmax . ' characters.');
        }
        $d[$pk] = $pv === '' ? null : $pv;
    }
    $rate = trim((string)($post['exclusive_rate'] ?? ''));
    if ($rate !== '' && (!is_numeric($rate) || (float)$rate < 0)) {
        throw new RuntimeException('The whole-resort price must be a positive number.');
    }
    $d['exclusive_rate'] = $rate === '' ? null : $rate;
    $d['is_active'] = empty($post['is_active']) ? 0 : 1;
    return $d;
}

/** Save an uploaded cover photo for the resort; returns the stored name (relative to /assets) or null when nothing was sent. */
function resort_save_cover(string $slug): ?string
{
    $f = $_FILES['hero'] ?? null;
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if (in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $f['size'] > 8 * 1024 * 1024) {
        throw new RuntimeException('That photo is too big. Use a picture under 8 MB.');
    }
    if ($f['error'] !== UPLOAD_ERR_OK) {
        throw new RuntimeException('The photo could not be uploaded. Please try again.');
    }
    $info = @getimagesize($f['tmp_name']);
    $ext = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'][$info[2] ?? 0] ?? null;
    if (!$ext) {
        throw new RuntimeException('Use a JPG, PNG or WebP picture.');
    }
    $dir = __DIR__ . '/../assets/resorts';
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
        throw new RuntimeException('Could not save the photo: the assets/resorts folder is not writable.');
    }
    $name = $slug . '.' . $ext;
    if (!move_uploaded_file($f['tmp_name'], $dir . '/' . $name)) {
        throw new RuntimeException('Could not save the photo: the assets/resorts folder is not writable.');
    }
    // Saved first, so a failed upload never leaves the resort without a photo. Now remove an older one with another file type.
    foreach (glob($dir . '/' . $slug . '.*') ?: [] as $old) {
        if (basename($old) !== $name) {
            @unlink($old);
        }
    }
    clearstatcache();
    return 'resorts/' . $name;
}

/** Save an uploaded GCash or Maya QR image for the resort; returns relative path under /assets or null. */
function resort_save_qr(string $slug, string $fieldName, string $walletKey): ?string
{
    $f = $_FILES[$fieldName] ?? null;
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if (in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $f['size'] > 8 * 1024 * 1024) {
        throw new RuntimeException('That QR code image is too big. Use a picture under 8 MB.');
    }
    if ($f['error'] !== UPLOAD_ERR_OK) {
        throw new RuntimeException('The QR code image could not be uploaded. Please try again.');
    }
    $info = @getimagesize($f['tmp_name']);
    $ext = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'][$info[2] ?? 0] ?? null;
    if (!$ext) {
        throw new RuntimeException('Use a JPG, PNG or WebP picture for the QR code.');
    }
    $dir = __DIR__ . '/../assets/resorts/qr';
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
        throw new RuntimeException('Could not save the QR code: the assets/resorts/qr folder is not writable.');
    }
    $name = $slug . '-' . $walletKey . '.' . $ext;
    if (!move_uploaded_file($f['tmp_name'], $dir . '/' . $name)) {
        throw new RuntimeException('Could not save the QR code: the assets/resorts/qr folder is not writable.');
    }
    foreach (glob($dir . '/' . $slug . '-' . $walletKey . '.*') ?: [] as $old) {
        if (basename($old) !== $name) {
            @unlink($old);
        }
    }
    clearstatcache();
    return 'resorts/qr/' . $name;
}

/** Process uploaded or removed GCash/Maya QR files for resort settings. */
function resort_qr_uploads(string $slug, array $post, array $currentResort): array
{
    $out = [];
    foreach (['gcash_qr' => 'gcash', 'maya_qr' => 'maya'] as $col => $wKey) {
        $uploaded = resort_save_qr($slug, $col, $wKey);
        if ($uploaded !== null) {
            $out[$col] = $uploaded;
        } elseif (!empty($post['remove_' . $col])) {
            $old = (string)($currentResort[$col] ?? '');
            if ($old !== '' && preg_match('#^resorts/qr/[a-z0-9_\-]+\.(jpe?g|png|webp)$#i', $old) && is_file(__DIR__ . '/../assets/' . $old)) {
                @unlink(__DIR__ . '/../assets/' . $old);
            }
            $out[$col] = null;
        }
    }
    if (!empty($post['online_payment_enabled'])) {
        $finalG = array_key_exists('gcash_qr', $out) ? (string)($out['gcash_qr'] ?? '') : (string)($currentResort['gcash_qr'] ?? '');
        $finalM = array_key_exists('maya_qr', $out)  ? (string)($out['maya_qr'] ?? '')  : (string)($currentResort['maya_qr'] ?? '');
        $hasG = $finalG !== '' && is_file(__DIR__ . '/../assets/' . $finalG);
        $hasM = $finalM !== '' && is_file(__DIR__ . '/../assets/' . $finalM);
        if (!$hasG || !$hasM) {
            throw new RuntimeException('Please upload both GCash QR code and Maya QR code photos while online payments are enabled.');
        }
    }
    return $out;
}

/** Interactive Leaflet map picker for resort latitude & longitude (defaults to Zamboanga City). */
function resort_map_picker_fields(array $r = []): void
{
    $v = fn(string $k, string $def = '') => h($r[$k] ?? $def);
    ?>
      <input type="hidden" name="latitude" id="resort-lat" value="<?= $v('latitude') ?>">
      <input type="hidden" name="longitude" id="resort-lng" value="<?= $v('longitude') ?>">
      <div class="map-picker-wrap" style="margin-top:12px">
        <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;margin-bottom:8px">
          <div>
            <strong style="font-size:13.5px">Pin location on map</strong>
            <small class="muted" id="resort-pin-readout" style="margin-left:8px">
              <?= ($v('latitude') !== '' && $v('longitude') !== '') ? ($v('latitude') . ', ' . $v('longitude')) : 'Click on the map to drop a pin (defaults to Zamboanga City)' ?>
            </small>
          </div>
          <div style="display:flex;gap:6px;flex-wrap:wrap">
            <button type="button" class="btn sm" id="resort-pin-locate">Locate from address</button>
            <button type="button" class="btn sm" id="resort-pin-clear"<?= ($v('latitude') === '' || $v('longitude') === '') ? ' hidden' : '' ?>>Clear pin</button>
          </div>
        </div>
        <div id="resort-map-picker" style="height:280px;width:100%;border-radius:6px;border:1px solid var(--mg-line-strong,#cbd5e1);background:#f1f5f9;z-index:1"></div>
      </div>
      <?php static $leafletLoaded = false; if (!$leafletLoaded): $leafletLoaded = true; ?>
      <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" crossorigin="">
      <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" crossorigin=""></script>
      <script>
      (function () {
        var mapEl = document.getElementById('resort-map-picker');
        var latIn = document.getElementById('resort-lat');
        var lngIn = document.getElementById('resort-lng');
        var readout = document.getElementById('resort-pin-readout');
        var clearBtn = document.getElementById('resort-pin-clear');
        var locateBtn = document.getElementById('resort-pin-locate');
        if (!mapEl || !latIn || !lngIn) return;

        function initPicker() {
          if (typeof L === 'undefined') {
            mapEl.innerHTML = '<p class="muted" style="padding:18px;margin:0">Map could not load offline. You can still save the address above.</p>';
            return;
          }
          var hasPin = latIn.value !== '' && lngIn.value !== '';
          var startLat = hasPin ? parseFloat(latIn.value) : 6.9214;
          var startLng = hasPin ? parseFloat(lngIn.value) : 122.0790;
          var map = L.map(mapEl).setView([startLat, startLng], hasPin ? 15 : 12);
          L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution: '&copy; OpenStreetMap'
          }).addTo(map);

          var marker = null;
          function setPin(lat, lng, pan) {
            var fLat = Number(lat).toFixed(6);
            var fLng = Number(lng).toFixed(6);
            latIn.value = fLat;
            lngIn.value = fLng;
            if (readout) readout.textContent = 'Pinned: ' + fLat + ', ' + fLng + ' (drag pin or click map to adjust)';
            if (clearBtn) clearBtn.hidden = false;
            if (!marker) {
              marker = L.marker([lat, lng], { draggable: true }).addTo(map);
              marker.on('dragend', function () {
                var p = marker.getLatLng();
                setPin(p.lat, p.lng, false);
              });
            } else {
              marker.setLatLng([lat, lng]);
            }
            if (pan) map.setView([lat, lng], Math.max(map.getZoom(), 15));
          }

          if (hasPin) setPin(startLat, startLng, false);

          map.on('click', function (e) {
            setPin(e.latlng.lat, e.latlng.lng, false);
          });

          if (clearBtn) {
            clearBtn.addEventListener('click', function () {
              latIn.value = '';
              lngIn.value = '';
              if (marker) { map.removeLayer(marker); marker = null; }
              if (readout) readout.textContent = 'Click on the map to drop a pin (defaults to Zamboanga City)';
              clearBtn.hidden = true;
            });
          }

          if (locateBtn) {
            locateBtn.addEventListener('click', function () {
              var parts = [];
              ['loc_street', 'loc_barangay', 'loc_city', 'loc_province'].forEach(function (nm) {
                var el = document.querySelector('[name="' + nm + '"]');
                if (el && el.value.trim()) parts.push(el.value.trim());
              });
              if (!parts.length) parts.push('Zamboanga City');
              var q = parts.join(', ') + ', Philippines';
              locateBtn.disabled = true;
              locateBtn.textContent = 'Locating…';
              fetch('https://nominatim.openstreetmap.org/search?format=json&limit=1&q=' + encodeURIComponent(q))
                .then(function (r) { return r.json(); })
                .then(function (arr) {
                  if (arr && arr[0]) {
                    setPin(parseFloat(arr[0].lat), parseFloat(arr[0].lon), true);
                  } else if (readout) {
                    readout.textContent = 'Address not found on map — click the map manually to drop a pin.';
                  }
                })
                .catch(function () {
                  if (readout) readout.textContent = 'Could not look up address — click the map manually to drop a pin.';
                })
                .finally(function () {
                  locateBtn.disabled = false;
                  locateBtn.textContent = 'Locate from address';
                });
            });
          }

          setTimeout(function () { map.invalidateSize(); }, 200);
        }

        if (document.readyState === 'loading') {
          document.addEventListener('DOMContentLoaded', initPicker);
        } else {
          initPicker();
        }
      })();
      </script>
      <?php endif;
}

/** The fields shared by "add a resort" and "resort settings". */
function resort_form_fields(array $r = []): void
{
    $v = fn(string $k, string $def = '') => h($r[$k] ?? $def);
    $locParts = address_parse((string)($r['location'] ?? ''), (string)($r['province'] ?? ''));
    if (!empty($r['island_group'])) {
        $locParts['island_group'] = (string)$r['island_group'];
    }
    ?>
    <label class="wide"><span>Resort name</span><input placeholder="e.g. Hannah’s Nature Camp" name="name" value="<?= $v('name') ?>" maxlength="80" required></label>
    <fieldset class="cancel-terms wide">
      <legend>Complete resort address <small class="muted">(City, Barangay, Street / Drive, House / Lot no.)</small></legend>
      <p class="muted" style="margin:0 0 10px;font-size:13px">Make sure the resort is within <strong>Zamboanga City</strong>.</p>
      <?= address_fields_html($locParts, 'loc_', true, false) ?>
      <?php resort_map_picker_fields($r); ?>
    </fieldset>
    <label class="wide"><span>Tagline</span><input placeholder="e.g. Rest by the lake" name="tagline" value="<?= $v('tagline') ?>" maxlength="160"></label>
    <label class="wide"><span>About the resort</span><textarea name="description" rows="3" maxlength="1000"><?= $v('description') ?></textarea></label>
    <label><span>Contact email</span><input placeholder="e.g. hello@yourresort.com" type="email" name="contact_email" value="<?= $v('contact_email') ?>" maxlength="120"></label>
    <label><span>Contact phone</span><input placeholder="e.g. 0917 123 4567" name="contact_phone" value="<?= $v('contact_phone') ?>" maxlength="40"></label>
    <label><span>Check-in time</span><input placeholder="e.g. 2:00 PM" name="checkin_time" value="<?= $v('checkin_time', '2:00 PM') ?>" maxlength="20" required></label>
    <label><span>Check-out time</span><input placeholder="e.g. 12:00 NN" name="checkout_time" value="<?= $v('checkout_time', '12:00 NN') ?>" maxlength="20" required></label>
    <?php resort_cancel_fields($r, $v); ?>
    <?php resort_payment_fields($r, $v); ?>
    <label><span>Price to book the whole resort (per night)</span><input type="number" name="exclusive_rate" value="<?= $v('exclusive_rate') ?>" min="0" step="0.01" placeholder="Blank = total of all room rates"></label>
    <label><span>Colour theme</span>
      <select name="theme">
        <?php foreach (RESORT_THEMES as $k => $_): ?><option value="<?= h($k) ?>"<?= ($r['theme'] ?? 'ocean') === $k ? ' selected' : '' ?>><?= h(ucfirst($k)) ?></option><?php endforeach; ?>
      </select>
    </label>
    <?php if (basename($_SERVER['SCRIPT_NAME'] ?? '') !== 'settings.php'): ?>
    <label><span>Cover photo (JPG, PNG or WebP, under 8 MB)</span><input type="file" name="hero" accept="image/jpeg,image/png,image/webp"></label>
    <?php $coverFile = (string)($r['hero_image'] ?? ''); if ($coverFile !== '' && is_file(__DIR__ . '/../assets/' . $coverFile)): ?>
      <p class="wide wiz-cover"><img src="../assets/<?= h($coverFile) ?>?v=<?= (int)filemtime(__DIR__ . '/../assets/' . $coverFile) ?>" alt="Current cover photo"><span class="muted">Current cover photo. Choose a new file to replace it.</span></p>
    <?php endif; ?>
    <?php endif; ?>
    <label class="check wide"><input type="checkbox" name="is_active" value="1"<?= ($r['is_active'] ?? 1) ? ' checked' : '' ?>><span>Open for bookings and listed on the resort directory</span></label>
    <?php
}


/** The two cancellation terms: a switch, and how many days before check-in the last online cancellation is. */
function resort_cancel_fields(array $r, callable $v): void
{
    $on = (int)($r['allow_cancellation'] ?? 1) === 1;
    ?>
    <fieldset class="cancel-terms wide">
      <legend>Guest cancellation</legend>
      <input type="hidden" name="allow_cancellation" value="0">
      <label class="check"><input type="checkbox" name="allow_cancellation" value="1" data-cancel-switch<?= $on ? ' checked' : '' ?>><span>Let guests cancel their booking online</span></label>
      <label class="cancel-days"><span>Last day to cancel: how many days before check-in</span>
        <input type="number" name="free_cancel_days" value="<?= $v('free_cancel_days', '2') ?>" min="0" max="60" step="1" placeholder="e.g. 2">
      </label>
      <label class="cancel-days"><span>Cancellation fee (% of total deducted on cancel)</span>
        <input type="number" name="cancellation_fee_percent" value="<?= $v('cancellation_fee_percent', '0') ?>" min="0" max="100" step="1" placeholder="e.g. 20 (0 = free)">
      </label>
    </fieldset>
    <?php
}

/** GCash & Maya downpayment settings (per resort). */
function resort_payment_fields(array $r, callable $v): void
{
    $payOn = (int)($r['online_payment_enabled'] ?? 1) === 1;
    ?>
    <fieldset class="cancel-terms wide">
      <legend>GCash &amp; Maya payments</legend>
      <input type="hidden" name="online_payment_enabled" value="0">
      <label class="check"><input type="checkbox" name="online_payment_enabled" value="1" data-pay-switch<?= $payOn ? ' checked' : '' ?>><span>Accept GCash &amp; Maya downpayments</span></label>
      <label class="cancel-days"><span>Required downpayment (%)</span>
        <input type="number" name="downpayment_percent" value="<?= $v('downpayment_percent', '50') ?>" min="0" max="100" step="1" placeholder="e.g. 50 (0 = none, 100 = full)">
      </label>
      <div class="grid-form">
        <label><span>GCash account name</span><input name="gcash_name" value="<?= $v('gcash_name') ?>" maxlength="100" placeholder="Account holder / Resort name"></label>
        <label><span>GCash number</span><input name="gcash_number" value="<?= $v('gcash_number') ?>" maxlength="30" placeholder="0917 123 4567"></label>
        <label><span>Maya account name</span><input name="maya_name" value="<?= $v('maya_name') ?>" maxlength="100" placeholder="Account holder / Resort name"></label>
        <label><span>Maya number</span><input name="maya_number" value="<?= $v('maya_number') ?>" maxlength="30" placeholder="0918 765 4321"></label>
      </div>
      <?php if (basename($_SERVER['SCRIPT_NAME'] ?? '') === 'settings.php'):
          $gQr = (string)($r['gcash_qr'] ?? '');
          $mQr = (string)($r['maya_qr'] ?? '');
          $hasGqr = $gQr !== '' && is_file(__DIR__ . '/../assets/' . $gQr);
          $hasMqr = $mQr !== '' && is_file(__DIR__ . '/../assets/' . $mQr);
      ?>
      <div class="grid-form" style="margin-top:10px">
        <div>
          <label><span>GCash QR code <small class="muted">(required, JPG/PNG/WebP)</small></span>
            <input type="file" name="gcash_qr" accept="image/jpeg,image/png,image/webp" data-qr-input data-has-qr="<?= $hasGqr ? '1' : '0' ?>"<?= ($payOn && !$hasGqr) ? ' required' : '' ?>>
          </label>
          <?php if ($hasGqr): ?>
            <div style="display:flex;align-items:center;gap:10px;margin-top:6px">
              <img src="../assets/<?= h($gQr) ?>?v=<?= (int)filemtime(__DIR__ . '/../assets/' . $gQr) ?>" alt="Current GCash QR" style="width:58px;height:58px;object-fit:cover;border-radius:4px;border:1px solid var(--mg-line-strong,#cbd5e1)">
              <label class="check" style="margin:0"><input type="checkbox" name="remove_gcash_qr" value="1"><span>Replace / remove current GCash QR</span></label>
            </div>
          <?php endif; ?>
        </div>
        <div>
          <label><span>Maya QR code <small class="muted">(required, JPG/PNG/WebP)</small></span>
            <input type="file" name="maya_qr" accept="image/jpeg,image/png,image/webp" data-qr-input data-has-qr="<?= $hasMqr ? '1' : '0' ?>"<?= ($payOn && !$hasMqr) ? ' required' : '' ?>>
          </label>
          <?php if ($hasMqr): ?>
            <div style="display:flex;align-items:center;gap:10px;margin-top:6px">
              <img src="../assets/<?= h($mQr) ?>?v=<?= (int)filemtime(__DIR__ . '/../assets/' . $mQr) ?>" alt="Current Maya QR" style="width:58px;height:58px;object-fit:cover;border-radius:4px;border:1px solid var(--mg-line-strong,#cbd5e1)">
              <label class="check" style="margin:0"><input type="checkbox" name="remove_maya_qr" value="1"><span>Replace / remove current Maya QR</span></label>
            </div>
          <?php endif; ?>
        </div>
      </div>
      <?php endif; ?>
    </fieldset>
    <?php
}
