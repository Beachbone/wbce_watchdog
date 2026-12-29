<?php
/**
 * WBCE Watchdog – functions.php
 *
 * Core logic: settings, HTTP, checks (update / feeds / errorlog / users),
 * event queue and notifications. Loaded by preinit.php and tool.php.
 * Written against the classic $database API so it runs on WBCE 1.5 … 1.7.
 *
 * @module    wbce_watchdog
 * @version   0.9.0
 * @author    Jürgen Auerbach
 * @license   GNU General Public License
 * @platform  WBCE 1.5+
 */
defined('WB_PATH') or die("This file can't be accessed directly!");

if (defined('WD_FUNCTIONS_LOADED')) {
    return;
}
define('WD_FUNCTIONS_LOADED', true);

define('WD_VERSION',        '0.9.0');
define('WD_MODULE_DIR',     basename(__DIR__));   // survives the folder being renamed
define('WD_TBL_SETTINGS',   TABLE_PREFIX . 'mod_wbce_watchdog_settings');
define('WD_TBL_EVENTS',     TABLE_PREFIX . 'mod_wbce_watchdog_events');
define('WD_TBL_SEEN',       TABLE_PREFIX . 'mod_wbce_watchdog_seen');
define('WD_TBL_SATELLITES', TABLE_PREFIX . 'mod_wbce_watchdog_satellites');
define('WD_TBL_SAT_POLLS',  TABLE_PREFIX . 'mod_wbce_watchdog_sat_polls');
define('WD_TBL_STORE',     TABLE_PREFIX . 'mod_wbce_watchdog_store');   // large cached data, never loaded with the settings
define('WD_SAT_HISTORY_DAYS', 400);              // poll history kept for the Satellites tab
define('WD_LOCK_FILE',      WB_PATH . '/temp/wbce_watchdog.lock');
define('WD_ERRORLOG',       WB_PATH . '/var/logs/php_error.log.php');
define('WD_GITHUB_LATEST',  'https://api.github.com/repos/WBCE/WBCE_CMS/releases/latest');
define('WD_GITHUB_RELEASES','https://github.com/WBCE/WBCE_CMS/releases');
define('WD_USER_AGENT',     'WBCE-Watchdog/' . WD_VERSION);
define('WD_ERRORLOG_MAX',   2 * 1024 * 1024);   // never parse more than 2 MB per run
define('WD_EVENT_LINES',    8);                 // errorlog lines quoted per event
// Download folder of the signed WBCE releases (keys.json, releases.json).
// Test location until the final place on wbce.org is decided.
define('WD_INTEGRITY_SOURCE', 'https://wbce.org/media/releases-test/');

$GLOBALS['wd_settings'] = null;
$GLOBALS['wd_db_error'] = '';

/* ---------------------------------------------------------------------
 * Language
 * ------------------------------------------------------------------- */

function wd_load_lang()
{
    global $MOD_WBCE_WATCHDOG;
    if (!empty($MOD_WBCE_WATCHDOG['_loaded'])) {
        return;
    }
    $dir = __DIR__ . '/languages/';
    if (is_file($dir . 'EN.php')) {
        require $dir . 'EN.php';
    }
    $lang = defined('LANGUAGE') ? LANGUAGE : (defined('DEFAULT_LANGUAGE') ? DEFAULT_LANGUAGE : 'EN');
    if ($lang !== 'EN' && is_file($dir . $lang . '.php')) {
        require $dir . $lang . '.php';
    }
    $MOD_WBCE_WATCHDOG['_loaded'] = true;
}

function wd_l($key)
{
    global $MOD_WBCE_WATCHDOG;
    if (!isset($MOD_WBCE_WATCHDOG[$key])) {
        wd_load_lang();
    }
    return isset($MOD_WBCE_WATCHDOG[$key]) ? $MOD_WBCE_WATCHDOG[$key] : $key;
}

/* ---------------------------------------------------------------------
 * Database helpers
 *
 * Values always go in as positional ? placeholders. WBCE 1.7 binds them
 * itself (PDO) and reports errors through hasError()/getError(); on 1.5/1.6
 * the classic API has neither, so wd_bind() fills the placeholders with
 * escaped literals and errors come from is_error()/get_error(). SQL passed
 * together with $params must not contain a literal "?" of its own.
 * ------------------------------------------------------------------- */

function wd_db()
{
    global $database;
    return $database;
}

/**
 * True on WBCE 1.7+ (PDO Database class with bound parameters).
 */
function wd_db_modern()
{
    static $modern = null;
    if ($modern === null) {
        $db = wd_db();
        $modern = is_object($db) && method_exists($db, 'hasError') && method_exists($db, 'fetchValue');
    }
    return $modern;
}

/**
 * Legacy path only: replaces each ? with the next value as an SQL literal.
 */
function wd_bind($sql, array $params)
{
    if (!$params) {
        return $sql;
    }
    $db = wd_db();
    $i  = 0;
    return preg_replace_callback('/\?/', function () use (&$i, $params, $db) {
        $v = array_key_exists($i, $params) ? $params[$i] : null;
        $i++;
        if ($v === null) {
            return 'NULL';
        }
        if (is_bool($v)) {
            return $v ? '1' : '0';
        }
        if (is_int($v) || is_float($v)) {
            return (string) $v;
        }
        return "'" . $db->escapeString((string) $v) . "'";
    }, $sql);
}

function wd_query($sql, array $params = array())
{
    $db = wd_db();
    try {
        if (wd_db_modern()) {
            $res = $db->query($sql, $params);
            if ($db->hasError()) {
                $GLOBALS['wd_db_error'] = $db->getError();
                return false;
            }
            return $res;
        }
        $res = $db->query(wd_bind($sql, $params));
    } catch (Exception $e) {
        $GLOBALS['wd_db_error'] = $e->getMessage();
        return false;
    }
    if (method_exists($db, 'is_error') && $db->is_error()) {
        $GLOBALS['wd_db_error'] = $db->get_error();
        return false;
    }
    return $res;
}

function wd_rows($sql, array $params = array())
{
    if (wd_db_modern()) {
        $db = wd_db();
        try {
            $rows = $db->fetchAll($sql, $params);
        } catch (Exception $e) {
            $GLOBALS['wd_db_error'] = $e->getMessage();
            return array();
        }
        if ($db->hasError()) {
            $GLOBALS['wd_db_error'] = $db->getError();
            return array();
        }
        return is_array($rows) ? $rows : array();
    }
    $out = array();
    $res = wd_query($sql, $params);
    if ($res) {
        while ($row = $res->fetchRow()) {
            $out[] = $row;
        }
    }
    return $out;
}

/**
 * First column of the first row. Only used for numbers (COUNT/MIN/MAX):
 * "no row" comes back as '' (1.7, 1.5.4) or null (1.6), both map to $default.
 */
function wd_one($sql, $default = null, array $params = array())
{
    $db = wd_db();
    try {
        if (wd_db_modern()) {
            $val = $db->fetchValue($sql, $params);
            if ($db->hasError()) {
                $GLOBALS['wd_db_error'] = $db->getError();
                return $default;
            }
        } else {
            $val = $db->get_one(wd_bind($sql, $params));
        }
    } catch (Exception $e) {
        $GLOBALS['wd_db_error'] = $e->getMessage();
        return $default;
    }
    return ($val === false || $val === null || $val === '') ? $default : $val;
}

/**
 * Table DDL, shared by install.php and upgrade.php so both stay in sync.
 */
