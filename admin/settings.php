<?php
// Settings: how long submissions and CVs are kept. includes/clean-up.php uses them every day.
require __DIR__ . '/../includes/admin.php';
tb_admin_require_login();
$pdo = tb_admin_db();

$settings = tb_clean_up_settings($pdo);
$error = '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    tb_csrf_check();
    $range = ['options' => ['min_range' => 1, 'max_range' => TB_KEEP_MAX_MONTHS]];
    $messageMonths = filter_var($_POST['message_months'] ?? '', FILTER_VALIDATE_INT, $range);
    $cvMonths = filter_var($_POST['cv_months'] ?? '', FILTER_VALIDATE_INT, $range);
    if ($messageMonths === false || $cvMonths === false) {
        $error = 'Please enter whole numbers from 1 to ' . TB_KEEP_MAX_MONTHS . '. Nothing was saved.';
    } elseif ($cvMonths > $messageMonths) {
        $error = 'A CV is deleted together with its application, so it can’t be kept longer than messages. Nothing was saved.';
    } else {
        tb_settings_save($pdo, [
            'clean_up_on'             => isset($_POST['on']) ? '1' : '0',
            'clean_up_message_months' => (string) $messageMonths,
            'clean_up_cv_months'      => (string) $cvMonths,
        ]);
        $_SESSION['tb_flash'] = 'The settings were saved.';
        header('Location: settings.php', true, 303);
        exit;
    }
}

$flash = $_SESSION['tb_flash'] ?? '';
unset($_SESSION['tb_flash']);

[$dueCvs, $dueMessages] = tb_db_clean_up_due($pdo, $settings['cv_months'], $settings['message_months']);
$last = $settings['last_run'];
$late = $settings['on'] && (!$last || $last['at'] < time() - 26 * 3600);

// The privacy policy names the periods, so it has to say the same.
$policy = (string) @file_get_contents(__DIR__ . '/../privacy-policy.html');
$policyFits = $settings['on']
    && preg_match('/after (\d+) months?, and uploaded CVs after (\d+) months?/', $policy, $m)
    && (int) $m[1] === $settings['message_months'] && (int) $m[2] === $settings['cv_months'];

tb_admin_header('Settings');
?>
<div class="page-head">
  <div>
    <h1 class="page-title">Settings</h1>
    <p class="muted">How long messages and CVs are kept.</p>
  </div>
</div>

<?php if ($flash): ?><p class="notice notice-success" role="status"><?= tb_h($flash) ?></p><?php endif; ?>
<?php if ($error): ?><p class="notice notice-error" role="alert"><?= tb_h($error) ?></p><?php endif; ?>
<?php if (!$policyFits): ?>
<p class="notice notice-warn">The <a class="link" href="../privacy-policy#retention-security" target="_blank" rel="noopener">privacy policy</a> doesn’t match these settings. Ask your developer to update its text, or change the settings back.</p>
<?php endif; ?>
<?php if ($late): ?>
<p class="notice notice-warn">The daily job <?= $last ? 'hasn’t run since ' . tb_h(date('j M Y, H:i', $last['at'])) : 'hasn’t run yet' ?>, so nothing is being deleted. Check the cron job in cPanel.</p>
<?php endif; ?>

<div class="detail-grid">
  <form class="panel settings-form" method="post" action="settings.php" data-confirm="Save these settings? The daily job permanently deletes everything older than the periods you chose.">
    <h2 class="panel-title">Delete old submissions</h2>
    <?= tb_csrf_field() ?>
    <label class="check"><input type="checkbox" name="on" value="1"<?= $settings['on'] ? ' checked' : '' ?>> Delete old submissions every day</label>
    <label class="field-label">Keep messages and applications for (months)<input class="field field-number" type="number" name="message_months" min="1" max="<?= TB_KEEP_MAX_MONTHS ?>" required value="<?= $settings['message_months'] ?>"></label>
    <label class="field-label">Keep CVs for (months)<input class="field field-number" type="number" name="cv_months" min="1" max="<?= TB_KEEP_MAX_MONTHS ?>" required value="<?= $settings['cv_months'] ?>"></label>
    <p class="sub">Deleted submissions can’t be restored here. Copies in your email inbox are not deleted.</p>
    <div><button class="btn btn-primary" type="submit">Save</button></div>
  </form>
  <aside class="side">
    <div class="panel">
      <h2 class="panel-title">Daily job</h2>
      <dl class="details details-compact">
        <dt>Last run</dt><dd><?= $last ? tb_h(date('j M Y, H:i', $last['at'])) : 'Not yet' ?></dd>
<?php if ($last): ?>
        <dt>It deleted</dt><dd>Submissions: <?= $last['messages'] ?>, CVs: <?= $last['cvs'] ?></dd>
<?php endif; ?>
        <dt>Next run</dt><dd><?= $settings['on'] ? "Submissions to delete: $dueMessages, CVs: $dueCvs" : 'Turned off' ?></dd>
      </dl>
    </div>
  </aside>
</div>
<?php tb_admin_footer();
