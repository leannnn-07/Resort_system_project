<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
$resort = null;
site_start('Terms of Service', 'terms');
?>
<section class="page-head" style="margin-top:16px">
  <div>
    <h1>Terms of Service</h1>
    <p class="page-sub">Guidelines for guests and resort partners using <?= h($config['platform']) ?>.</p>
  </div>
</section>
<section class="panel" style="max-width:820px;margin:0 auto 44px;padding:28px;line-height:1.65">
  <h2>1. Platform Role</h2>
  <p><?= h($config['platform']) ?> connects travelers with independent resorts across the Philippines. Each resort sets its own room rates, cottage fees, house rules, check-in/check-out schedules, and cancellation terms.</p>

  <h2>2. Bookings &amp; Direct Payments</h2>
  <p>Online bookings are confirmed once the resort verifies your submitted GCash or Maya payment reference. Unpaid pending online bookings with no payment proof submitted may expire automatically after 24 hours so rooms remain available for other guests.</p>

  <h2>3. Guest Responsibilities</h2>
  <p>Guests agree to provide accurate contact details, respect resort occupancy limits and house rules, and present any applicable Senior Citizen or PWD ID in person at check-in when claiming statutory discounts.</p>

  <h2>4. Resort Partners</h2>
  <p>Resorts applying to list on <?= h($config['platform']) ?> must provide valid Philippine business registration or local government permits for review by our regional administrators.</p>
</section>
<?php site_end(); ?>
