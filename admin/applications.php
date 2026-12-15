<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/resort_admin.php';
require_once __DIR__ . '/../includes/mailer.php';

$staffMember = require_login($pdo, true);   // Super admin only (scoped by island_scope)
$isl         = super_island_scope($staffMember);
$self        = 'applications.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $appId  = (int)($_POST['app_id'] ?? 0);
    $note   = trim((string)($_POST['review_note'] ?? ''));

    try {
        if ($appId <= 0) {
            throw new RuntimeException('Invalid application.');
        }
        $st = $pdo->prepare('SELECT * FROM resort_application WHERE app_id = ?');
        $st->execute([$appId]);
        $app = $st->fetch();
        if (!$app) {
            throw new RuntimeException('Application not found.');
        }
        if ($isl !== null && $app['island_group'] !== $isl) {
            throw new RuntimeException("You can only review applications in $isl.");
        }
        if ($app['status'] !== 'Pending') {
            throw new RuntimeException('This application has already been reviewed.');
        }

        if ($action === 'approve') {
            $dupStaff = $pdo->prepare('SELECT COUNT(*) FROM staff WHERE LOWER(email) = LOWER(?) AND archived_at IS NULL');
            $dupStaff->execute([$app['contact_email']]);
            if ((int)$dupStaff->fetchColumn() > 0) {
                throw new RuntimeException('A staff account already exists with ' . $app['contact_email'] . '.');
            }

            $pdo->beginTransaction();
            $newRid = (int)($app['created_resort_id'] ?? 0);
            if ($newRid > 0) {
                $pdo->prepare('UPDATE resort SET is_active = 1, contact_email = ?, contact_phone = ? WHERE resort_id = ?')
                    ->execute([$app['contact_email'], $app['contact_phone'], $newRid]);
            } else {
                $slug = unique_slug($pdo, (string)$app['resort_name']);
                $insR = $pdo->prepare(
                    "INSERT INTO resort (slug, name, description, location, province, region, island_group, contact_email, contact_phone, is_active, sort_order)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, (SELECT COALESCE(MAX(r.sort_order), 0) + 1 FROM resort r))"
                );
                $insR->execute([
                    $slug,
                    $app['resort_name'],
                    $app['description'],
                    $app['location'],
                    $app['province'],
                    $app['region'],
                    $app['island_group'],
                    $app['contact_email'],
                    $app['contact_phone'],
                ]);
                $newRid = (int)$pdo->lastInsertId();
            }

            $cFirst = trim((string)($app['contact_first_name'] ?? ''));
            $cMid   = trim((string)($app['contact_middle_name'] ?? ''));
            $cLast  = trim((string)($app['contact_last_name'] ?? ''));
            if ($cFirst === '' && $cLast === '') {
                $parts = preg_split('/\s+/', trim((string)$app['contact_name'])) ?: [];
                $cFirst = $parts[0] ?? 'Resort';
                $cLast  = count($parts) > 1 ? array_pop($parts) : 'Admin';
            }
            $insS = $pdo->prepare(
                "INSERT INTO staff (resort_id, full_name, first_name, middle_name, last_name, role, access, island_scope, email, password_hash, login_enabled)
                 VALUES (?, ?, ?, ?, ?, 'Resort Admin', 'Admin', 'All', ?, ?, 1)"
            );
            $insS->execute([
                $newRid,
                $app['contact_name'],
                $cFirst,
                $cMid !== '' ? $cMid : null,
                $cLast,
                $app['contact_email'],
                $app['password_hash'],
            ]);

            $pdo->prepare(
                "UPDATE resort_application
                    SET status = 'Approved', review_note = ?, reviewed_by_staff_id = ?, reviewed_at = NOW(), created_resort_id = ?
                  WHERE app_id = ?"
            )->execute([$note !== '' ? $note : null, (int)$staffMember['staff_id'], $newRid, $appId]);

            $pdo->commit();
            sync_account_links($pdo);
            audit_log($pdo, $staffMember, 'application_approve', "Approved resort application #$appId ({$app['resort_name']})", 'resort', $newRid, $newRid);
            try {
                send_resort_application_email(
                    (string)$app['contact_email'],
                    (string)$app['contact_name'],
                    (string)$app['resort_name'],
                    true,
                    $note,
                    site_base_url() . '/login.php'
                );
            } catch (Throwable $e) {
            }
            flash("Approved \"{$app['resort_name']}\" and activated Resort Admin account ({$app['contact_email']}).");
        } elseif ($action === 'reject') {
            $pdo->prepare(
                "UPDATE resort_application
                    SET status = 'Rejected', review_note = ?, reviewed_by_staff_id = ?, reviewed_at = NOW()
                  WHERE app_id = ?"
            )->execute([$note !== '' ? $note : null, (int)$staffMember['staff_id'], $appId]);
            audit_log($pdo, $staffMember, 'application_reject', "Rejected resort application #$appId ({$app['resort_name']})", 'resort_application', $appId);
            try {
                send_resort_application_email(
                    (string)$app['contact_email'],
                    (string)$app['contact_name'],
                    (string)$app['resort_name'],
                    false,
                    $note
                );
            } catch (Throwable $e) {
            }
            flash("Application for \"{$app['resort_name']}\" marked as Rejected.");
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        flash($e->getMessage(), 'error');
    }
    redirect($self);
}

