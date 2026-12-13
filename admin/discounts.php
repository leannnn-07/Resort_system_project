<?php
require_once __DIR__ . '/../includes/layout.php';
require_login($pdo, false, 'admin');
redirect('resort_vouchers.php');
