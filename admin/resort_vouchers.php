<?php
/**
 * Resort Vouchers — Managed by Resort Admins (and Superadmin when managing a resort).
 * Creates and manages resort-specific voucher codes (resort_id = $RID).
 * Platform-wide vouchers (resort_id IS NULL) can ONLY be created and edited by the Superadmin in platform_vouchers.php.
 */
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/booking.php';

$staffMember = require_login($pdo, false, 'admin');
$isSuper     = staff_can($staffMember, 'super');
$RID         = resort_id();
$self        = 'resort_vouchers.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');

    try {
        if ($action === 'save') {
            $id        = (int)($_POST['voucher_id'] ?? 0);
            $code      = normalize_voucher_code((string)($_POST['code'] ?? ''));
            $title     = trim((string)($_POST['title'] ?? ''));
            $kind      = (string)($_POST['discount_kind'] ?? 'percent');
            $kind      = in_array($kind, ['percent', 'fixed'], true) ? $kind : 'percent';
            $val       = round((float)($_POST['discount_value'] ?? 0), 2);
            $maxDisc   = parse_voucher_max_discount_post($_POST, $kind);
            $minSpend  = round(max(0.0, (float)($_POST['min_spend'] ?? 0)), 2);
            $req       = parse_voucher_requirement_post($_POST);
            $maxUsesIn = trim((string)($_POST['max_uses'] ?? ''));
            $maxUses   = $maxUsesIn !== '' ? max(1, (int)$maxUsesIn) : null;
            $start     = trim((string)($_POST['start_date'] ?? ''));
            $end       = trim((string)($_POST['end_date'] ?? ''));
            $isPublic  = !empty($_POST['is_public']) ? 1 : 0;
            $isActive  = !empty($_POST['is_active']) ? 1 : 0;
            $note      = trim((string)($_POST['note'] ?? ''));

            if (!preg_match('/^[A-Z0-9][A-Z0-9_-]{2,29}$/', $code)) {
                throw new RuntimeException('Enter a voucher code of 3–30 letters, numbers, hyphens, or underscores (e.g. SUMMER10).');
            }
            if ($title === '' || mb_strlen($title) > 100) {
                throw new RuntimeException('Enter a resort voucher title (up to 100 characters).');
            }
            if ($kind === 'percent' && ($val <= 0 || $val > 90)) {
                throw new RuntimeException('Percentage discount must be between 1% and 90%.');
            }
            if ($kind === 'fixed' && ($val <= 0 || $val > 100000)) {
                throw new RuntimeException('Fixed voucher amount must be greater than zero (up to ₱100,000).');
            }
            if ($start !== '' && !valid_date($start)) {
                throw new RuntimeException('Enter a valid start date.');
            }
            if ($end !== '' && !valid_date($end)) {
                throw new RuntimeException('Enter a valid end date.');
            }
            if ($start !== '' && $end !== '' && $end < $start) {
                throw new RuntimeException('End date must be on or after the start date.');
            }
            if (mb_strlen($note) > 200) {
                throw new RuntimeException('Keep the note under 200 characters.');
            }

            $dup = $pdo->prepare('SELECT voucher_id, resort_id FROM voucher WHERE code = ? AND archived_at IS NULL AND voucher_id <> ? LIMIT 1');
            $dup->execute([$code, $id]);
            if ($dupRow = $dup->fetch()) {
                throw new RuntimeException(
                    'Voucher code "' . $code . '" is already in use by '
                    . ($dupRow['resort_id'] === null ? 'a Platform Voucher.' : 'another Resort Voucher.')
                );
            }

            if ($id > 0) {
                $chk = $pdo->prepare('SELECT * FROM voucher WHERE voucher_id = ? AND resort_id = ? AND archived_at IS NULL');
                $chk->execute([$id, $RID]);
                if (!$chk->fetch()) {
                    throw new RuntimeException('You can only edit resort vouchers belonging to this resort.');
                }
                $pdo->prepare(
                    'UPDATE voucher
                        SET code = ?, title = ?, discount_kind = ?, discount_value = ?, max_discount = ?,
                            min_spend = ?, req_type = ?, req_operator = ?, req_value = ?,
                            max_uses = ?, start_date = ?, end_date = ?,
                            is_public = ?, is_active = ?, note = ?
                      WHERE voucher_id = ? AND resort_id = ?'
                )->execute([
                    $code, $title, $kind, $val, $maxDisc,
                    $minSpend, $req['req_type'], $req['req_operator'], $req['req_value'],
                    $maxUses,
                    $start !== '' ? $start : null,
                    $end !== '' ? $end : null,
                    $isPublic, $isActive,
                    $note !== '' ? $note : null,
                    $id, $RID,
                ]);
                flash('Resort voucher ' . $code . ' updated.');
            } else {
                $pdo->prepare(
                    'INSERT INTO voucher (resort_id, code, title, discount_kind, discount_value, max_discount, min_spend, req_type, req_operator, req_value, max_uses, start_date, end_date, is_public, is_active, note, created_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                )->execute([
                    $RID, $code, $title, $kind, $val, $maxDisc,
                    $minSpend, $req['req_type'], $req['req_operator'], $req['req_value'],
                    $maxUses,
                    $start !== '' ? $start : null,
                    $end !== '' ? $end : null,
                    $isPublic, $isActive,
                    $note !== '' ? $note : null,
                    (int)$staffMember['staff_id'],
                ]);
                flash('Resort voucher ' . $code . ' created for ' . $config['resort'] . '.');
            }
        } elseif ($action === 'toggle') {
            $id = (int)($_POST['voucher_id'] ?? 0);
            $pdo->prepare('UPDATE voucher SET is_active = 1 - is_active WHERE voucher_id = ? AND resort_id = ? AND archived_at IS NULL')
                ->execute([$id, $RID]);
            flash('Resort voucher status updated.');
        } elseif ($action === 'delete') {
            $id = (int)($_POST['voucher_id'] ?? 0);
            $pdo->prepare('UPDATE voucher SET archived_at = NOW(), is_active = 0 WHERE voucher_id = ? AND resort_id = ? AND archived_at IS NULL')
                ->execute([$id, $RID]);
            flash('Resort voucher archived.');
        }
    } catch (RuntimeException $e) {
        flash($e->getMessage(), 'error');
    }
    redirect($self);
}

