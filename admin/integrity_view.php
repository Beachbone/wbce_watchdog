<?php
/**
 * WBCE Watchdog – admin/integrity_view.php
 *
 * Preview of one file from the core file check, or of a quarantined file,
 * with the actions for it. Included by tab_integrity.php, which provides
 * $wdViewKey / $wdQViewId and the $wdInt* view variables.
 * The file is only read and shown as text, never included or executed.
 *
 * @module    wbce_watchdog
 * @version   0.9.0
 * @author    Jürgen Auerbach
 * @license   GNU General Public License
 * @platform  WBCE 1.6.11+
 */
defined('WB_PATH') or die("This file can't be accessed directly!");

$wdPvQuar  = $wdQViewId !== '';
$wdPvPath  = '';
$wdPvFile  = '';
$wdPvEntry = null;
if ($wdPvQuar) {
    $wdQList = wd_int_quarantine_list();
    if (isset($wdQList[$wdQViewId])) {
        $wdPvEntry = $wdQList[$wdQViewId];
        $wdPvPath  = (string) $wdPvEntry['path'];
        $wdPvFile  = wd_int_quarantine_file($wdQViewId);
    }
} else {
    $wdPvPath = wd_int_path_by_key($wdViewKey);
    $wdPvFile = $wdPvPath !== '' ? wd_int_real_file($wdPvPath) : '';
}
$wdPvSize = function ($b) {
    $b = (int) $b;
    if ($b >= 1048576) {
        return number_format($b / 1048576, 1, ',', '.') . ' MB';
    }
    return $b >= 1024 ? number_format($b / 1024, 1, ',', '.') . ' KB' : $b . ' B';
};
?>
<p><a class="button toggler" href="<?php echo wd_h($wdToolUrl . '&tab=integrity'); ?>"><i class="fa fa-arrow-left" aria-hidden="true"></i> <?php echo wd_h(wd_l('INT_PV_BACK')); ?></a></p>
<?php if ($wdPvFile === ''): ?>
<div class="alertbox_warning" role="alert">
    <span class="signal-icon"><i class="fa fa-exclamation-triangle" aria-hidden="true"></i></span>
    <?php echo wd_h(wd_l('INT_PV_GONE')); ?>
</div>
<?php return; endif;

$wdPv   = wd_int_preview($wdPvFile, $wdPvPath);
$wdPvF  = !$wdPvQuar && isset($wdIntFind[$wdPvPath]) ? $wdIntFind[$wdPvPath] : null;
$wdPvUnknown = !$wdPvQuar && wd_int_is_unknown_file($wdPvPath);
?>
<div class="cp-card">
    <div class="cp-card-head"><h2 class="wd-card-title"><i class="fa <?php echo $wdPvQuar ? 'fa-lock' : 'fa-file-text-o'; ?>" aria-hidden="true"></i> <?php echo wd_h(wd_l($wdPvQuar ? 'INT_PV_TITLE_Q' : 'INT_PV_TITLE')); ?></h2></div>
    <div class="cp-card-body wd-pad">
        <p class="wd-mono wd-pv-path"><?php echo wd_h($wdPvPath); ?></p>
        <?php if ($wdPvF): ?>
        <p><span class="cp-badge cp-badge--<?php echo wd_badge_mod($wdPvF['severity']); ?>"><?php echo wd_h(wd_l('SEV_' . strtoupper($wdPvF['severity']))); ?></span> <?php echo wd_h(wd_int_kind_label($wdPvF)); ?></p>
        <?php endif; ?>
        <dl class="wd-pv-meta">
            <div><dt><?php echo wd_h(wd_l('INT_PV_SIZE')); ?></dt><dd><?php echo wd_h($wdPvSize($wdPv['size'])); ?></dd></div>
            <div><dt><?php echo wd_h(wd_l('INT_PV_MTIME')); ?></dt><dd><?php echo date(wd_l('DATE_FORMAT'), $wdPvQuar ? (int) $wdPvEntry['mtime'] : $wdPv['mtime']); ?></dd></div>
            <?php if (!$wdPvQuar): ?>
            <div><dt><?php echo wd_h(wd_l('INT_PV_PERMS')); ?></dt><dd class="wd-mono"><?php echo wd_h($wdPv['perms'] . ($wdPv['owner'] !== '' ? ' · ' . $wdPv['owner'] : '')); ?></dd></div>
            <?php else: ?>
            <div><dt><?php echo wd_h(wd_l('INT_Q_MOVED')); ?></dt><dd><?php echo wd_h($wdPvEntry['user']); ?> <span class="wd-dim"><?php echo date(wd_l('DATE_FORMAT'), (int) $wdPvEntry['at']); ?></span></dd></div>
            <?php endif; ?>
            <div class="wd-pv-sha"><dt><?php echo wd_h(wd_l('INT_PV_SHA')); ?></dt><dd class="wd-mono"><?php echo $wdPv['sig'] !== '' ? wd_h($wdPv['sig']) : '–'; ?></dd></div>
        </dl>
    </div>
</div>

