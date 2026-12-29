<?php
/**
 * WBCE Watchdog – tool.php
 *
 * Admin tool UI. Included by admin/admintools/tool.php which provides
 * $admin, prints header/footer and buffers the output – so: no own
 * new admin(), no print_footer(), redirects via wd_tool_redirect().
 *
 * @module    wbce_watchdog
 * @version   0.9.0
 * @author    Jürgen Auerbach
 * @license   GNU General Public License
 * @platform  WBCE 1.5+
 */
defined('WB_PATH') or die("This file can't be accessed directly!");
// NOTE: do NOT define WB_OPF_BE_OFF here "just in case" - it disables the
// *entire* backend output filter chain, including the one that injects
// backend.css/backend.js into <head> (confirmed via live testing: with it
// set, modules/wbce_watchdog/backend.css never made it into the page).
// Only set it if FTAN hidden inputs are actually observed being stripped.

require_once __DIR__ . '/functions.php';
wd_load_lang();

if (!isset($admin) || !is_object($admin) || !$admin->isAdmin()) {
    echo '<section class="cp-main wbce_watchdog-tool"><div class="cp-pane-inlay"><div class="alertbox_error" role="alert">' . htmlspecialchars(wd_l('NO_ACCESS'), ENT_QUOTES, 'UTF-8') . '</div></div></section>';
    return;
}

$wdToolUrl = ADMIN_URL . '/admintools/tool.php?tool=' . WD_MODULE_DIR;

/* ---------------------------------------------------------------------
 * Helpers (guarded – tool.php may be included more than once per request)
 * ------------------------------------------------------------------- */

