<?php
/**
 * WBCE Watchdog – admin/tab_status.php
 *
 * Tab "Status": overall state, key figures, last run, manual run/test.
 * Included by tool.php, which provides all $wd* view variables.
 *
 * @module    wbce_watchdog
 * @version   0.9.0
 * @author    Jürgen Auerbach
 * @license   GNU General Public License
 * @platform  WBCE 1.5+
 */
defined('WB_PATH') or die("This file can't be accessed directly!");

$wdState = !$wdEnabled ? 'off' : ($wdIssues ? 'warn' : 'ok');
$wdStateBox = array('off' => 'alertbox_info', 'warn' => 'alertbox_warning', 'ok' => 'alertbox_success');
$wdStateIcon = array('off' => 'fa-pause-circle', 'warn' => 'fa-exclamation-triangle', 'ok' => 'fa-check-circle');
$wdStateText = array('off' => 'ST_INACTIVE', 'warn' => 'ST_ISSUES', 'ok' => 'ST_ACTIVE');
$wdLatest = wd_get('st_latest_release');
$wdUpdatePending = $wdLatest !== '' && version_compare($wdLatest, wd_installed_version(), '>');
?>
<div class="<?php echo $wdStateBox[$wdState]; ?>">
    <span class="signal-icon"><i class="fa <?php echo $wdStateIcon[$wdState]; ?>" aria-hidden="true"></i></span>
    <strong><?php echo wd_h(wd_l($wdStateText[$wdState])); ?></strong>
    <?php foreach ($wdIssues as $i): ?><div><?php echo wd_h($i); ?></div><?php endforeach; ?>
</div>

<dl class="wd-stat-grid">
    <div class="wd-stat">
        <dt><?php echo wd_h(wd_l('ST_LAST_CHECK')); ?></dt>
        <dd><?php echo wd_ago($wdLastCheck); ?></dd>
    </div>
    <div class="wd-stat">
        <dt><?php echo wd_h(wd_l('ST_NEXT_CHECK')); ?></dt>
        <dd><?php echo !$wdEnabled ? '–' : ($wdNextCheck <= $wdNow ? wd_h(wd_l('ST_DUE')) : wd_h(sprintf(wd_l('ST_IN'), wd_span($wdNextCheck - $wdNow)))); ?></dd>
    </div>
    <div class="wd-stat">
        <dt><?php echo wd_h(wd_l('ST_LAST_NOTIFY')); ?></dt>
        <dd><?php echo wd_ago(wd_get('st_last_notify')); ?></dd>
    </div>
    <div class="wd-stat<?php echo $wdPending > 0 ? ' is-warn' : ''; ?>">
        <dt><?php echo wd_h(wd_l('ST_PENDING')); ?></dt>
        <dd><?php echo (int) $wdPending; ?></dd>
    </div>
    <div class="wd-stat">
        <dt><?php echo wd_h(wd_l('ST_INSTALLED')); ?></dt>
        <dd><?php echo wd_h(wd_installed_version()); ?></dd>
    </div>
    <div class="wd-stat<?php echo $wdUpdatePending ? ' is-warn' : ''; ?>">
        <dt><?php echo wd_h(wd_l('ST_LATEST')); ?></dt>
        <dd><?php echo wd_h($wdLatest !== '' ? $wdLatest : wd_l('ST_UNKNOWN')); ?></dd>
    </div>
</dl>

<?php if ($wdLastRun): ?>
<div class="cp-card">
    <div class="cp-card-head"><h2 class="wd-card-title"><i class="fa fa-history" aria-hidden="true"></i> <?php echo wd_h(wd_l('ST_LAST_RUN')); ?></h2></div>
    <div class="cp-card-body wd-table-wrap">
        <table class="cp-table">
            <thead><tr>
                <th scope="col"><?php echo wd_h(wd_l('COL_CHECK')); ?></th>
                <th scope="col"><?php echo wd_h(wd_l('COL_STATE')); ?></th>
                <th scope="col"><?php echo wd_h(wd_l('COL_RESULT')); ?></th>
            </tr></thead>
            <tbody>
            <?php foreach (array('update', 'feeds', 'errorlog', 'users', 'integrity', 'notify_critical', 'notify', 'federation') as $k):
                if (!isset($wdLastRun[$k])) { continue; }
                $wdRow = wd_run_row($k, $wdLastRun[$k]); ?>
                <tr>
                    <td><i class="fa <?php echo $wdRow['icon']; ?> wd-ico-<?php echo $wdRow['class']; ?>" aria-hidden="true"></i> <?php echo wd_h($wdRow['label']); ?></td>
                    <td><span class="cp-badge cp-badge--<?php echo wd_badge_mod($wdRow['class']); ?>"><?php echo wd_h(wd_l('RES_' . strtoupper($wdRow['class']))); ?></span></td>
                    <td><?php echo wd_h($wdRow['text']); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<div class="cp-card">
    <div class="cp-buttons-row">
        <form method="post" action="<?php echo wd_h($wdToolUrl); ?>"><?php echo $admin->getFTAN(); ?>
            <input type="hidden" name="wd_action" value="run">
            <button type="submit" class="button ico-save" data-wd-busy="<?php echo wd_h(wd_l('BUSY_RUN')); ?>"><i class="fa fa-play" aria-hidden="true"></i> <?php echo wd_h(wd_l('BTN_RUN')); ?></button>
        </form>
        <form method="post" action="<?php echo wd_h($wdToolUrl); ?>"><?php echo $admin->getFTAN(); ?>
            <input type="hidden" name="wd_action" value="test">
            <button type="submit" class="button toggler" data-wd-busy="<?php echo wd_h(wd_l('BUSY_TEST')); ?>"<?php echo $wdChanOk ? '' : ' disabled'; ?>><i class="fa fa-paper-plane-o" aria-hidden="true"></i> <?php echo wd_h(wd_l('BTN_TEST')); ?></button>
        </form>
    </div>
</div>

<?php if ($wdMode === 'hub'): ?>
<div class="cp-card wd-donate" id="wd-donate-hint" hidden>
    <div class="cp-card-body">
        <i class="fa fa-heart" aria-hidden="true"></i>
        <p class="wd-donate-text"><?php echo wd_h(wd_l('DONATE_TEXT')); ?></p>
        <a href="https://www.paypal.com/paypalme/WBCECMS" target="_blank" rel="noopener" class="button toggler"><i class="fa fa-heart" aria-hidden="true"></i> <?php echo wd_h(wd_l('BTN_DONATE')); ?><span class="sr-only"> (<?php echo wd_h(wd_l('A11Y_NEW_WINDOW')); ?>)</span></a>
        <button type="button" class="wd-icon-btn" data-wd-donate-close><i class="fa fa-times" aria-hidden="true"></i><span class="sr-only"><?php echo wd_h(wd_l('BTN_CLOSE')); ?></span></button>
    </div>
</div>
<?php endif; ?>
