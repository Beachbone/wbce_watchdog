<?php
/**
 * WBCE Watchdog – admin/tab_satellites.php
 *
 * Tab "Satelliten" (Hub mode only): history strip per satellite over a
 * selectable range, availability, and a detail view per satellite
 * (?sat=ID) with outages, response time and its events.
 * Included by tool.php, which provides all $wd* view variables.
 *
 * @module    wbce_watchdog
 * @version   0.8.0
 * @author    Jürgen Auerbach
 * @license   GNU General Public License
 * @platform  WBCE 1.5+
 */
defined('WB_PATH') or die("This file can't be accessed directly!");

if (!function_exists('wd_sat_pct')) {
    /** Availability as text: two decimals, rounded down (99.999 is not 100). */
    function wd_sat_pct($v)
    {
        if ($v === null) {
            return '–';
        }
        $v = $v >= 99.995 ? '100' : number_format(floor($v * 100) / 100, 2, wd_l('DEC_POINT'), '');
        return $v . ' %';
    }

    function wd_sat_badge($state)
    {
        $meta = wd_sat_state_meta();
        return '<span class="cp-badge cp-badge--' . $meta[$state][0] . '"><i class="fa ' . $meta[$state][1] . '" aria-hidden="true"></i> '
            . wd_h(wd_l($meta[$state][2])) . '</span>';
    }

    /** state => (badge modifier, icon, label key, sort order) */
    function wd_sat_state_meta()
    {
        return array(
            'err' => array('stop',  'fa-times-circle',    'SAT_STATE_ERR', 0),
            'urg' => array('stop',  'fa-bolt',            'SAT_STATE_URG', 1),
            'upd' => array('warn',  'fa-arrow-circle-up', 'SAT_STATE_UPD', 2),
            'new' => array('muted', 'fa-clock-o',         'SAT_STATE_NEW', 3),
            'ok'  => array('live',  'fa-check-circle',    'SAT_STATE_OK',  4),
            'off' => array('muted', 'fa-pause-circle',    'SAT_STATE_OFF', 5),
        );
    }

    /** One line in plain words: why the satellite has this state. */
    function wd_sat_reason(array $sat, $state)
    {
        $d = json_decode((string) $sat['last_data'], true);
        switch ($state) {
            case 'err':
                $since = wd_sat_down_since($sat['id']);
                return $since ? sprintf(wd_l('SAT_WHY_ERR'), wd_sat_when($since)) : wd_l('SAT_STATE_ERR');
            case 'urg':
                return wd_l('SAT_WHY_URG');
            case 'upd':
                $latest = !empty($d['latest_release']) ? $d['latest_release'] : wd_get('st_latest_release');
                return sprintf(wd_l('SAT_WHY_UPD'), $d['wbce_version'], $latest);
            case 'new':
                return wd_l('SAT_WHY_NEW');
            case 'off':
                return wd_l('SAT_WHY_OFF');
        }
        return wd_l('SAT_WHY_OK');
    }

    /** "heute 11:52", "gestern 08:14" or "09.12.2026, 08:14". */
    function wd_sat_when($ts)
    {
        $day = date('Y-m-d', $ts);
        if ($day === date('Y-m-d')) {
            return sprintf(wd_l('SAT_TODAY'), date('H:i', $ts));
        }
        if ($day === date('Y-m-d', strtotime('-1 day'))) {
            return sprintf(wd_l('SAT_YESTERDAY'), date('H:i', $ts));
        }
        return date(wd_l('DATE_DAY'), $ts) . ', ' . date('H:i', $ts);
    }

    /** Label of one bar: its time span. */
    function wd_sat_bar_label($start, $size)
    {
        $end = $start + $size;
        if ($size < 86400) {
            return date(wd_l('DATE_SHORT'), $start) . ' ' . date('H:i', $start) . '–' . date('H:i', $end);
        }
        if ($size === 86400) {
            $wd = explode(',', wd_l('WEEKDAYS'));
            return $wd[(int) date('w', $start)] . ', ' . date(wd_l('DATE_DAY'), $start);
        }
        return date(wd_l('DATE_SHORT'), $start) . '–' . date(wd_l('DATE_DAY'), $end - 1);
    }

    /**
     * One bar. Stacked by share, top to bottom: failed, critical/wake-up,
     * warning, OK - a single failure in 24 polls keeps a minimum height so
     * it never disappears. $cell = array(n, fail, crit, warn) or null.
     */
    function wd_sat_bar($cell, $label)
    {
        if (!$cell || $cell[0] === 0) {
            return '<span class="wd-bk" data-tip="' . wd_h($label . ': ' . wd_l('SAT_TIP_NONE')) . '"></span>';
        }
        list($n, $f, $c, $w) = $cell;
        $tip = $label . ': ' . sprintf(wd_l('SAT_TIP_OK'), $n - $f, $n);
        if ($f) { $tip .= ', ' . sprintf(wd_l('SAT_TIP_FAIL'), $f); }
        if ($c) { $tip .= ', ' . sprintf(wd_l('SAT_TIP_CRIT'), $c); }
        if ($w) { $tip .= ', ' . sprintf(wd_l('SAT_TIP_WARN'), $w); }
        $h = function ($x) use ($n) { return $x ? max(12, round($x / $n * 100, 1)) : 0; };
        $parts = array('f' => $h($f), 'c' => $h($c), 'w' => $h($w));
        $parts['ok'] = max(0, 100 - array_sum($parts));
        $seg = '';
        foreach ($parts as $k => $v) {
            if ($v > 0) {
                $seg .= '<i class="wd-k-' . $k . '" style="flex-grow:' . $v . '"></i>';
            }
        }
        return '<span class="wd-bk" data-tip="' . wd_h($tip) . '">' . $seg . '</span>';
    }

    /** History strip of one satellite + its axis; $cells from wd_sat_history(). */
    function wd_sat_strip($name, array $cells, $rangeKey, $pct, $axis = true)
    {
        $ranges = wd_sat_ranges();
        $r      = $ranges[$rangeKey];
        $start  = wd_sat_range_start($rangeKey);
        $bars   = '';
        for ($i = 0; $i < $r['count']; $i++) {
            $bars .= wd_sat_bar(isset($cells[$i]) ? $cells[$i] : null, wd_sat_bar_label($start + $i * $r['size'], $r['size']));
        }
        $label = sprintf(wd_l('SAT_STRIP_A11Y'), $name, wd_l($r['label']), wd_sat_pct($pct));
        $html = '<div class="wd-strip' . ($r['count'] > 60 ? ' is-dense' : '') . '" data-wd-strip tabindex="0" role="group" aria-label="' . wd_h($label) . '">' . $bars . '</div>';
        if ($axis) {
            $mid = $start + (int) floor($r['count'] / 2) * $r['size'];
            $fmt = $r['size'] < 86400 ? wd_l('DATE_SHORT') . ' H:i' : wd_l('DATE_SHORT');
            $html .= '<div class="wd-axis" aria-hidden="true"><span>' . wd_h(date($fmt, $start)) . '</span><span>' . wd_h(date($fmt, $mid)) . '</span><span>' . wd_h(wd_l('SAT_NOW')) . '</span></div>';
        }
        return $html;
    }

    function wd_sat_range_nav($baseUrl, $current)
    {
        $html = '<nav class="wd-range" aria-label="' . wd_h(wd_l('SAT_RANGE')) . '"><span class="wd-dim">' . wd_h(wd_l('SAT_RANGE')) . '</span>';
        foreach (wd_sat_ranges() as $k => $r) {
            $html .= '<a href="' . wd_h($baseUrl . '&range=' . $k) . '"' . ($k === $current ? ' aria-current="true"' : '') . '>' . wd_h(wd_l($r['label'])) . '</a>';
        }
        return $html . '</nav>';
    }

    function wd_sat_legend()
    {
        $items = array('ok' => 'SAT_LEG_OK', 'w' => 'SAT_LEG_WARN', 'c' => 'SAT_LEG_CRIT', 'f' => 'SAT_LEG_FAIL', 'none' => 'SAT_LEG_NONE');
        $html = '<ul class="wd-legend">';
        foreach ($items as $k => $l) {
            $html .= '<li><i class="wd-sw wd-k-' . $k . '" aria-hidden="true"></i>' . wd_h(wd_l($l)) . '</li>';
        }
        return $html . '</ul>';
    }

    /** "1 Warnung" / "3 Warnungen": $key_ONE for 1, $key otherwise. */
    function wd_sat_n($n, $key)
    {
        return sprintf(wd_l((int) $n === 1 ? $key . '_ONE' : $key), $n);
    }

    function wd_sat_duration($seconds)
    {
        $seconds = max(60, (int) $seconds);
        if ($seconds < 3600) {
            return sprintf(wd_l('DUR_MIN'), (int) round($seconds / 60));
        }
        if ($seconds < 172800) {
            return sprintf(wd_l('DUR_H'), str_replace('.', wd_l('DEC_POINT'), (string) round($seconds / 3600, 1)));
        }
        return wd_sat_n((int) round($seconds / 86400), 'DUR_D');
    }
}