$stmt = $pdo->prepare(
    "SELECT v.*,
            (SELECT COUNT(*) FROM reservation r WHERE r.resort_voucher_id = v.voucher_id AND r.status <> 'Cancelled') AS used_count
       FROM voucher v
      WHERE v.resort_id = ? AND v.archived_at IS NULL
      ORDER BY v.is_active DESC, v.voucher_id DESC"
);
$stmt->execute([$RID]);
$rows = $stmt->fetchAll();

// Active Platform Vouchers (read-only reference for Resort Admins; editable in platform_vouchers.php by Superadmin)
$platformRows = $pdo->query(
    "SELECT v.* FROM voucher v WHERE v.resort_id IS NULL AND v.is_active = 1 AND v.archived_at IS NULL ORDER BY v.voucher_id DESC"
)->fetchAll();

$records = [];
foreach ($rows as $r) {
    $records[(int)$r['voucher_id']] = [
        'code'           => (string)$r['code'],
        'title'          => (string)$r['title'],
        'discount_kind'  => (string)$r['discount_kind'],
        'discount_value' => rtrim(rtrim(number_format((float)$r['discount_value'], 2, '.', ''), '0'), '.'),
        'max_discount'   => !empty($r['max_discount']) && (float)$r['max_discount'] > 0 ? rtrim(rtrim(number_format((float)$r['max_discount'], 2, '.', ''), '0'), '.') : '',
        'min_spend'      => (float)$r['min_spend'] > 0 ? rtrim(rtrim(number_format((float)$r['min_spend'], 2, '.', ''), '0'), '.') : '',
        'req_type'       => (string)($r['req_type'] ?? 'none'),
        'req_operator'   => (string)($r['req_operator'] ?? '>='),
        'req_value'      => (string)($r['req_type'] ?? 'none') !== 'none' ? rtrim(rtrim(number_format((float)($r['req_value'] ?? 0), 2, '.', ''), '0'), '.') : '',
        'max_uses'       => $r['max_uses'] !== null ? (string)(int)$r['max_uses'] : '',
        'start_date'     => (string)($r['start_date'] ?? ''),
        'end_date'       => (string)($r['end_date'] ?? ''),
        'is_public'      => (int)$r['is_public'] ? '1' : '0',
        'is_active'      => (int)$r['is_active'] ? '1' : '0',
        'note'           => (string)($r['note'] ?? ''),
    ];
}

admin_start('Resort vouchers', 'resort_vouchers');
admin_head(
    'Resort vouchers',
    'Voucher codes for ' . $config['resort'] . ' (separate from Superadmin Platform Vouchers)',
    '<button type="button" class="btn primary" data-form-open="crud-modal">Add resort voucher</button>'
);
?>
<?= facilities_subnav('resort_vouchers') ?>

