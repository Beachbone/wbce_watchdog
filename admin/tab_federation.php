<?php
/**
 * WBCE Watchdog – admin/tab_federation.php
 *
 * Tab "Federation": operating mode, satellite endpoint (own key, self-test,
 * hub trigger) and, in hub mode, the list of registered satellites.
 * Included by tool.php, which provides all $wd* view variables.
 *
 * @module    wbce_watchdog
 * @version   0.7.0
 * @author    Jürgen Auerbach
 * @license   GNU General Public License
 * @platform  WBCE 1.5+
 */
defined('WB_PATH') or die("This file can't be accessed directly!");

$wdSelftestState = $wdSelftestAt === 0 ? 'off' : ($wdSelftestOk ? 'ok' : 'warn');
$wdSelftestBox   = array('off' => 'alertbox_info', 'ok' => 'alertbox_success', 'warn' => 'alertbox_warning');
$wdSelftestIcon  = array('off' => 'fa-question-circle', 'ok' => 'fa-check-circle', 'warn' => 'fa-exclamation-triangle');
$wdSelftestText  = array('off' => 'SELFTEST_NEVER', 'ok' => 'SELFTEST_OK', 'warn' => 'SELFTEST_FAIL');
?>
<form method="post" action="<?php echo wd_h($wdToolUrl); ?>">
<?php echo $admin->getFTAN(); ?>
<input type="hidden" name="wd_action" value="save_federation">

<div class="cp-card">
    <div class="cp-card-head"><h2 class="wd-card-title"><i class="fa fa-sitemap" aria-hidden="true"></i> <?php echo wd_h(wd_l('SEC_FEDERATION')); ?></h2></div>
    <div class="cp-card-body">
        <?php echo wd_row(wd_l('F_MODE'), 'wd-mode-select',
            '<select name="mode" id="wd-mode-select" aria-describedby="wd-mode-select-hint" onchange="wdModeChanged(this.value)">'
            . wd_opt('standalone', $wdMode, wd_l('MODE_STANDALONE'))
            . wd_opt('satellite', $wdMode, wd_l('MODE_SATELLITE'))
            . wd_opt('hub', $wdMode, wd_l('MODE_HUB'))
            . '</select>',
            wd_l('F_MODE_HINT')); ?>
    </div>

    <div class="cp-card-body" id="wd-mode-satellite"<?php echo $wdMode === 'satellite' ? '' : ' hidden'; ?>>
        <?php
        echo wd_row(wd_l('F_SAT_ENABLED'), 'wd-sat-enabled',
            '<span class="wd-inline">' . wd_switch('sat_enabled', 'wd-sat-enabled', wd_get('sat_enabled') === '1', wd_l('F_SAT_ENABLED')) . '</span>',
            wd_l('F_SAT_ENABLED_HINT'));
        echo wd_row(wd_l('F_SAT_OWN_URL'), '', '<code class="wd-code">' . wd_h($wdOwnUrl) . '</code>', wd_l('F_SAT_OWN_URL_HINT'));
        echo wd_row(wd_l('F_SAT_API_KEY'), '',
            '<code class="wd-code">' . (wd_get('sat_api_key') !== '' ? wd_h(wd_get('sat_api_key')) : wd_h(wd_l('F_SAT_KEY_NONE'))) . '</code>',
            wd_l('F_SAT_API_KEY_HINT'));
        echo wd_row(wd_l('F_SAT_HUB_URL'), 'wd-sat-hub-url',
            '<input type="text" inputmode="url" class="wd-w-l" name="sat_hub_url" id="wd-sat-hub-url" value="' . wd_h(wd_get('sat_hub_url')) . '" placeholder="https://hub.example.com/modules/wbce_watchdog/hub_trigger.php" aria-describedby="wd-sat-hub-token-hint">');
        echo wd_row(wd_l('F_SAT_HUB_TOKEN'), 'wd-sat-hub-token',
            '<input type="text" class="wd-w-l" name="sat_hub_token" id="wd-sat-hub-token" value="' . wd_h(wd_get('sat_hub_token')) . '" autocomplete="off" spellcheck="false" aria-describedby="wd-sat-hub-token-hint">',
            wd_l('F_SAT_HUB_HINT'));
        ?>
    </div>

    <div class="cp-card-body" id="wd-mode-hub"<?php echo $wdMode === 'hub' ? '' : ' hidden'; ?>>
        <?php echo wd_row(wd_l('F_HUB_POLL_INTERVAL'), 'wd-hub-poll',
            (function () use ($wdCheckIntervals) {
                $h = '<select name="hub_poll_interval" id="wd-hub-poll" aria-describedby="wd-hub-poll-hint">';
                foreach ($wdCheckIntervals as $v => $k) { $h .= wd_opt($v, wd_get('hub_poll_interval'), wd_l($k)); }
                return $h . '</select>';
            })(),
            wd_l('F_HUB_POLL_INTERVAL_HINT')); ?>
    </div>

    <div class="cp-buttons-row">
        <button type="submit" class="button ico-save pos-right"><i class="fa fa-floppy-o" aria-hidden="true"></i> <?php echo wd_h(wd_l('BTN_SAVE')); ?></button>
    </div>
