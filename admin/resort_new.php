<?php
declare(strict_types=1);

// Add a resort, one small step at a time (super admin only).
require __DIR__ . '/../includes/resort_admin.php';

$staffMember = require_login($pdo, true);   // super admin only
$wizMode     = 'admin';
$self        = 'resort_new.php';

require __DIR__ . '/../includes/resort_wizard.php';