if (!function_exists('wd_tool_redirect')) {
    function wd_tool_redirect($url)
    {
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        header('Location: ' . $url);
        exit;
    }

    /** Tab to return to after "poll all" (the button exists on two tabs). */
    function wd_tool_return_tab()
    {
        return isset($_POST['return_tab']) && $_POST['return_tab'] === 'satellites' ? 'satellites' : 'federation';
    }

    /** Keeps the chosen history range across the redirect. */
    function wd_tool_range_param()
    {
        $r = isset($_POST['range']) ? (string) $_POST['range'] : '';
        return array_key_exists($r, wd_sat_ranges()) ? '&range=' . $r : '';
    }

    function wd_h($s)
    {
        return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    }

    function wd_span($seconds)
    {
        $seconds = abs((int) $seconds);
        if ($seconds < 3600) {
            return max(1, (int) round($seconds / 60)) . ' ' . wd_l('U_MIN');
        }
        if ($seconds < 86400) {
            return round($seconds / 3600, 1) . ' ' . wd_l('U_H');
        }
        return round($seconds / 86400, 1) . ' ' . wd_l('U_D');
    }

    function wd_ago($ts)
    {
        $ts = (int) $ts;
        if ($ts <= 0) {
            return wd_l('ST_NEVER');
        }
        return sprintf(wd_l('ST_AGO'), wd_span(time() - $ts)) . ' <span class="wd-dim">(' . date(wd_l('DATE_FORMAT'), $ts) . ')</span>';
    }

    function wd_opt($value, $current, $label)
    {
        return '<option value="' . wd_h($value) . '"' . ((string) $value === (string) $current ? ' selected' : '') . '>' . wd_h($label) . '</option>';
    }

    /**
     * Core switch (cp_chrome.css: input[switch="bool"] + label). The label
     * carries the accessible name as screen-reader text.
     */
    function wd_switch($name, $id, $checked, $label)
    {
        return '<input type="checkbox" switch="bool" name="' . wd_h($name) . '" id="' . wd_h($id) . '" value="1"' . ($checked ? ' checked' : '') . '>'
            . '<label for="' . wd_h($id) . '"><span class="sr-only">' . wd_h($label) . '</span></label>';
    }

    /**
     * One cp-setting-row: name column with a <label for>, value column with
     * the control and an optional hint (linked via aria-describedby by the caller).
     */
    function wd_row($label, $forId, $control, $hint = '')
    {
        return '<div class="cp-setting-row">'
            . '<div class="cp-setting-name">' . ($forId !== '' ? '<label for="' . wd_h($forId) . '">' . wd_h($label) . '</label>' : wd_h($label)) . '</div>'
            . '<div class="cp-setting-value">' . $control
            . ($hint !== '' ? '<div class="cp-setting-hint"' . ($forId !== '' ? ' id="' . wd_h($forId) . '-hint"' : '') . '>' . wd_h($hint) . '</div>' : '')
            . '</div></div>';
    }

    /**
     * Collapsible cp-card. The head holds two separate controls side by side:
     * a disclosure button (aria-expanded/aria-controls) and the section's
     * on/off switch - never nested, so both stay reachable by keyboard and
     * screen reader. Without JS every section is open (body not hidden);
     * backend.js collapses them on load.
     */
    function wd_accordion_start($name, $checked, $title, $hint, $open = false)
    {
        $id = 'wd-acc-' . preg_replace('/[^a-z0-9_]/', '', $name);
        return '<div class="cp-card wd-acc' . ($open ? ' is-open' : '') . '" data-wd-acc>'
            . '<div class="cp-card-head">'
            . '<button type="button" class="wd-acc-toggle" aria-expanded="true" aria-controls="' . $id . '-body">'
            . '<i class="fa fa-chevron-right wd-acc-chevron" aria-hidden="true"></i>'
            . '<span class="wd-acc-text"><span class="wd-acc-title">' . wd_h($title) . '</span>'
            . ($hint !== '' ? '<span class="wd-acc-hint">' . wd_h($hint) . '</span>' : '') . '</span>'
            . '</button>'
            . '<span class="wd-acc-switch">' . wd_switch($name, $id . '-on', $checked, sprintf(wd_l('A11Y_ENABLE'), $title)) . '</span>'
            . '</div>'
            . '<div class="cp-card-body wd-acc-body" id="' . $id . '-body">';
    }

    function wd_accordion_end()
    {
        return '</div></div>';
    }

    function wd_feed_row($i, $label, $url, $enabled)
    {
        $n = (int) $i;
        return '<div class="wd-feed-row">'
            . wd_switch('feed_enabled[' . $n . ']', 'wd-feed-on-' . $n, $enabled, wd_l('F_FEED_ACTIVE'))
            . '<input type="text" name="feed_label[' . $n . ']" value="' . wd_h($label) . '" placeholder="' . wd_h(wd_l('F_FEED_LABEL')) . '" aria-label="' . wd_h(wd_l('F_FEED_LABEL')) . '" class="wd-feed-label">'
            . '<input type="text" inputmode="url" name="feed_url[' . $n . ']" value="' . wd_h($url) . '" placeholder="' . wd_h(wd_l('F_FEED_URL')) . '" aria-label="' . wd_h(wd_l('F_FEED_URL')) . '" class="wd-feed-url">'
            . '<button type="button" class="wd-icon-btn" onclick="wdRemoveRow(this)"><i class="fa fa-trash-o" aria-hidden="true"></i><span class="sr-only">' . wd_h(wd_l('F_FEED_REMOVE')) . '</span></button>'
            . '</div>';
    }

    /** Severity class of wd_run_row() / event → cp-badge modifier + icon colour class. */
    function wd_badge_mod($class)
    {
        $map = array('ok' => 'live', 'warn' => 'warn', 'warning' => 'warn', 'err' => 'stop', 'critical' => 'stop', 'info' => 'info');
        return isset($map[$class]) ? $map[$class] : 'muted';
    }

    /**
     * Turns one raw wd_run() log entry (e.g. "update available: 1.6.8
     * (installed 1.5.4)") into a translated, severity-classified row for the
     * Status tab. Unrecognized/edge-case text (HTTP errors etc.) is shown
     * verbatim as-is - it's diagnostic detail an admin needs untranslated.
     */
    function wd_run_row($key, $raw)
    {
        $labels = array(
            'update' => 'F_CHK_UPDATE', 'feeds' => 'F_CHK_FEEDS', 'errorlog' => 'F_CHK_ERRORLOG',
            'users' => 'F_CHK_USERS', 'notify_critical' => 'ST_ROW_NOTIFY_CRITICAL',
            'notify' => 'ST_ROW_NOTIFY', 'federation' => 'SEC_FEDERATION', 'integrity' => 'F_CHK_INTEGRITY',
        );
        $row = array(
            'label' => wd_l(isset($labels[$key]) ? $labels[$key] : $key),
            'text'  => $raw,
            'class' => 'ok',
            'icon'  => 'fa-check-circle',
        );

        if ($raw === 'disabled') {
            $row['text'] = wd_l('RUN_DISABLED');
            $row['class'] = 'muted';
            $row['icon'] = 'fa-minus-circle';
            return $row;
        }
        if (strpos($raw, 'EXCEPTION ') === 0) {
            $row['text'] = sprintf(wd_l('RUN_EXCEPTION'), substr($raw, 10));
            $row['class'] = 'err';
            $row['icon'] = 'fa-times-circle';
            return $row;
        }

        switch ($key) {
            case 'update':
                if (preg_match('/^up to date \((.+)\)$/', $raw, $m)) {
                    $row['text'] = sprintf(wd_l('RUN_UPDATE_OK'), $m[1]);
                } elseif (preg_match('/^update available: (\S+) \(installed (.+)\)$/', $raw, $m)) {
                    $row['text'] = sprintf(wd_l('RUN_UPDATE_AVAILABLE'), $m[1], $m[2]);
                    $row['class'] = 'warn';
                    $row['icon'] = 'fa-arrow-circle-up';
                } else {
                    $row['class'] = 'err';
                    $row['icon'] = 'fa-times-circle';
                }
                break;
            case 'feeds':
                if (preg_match('/^ok \((\d+) new\)$/', $raw, $m)) {
                    $n = (int) $m[1];
                    $row['text'] = $n > 0 ? sprintf(wd_l('RUN_FEEDS_N'), $n) : wd_l('RUN_FEEDS_NONE');
                } else {
                    $row['class'] = 'warn';
                    $row['icon'] = 'fa-exclamation-triangle';
                }
                break;
            case 'errorlog':
                if ($raw === 'no new lines') {
                    $row['text'] = wd_l('RUN_ERRORLOG_NONE');
                } elseif ($raw === 'baseline') {
                    $row['text'] = wd_l('RUN_BASELINE');
                } elseif (preg_match('/^(\d+) new, (\d+) relevant$/', $raw, $m)) {
                    $rel = (int) $m[2];
                    $row['text'] = sprintf(wd_l('RUN_ERRORLOG_FOUND'), (int) $m[1], $rel);
                    if ($rel > 0) {
                        $row['class'] = 'warn';
                        $row['icon'] = 'fa-exclamation-triangle';
                    }
                } elseif ($raw === 'errorlogger log not found') {
                    $row['text'] = wd_l('RUN_ERRORLOG_NOTFOUND');
                    $row['class'] = 'muted';
                    $row['icon'] = 'fa-minus-circle';
                } else {
                    $row['class'] = 'err';
                    $row['icon'] = 'fa-times-circle';
                }
                break;
            case 'users':
                if ($raw === 'baseline') {
                    $row['text'] = wd_l('RUN_BASELINE');
                } elseif (preg_match('/^(\d+) changes$/', $raw, $m)) {
                    $n = (int) $m[1];
                    $row['text'] = sprintf(wd_l('RUN_USERS_N'), $n);
                    if ($n > 0) {
                        $row['class'] = 'warn';
                        $row['icon'] = 'fa-exclamation-triangle';
                    }
                }
                break;
            case 'notify_critical':
            case 'notify':
                if (preg_match('/^sent (\d+)$/', $raw, $m)) {
                    $row['text'] = sprintf(wd_l('RUN_NOTIFY_SENT'), (int) $m[1]);
                } elseif (preg_match('/^waiting \((\d+) pending\)$/', $raw, $m)) {
                    $row['text'] = sprintf(wd_l('RUN_NOTIFY_WAITING'), (int) $m[1]);
                    $row['class'] = 'muted';
                    $row['icon'] = 'fa-clock-o';
                } elseif ($raw === 'suppressed (satellite mode)') {
                    $row['text'] = wd_l('RUN_NOTIFY_SUPPRESSED');
                    $row['class'] = 'muted';
                    $row['icon'] = 'fa-minus-circle';
                } elseif ($raw === 'no channel configured') {
                    $row['text'] = wd_l('RUN_NOTIFY_NO_CHANNEL');
                    $row['class'] = 'muted';
                    $row['icon'] = 'fa-minus-circle';
                } else {
                    $row['class'] = 'err';
                    $row['icon'] = 'fa-times-circle';
                }
                break;
            case 'integrity':
                if (preg_match('/^ok \((\d+) files\)$/', $raw, $m)) {
                    $row['text'] = sprintf(wd_l('RUN_INT_OK'), (int) $m[1]);
                } elseif (preg_match('/^(\d+) findings \((\d+) critical\)$/', $raw, $m)) {
                    $row['text'] = sprintf(wd_l('RUN_INT_FINDINGS'), (int) $m[1], (int) $m[2]);
                    // Critical findings, not a failed check: "Kritisch", not "Fehler".
                    $row['class'] = (int) $m[2] > 0 ? 'critical' : 'warn';
                    $row['icon'] = (int) $m[2] > 0 ? 'fa-times-circle' : 'fa-exclamation-triangle';
                } elseif ($raw === 'not due') {
                    $row['text'] = wd_l('RUN_INT_NOT_DUE');
                    $row['class'] = 'muted';
                    $row['icon'] = 'fa-clock-o';
                } elseif (preg_match('/^unsigned \((.*)\)$/', $raw, $m)) {
                    $row['text'] = sprintf(wd_l('RUN_INT_UNSIGNED'), $m[1]);
                    $row['class'] = 'muted';
                    $row['icon'] = 'fa-minus-circle';
                } elseif ($raw === 'no sodium') {
                    $row['text'] = wd_l('RUN_INT_NO_SODIUM');
                    $row['class'] = 'warn';
                    $row['icon'] = 'fa-exclamation-triangle';
                } else {
                    $row['text'] = strpos($raw, 'error: ') === 0 ? sprintf(wd_l('RUN_INT_ERROR'), substr($raw, 7)) : $raw;
                    $row['class'] = 'err';
                    $row['icon'] = 'fa-times-circle';
                }
                break;
            case 'federation':
                if (preg_match('/^(\d+) polled \((\d+) ok, (\d+) failed, (\d+) events\)$/', $raw, $m)) {
                    $row['text'] = sprintf(wd_l('RUN_FEDERATION'), (int) $m[1], (int) $m[2], (int) $m[3], (int) $m[4]);
                    if ((int) $m[3] > 0) {
                        $row['class'] = 'warn';
                        $row['icon'] = 'fa-exclamation-triangle';
                    } elseif ((int) $m[1] === 0) {
                        $row['class'] = 'muted';
                        $row['icon'] = 'fa-minus-circle';
                    }
                } else {
                    $row['class'] = 'err';
                    $row['icon'] = 'fa-times-circle';
                }
                break;
        }
        return $row;
    }

    /**
     * Validates + stores the general/checks/notification form (Status+Einstellungen
     * tab). Kept separate from wd_tool_save_federation() so saving one never
     * touches - and can never accidentally reset - the other's fields.
     * Returns a list of warnings.
     */
    function wd_tool_save_general(array $p)
    {
        $warn = array();
        $on = function ($k) use ($p) { return !empty($p[$k]) ? '1' : '0'; };
        $intervals = array_keys(wd_interval_options());

        wd_set('enabled', $on('enabled'));
        $ci = isset($p['check_interval']) ? (int) $p['check_interval'] : 3600;
        wd_set('check_interval', in_array($ci, $intervals, true) ? $ci : 3600);
        $ni = isset($p['notify_interval']) ? (int) $p['notify_interval'] : 86400;
        wd_set('notify_interval', in_array($ni, array_merge(array(0), $intervals), true) ? $ni : 86400);

        wd_set('chk_update', $on('chk_update'));
        wd_set('update_remind_days', max(0, min(365, isset($p['update_remind_days']) ? (int) $p['update_remind_days'] : 0)));

        wd_set('chk_feeds', $on('chk_feeds'));
        $feeds  = array();
        $urls   = isset($p['feed_url']) && is_array($p['feed_url']) ? $p['feed_url'] : array();
        $labels = isset($p['feed_label']) && is_array($p['feed_label']) ? $p['feed_label'] : array();
        $en     = isset($p['feed_enabled']) && is_array($p['feed_enabled']) ? $p['feed_enabled'] : array();
        foreach ($urls as $i => $url) {
            $url = trim((string) $url);
            if ($url === '') {
                continue;
            }
            if (!wd_is_valid_url($url)) {
                $warn[] = sprintf(wd_l('W_BAD_FEED_URL'), $url);
                continue;
            }
            $feeds[] = array(
                'label'   => wd_cut(isset($labels[$i]) ? $labels[$i] : '', 100),
                'url'     => wd_cut($url, 255),
                'enabled' => isset($en[$i]) ? 1 : 0,
            );
        }
        wd_set('feeds', json_encode($feeds));

        wd_set('chk_errorlog', $on('chk_errorlog'));
        $levels = isset($p['errorlog_levels']) && is_array($p['errorlog_levels']) ? $p['errorlog_levels'] : array();
        wd_set('errorlog_levels', json_encode(array_values(array_intersect(wd_errorlog_levels_all(), $levels))));

        wd_set('chk_users', $on('chk_users'));
        $groups = isset($p['critical_groups']) && is_array($p['critical_groups']) ? array_map('intval', $p['critical_groups']) : array();
        wd_set('critical_groups', json_encode(array_values(array_unique(array_filter($groups)))));

        wd_set('ntfy_enabled', $on('ntfy_enabled'));
        $server = isset($p['ntfy_server']) ? trim($p['ntfy_server']) : '';
        if ($server === '') {
            $server = 'https://ntfy.sh';
        } elseif (!wd_is_valid_url($server)) {
            $warn[] = wd_l('W_BAD_NTFY_SERVER');
            $server = 'https://ntfy.sh';
        }
        wd_set('ntfy_server', rtrim($server, '/'));
        $topic = isset($p['ntfy_topic']) ? trim($p['ntfy_topic']) : '';
        if ($topic !== '' && !preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $topic)) {
            $warn[] = wd_l('W_BAD_NTFY_TOPIC');
            $topic = '';
        }
        wd_set('ntfy_topic', $topic);
        wd_set('ntfy_token', isset($p['ntfy_token']) ? trim($p['ntfy_token']) : '');

        wd_set('mail_enabled', $on('mail_enabled'));
        $mail = isset($p['mail_to']) ? trim($p['mail_to']) : '';
        if ($mail !== '' && filter_var($mail, FILTER_VALIDATE_EMAIL) === false) {
            $warn[] = wd_l('W_BAD_MAIL');
            $mail = '';
        }
        wd_set('mail_to', $mail);

        // Only on 1.6.11+: below that the form has no such fields, and saving
        // must not switch the (hidden) check off.
        if (wd_integrity_supported()) {
            wd_set('chk_integrity', $on('chk_integrity'));
            $src = isset($p['integrity_source']) ? trim($p['integrity_source']) : '';
            if ($src === '') {
                $src = WD_INTEGRITY_SOURCE;
            } elseif (!preg_match('#^https://#i', $src) || !wd_is_valid_url($src)) {
                $warn[] = wd_l('W_BAD_INT_SOURCE');
                $src = WD_INTEGRITY_SOURCE;
            }
            wd_set('integrity_source', rtrim($src, '/') . '/');
        }

        return $warn;
    }

    /**
     * Validates + stores the Federation tab form. See wd_tool_save_general().
     */
    function wd_tool_save_federation(array $p)
    {
        $warn = array();
        $on = function ($k) use ($p) { return !empty($p[$k]) ? '1' : '0'; };
        $intervals = array_keys(wd_interval_options());

        $mode = isset($p['mode']) ? $p['mode'] : 'standalone';
        wd_set('mode', in_array($mode, array('standalone', 'satellite', 'hub'), true) ? $mode : 'standalone');

        $satWasEnabled = wd_get('sat_enabled') === '1';
        wd_set('sat_enabled', $on('sat_enabled'));
        if ($on('sat_enabled') === '1' && wd_get('sat_api_key') === '') {
            wd_set('sat_api_key', wd_gen_token(24));
        }
        if ($on('sat_enabled') === '1' && !$satWasEnabled) {
            // First activation: check right now whether this server even
            // passes the Authorization header through to PHP, instead of
            // letting the admin find out later via a confusing 403 on the Hub.
            wd_selftest_auth_header();
        }
        $hubUrl = isset($p['sat_hub_url']) ? trim($p['sat_hub_url']) : '';
        if ($hubUrl !== '' && !wd_is_valid_url($hubUrl)) {
            $warn[] = wd_l('W_BAD_HUB_URL');
            $hubUrl = '';
        }
        wd_set('sat_hub_url', $hubUrl);
        wd_set('sat_hub_token', isset($p['sat_hub_token']) ? trim($p['sat_hub_token']) : '');

        $hpi = isset($p['hub_poll_interval']) ? (int) $p['hub_poll_interval'] : 3600;
        wd_set('hub_poll_interval', in_array($hpi, $intervals, true) ? $hpi : 3600);

        return $warn;
    }
}

