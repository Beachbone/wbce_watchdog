<?php
/**
 * WBCE Watchdog – admin/tab_integrity.php
 *
 * Tab "Kerndateien" (WBCE 1.6.11+ only): result of the core file check
 * against the signed release manifest, own customisations.
 * Included by tool.php, which provides all $wd* view variables.
 *
 * @module    wbce_watchdog
 * @version   0.9.0
 * @author    Jürgen Auerbach
 * @license   GNU General Public License
 * @platform  WBCE 1.6.11+
 */
defined('WB_PATH') or die("This file can't be accessed directly!");

wd_integrity_load();
$wdInt      = wd_int_result();
$wdIntOn    = wd_get('chk_integrity') === '1';
$wdIntState = isset($wdInt['state']) ? $wdInt['state'] : '';
$wdIntRef   = isset($wdInt['ref']) ? $wdInt['ref'] : array();
$wdIntRaw   = isset($wdInt['raw']) ? $wdInt['raw'] : null;
$wdIntAcc   = wd_int_accepted();
$wdIntFind  = $wdIntRaw ? wd_int_classify($wdIntRaw, wd_int_cached_manifest_files()) : array();
$wdIntCand  = wd_int_tag_candidates();

$wdIntOpenList = array();
$wdIntCritN    = 0;
foreach ($wdIntFind as $f) {
    if ($f['severity'] !== 'ok') {
        $wdIntOpenList[] = $f;
        $wdIntCritN += $f['severity'] === 'critical' ? 1 : 0;
    }
}
$wdIntShowMax = 200;
$wdSevIcon = array('critical' => 'fa-times-circle wd-ico-err', 'warning' => 'fa-exclamation-triangle wd-ico-warn', 'info' => 'fa-info-circle wd-ico-muted', 'ok' => 'fa-check-circle wd-ico-ok');
$wdIntAcceptable = array('changed', 'extra', 'script', 'cfg', 'page', 'archive', 'legacy', 'copy', 'copy_secret', 'addon_dir', 'dir', 'legacy_dir', 'changed_again');

// Preview of a single file (no path in the URL, only a key from the last scan)
$wdViewKey = isset($_GET['view']) ? preg_replace('/[^0-9a-f]/', '', (string) $_GET['view']) : '';
$wdQViewId = isset($_GET['qview']) ? preg_replace('/[^0-9a-f]/', '', (string) $_GET['qview']) : '';
if ($wdViewKey !== '' || $wdQViewId !== '') {
    include __DIR__ . '/integrity_view.php';
    return;
}
$wdIntViewable = $wdIntRaw ? $wdIntRaw['changed'] + $wdIntRaw['extra'] : array();
$wdIntPathHtml = function ($path) use ($wdIntViewable, $wdToolUrl) {
    if (!isset($wdIntViewable[$path])) {
        return wd_h($path);
    }
    return '<a href="' . wd_h($wdToolUrl . '&tab=integrity&view=' . wd_int_view_key($path)) . '" title="' . wd_h(wd_l('INT_PV_OPEN')) . '">' . wd_h($path) . '</a>';
};
$wdIntQuar = wd_int_quarantine_list();