$wdRanges = wd_sat_ranges();
$wdRange  = isset($_GET['range']) && is_string($_GET['range']) && isset($wdRanges[$_GET['range']]) ? $_GET['range'] : '30d';
$wdSatSel = isset($_GET['sat']) ? wd_satellite_by_id((int) $_GET['sat']) : null;
$wdSatTab = $wdToolUrl . '&tab=satellites';
$wdNowTs  = time();

/* ---------------------------------------------------------------------
 * Detail view of one satellite
 * ------------------------------------------------------------------- */
if ($wdSatSel):
    $sat    = $wdSatSel;
    $sid    = (int) $sat['id'];
    $state  = wd_sat_state($sat);
    $data   = json_decode((string) $sat['last_data'], true);
    $hist   = wd_sat_history($wdRange, $sid);
    $avail  = array();
    foreach (array('24h' => 86400, '7d' => 604800, '30d' => 2592000, '90d' => 7776000) as $k => $secs) {
        $avail[$k] = wd_sat_availability($sid, $wdNowTs - $secs);
    }

    $rangePct  = wd_sat_availability($sid, wd_sat_range_start($wdRange));
    $outages   = wd_sat_outages($sid, $wdNowTs - 7776000);
    $outSum    = 0;
    foreach ($outages as $o) { $outSum += ($o['end'] ?: $wdNowTs) - $o['start']; }
    $polls     = wd_sat_recent_polls($sid, 48);
    $okMs      = array();
    foreach ($polls as $p) { if ($p['result'] === 'ok') { $okMs[] = (int) $p['ms']; } }
    sort($okMs);
    $median    = $okMs ? $okMs[(int) floor((count($okMs) - 1) / 2)] : 0;
    $scale     = max(1000, $okMs ? max($okMs) : 0);
    $satEvents = wd_sat_recent_events($sid, 10);
    $interval  = (int) $sat['poll_interval'] > 0 ? (int) $sat['poll_interval'] : (int) wd_get('hub_poll_interval', 3600);
    $intOpts   = wd_interval_options();
    $detailUrl = $wdSatTab . '&sat=' . $sid;
    $wdSevIcon = array('critical' => 'fa-times-circle wd-ico-err', 'warning' => 'fa-exclamation-triangle wd-ico-warn', 'info' => 'fa-info-circle wd-ico-muted');
    ?>