<?php if ($wdPv['mode'] === 'text'): ?>
    <?php if ($wdPv['hits']): ?>
    <div class="alertbox_warning">
        <span class="signal-icon"><i class="fa fa-exclamation-triangle" aria-hidden="true"></i></span>
        <strong><?php echo wd_h(wd_l('INT_PV_HITS')); ?></strong>
        <ul class="wd-pv-hits">
        <?php foreach ($wdPv['hits'] as $wdHk => $wdLines): ?>
            <li><?php echo wd_h(wd_l('INT_PV_HIT_' . strtoupper($wdHk))); ?>: <?php echo wd_h(sprintf(wd_l(count($wdLines) === 1 ? 'INT_PV_LINE' : 'INT_PV_LINES'),
                implode(', ', array_slice($wdLines, 0, 12)) . (count($wdLines) > 12 ? ' …' : ''))); ?></li>
        <?php endforeach; ?>
        </ul>
        <div><?php echo wd_h(wd_l('INT_PV_HITS_HINT')); ?></div>
    </div>
    <?php else: ?>
    <div class="alertbox_info">
        <span class="signal-icon"><i class="fa fa-info-circle" aria-hidden="true"></i></span>
        <?php echo wd_h(wd_l('INT_PV_NO_HITS')); ?>
    </div>
    <?php endif; ?>
