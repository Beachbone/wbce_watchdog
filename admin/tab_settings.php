<?php
/**
 * WBCE Watchdog – admin/tab_settings.php
 *
 * Tab "Einstellungen": general settings, checks and notification channels.
 * Every check / channel is a collapsible cp-card with its own switch.
 * Included by tool.php, which provides all $wd* view variables.
 *
 * @module    wbce_watchdog
 * @version   0.9.0
 * @author    Jürgen Auerbach
 * @license   GNU General Public License
 * @platform  WBCE 1.5+
 */
defined('WB_PATH') or die("This file can't be accessed directly!");

$wdSel = function ($name, $id, array $options, $current, $hintId = '') {
    $html = '<select name="' . wd_h($name) . '" id="' . wd_h($id) . '"' . ($hintId !== '' ? ' aria-describedby="' . wd_h($hintId) . '"' : '') . '>';
    foreach ($options as $v => $k) {
        $html .= wd_opt($v, $current, wd_l($k));
    }
    return $html . '</select>';
};
?>
<form method="post" action="<?php echo wd_h($wdToolUrl); ?>">
<?php echo $admin->getFTAN(); ?>
<input type="hidden" name="wd_action" value="save">

<div class="cp-card">
    <div class="cp-card-head"><h2 class="wd-card-title"><i class="fa fa-cog" aria-hidden="true"></i> <?php echo wd_h(wd_l('SEC_GENERAL')); ?></h2></div>
    <div class="cp-card-body">
        <?php
        echo wd_row(wd_l('F_ENABLED'), 'wd-enabled',
            '<span class="wd-inline">' . wd_switch('enabled', 'wd-enabled', $wdEnabled, wd_l('F_ENABLED')) . '</span>',
            wd_l('F_ENABLED_HINT'));
        echo wd_row(wd_l('F_CHECK_INTERVAL'), 'wd-check-interval',
            $wdSel('check_interval', 'wd-check-interval', $wdCheckIntervals, wd_get('check_interval'), 'wd-check-interval-hint'),
            wd_l('F_CHECK_INTERVAL_HINT'));
        echo wd_row(wd_l('F_NOTIFY_INTERVAL'), 'wd-notify-interval',
            $wdSel('notify_interval', 'wd-notify-interval', $wdNotifyIntervals, wd_get('notify_interval'), 'wd-notify-interval-hint'),
            wd_l('F_NOTIFY_INTERVAL_HINT'));
        ?>
    </div>
</div>

<h2 class="wd-group-title"><?php echo wd_h(wd_l('SEC_CHECKS')); ?></h2>

<?php echo wd_accordion_start('chk_update', wd_get('chk_update') === '1', wd_l('F_CHK_UPDATE'), wd_l('F_CHK_UPDATE_HINT')); ?>
    <?php echo wd_row(wd_l('F_REMIND_DAYS'), 'wd-remind-days',
        '<input type="number" name="update_remind_days" id="wd-remind-days" class="wd-w-s" min="0" max="365" value="' . (int) wd_get('update_remind_days') . '" aria-describedby="wd-remind-days-hint">',
        wd_l('F_REMIND_DAYS_HINT')); ?>
<?php echo wd_accordion_end(); ?>

<?php echo wd_accordion_start('chk_feeds', wd_get('chk_feeds') === '1', wd_l('F_CHK_FEEDS'), wd_l('F_CHK_FEEDS_HINT')); ?>
    <div class="wd-pad">
        <?php if (wd_mode() === 'satellite' || wd_mode() === 'hub'): ?>
        <div class="alertbox_info wd-feed-note">
            <span class="signal-icon"><i class="fa fa-info-circle" aria-hidden="true"></i></span>
            <?php echo wd_h(wd_l(wd_mode() === 'hub' ? 'F_FEEDS_NOTE_HUB' : 'F_FEEDS_NOTE_SAT')); ?>
        </div>
        <?php endif; ?>
        <div class="wd-feeds" id="wd-feeds">
            <?php $i = 0; foreach ($wdFeeds as $f) { echo wd_feed_row($i++, isset($f['label']) ? $f['label'] : '', isset($f['url']) ? $f['url'] : '', !empty($f['enabled'])); } ?>
        </div>
    </div>
    <div class="cp-buttons-row">
        <button type="button" class="button toggler" onclick="wdAddFeed()"><i class="fa fa-plus" aria-hidden="true"></i> <?php echo wd_h(wd_l('F_FEED_ADD')); ?></button>
    </div>
<?php echo wd_accordion_end(); ?>