$status = (string)($_GET['status'] ?? '');
if (!in_array($status, ['Pending', 'Approved', 'Rejected'], true)) {
    $status = '';
}
$q = trim((string)($_GET['q'] ?? ''));

$where  = ["a.status <> 'Draft'"];
$params = [];
if ($isl !== null) {
    $where[]  = 'a.island_group = ?';
    $params[] = $isl;
}
if ($status !== '') {
    $where[]  = 'a.status = ?';
    $params[] = $status;
}
if ($q !== '') {
    $like     = '%' . $q . '%';
    $where[]  = '(a.resort_name LIKE ? OR a.province LIKE ? OR a.contact_name LIKE ? OR a.contact_email LIKE ?)';
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
}

$sqlWhere = $where ? 'WHERE ' . implode(' AND ', $where) : '';
$st = $pdo->prepare(
    "SELECT a.*, s.full_name AS reviewer_name
       FROM resort_application a
       LEFT JOIN staff s ON s.staff_id = a.reviewed_by_staff_id
      $sqlWhere
      ORDER BY (a.status = 'Pending') DESC, a.app_id DESC
      LIMIT 200"
);
$st->execute($params);
$rows = $st->fetchAll();

$statSql = "SELECT status, COUNT(*) AS cnt FROM resort_application WHERE status <> 'Draft'" . ($isl !== null ? ' AND island_group = ?' : '') . ' GROUP BY status';
$statSt  = $pdo->prepare($statSql);
$statSt->execute($isl !== null ? [$isl] : []);
$counts  = ['Pending' => 0, 'Approved' => 0, 'Rejected' => 0];
foreach ($statSt->fetchAll() as $sc) {
    $counts[(string)$sc['status']] = (int)$sc['cnt'];
}

admin_start('Resort applications', 'applications');
admin_head(
    'Resort applications',
    'Review and approve new Zamboanga City resort onboarding requests.'
);
?>

<div class="metric-strip is-grid app-metrics" aria-label="Application counts">
  <a class="metric" href="<?= h($self) ?>?status=Pending"><b><?= $counts['Pending'] ?></b><span>Pending review</span></a>
  <a class="metric" href="<?= h($self) ?>?status=Approved"><b><?= $counts['Approved'] ?></b><span>Approved</span></a>
  <a class="metric" href="<?= h($self) ?>?status=Rejected"><b><?= $counts['Rejected'] ?></b><span>Rejected</span></a>
</div>

<form method="get" class="filters" role="search" data-live-table-filters>
  <input type="search" name="q" value="<?= h($q) ?>" placeholder="Search resort, province, or applicant…" aria-label="Search applications" maxlength="80" data-dt-q>
  <select name="status" aria-label="Status" onchange="this.form.submit()">
    <option value="">All statuses</option>
    <?php foreach (['Pending', 'Approved', 'Rejected'] as $s): ?>
      <option value="<?= h($s) ?>"<?= $s === $status ? ' selected' : '' ?>><?= h($s) ?></option>
    <?php endforeach; ?>
  </select>
  <button class="btn primary" type="submit">Filter</button>
  <?php if ($q !== '' || $status !== ''): ?><a class="btn" href="<?= h($self) ?>">Clear</a><?php endif; ?>
