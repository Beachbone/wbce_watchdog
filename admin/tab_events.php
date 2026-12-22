<?php
/**
 * WBCE Watchdog – admin/tab_events.php
 *
 * Tab "Ereignisse": the 50 most recent events, clear list, reset baseline.
 * Included by tool.php, which provides all $wd* view variables.
 *
 * @module    wbce_watchdog
 * @version   0.7.0
 * @author    Jürgen Auerbach
 * @license   GNU General Public License
 * @platform  WBCE 1.5+
 */
defined('WB_PATH') or die("This file can't be accessed directly!");

$wdSevIcon = array('critical' => 'fa-times-circle wd-ico-err', 'warning' => 'fa-exclamation-triangle wd-ico-warn', 'info' => 'fa-info-circle wd-ico-muted');
?>
<div class="cp-card">
    <div class="cp-card-head"><h2 class="wd-card-title"><i class="fa fa-list-alt" aria-hidden="true"></i> <?php echo wd_h(wd_l('SEC_EVENTS')); ?></h2></div>
    <?php if (!$wdEvents): ?>
    <div class="cp-card-body wd-empty">
        <i class="fa fa-moon-o" aria-hidden="true"></i>
        <div class="wd-empty-title"><?php echo wd_h(wd_l('EVENTS_EMPTY')); ?></div>
        <div><?php echo wd_h(wd_l('EVENTS_EMPTY_SUB')); ?></div>
    </div>
    <?php else: ?>
    <div class="cp-card-body wd-table-wrap">
        <table class="cp-table wd-events">
            <thead><tr>
                <th scope="col"><?php echo wd_h(wd_l('COL_TIME')); ?></th>
                <th scope="col"><?php echo wd_h(wd_l('COL_SEVERITY')); ?></th>
                <th scope="col"><?php echo wd_h(wd_l('COL_CATEGORY')); ?></th>
                <th scope="col"><?php echo wd_h(wd_l('COL_EVENT')); ?></th>
                <th scope="col"><?php echo wd_h(wd_l('COL_NOTIFIED')); ?></th>
            </tr></thead>
            <tbody>
            <?php foreach ($wdEvents as $e):
                $sev = preg_replace('/[^a-z]/', '', $e['severity']);
                $notified = (int) $e['notified'] === 1; ?>
                <tr>
                    <td class="wd-nowrap"><?php echo date(wd_l('DATE_FORMAT'), (int) $e['created']); ?></td>
                    <td class="wd-nowrap"><span class="cp-badge cp-badge--<?php echo wd_badge_mod($sev); ?>"><i class="fa <?php echo isset($wdSevIcon[$sev]) ? $wdSevIcon[$sev] : 'fa-circle'; ?>" aria-hidden="true"></i> <?php echo wd_h(wd_l('SEV_' . strtoupper($sev))); ?></span></td>
                    <td><?php echo wd_h(wd_l('CAT_' . strtoupper($e['category']))); ?></td>
                    <td class="wd-event-cell">
                        <?php if ($e['message'] !== ''): ?>
                        <details class="wd-event-details">
                            <summary><?php echo wd_h($e['title']); ?></summary>
                            <pre class="wd-event-msg"><?php echo wd_h($e['message']); ?></pre>
                        </details>
                        <?php else: echo wd_h($e['title']); endif; ?>
                    </td>
                    <td class="wd-nowrap"><?php echo $notified
                        ? '<span class="cp-badge cp-badge--live">' . wd_h(wd_l('EV_NOTIFIED')) . '</span>'
                        : '<span class="cp-badge cp-badge--warn">' . wd_h(wd_l('EV_PENDING')) . '</span>'; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
    <div class="cp-buttons-row">
        <form method="post" action="<?php echo wd_h($wdToolUrl); ?>" onsubmit="return confirm(<?php echo wd_h(json_encode(wd_l('CONFIRM_CLEAR'))); ?>);"><?php echo $admin->getFTAN(); ?>
            <input type="hidden" name="wd_action" value="clear">
            <button type="submit" class="button toggler"<?php echo $wdEvents ? '' : ' disabled'; ?>><i class="fa fa-trash-o" aria-hidden="true"></i> <?php echo wd_h(wd_l('BTN_CLEAR')); ?></button>
        </form>
        <form method="post" action="<?php echo wd_h($wdToolUrl); ?>" onsubmit="return confirm(<?php echo wd_h(json_encode(wd_l('CONFIRM_RESET'))); ?>);"><?php echo $admin->getFTAN(); ?>
            <input type="hidden" name="wd_action" value="reset">
            <button type="submit" class="button toggler"><i class="fa fa-refresh" aria-hidden="true"></i> <?php echo wd_h(wd_l('BTN_RESET')); ?></button>
        </form>
    </div>
</div>