// Overall state box
if (!$wdIntOn) {
    $wdIntBox = array('alertbox_info', 'fa-pause-circle', wd_l('INT_OFF'), '');
} elseif ($wdIntState === '') {
    $wdIntBox = array('alertbox_info', 'fa-clock-o', wd_l('INT_NEVER'), '');
} elseif ($wdIntState === 'no_sodium') {
    $wdIntBox = array('alertbox_warning', 'fa-exclamation-triangle', wd_l('INT_NO_SODIUM'), '');
} elseif ($wdIntState === 'unsigned') {
    $wdIntSigned = isset($wdIntRef['signed']) ? implode(', ', $wdIntRef['signed']) : '';
    $wdIntBox = array('alertbox_info', 'fa-info-circle', sprintf(wd_l('INT_UNSIGNED'), $wdInt['installed']),
        $wdIntSigned !== '' ? sprintf(wd_l('INT_UNSIGNED_LIST'), $wdIntSigned) : '');
} elseif ($wdIntState === 'error') {
    $wdIntBox = array('alertbox_error', 'fa-times-circle', wd_l('INT_ERROR'), (string) $wdInt['error']);
} elseif ($wdIntCritN > 0) {
    $wdIntBox = array('alertbox_error', 'fa-times-circle', sprintf(wd_l('INT_STATE_CRIT'), count($wdIntOpenList), $wdIntCritN), wd_l('INT_STATE_CRIT_SUB'));
} elseif ($wdIntOpenList) {
    $wdIntBox = array('alertbox_warning', 'fa-exclamation-triangle', sprintf(wd_l('INT_STATE_WARN'), count($wdIntOpenList)), '');
} else {
    $wdIntBox = array('alertbox_success', 'fa-check-circle',
        sprintf(wd_l('INT_STATE_OK'), isset($wdIntRaw['stats']['files']) ? (int) $wdIntRaw['stats']['files'] : 0, isset($wdIntRef['tag']) ? $wdIntRef['tag'] : ''), '');
}
$wdIntNext = (int) wd_get('st_int_last') + WD_INT_INTERVAL;
?>
<div class="<?php echo $wdIntBox[0]; ?>"<?php echo $wdIntBox[0] === 'alertbox_error' ? ' role="alert"' : ''; ?>>
    <span class="signal-icon"><i class="fa <?php echo $wdIntBox[1]; ?>" aria-hidden="true"></i></span>
    <strong><?php echo wd_h($wdIntBox[2]); ?></strong>
    <?php if ($wdIntBox[3] !== ''): ?><div><?php echo wd_h($wdIntBox[3]); ?></div><?php endif; ?>
    <?php if ($wdIntState === 'error' && $wdIntRaw): ?><div><?php echo wd_h(wd_l('INT_ERROR_OLD')); ?></div><?php endif; ?>
</div>

<dl class="wd-stat-grid">
    <div class="wd-stat">
        <dt><?php echo wd_h(wd_l('ST_INSTALLED')); ?></dt>
        <dd><?php echo wd_h($wdIntCand ? $wdIntCand[0] : wd_installed_version()); ?></dd>
    </div>
    <div class="wd-stat">
        <dt><?php echo wd_h(wd_l('INT_REFERENCE')); ?></dt>
        <dd><?php echo isset($wdIntRef['tag'])
            ? wd_h($wdIntRef['tag']) . ' <span class="wd-dim">(' . wd_h(substr((string) $wdIntRef['commit'], 0, 8)) . ')</span>'
            : wd_h(wd_l('INT_NO_REFERENCE')); ?></dd>
    </div>
    <div class="wd-stat">
        <dt><?php echo wd_h(wd_l('ST_LAST_CHECK')); ?></dt>
        <dd><?php echo wd_ago(isset($wdInt['checked_at']) ? $wdInt['checked_at'] : 0); ?></dd>
    </div>
    <div class="wd-stat">
        <dt><?php echo wd_h(wd_l('ST_NEXT_CHECK')); ?></dt>
        <dd><?php echo !$wdIntOn || !$wdEnabled ? '–' : ($wdIntNext <= $wdNow ? wd_h(wd_l('ST_DUE')) : wd_h(sprintf(wd_l('ST_IN'), wd_span($wdIntNext - $wdNow)))); ?></dd>
    </div>
    <?php if ($wdIntRaw): ?>
    <div class="wd-stat">
        <dt><?php echo wd_h(wd_l('INT_FILES')); ?></dt>
        <dd><?php echo (int) $wdIntRaw['stats']['files']; ?> <span class="wd-dim"><?php echo wd_h(sprintf(wd_l('INT_HASHED'), (int) $wdIntRaw['stats']['hashed'], round($wdIntRaw['stats']['ms'] / 1000, 1)));
            if (!empty($wdIntRaw['stats']['skipped'])) { echo ' ' . wd_h(sprintf(wd_l('INT_SKIPPED'), (int) $wdIntRaw['stats']['skipped'])); } ?></span></dd>
    </div>
    <?php endif; ?>
    <div class="wd-stat<?php echo $wdIntCritN > 0 ? ' is-warn' : ''; ?>">
        <dt><?php echo wd_h(wd_l('INT_OPEN')); ?></dt>
        <dd><?php echo count($wdIntOpenList); ?></dd>
    </div>