<p class="wd-back"><a href="<?php echo wd_h($wdSatTab . '&range=' . $wdRange); ?>"><i class="fa fa-arrow-left" aria-hidden="true"></i> <?php echo wd_h(wd_l('SAT_BACK')); ?></a></p>

<div class="cp-card">
    <div class="cp-card-head wd-sat-dhead">
        <h2 class="wd-card-title"><i class="fa fa-server" aria-hidden="true"></i> <?php echo wd_h($sat['name']); ?></h2>
        <?php echo wd_sat_badge($state); ?>
    </div>
    <div class="cp-card-body wd-pad">
        <p class="wd-sat-reason"><?php echo wd_h(wd_sat_reason($sat, $state)); ?></p>
        <?php if ($state === 'err' && $sat['last_error'] !== ''): ?>
        <p><code class="wd-code wd-code-err"><?php echo wd_h($sat['last_error']); ?></code></p>
        <?php endif; ?>
        <dl class="wd-meta">
            <dt><?php echo wd_h(wd_l('F_SAT_URL')); ?></dt><dd class="wd-mono"><?php echo wd_h($sat['url']); ?></dd>
            <dt><?php echo wd_h(wd_l('SAT_VERSIONS')); ?></dt>
            <dd><?php echo !empty($data['wbce_version']) ? wd_h('WBCE ' . $data['wbce_version'] . (!empty($data['php_version']) ? ' · PHP ' . $data['php_version'] : '')) : '–'; ?></dd>
            <dt><?php echo wd_h(wd_l('F_SAT_POLL_OVERRIDE')); ?></dt>
            <dd><?php echo wd_h(isset($intOpts[$interval]) ? wd_l($intOpts[$interval]) : wd_span($interval)); ?><?php echo (int) $sat['poll_interval'] > 0 ? '' : ' <span class="wd-dim">' . wd_h(wd_l('F_SAT_POLL_GLOBAL')) . '</span>'; ?></dd>
            <dt><?php echo wd_h(wd_l('SAT_LAST_POLL')); ?></dt><dd><?php echo wd_ago($sat['last_polled']); ?></dd>
        </dl>
    </div>
    <div class="cp-buttons-row">
        <form method="post" action="<?php echo wd_h($wdToolUrl); ?>"><?php echo $admin->getFTAN(); ?>
            <input type="hidden" name="wd_action" value="hub_poll_one">
            <input type="hidden" name="sat_id" value="<?php echo $sid; ?>">
            <input type="hidden" name="range" value="<?php echo wd_h($wdRange); ?>">
            <button type="submit" class="button ico-save" data-wd-busy="<?php echo wd_h(wd_l('BUSY_POLL')); ?>"><i class="fa fa-refresh" aria-hidden="true"></i> <?php echo wd_h(wd_l('BTN_POLL_ONE')); ?></button>
        </form>
        <?php $wdLogin = wd_sat_backend_url($sat); if ($wdLogin !== ''): ?><a class="button toggler" href="<?php echo wd_h($wdLogin); ?>" target="_blank" rel="noopener noreferrer"><i class="fa fa-sign-in" aria-hidden="true"></i> <?php echo wd_h(wd_l('BTN_SAT_LOGIN')); ?><span class="sr-only"> <?php echo wd_h('(' . wd_l('A11Y_NEW_WINDOW') . ')'); ?></span></a><?php endif; ?>
        <a class="button toggler" href="<?php echo wd_h($wdToolUrl . '&tab=federation#wd-sat-' . $sid); ?>"><i class="fa fa-pencil" aria-hidden="true"></i> <?php echo wd_h(wd_l('BTN_EDIT_SAT')); ?></a>
    </div>
