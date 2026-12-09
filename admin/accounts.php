<?php
require __DIR__ . '/../includes/crud.php';

$staffMember = require_login($pdo, true);
$mainSuper   = is_main_super($staffMember);
$isl         = super_island_scope($staffMember);

// Main Super admin ('All') can create/manage national & regional Super admins as well as resort accounts.
// Regional Super admins ('Luzon' / 'Visayas' / 'Mindanao') only manage resort staff & admins in their own island group.
$resortSql = $isl !== null
    ? 'SELECT resort_id, name FROM resort WHERE archived_at IS NULL AND island_group = ' . $pdo->quote($isl) . ' ORDER BY name'
    : 'SELECT resort_id, name FROM resort WHERE archived_at IS NULL ORDER BY name';

$fields = [
    ['name' => 'last_name',     'label' => 'Last name',              'type' => 'text',     'required' => true, 'placeholder' => 'e.g. Flores'],
    ['name' => 'first_name',    'label' => 'First name',             'type' => 'text',     'required' => true, 'placeholder' => 'e.g. Dan'],
    ['name' => 'middle_name',   'label' => 'Middle name (optional)', 'type' => 'text',     'placeholder' => 'e.g. Reyes'],
    ['name' => 'email',         'label' => 'Email (for logging in)', 'type' => 'email',    'required' => true, 'placeholder' => 'e.g. desk@yourresort.com'],
    $mainSuper
        ? ['name' => 'resort_id', 'label' => 'Scope / Resort', 'type' => 'select', 'none_label' => 'All resorts (Super admin)', 'options_sql' => $resortSql]
        : ['name' => 'resort_id', 'label' => 'Resort (' . $isl . ')', 'type' => 'select', 'required' => true, 'options_sql' => $resortSql],
];
if ($mainSuper) {
    $fields[] = ['name' => 'island_scope', 'label' => 'Super admin region', 'type' => 'select', 'required' => true,
                 'options' => ['All' => 'All resorts (Main Super admin)', 'Luzon' => 'Luzon only', 'Visayas' => 'Visayas only', 'Mindanao' => 'Mindanao only']];
}
$fields[] = ['name' => 'access',        'label' => 'Resort role', 'type' => 'select', 'required' => true, 'options' => ['Admin' => 'Resort admin', 'Staff' => 'Staff']];
$fields[] = ['name' => 'role',          'label' => 'Job title',   'type' => 'text',   'required' => true, 'placeholder' => 'e.g. Front desk'];
$fields[] = ['name' => 'password_hash', 'label' => 'Password',    'type' => 'password'];

$listWhere = $isl !== null
    ? 's.resort_id IS NOT NULL AND r.island_group = ' . $pdo->quote($isl) . ' AND {archived}'
    : '{archived}';

crud_page($pdo, [
    'title' => 'Staff & admins', 'singular' => 'Account', 'active' => 'admins', 'platform_only' => true, 'protect_self' => true, 'archive' => true, 'archive_col' => 's.archived_at', 'login_toggle' => true,
    'table' => 'staff', 'pk' => 'staff_id', 'order' => 'full_name',
    'fields' => $fields,
    'before_save' => function (array $data) use ($pdo, $mainSuper, $isl): array {
        if (empty($data['resort_id'])) {
            if (!$mainSuper) {
                throw new RuntimeException('Only the main super admin can create or edit super admin accounts.');
            }
            $data['access'] = 'Admin';
            if (!in_array($data['island_scope'] ?? 'All', ['All', 'Luzon', 'Visayas', 'Mindanao'], true)) {
                $data['island_scope'] = 'All';
            }
        } else {
            if ($isl !== null) {
                $chk = $pdo->prepare('SELECT island_group FROM resort WHERE resort_id = ?');
                $chk->execute([(int)$data['resort_id']]);
                if ($chk->fetchColumn() !== $isl) {
                    throw new RuntimeException("You can only assign accounts to resorts in $isl.");
                }
            }
            $data['island_scope'] = 'All';
        }
        return $data;
    },
    'after_panel' => fn(): string => !$mainSuper ? '' : <<<'HTML'
<script>
(function () {
  var modal = document.getElementById('crud-modal');
  if (!modal) return;
  var resortSel = modal.querySelector('select[name="resort_id"]');
  var accessSel = modal.querySelector('select[name="access"]');
  var islSel    = modal.querySelector('select[name="island_scope"]');
  var roleInput = modal.querySelector('input[name="role"]');
  if (!resortSel || !accessSel) return;
  var accessLabel = accessSel.closest('label');
  var islLabel    = islSel ? islSel.closest('label') : null;
  var superNote   = document.createElement('label');
  superNote.setAttribute('data-super-access-note', '1');
  superNote.innerHTML = '<span>Access level</span><input type="text" value="Super admin (scoped below)" readonly tabindex="-1" style="background:#f8fafc;color:#475569;cursor:default">';
  accessLabel.parentNode.insertBefore(superNote, accessLabel.nextSibling);

  function syncScope() {
    var isSuperScope = resortSel.value === '';
    accessLabel.hidden = isSuperScope;
    superNote.hidden = !isSuperScope;
    if (islLabel) islLabel.hidden = !isSuperScope;
    if (isSuperScope) {
      accessSel.value = 'Admin';
    }
    if (roleInput) {
      roleInput.placeholder = isSuperScope ? 'e.g. Luzon Regional Admin' : 'e.g. Front desk';
    }
  }
  resortSel.addEventListener('change', syncScope);
  modal.addEventListener('crud:fill', syncScope);
  syncScope();
})();
</script>
HTML,
    'list_sql' => "SELECT s.staff_id, s.full_name, s.first_name, s.middle_name, s.last_name, s.role, s.email,
                          CASE WHEN s.resort_id IS NULL THEN CONCAT('Platform · ', COALESCE(s.island_scope, 'All')) ELSE r.name END AS resort_name,
                          CASE WHEN s.resort_id IS NULL THEN (CASE WHEN s.island_scope = 'All' THEN 'Main Super admin' ELSE CONCAT(s.island_scope, ' Super admin') END)
                               WHEN s.access = 'Admin' THEN 'Resort admin' ELSE 'Staff' END AS level,
                          s.login_enabled, (s.password_hash IS NOT NULL) AS has_password, s.archived_at, s.island_scope
                     FROM staff s LEFT JOIN resort r ON r.resort_id = s.resort_id
                    WHERE $listWhere
                    ORDER BY (s.resort_id IS NOT NULL), r.name, s.access, s.full_name",
    'search_keys' => ['role'],
    'columns' => [
        ['label' => 'Name',   'key' => 'full_name'],
        ['label' => 'Email',  'key' => 'email'],
        ['label' => 'Resort / Scope', 'key' => 'resort_name'],
        ['label' => 'Level',  'key' => 'level', 'format' => 'badge'],
        ['label' => 'Login',  'key' => 'login_enabled', 'format' => 'switch'],
    ],
]);