</div>
</form>

<?php if ($wdMode === 'satellite'): ?>
<div class="cp-card">
    <div class="cp-card-head"><h2 class="wd-card-title"><i class="fa fa-plug" aria-hidden="true"></i> <?php echo wd_h(wd_l('SEC_SELFTEST')); ?></h2></div>
    <div class="cp-card-body wd-pad">
        <div class="<?php echo $wdSelftestBox[$wdSelftestState]; ?>">
            <span class="signal-icon"><i class="fa <?php echo $wdSelftestIcon[$wdSelftestState]; ?>" aria-hidden="true"></i></span>
            <strong><?php echo wd_h(wd_l($wdSelftestText[$wdSelftestState])); ?></strong>
            <div><?php echo wd_h(wd_l('SELFTEST_SERVER')); ?>: <?php echo wd_h(wd_server_software() !== '' ? wd_server_software() : wd_l('ST_UNKNOWN')); ?></div>
            <?php if ($wdSelftestAt > 0): ?><div><?php echo wd_ago($wdSelftestAt); ?></div><?php endif; ?>
            <?php if ($wdSelftestState === 'warn'): ?>
                <?php if ($wdSelftestRaw !== ''): ?><div class="wd-mono"><?php echo wd_h($wdSelftestRaw); ?></div><?php endif; ?>
                <div><?php echo wd_h(wd_l('SELFTEST_FAIL_APACHE')); ?></div>
                <div><?php echo wd_h(wd_l('SELFTEST_FAIL_NGINX')); ?></div>
            <?php endif; ?>
        </div>
    </div>
    <div class="cp-buttons-row">
        <form method="post" action="<?php echo wd_h($wdToolUrl); ?>"><?php echo $admin->getFTAN(); ?>
            <input type="hidden" name="wd_action" value="sat_selftest">
            <button type="submit" class="button toggler" data-wd-busy="<?php echo wd_h(wd_l('BUSY_SELFTEST')); ?>"><i class="fa fa-plug" aria-hidden="true"></i> <?php echo wd_h(wd_l('BTN_SELFTEST')); ?></button>
        </form>
        <?php if (wd_get('sat_enabled') === '1'): ?>
        <form method="post" action="<?php echo wd_h($wdToolUrl); ?>" onsubmit="return confirm(<?php echo wd_h(json_encode(wd_l('CONFIRM_REGEN_KEY'))); ?>);"><?php echo $admin->getFTAN(); ?>
            <input type="hidden" name="wd_action" value="sat_regen_key">
            <button type="submit" class="button toggler"><i class="fa fa-refresh" aria-hidden="true"></i> <?php echo wd_h(wd_l('BTN_REGEN_KEY')); ?></button>
        </form>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<?php if ($wdMode === 'hub'): ?>
