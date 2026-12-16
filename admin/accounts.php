<?php
require __DIR__ . '/../includes/crud.php';

// Super admin only: every staff sign-in on the platform (guest accounts are on users.php). Leave "Scope / Resort" on "All resorts (Super admin)" to make another super admin.
crud_page($pdo, [
    'title' => 'Staff & admins', 'singular' => 'Account', 'active' => 'admins', 'platform_only' => true, 'protect_self' => true, 'archive' => true, 'allow_permanent_delete' => true, 'archive_col' => 's.archived_at', 'login_toggle' => true,
    'table' => 'staff', 'pk' => 'staff_id', 'order' => 'full_name',
    'fields' => [
        ['name' => 'last_name',     'label' => 'Last name',              'type' => 'text',     'required' => true, 'placeholder' => 'e.g. Flores'],
        ['name' => 'first_name',    'label' => 'First name',             'type' => 'text',     'required' => true, 'placeholder' => 'e.g. Dan'],
        ['name' => 'middle_name',   'label' => 'Middle name (optional)', 'type' => 'text',     'placeholder' => 'e.g. Reyes'],
        ['name' => 'email',         'label' => 'Email (for logging in)', 'type' => 'email',    'required' => true, 'placeholder' => 'e.g. desk@yourresort.com'],
        ['name' => 'resort_id',     'label' => 'Scope / Resort',         'type' => 'select',   'none_label' => 'All resorts (Super admin)',
         'options_sql' => 'SELECT resort_id, name FROM resort WHERE archived_at IS NULL ORDER BY name'],
        ['name' => 'access',        'label' => 'Resort role',            'type' => 'select',   'required' => true,
         'options' => ['Admin' => 'Resort admin', 'Staff' => 'Staff']],
        ['name' => 'role',          'label' => 'Job title',              'type' => 'text',     'required' => true, 'placeholder' => 'e.g. Front desk'],
        ['name' => 'password_hash', 'label' => 'Password',               'type' => 'password'],
    ],
    'before_save' => function (array $data): array {
        if (empty($data['resort_id'])) {
            $data['access'] = 'Admin';
        }
        $data['island_scope'] = 'All';
        return $data;
    },
    'after_panel' => fn(): string => <<<'HTML'
<script>
(function () {
  var modal = document.getElementById('crud-modal');
  if (!modal) return;
  var resortSel = modal.querySelector('select[name="resort_id"]');
  var accessSel = modal.querySelector('select[name="access"]');
  var roleInput = modal.querySelector('input[name="role"]');
  if (!resortSel || !accessSel) return;
  var accessLabel = accessSel.closest('label');
  var superNote = document.createElement('label');
  superNote.setAttribute('data-super-access-note', '1');
  superNote.innerHTML = '<span>Access level</span><input type="text" value="Full platform access (Super admin)" readonly tabindex="-1" style="background:#f8fafc;color:#475569;cursor:default">';
  accessLabel.parentNode.insertBefore(superNote, accessLabel.nextSibling);

  function syncScope() {
    var isSuperScope = resortSel.value === '';
    accessLabel.hidden = isSuperScope;
    superNote.hidden = !isSuperScope;
    if (isSuperScope) {
      accessSel.value = 'Admin';
    }
    if (roleInput) {
      roleInput.placeholder = isSuperScope ? 'e.g. Platform Administrator' : 'e.g. Front desk';
    }
  }
  resortSel.addEventListener('change', syncScope);
  modal.addEventListener('crud:fill', syncScope);
  syncScope();
})();
</script>
HTML,
    'list_sql' => "SELECT s.staff_id, s.full_name, s.first_name, s.middle_name, s.last_name, s.role, s.email, COALESCE(r.name, 'All resorts') AS resort_name,
                          CASE WHEN s.resort_id IS NULL THEN 'Super admin' WHEN s.access = 'Admin' THEN 'Resort admin' ELSE 'Staff' END AS level,
                          s.login_enabled, (s.password_hash IS NOT NULL) AS has_password, s.archived_at
                     FROM staff s LEFT JOIN resort r ON r.resort_id = s.resort_id
                    WHERE {archived}
                    ORDER BY (s.resort_id IS NOT NULL), r.name, s.access, s.full_name",
    'search_keys' => ['role'],
    'columns' => [
        ['label' => 'Name',   'key' => 'full_name'],
        ['label' => 'Email',  'key' => 'email'],
        ['label' => 'Resort', 'key' => 'resort_name'],
        ['label' => 'Level',  'key' => 'level', 'format' => 'badge'],
        ['label' => 'Login',  'key' => 'login_enabled', 'format' => 'switch'],
    ],
]);