</div>

<dl class="wd-stat-grid">
    <?php foreach (array('24h' => 'SAT_AV_24H', '7d' => 'SAT_AV_7D', '30d' => 'SAT_AV_30D', '90d' => 'SAT_AV_90D') as $k => $l): ?>
    <div class="wd-stat<?php echo $avail[$k] !== null && $avail[$k] < 98 ? ' is-warn' : ''; ?>"><dt><?php echo wd_h(wd_l($l)); ?></dt><dd><?php echo wd_h(wd_sat_pct($avail[$k])); ?></dd></div>
    <?php endforeach; ?>
    <div class="wd-stat"><dt><?php echo wd_h(wd_l('SAT_OUTAGES_90')); ?></dt>
        <dd><?php echo count($outages); ?><?php if ($outages): ?> <span class="wd-dim"><?php echo wd_h(sprintf(wd_l('SAT_OUTAGES_SUM'), wd_sat_duration($outSum))); ?></span><?php endif; ?></dd></div>
</dl>

<div class="cp-card">
    <div class="cp-card-head"><h2 class="wd-card-title"><i class="fa fa-bar-chart" aria-hidden="true"></i> <?php echo wd_h(wd_l('SAT_HISTORY')); ?></h2></div>
    <div class="cp-card-body wd-pad">
        <div class="wd-toolbar"><?php echo wd_sat_range_nav($detailUrl, $wdRange); ?>
            <span class="wd-dim"><?php echo wd_h(sprintf(wd_l('SAT_AV_RANGE'), wd_sat_pct($rangePct))); ?></span></div>
        <?php echo wd_sat_strip($sat['name'], isset($hist[$sid]) ? $hist[$sid] : array(), $wdRange, $rangePct); ?>
        <?php echo wd_sat_legend(); ?>
    </div>