<section class="panel" style="margin-bottom:16px">
  <h2 style="margin:0 0 6px;font-size:16px">Resort Vouchers for <?= h($config['resort']) ?></h2>
  <p class="muted" style="margin:0">
    Create promo voucher codes valid exclusively at <strong><?= h($config['resort']) ?></strong>.
    Platform-wide vouchers valid across all resorts are managed separately by the Superadmin<?= $isSuper ? ' (<a href="platform_vouchers.php">Manage Platform Vouchers &rarr;</a>)' : '' ?>.
  </p>
</section>

<section class="panel flush" data-dt-scope>
  <?php if (!$rows): ?>
    <p class="empty">No resort vouchers for <?= h($config['resort']) ?> yet. <button type="button" class="link-btn" data-form-open="crud-modal">Add the first resort voucher</button> (e.g. <code>SUMMER10</code>).</p>
  <?php else: ?>
  <div class="dt-toolbar" data-dt-toolbar>
    <input type="search" data-dt-q placeholder="Filter by code, title, or note…" aria-label="Filter resort vouchers" maxlength="80" autocomplete="off">
    <select data-dt-col="6" aria-label="Filter by checkout display">
      <option value="">All displays</option>
      <option value="Clickable chip">Clickable chip</option>
      <option value="Code only">Code only</option>
    </select>
    <select data-dt-col="7" aria-label="Filter by status">
      <option value="">All statuses</option>
      <option value="Active">Active</option>
      <option value="Paused">Paused</option>
    </select>
    <span class="dt-count muted" data-dt-count></span>
    <button type="button" class="btn sm" data-dt-reset hidden>Reset</button>
  </div>
  <div class="table-scroll">
    <table>
      <thead>
        <tr>
          <th>Code</th>
          <th>Title</th>
          <th class="num">Discount</th>
          <th class="num">Conditions</th>
          <th>Valid dates</th>
          <th class="num">Redemptions</th>
          <th>Checkout display</th>
          <th>Status</th>
          <th class="right">Actions</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($rows as $r):
          $vid = (int)$r['voucher_id'];
          $datesLbl = ($r['start_date'] || $r['end_date'])
              ? (($r['start_date'] ? fdate($r['start_date']) : 'Any') . ' – ' . ($r['end_date'] ? fdate($r['end_date']) : 'Ongoing'))
              : 'All dates';
          $usesLbl = (int)$r['used_count'] . ($r['max_uses'] !== null ? ' / ' . (int)$r['max_uses'] : ' / ∞');
      ?>
        <tr>
          <td class="nowrap"><code class="ref-code" style="font-weight:700"><?= h($r['code']) ?></code></td>
          <td>
            <strong><?= h($r['title']) ?></strong>
            <?php if (!empty($r['note'])): ?><br><small class="muted"><?= h($r['note']) ?></small><?php endif; ?>
          </td>
          <td class="num"><strong><?= h(voucher_value_label($r)) ?></strong></td>
          <td class="num">
            <?php $reqLbl = voucher_requirement_label($r); ?>
            <?= (float)$r['min_spend'] > 0.004 ? '<div>Min: ' . h(money($r['min_spend'])) . '</div>' : '' ?>
            <?= $reqLbl !== '' ? '<small class="badge pending">' . h($reqLbl) . '</small>' : ((float)$r['min_spend'] <= 0.004 ? '<span class="muted">None</span>' : '') ?>
          </td>
          <td class="nowrap"><?= h($datesLbl) ?></td>
          <td class="num"><?= h($usesLbl) ?></td>
          <td class="nowrap"><span class="badge <?= (int)$r['is_public'] ? 'confirmed' : 'pending' ?>"><?= (int)$r['is_public'] ? 'Clickable chip' : 'Code only' ?></span></td>
          <td class="nowrap"><span class="badge <?= (int)$r['is_active'] ? 'yes' : 'no' ?>"><?= (int)$r['is_active'] ? 'Active' : 'Paused' ?></span></td>
          <td class="row-actions">
            <div class="act-group">
              <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="toggle">
                <input type="hidden" name="voucher_id" value="<?= $vid ?>">
                <button class="btn sm" type="submit"><?= (int)$r['is_active'] ? 'Pause' : 'Activate' ?></button>
              </form>
              <a class="btn sm" href="<?= h($self . '?edit=' . $vid) ?>" data-form-open="crud-modal" data-id="<?= $vid ?>">Edit</a>
              <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="voucher_id" value="<?= $vid ?>">
                <button class="btn sm danger" type="submit" data-confirm="Remove resort voucher <?= h($r['code']) ?>?" data-confirm-title="Remove resort voucher" data-confirm-ok="Yes, remove" data-confirm-tone="danger">Remove</button>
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