/* ---------------------------------------------------------------------
 * Actions (POST + FTAN, then PRG redirect)
 * ------------------------------------------------------------------- */

$wdAction   = isset($_POST['wd_action']) ? (string) $_POST['wd_action'] : '';
$wdUserName = $admin->get_display_name() !== '' ? $admin->get_display_name() : $admin->get_username();
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $wdAction !== '') {
    if (!$admin->checkFTAN()) {
        $admin->print_error(wd_l('FTAN_ERROR'), $wdToolUrl, false);
        return;
    }
    switch ($wdAction) {
        case 'save':
            wd_set('st_save_warnings', json_encode(wd_tool_save_general($_POST)));
            wd_tool_redirect($wdToolUrl . '&msg=saved&tab=settings');
            break;
        case 'save_federation':
            wd_set('st_save_warnings', json_encode(wd_tool_save_federation($_POST)));
            wd_tool_redirect($wdToolUrl . '&msg=saved&tab=federation');
            break;
        case 'run':
            $log = wd_run(true);
            wd_tool_redirect($wdToolUrl . '&msg=' . (isset($log['skipped']) ? 'locked' : 'ran') . '&tab=status');
            break;
        case 'test':
            $ok = wd_send('[' . wd_site_name() . '] ' . wd_l('N_TEST_TITLE'), wd_l('N_TEST_BODY'), 3, $errs);
            wd_set('st_test_errors', json_encode($errs));
            wd_tool_redirect($wdToolUrl . '&msg=' . ($ok ? 'test_ok' : 'test_err') . '&tab=status');
            break;
        case 'clear':
            wd_query("DELETE FROM `" . WD_TBL_EVENTS . "`");
            wd_tool_redirect($wdToolUrl . '&msg=cleared&tab=events');
            break;
        case 'reset':
            wd_query("DELETE FROM `" . WD_TBL_SEEN . "`");
            wd_set('st_baseline_done', '0');
            wd_set('st_feeds_known', '[]');
            wd_set('st_errorlog_offset', '0');
            wd_set('st_groups', '');
            wd_set('st_update_known', '');
            wd_set('st_int_reported', '[]');
            wd_tool_redirect($wdToolUrl . '&msg=reset&tab=events');
            break;
        case 'integrity_run':
            if (wd_integrity_supported()) {
                wd_integrity_load();
                $fh = @fopen(WD_LOCK_FILE, 'c');
                if ($fh && !flock($fh, LOCK_EX | LOCK_NB)) {
                    fclose($fh);
                    wd_tool_redirect($wdToolUrl . '&msg=locked&tab=integrity');
                }
                @set_time_limit(120);
                $ilog = array();
                wd_int_check($ilog, true, !empty($_POST['full']));
                // The Status tab shows the last run per check: this one is newer.
                $wdRun = wd_get_json('st_last_run');
                if ($wdRun && isset($ilog['integrity'])) {
                    $wdRun['integrity'] = $ilog['integrity'];
                    wd_set('st_last_run', json_encode($wdRun));
                }
                if ($fh) { flock($fh, LOCK_UN); fclose($fh); }
            }
            wd_tool_redirect($wdToolUrl . '&msg=int_checked&tab=integrity');
            break;
        case 'integrity_accept':
            $ok = 0;
            if (wd_integrity_supported()) {
                wd_integrity_load();
                $paths = isset($_POST['paths']) && is_array($_POST['paths']) ? array_filter($_POST['paths'], 'is_string') : array();
                $ok = wd_int_accept($paths, isset($_POST['reason']) ? (string) $_POST['reason'] : '', $wdUserName);
            }
            wd_tool_redirect($wdToolUrl . '&msg=' . ($ok > 0 ? 'int_accepted' : 'int_accept_failed') . '&tab=integrity');
            break;
        case 'integrity_unaccept':
            if (wd_integrity_supported()) {
                wd_integrity_load();
                wd_int_unaccept(isset($_POST['path']) && is_string($_POST['path']) ? $_POST['path'] : '');
            }
            wd_tool_redirect($wdToolUrl . '&msg=int_removed&tab=integrity');
            break;
        case 'integrity_quarantine':
            $err = 'unknown';
            if (wd_integrity_supported() && !empty($_POST['confirm'])) {
                wd_integrity_load();
                $err = wd_int_quarantine(isset($_POST['path']) && is_string($_POST['path']) ? $_POST['path'] : '',
                    isset($_POST['sha']) && is_string($_POST['sha']) ? $_POST['sha'] : '', $wdUserName);
            }
            wd_tool_redirect($wdToolUrl . '&msg=' . ($err === '' ? 'int_quarantined' : 'int_q_' . $err) . '&tab=integrity');
            break;
        case 'integrity_quarantine_bulk':
            if (empty($_POST['confirm_q'])) {
                wd_tool_redirect($wdToolUrl . '&msg=int_bq_confirm&tab=integrity');
            }
            $r = array('moved' => array(), 'errors' => array());
            if (wd_integrity_supported()) {
                wd_integrity_load();
                $paths = isset($_POST['paths']) && is_array($_POST['paths']) ? array_filter($_POST['paths'], 'is_string') : array();
                // null: the checksum of the last scan must still match
                $r = wd_int_quarantine_many(array_fill_keys(array_unique($paths), null), $wdUserName);
            }
            wd_tool_redirect($wdToolUrl . '&msg=' . ($r['moved'] ? 'int_bq' : 'int_bq_none')
                . '&n=' . count($r['moved']) . '&s=' . count($r['errors']) . '&tab=integrity');
            break;
        case 'integrity_restore':
            $err = 'unknown';
            if (wd_integrity_supported()) {
                wd_integrity_load();
                $err = wd_int_restore(isset($_POST['id']) && is_string($_POST['id']) ? $_POST['id'] : '', $wdUserName);
            }
            wd_tool_redirect($wdToolUrl . '&msg=' . ($err === '' ? 'int_restored' : 'int_r_' . $err) . '&tab=integrity');
            break;
        case 'integrity_purge':
            $ok = false;
            if (wd_integrity_supported() && !empty($_POST['confirm'])) {
                wd_integrity_load();
                $ok = wd_int_purge(isset($_POST['id']) && is_string($_POST['id']) ? $_POST['id'] : '', $wdUserName);
            }
            wd_tool_redirect($wdToolUrl . '&msg=' . ($ok ? 'int_purged' : 'int_purge_failed') . '&tab=integrity');
            break;
        case 'sat_selftest':
            wd_selftest_auth_header();
            wd_tool_redirect($wdToolUrl . '&msg=selftest_done&tab=federation');
            break;
        case 'sat_regen_key':
            wd_set('sat_api_key', wd_gen_token(24));
            wd_tool_redirect($wdToolUrl . '&msg=key_regen&tab=federation');
            break;
        case 'hub_add_satellite':
            $name = trim(isset($_POST['sat_name']) ? $_POST['sat_name'] : '');
            $url  = trim(isset($_POST['sat_url']) ? $_POST['sat_url'] : '');
            $key  = trim(isset($_POST['sat_key']) ? $_POST['sat_key'] : '');
            if ($name === '' || $url === '' || $key === '' || !preg_match('#^https?://#i', $url)) {
                wd_tool_redirect($wdToolUrl . '&msg=sat_invalid&tab=federation');
            }
            $token = wd_satellite_add($name, $url, $key);
            if ($token !== false) {
                wd_set('st_new_trigger_token', json_encode(array('name' => $name, 'token' => $token)));
            }
            wd_tool_redirect($wdToolUrl . '&msg=' . ($token !== false ? 'sat_added' : 'sat_invalid') . '&tab=federation');
            break;
        case 'hub_edit_satellite':
            $sid = (int) (isset($_POST['sat_id']) ? $_POST['sat_id'] : 0);
            if ($sid > 0) {
                wd_satellite_update($sid, array(
                    'name'          => wd_cut(trim(isset($_POST['sat_name']) ? $_POST['sat_name'] : ''), 100),
                    'url'           => wd_cut(trim(isset($_POST['sat_url']) ? $_POST['sat_url'] : ''), 255),
                    'api_key'       => trim(isset($_POST['sat_key']) ? $_POST['sat_key'] : ''),
                    'poll_interval' => (int) (isset($_POST['sat_poll_interval']) ? $_POST['sat_poll_interval'] : 0),
                    'enabled'       => isset($_POST['sat_row_enabled']) ? 1 : 0,
                ));
            }
            wd_tool_redirect($wdToolUrl . '&msg=sat_saved&tab=federation');
            break;
        case 'hub_delete_satellite':
            $sid = (int) (isset($_POST['sat_id']) ? $_POST['sat_id'] : 0);
            if ($sid > 0) {
                wd_satellite_delete($sid);
            }
            wd_tool_redirect($wdToolUrl . '&msg=sat_deleted&tab=federation');
            break;
        case 'hub_poll_now':
            $flog = array();
            wd_hub_poll_all($flog, true);
            wd_tool_redirect($wdToolUrl . '&msg=sat_polled&tab=' . wd_tool_return_tab());
            break;
        case 'hub_poll_one':
            $sat = wd_satellite_by_id(isset($_POST['sat_id']) ? (int) $_POST['sat_id'] : 0);
            $ok  = $sat ? wd_hub_poll_one($sat) !== false : false;
            wd_tool_redirect($wdToolUrl . '&msg=' . ($ok ? 'sat_polled_one' : 'sat_poll_failed') . '&tab=satellites'
                . ($sat ? '&sat=' . (int) $sat['id'] : '') . wd_tool_range_param());
            break;
    }
}