</div>

    <div class="cp-card">
        <div class="cp-card-head"><h2 class="wd-card-title"><i class="fa fa-chain-broken" aria-hidden="true"></i> <?php echo wd_h(wd_l('SAT_OUTAGES')); ?></h2></div>
        <?php if (!$polls): ?>
        <div class="cp-card-body wd-pad"><p class="wd-dim"><?php echo wd_h(wd_l('SAT_NO_DATA')); ?></p></div>
        <?php elseif (!$outages): ?>
        <div class="cp-card-body wd-empty"><i class="fa fa-check-circle wd-ico-ok" aria-hidden="true"></i><div class="wd-empty-title"><?php echo wd_h(wd_l('SAT_NO_OUTAGES')); ?></div></div>
        <?php else: ?>
        <div class="cp-card-body wd-table-wrap">
            <table class="cp-table">
                <thead><tr><th scope="col"><?php echo wd_h(wd_l('SAT_COL_START')); ?></th><th scope="col"><?php echo wd_h(wd_l('SAT_COL_DURATION')); ?></th><th scope="col"><?php echo wd_h(wd_l('SAT_COL_CAUSE')); ?></th></tr></thead>
                <tbody>
                <?php foreach (array_slice($outages, 0, 10) as $o): ?>
                    <tr>
                        <td class="wd-nowrap"><?php echo wd_h(wd_sat_when($o['start'])); ?></td>
                        <td><?php echo $o['end'] ? wd_h(wd_sat_duration($o['end'] - $o['start'])) : '<span class="cp-badge cp-badge--stop">' . wd_h(sprintf(wd_l('SAT_ONGOING'), wd_sat_duration($wdNowTs - $o['start']))) . '</span>'; ?>
                            <div class="wd-dim"><?php echo wd_h(wd_sat_n($o['polls'], 'SAT_FAILED_POLLS')); ?></div></td>
                        <td class="wd-mono wd-cause"><?php echo wd_h($o['error']); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if (count($outages) > 10): ?><div class="cp-card-body wd-pad wd-dim"><?php echo wd_h(sprintf(wd_l('SAT_OUTAGES_MORE'), count($outages) - 10)); ?></div><?php endif; ?>
        <?php endif; ?>
    </div>

    <div class="cp-card">
        <div class="cp-card-head"><h2 class="wd-card-title"><i class="fa fa-tachometer" aria-hidden="true"></i> <?php echo wd_h(wd_l('SAT_RESPONSE')); ?></h2></div>
        <div class="cp-card-body wd-pad">
        <?php if (!$polls): ?>
            <p class="wd-dim"><?php echo wd_h(wd_l('SAT_NO_DATA')); ?></p>
        <?php else: ?>
            <div class="wd-rt" role="img" aria-label="<?php echo wd_h(sprintf(wd_l('SAT_RESPONSE_A11Y'), count($polls), $median, count($polls) - count($okMs))); ?>">
            <?php foreach ($polls as $p):
                $fail = $p['result'] !== 'ok';
                $hgt  = $fail ? 100 : max(3, round((int) $p['ms'] / $scale * 100)); ?>
                <span class="<?php echo $fail ? 'wd-k-f' : 'wd-rt-ok'; ?>" style="height:<?php echo $hgt; ?>%" data-tip="<?php echo wd_h(wd_sat_when((int) $p['polled_at']) . ': ' . ($fail ? $p['error'] : $p['ms'] . ' ms')); ?>"></span>
            <?php endforeach; ?>
            </div>
            <div class="wd-axis" aria-hidden="true"><span><?php echo wd_h(wd_sat_when((int) $polls[0]['polled_at'])); ?></span><span><?php echo wd_h(wd_l('SAT_NOW')); ?></span></div>
            <p class="wd-dim"><?php echo wd_h(sprintf(wd_l('SAT_RESPONSE_SUM'), count($polls), $median)); ?></p>
        <?php endif; ?>
        </div>
    </div>