</dl>

<?php if ($wdIntOpenList):
    $wdIntSelectable = 0;
    $wdIntMovable    = 0;   // unknown files: these can go to the quarantine
    foreach (array_slice($wdIntOpenList, 0, $wdIntShowMax) as $f) {
        $wdIntSelectable += in_array($f['kind'], $wdIntAcceptable, true) ? 1 : 0;
        $wdIntMovable    += isset($wdIntRaw['extra'][$f['path']]) ? 1 : 0;
    } ?>
<form method="post" action="<?php echo wd_h($wdToolUrl); ?>" id="wd-int-unaccept-form"><?php echo $admin->getFTAN(); ?>
    <input type="hidden" name="wd_action" value="integrity_unaccept">
</form>
<div class="cp-card">
    <div class="cp-card-head"><h2 class="wd-card-title"><i class="fa fa-exclamation-triangle" aria-hidden="true"></i> <?php echo wd_h(wd_l('INT_FINDINGS')); ?></h2></div>
    <form method="post" action="<?php echo wd_h($wdToolUrl); ?>" class="wd-int-accept-form"><?php echo $admin->getFTAN(); ?>
    <input type="hidden" name="wd_action" value="integrity_accept">
    <div class="cp-card-body wd-table-wrap">
        <table class="cp-table wd-int-table">
            <thead><tr>
                <th scope="col" class="wd-int-sel"><?php if ($wdIntSelectable > 0): ?><input type="checkbox" class="wd-int-all" id="wd-int-all" hidden><label for="wd-int-all" class="sr-only"><?php echo wd_h(wd_l('INT_SELECT_ALL')); ?></label><?php endif; ?></th>
                <th scope="col"><?php echo wd_h(wd_l('COL_SEVERITY')); ?></th>
                <th scope="col"><?php echo wd_h(wd_l('INT_COL_FILE')); ?></th>
                <th scope="col"><?php echo wd_h(wd_l('INT_COL_FINDING')); ?></th>
            </tr></thead>
            <tbody>
            <?php foreach (array_slice($wdIntOpenList, 0, $wdIntShowMax) as $i => $f):
                $wdIntRowId = 'wd-int-' . $i; ?>
                <tr>
                    <td class="wd-int-sel"><?php if (in_array($f['kind'], $wdIntAcceptable, true)): ?><input type="checkbox" name="paths[]" value="<?php echo wd_h($f['path']); ?>" id="<?php echo $wdIntRowId; ?>"><label for="<?php echo $wdIntRowId; ?>" class="sr-only"><?php echo wd_h(sprintf(wd_l('INT_SELECT_A11Y'), $f['path'])); ?></label><?php endif; ?></td>
                    <td class="wd-nowrap"><span class="cp-badge cp-badge--<?php echo wd_badge_mod($f['severity']); ?>"><i class="fa <?php echo $wdSevIcon[$f['severity']]; ?>" aria-hidden="true"></i> <?php echo wd_h(wd_l('SEV_' . strtoupper($f['severity']))); ?></span></td>
                    <td class="wd-mono wd-int-path"><?php echo $wdIntPathHtml($f['path']); ?></td>
                    <td class="wd-int-what"><?php echo wd_h(wd_int_kind_label($f));
                        if (!empty($f['addon']) && isset($wdIntRaw['addons'][$f['addon']]) && $f['kind'] !== 'addon_dir') {
                            echo ' <span class="wd-dim">(' . wd_h(sprintf(wd_l('INT_ADDON_VERSION'), $f['addon'], $wdIntRaw['addons'][$f['addon']] !== '' ? $wdIntRaw['addons'][$f['addon']] : '?')) . ')</span>';
                        }
                        if ($f['kind'] === 'changed_again' && isset($wdIntAcc[$f['path']])) {
                            echo '<div class="wd-dim">' . wd_h(sprintf(wd_l('INT_ACC_REASON'), $wdIntAcc[$f['path']]['reason'])) . '</div>';
                        }
                        if (!empty($f['files'])): ?>
                        <details class="wd-int-files"><summary><?php echo wd_h(wd_l('INT_SHOW_FILES')); ?></summary>
                            <ul class="wd-mono"><?php foreach ($f['files'] as $p): ?><li><?php echo $wdIntPathHtml($p); ?></li><?php endforeach; ?></ul>
                        </details>
                        <?php endif;
                        if ($f['kind'] === 'reverted'): ?>
                        <div><button type="submit" form="wd-int-unaccept-form" name="path" value="<?php echo wd_h($f['path']); ?>" class="button toggler"><i class="fa fa-times" aria-hidden="true"></i> <?php echo wd_h(wd_l('INT_UNACCEPT')); ?></button></div>
                        <?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php if (count($wdIntOpenList) > $wdIntShowMax): ?>
        <p class="wd-pad wd-dim"><?php echo wd_h(sprintf(wd_l('INT_MORE_ROWS'), count($wdIntOpenList) - $wdIntShowMax)); ?></p>
        <?php endif; ?>
    </div>
    <?php if ($wdIntSelectable > 0): ?>
    <div class="cp-card-foot wd-int-accept">
        <label for="wd-int-reason"><?php echo wd_h(wd_l('INT_REASON')); ?></label>
        <input type="text" name="reason" id="wd-int-reason" class="wd-int-reason" maxlength="250" required aria-describedby="wd-int-accept-hint">
        <button type="submit" name="wd_action" value="integrity_accept" class="button ico-save"><i class="fa fa-check" aria-hidden="true"></i> <?php echo wd_h(wd_l('INT_ACCEPT_SELECTED')); ?></button>
        <p class="wd-dim" id="wd-int-accept-hint"><?php echo wd_h(wd_l('INT_ACCEPT_HINT')); ?></p>
    </div>
    <?php if ($wdIntMovable > 0): ?>
    <div class="cp-card-foot wd-int-bulk-q">
        <p class="wd-dim" id="wd-int-bq-hint"><?php echo wd_h(wd_l('INT_BQ_HINT')); ?></p>
        <p><input type="checkbox" name="confirm_q" value="1" id="wd-int-bq-confirm" class="wd-int-bq-confirm"> <label for="wd-int-bq-confirm"><?php echo wd_h(wd_l('INT_BQ_CONFIRM')); ?></label></p>
        <button type="submit" name="wd_action" value="integrity_quarantine_bulk" formnovalidate class="button wd-btn-danger wd-int-bq-btn" aria-describedby="wd-int-bq-hint"><i class="fa fa-lock" aria-hidden="true"></i> <?php echo wd_h(wd_l('INT_BQ_BTN')); ?></button>
    </div>
    <?php endif; ?>
    <?php endif; ?>
    </form>