/* ---------------------------------------------------------------------
 * Data for the view
 * ------------------------------------------------------------------- */

wd_settings(true);
$wdNow        = time();
$wdLastCheck  = (int) wd_get('st_last_check');
$wdNextCheck  = $wdLastCheck + (int) wd_get('check_interval');
$wdLastRun    = wd_get_json('st_last_run');
$wdPending    = wd_pending_count();
$wdHttpOk     = wd_http_available();
$wdLogOk      = is_file(WD_ERRORLOG);
$wdChanOk     = wd_channels_configured();
$wdEnabled    = wd_get('enabled') === '1';
$wdMembers    = array();
$wdGroups     = wd_group_snapshot($wdMembers);
$wdCritical   = array_map('intval', wd_get_json('critical_groups'));
$wdLevels     = wd_get_json('errorlog_levels');
$wdFeeds      = wd_get_json('feeds');
$wdEvents     = wd_recent_events(50);
$wdMode       = wd_mode();
$wdSatellites = wd_satellites();
$wdOwnUrl     = wd_satellite_own_url();

$wdActiveTab = isset($_GET['tab']) ? preg_replace('/[^a-z]/', '', $_GET['tab']) : 'status';
$wdTabKeys   = $wdMode === 'hub' ? array('status', 'satellites', 'settings', 'federation', 'events') : array('status', 'settings', 'federation', 'events');
$wdIntegrity = wd_integrity_supported();
if ($wdIntegrity) {
    array_splice($wdTabKeys, array_search('settings', $wdTabKeys, true), 0, array('integrity'));
}
if (!in_array($wdActiveTab, $wdTabKeys, true)) {
    $wdActiveTab = 'status';
}