</form>

<section class="panel flush" data-dt-scope>
  <?php if (!$rows): ?>
    <p class="empty">No resort applications found.</p>
  <?php else: ?>
  <div class="table-scroll">
    <table>
      <thead>
        <tr>
          <th>Resort &amp; location</th>
          <th>Island</th>
          <th>Applicant</th>
          <th>Business permit</th>
          <th>Submitted</th>
          <th>Status</th>
          <th class="right">Actions</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($rows as $r):
          $aid = (int)$r['app_id'];
          $badgeCls = $r['status'] === 'Approved' ? 'open' : ($r['status'] === 'Rejected' ? 'no' : 'pending');
      ?>
        <tr>
          <td class="col-primary">
            <strong><?= h($r['resort_name']) ?></strong>
            <small class="muted-line"><?= h($r['province']) ?> · <?= h($r['location']) ?></small>
            <?php if (!empty($r['description'])): ?>
              <small class="muted-line"><?= h(mb_strimwidth((string)$r['description'], 0, 110, '…')) ?></small>
            <?php endif; ?>
          </td>
          <td><span class="badge confirmed"><?= h($r['island_group']) ?></span></td>
          <td>
            <strong><?= h($r['contact_name']) ?></strong>
            <small class="muted-line"><?= h($r['contact_email']) ?> · <?= h($r['contact_phone']) ?></small>
          </td>
          <td>
            <?php if (!empty($r['permit_type']) || !empty($r['permit_number'])): ?>
              <strong><?= h((string)($r['permit_type'] ?? 'Permit')) ?></strong>
              <small class="muted-line"><?= h((string)($r['permit_number'] ?? '')) ?></small>
              <div style="display:flex;flex-wrap:wrap;gap:6px;margin-top:6px">
                <?php if (!empty($r['permit_file'])): ?>
                  <a class="btn sm" href="permit_view.php?id=<?= $aid ?>&doc=permit" target="_blank" rel="noopener">View permit</a>
                <?php endif; ?>
                <?php if (!empty($r['valid_id_file'])): ?>
                  <a class="btn sm" href="permit_view.php?id=<?= $aid ?>&doc=id" target="_blank" rel="noopener">View ID<?= !empty($r['valid_id_type']) ? ' (' . h((string)$r['valid_id_type']) . ')' : '' ?></a>
                <?php endif; ?>
              </div>
            <?php else: ?>
              <span class="muted">Not uploaded</span>
            <?php endif; ?>
          </td>
          <td class="nowrap"><small><?= h(date('M j, Y', strtotime((string)$r['created_at']))) ?></small></td>
          <td>
            <span class="badge <?= $badgeCls ?>"><?= h($r['status']) ?></span>
            <?php if (!empty($r['reviewer_name'])): ?>
              <small class="muted-line">by <?= h($r['reviewer_name']) ?></small>
            <?php endif; ?>
          </td>
          <td class="row-actions">
            <?php if ($r['status'] === 'Pending'): ?>
              <div class="act-group">
                <?php if (!empty($r['created_resort_id'])): ?>
                  <button type="button" class="btn sm" data-form-open="resort-details-modal-<?= (int)$r['created_resort_id'] ?>">Details</button>
                <?php endif; ?>
                <form method="post" style="display:inline">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="approve">
                  <input type="hidden" name="app_id" value="<?= $aid ?>">
                  <button class="btn sm primary" type="submit">Approve</button>
                </form>
                <form method="post" style="display:inline" data-confirm="Reject application for <?= h($r['resort_name']) ?>?" data-confirm-title="Reject application" data-confirm-ok="Reject">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="reject">
                  <input type="hidden" name="app_id" value="<?= $aid ?>">
                  <button class="btn sm" type="submit">Reject</button>
                </form>
              </div>
            <?php elseif (!empty($r['created_resort_id'])): ?>
              <button type="button" class="btn sm" data-form-open="resort-details-modal-<?= (int)$r['created_resort_id'] ?>">Details</button>
            <?php else: ?>
              <span class="muted">–</span>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</section>
<?php
admin_resort_details_modals($pdo, array_filter(array_column($rows, 'created_resort_id')));
admin_end(); ?>