</div>
<?php endif; ?>

<div class="cp-card">
    <div class="cp-card-head"><h2 class="wd-card-title"><i class="fa fa-wrench" aria-hidden="true"></i> <?php echo wd_h(wd_l('INT_OWN')); ?></h2></div>
    <?php if (!$wdIntAcc): ?>
    <div class="cp-card-body"><p class="wd-pad wd-dim"><?php echo wd_h(wd_l('INT_OWN_EMPTY')); ?></p></div>
    <?php else: ?>
    <div class="cp-card-body wd-table-wrap">
        <table class="cp-table wd-int-table">
            <thead><tr>
                <th scope="col"><?php echo wd_h(wd_l('INT_COL_FILE')); ?></th>
                <th scope="col"><?php echo wd_h(wd_l('INT_REASON')); ?></th>
                <th scope="col"><?php echo wd_h(wd_l('INT_COL_BY')); ?></th>
                <th scope="col"><?php echo wd_h(wd_l('COL_STATE')); ?></th>
                <th scope="col"><span class="sr-only"><?php echo wd_h(wd_l('INT_COL_ACTION')); ?></span></th>
            </tr></thead>
            <tbody>
            <?php foreach ($wdIntAcc as $path => $a):
                $st = isset($wdIntFind[$path]) ? $wdIntFind[$path]['kind'] : 'gone';
                // Inside an accepted top-level folder nothing is searched any more.
                if ($st === 'gone' && preg_match('#^([^/]+/)#', $path, $wdM) && $wdM[1] !== $path
                    && isset($wdIntAcc[$wdM[1]]) && $wdIntAcc[$wdM[1]]['kind'] === 'dir') {
                    $st = 'accepted';
                }
                $stMod = array('accepted' => 'live', 'reverted' => 'info', 'changed_again' => 'stop', 'gone' => 'muted');
                $stMod = isset($stMod[$st]) ? $stMod[$st] : 'muted'; ?>
                <tr>
                    <td class="wd-mono wd-int-path"><?php echo $wdIntPathHtml($path); ?></td>
                    <td class="wd-int-what"><?php echo wd_h($a['reason']); ?></td>
                    <td class="wd-nowrap"><?php echo wd_h($a['user']); ?> <span class="wd-dim"><?php echo date(wd_l('DATE_FORMAT'), (int) $a['at']); ?></span></td>
                    <td class="wd-nowrap"><span class="cp-badge cp-badge--<?php echo $stMod; ?>"><?php echo wd_h(wd_l('INT_ACC_' . strtoupper($st))); ?></span></td>
                    <td>
                        <form method="post" action="<?php echo wd_h($wdToolUrl); ?>"><?php echo $admin->getFTAN(); ?>
                            <input type="hidden" name="wd_action" value="integrity_unaccept">
                            <input type="hidden" name="path" value="<?php echo wd_h($path); ?>">
                            <button type="submit" class="wd-icon-btn"><i class="fa fa-trash-o" aria-hidden="true"></i><span class="sr-only"><?php echo wd_h(sprintf(wd_l('INT_UNACCEPT_A11Y'), $path)); ?></span></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</div>

