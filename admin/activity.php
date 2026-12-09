<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/layout.php';

$staffMember = require_login($pdo, false, 'admin');
$isSuper     = staff_can($staffMember, 'super');
$isl         = $isSuper ? super_island_scope($staffMember) : null;
$self        = 'activity.php';

$q     = trim((string)($_GET['q'] ?? ''));
$scope = (string)($_GET['scope'] ?? '');

$where  = [];
$params = [];

if (!$isSuper) {
    $where[]  = 'a.resort_id = ?';
    $params[] = (int)$resort['resort_id'];
} else {
    if ($isl !== null) {
        $where[]  = 'r.island_group = ?';
        $params[] = $isl;
    }
    if ($scope === 'support') {
        $where[] = 'a.is_support_mode = 1';
    } elseif (ctype_digit($scope) && (int)$scope > 0) {
        $where[]  = 'a.resort_id = ?';
        $params[] = (int)$scope;
    }
}

if ($q !== '') {
    $like     = '%' . $q . '%';
    $where[]  = '(a.staff_name LIKE ? OR a.action LIKE ? OR a.summary LIKE ?)';
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
}

$sqlWhere = $where ? 'WHERE ' . implode(' AND ', $where) : '';
$st = $pdo->prepare(
    "SELECT a.*, r.name AS resort_name
       FROM activity_log a
       LEFT JOIN resort r ON r.resort_id = a.resort_id
      $sqlWhere
      ORDER BY a.log_id DESC
      LIMIT 300"
);
$st->execute($params);
$rows = $st->fetchAll();

// Summary metrics matching the current scope (resort-only for resort admin, island or platform-wide for super admin).
if (!$isSuper) {
    $statWhere  = 'WHERE a.resort_id = ?';
    $statParams = [(int)$resort['resort_id']];
} elseif ($isl !== null) {
    $statWhere  = 'WHERE r.island_group = ?';
    $statParams = [$isl];
} else {
    $statWhere  = '';
    $statParams = [];
}
$statStmt   = $pdo->prepare(
    "SELECT COUNT(*) AS total_cnt,
            SUM(CASE WHEN a.is_support_mode = 1 THEN 1 ELSE 0 END) AS support_cnt,
            SUM(CASE WHEN a.created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY) THEN 1 ELSE 0 END) AS recent_cnt,
            COUNT(DISTINCT a.staff_id) AS actor_cnt
       FROM activity_log a
       LEFT JOIN resort r ON r.resort_id = a.resort_id
      $statWhere"
);
$statStmt->execute($statParams);
$stats = $statStmt->fetch() ?: ['total_cnt' => 0, 'support_cnt' => 0, 'recent_cnt' => 0, 'actor_cnt' => 0];

function activity_action_badge(string $action): string
{
    $map = [
        'support_enter'        => ['Support entered',  'pending'],
        'support_exit'         => ['Support exited',   'confirmed'],
        'platform_settings'    => ['Platform settings','confirmed'],
        'super_profile_update' => ['Profile updated',  'confirmed'],
    ];
    if (isset($map[$action])) {
        [$lbl, $cls] = $map[$action];
        return '<span class="badge ' . $cls . '">' . h($lbl) . '</span>';
    }
    if (str_ends_with($action, '_delete') || str_ends_with($action, '_archive')) {
        $lbl = ucwords(str_replace('_', ' ', $action));
        return '<span class="badge no">' . h($lbl) . '</span>';
    }
    if (str_ends_with($action, '_save')) {
        $lbl = ucwords(str_replace('_', ' ', $action));
        return '<span class="badge open">' . h($lbl) . '</span>';
    }
    return '<span class="badge confirmed">' . h(ucwords(str_replace('_', ' ', $action))) . '</span>';
}

if (($_GET['export'] ?? '') === 'csv') {
    $csvRows = [];
    foreach ($rows as $r) {
        $csvRows[] = [
            $r['created_at'],
            $r['resort_name'] ?? 'Platform',
            $r['staff_name'],
            $r['staff_level'],
            $r['is_support_mode'] ? 'Yes' : 'No',
            $r['action'],
            $r['summary'],
        ];
    }
    send_csv('activity-log-' . date('Y-m-d') . '.csv', ['Timestamp', 'Resort', 'Actor', 'Role', 'Support Mode', 'Action', 'Summary'], $csvRows);
}

