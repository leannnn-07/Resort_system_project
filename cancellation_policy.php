<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
$resort = null;
site_start('Cancellation & Refund Policy', 'cancellation');
?>
<section class="page-head" style="margin-top:16px">
  <div>
    <h1>Cancellation &amp; Refund Policy</h1>
    <p class="page-sub">How cancellations, unpaid holds, and refunds work across <?= h($config['platform']) ?>.</p>
  </div>
</section>
<section class="panel" style="max-width:820px;margin:0 auto 44px;padding:28px;line-height:1.65">
  <h2>1. Resort-Specific Cancellation Windows</h2>
  <p>Each resort sets its own free-cancellation window (displayed clearly before you confirm your booking). Cancelling within the resort's free-cancellation period qualifies for a refund of verified payments according to the resort's policy.</p>

  <h2>2. Unpaid Pending Reservations</h2>
  <p>Online reservations that remain pending without any submitted payment proof for 24 hours may be automatically cancelled so rooms and cottages are released back to availability.</p>

  <h2>3. Resort Closures &amp; Force Majeure</h2>
  <p>If a resort schedules a closure covering your stay dates, online bookings are paused for those dates and affected guests may coordinate directly with the resort via customer service chat or their contact details.</p>

  <h2>4. How Refunds Are Processed</h2>
  <p>Because payments are sent directly to each resort's GCash or Maya account, approved refunds are issued directly by the resort and recorded on your booking receipt.</p>
</section>
<?php site_end(); ?>