<?php if ($wdIntQuar): ?>
<div class="cp-card">
    <div class="cp-card-head"><h2 class="wd-card-title"><i class="fa fa-lock" aria-hidden="true"></i> <?php echo wd_h(wd_l('INT_Q_TITLE')); ?></h2></div>
    <div class="cp-card-body wd-table-wrap">
        <table class="cp-table wd-int-table">
            <thead><tr>
                <th scope="col"><?php echo wd_h(wd_l('INT_COL_FILE')); ?></th>
                <th scope="col"><?php echo wd_h(wd_l('INT_Q_MOVED')); ?></th>
                <th scope="col"><span class="sr-only"><?php echo wd_h(wd_l('INT_COL_ACTION')); ?></span></th>
            </tr></thead>
            <tbody>
            <?php foreach ($wdIntQuar as $qid => $q): ?>
                <tr>
                    <td class="wd-mono wd-int-path"><a href="<?php echo wd_h($wdToolUrl . '&tab=integrity&qview=' . $qid); ?>" title="<?php echo wd_h(wd_l('INT_PV_OPEN')); ?>"><?php echo wd_h($q['path']); ?></a></td>
                    <td class="wd-int-what"><?php echo wd_h($q['user']); ?> <span class="wd-dim"><?php echo date(wd_l('DATE_FORMAT'), (int) $q['at']); ?></span></td>
                    <td class="wd-nowrap">
                        <form method="post" action="<?php echo wd_h($wdToolUrl); ?>"><?php echo $admin->getFTAN(); ?>
                            <input type="hidden" name="wd_action" value="integrity_restore">
                            <input type="hidden" name="id" value="<?php echo wd_h($qid); ?>">
                            <button type="submit" class="wd-icon-btn"><i class="fa fa-undo" aria-hidden="true"></i><span class="sr-only"><?php echo wd_h(sprintf(wd_l('INT_Q_RESTORE_A11Y'), $q['path'])); ?></span></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <p class="wd-pad wd-dim"><?php echo wd_h(wd_l('INT_Q_LIST_HINT')); ?></p>
    </div>