<?php if ($platformRows): ?>
<section class="panel flush" style="margin-top:20px" data-dt-scope>
  <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;padding:16px 18px 8px">
    <div>
      <h2 style="margin:0 0 4px;font-size:16px">Active Platform Vouchers (Superadmin)</h2>
      <p class="muted" style="margin:0;font-size:13px">Created by the Superadmin and accepted across all resorts on <?= h($config['platform']) ?>.</p>
    </div>
    <?php if ($isSuper): ?><a class="btn sm" href="platform_vouchers.php">Manage platform vouchers &rarr;</a><?php endif; ?>
  </div>
  <div class="dt-toolbar" data-dt-toolbar>
    <input type="search" data-dt-q placeholder="Filter platform vouchers…" aria-label="Filter platform vouchers" maxlength="80" autocomplete="off">
    <span class="dt-count muted" data-dt-count></span>
    <button type="button" class="btn sm" data-dt-reset hidden>Reset</button>
  </div>
  <div class="table-scroll">
    <table>
      <thead>
        <tr>
          <th>Code</th>
          <th>Title</th>
          <th class="num">Discount</th>
          <th class="num">Conditions</th>
          <th>Valid dates</th>
          <th>Managed by</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($platformRows as $pv):
          $pDates = ($pv['start_date'] || $pv['end_date'])
              ? (($pv['start_date'] ? fdate($pv['start_date']) : 'Any') . ' – ' . ($pv['end_date'] ? fdate($pv['end_date']) : 'Ongoing'))
              : 'All dates';
      ?>
        <tr>
          <td class="nowrap"><code class="ref-code" style="font-weight:700"><?= h($pv['code']) ?></code></td>
          <td>
            <strong><?= h($pv['title']) ?></strong>
            <?php if (!empty($pv['note'])): ?><br><small class="muted"><?= h($pv['note']) ?></small><?php endif; ?>
          </td>
          <td class="num"><strong><?= h(voucher_value_label($pv)) ?></strong></td>
          <td class="num"><?= (float)$pv['min_spend'] > 0.004 ? h(money($pv['min_spend'])) : '<span class="muted">None</span>' ?></td>
          <td class="nowrap"><?= h($pDates) ?></td>
          <td class="nowrap"><span class="badge confirmed">Superadmin</span></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>
<?php endif; ?>

<div class="modal" id="crud-modal" data-form-modal role="dialog" aria-modal="true" aria-labelledby="crud-title"
     data-title-add="Add resort voucher" data-title-edit="Edit resort voucher">
  <div class="modal-card form-card">
    <div class="modal-head">
      <h2 id="crud-title">Add resort voucher</h2>
      <button type="button" class="modal-x" data-modal-close aria-label="Close">&times;</button>
    </div>
    <form method="post" class="grid-form" style="grid-template-columns:repeat(2,minmax(0,1fr))">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="save">
      <input type="hidden" name="voucher_id" value="" data-record-id>

      <label><span>Voucher code</span>
        <input type="text" name="code" maxlength="30" placeholder="e.g. SUMMER10" style="text-transform:uppercase" autocapitalize="characters" required>
      </label>
      <label><span>Voucher title</span>
        <input type="text" name="title" maxlength="100" placeholder="e.g. Summer Resort Promo" required>
      </label>

      <label><span>Discount type</span>
        <select name="discount_kind" id="v-disc-kind">
          <option value="percent">Percentage off (%)</option>
          <option value="fixed">Fixed PHP amount off (₱)</option>
        </select>
      </label>
      <label><span id="v-disc-val-label">Percentage off (%)</span>
        <input type="number" name="discount_value" id="v-disc-val" value="10" min="1" max="90" step="0.5" placeholder="e.g. 20" required>
      </label>

      <label class="wide" id="v-cap-wrap"><span>Max discount cap <small class="muted">(optional, ₱ — e.g. 500 caps a 20% discount at ₱500)</small></span>
        <input type="number" name="max_discount" id="v-cap-input" min="1" max="500000" step="1" placeholder="No cap (leave blank)">
      </label>

      <label><span>Min. booking spend <small class="muted">(optional, ₱)</small></span>
        <input type="number" name="min_spend" min="0" max="500000" step="1" placeholder="0 = no minimum">
      </label>
      <label><span>Max redemptions <small class="muted">(optional)</small></span>
        <input type="number" name="max_uses" min="1" max="100000" step="1" placeholder="Unlimited">
      </label>

      <label class="wide"><span>Guest eligibility requirement <small class="muted">(optional)</small></span>
        <select name="req_type" id="v-req-type">
          <option value="none">None (all guests)</option>
          <option value="total_spent">User total amount spent (₱)</option>
          <option value="booking_count">User total bookings count</option>
        </select>
      </label>
      <div class="wide" id="v-req-params" style="display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px" hidden>
        <label><span>Condition</span>
          <select name="req_operator" id="v-req-op">
            <option value="<">Less than (&lt;)</option>
            <option value="<=">At most (&le;)</option>
            <option value=">">More than (&gt;)</option>
            <option value=">=" selected>At least (&ge;)</option>
          </select>
        </label>
        <label><span id="v-req-val-label">Threshold amount (₱)</span>
          <input type="number" name="req_value" id="v-req-val" min="0" max="10000000" step="0.01" placeholder="e.g. 1000">
        </label>
      </div>

      <label><span>Start date <small class="muted">(optional)</small></span>
        <input type="date" name="start_date">
      </label>
      <label><span>End date <small class="muted">(optional)</small></span>
        <input type="date" name="end_date">
      </label>

      <label><span>Checkout visibility</span>
        <select name="is_public">
          <option value="1">Clickable chip at checkout</option>
          <option value="0">Secret code only (typed)</option>
        </select>
      </label>
      <label><span>Status</span>
        <select name="is_active">
          <option value="1">Active (<?= h($config['resort']) ?>)</option>
          <option value="0">Paused</option>
        </select>
      </label>

      <label class="wide"><span>Short note <small class="muted">(optional, shown to guests)</small></span>
        <input type="text" name="note" maxlength="200" placeholder="e.g. Valid on overnight rooms and day-use cottages">
      </label>

      <div class="modal-actions wide">
        <button class="btn" type="button" data-modal-close>Cancel</button>
        <button class="btn primary" type="submit">Save resort voucher</button>
      </div>
    </form>
  </div>