$wdIssues = array();
if (!$wdHttpOk) {
    $wdIssues[] = wd_l('ST_NO_HTTP');
}
if (wd_get('chk_errorlog') === '1' && !$wdLogOk) {
    $wdIssues[] = wd_l('ST_NO_ERRORLOG');
}
// Satellite mode never notifies locally by design (wd_run() suppresses it -
// the Hub notifies after polling) - an unconfigured channel there is normal,
// not a limitation, so don't warn about it in that mode.
if (!$wdChanOk && $wdMode !== 'satellite') {
    $wdIssues[] = wd_l('ST_NO_CHANNEL');
}

$wdMsg  = isset($_GET['msg']) ? preg_replace('/[^a-z_]/', '', $_GET['msg']) : '';
$wdWarn = array();
if ($wdMsg === 'saved') {
    $wdWarn = wd_get_json('st_save_warnings');
    wd_set('st_save_warnings', '[]');
}
$wdTestErrors = $wdMsg === 'test_err' ? wd_get_json('st_test_errors') : array();
$wdNewTrigger = null;
if ($wdMsg === 'sat_added') {
    $t = wd_get_json('st_new_trigger_token');
    if ($t) {
        $wdNewTrigger = $t;
        wd_set('st_new_trigger_token', '');
    }
}
$wdMsgMap = array('saved' => 'MSG_SAVED', 'ran' => 'MSG_RAN', 'locked' => 'MSG_LOCKED', 'test_ok' => 'MSG_TEST_OK',
                  'test_err' => 'MSG_TEST_ERR', 'cleared' => 'MSG_CLEARED', 'reset' => 'MSG_RESET',
                  'key_regen' => 'MSG_KEY_REGEN', 'sat_added' => 'MSG_SAT_ADDED', 'sat_saved' => 'MSG_SAT_SAVED',
                  'sat_deleted' => 'MSG_SAT_DELETED', 'sat_polled' => 'MSG_SAT_POLLED', 'sat_invalid' => 'MSG_SAT_INVALID',
                  'selftest_done' => 'MSG_SELFTEST_DONE', 'sat_polled_one' => 'MSG_SAT_POLLED_ONE',
                  'sat_poll_failed' => 'MSG_SAT_POLL_FAILED', 'int_checked' => 'MSG_INT_CHECKED',
                  'int_accepted' => 'MSG_INT_ACCEPTED', 'int_accept_failed' => 'MSG_INT_ACCEPT_FAILED',
                  'int_removed' => 'MSG_INT_REMOVED', 'int_quarantined' => 'MSG_INT_QUARANTINED',
                  'int_q_unknown' => 'MSG_INT_Q_UNKNOWN', 'int_q_changed' => 'MSG_INT_Q_CHANGED', 'int_q_failed' => 'MSG_INT_Q_FAILED',
                  'int_restored' => 'MSG_INT_RESTORED', 'int_r_unknown' => 'MSG_INT_R_UNKNOWN', 'int_r_exists' => 'MSG_INT_R_EXISTS',
                  'int_r_failed' => 'MSG_INT_R_FAILED', 'int_purged' => 'MSG_INT_PURGED', 'int_purge_failed' => 'MSG_INT_PURGE_FAILED',
                  'int_bq' => 'MSG_INT_BQ', 'int_bq_none' => 'MSG_INT_BQ_NONE', 'int_bq_confirm' => 'MSG_INT_BQ_CONFIRM');