<div class="cp-card">
    <div class="cp-card-head"><h2 class="wd-card-title" id="wd-pv-content-title"><i class="fa fa-code" aria-hidden="true"></i> <?php echo wd_h(wd_l('INT_PV_CONTENT')); ?></h2></div>
    <div class="cp-card-body">
        <?php if ($wdPv['truncated']): ?><p class="wd-pad wd-dim"><?php echo wd_h(sprintf(wd_l('INT_PV_TRUNCATED'), $wdPvSize(WD_INT_PREVIEW_MAX), $wdPvSize($wdPv['size']))); ?></p><?php endif; ?>
        <div class="wd-pv-scroll" tabindex="0" role="region" aria-labelledby="wd-pv-content-title">
            <ol class="wd-pv-code">
            <?php foreach ($wdPv['lines'] as $wdLine): ?>
                <li<?php echo $wdLine[1] ? ' class="is-hit"' : ''; ?>><span class="wd-pv-text"><?php echo htmlspecialchars($wdLine[0], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></span><?php
                    if ($wdLine[1]) {
                        $wdTags = array();
                        foreach ($wdLine[1] as $wdHk) {
                            $wdTags[] = wd_l('INT_PV_HIT_' . strtoupper($wdHk));
                        }
                        echo '<span class="wd-pv-flag">' . wd_h(implode(', ', $wdTags)) . '</span>';
                    } ?></li>
            <?php endforeach; ?>
            </ol>
        </div>
    </div>
</div>
<?php elseif ($wdPv['mode'] === 'zip'): ?>
<div class="cp-card">
    <div class="cp-card-head"><h2 class="wd-card-title"><i class="fa fa-file-archive-o" aria-hidden="true"></i> <?php echo wd_h(sprintf(wd_l('INT_PV_ZIP'), (int) $wdPv['entry_count'])); ?></h2></div>
    <div class="cp-card-body wd-table-wrap">
        <table class="cp-table wd-int-table">
            <thead><tr><th scope="col"><?php echo wd_h(wd_l('INT_COL_FILE')); ?></th><th scope="col"><?php echo wd_h(wd_l('INT_PV_SIZE')); ?></th></tr></thead>
            <tbody>
            <?php foreach ($wdPv['entries'] as $wdEn): ?>
                <tr>
                    <td class="wd-mono wd-int-path"><?php echo wd_h($wdEn['name']); ?><?php if ($wdEn['code']): ?> <span class="cp-badge cp-badge--warn"><?php echo wd_h(wd_l('INT_PV_ZIP_CODE')); ?></span><?php endif; ?></td>
                    <td class="wd-nowrap"><?php echo wd_h($wdPvSize($wdEn['size'])); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php if ($wdPv['entry_count'] > count($wdPv['entries'])): ?>
        <p class="wd-pad wd-dim"><?php echo wd_h(sprintf(wd_l('INT_PV_ZIP_MORE'), $wdPv['entry_count'] - count($wdPv['entries']))); ?></p>
        <?php endif; ?>
    </div>
</div>
<?php else: ?>
<div class="alertbox_info">
    <span class="signal-icon"><i class="fa fa-info-circle" aria-hidden="true"></i></span>
    <?php echo wd_h(wd_l($wdPv['mode'] === 'backup' ? 'INT_PV_BACKUP' : ($wdPv['mode'] === 'unreadable' ? 'INT_PV_UNREADABLE' : 'INT_PV_BINARY'))); ?>
</div>
<?php endif; ?>

<div class="cp-card">
    <div class="cp-card-head"><h2 class="wd-card-title"><i class="fa fa-gavel" aria-hidden="true"></i> <?php echo wd_h(wd_l('INT_PV_ACTIONS')); ?></h2></div>
    <div class="cp-card-body wd-pad wd-pv-actions">
    <?php if ($wdPvQuar): ?>
        <form method="post" action="<?php echo wd_h($wdToolUrl); ?>"><?php echo $admin->getFTAN(); ?>
            <input type="hidden" name="wd_action" value="integrity_restore">
            <input type="hidden" name="id" value="<?php echo wd_h($wdQViewId); ?>">
            <p><?php echo wd_h(wd_l('INT_Q_RESTORE_HINT')); ?></p>
            <button type="submit" class="button toggler"><i class="fa fa-undo" aria-hidden="true"></i> <?php echo wd_h(wd_l('INT_Q_RESTORE')); ?></button>
        </form>
        <form method="post" action="<?php echo wd_h($wdToolUrl); ?>" class="wd-pv-danger"><?php echo $admin->getFTAN(); ?>
            <input type="hidden" name="wd_action" value="integrity_purge">
            <input type="hidden" name="id" value="<?php echo wd_h($wdQViewId); ?>">
            <p><input type="checkbox" name="confirm" value="1" id="wd-pv-confirm" required> <label for="wd-pv-confirm"><?php echo wd_h(wd_l('INT_Q_PURGE_CONFIRM')); ?></label></p>
            <button type="submit" class="button wd-btn-danger"><i class="fa fa-trash" aria-hidden="true"></i> <?php echo wd_h(wd_l('INT_Q_PURGE')); ?></button>
        </form>
    <?php else: ?>
        <?php if ($wdPvF && in_array($wdPvF['kind'], $wdIntAcceptable, true)): ?>
        <form method="post" action="<?php echo wd_h($wdToolUrl); ?>" class="wd-int-accept"><?php echo $admin->getFTAN(); ?>
            <input type="hidden" name="wd_action" value="integrity_accept">
            <input type="hidden" name="paths[]" value="<?php echo wd_h($wdPvPath); ?>">
            <label for="wd-pv-reason"><?php echo wd_h(wd_l('INT_REASON')); ?></label>
            <input type="text" name="reason" id="wd-pv-reason" class="wd-int-reason" maxlength="250" required>
            <button type="submit" class="button ico-save"><i class="fa fa-check" aria-hidden="true"></i> <?php echo wd_h(wd_l('INT_PV_ACCEPT')); ?></button>
        </form>
        <?php elseif ($wdPvF && $wdPvF['kind'] === 'accepted' && isset($wdIntAcc[$wdPvPath])): ?>
        <p><?php echo wd_h(sprintf(wd_l('INT_ACC_REASON'), $wdIntAcc[$wdPvPath]['reason'])); ?></p>
        <?php endif; ?>
        <?php if ($wdPvUnknown && $wdPv['sig'] === ''): ?>
        <p class="wd-dim"><?php echo wd_h(wd_l('INT_PV_UNREADABLE_Q')); ?></p>
        <?php elseif ($wdPvUnknown): ?>
        <form method="post" action="<?php echo wd_h($wdToolUrl); ?>" class="wd-pv-danger"><?php echo $admin->getFTAN(); ?>
            <input type="hidden" name="wd_action" value="integrity_quarantine">
            <input type="hidden" name="path" value="<?php echo wd_h($wdPvPath); ?>">
            <input type="hidden" name="sha" value="<?php echo wd_h($wdPv['sig']); ?>">
            <?php if (wd_int_htaccess_uses($wdPvPath)): ?>
            <div class="alertbox_warning"><span class="signal-icon"><i class="fa fa-exclamation-triangle" aria-hidden="true"></i></span> <?php echo wd_h(wd_l('INT_PV_HTACCESS')); ?></div>
            <?php endif; ?>
            <?php if ($wdPvF && $wdPvF['kind'] === 'copy_secret'): ?>
            <div class="alertbox_warning"><span class="signal-icon"><i class="fa fa-exclamation-triangle" aria-hidden="true"></i></span> <?php echo wd_h(wd_l('INT_PV_SECRET')); ?></div>
            <?php endif; ?>
            <?php if ($wdPvF && $wdPvF['kind'] === 'legacy'): ?>
            <p><?php echo wd_h(sprintf(wd_l('INT_PV_LEGACY_HINT'), $wdPvF['from'], isset($wdIntRef['tag']) ? $wdIntRef['tag'] : '')); ?></p>
            <?php endif; ?>
            <p><?php echo wd_h(wd_l('INT_Q_HINT')); ?></p>
            <p><input type="checkbox" name="confirm" value="1" id="wd-pv-confirm" required> <label for="wd-pv-confirm"><?php echo wd_h(wd_l('INT_Q_CONFIRM')); ?></label></p>
            <button type="submit" class="button wd-btn-danger"><i class="fa fa-lock" aria-hidden="true"></i> <?php echo wd_h(wd_l('INT_Q_BTN')); ?></button>
        </form>
        <?php else: ?>
        <p class="wd-dim"><?php echo wd_h(sprintf(wd_l('INT_PV_CORE_HINT'), isset($wdIntRef['tag']) ? $wdIntRef['tag'] : '')); ?></p>
        <?php endif; ?>
    <?php endif; ?>
    </div>
</div>