</div>
<script type="application/json" id="crud-records"><?= json_encode($records, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_FORCE_OBJECT) ?></script>
<script>
(function(){
  const kindSel = document.getElementById('v-disc-kind');
  const valLbl  = document.getElementById('v-disc-val-label');
  const valIn   = document.getElementById('v-disc-val');
  const capWrap = document.getElementById('v-cap-wrap');
  const capIn   = document.getElementById('v-cap-input');

  const reqSel  = document.getElementById('v-req-type');
  const reqBox  = document.getElementById('v-req-params');
  const reqOp   = document.getElementById('v-req-op');
  const reqVal  = document.getElementById('v-req-val');
  const reqLbl  = document.getElementById('v-req-val-label');

  function syncDiscount() {
    if (!kindSel || !valIn) return;
    const isPct = kindSel.value !== 'fixed';
    if (valLbl) valLbl.textContent = isPct ? 'Percentage off (%)' : 'Amount off (₱)';
    valIn.min = '1';
    valIn.max = isPct ? '90' : '100000';
    valIn.step = isPct ? '0.5' : '1';
    valIn.placeholder = isPct ? 'e.g. 20' : 'e.g. 250';
    if (capWrap) {
      capWrap.hidden = !isPct;
      capWrap.style.display = isPct ? '' : 'none';
    }
    if (!isPct && capIn) capIn.value = '';
  }

  function syncReq() {
    if (!reqSel || !reqBox || !reqOp || !reqVal) return;
    const none = reqSel.value === 'none';
    reqBox.hidden = none;
    reqBox.style.display = none ? 'none' : 'grid';
    reqOp.disabled = none;
    reqVal.disabled = none;
    reqVal.required = !none;
    if (none) {
      reqVal.value = '';
    } else if (reqSel.value === 'booking_count') {
      if (reqLbl) reqLbl.textContent = 'Bookings count';
      reqVal.step = '1';
      reqVal.placeholder = 'e.g. 2';
    } else {
      if (reqLbl) reqLbl.textContent = 'Total spent amount (₱)';
      reqVal.step = '0.01';
      reqVal.placeholder = 'e.g. 1000';
    }
  }

  if (kindSel) kindSel.addEventListener('change', syncDiscount);
  if (reqSel) reqSel.addEventListener('change', syncReq);
  document.addEventListener('click', function(e){
    if (e.target && e.target.closest('[data-form-open]')) {
      setTimeout(function(){ syncDiscount(); syncReq(); }, 25);
    }
  });
  syncDiscount();
  syncReq();
})();
</script>
<?php admin_end();