if ($isSuper) {
    $rlSt = $pdo->prepare('SELECT resort_id, name FROM resort WHERE archived_at IS NULL' . ($isl !== null ? ' AND island_group = ?' : '') . ' ORDER BY name');
    $rlSt->execute($isl !== null ? [$isl] : []);
    $resortList = $rlSt->fetchAll();
} else {
    $resortList = [];
}

admin_start('Activity log', 'activity');
$exportUrl = $self . '?' . http_build_query(array_filter(['q' => $q, 'scope' => $scope, 'export' => 'csv']));
admin_head(
    'Activity log',
    $isSuper
        ? 'Audit trail across platform settings, support mode sessions, and resort operations.'
        : 'Audit trail for ' . $resort['name'] . ', including any platform support actions.',
    '<a class="btn" href="' . h($exportUrl) . '">Export CSV</a>'
);
?>

<div class="metric-strip is-grid act-metrics" aria-label="Activity summary">
  <a class="metric" href="<?= h($self) ?>"><b><?= (int)$stats['total_cnt'] ?></b><span>Total events</span></a>
  <div class="metric"><b><?= (int)$stats['recent_cnt'] ?></b><span>Last 24 hours</span></div>
  <?php if ($isSuper): ?>
    <a class="metric" href="<?= h($self) ?>?scope=support"><b><?= (int)$stats['support_cnt'] ?></b><span>Support mode actions</span></a>
  <?php else: ?>
    <div class="metric"><b><?= (int)$stats['support_cnt'] ?></b><span>Support mode actions</span></div>
  <?php endif; ?>
  <div class="metric"><b><?= (int)$stats['actor_cnt'] ?></b><span>Active staff</span></div>
</div>

<form method="get" class="filters" role="search" data-live-table-filters>
  <input type="search" name="q" value="<?= h($q) ?>" placeholder="Filter by staff, action, or details…" aria-label="Search activity log" maxlength="80" autocomplete="off" data-dt-q>
  <?php if ($isSuper): ?>
    <select name="scope" aria-label="Filter scope" onchange="this.form.submit()">
      <option value="">All activity</option>
      <option value="support"<?= $scope === 'support' ? ' selected' : '' ?>>Support mode only</option>
      <?php foreach ($resortList as $rl): ?>
        <option value="<?= (int)$rl['resort_id'] ?>"<?= $scope === (string)$rl['resort_id'] ? ' selected' : '' ?>><?= h($rl['name']) ?></option>
      <?php endforeach; ?>
    </select>
  <?php endif; ?>
  <button class="btn primary" type="submit">Filter</button>
  <button class="btn" type="button" data-dt-reset hidden>Reset</button>
  <?php if ($q !== '' || $scope !== ''): ?><a class="btn" href="<?= h($self) ?>">Clear</a><?php endif; ?>
</form>

<section class="panel flush" data-dt-scope>
  <?php if (!$rows): ?>
    <p class="empty">No activity recorded yet. Changes to settings, bookings, payments, and support mode sessions will appear here.</p>
  <?php else: ?>
  <div class="table-scroll">
    <table>
      <thead>
        <tr>
          <th>Date &amp; time</th>
          <?php if ($isSuper): ?><th>Resort</th><?php endif; ?>
          <th>Actor</th>
          <th>Action</th>
          <th>Details</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($rows as $r):
          $ts = strtotime((string)$r['created_at']);
      ?>
        <tr>
          <td class="nowrap">
            <strong><?= h(date('M j, Y', $ts)) ?></strong>
            <small class="muted-line"><?= h(date('g:i A', $ts)) ?></small>
          </td>
          <?php if ($isSuper): ?>
            <td><?= $r['resort_name'] ? h($r['resort_name']) : '<span class="muted">Platform</span>' ?></td>
          <?php endif; ?>
          <td class="col-primary">
            <strong><?= h($r['staff_name']) ?></strong>
            <small class="muted-line"><?= h(ucfirst((string)$r['staff_level'])) ?><?php if (!empty($r['is_support_mode'])): ?> · <span class="badge pending">Support mode</span><?php endif; ?></small>
          </td>
          <td class="nowrap"><?= activity_action_badge((string)$r['action']) ?></td>
          <td><?= h($r['summary']) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</section>
<?php admin_end(); ?>