$wdSelftestAt  = (int) wd_get('st_selftest_at');
$wdSelftestOk  = wd_get('st_selftest_auth') === '1';
$wdSelftestRaw = wd_get('st_selftest_raw');

$wdCheckIntervals  = wd_interval_options();
$wdNotifyIntervals = array(0 => 'INT_IMMEDIATE') + $wdCheckIntervals;

$wdTabs = array(
    'status'     => array('fa-heartbeat', 'TAB_STATUS'),
    'satellites' => array('fa-server', 'TAB_SATELLITES'),
    'integrity'  => array('fa-file-code-o', 'TAB_INTEGRITY'),
    'settings'   => array('fa-cog', 'TAB_SETTINGS'),
    'federation' => array('fa-sitemap', 'SEC_FEDERATION'),
    'events'     => array('fa-list-alt', 'SEC_EVENTS'),
);
$wdTabs = array_merge(array_flip($wdTabKeys), array_intersect_key($wdTabs, array_flip($wdTabKeys)));
// Core file findings that still need a look, shown as a count on the tab.
$wdIntOpen = 0;
$wdIntCrit = false;
if ($wdIntegrity && wd_get('chk_integrity') === '1') {
    wd_integrity_load();
    $wdIntResult = wd_int_result();
    if (isset($wdIntResult['raw'])) {
        foreach (wd_int_classify($wdIntResult['raw'], wd_int_cached_manifest_files()) as $f) {
            if ($f['severity'] === 'critical' || $f['severity'] === 'warning') {
                $wdIntOpen++;
                $wdIntCrit = $wdIntCrit || $f['severity'] === 'critical';
            }
        }
    }
}
// Satellites needing attention, shown as a count on the tab.
$wdSatProblems = 0;
if ($wdMode === 'hub') {
    foreach ($wdSatellites as $sat) {
        if (in_array(wd_sat_state($sat), array('err', 'urg'), true)) {
            $wdSatProblems++;
        }
    }
}
$wdTabUrl = $wdToolUrl . '&tab=' . $wdActiveTab;

