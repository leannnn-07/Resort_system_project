<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/accounts.php';

$resort = null; // Platform-level public page

$submittedId = (int)($_GET['submitted'] ?? 0);
if ($submittedId > 0) {
    $st = $pdo->prepare("SELECT app_id, resort_name, contact_name, contact_email, status FROM resort_application WHERE app_id = ? AND status = 'Pending'");
    $st->execute([$submittedId]);
    $submittedApp = $st->fetch();
    if ($submittedApp) {
        site_start('Application submitted · List your resort', 'apply', 'apply-page');
        ?>
<section class="page-head apply-head">
  <div>
    <h1>List your resort</h1>
    <p class="page-sub">Apply to list your Zamboanga City resort on <?= h($config['platform']) ?>.</p>
  </div>
</section>

<section class="panel apply-panel apply-success">
  <span class="badge pending">Application #<?= (int)$submittedApp['app_id'] ?> submitted</span>
  <h2>We received your resort application</h2>
  <p class="muted">
    Thank you, <strong><?= h($submittedApp['contact_name']) ?></strong>. Your full resort setup and verification documents for
    <strong><?= h($submittedApp['resort_name']) ?></strong> have been submitted to our Zamboanga City admin team for review.
  </p>
  <p class="muted">
    Once approved, your resort listing goes live immediately and your Resort Admin account
    (<strong><?= h($submittedApp['contact_email']) ?></strong>) will be activated so you can sign in and manage bookings.
  </p>
  <div class="apply-actions">
    <a class="btn primary" href="resorts.php">Browse resorts</a>
    <a class="btn" href="index.php">Back to home</a>
  </div>
</section>
<?php
        site_end();
        exit;
    }
}

$wizMode = 'apply';
$self    = 'apply_resort.php';
require __DIR__ . '/includes/resort_wizard.php';