</div>
<?php endif; ?>

<?php if ($wdIntRaw && (!empty($wdIntRaw['absent']) || !empty($wdIntRaw['absent_files']) || !empty($wdIntRaw['plugins']))): ?>
<div class="cp-card">
    <div class="cp-card-body">
        <?php if (!empty($wdIntRaw['absent'])): ?>
        <details class="wd-pad">
            <summary><?php echo wd_h(sprintf(wd_l('INT_ABSENT'), count($wdIntRaw['absent']))); ?></summary>
            <p class="wd-dim"><?php echo wd_h(wd_l('INT_ABSENT_HINT')); ?></p>
            <ul class="wd-mono"><?php foreach ($wdIntRaw['absent'] as $d): ?><li><?php echo wd_h($d); ?></li><?php endforeach; ?></ul>
        </details>
        <?php endif; ?>
        <?php if (!empty($wdIntRaw['absent_files'])): ?>
        <details class="wd-pad">
            <summary><?php echo wd_h(sprintf(wd_l('INT_ABSENT_FILES'), count($wdIntRaw['absent_files']))); ?></summary>
            <p class="wd-dim"><?php echo wd_h(wd_l('INT_ABSENT_FILES_HINT')); ?></p>
            <ul class="wd-mono"><?php foreach ($wdIntRaw['absent_files'] as $d): ?><li><?php echo wd_h($d); ?></li><?php endforeach; ?></ul>
        </details>
        <?php endif; ?>
        <?php if (!empty($wdIntRaw['plugins'])): ?>
        <details class="wd-pad">
            <summary><?php echo wd_h(sprintf(wd_l('INT_PLUGINS'), count($wdIntRaw['plugins']))); ?></summary>
            <p class="wd-dim"><?php echo wd_h(wd_l('INT_PLUGINS_HINT')); ?></p>
            <ul class="wd-mono"><?php foreach ($wdIntRaw['plugins'] as $d => $n): ?><li><?php echo wd_h($d); ?> <span class="wd-dim">(<?php echo (int) $n; ?>)</span></li><?php endforeach; ?></ul>
        </details>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<div class="cp-card">
    <div class="cp-card-body">
        <p class="wd-pad wd-dim"><?php echo wd_h(sprintf(wd_l('INT_TRUST'), WD_INT_MASTER_ID, wd_int_source())); ?></p>
    </div>
    <div class="cp-buttons-row">
        <form method="post" action="<?php echo wd_h($wdToolUrl); ?>"><?php echo $admin->getFTAN(); ?>
            <input type="hidden" name="wd_action" value="integrity_run">
            <button type="submit" class="button ico-save" data-wd-busy="<?php echo wd_h(wd_l('BUSY_RUN')); ?>"<?php echo $wdIntOn ? '' : ' disabled'; ?>><i class="fa fa-play" aria-hidden="true"></i> <?php echo wd_h(wd_l('INT_BTN_RUN')); ?></button>
        </form>
        <form method="post" action="<?php echo wd_h($wdToolUrl); ?>"><?php echo $admin->getFTAN(); ?>
            <input type="hidden" name="wd_action" value="integrity_run">
            <input type="hidden" name="full" value="1">
            <button type="submit" class="button toggler" data-wd-busy="<?php echo wd_h(wd_l('BUSY_RUN')); ?>"<?php echo $wdIntOn ? '' : ' disabled'; ?>><i class="fa fa-refresh" aria-hidden="true"></i> <?php echo wd_h(wd_l('INT_BTN_FULL')); ?></button>
        </form>
    </div>
</div>