<div class="cp-card">
    <div class="cp-card-head"><h2 class="wd-card-title"><i class="fa fa-list-alt" aria-hidden="true"></i> <?php echo wd_h(wd_l('SAT_EVENTS')); ?></h2></div>
    <?php if (!$satEvents): ?>
    <div class="cp-card-body wd-empty"><div class="wd-empty-title"><?php echo wd_h(wd_l('SAT_NO_EVENTS')); ?></div></div>
    <?php else: ?>
    <div class="cp-card-body wd-table-wrap">
        <table class="cp-table">
            <thead><tr><th scope="col"><?php echo wd_h(wd_l('COL_TIME')); ?></th><th scope="col"><?php echo wd_h(wd_l('COL_SEVERITY')); ?></th><th scope="col"><?php echo wd_h(wd_l('COL_EVENT')); ?></th></tr></thead>
            <tbody>
            <?php foreach ($satEvents as $e):
                $sev = isset($wdSevIcon[$e['severity']]) ? $e['severity'] : 'info'; ?>
                <tr>
                    <td class="wd-nowrap"><?php echo wd_h(wd_sat_when((int) $e['created'])); ?></td>
                    <td><span class="cp-badge cp-badge--<?php echo wd_badge_mod($sev); ?>"><i class="fa <?php echo $wdSevIcon[$sev]; ?>" aria-hidden="true"></i> <?php echo wd_h(wd_l('SEV_' . strtoupper($sev))); ?></span></td>
                    <td><?php echo wd_h(preg_replace('/^\[[^\]]*\]\s*/', '', $e['title'])); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</div>
<div class="sr-only" aria-live="polite" data-wd-strip-live></div>
<?php
    return;
endif;

/* ---------------------------------------------------------------------
 * Overview
 * ------------------------------------------------------------------- */
$wdMeta  = wd_sat_state_meta();
$wdRows  = array();
$wdCount = array_fill_keys(array_keys($wdMeta), 0);
foreach ($wdSatellites as $sat) {
    $st = wd_sat_state($sat);
    $wdCount[$st]++;
    $wdRows[] = array('sat' => $sat, 'state' => $st);
}
usort($wdRows, function ($a, $b) use ($wdMeta) {
    $d = $wdMeta[$a['state']][3] - $wdMeta[$b['state']][3];
    return $d !== 0 ? $d : strcasecmp($a['sat']['name'], $b['sat']['name']);
});
$wdHist  = wd_sat_history($wdRange);
$wdStart = wd_sat_range_start($wdRange);
$wdTotal = count($wdRows);
?>
<?php if (!$wdTotal): ?>
<div class="cp-card">
    <div class="cp-card-body wd-empty">
        <i class="fa fa-server" aria-hidden="true"></i>
        <div class="wd-empty-title"><?php echo wd_h(wd_l('SAT_EMPTY')); ?></div>
        <div><a href="<?php echo wd_h($wdToolUrl . '&tab=federation'); ?>"><?php echo wd_h(wd_l('SAT_EMPTY_LINK')); ?></a></div>
    </div>
</div>
<?php return; endif; ?>

<div class="wd-sat-summary">
    <div class="wd-mix" role="img" aria-label="<?php
        $wdParts = array();
        foreach ($wdCount as $st => $n) { if ($n) { $wdParts[] = $n . ' ' . wd_l($wdMeta[$st][2]); } }
        echo wd_h(sprintf(wd_l('SAT_MIX_A11Y'), $wdTotal, implode(', ', $wdParts))); ?>">
        <?php foreach ($wdCount as $st => $n): if ($n): ?><i class="wd-mix-<?php echo $st; ?>" style="flex-grow:<?php echo $n; ?>"></i><?php endif; endforeach; ?>
    </div>
    <ul class="wd-legend" aria-hidden="true">
        <?php foreach ($wdCount as $st => $n): if ($n): ?><li><i class="wd-sw wd-mix-<?php echo $st; ?>"></i><b><?php echo $n; ?></b> <?php echo wd_h(wd_l($wdMeta[$st][2])); ?></li><?php endif; endforeach; ?>
    </ul>