function wd_install_tables()
{
    $charset = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    wd_query("CREATE TABLE IF NOT EXISTS `" . WD_TBL_SETTINGS . "` (
        `name`  VARCHAR(64) NOT NULL,
        `value` MEDIUMTEXT NOT NULL,
        PRIMARY KEY (`name`)
    ) $charset");
    wd_query("CREATE TABLE IF NOT EXISTS `" . WD_TBL_EVENTS . "` (
        `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `created`     INT UNSIGNED NOT NULL DEFAULT 0,
        `category`    VARCHAR(20)  NOT NULL DEFAULT '',
        `severity`    VARCHAR(10)  NOT NULL DEFAULT 'info',
        `event_key`   VARCHAR(190) NOT NULL DEFAULT '',
        `title`       VARCHAR(255) NOT NULL DEFAULT '',
        `message`     TEXT NOT NULL,
        `notified`    TINYINT(1)   NOT NULL DEFAULT 0,
        `notified_at` INT UNSIGNED NOT NULL DEFAULT 0,
        PRIMARY KEY (`id`),
        KEY `notified` (`notified`),
        KEY `event_key` (`event_key`)
    ) $charset");
    wd_query("CREATE TABLE IF NOT EXISTS `" . WD_TBL_SEEN . "` (
        `guid_hash`  CHAR(40)     NOT NULL,
        `feed_url`   VARCHAR(255) NOT NULL DEFAULT '',
        `guid`       VARCHAR(255) NOT NULL DEFAULT '',
        `pub_date`   INT UNSIGNED NOT NULL DEFAULT 0,
        `title`      VARCHAR(255) NOT NULL DEFAULT '',
        `link`       VARCHAR(255) NOT NULL DEFAULT '',
        `first_seen` INT UNSIGNED NOT NULL DEFAULT 0,
        PRIMARY KEY (`guid_hash`)
    ) $charset");
    wd_query("CREATE TABLE IF NOT EXISTS `" . WD_TBL_SATELLITES . "` (
        `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `name`           VARCHAR(100) NOT NULL DEFAULT '',
        `url`            VARCHAR(255) NOT NULL DEFAULT '',
        `api_key`        VARCHAR(100) NOT NULL DEFAULT '',
        `trigger_token`  VARCHAR(100) NOT NULL DEFAULT '',
        `poll_interval`  INT UNSIGNED NOT NULL DEFAULT 0,
        `enabled`        TINYINT(1)   NOT NULL DEFAULT 1,
        `urgent`         TINYINT(1)   NOT NULL DEFAULT 0,
        `last_polled`    INT UNSIGNED NOT NULL DEFAULT 0,
        `last_status`    VARCHAR(20)  NOT NULL DEFAULT '',
        `last_error`     VARCHAR(255) NOT NULL DEFAULT '',
        `last_data`      TEXT NOT NULL,
        `created`        INT UNSIGNED NOT NULL DEFAULT 0,
        PRIMARY KEY (`id`),
        KEY `trigger_token` (`trigger_token`)
    ) $charset");
    wd_query("CREATE TABLE IF NOT EXISTS `" . WD_TBL_SAT_POLLS . "` (
        `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `sat_id`     INT UNSIGNED NOT NULL DEFAULT 0,
        `polled_at`  INT UNSIGNED NOT NULL DEFAULT 0,
        `result`     VARCHAR(10)  NOT NULL DEFAULT 'ok',
        `severity`   VARCHAR(10)  NOT NULL DEFAULT '',
        `urgent`     TINYINT(1)   NOT NULL DEFAULT 0,
        `ms`         INT UNSIGNED NOT NULL DEFAULT 0,
        `error`      VARCHAR(255) NOT NULL DEFAULT '',
        PRIMARY KEY (`id`),
        KEY `sat_time` (`sat_id`, `polled_at`),
        KEY `polled_at` (`polled_at`)
    ) $charset");
    wd_query("CREATE TABLE IF NOT EXISTS `" . WD_TBL_STORE . "` (
        `name`    VARCHAR(64) NOT NULL,
        `value`   LONGTEXT NOT NULL,
        `updated` INT UNSIGNED NOT NULL DEFAULT 0,
        PRIMARY KEY (`name`)
    ) $charset");
    return $GLOBALS['wd_db_error'] === '';
}

/* ---------------------------------------------------------------------
 * Settings (config + runtime state, one key/value table)
 * ------------------------------------------------------------------- */

function wd_defaults()
{
    return array(
        'enabled'            => '1',
        'check_interval'     => '3600',
        'notify_interval'    => '86400',
        'chk_update'         => '1',
        'update_remind_days' => '0',
        'chk_feeds'          => '1',
        'feeds'              => json_encode(array(
            array('label' => 'WBCE Forum – Sicherheitshinweise', 'url' => 'https://community.wbce.org/rss/forum/sicherheitshinweise-security-advices-41', 'enabled' => 1),
            array('label' => 'WBCE Forum – Ankündigungen',       'url' => 'https://community.wbce.org/rss/forum/ankuendigungen-announcements-2',        'enabled' => 0),
        )),
        'chk_errorlog'       => '1',
        'errorlog_levels'    => json_encode(array('Error', 'Core Error', 'Compile Error', 'User Error', 'Recoverable Error', 'Exception')),
        'chk_users'          => '1',
        'critical_groups'    => json_encode(array(1)),
        'ntfy_enabled'       => '0',
        'ntfy_server'        => 'https://ntfy.sh',
        'ntfy_topic'         => '',
        'ntfy_token'         => '',
        'mail_enabled'       => '0',
        'mail_to'            => defined('SERVER_EMAIL') ? SERVER_EMAIL : '',
        'mode'               => 'standalone',   // standalone | satellite | hub
        'sat_enabled'        => '0',
        'sat_api_key'        => '',
        'sat_hub_url'        => '',
        'sat_hub_token'      => '',
        'hub_poll_interval'  => '3600',
        'chk_integrity'      => '1',            // WBCE 1.6.11+ only
        'integrity_source'   => WD_INTEGRITY_SOURCE,
    );
}

function wd_errorlog_levels_all()
{
    return array('Error', 'Core Error', 'Compile Error', 'User Error', 'Recoverable Error', 'Exception',
                 'Warning', 'Core Warning', 'Compile Warning', 'User Warning', 'Notice', 'User Notice',
                 'Deprecated', 'User Deprecated');
}

/**
 * Single source of truth for the interval presets (check/notify/hub-poll/
 * per-satellite override all offer the same choices) - value in seconds
 * mapped to its language key, used for both form validation and rendering.
 */
function wd_interval_options()
{
    return array(3600 => 'INT_1H', 21600 => 'INT_6H', 43200 => 'INT_12H', 86400 => 'INT_24H', 604800 => 'INT_7D');
}

function wd_settings($reload = false)
{
    if ($GLOBALS['wd_settings'] !== null && !$reload) {
        return $GLOBALS['wd_settings'];
    }
    $GLOBALS['wd_settings'] = wd_defaults();
    foreach (wd_rows("SELECT `name`, `value` FROM `" . WD_TBL_SETTINGS . "`") as $row) {
        $GLOBALS['wd_settings'][$row['name']] = $row['value'];
    }
    return $GLOBALS['wd_settings'];
}

function wd_get($name, $default = '')
{
    $s = wd_settings();
    return isset($s[$name]) ? $s[$name] : $default;
}

function wd_set($name, $value)
{
    wd_settings();
    $GLOBALS['wd_settings'][$name] = (string) $value;
    return wd_query("REPLACE INTO `" . WD_TBL_SETTINGS . "` (`name`, `value`) VALUES (?, ?)", array((string) $name, (string) $value)) !== false;
}

function wd_get_json($name)
{
    $v = json_decode(wd_get($name), true);
    return is_array($v) ? $v : array();
}

/* ---------------------------------------------------------------------
 * Small utilities
 * ------------------------------------------------------------------- */

function wd_cut($text, $len)
{
    $text = trim(preg_replace('/\s+/', ' ', (string) $text));
    if (function_exists('mb_strlen')) {
        return mb_strlen($text, 'UTF-8') > $len ? mb_substr($text, 0, $len - 1, 'UTF-8') . '…' : $text;
    }
    return strlen($text) > $len ? substr($text, 0, $len - 1) . '…' : $text;
}

function wd_is_valid_url($url)
{
    return preg_match('#^https?://#i', $url) === 1 && filter_var($url, FILTER_VALIDATE_URL) !== false;
}

function wd_site_name()
{
    if (defined('WEBSITE_TITLE') && WEBSITE_TITLE !== '') {
        return WEBSITE_TITLE;
    }
    return defined('WB_URL') ? preg_replace('#^https?://#', '', WB_URL) : 'WBCE';
}

/**
 * URL of the module's own bundled setup guide (docs/watchdog-guide.html) -
 * a static file, no WBCE bootstrap needed, so it can be linked/opened
 * directly without going through tool.php.
 */
function wd_guide_url()
{
    return (defined('WB_URL') ? WB_URL : '') . '/modules/' . WD_MODULE_DIR . '/docs/watchdog-guide.html';
}

function wd_installed_version()
{
    if (!defined('WBCE_VERSION') && !defined('NEW_WBCE_VERSION')) {
        $f = WB_PATH . '/admin/interface/version.php';
        if (is_file($f)) {
            @include_once $f;
        }
    }
    // NEW_WBCE_VERSION comes from the code (admin/interface/version.php);
    // WBCE_VERSION may be overridden by the settings table and lag behind.
    if (defined('NEW_WBCE_VERSION')) {
        return NEW_WBCE_VERSION;
    }
    if (defined('WBCE_VERSION') && WBCE_VERSION !== 'WB_VERSION') {
        return WBCE_VERSION;
    }
    return defined('VERSION') ? VERSION : '0.0.0';
}

/**
 * True if the installed WBCE core is at least $min. Only the numeric part
 * counts, so "1.7.0-beta.1" passes for "1.6.11" and "1.7".
 */
function wd_core_at_least($min)
{
    if (!preg_match('/^v?(\d+(?:\.\d+){0,2})/i', trim(wd_installed_version()), $m)) {
        return false;
    }
    return version_compare($m[1], $min, '>=');
}

/**
 * Core file check (integrity.php): signed releases exist from WBCE 1.6.11
 * on. Below that the feature stays completely hidden.
 */
define('WD_INT_MIN_CORE', '1.6.11');

function wd_integrity_supported()
{
    return wd_core_at_least(WD_INT_MIN_CORE);
}

function wd_integrity_load()
{
    require_once __DIR__ . '/integrity.php';
}

/* Large values (manifest, stat cache, results) live in their own table so
 * wd_settings() - which runs on every request - never loads them. */
function wd_store_get($name)
{
    $rows = wd_rows("SELECT `value` FROM `" . WD_TBL_STORE . "` WHERE `name`=?", array((string) $name));
    return $rows ? (string) $rows[0]['value'] : '';
}

function wd_store_set($name, $value)
{
    return wd_query("REPLACE INTO `" . WD_TBL_STORE . "` (`name`, `value`, `updated`) VALUES (?, ?, ?)",
        array((string) $name, (string) $value, time())) !== false;
}

/** Check wrapper for wd_run(); the integrity check keeps its own daily rhythm. */
function wd_check_integrity(&$log, $baseline)
{
    wd_integrity_load();
    wd_int_check($log, !empty($log['forced']));
}

function wd_http_available()
{
    return function_exists('curl_init') || (bool) ini_get('allow_url_fopen');
}

/**
 * Minimal HTTP client: cURL first, stream wrapper as fallback.
 * Returns array(ok, code, body, error).
 */
function wd_http($url, $method = 'GET', $body = null, $headers = array(), $timeout = 10)
{
    $r = array('ok' => false, 'code' => 0, 'body' => '', 'error' => '');
    $headers[] = 'User-Agent: ' . WD_USER_AGENT;

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_SSL_VERIFYPEER => true,
        ));
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, (string) $body);
        }
        $resp = curl_exec($ch);
        $r['code'] = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($resp === false) {
            $r['error'] = curl_error($ch);
        } else {
            $r['body'] = $resp;
        }
        if (PHP_VERSION_ID < 80000) {
            curl_close($ch);        // no-op since 8.0, deprecated since 8.5
        }
    } elseif (ini_get('allow_url_fopen')) {
        $opts = array('http' => array(
            'method'        => $method,
            'header'        => implode("\r\n", $headers),
            'timeout'       => $timeout,
            'ignore_errors' => true,
        ));
        if ($body !== null) {
            $opts['http']['content'] = (string) $body;
        }
        $resp = @file_get_contents($url, false, stream_context_create($opts));
        if ($resp === false) {
            $r['error'] = 'request failed';
        } else {
            $r['body'] = $resp;
            // Deliberately never references the old $http_response_header variable, not
            // even as a fallback: merely having that name anywhere in the codebase was
            // observed to make PHP misattribute an unrelated module's deprecation notice
            // to this file. On PHP < 8.4 this path just can't read a status code from
            // headers (curl is used whenever available anyway).
            $respHeaders = function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : array();
            if (isset($respHeaders[0]) && preg_match('/\s(\d{3})\s/', $respHeaders[0], $m)) {
                $r['code'] = (int) $m[1];
            }
        }
    } else {
        $r['error'] = 'no cURL and allow_url_fopen disabled';
        return $r;
    }

    $r['ok'] = ($r['error'] === '' && $r['code'] >= 200 && $r['code'] < 300);
    return $r;
}

/* ---------------------------------------------------------------------
 * Event queue
 * ------------------------------------------------------------------- */

function wd_event_exists($key)
{
    return (int) wd_one("SELECT COUNT(*) FROM `" . WD_TBL_EVENTS . "` WHERE `event_key`=?", 0, array((string) $key)) > 0;
}

function wd_add_event($category, $severity, $key, $title, $message = '')
{
    if ($key !== '' && wd_event_exists($key)) {
        return false;
    }
    return wd_query("INSERT INTO `" . WD_TBL_EVENTS . "`
        (`created`, `category`, `severity`, `event_key`, `title`, `message`, `notified`, `notified_at`)
        VALUES (?, ?, ?, ?, ?, ?, 0, 0)",
        array(time(), (string) $category, (string) $severity, (string) $key, wd_cut($title, 250), (string) $message)) !== false;
}

/**
 * Unnotified events. $critical = null returns all of them; true/false
 * filters to critical-only or everything-but-critical.
 */
function wd_pending($critical = null)
{
    $cond = $critical === null ? '1' : ($critical ? "`severity`='critical'" : "`severity`<>'critical'");
    return wd_rows("SELECT * FROM `" . WD_TBL_EVENTS . "` WHERE `notified`=0 AND $cond ORDER BY `created` ASC, `id` ASC");
}

function wd_pending_count()
{
    return (int) wd_one("SELECT COUNT(*) FROM `" . WD_TBL_EVENTS . "` WHERE `notified`=0", 0);
}

function wd_mark_notified(array $events)
{
    $ids = array();
    foreach ($events as $e) {
        $ids[] = (int) $e['id'];
    }
    if ($ids) {
        wd_query("UPDATE `" . WD_TBL_EVENTS . "` SET `notified`=1, `notified_at`=" . time() . " WHERE `id` IN (" . implode(',', $ids) . ")");
    }
}

function wd_recent_events($limit = 50)
{
    return wd_rows("SELECT * FROM `" . WD_TBL_EVENTS . "` ORDER BY `created` DESC, `id` DESC LIMIT " . (int) $limit);
}

/* ---------------------------------------------------------------------
 * Check: core update (GitHub releases/latest)
 * ------------------------------------------------------------------- */

function wd_check_update(&$log, $baseline)
{
    $r = wd_http(WD_GITHUB_LATEST, 'GET', null, array('Accept: application/vnd.github+json'));
    if (!$r['ok']) {
        $log['update'] = 'HTTP ' . $r['code'] . ' ' . $r['error'];
        return;
    }
    $data = json_decode($r['body'], true);
    if (!is_array($data) || empty($data['tag_name'])) {
        $log['update'] = 'invalid response';
        return;
    }
    $latest    = ltrim((string) $data['tag_name'], 'vV');
    $installed = ltrim(wd_installed_version(), 'vV');
    $url       = !empty($data['html_url']) ? $data['html_url'] : WD_GITHUB_RELEASES;

    wd_set('st_latest_release', $latest);
    wd_set('st_installed_version', $installed);
    wd_set('st_update_checked', time());

    if (!version_compare($latest, $installed, '>')) {
        wd_set('st_update_known', '');
        $log['update'] = 'up to date (' . $installed . ')';
        return;
    }

    $log['update'] = 'update available: ' . $latest . ' (installed ' . $installed . ')';
    // An outstanding update is a *current* finding – reported even on the baseline run.
    if (wd_get('st_update_known') !== $latest) {
        wd_set('st_update_known', $latest);
        wd_set('st_update_event_at', time());
        wd_add_event('update', 'warning', 'update:' . $latest,
            sprintf(wd_l('EV_UPDATE_TITLE'), $latest, $installed), $url);
        return;
    }
    $remind = (int) wd_get('update_remind_days');
    if ($remind > 0 && time() - (int) wd_get('st_update_event_at') >= $remind * 86400) {
        wd_set('st_update_event_at', time());
        wd_add_event('update', 'warning', 'update:' . $latest . ':' . time(),
            sprintf(wd_l('EV_UPDATE_REMIND'), $latest, $installed), $url);
    }
}

/* ---------------------------------------------------------------------
 * Check: RSS / Atom feeds
 * ------------------------------------------------------------------- */

function wd_parse_feed($xml)
{
    $prev = libxml_use_internal_errors(true);
    $sx   = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NOCDATA);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    if (!$sx) {
        return false;
    }
    $items = array();
    if (isset($sx->channel->item)) {                      // RSS 2.0
        foreach ($sx->channel->item as $i) {
            $guid = trim((string) $i->guid);
            if ($guid === '') {
                $guid = trim((string) $i->link);
            }
            $items[] = array(
                'guid'  => $guid,
                'title' => trim((string) $i->title),
                'link'  => trim((string) $i->link),
                'date'  => (int) strtotime((string) $i->pubDate),
            );
        }
    } elseif (isset($sx->entry)) {                        // Atom
        foreach ($sx->entry as $e) {
            $link = '';
            foreach ($e->link as $l) {
                $a = $l->attributes();
                if (!isset($a['rel']) || (string) $a['rel'] === 'alternate') {
                    $link = (string) $a['href'];
                    break;
                }
            }
            $guid = trim((string) $e->id);
            $items[] = array(
                'guid'  => $guid !== '' ? $guid : $link,
                'title' => trim((string) $e->title),
                'link'  => $link,
                'date'  => (int) strtotime((string) $e->updated),
            );
        }
    }
    return $items;
}

function wd_check_feeds(&$log, $baseline)
{
    $new = 0;
    $errors = array();
    $known = wd_get_json('st_feeds_known');
    $knownBefore = count($known);
    foreach (wd_get_json('feeds') as $feed) {
        if (empty($feed['enabled']) || empty($feed['url'])) {
            continue;
        }
        $label = !empty($feed['label']) ? $feed['label'] : $feed['url'];
        $r = wd_http($feed['url']);
        if (!$r['ok']) {
            $errors[] = $label . ': HTTP ' . $r['code'] . ' ' . $r['error'];
            continue;
        }
        $items = wd_parse_feed($r['body']);
        if ($items === false) {
            $errors[] = $label . ': parse error';
            continue;
        }
        // A feed URL fetched for the first time (newly added, changed or migrated)
        // only records its current items, so its backlog is not reported as new.
        $feedBaseline = $baseline || !in_array($feed['url'], $known, true);
        if (!in_array($feed['url'], $known, true)) {
            $known[] = $feed['url'];
        }
        foreach ($items as $it) {
            if ($it['guid'] === '') {
                continue;
            }
            $hash = sha1($feed['url'] . '|' . $it['guid']);
            $seen = wd_rows("SELECT `pub_date` FROM `" . WD_TBL_SEEN . "` WHERE `guid_hash`=? LIMIT 1", array($hash));
            if (!$seen) {
                wd_query("INSERT INTO `" . WD_TBL_SEEN . "` (`guid_hash`, `feed_url`, `guid`, `pub_date`, `title`, `link`, `first_seen`)
                    VALUES (?, ?, ?, ?, ?, ?, ?)",
                    array($hash, wd_cut($feed['url'], 255), wd_cut($it['guid'], 255), (int) $it['date'],
                          wd_cut($it['title'], 255), wd_cut($it['link'], 255), time()));
                if (!$feedBaseline) {
                    wd_add_event('feed', 'warning', 'feed:' . $hash . ':' . $it['date'], $label . ': ' . $it['title'], $it['link']);
                    $new++;
                }
            } elseif ($it['date'] > 0 && $it['date'] > (int) $seen[0]['pub_date']) {
                // Feeds whose pubDate is the last post: a reply in a known topic counts as an update
                wd_query("UPDATE `" . WD_TBL_SEEN . "` SET `pub_date`=? WHERE `guid_hash`=?", array((int) $it['date'], $hash));
                if (!$feedBaseline) {
                    wd_add_event('feed', 'warning', 'feed:' . $hash . ':' . $it['date'], $label . ': ' . sprintf(wd_l('EV_FEED_UPDATED'), $it['title']), $it['link']);
                    $new++;
                }
            }
        }
    }
    if (count($known) !== $knownBefore) {
        wd_set('st_feeds_known', json_encode(array_values($known)));
    }
    $log['feeds'] = ($errors ? implode('; ', $errors) : 'ok') . ' (' . $new . ' new)';
}

/**
 * Feed URLs of the old FluxBB forum (forum.wbce.org/extern.php, gone since the
 * forum migration in December 2026) mapped to their community.wbce.org
 * replacements, keyed by the old forum id.
 */
function wd_feed_url_replacements()
{
    return array(
        '41' => 'https://community.wbce.org/rss/forum/sicherheitshinweise-security-advices-41',
        '2'  => 'https://community.wbce.org/rss/forum/ankuendigungen-announcements-2',
    );
}

/**
 * New URL for an old forum feed URL, or '' if $url is not one of them.
 */
function wd_feed_url_replacement($url)
{
    if (!preg_match('#^https?://forum\.wbce\.org/extern\.php\?(.*)$#i', trim((string) $url), $m)) {
        return '';
    }
    parse_str(str_replace('&amp;', '&', $m[1]), $q);
    $map = wd_feed_url_replacements();
    $fid = isset($q['fid']) ? (string) $q['fid'] : '';
    return isset($map[$fid]) ? $map[$fid] : '';
}

/**
 * Upgrade step: switch stored feed URLs to the new forum and mark the feeds
 * that already have a baseline as known (so the per-feed first-fetch rule
 * of wd_check_feeds() only applies to the replaced URLs). Idempotent.
 */
function wd_migrate_feeds()
{
    // Feeds that already recorded items keep reporting normally.
    // COUNT(*): get_one() returns '' or null for "no row" depending on the WBCE version.
    if ((int) wd_one("SELECT COUNT(*) FROM `" . WD_TBL_SETTINGS . "` WHERE `name`='st_feeds_known'", 0) === 0) {
        $known = array();
        foreach (wd_rows("SELECT DISTINCT `feed_url` FROM `" . WD_TBL_SEEN . "`") as $row) {
            if (wd_feed_url_replacement($row['feed_url']) === '') {
                $known[] = $row['feed_url'];
            }
        }
        wd_set('st_feeds_known', json_encode($known));
    }

    // Only a stored feed list needs rewriting; otherwise the new defaults apply.
    if ((int) wd_one("SELECT COUNT(*) FROM `" . WD_TBL_SETTINGS . "` WHERE `name`='feeds'", 0) > 0) {
        $feeds = wd_get_json('feeds');
        $changed = false;
        foreach ($feeds as $i => $feed) {
            $newUrl = isset($feed['url']) ? wd_feed_url_replacement($feed['url']) : '';
            if ($newUrl !== '') {
                $feeds[$i]['url'] = $newUrl;
                $changed = true;
            }
        }
        if ($changed) {
            // Drop entries that now point to the same feed twice.
            $out = array();
            $seenUrls = array();
            foreach ($feeds as $feed) {
                $u = isset($feed['url']) ? $feed['url'] : '';
                if ($u !== '' && isset($seenUrls[$u])) {
                    if (!empty($feed['enabled'])) {
                        $out[$seenUrls[$u]]['enabled'] = 1;
                    }
                    continue;
                }
                $seenUrls[$u] = count($out);
                $out[] = $feed;
            }
            wd_set('feeds', json_encode($out));
        }
    }

    // Seen rows of the old forum feeds can never match again.
    foreach (wd_rows("SELECT DISTINCT `feed_url` FROM `" . WD_TBL_SEEN . "`") as $row) {
        if (wd_feed_url_replacement($row['feed_url']) !== '') {
            wd_query("DELETE FROM `" . WD_TBL_SEEN . "` WHERE `feed_url`=?", array((string) $row['feed_url']));
        }
    }
}

/* ---------------------------------------------------------------------
 * Check: errorlogger log file
 * ------------------------------------------------------------------- */

function wd_check_errorlog(&$log, $baseline)
{
    if (!is_file(WD_ERRORLOG)) {
        wd_set('st_errorlog_present', '0');
        $log['errorlog'] = 'errorlogger log not found';
        return;
    }
    wd_set('st_errorlog_present', '1');
    clearstatcache();
    $size   = (int) filesize(WD_ERRORLOG);
    $offset = (int) wd_get('st_errorlog_offset');

    if ($baseline) {
        wd_set('st_errorlog_offset', $size);
        $log['errorlog'] = 'baseline';
        return;
    }
    if ($offset > $size) {          // log was cleared/rotated
        $offset = 0;
    }
    if ($size <= $offset) {
        $log['errorlog'] = 'no new lines';
        return;
    }
    $truncated = false;
    $start = $offset;
    if ($size - $offset > WD_ERRORLOG_MAX) {
        $start = $size - WD_ERRORLOG_MAX;
        $truncated = true;
    }
    $fh = fopen(WD_ERRORLOG, 'rb');
    if (!$fh) {
        $log['errorlog'] = 'not readable';
        return;
    }
    fseek($fh, $start);
    $chunk = (string) fread($fh, $size - $start);
    fclose($fh);
    wd_set('st_errorlog_offset', $size);

    $levels = wd_get_json('errorlog_levels');
    $counts = array();
    $hits   = array();
    $total  = 0;
    foreach (preg_split('/\r?\n/', $chunk) as $line) {
        if (!preg_match('/^(\S+)\s+\[([^\]]+)\]\s+(.*)$/', $line, $m)) {
            continue;
        }
        if ($m[2] === 'Visitor Request') {
            continue;
        }
        $total++;
        $sev = $m[2];
        $counts[$sev] = isset($counts[$sev]) ? $counts[$sev] + 1 : 1;
        if (!in_array($sev, $levels, true)) {
            continue;
        }
        $text = $m[3];
        // Error messages can leak secrets (e.g. a failed password_verify() call
        // that echoes its input) - redact rather than let them travel into a
        // notification or, worse, to a Hub.
        if (preg_match('/passw|token|secret|session|cookie|api[_-]?key|authori[sz]ation/i', $text)) {
            $text = wd_l('EV_ERRORLOG_REDACTED');
        }
        $hits[] = substr($m[1], 0, 16) . ' [' . $sev . '] ' . wd_cut($text, 120);
    }
    wd_set('st_errorlog_counts', json_encode($counts));
    $log['errorlog'] = $total . ' new, ' . count($hits) . ' relevant';

    if ($hits) {
        $msg = '- ' . implode("\n- ", array_slice($hits, 0, WD_EVENT_LINES));
        if (count($hits) > WD_EVENT_LINES) {
            $msg .= "\n… +" . (count($hits) - WD_EVENT_LINES);
        }
        if ($truncated) {
            $msg .= "\n(" . wd_l('EV_ERRORLOG_TRUNC') . ')';
        }
        wd_add_event('errorlog', 'warning', 'errorlog:' . time() . ':' . mt_rand(),
            sprintf(wd_l(count($hits) === 1 ? 'EV_ERRORLOG_TITLE_ONE' : 'EV_ERRORLOG_TITLE'), count($hits)), $msg);
    }
}

/* ---------------------------------------------------------------------
 * Check: group membership (count + sum of user_ids per group)
 * ------------------------------------------------------------------- */

function wd_group_snapshot(&$members)
{
    $snap    = array();
    $members = array();
    foreach (wd_rows("SELECT `group_id`, `name` FROM `" . TABLE_PREFIX . "groups`") as $g) {
        $gid = (int) $g['group_id'];
        $snap[$gid]    = array('name' => $g['name'], 'count' => 0, 'sum' => 0);
        $members[$gid] = array();
    }
    foreach (wd_rows("SELECT `user_id`, `group_id`, `groups_id`, `username`, `active` FROM `" . TABLE_PREFIX . "users`") as $u) {
        if (isset($u['active']) && (int) $u['active'] !== 1) {
            continue;                       // only active accounts count as members
        }
        $gids = array((int) $u['group_id']);
        if (!empty($u['groups_id'])) {
            foreach (explode(',', $u['groups_id']) as $x) {
                $gids[] = (int) $x;
            }
        }
        foreach (array_unique($gids) as $gid) {
            if (!isset($snap[$gid])) {
                continue;
            }
            $snap[$gid]['count']++;
            $snap[$gid]['sum'] += (int) $u['user_id'];
            $members[$gid][] = $u['username'];
        }
    }
    return $snap;
}

function wd_check_users(&$log, $baseline)
{
    $members = array();
    $snap = wd_group_snapshot($members);
    $prev = wd_get_json('st_groups');
    wd_set('st_groups', json_encode($snap));

    if ($baseline || !$prev) {
        $log['users'] = 'baseline';
        return;
    }
    $critical = array_map('intval', wd_get_json('critical_groups'));
    $changes  = 0;

    foreach ($snap as $gid => $s) {
        $p = isset($prev[$gid]) ? $prev[$gid] : array('count' => 0, 'sum' => 0);
        if ((int) $p['count'] === (int) $s['count'] && (int) $p['sum'] === (int) $s['sum']) {
            continue;
        }
        $changes++;
        $isCrit = in_array((int) $gid, $critical, true);
        $title  = sprintf(wd_l($isCrit ? 'EV_USERS_CRIT_TITLE' : 'EV_USERS_TITLE'), $s['name'], (int) $p['count'], (int) $s['count']);
        $msg    = $isCrit ? wd_l('EV_USERS_MEMBERS') . ': ' . implode(', ', $members[$gid]) : '';
        wd_add_event('users', $isCrit ? 'critical' : 'info', 'users:' . $gid . ':' . time(), $title, $msg);
    }
    foreach ($prev as $gid => $p) {
        if (!isset($snap[$gid])) {
            $changes++;
            $isCrit = in_array((int) $gid, $critical, true);
            wd_add_event('users', $isCrit ? 'critical' : 'info', 'users:del:' . $gid . ':' . time(),
                sprintf(wd_l('EV_GROUP_REMOVED'), $p['name']), '');
        }
    }
    $log['users'] = $changes . ' changes';
}

/* ---------------------------------------------------------------------
 * Notifications
 * ------------------------------------------------------------------- */

function wd_wb_object()
{
    global $admin, $wb;
    if (isset($admin) && is_object($admin) && method_exists($admin, 'mail')) {
        return $admin;
    }
    if (isset($wb) && is_object($wb) && method_exists($wb, 'mail')) {
        return $wb;
    }
    foreach (array('Wbce', 'wb') as $class) {
        if (class_exists($class)) {
            try {
                return new $class();
            } catch (Exception $e) {
            }
        }
    }
    return null;
}

function wd_channels_configured()
{
    return (wd_get('ntfy_enabled') === '1' && wd_get('ntfy_topic') !== '')
        || (wd_get('mail_enabled') === '1' && wd_get('mail_to') !== '');
}

/**
 * Send one message over every enabled channel. Returns true if at least one
 * channel succeeded; $errors collects per-channel failures.
 */
function wd_send($title, $body, $priority, &$errors, array $opts = array())
{
    $errors = array();
    $sent   = false;

    if (wd_get('ntfy_enabled') === '1' && wd_get('ntfy_topic') !== '') {
        $server = rtrim(wd_get('ntfy_server'), '/');
        if ($server === '') {
            $server = 'https://ntfy.sh';
        }
        $sev  = isset($opts['tag']) ? $opts['tag'] : '';
        $tags = array('critical' => 'rotating_light', 'warning' => 'warning');
        $msg  = array(
            'topic'    => wd_get('ntfy_topic'),
            'title'    => $title,
            'message'  => $body,
            'priority' => (int) $priority,
            'tags'     => array(isset($tags[$sev]) ? $tags[$sev] : ($priority >= 5 ? 'rotating_light' : 'dog')),
        );
        // No click target: tapping the notification only opens it, so it can be
        // read without a backend session. The login link has to be tapped on purpose.
        $login = wd_backend_login_url();
        if ($login !== '' && wd_is_valid_url($login)) {
            $msg['actions'] = array(array('action' => 'view', 'label' => wd_l('N_LOGIN_BACKEND'), 'url' => $login));
        }
        $payload = json_encode($msg);
        $headers = array('Content-Type: application/json');
        if (wd_get('ntfy_token') !== '') {
            $headers[] = 'Authorization: Bearer ' . wd_get('ntfy_token');
        }
        $r = wd_http($server . '/', 'POST', $payload, $headers);
        // Retry once on a connection-level failure (DNS/TLS/connect hiccup, code 0) -
        // never on a real HTTP error code from the server, retrying that won't help.
        if (!$r['ok'] && $r['code'] === 0) {
            usleep(400000);
            $r = wd_http($server . '/', 'POST', $payload, $headers);
        }
        if ($r['ok']) {
            $sent = true;
        } else {
            $errors[] = 'ntfy: HTTP ' . $r['code'] . ' ' . $r['error'] . ' ' . wd_cut(strip_tags($r['body']), 120);
        }
    }

    if (wd_get('mail_enabled') === '1' && wd_get('mail_to') !== '') {
        $obj = wd_wb_object();
        if ($obj) {
            $from = defined('SERVER_EMAIL') && SERVER_EMAIL !== '' ? SERVER_EMAIL : wd_get('mail_to');
            $ok   = false;
            try {
                // The core mailer sends HTML (nl2br body, strip_tags text part):
                // plain text must be escaped, or "<" from a log line breaks the mail.
                $html = isset($opts['html']) ? $opts['html'] : htmlspecialchars((string) $body, ENT_NOQUOTES, 'UTF-8');
                $ok = $obj->mail($from, wd_get('mail_to'), $title, $html, 'WBCE Watchdog');
            } catch (Exception $e) {
                $errors[] = 'mail: ' . $e->getMessage();
            }
            if ($ok) {
                $sent = true;
            } elseif (!$errors || substr(end($errors), 0, 5) !== 'mail:') {
                $errors[] = 'mail: send failed';
            }
        } else {
            $errors[] = 'mail: no mailer available';
        }
    }

    if (!$sent && !$errors) {
        $errors[] = 'no channel configured';
    }
    return $sent;
}

/**
 * Backend page of this installation's Watchdog (events tab), used as the
 * link at the end of mails.
 */
/**
 * Login page of this installation's backend (link in ntfy messages).
 */
function wd_backend_login_url()
{
    $admin = defined('ADMIN_URL') ? ADMIN_URL : (defined('WB_URL') ? WB_URL . '/admin' : '');
    return $admin === '' ? '' : rtrim($admin, '/') . '/login/index.php';
}

function wd_backend_events_url()
{
    $admin = defined('ADMIN_URL') ? ADMIN_URL : (defined('WB_URL') ? WB_URL . '/admin' : '');
    return $admin === '' ? '' : rtrim($admin, '/') . '/admintools/tool.php?tool=' . WD_MODULE_DIR . '&tab=events';
}

/**
 * Splits events into groups: this installation first, then one group per
 * satellite (event_key "sat<ID>:…", title prefixed "[Name] "). Inside a
 * group: critical, warning, info, then oldest first.
 */
function wd_group_events(array $events)
{
    $names = array();
    if (wd_mode() === 'hub') {
        foreach (wd_satellites() as $s) {
            $names[(int) $s['id']] = $s['name'];
        }
    }
    $rank   = array('critical' => 0, 'warning' => 1, 'info' => 2);
    $groups = array('' => array());
    foreach ($events as $e) {
        $gid   = '';
        $title = (string) $e['title'];
        if (preg_match('/^sat(\d+):/', (string) $e['event_key'], $m)) {
            $sid  = (int) $m[1];
            $name = isset($names[$sid]) ? $names[$sid] : '';
            if ($name === '' && preg_match('/^\[([^\]]+)\]\s/', $title, $t)) {
                $name = $t[1];
            }
            $gid = $name !== '' ? $name : '#' . $sid;
            if (strpos($title, '[' . $gid . '] ') === 0) {
                $title = substr($title, strlen($gid) + 3);
            }
        }
        $e['title'] = $title;
        $groups[$gid][] = $e;
    }
    foreach ($groups as $gid => $list) {
        usort($list, function ($a, $b) use ($rank) {
            $ra = isset($rank[$a['severity']]) ? $rank[$a['severity']] : 3;
            $rb = isset($rank[$b['severity']]) ? $rank[$b['severity']] : 3;
            if ($ra !== $rb) {
                return $ra - $rb;
            }
            return (int) $a['created'] - (int) $b['created'];
        });
        $groups[$gid] = $list;
    }
    if (!$groups['']) {
        unset($groups['']);
    }
    return $groups;
}

function wd_sev_label($sev)
{
    $k = 'SEV_' . strtoupper((string) $sev);
    $l = wd_l($k);
    return $l === $k ? (string) $sev : $l;
}

function wd_cat_label($cat)
{
    $k = 'CAT_' . strtoupper((string) $cat);
    $l = wd_l($k);
    return $l === $k ? (string) $cat : $l;
}

/**
 * Shortens a multi-line message to $maxLines lines / $maxChars characters.
 */
function wd_clip_message($text, $maxLines, $maxChars)
{
    $len   = function ($s) { return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s); };
    $lines = explode("\n", trim(str_replace("\r", '', (string) $text)));
    $keep  = array();
    $used  = 0;
    foreach ($lines as $line) {
        if (count($keep) >= $maxLines || ($keep && $used + $len($line) > $maxChars)) {
            break;
        }
        $keep[] = $line;
        $used  += $len($line) + 1;
    }
    // Whole lines are dropped; only a single over-long first line gets cut.
    if (count($keep) === 1 && $len($keep[0]) > $maxChars) {
        $keep[0] = wd_cut($keep[0], $maxChars);
    }
    $rest = count($lines) - count($keep);
    return implode("\n", $keep) . ($rest > 0 ? "\n… +" . $rest : '');
}

/**
 * Plain-text body for ntfy. ntfy turns messages over 4096 bytes into a file
 * attachment, so the body stops before that and points to the backend.
 */
function wd_format_events_text(array $events, $maxBytes = 3600)
{
    $marks  = array('critical' => '🔴', 'warning' => '🟠', 'info' => '🔵');
    $groups = wd_group_events($events);
    $multi  = count($groups) > 1 || !isset($groups['']);
    $out    = '';
    $shown  = 0;
    foreach ($groups as $gid => $list) {
        $head = $multi ? '— ' . ($gid === '' ? wd_l('N_GROUP_SELF') : sprintf(wd_l('N_GROUP_SAT'), $gid)) . " —\n" : '';
        foreach ($list as $e) {
            $item = (isset($marks[$e['severity']]) ? $marks[$e['severity']] . ' ' : '')
                . wd_sev_label($e['severity']) . ' · ' . wd_cat_label($e['category']) . "\n"
                . $e['title'];
            if (trim((string) $e['message']) !== '') {
                $item .= "\n" . wd_clip_message($e['message'], 4, 400);
            }
            $add = ($out === '' ? '' : "\n\n") . $head . $item;
            if ($shown > 0 && strlen($out . $add) > $maxBytes) {
                break 2;
            }
            $out  .= $add;
            $head  = '';
            $shown++;
        }
    }
    $rest = count($events) - $shown;
    if ($rest > 0) {
        $out .= "\n\n" . sprintf(wd_l($rest === 1 ? 'N_MORE_ONE' : 'N_MORE'), $rest);
    }
    $login = wd_backend_login_url();
    if ($login !== '') {
        $out .= "\n\n" . wd_l('N_LOGIN_BACKEND') . ': ' . $login;
    }
    return $out;
}

/**
 * HTML body for mail. The core mailer sends HTML with nl2br($message) as body
 * and strip_tags($message) as text part, so line breaks are plain "\n" (no
 * <br>, no block elements) and every link shows its URL as text.
 */
function wd_format_events_html(array $events)
{
    // Only what HTML needs: <, > and an & that would start an entity. A bare &
    // stays, so links in the text part (strip_tags) can still be copied.
    $esc    = function ($s) {
        $s = preg_replace('/&(?=#?[a-z0-9]+;)/i', '&amp;', (string) $s);
        return str_replace(array('<', '>'), array('&lt;', '&gt;'), $s);
    };
    $attr   = function ($s) { return str_replace(array('"', '<', '>'), array('%22', '%3C', '%3E'), (string) $s); };
    $colors = array('critical' => '#b02a37', 'warning' => '#8a5300', 'info' => '#2c5d8f');
    $groups = wd_group_events($events);
    $multi  = count($groups) > 1 || !isset($groups['']);
    $n      = count($events);
    $out    = '<b style="font-size:16px">' . $esc('WBCE Watchdog · ' . wd_site_name()) . '</b>' . "\n"
            . $esc(sprintf(wd_l($n === 1 ? 'N_COUNT_ONE' : 'N_COUNT'), $n)) . "\n";
    foreach ($groups as $gid => $list) {
        if ($multi) {
            $out .= "\n" . '<b style="font-size:15px">' . $esc($gid === '' ? wd_l('N_GROUP_SELF') : sprintf(wd_l('N_GROUP_SAT'), $gid)) . '</b>' . "\n";
        }
        foreach ($list as $e) {
            $c    = isset($colors[$e['severity']]) ? $colors[$e['severity']] : '#555555';
            $out .= "\n" . '<span style="color:' . $c . ';font-weight:bold">■ ' . $esc(wd_sev_label($e['severity'])) . '</span>'
                  . ' · ' . $esc(wd_cat_label($e['category'])) . "\n"
                  . '<b>' . $esc($e['title']) . '</b>';
            $msg = trim((string) $e['message']);
            if ($msg !== '') {
                if (preg_match('#^https?://\S+$#i', $msg)) {
                    $out .= "\n" . '<a href="' . $attr($msg) . '">' . $esc($msg) . '</a>';
                } else {
                    $out .= "\n" . '<span style="font-family:monospace;font-size:13px;color:#333333">'
                          . $esc(wd_clip_message($msg, 12, 2000)) . '</span>';
                }
            }
            $out .= "\n";
        }
    }
    $url = wd_backend_events_url();
    if ($url !== '') {
        $out .= "\n" . $esc(wd_l('N_OPEN_BACKEND')) . ': <a href="' . $attr($url) . '">' . $esc($url) . '</a>' . "\n";
    }
    $out .= '<small style="color:#555555">' . $esc(sprintf(wd_l('N_FOOTER'), WD_VERSION, wd_site_name())) . '</small>';
    return $out;
}

/**
 * Highest severity among $events ('' for none).
 */
function wd_max_severity(array $events)
{
    $rank = array('info' => 1, 'warning' => 2, 'critical' => 3);
    $max  = '';
    foreach ($events as $e) {
        $s = isset($e['severity']) ? $e['severity'] : '';
        if (isset($rank[$s]) && ($max === '' || $rank[$s] > $rank[$max])) {
            $max = $s;
        }
    }
    return $max;
}

/**
 * Sends a batch of events over all channels (text for ntfy, HTML for mail).
 */
function wd_send_events($title, array $events, $priority, &$errors)
{
    return wd_send($title, wd_format_events_text($events), $priority, $errors, array(
        'html' => wd_format_events_html($events),
        'tag'  => wd_max_severity($events),
    ));
}

/**
 * Subject of the immediate alert: what it is about, from the categories of
 * the events ("KRITISCH: Kerndateien"), plus their number if more than one.
 */
function wd_critical_title(array $events)
{
    $cats = array();
    foreach ($events as $e) {
        $cats[wd_cat_label(isset($e['category']) ? $e['category'] : '')] = true;
    }
    $title = sprintf(wd_l('N_CRITICAL_TITLE'), implode(', ', array_keys($cats)));
    if (count($events) > 1) {
        $title .= ' · ' . sprintf(wd_l('N_COUNT'), count($events));
    }
    return '[' . wd_site_name() . '] ' . $title;
}

function wd_process_notifications(&$log)
{
    $allErrors = array();

    $crit = wd_pending(true);
    if ($crit) {
        $title = wd_critical_title($crit);
        if (wd_send_events($title, $crit, 5, $errs)) {
            wd_mark_notified($crit);
            wd_set('st_last_notify_critical', time());
        }
        $allErrors = array_merge($allErrors, $errs);
        $log['notify_critical'] = $errs ? implode('; ', $errs) : 'sent ' . count($crit);
    }

    $rest = wd_pending(false);
    if ($rest) {
        $waited = time() - (int) wd_get('st_last_notify');
        if ($waited >= (int) wd_get('notify_interval')) {
            $title = '[' . wd_site_name() . '] ' . sprintf(wd_l(count($rest) === 1 ? 'N_DIGEST_TITLE_ONE' : 'N_DIGEST_TITLE'), count($rest));
            if (wd_send_events($title, $rest, 3, $errs)) {
                wd_mark_notified($rest);
                wd_set('st_last_notify', time());
            }
            $allErrors = array_merge($allErrors, $errs);
            $log['notify'] = $errs ? implode('; ', $errs) : 'sent ' . count($rest);
        } else {
            $log['notify'] = 'waiting (' . count($rest) . ' pending)';
        }
    }
    wd_set('st_notify_errors', json_encode($allErrors));
}

/* ---------------------------------------------------------------------
 * Federation (Phase 2) – Standalone / Satellite / Hub
 *
 * Satellite: never notifies locally. Exposes satellite_api.php (Bearer
 * auth with sat_api_key, generated here) for the Hub to pull pending
 * events from; auto-acks them as "notified" the moment they're read.
 * On a fresh critical event it pings hub_trigger.php on the Hub (just
 * the trigger_token, no payload) so the Hub doesn't wait for its next
 * regular poll.
 *
 * Hub: polls each satellite in wd_run(), imports whatever it reports
 * as ordinary local events (category 'satellite', title prefixed with
 * the satellite's name) - that way the existing batching/critical/
 * notify pipeline handles them for free, no parallel code path needed.
 * ------------------------------------------------------------------- */

function wd_gen_token($bytes = 32)
{
    return bin2hex(random_bytes($bytes));
}

function wd_mode()
{
    $m = wd_get('mode', 'standalone');
    return in_array($m, array('standalone', 'satellite', 'hub'), true) ? $m : 'standalone';
}

/* --- Satellite side ---------------------------------------------------- */

function wd_satellite_own_url()
{
    return (defined('WB_URL') ? WB_URL : '') . '/modules/' . WD_MODULE_DIR . '/satellite_api.php';
}

function wd_get_bearer_token()
{
    $auth = '';
    if (!empty($_SERVER['HTTP_AUTHORIZATION'])) {
        $auth = $_SERVER['HTTP_AUTHORIZATION'];
    } elseif (!empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
        // Common fallback when the web server strips Authorization headers
        // from plain PHP-FPM requests unless explicitly passed through.
        $auth = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
    } elseif (function_exists('getallheaders')) {
        foreach (getallheaders() as $k => $v) {
            if (strcasecmp($k, 'Authorization') === 0) {
                $auth = $v;
                break;
            }
        }
    }
    return preg_match('/Bearer\s+(.+)/i', $auth, $m) ? trim($m[1]) : '';
}

/**
 * Called by satellite_api.php. Runs the local check cycle if due (same
 * rule as a normal page hit), then hands back every still-unreported
 * event and immediately marks them notified: this request *is* the
 * report, so once it's answered they're consumed.
 */
function wd_satellite_build_response()
{
    wd_run(false);
    $events = wd_pending();
    $out = array();
    foreach ($events as $e) {
        $out[] = array(
            'id'       => (int) $e['id'],
            'category' => $e['category'],
            'severity' => $e['severity'],
            'title'    => $e['title'],
            'message'  => $e['message'],
            'created'  => (int) $e['created'],
        );
    }
    wd_mark_notified($events);
    return array(
        'ok'              => true,
        'name'            => wd_site_name(),
        'wbce_version'    => wd_installed_version(),
        'php_version'     => PHP_VERSION,
        'latest_release'  => wd_get('st_latest_release'),
        'admin_url'       => defined('ADMIN_URL') ? ADMIN_URL : '',
        'events'          => $out,
        'reported_at'     => time(),
    );
}

/**
 * Fires the "I have something" ping toward the Hub - a plain GET
 * carrying only the trigger_token, no event data. Rate-limited so a
 * Hub that's down for a while doesn't get hammered every check cycle.
 */
function wd_satellite_maybe_ping()
{
    if (wd_get('sat_hub_url') === '' || wd_get('sat_hub_token') === '') {
        return;
    }
    if (!wd_pending(true)) {
        return;
    }
    $cooldown = 300;
    if (time() - (int) wd_get('st_last_hub_ping') < $cooldown) {
        return;
    }
    wd_set('st_last_hub_ping', time());
    $url = rtrim(wd_get('sat_hub_url'), '/') . '?t=' . urlencode(wd_get('sat_hub_token'));
    wd_http($url, 'GET', null, array(), 5);
}

/**
 * Detects the web server software from $_SERVER, informational only - the
 * real answer to "will Bearer-token auth work here" is wd_selftest_auth_header().
 */
function wd_server_software()
{
    return isset($_SERVER['SERVER_SOFTWARE']) ? $_SERVER['SERVER_SOFTWARE'] : '';
}

/**
 * Empirical, server-agnostic dependency check: calls this instance's own
 * satellite_api.php over real HTTP and asks whether an Authorization
 * header arrived. Tests actual behaviour instead of guessing it from
 * $_SERVER['SERVER_SOFTWARE'].
 */
function wd_selftest_auth_header()
{
    $url = wd_satellite_own_url() . '?selftest=1';
    $r   = wd_http($url, 'GET', null, array('Authorization: Bearer selftest-probe'), 8);
    $ok  = false;
    if ($r['ok']) {
        $data = json_decode($r['body'], true);
        $ok = is_array($data) && !empty($data['header_seen']);
    }
    wd_set('st_selftest_auth', $ok ? '1' : '0');
    wd_set('st_selftest_at', time());
    wd_set('st_selftest_raw', $r['ok'] ? '' : wd_cut('HTTP ' . $r['code'] . ' ' . $r['error'], 150));
    return $ok;
}

/* --- Hub side ------------------------------------------------------------ */

function wd_satellites()
{
    return wd_rows("SELECT * FROM `" . WD_TBL_SATELLITES . "` ORDER BY `name` ASC");
}

function wd_satellite_by_trigger_token($token)
{
    if ($token === '') {
        return null;
    }
    $rows = wd_rows("SELECT * FROM `" . WD_TBL_SATELLITES . "` WHERE `trigger_token`=? LIMIT 1", array((string) $token));
    return $rows ? $rows[0] : null;
}

/**
 * Registers a new satellite. The API key is pasted in by the admin
 * (generated on the satellite's own settings page); the trigger_token
 * is generated *here* and handed back so it can be copied over to the
 * satellite's "Hub-Trigger" fields - each direction owns its own secret.
 */
function wd_satellite_add($name, $url, $apiKey, $pollInterval = 0)
{
    $token = wd_gen_token(24);
    $ok = wd_query("INSERT INTO `" . WD_TBL_SATELLITES . "`
        (`name`, `url`, `api_key`, `trigger_token`, `poll_interval`, `enabled`, `created`)
        VALUES (?, ?, ?, ?, ?, 1, ?)",
        array(wd_cut($name, 100), wd_cut($url, 255), (string) $apiKey, $token, (int) $pollInterval, time())) !== false;
    return $ok ? $token : false;
}

/**
 * Updates only whitelisted columns - $fields is built from our own code
 * everywhere it's called, never from a raw user array, but a whitelist
 * costs nothing and rules out ever writing to an arbitrary column.
 */
function wd_satellite_update($id, array $fields)
{
    $allowed = array('name', 'url', 'api_key', 'trigger_token', 'poll_interval', 'enabled', 'urgent',
                      'last_polled', 'last_status', 'last_error', 'last_data');
    $set    = array();
    $params = array();
    foreach ($fields as $k => $v) {
        if (in_array($k, $allowed, true)) {
            $set[]    = "`" . $k . "`=?";
            $params[] = (string) $v;
        }
    }
    if (!$set) {
        return false;
    }
    $params[] = (int) $id;
    return wd_query("UPDATE `" . WD_TBL_SATELLITES . "` SET " . implode(', ', $set) . " WHERE `id`=?", $params) !== false;
}

function wd_satellite_delete($id)
{
    wd_query("DELETE FROM `" . WD_TBL_SAT_POLLS . "` WHERE `sat_id`=" . (int) $id);
    return wd_query("DELETE FROM `" . WD_TBL_SATELLITES . "` WHERE `id`=" . (int) $id) !== false;
}

/**
 * One row per poll for the Satellites tab (history strip, availability,
 * outages, response time). $severity = highest severity among the events
 * imported by this poll ('' if none), $urgent = poll was triggered by the
 * satellite's wake-up ping.
 */
function wd_sat_poll_log($satId, $result, $severity, $urgent, $ms, $error = '')
{
    wd_query("INSERT INTO `" . WD_TBL_SAT_POLLS . "` (`sat_id`, `polled_at`, `result`, `severity`, `urgent`, `ms`, `error`)
        VALUES (?, ?, ?, ?, ?, ?, ?)",
        array((int) $satId, time(), $result === 'fail' ? 'fail' : 'ok', (string) $severity,
              $urgent ? 1 : 0, max(0, (int) $ms), wd_cut($error, 255)));
}

/**
 * Pulls one satellite's report and imports its events as ordinary local
 * events (dedup key ties them to this satellite + its own event id, so
 * a satellite resending after a dropped response never double-imports).
 */
function wd_hub_poll_one(array $sat)
{
    $now    = time();
    $urgent = (int) $sat['urgent'] === 1;
    $t0     = microtime(true);
    $r      = wd_http(rtrim($sat['url'], '/'), 'GET', null, array('Authorization: Bearer ' . $sat['api_key']), 12);
    $ms     = (int) round((microtime(true) - $t0) * 1000);
    if (!$r['ok']) {
        $err = wd_cut('HTTP ' . $r['code'] . ' ' . $r['error'], 200);
        wd_satellite_update((int) $sat['id'], array('last_polled' => $now, 'last_status' => 'error', 'last_error' => $err));
        wd_sat_poll_log($sat['id'], 'fail', '', $urgent, $ms, $err);
        return false;
    }
    $data = json_decode($r['body'], true);
    if (!is_array($data) || empty($data['ok'])) {
        wd_satellite_update((int) $sat['id'], array(
            'last_polled' => $now, 'last_status' => 'error', 'last_error' => 'invalid response',
        ));
        wd_sat_poll_log($sat['id'], 'fail', '', $urgent, $ms, 'invalid response');
        return false;
    }
    $imported = 0;
    $rank     = array('' => 0, 'info' => 1, 'warning' => 2, 'critical' => 3);
    $maxSev   = '';
    $hubFeeds = wd_hub_watches_feeds();
    if (!empty($data['events']) && is_array($data['events'])) {
        foreach ($data['events'] as $e) {
            if (empty($e['id'])) {
                continue;
            }
            $key   = 'sat' . (int) $sat['id'] . ':' . (int) $e['id'];
            $title = '[' . $sat['name'] . '] ' . (isset($e['title']) ? $e['title'] : '');
            $sev   = isset($e['severity']) && in_array($e['severity'], array('info', 'warning', 'critical'), true) ? $e['severity'] : 'info';
            $cat   = isset($e['category']) ? $e['category'] : 'satellite';
            $msg   = isset($e['message']) ? (string) $e['message'] : '';
            if ($cat === 'feed') {
                // Forum posts are the same for every installation: report them once.
                if ($hubFeeds) {
                    continue;
                }
                $key   = 'satfeed:' . sha1((isset($e['title']) ? $e['title'] : '') . '|' . $msg);
                $title = isset($e['title']) ? $e['title'] : '';
            }
            if (wd_add_event($cat, $sev, $key, $title, $msg)) {
                $imported++;
                if ($rank[$sev] > $rank[$maxSev]) {
                    $maxSev = $sev;
                }
            }
        }
    }
    wd_satellite_update((int) $sat['id'], array(
        'last_polled' => $now, 'last_status' => 'ok', 'last_error' => '', 'urgent' => 0,
        'last_data'   => json_encode(array(
            'wbce_version'   => isset($data['wbce_version']) ? $data['wbce_version'] : '',
            'latest_release' => isset($data['latest_release']) ? $data['latest_release'] : '',
            'php_version'    => isset($data['php_version']) ? $data['php_version'] : '',
            'admin_url'      => isset($data['admin_url']) && is_string($data['admin_url']) ? wd_cut($data['admin_url'], 255) : '',
        )),
    ));
    wd_sat_poll_log($sat['id'], 'ok', $maxSev, $urgent, $ms);
    return $imported;
}

/**
 * Backend (login) URL of a satellite. Prefers the ADMIN_URL the satellite
 * reported (0.8.0+), but only on the same host as its endpoint, so a
 * satellite cannot plant a link to another site. Older satellites: derived
 * from the endpoint URL. '' if neither works.
 */
function wd_sat_backend_url(array $sat)
{
    $api  = (string) $sat['url'];
    $host = strtolower((string) parse_url($api, PHP_URL_HOST));
    if ($host === '') {
        return '';
    }
    $data = json_decode((string) (isset($sat['last_data']) ? $sat['last_data'] : ''), true);
    if (is_array($data) && !empty($data['admin_url']) && is_string($data['admin_url'])) {
        $u = rtrim($data['admin_url'], '/') . '/';
        if (wd_is_valid_url($u) && strtolower((string) parse_url($u, PHP_URL_HOST)) === $host) {
            return $u;
        }
    }
    $base = preg_replace('#/modules/[^/]+/satellite_api\.php(?:[?\#].*)?$#i', '', $api);
    if ($base === $api || !wd_is_valid_url($base . '/admin/')) {
        return '';
    }
    return $base . '/admin/';
}

/**
 * True if this installation checks at least one forum feed itself. A Hub
 * that does drops the feed events of its satellites (same posts again).
 */
function wd_hub_watches_feeds()
{
    if (wd_get('chk_feeds') !== '1') {
        return false;
    }
    foreach (wd_get_json('feeds') as $feed) {
        if (!empty($feed['enabled']) && !empty($feed['url'])) {
            return true;
        }
    }
    return false;
}

function wd_hub_due_satellites($force = false)
{
    $global = (int) wd_get('hub_poll_interval', 3600);
    $due = array();
    foreach (wd_satellites() as $sat) {
        if ((int) $sat['enabled'] !== 1) {
            continue;
        }
        if ($force || (int) $sat['urgent'] === 1) {
            $due[] = $sat;
            continue;
        }
        $interval = (int) $sat['poll_interval'] > 0 ? (int) $sat['poll_interval'] : $global;
        if (time() - (int) $sat['last_polled'] >= $interval) {
            $due[] = $sat;
        }
    }
    return $due;
}

/**
 * Polls all due satellites; $force polls every enabled one (button
 * "poll all now"), regardless of its interval.
 */
function wd_hub_poll_all(&$log, $force = false)
{
    $due = wd_hub_due_satellites($force);
    $ok = 0;
    $err = 0;
    $events = 0;
    foreach ($due as $sat) {
        $r = wd_hub_poll_one($sat);
        if ($r === false) {
            $err++;
        } else {
            $ok++;
            $events += $r;
        }
    }
    $log['federation'] = count($due) . ' polled (' . $ok . ' ok, ' . $err . ' failed, ' . $events . ' events)';
    // Drop history older than WD_SAT_HISTORY_DAYS, at most once a day.
    if (time() - (int) wd_get('st_polls_pruned') > 86400) {
        wd_query("DELETE FROM `" . WD_TBL_SAT_POLLS . "` WHERE `polled_at` < " . (time() - WD_SAT_HISTORY_DAYS * 86400));
        wd_set('st_polls_pruned', time());
    }
}

/* ---------------------------------------------------------------------
 * Satellite history (Satellites tab)
 * ------------------------------------------------------------------- */

function wd_satellite_by_id($id)
{
    $rows = wd_rows("SELECT * FROM `" . WD_TBL_SATELLITES . "` WHERE `id`=" . (int) $id . " LIMIT 1");
    return $rows ? $rows[0] : null;
}

/**
 * Time ranges of the history strip: one bar stands for $size seconds,
 * $count bars per range - so a row keeps its width from 48 hours to a year.
 */
function wd_sat_ranges()
{
    return array(
        '48h' => array('size' => 3600,   'count' => 48, 'label' => 'RANGE_48H'),
        '7d'  => array('size' => 14400,  'count' => 42, 'label' => 'RANGE_7D'),
        '30d' => array('size' => 86400,  'count' => 30, 'label' => 'RANGE_30D'),
        '90d' => array('size' => 86400,  'count' => 90, 'label' => 'RANGE_90D'),
        '1y'  => array('size' => 604800, 'count' => 52, 'label' => 'RANGE_1Y'),
    );
}

/**
 * Start of the first bar. Bars are aligned to local midnight (hour bars to
 * the full hour) and the last bar contains "now". Across a DST change a day
 * bar is off by one hour - irrelevant for a status overview.
 */
function wd_sat_range_start($key)
{
    $all = wd_sat_ranges();
    $r   = $all[$key];
    $now = time();
    if ($r['size'] === 3600) {
        $end = (int) (floor($now / 3600) * 3600) + 3600;
    } else {
        $midnight = mktime(0, 0, 0, (int) date('n', $now), (int) date('j', $now), (int) date('Y', $now));
        $step = min($r['size'], 86400);
        $end  = $midnight + ((int) floor(($now - $midnight) / $step) + 1) * $step;
    }
    return $end - $r['count'] * $r['size'];
}

/**
 * Aggregated bars of all satellites for one range:
 * [sat_id][bar index] = array(n, fail, crit, warn) - crit counts critical
 * events and wake-up pings, warn counts polls that brought warnings.
 */
function wd_sat_history($key, $satId = 0)
{
    $all   = wd_sat_ranges();
    $size  = $all[$key]['size'];
    $start = wd_sat_range_start($key);
    $rows = wd_rows("SELECT `sat_id`, FLOOR((`polled_at` - " . $start . ") / " . $size . ") AS `b`, COUNT(*) AS `n`,
            SUM(CASE WHEN `result`='fail' THEN 1 ELSE 0 END) AS `f`,
            SUM(CASE WHEN `result`='ok' AND (`severity`='critical' OR `urgent`=1) THEN 1 ELSE 0 END) AS `c`,
            SUM(CASE WHEN `result`='ok' AND `severity`='warning' AND `urgent`=0 THEN 1 ELSE 0 END) AS `w`
        FROM `" . WD_TBL_SAT_POLLS . "`
        WHERE `polled_at` >= " . $start . ($satId > 0 ? " AND `sat_id`=" . (int) $satId : '') . "
        GROUP BY `sat_id`, `b`");
    $out = array();
    foreach ($rows as $r) {
        $out[(int) $r['sat_id']][(int) $r['b']] = array((int) $r['n'], (int) $r['f'], (int) $r['c'], (int) $r['w']);
    }
    return $out;
}

/** Share of successful polls in percent since $since, null without polls. */
function wd_sat_availability($satId, $since)
{
    $rows = wd_rows("SELECT COUNT(*) AS `n`, SUM(CASE WHEN `result`='fail' THEN 1 ELSE 0 END) AS `f`
        FROM `" . WD_TBL_SAT_POLLS . "` WHERE `sat_id`=" . (int) $satId . " AND `polled_at` >= " . (int) $since);
    $n = $rows ? (int) $rows[0]['n'] : 0;
    return $n > 0 ? 100 * ($n - (int) $rows[0]['f']) / $n : null;
}

/**
 * Outages = runs of consecutive failed polls, newest first. 'end' is the
 * first successful poll afterwards (0 while the outage lasts).
 */
function wd_sat_outages($satId, $since)
{
    $out = array();
    $cur = null;
    foreach (wd_rows("SELECT `polled_at`, `result`, `error` FROM `" . WD_TBL_SAT_POLLS . "`
            WHERE `sat_id`=" . (int) $satId . " AND `polled_at` >= " . (int) $since . " ORDER BY `polled_at` ASC") as $p) {
        if ($p['result'] === 'fail') {
            if ($cur === null) {
                $cur = array('start' => (int) $p['polled_at'], 'end' => 0, 'polls' => 0, 'error' => $p['error']);
            }
            $cur['polls']++;
        } elseif ($cur !== null) {
            $cur['end'] = (int) $p['polled_at'];
            $out[] = $cur;
            $cur = null;
        }
    }
    if ($cur !== null) {
        $out[] = $cur;
    }
    return array_reverse($out);
}

/** Time of the first failed poll of the current outage (0 if reachable). */
function wd_sat_down_since($satId)
{
    $lastOk = (int) wd_one("SELECT MAX(`polled_at`) FROM `" . WD_TBL_SAT_POLLS . "` WHERE `sat_id`=" . (int) $satId . " AND `result`='ok'", 0);
    return (int) wd_one("SELECT MIN(`polled_at`) FROM `" . WD_TBL_SAT_POLLS . "` WHERE `sat_id`=" . (int) $satId . " AND `result`='fail' AND `polled_at` > " . $lastOk, 0);
}

/** Last $limit polls, oldest first (response time chart). */
function wd_sat_recent_polls($satId, $limit = 48)
{
    return array_reverse(wd_rows("SELECT `polled_at`, `result`, `ms`, `error` FROM `" . WD_TBL_SAT_POLLS . "`
        WHERE `sat_id`=" . (int) $satId . " ORDER BY `polled_at` DESC LIMIT " . (int) $limit));
}

/** Imported events of one satellite since $since: array(severity => count). */
function wd_sat_event_counts($satId, $since)
{
    $out = array();
    foreach (wd_rows("SELECT `severity`, COUNT(*) AS `n` FROM `" . WD_TBL_EVENTS . "`
            WHERE `event_key` LIKE 'sat" . (int) $satId . ":%' AND `created` >= " . (int) $since . " GROUP BY `severity`") as $r) {
        $out[$r['severity']] = (int) $r['n'];
    }
    return $out;
}

function wd_sat_recent_events($satId, $limit = 10)
{
    return wd_rows("SELECT * FROM `" . WD_TBL_EVENTS . "` WHERE `event_key` LIKE 'sat" . (int) $satId . ":%'
        ORDER BY `created` DESC, `id` DESC LIMIT " . (int) $limit);
}

/**
 * Overall state of a satellite for badge, sort order and the reason line:
 * off (disabled) | new (never polled) | err (last poll failed) |
 * urg (wake-up ping waiting) | upd (older WBCE than latest release) | ok
 */
function wd_sat_state(array $sat)
{
    if ((int) $sat['enabled'] !== 1) {
        return 'off';
    }
    if ((int) $sat['last_polled'] === 0) {
        return 'new';
    }
    if ($sat['last_status'] === 'error') {
        return 'err';
    }
    if ((int) $sat['urgent'] === 1) {
        return 'urg';
    }
    $d = json_decode((string) $sat['last_data'], true);
    $have   = is_array($d) && !empty($d['wbce_version']) ? $d['wbce_version'] : '';
    $latest = is_array($d) && !empty($d['latest_release']) ? $d['latest_release'] : wd_get('st_latest_release');
    if ($have !== '' && $latest !== '' && version_compare($latest, $have, '>')) {
        return 'upd';
    }
    return 'ok';
}

/* ---------------------------------------------------------------------
 * Run orchestration
 * ------------------------------------------------------------------- */

function wd_is_due()
{
    wd_settings();
    // Tables missing (failed install, manual drop): never fall back to
    // defaults, that would trigger a run on every request.
    if ($GLOBALS['wd_db_error'] !== '' || wd_get('enabled') !== '1') {
        return false;
    }
    return (time() - (int) wd_get('st_last_check')) >= (int) wd_get('check_interval');
}

/**
 * Runs all enabled checks + notification pass. Guarded by a lock file so
 * concurrent requests never run twice. $force ignores the check interval.
 */
function wd_run($force = false)
{
    $fh = @fopen(WD_LOCK_FILE, 'c');
    if ($fh && !flock($fh, LOCK_EX | LOCK_NB)) {
        fclose($fh);
        return array('skipped' => 'locked');
    }
    wd_settings(true);
    if (!$force && !wd_is_due()) {
        if ($fh) { flock($fh, LOCK_UN); fclose($fh); }
        return array('skipped' => 'not due');
    }
    wd_set('st_last_check', time());
    $baseline = wd_get('st_baseline_done') !== '1';
    $log = array('started' => time(), 'baseline' => $baseline ? 1 : 0, 'forced' => $force ? 1 : 0);

    $checks = array('update' => 'wd_check_update', 'feeds' => 'wd_check_feeds', 'errorlog' => 'wd_check_errorlog', 'users' => 'wd_check_users');
    if (wd_integrity_supported()) {
        $checks['integrity'] = 'wd_check_integrity';
    }
    foreach ($checks as $key => $fn) {
        if (wd_get('chk_' . $key) !== '1') {
            $log[$key] = 'disabled';
            continue;
        }
        try {
            $fn($log, $baseline);
        } catch (Exception $e) {
            $log[$key] = 'EXCEPTION ' . $e->getMessage();
        }
    }
    if ($baseline) {
        wd_set('st_baseline_done', '1');
    }

    $mode = wd_mode();
    if ($mode === 'hub') {
        try {
            wd_hub_poll_all($log);
        } catch (Exception $e) {
            $log['federation'] = 'EXCEPTION ' . $e->getMessage();
        }
    }
    if ($mode === 'satellite') {
        // Never notify locally in Satellite mode (that's what Standalone is
        // for) - only wake the Hub if a critical event is waiting for it.
        try {
            wd_satellite_maybe_ping();
        } catch (Exception $e) {
        }
        $log['notify'] = 'suppressed (satellite mode)';
        // No local send is attempted in this mode - clear any leftover error
        // from before the mode switch, or it would show forever (nothing
        // else ever touches this key while mode stays 'satellite').
        wd_set('st_notify_errors', '[]');
    } else {
        try {
            wd_process_notifications($log);
        } catch (Exception $e) {
            $log['notify'] = 'EXCEPTION ' . $e->getMessage();
        }
    }
    $log['finished'] = time();
    wd_set('st_last_run', json_encode($log));

    if ($fh) {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
    return $log;
}

/**
 * Shutdown handler used by preinit.php: hand the page to the visitor first,
 * then do the (possibly slow) network work.
 */
function wd_shutdown_run()
{
    ignore_user_abort(true);
    @set_time_limit(90);
    while (ob_get_level() > 0) {
        @ob_end_flush();
    }
    @flush();
    if (function_exists('fastcgi_finish_request')) {
        @fastcgi_finish_request();
    }
    wd_run(false);
}