// WBCE 1.7 loads cp_chrome.css + cp_theme.css on every backend page; 1.5/1.6
// get tokens and cp-* classes from the module's own copy (scoped to the wrapper).
if (!(defined('WBCE_VERSION') && version_compare(WBCE_VERSION, '1.7', '>=')) && class_exists('I')) {
    I::insertCssFile(WB_URL . '/modules/' . WD_MODULE_DIR . '/css/fallback16.css', 'HEAD BTM-', 'wbce_watchdog_fallback16');
}
?>
<section class="cp-main wbce_watchdog-tool">
<nav class="cp-tabs tabs-right" aria-label="<?php echo wd_h(wd_l('A11Y_TABS')); ?>">
    <ul>
        <li class="area-title"><span><i class="fa fa-shield" aria-hidden="true"></i> WBCE Watchdog</span></li>
        <?php foreach ($wdTabs as $wdKey => $wdTab): $wdSel = $wdKey === $wdActiveTab; ?>
        <li><a class="tab<?php echo $wdSel ? ' sel' : ''; ?>" href="<?php echo wd_h($wdToolUrl . '&tab=' . $wdKey); ?>"<?php echo $wdSel ? ' aria-current="page"' : ''; ?>>
            <i class="fa <?php echo $wdTab[0]; ?>" aria-hidden="true"></i> <?php echo wd_h(wd_l($wdTab[1])); ?>
            <?php if ($wdKey === 'satellites' && $wdSatProblems > 0): ?><span class="cp-badge cp-badge--stop"><?php echo (int) $wdSatProblems; ?><span class="sr-only"> <?php echo wd_h(wd_l('SAT_PROBLEMS')); ?></span></span><?php endif; ?>
            <?php if ($wdKey === 'integrity' && $wdIntOpen > 0): ?><span class="cp-badge cp-badge--<?php echo $wdIntCrit ? 'stop' : 'warn'; ?>"><?php echo (int) $wdIntOpen; ?><span class="sr-only"> <?php echo wd_h(wd_l('INT_OPEN_A11Y')); ?></span></span><?php endif; ?>
            <?php if ($wdKey === 'events' && $wdPending > 0): ?><span class="cp-badge cp-badge--warn"><?php echo (int) $wdPending; ?><span class="sr-only"> <?php echo wd_h(wd_l('ST_PENDING')); ?></span></span><?php endif; ?>
        </a></li>
        <?php endforeach; ?>
        <li><a class="tab button-tab" href="<?php echo wd_h(wd_guide_url()); ?>" target="_blank" rel="noopener" onclick="return wdOpenGuide(this.href)">
            <i class="fa fa-question-circle" aria-hidden="true"></i> <?php echo wd_h(wd_l('BTN_HELP_LABEL')); ?><span class="sr-only"> (<?php echo wd_h(wd_l('A11Y_NEW_WINDOW')); ?>)</span>
        </a></li>
    </ul>