<?php echo wd_accordion_start('chk_errorlog', wd_get('chk_errorlog') === '1', wd_l('F_CHK_ERRORLOG'), wd_l('F_CHK_ERRORLOG_HINT')); ?>
    <div class="cp-setting-row" role="group" aria-labelledby="wd-lbl-levels">
        <div class="cp-setting-name" id="wd-lbl-levels"><?php echo wd_h(wd_l('F_ERRORLOG_LEVELS')); ?></div>
        <div class="cp-setting-value wd-check-grid">
            <?php foreach (wd_errorlog_levels_all() as $lvl): ?>
            <label class="wd-check"><input type="checkbox" name="errorlog_levels[]" value="<?php echo wd_h($lvl); ?>"<?php echo in_array($lvl, $wdLevels, true) ? ' checked' : ''; ?>> <?php echo wd_h($lvl); ?></label>
            <?php endforeach; ?>
        </div>
    </div>
<?php echo wd_accordion_end(); ?>

<?php echo wd_accordion_start('chk_users', wd_get('chk_users') === '1', wd_l('F_CHK_USERS'), wd_l('F_CHK_USERS_HINT')); ?>
    <div class="cp-setting-row" role="group" aria-labelledby="wd-lbl-groups">
        <div class="cp-setting-name" id="wd-lbl-groups"><?php echo wd_h(wd_l('F_CRITICAL_GROUPS')); ?></div>
        <div class="cp-setting-value wd-check-grid">
            <?php foreach ($wdGroups as $gid => $g): ?>
            <label class="wd-check"><input type="checkbox" name="critical_groups[]" value="<?php echo (int) $gid; ?>"<?php echo in_array((int) $gid, $wdCritical, true) ? ' checked' : ''; ?>>
                <?php echo wd_h($g['name']); ?> <span class="wd-dim">(<?php echo wd_h(sprintf(wd_l('F_GROUP_MEMBERS'), (int) $g['count'])); ?>)</span></label>
            <?php endforeach; ?>
        </div>
    </div>
<?php echo wd_accordion_end(); ?>

<?php if ($wdIntegrity): ?>
<?php echo wd_accordion_start('chk_integrity', wd_get('chk_integrity') === '1', wd_l('F_CHK_INTEGRITY'), wd_l('F_CHK_INTEGRITY_HINT')); ?>
    <?php echo wd_row(wd_l('F_INT_SOURCE'), 'wd-int-source',
        '<input type="text" inputmode="url" name="integrity_source" id="wd-int-source" class="wd-w-l" value="' . wd_h(wd_get('integrity_source')) . '" placeholder="' . wd_h(WD_INTEGRITY_SOURCE) . '" aria-describedby="wd-int-source-hint">',
        wd_l('F_INT_SOURCE_HINT')); ?>
<?php echo wd_accordion_end(); ?>
<?php endif; ?>

<h2 class="wd-group-title"><?php echo wd_h(wd_l('SEC_NOTIFY')); ?></h2>

<?php echo wd_accordion_start('ntfy_enabled', wd_get('ntfy_enabled') === '1', wd_l('F_NTFY'), wd_l('F_NTFY_HINT')); ?>
    <?php
    echo wd_row(wd_l('F_NTFY_SERVER'), 'wd-ntfy-server',
        '<input type="text" inputmode="url" name="ntfy_server" id="wd-ntfy-server" value="' . wd_h(wd_get('ntfy_server')) . '" placeholder="https://ntfy.sh">');
    echo wd_row(wd_l('F_NTFY_TOPIC'), 'wd-ntfy-topic',
        '<input type="text" name="ntfy_topic" id="wd-ntfy-topic" value="' . wd_h(wd_get('ntfy_topic')) . '" autocomplete="off" spellcheck="false">');
    echo wd_row(wd_l('F_NTFY_TOKEN'), 'wd-ntfy-token',
        '<span class="wd-input-wrap"><input type="password" name="ntfy_token" id="wd-ntfy-token" value="' . wd_h(wd_get('ntfy_token')) . '" autocomplete="new-password">'
        . '<button type="button" class="wd-icon-btn" onclick="wdTogglePw(this)" aria-pressed="false"><i class="fa fa-eye" aria-hidden="true"></i><span class="sr-only">' . wd_h(wd_l('A11Y_SHOW_PW')) . '</span></button></span>');
    ?>
<?php echo wd_accordion_end(); ?>

<?php echo wd_accordion_start('mail_enabled', wd_get('mail_enabled') === '1', wd_l('F_MAIL'), wd_l('F_MAIL_HINT')); ?>
    <?php echo wd_row(wd_l('F_MAIL_TO'), 'wd-mail-to',
        '<input type="text" inputmode="email" name="mail_to" id="wd-mail-to" value="' . wd_h(wd_get('mail_to')) . '" autocomplete="email">'); ?>
<?php echo wd_accordion_end(); ?>

<div class="cp-card">
    <div class="cp-buttons-row">
        <button type="submit" class="button ico-save pos-right"><i class="fa fa-floppy-o" aria-hidden="true"></i> <?php echo wd_h(wd_l('BTN_SAVE')); ?></button>
    </div>
</div>
</form>
