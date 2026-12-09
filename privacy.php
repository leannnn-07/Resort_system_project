<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
$resort = null;
site_start('Privacy Policy', 'privacy');
?>
<section class="page-head" style="margin-top:16px">
  <div>
    <h1>Privacy Policy</h1>
    <p class="page-sub">How <?= h($config['platform']) ?> handles guest and resort partner information.</p>
  </div>
</section>
<section class="panel" style="max-width:820px;margin:0 auto 44px;padding:28px;line-height:1.65">
  <h2>1. Information We Collect</h2>
  <p>When you create an account or book a stay, we collect your name, email address, phone number, and structured address strictly to process reservations, coordinate check-in, and deliver customer service.</p>

  <h2>2. No Storage of Personal ID Numbers or ID Photos</h2>
  <p>In line with data minimization principles, <?= h($config['platform']) ?> never collects, stores, or uploads personal valid ID photos or government ID numbers for guests. Any Senior Citizen or PWD ID verification happens strictly in person over the counter at check-in.</p>

  <h2>3. Payment Screenshots</h2>
  <p>GCash and Maya payment proof images are stored privately and are visible only to authorized staff at the resort you booked for payment verification.</p>

  <h2>4. Business Permits</h2>
  <p>Business permits and registration certificates submitted by resort applicants are stored privately and reviewed exclusively by authorized platform administrators.</p>
</section>
<?php site_end(); ?>