</nav>
<div class="cp-pane-inlay">

<?php if ($wdMsg !== '' && isset($wdMsgMap[$wdMsg])):
    $wdIsWarn = in_array($wdMsg, array('test_err', 'locked', 'sat_invalid', 'sat_poll_failed', 'int_accept_failed', 'int_q_unknown',
        'int_q_changed', 'int_q_failed', 'int_r_unknown', 'int_r_exists', 'int_r_failed', 'int_purge_failed',
        'int_bq_none', 'int_bq_confirm'), true);
    $wdMsgText = wd_l($wdMsgMap[$wdMsg]);
    if ($wdMsg === 'int_bq') {
        $wdMsgText = sprintf($wdMsgText, isset($_GET['n']) ? (int) $_GET['n'] : 0);
    }
    if (in_array($wdMsg, array('int_bq', 'int_bq_none'), true) && !empty($_GET['s'])) {
        $wdMsgText .= ' ' . sprintf(wd_l('MSG_INT_BQ_SKIPPED'), (int) $_GET['s']);
    } ?>
    <div class="<?php echo $wdIsWarn ? 'alertbox_warning' : 'alertbox_success'; ?>" role="<?php echo $wdIsWarn ? 'alert' : 'status'; ?>">
        <span class="signal-icon"><i class="fa <?php echo $wdIsWarn ? 'fa-exclamation-triangle' : 'fa-check-circle'; ?>" aria-hidden="true"></i></span>
        <?php echo wd_h($wdMsgText);
        foreach ($wdTestErrors as $e) { echo '<div>' . wd_h($e) . '</div>'; }
        foreach ($wdWarn as $w) { echo '<div><i class="fa fa-exclamation-triangle" aria-hidden="true"></i> ' . wd_h($w) . '</div>'; }
        if ($wdNewTrigger) { ?>
            <div><?php echo wd_h(sprintf(wd_l('MSG_TRIGGER_TOKEN_HINT'), $wdNewTrigger['name'])); ?></div>
            <code class="wd-code"><?php echo wd_h($wdNewTrigger['token']); ?></code>
        <?php } ?>
    </div>
<?php endif; ?>

<?php include __DIR__ . '/admin/tab_' . $wdActiveTab . '.php'; ?>

</div>
</section>
<script>
var wdFeedLabel = <?php echo json_encode(wd_l('F_FEED_LABEL')); ?>, wdFeedUrl = <?php echo json_encode(wd_l('F_FEED_URL')); ?>,
    wdFeedActive = <?php echo json_encode(wd_l('F_FEED_ACTIVE')); ?>, wdFeedRemove = <?php echo json_encode(wd_l('F_FEED_REMOVE')); ?>;
</script>