<div class="cp-card">
    <div class="cp-card-head"><h2 class="wd-card-title"><i class="fa fa-server" aria-hidden="true"></i> <?php echo wd_h(wd_l('SEC_SATELLITES')); ?></h2></div>

    <?php if (!$wdSatellites): ?>
    <div class="cp-card-body wd-empty">
        <i class="fa fa-server" aria-hidden="true"></i>
        <div class="wd-empty-title"><?php echo wd_h(wd_l('SAT_EMPTY')); ?></div>
        <div><?php echo wd_h(wd_l('SAT_EMPTY_SUB')); ?></div>
    </div>
    <?php else: ?>
    <div class="cp-card-body">
    <?php foreach ($wdSatellites as $sat):
        $sid = (int) $sat['id'];
        $wdSatMod = $sat['last_status'] === 'ok' ? 'live' : ($sat['last_status'] === 'error' ? 'stop' : 'muted');
        $wdSatId = 'wd-sat-' . $sid; ?>
        <form method="post" action="<?php echo wd_h($wdToolUrl); ?>" class="wd-sat" id="<?php echo $wdSatId; ?>" aria-labelledby="<?php echo $wdSatId; ?>-title">
            <?php echo $admin->getFTAN(); ?>
            <input type="hidden" name="wd_action" value="hub_edit_satellite">
            <input type="hidden" name="sat_id" value="<?php echo $sid; ?>">
            <div class="wd-sat-head">
                <h3 class="wd-sat-title" id="<?php echo $wdSatId; ?>-title"><?php echo wd_h($sat['name']); ?></h3>
                <?php if ($sat['last_status'] !== ''): ?><span class="cp-badge cp-badge--<?php echo $wdSatMod; ?>"><?php echo wd_h($sat['last_status']); ?></span><?php endif; ?>
                <?php if ((int) $sat['urgent'] === 1): ?><span class="cp-badge cp-badge--stop"><?php echo wd_h(wd_l('SAT_URGENT')); ?></span><?php endif; ?>
                <span class="wd-dim"><?php echo wd_ago($sat['last_polled']); ?></span>
            </div>
            <?php
            echo wd_row(wd_l('F_SAT_ROW_ENABLED'), $wdSatId . '-on',
                '<span class="wd-inline">' . wd_switch('sat_row_enabled', $wdSatId . '-on', (int) $sat['enabled'] === 1, wd_l('F_SAT_ROW_ENABLED')) . '</span>');
            echo wd_row(wd_l('F_SAT_NAME'), $wdSatId . '-name',
                '<input type="text" name="sat_name" id="' . $wdSatId . '-name" value="' . wd_h($sat['name']) . '">');
            echo wd_row(wd_l('F_SAT_URL'), $wdSatId . '-url',
                '<input type="text" inputmode="url" class="wd-w-l" name="sat_url" id="' . $wdSatId . '-url" value="' . wd_h($sat['url']) . '">');
            echo wd_row(wd_l('F_SAT_API_KEY_FIELD'), $wdSatId . '-key',
                '<input type="text" class="wd-w-l" name="sat_key" id="' . $wdSatId . '-key" value="' . wd_h($sat['api_key']) . '" autocomplete="off" spellcheck="false">');
            $wdPoll = '<select name="sat_poll_interval" id="' . $wdSatId . '-poll">' . wd_opt(0, $sat['poll_interval'], wd_l('F_SAT_POLL_GLOBAL'));
            foreach ($wdCheckIntervals as $v => $k) { $wdPoll .= wd_opt($v, $sat['poll_interval'], wd_l($k)); }
            echo wd_row(wd_l('F_SAT_POLL_OVERRIDE'), $wdSatId . '-poll', $wdPoll . '</select>');
            echo wd_row(wd_l('F_SAT_TRIGGER_TOKEN'), '', '<code class="wd-code">' . wd_h($sat['trigger_token']) . '</code>');
            if ($sat['last_status'] === 'error' && $sat['last_error'] !== '') {
                echo wd_row(wd_l('F_SAT_LAST_ERROR'), '', '<span class="wd-mono"><i class="fa fa-exclamation-triangle wd-ico-err" aria-hidden="true"></i> ' . wd_h($sat['last_error']) . '</span>');
            }
            ?>
            <div class="cp-buttons-row">
                <button type="submit" class="button ico-save pos-right"><i class="fa fa-floppy-o" aria-hidden="true"></i> <?php echo wd_h(wd_l('BTN_SAVE_SAT')); ?><span class="sr-only"> <?php echo wd_h($sat['name']); ?></span></button>
                <button type="submit" name="wd_action" value="hub_delete_satellite" class="button toggler" onclick="return confirm(<?php echo wd_h(json_encode(wd_l('CONFIRM_DELETE_SAT'))); ?>);"><i class="fa fa-trash-o" aria-hidden="true"></i> <?php echo wd_h(wd_l('BTN_DELETE')); ?><span class="sr-only"> <?php echo wd_h($sat['name']); ?></span></button>
            </div>
        </form>
    <?php endforeach; ?>
    </div>
    <div class="cp-buttons-row">
        <form method="post" action="<?php echo wd_h($wdToolUrl); ?>"><?php echo $admin->getFTAN(); ?>
            <input type="hidden" name="wd_action" value="hub_poll_now">
            <button type="submit" class="button toggler" data-wd-busy="<?php echo wd_h(wd_l('BUSY_POLL')); ?>"><i class="fa fa-refresh" aria-hidden="true"></i> <?php echo wd_h(wd_l('BTN_POLL_NOW')); ?></button>
        </form>
    </div>
    <?php endif; ?>
</div>

<form method="post" action="<?php echo wd_h($wdToolUrl); ?>">
<?php echo $admin->getFTAN(); ?>
<input type="hidden" name="wd_action" value="hub_add_satellite">
<div class="cp-card">
    <div class="cp-card-head"><h2 class="wd-card-title"><i class="fa fa-plus" aria-hidden="true"></i> <?php echo wd_h(wd_l('SAT_ADD_TITLE')); ?></h2></div>
    <div class="cp-card-body">
        <?php
        echo wd_row(wd_l('F_SAT_NAME'), 'wd-new-name', '<input type="text" name="sat_name" id="wd-new-name" required>');
        echo wd_row(wd_l('F_SAT_URL'), 'wd-new-url',
            '<input type="text" inputmode="url" class="wd-w-l" name="sat_url" id="wd-new-url" placeholder="https://satellite.example.com/modules/wbce_watchdog/satellite_api.php" required>');
        echo wd_row(wd_l('F_SAT_API_KEY_FIELD'), 'wd-new-key',
            '<input type="text" class="wd-w-l" name="sat_key" id="wd-new-key" autocomplete="off" spellcheck="false" required aria-describedby="wd-new-key-hint">',
            wd_l('SAT_ADD_HINT'));
        ?>
    </div>
    <div class="cp-buttons-row">
        <button type="submit" class="button ico-save pos-right"><i class="fa fa-plus" aria-hidden="true"></i> <?php echo wd_h(wd_l('BTN_ADD_SAT')); ?></button>
    </div>
</div>
</form>
<?php endif; ?>