</div>

<div class="wd-toolbar">
    <?php echo wd_sat_range_nav($wdSatTab, $wdRange); ?>
    <form method="post" action="<?php echo wd_h($wdToolUrl); ?>"><?php echo $admin->getFTAN(); ?>
        <input type="hidden" name="wd_action" value="hub_poll_now">
        <input type="hidden" name="return_tab" value="satellites">
        <button type="submit" class="button ico-save" data-wd-busy="<?php echo wd_h(wd_l('BUSY_POLL')); ?>"><i class="fa fa-refresh" aria-hidden="true"></i> <?php echo wd_h(wd_l('BTN_POLL_ALL')); ?></button>
    </form>
</div>

<div class="cp-card wd-hist">
    <div class="wd-hist-row wd-hist-head" aria-hidden="true">
        <span><?php echo wd_h(wd_l('SAT_COL_SAT')); ?></span>
        <span><?php echo wd_h(sprintf(wd_l('SAT_COL_HISTORY'), wd_l($wdRanges[$wdRange]['label']))); ?></span>
        <span><?php echo wd_h(wd_l('SAT_COL_AVAIL')); ?></span>
    </div>
    <ul class="wd-hist-list">
    <?php foreach ($wdRows as $row):
        $sat = $row['sat'];
        $sid = (int) $sat['id'];
        $pct = wd_sat_availability($sid, $wdStart);
        $ev  = wd_sat_event_counts($sid, $wdStart); ?>
        <li class="wd-hist-row<?php echo $row['state'] === 'off' ? ' is-off' : ''; ?>">
            <div class="wd-hist-name">
                <a href="<?php echo wd_h($wdSatTab . '&sat=' . $sid . '&range=' . $wdRange); ?>"><?php echo wd_h($sat['name']); ?></a>
                <span class="wd-mono"><?php echo wd_h(preg_replace('#^https?://([^/]+).*$#i', '$1', $sat['url'])); ?></span>
                <?php $wdLogin = wd_sat_backend_url($sat); if ($wdLogin !== ''): ?><a class="wd-sat-login" href="<?php echo wd_h($wdLogin); ?>" target="_blank" rel="noopener noreferrer"><i class="fa fa-sign-in" aria-hidden="true"></i> <?php echo wd_h(wd_l('SAT_LOGIN_SHORT')); ?><span class="sr-only"> <?php echo wd_h(sprintf(wd_l('SAT_LOGIN_A11Y'), $sat['name'])); ?></span></a><?php endif; ?>
                <span><?php echo wd_sat_badge($row['state']); ?></span>
            </div>
            <div class="wd-hist-strip">
                <?php echo wd_sat_strip($sat['name'], isset($wdHist[$sid]) ? $wdHist[$sid] : array(), $wdRange, $pct, false); ?>
                <div class="wd-hist-why"><?php echo wd_h(wd_sat_reason($sat, $row['state'])); ?>
                    <?php foreach (array('critical' => 'stop', 'warning' => 'warn') as $sev => $mod): if (!empty($ev[$sev])): ?>
                        <span class="cp-badge cp-badge--<?php echo $mod; ?>"><?php echo wd_h(wd_sat_n($ev[$sev], 'SAT_EV_' . strtoupper($sev))); ?></span>
                    <?php endif; endforeach; ?>
                </div>
            </div>
            <div class="wd-hist-pct"><b><?php echo wd_h(wd_sat_pct($pct)); ?></b><span class="wd-dim"><?php echo wd_h(wd_l($wdRanges[$wdRange]['label'])); ?></span></div>
        </li>
    <?php endforeach; ?>
    </ul>
</div>
<?php echo wd_sat_legend(); ?>
<p class="wd-dim wd-hist-note"><?php echo wd_h(wd_l('SAT_HIST_NOTE')); ?></p>
<div class="sr-only" aria-live="polite" data-wd-strip-live></div>
