<?php
/**
 * WBCE Watchdog – integrity.php
 *
 * Core file check against the signed manifest of the WBCE Releaser
 * (concept "Integrität von WBCE-Installationen", stage 2).
 *
 * Only loaded on WBCE 1.6.11+ (see wd_integrity_supported()); below that there
 * is no signed release and the whole feature stays hidden.
 *
 * Chain of trust: master key below (fixed) → keys.json (work keys) →
 * releases.json (signed versions) → manifest-<tag>.json (SHA256 per file).
 * Only the downloaded lists are trusted, never anything from the site itself.
 *
 * @module    wbce_watchdog
 * @version   0.9.0
 * @author    Jürgen Auerbach
 * @license   GNU General Public License
 * @platform  WBCE 1.6.11+
 */
defined('WB_PATH') or die("This file can't be accessed directly!");

if (defined('WD_INTEGRITY_LOADED')) {
    return;
}
define('WD_INTEGRITY_LOADED', true);

require_once __DIR__ . '/lib/WdReleaseVerifier.php';

// Release master key of the WBCE project (Florian), confirmed 2026-12-28 by
// key ID over a second channel. Changing it here is the only way to trust
// another key.
define('WD_INT_MASTER_ID',  'AE46ADD1E62B7C5B');
define('WD_INT_MASTER_KEY', 'RWRbfCvm0a1Grm2KGv0RIX7j0VOgqZOrrwj6IO/saATgHWluhZvEvanh');

define('WD_INT_INTERVAL',   86400);             // reference lists + file check once a day
define('WD_INT_REHASH',     7 * 86400);         // full rehash, ignoring the stat cache
define('WD_INT_MAX_LIST',   256 * 1024);        // keys.json / releases.json / signatures
define('WD_INT_MAX_MANIFEST', 8 * 1024 * 1024);
define('WD_INT_EVENT_LINES', 25);
define('WD_INT_BUDGET',     30);              // seconds of hashing per run; the rest follows an hour later
define('WD_INT_MAX_HASH',   256 * 1024 * 1024); // larger files (backups): size + mtime instead of SHA256
define('WD_INT_MAX_DIR_FILES', 20000);          // files looked at per unknown top-level folder

/* ---------------------------------------------------------------------
 * Small helpers
 * ------------------------------------------------------------------- */

function wd_int_source()
{
    $u = trim((string) wd_get('integrity_source'));
    if ($u === '' || !preg_match('#^https://#i', $u) || !wd_is_valid_url($u)) {
        $u = WD_INTEGRITY_SOURCE;
    }
    return rtrim($u, '/') . '/';
}

function wd_int_admin_dir()
{
    if (defined('ADMIN_PATH')) {
        $d = basename(str_replace('\\', '/', ADMIN_PATH));
        if ($d !== '' && $d !== '.' && $d !== '..') {
            return $d;
        }
    }
    return 'admin';
}

/** Tags under which the installed version may appear in releases.json. */
function wd_int_tag_candidates()
{
    $c = array();
    foreach (array(defined('NEW_WBCE_TAG') ? NEW_WBCE_TAG : '', defined('WBCE_TAG') ? WBCE_TAG : '', wd_installed_version()) as $t) {
        $t = trim((string) $t);
        if ($t === '' || $t === 'WB_VERSION') {
            continue;
        }
        $c[] = $t;
        $c[] = ltrim($t, 'vV');
        $c[] = 'v' . ltrim($t, 'vV');
    }
    return array_values(array_unique($c));
}

function wd_int_fetch($url, $max)
{
    $r = wd_http($url, 'GET', null, array(), 30);
    if (!$r['ok']) {
        throw new RuntimeException(basename(parse_url($url, PHP_URL_PATH)) . ': HTTP ' . $r['code'] . ($r['error'] !== '' ? ' ' . $r['error'] : ''));
    }
    if (strlen($r['body']) > $max) {
        throw new RuntimeException(basename(parse_url($url, PHP_URL_PATH)) . ': too large');
    }
    return $r['body'];
}

function wd_int_is_code($path)
{
    return preg_match('/\.(php\d?|phtml|phar|pht|phps|inc)$/i', $path) === 1;
}

function wd_int_is_server_cfg($path)
{
    $b = strtolower(basename($path));
    return $b === '.htaccess' || $b === '.user.ini' || $b === 'php.ini';
}

/**
 * Settings file the core creates at runtime: on first use Accounts.php
 * renames Accounts.cfg.NEW.php to Accounts.cfg.php. It is fine as long as
 * it is an INI file behind its die() line; any further PHP tag is reported.
 */
function wd_int_is_runtime_cfg($path, $disk)
{
    if ($path !== 'modules/tool_account_settings/account/Accounts.cfg.php') {
        return false;
    }
    $s = @file_get_contents($disk, false, null, 0, 65536);
    if (!is_string($s) || strlen($s) >= 65536 || preg_match_all('/<\?/', $s) !== 1) {
        return false;
    }
    if (!preg_match('/\A\s*;\s*<\?php\s+die\s*\(\s*([\'"])[^\'"]*\1\s*\)\s*;\s*\?>/i', $s)) {
        return false;
    }
    $ini = @parse_ini_string($s, true, INI_SCANNER_RAW);
    return is_array($ini) && isset($ini['Signup_Account_Settings']);
}

/** JavaScript runs in the visitor's browser: a planted file hits users, not the server. */
function wd_int_is_script($path)
{
    return preg_match('/\.m?js$/i', $path) === 1;
}

/**
 * Copy of a PHP file under another ending (config.php.old, index.php~,
 * tool.php.txt ...): the server does not run it but hands out its source,
 * passwords included.
 */
function wd_int_is_source_copy($path)
{
    $b = basename($path);
    return preg_match('/.\.(?:php\d?|phtml)(?:~|[._-][^\/]{1,24})$/i', $b) === 1
        && preg_match('/\.(?:zip|tar|gz|tgz|bz2|xz|7z|rar)$/i', $b) !== 1;
}

/** True if the file names the database password, as config.php does. */
function wd_int_has_db_secret($file)
{
    return preg_match('/\bDB_PASSWORD\b/', (string) @file_get_contents($file, false, null, 0, 65536)) === 1;
}

function wd_int_is_page($path)
{
    return preg_match('/\.html?$/i', $path) === 1;
}

/** Archives and database dumps: often downloadable, may contain config.php. */
function wd_int_is_archive($path)
{
    return preg_match('/\.(zip|tar|gz|tgz|bz2|xz|7z|rar|sql|bak|dump)$/i', $path) === 1;
}

/**
 * Kind of an unknown file that is worth a finding, '' for anything else.
 * In media/ HTML files and archives are ordinary downloads, code and
 * scripts are not.
 */
function wd_int_file_kind($path)
{
    $inMedia = strncmp($path, 'media/', 6) === 0;
    if (wd_int_is_code($path)) {
        return 'extra';
    }
    if (wd_int_is_server_cfg($path)) {
        return 'cfg';
    }
    if (wd_int_is_script($path)) {
        return 'script';
    }
    if (!$inMedia && wd_int_is_page($path)) {
        return 'page';
    }
    if (wd_int_is_source_copy($path)) {
        return 'copy';
    }
    if (!$inMedia && wd_int_is_archive($path)) {
        return 'archive';
    }
    return '';
}

/**
 * Files of earlier releases that the current one no longer ships, with the
 * checksum of every version (data/legacy_hashes.json, built from the WBCE
 * tags by dev/make_legacy_hashes.php). Updates don't remove all of them.
 */
function wd_int_legacy()
{
    static $list = null;
    if ($list === null) {
        $list = json_decode((string) @file_get_contents(__DIR__ . '/data/legacy_hashes.json'), true);
        if (!is_array($list) || !isset($list['files'], $list['releases']) || !is_array($list['files'])) {
            $list = array('files' => array(), 'releases' => array());
        }
        if (!isset($list['eol']) || !is_array($list['eol'])) {
            $list['eol'] = array();
        }
        // Old files with CRLF: findable by their LF checksum too.
        foreach ($list['files'] as $path => $shas) {
            foreach ((array) $shas as $sha => $i) {
                $lf = isset($list['eol'][$sha]) ? $list['eol'][$sha] : '';
                if ($lf !== '' && (!isset($list['files'][$path][$lf]) || $list['files'][$path][$lf] < $i)) {
                    $list['files'][$path][$lf] = $i;
                }
            }
        }
    }
    return $list;
}

/**
 * True if the .htaccess in the root directory names this file outside a
 * comment, e.g. old sites that rewrite short URLs to short.php. Moving such
 * a file away breaks the rewrite.
 */
function wd_int_htaccess_uses($path)
{
    static $lines = null;
    if ($lines === null) {
        $lines = array();
        $src = (string) @file_get_contents(rtrim(str_replace('\\', '/', WB_PATH), '/') . '/.htaccess', false, null, 0, 262144);
        foreach (preg_split('/\R/', $src) as $l) {
            $l = trim($l);
            if ($l !== '' && $l[0] !== '#') {
                $lines[] = $l;
            }
        }
    }
    foreach ($lines as $l) {
        if (stripos($l, (string) $path) !== false) {
            return true;
        }
    }
    return false;
}

/** Last release that shipped exactly this file under this path, '' if none. */
function wd_int_legacy_release($path, $sha)
{
    $l = wd_int_legacy();
    if ((string) $sha === '' || !isset($l['files'][$path][$sha])) {
        return '';
    }
    $i = (int) $l['files'][$path][$sha];
    return isset($l['releases'][$i]) ? (string) $l['releases'][$i] : '';
}

/**
 * Release a top-level folder last came with, e.g. config/ (up to 1.4.4),
 * or '' if no listed release had it. Files inside are rated on their own.
 */
function wd_int_legacy_dir_release($name)
{
    static $dirs = null;
    $l = wd_int_legacy();
    if ($dirs === null) {
        $dirs = array();
        foreach ($l['files'] as $path => $shas) {
            $p = strpos($path, '/');
            if ($p === false || !is_array($shas)) {
                continue;
            }
            $top = substr($path, 0, $p);
            $max = max(array_map('intval', $shas));
            if (!isset($dirs[$top]) || $max > $dirs[$top]) {
                $dirs[$top] = $max;
            }
        }
    }
    $name = (string) $name;
    if (!isset($dirs[$name], $l['releases'][$dirs[$name]])) {
        return '';
    }
    return (string) $l['releases'][$dirs[$name]];
}

function wd_int_severity($kind)
{
    return in_array($kind, array('extra', 'script', 'changed', 'changed_again', 'copy_secret'), true) ? 'critical' : 'warning';
}

/** Top-level folders of a WBCE installation; any other folder is unknown. */
function wd_int_core_dirs($adminDir)
{
    return array($adminDir, 'account', 'framework', 'include', 'install', 'languages', 'media',
        'modules', 'pages', 'search', 'temp', 'templates', 'var', '.well-known');
}

/**
 * Folders in core modules where users install their own plugins. A plugin
 * folder the release doesn't know is listed in the tab like a third-party
 * module, not reported.
 */
function wd_int_plugin_roots()
{
    return array('modules/outputfilter_dashboard/plugins/');
}

/** SHA256 of a file; very large files are identified by size and mtime. */
/**
 * SHA256 of a file as it is and with CRLF turned into LF, in one pass:
 * array(raw, lf). Files with a NUL byte are binary and keep their raw hash
 * twice. array('', '') if the file can't be read.
 */
function wd_int_hash_pair($file)
{
    // Most files are small and have LF only: one read, one hash.
    $size = @filesize($file);
    if ($size !== false && $size <= 1048576) {
        $data = @file_get_contents($file);
        if ($data === false) {
            return array('', '');
        }
        $r = hash('sha256', $data);
        if (strpos($data, "\r\n") === false || strpos($data, "\0") !== false) {
            return array($r, $r);
        }
        return array($r, hash('sha256', str_replace("\r\n", "\n", $data)));
    }
    $fh = @fopen($file, 'rb');
    if (!$fh) {
        return array('', '');
    }
    $raw = hash_init('sha256');
    $lf  = hash_init('sha256');
    $carry  = '';
    $binary = false;
    $crlf   = false;
    while (!feof($fh)) {
        $chunk = fread($fh, 1048576);
        if ($chunk === false || $chunk === '') {
            break;
        }
        hash_update($raw, $chunk);
        if ($binary) {
            continue;
        }
        if (strpos($chunk, "\0") !== false) {
            $binary = true;
            continue;
        }
        $chunk = $carry . $chunk;
        $carry = '';
        if (substr($chunk, -1) === "\r") {
            // A CR at the end may be the first half of a CRLF in the next chunk.
            $carry = "\r";
            $chunk = substr($chunk, 0, -1);
        }
        if (strpos($chunk, "\r\n") !== false) {
            $crlf  = true;
            $chunk = str_replace("\r\n", "\n", $chunk);
        }
        hash_update($lf, $chunk);
    }
    fclose($fh);
    if ($carry !== '') {
        hash_update($lf, $carry);
    }
    $r = hash_final($raw);
    return array($r, ($binary || !$crlf) ? $r : hash_final($lf));
}

/**
 * Checksum the check works with: line endings don't count, so a file an FTP
 * program uploaded in ASCII mode (CRLF) still matches the release (LF).
 */
function wd_int_file_sig($file)
{
    $size = @filesize($file);
    if ($size !== false && $size > WD_INT_MAX_HASH) {
        return 'stat:' . $size . ':' . (int) @filemtime($file);
    }
    $h = wd_int_hash_pair($file);
    return $h[1];
}

/**
 * The same checksum for a release file: release files that have CRLF
 * themselves are listed with their LF checksum (data/legacy_hashes.json, key
 * eol). Unlisted files keep their raw checksum.
 */
function wd_int_canon_sha($sha)
{
    $l = wd_int_legacy();
    return isset($l['eol'][$sha]) ? (string) $l['eol'][$sha] : (string) $sha;
}

/**
 * True for a .htaccess that only locks a folder (as Secure Download and
 * many modules write it): nothing but deny rules, IfModule/Files blocks,
 * Options -Indexes and comments. One other line and it is reported.
 */
function wd_int_is_protect_htaccess($file)
{
    if (strtolower(basename($file)) !== '.htaccess' || @filesize($file) > 2048) {
        return false;
    }
    $re = '/^(order\s+(deny\s*,\s*allow|allow\s*,\s*deny)|deny\s+from\s+all|require\s+all\s+denied|satisfy\s+all'
        . '|options\s+-indexes|<\/?ifmodule(\s+!?[a-z0-9_.]+)?>|<(files|filesmatch)\s+[^>]*>|<\/(files|filesmatch)>)$/i';
    foreach (preg_split('/\R/', (string) @file_get_contents($file)) as $line) {
        $l = trim($line);
        if ($l === '' || $l[0] === '#' || preg_match($re, $l)) {
            continue;
        }
        return false;
    }
    return true;
}

/**
 * True for the small index.php files that WBCE and many modules put into
 * folders (media/ in particular) to stop directory listings: nothing but
 * header() calls with fixed strings, optionally exit/die. Anything else in
 * the file - even one extra statement - and it is reported like any
 * other unknown code file.
 */
function wd_int_is_protect_stub($file)
{
    if (basename($file) !== 'index.php' || !function_exists('token_get_all') || @filesize($file) > 4096) {
        return false;
    }
    $code = '';
    foreach (token_get_all((string) @file_get_contents($file)) as $t) {
        if (!is_array($t)) {
            $code .= $t;
            continue;
        }
        if (in_array($t[0], array(T_OPEN_TAG, T_CLOSE_TAG, T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true)) {
            continue;
        }
        if ($t[0] === T_INLINE_HTML) {
            if (trim($t[1]) !== '') {
                return false;
            }
            continue;
        }
        $code .= $t[1];
    }
    return preg_match('/^(header\((\'[^\'\\\\]*\'|"[^"\\\\$]*")(,(true|false|\d+))*\);)+((exit|die)(\(\d*\))?;?)?$/i', $code) === 1;
}

/* ---------------------------------------------------------------------
 * Reference: keys.json → releases.json → manifest
 * ------------------------------------------------------------------- */

/**
 * Loads and verifies a signed list. Falls back to the last verified copy
 * when the server can't be reached; a copy that fails verification is
 * never used. Returns array(json, sig, from_cache).
 */
function wd_int_signed_file($name, $verify)
{
    $base = wd_int_source();
    try {
        $json = wd_int_fetch($base . $name, WD_INT_MAX_LIST);
        $sig  = wd_int_fetch($base . $name . '.minisig', 4096);
        $res  = $verify($json, $sig);
        wd_store_set('int_' . $name, json_encode(array('json' => $json, 'sig' => $sig)));
        return $res;
    } catch (RuntimeException $e) {
        $cached = json_decode((string) wd_store_get('int_' . $name), true);
        if (!is_array($cached) || !isset($cached['json'], $cached['sig'])) {
            throw $e;
        }
        // Network trouble: the last verified copy still counts. A bad
        // signature on the fresh copy is a different story - report it.
        if (strpos($e->getMessage(), 'HTTP ') === false && strpos($e->getMessage(), 'too large') === false) {
            throw $e;
        }
        $res = $verify($cached['json'], $cached['sig']);
        $res['from_cache'] = true;
        return $res;
    }
}

/**
 * Returns array('state' => ok|unsigned, 'manifest' => array|null, 'ref' => info).
 * Throws RuntimeException on verification or download errors.
 */
function wd_int_reference()
{
    if (!extension_loaded('sodium')) {
        throw new RuntimeException('sodium');
    }
    $trust = wd_int_signed_file('keys.json', function ($json, $sig) {
        return WdReleaseVerifier::verifyTrustList($json, $sig, WD_INT_MASTER_KEY, (int) wd_get('st_int_keys_serial'));
    });
    if ($trust['serial'] > (int) wd_get('st_int_keys_serial')) {
        wd_set('st_int_keys_serial', $trust['serial']);
    }
    $index = wd_int_signed_file('releases.json', function ($json, $sig) use ($trust) {
        return WdReleaseVerifier::verifyReleaseIndex($json, $sig, $trust, (int) wd_get('st_int_index_serial'));
    });
    if ($index['serial'] > (int) wd_get('st_int_index_serial')) {
        wd_set('st_int_index_serial', $index['serial']);
    }

    $ref = array(
        'keys_serial'  => $trust['serial'],
        'index_serial' => $index['serial'],
        'current'      => $index['current'],
        'signed'       => array_keys($index['releases']),
        'offline'      => !empty($trust['from_cache']) || !empty($index['from_cache']),
    );

    $tag = '';
    foreach (wd_int_tag_candidates() as $t) {
        if (isset($index['releases'][$t])) {
            $tag = $t;
            break;
        }
    }
    if ($tag === '') {
        return array('state' => 'unsigned', 'manifest' => null, 'ref' => $ref);
    }
    $rel = $index['releases'][$tag];

    // Manifest: cached as long as its SHA256 matches the signed index.
    $cached = json_decode((string) wd_store_get('int_manifest'), true);
    if (is_array($cached) && isset($cached['tag'], $cached['json'], $cached['sig'])
        && $cached['tag'] === $tag && hash_equals($rel['manifest_sha256'], hash('sha256', $cached['json']))) {
        $json = $cached['json'];
        $sig  = $cached['sig'];
    } else {
        $url  = wd_int_source() . (string) $rel['path'] . 'manifest-' . $tag . '.json';
        $json = wd_int_fetch($url, WD_INT_MAX_MANIFEST);
        $sig  = wd_int_fetch($url . '.minisig', 4096);
        if (!hash_equals($rel['manifest_sha256'], hash('sha256', $json))) {
            throw new RuntimeException('manifest-' . $tag . '.json: checksum does not match releases.json');
        }
    }
    $manifest = WdReleaseVerifier::verifyManifest($json, $sig, $trust, $tag);
    wd_store_set('int_manifest', json_encode(array('tag' => $tag, 'json' => $json, 'sig' => $sig)));

    $ref['tag']        = $tag;
    $ref['commit']     = (string) $manifest['commit'];
    $ref['created']    = (string) (isset($manifest['created']) ? $manifest['created'] : '');
    $ref['file_count'] = count($manifest['files']);
    $ref['key_id']     = (string) (isset($rel['key_id']) ? $rel['key_id'] : '');
    return array('state' => 'ok', 'manifest' => $manifest, 'ref' => $ref);
}

/* ---------------------------------------------------------------------
 * Scan: installation against the manifest
 * ------------------------------------------------------------------- */

function wd_int_disk_path($path, $adminDir)
{
    return ($adminDir !== 'admin' && strncmp($path, 'admin/', 6) === 0) ? $adminDir . substr($path, 5) : $path;
}

function wd_int_manifest_path($rel, $adminDir)
{
    return ($adminDir !== 'admin' && strncmp($rel, $adminDir . '/', strlen($adminDir) + 1) === 0) ? 'admin' . substr($rel, strlen($adminDir)) : $rel;
}

/** "modules/x/..." → "modules/x", same for templates; '' otherwise. */
function wd_int_addon_dir($path)
{
    return preg_match('#^((?:modules|templates)/[^/]+)/#', $path, $m) ? $m[1] : '';
}

/**
 * Compares every manifest file with the installation and looks for code
 * files the manifest doesn't know. Unchanged files are recognised by
 * size + mtime + ctime from the last run; everything else is hashed.
 * Returns the raw deviations, classification happens in wd_int_classify().
 */
function wd_int_scan(array $manifest, $fullRehash)
{
    $t0       = microtime(true);
    $root     = rtrim(str_replace('\\', '/', WB_PATH), '/');
    $adminDir = wd_int_admin_dir();
    $files    = $manifest['files'];

    // Files the update package leaves alone (config.php.new, favicon, ...):
    // they belong to the site owner, changes are expected.
    $own = array();
    if (isset($manifest['packages']['wbceup.zip']['exclude']) && is_array($manifest['packages']['wbceup.zip']['exclude'])) {
        $own = $manifest['packages']['wbceup.zip']['exclude'];
    }
    $own[] = 'install/';    // removed after installation

    $cache = $fullRehash ? array() : json_decode((string) wd_store_get('int_stat'), true);
    // Cache from before line endings were ignored: checksums differ, start anew.
    if (!is_array($cache) || !isset($cache['_eol'])) {
        $cache = array();
    }
    $newCache = array('_eol' => 1);
    $hashed   = 0;
    $skipped  = 0;
    $raw      = array('changed' => array(), 'missing' => array(), 'extra' => array(), 'absent' => array(), 'absent_files' => array(), 'addons' => array());

    // Add-on folders (core modules/templates) whose info.php differs from
    // the release: updated on their own, e.g. kept by the WBCE Updater.
    $addonInfo = array();
    foreach ($files as $path => $hash) {
        if (preg_match('#^((?:modules|templates)/[^/]+)/info\.php$#', $path, $m)) {
            $addonInfo[$m[1]] = $hash;
        }
    }

    foreach ($files as $path => $hash) {
        $path = (string) $path;
        if (WdReleaseVerifier::isExcluded($path, $own)) {
            continue;
        }
        $disk = $root . '/' . wd_int_disk_path($path, $adminDir);
        $st   = @stat($disk);
        if ($st === false || !is_file($disk)) {
            $dir = wd_int_addon_dir($path);
            if ($dir !== '' && !is_dir($root . '/' . $dir)) {
                $raw['absent'][$dir] = true;          // module/template not installed
            } elseif (strncmp($path, 'languages/', 10) === 0) {
                $raw['absent'][$path] = true;         // language removed
            } elseif ($dir !== '') {
                // Modules tidy up after themselves (miniform, outputfilter
                // dashboard): shown in the tab, but a missing file in an
                // add-on is no sign of a break-in.
                $raw['absent_files'][] = $path;
            } else {
                $raw['missing'][] = $path;
            }
            continue;
        }
        $key = $st['size'] . ':' . $st['mtime'] . ':' . $st['ctime'];
        if (isset($cache[$path][2]) && $cache[$path][0] === $key) {
            $sha    = $cache[$path][1];
            $rawSha = $cache[$path][2];
        } elseif (microtime(true) - $t0 > WD_INT_BUDGET) {
            // Out of time (slow host, first run): this file is checked on
            // the next run, it is neither reported nor taken as fine.
            $skipped++;
            continue;
        } else {
            list($rawSha, $sha) = wd_int_hash_pair($disk);
            $hashed++;
        }
        $newCache[$path] = array($key, $sha, $rawSha);
        // Same file, also if only its line endings differ from the release.
        if (!hash_equals($hash, $rawSha) && !hash_equals(wd_int_canon_sha($hash), $sha)) {
            $raw['changed'][$path] = $sha;
        }
    }

    foreach ($addonInfo as $dir => $hash) {
        if (isset($raw['changed'][$dir . '/info.php'])) {
            $raw['addons'][$dir] = wd_int_addon_version($root . '/' . $dir . '/info.php');
        }
    }

    // Unknown files: code, scripts, server config, HTML pages, archives
    // (see wd_int_file_kind()). Generated or user-owned areas are skipped:
    // temp/, var/ (1.7 runtime data), pages/ (access files), install/.
    // Third-party add-ons aren't in the manifest and are left out as well.
    $raw['dirs']    = array();
    $raw['plugins'] = array();
    $raw['secret']  = array();
    $accepted = wd_int_accepted();
    $scanDirs = array($adminDir, 'account', 'framework', 'include', 'languages', 'search', 'media');
    foreach (array_keys($addonInfo) as $dir) {
        $scanDirs[] = $dir;
    }
    $isKnown = function ($rel) use ($files, $adminDir) {
        return isset($files[wd_int_manifest_path($rel, $adminDir)]);
    };
    // Plugin folders the release ships, e.g. .../plugins/correct_date_format.
    $knownPlugins = array();
    foreach (array_keys($files) as $p) {
        foreach (wd_int_plugin_roots() as $pr) {
            if (strncmp($p, $pr, strlen($pr)) === 0 && preg_match('#^[^/]+/#', substr($p, strlen($pr)), $m)) {
                $knownPlugins[$pr . rtrim($m[0], '/')] = true;
            }
        }
    }
    // Unknown files are few: their checksum comes from the stat cache too.
    $sigOf = function ($rel, $disk) use (&$cache, &$newCache) {
        $st  = @stat($disk);
        $key = $st ? $st['size'] . ':' . $st['mtime'] . ':' . $st['ctime'] : '';
        $ck  = 'x:' . $rel;
        $sig = ($key !== '' && isset($cache[$ck]) && $cache[$ck][0] === $key) ? $cache[$ck][1] : wd_int_file_sig($disk);
        $newCache[$ck] = array($key, $sig);
        return $sig;
    };
    $consider = function ($rel, $disk) use (&$raw, $isKnown, $sigOf, $adminDir) {
        $kind = wd_int_file_kind($rel);
        // Access data under any name (config.xyz, config.txt ...): only in the
        // root directory and for files named config*, the usual places.
        if ($kind === '' && (strpos($rel, '/') === false || stripos(basename($rel), 'config') === 0)
            && !$isKnown($rel) && (int) @filesize($disk) <= 262144 && wd_int_has_db_secret($disk)) {
            $kind = 'copy';
        }
        if ($kind === '' || $isKnown($rel)
            || ($kind === 'extra' && wd_int_is_protect_stub($disk))
            || ($kind === 'extra' && wd_int_is_runtime_cfg($rel, $disk))
            || ($kind === 'cfg' && wd_int_is_protect_htaccess($disk))) {
            return;
        }
        $raw['extra'][wd_int_manifest_path($rel, $adminDir)] = $sigOf($rel, $disk);
        if ($kind === 'copy' && wd_int_has_db_secret($disk)) {
            $raw['secret'][wd_int_manifest_path($rel, $adminDir)] = true;
        }
    };

    $coreDirs = wd_int_core_dirs($adminDir);
    $unknownDirs = array();
    foreach (scandir($root) ?: array() as $f) {
        // "." and ".." first: is_file() on "<root>/.." breaks open_basedir.
        if ($f === '.' || $f === '..') {
            continue;
        }
        $disk = $root . '/' . $f;
        if (@is_file($disk)) {
            if ($f !== 'config.php') {
                $consider($f, $disk);
            }
        } elseif (@is_dir($disk) && !in_array($f, $coreDirs, true)) {
            $raw['dirs'][$f] = array('files' => 0, 'capped' => false);
            // A folder the owner accepted (another application, say) stays out.
            if (!isset($accepted[$f . '/'])) {
                $unknownDirs[] = $f;
            }
        }
    }
    foreach (array_merge($scanDirs, $unknownDirs) as $dir) {
        if (!@is_dir($root . '/' . $dir)) {
            continue;
        }
        $unknown = isset($raw['dirs'][$dir]);
        $n = 0;
        try {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root . '/' . $dir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY,
                RecursiveIteratorIterator::CATCH_GET_CHILD
            );
            foreach ($it as $file) {
                if (!$file->isFile()) {
                    continue;
                }
                if ($unknown && ++$n > WD_INT_MAX_DIR_FILES) {
                    $raw['dirs'][$dir]['capped'] = true;
                    break;
                }
                $rel = $dir . '/' . str_replace('\\', '/', $it->getSubPathName());
                foreach (wd_int_plugin_roots() as $pr) {
                    if (strncmp($rel, $pr, strlen($pr)) === 0 && preg_match('#^[^/]+/#', substr($rel, strlen($pr)), $m)) {
                        $pdir = $pr . rtrim($m[0], '/');
                        if (!isset($knownPlugins[$pdir])) {
                            $raw['plugins'][$pdir] = (isset($raw['plugins'][$pdir]) ? $raw['plugins'][$pdir] : 0) + 1;
                            continue 2;
                        }
                    }
                }
                $consider($rel, $file->getPathname());
            }
        } catch (Exception $e) {
            // Unreadable folder: nothing to compare, the rest goes on.
        }
        if ($unknown) {
            $raw['dirs'][$dir]['files'] = min($n, WD_INT_MAX_DIR_FILES);
        }
    }

    ksort($raw['changed']);
    ksort($raw['extra']);
    ksort($raw['dirs']);
    ksort($raw['plugins']);
    sort($raw['missing']);
    sort($raw['absent_files']);
    $raw['absent'] = array_keys($raw['absent']);
    sort($raw['absent']);

    wd_store_set('int_stat', json_encode($newCache));
    if ($fullRehash && $skipped === 0) {
        wd_set('st_int_full_at', time());
    }
    $raw['stats'] = array('files' => count($files), 'hashed' => $hashed, 'skipped' => $skipped, 'ms' => (int) round((microtime(true) - $t0) * 1000));
    return $raw;
}

/** $module_version / $template_version from an info.php, read as text (never executed). */
function wd_int_addon_version($file)
{
    $src = (string) @file_get_contents($file, false, null, 0, 65536);
    return preg_match('/\$(?:module|template)_version\s*=\s*([\'"])([^\'"]{1,32})\1/', $src, $m) ? $m[2] : '';
}

/* ---------------------------------------------------------------------
 * Classification (raw deviations + own customisations → findings)
 * ------------------------------------------------------------------- */

function wd_int_accepted()
{
    return wd_get_json('integrity_accepted');
}

/**
 * Turns the raw scan into findings. Each finding:
 *   path, kind, severity, sha, addon
 * kind: changed, extra (code), script, cfg, page, archive, legacy
 * (+ from: release that shipped this exact file), missing, addon_dir
 * (+ count, version, files), dir (+ count, capped), reverted,
 * changed_again, accepted.
 * 'accepted' entries match the site's own customisation list and are
 * shown, but never reported.
 */
function wd_int_classify(array $raw, array $manifestFiles = array())
{
    $accepted = wd_int_accepted();
    $out      = array();
    $addons   = isset($raw['addons']) ? $raw['addons'] : array();
    $groups   = array();

    $files = array();
    foreach ($raw['changed'] as $path => $sha) {
        $files[$path] = array($sha, 'changed');
    }
    foreach ($raw['extra'] as $path => $sha) {
        $kind = wd_int_file_kind($path);
        if (isset($raw['secret'][$path])) {
            $kind = 'copy_secret';
        }
        $files[$path] = array($sha, $kind !== '' ? $kind : 'extra');
    }
    foreach ($files as $path => $fs) {
        list($sha, $kind) = $fs;
        $dir = wd_int_addon_dir($path);
        // Core module updated on its own (its info.php differs): all of its
        // deviations become one finding below. Not for files in media/.
        // An old file may belong to the newer module version, so it stays
        // in the group even if an earlier release had it.
        // Copies are never part of a module update: always on their own line.
        if ($dir !== '' && isset($addons[$dir]) && !isset($accepted[$path])
            && $kind !== 'copy' && $kind !== 'copy_secret') {
            $groups[$dir][$path] = $sha;
            continue;
        }
        $from = $kind !== 'changed' ? wd_int_legacy_release($path, $sha) : '';
        if ($from !== '') {
            // Unchanged leftover of an older release: no sign of a break-in,
            // but old code is still reachable and worth removing.
            $kind = 'legacy';
        }
        $f = array('path' => $path, 'sha' => $sha, 'addon' => '', 'kind' => $kind, 'severity' => wd_int_severity($kind), 'from' => $from);
        if (isset($accepted[$path])) {
            $same = hash_equals((string) $accepted[$path]['sha'], $sha);
            $f['kind'] = $same ? 'accepted' : 'changed_again';
            $f['severity'] = $same ? 'ok' : 'critical';
        }
        $out[$path] = $f;
    }
    foreach ($groups as $dir => $list) {
        ksort($list);
        $parts = array();
        foreach ($list as $p => $s) {
            $parts[] = $p . '=' . $s;
        }
        $version = (string) $addons[$dir];
        $key = $dir . '/';
        $f = array('path' => $key, 'sha' => $version . ':' . sha1(implode('|', $parts)), 'addon' => $dir,
            'kind' => 'addon_dir', 'severity' => 'warning', 'count' => count($list), 'version' => $version,
            'files' => array_keys($list));
        if (isset($accepted[$key])) {
            if (hash_equals((string) $accepted[$key]['sha'], $f['sha'])) {
                $f['kind'] = 'accepted';
                $f['severity'] = 'ok';
            } elseif (isset($accepted[$key]['version']) && (string) $accepted[$key]['version'] === $version) {
                // Same version, other files: not an update, a change.
                $f['kind'] = 'changed_again';
                $f['severity'] = 'critical';
            }
        }
        $out[$key] = $f;
    }
    foreach (isset($raw['dirs']) ? $raw['dirs'] : array() as $name => $d) {
        $key = $name . '/';
        $f = array('path' => $key, 'sha' => '', 'addon' => '', 'kind' => 'dir', 'severity' => 'warning',
            'count' => (int) $d['files'], 'capped' => !empty($d['capped']));
        if (isset($accepted[$key])) {
            $f['kind'] = 'accepted';
            $f['severity'] = 'ok';
        } elseif (($from = wd_int_legacy_dir_release($name)) !== '') {
            $f['kind'] = 'legacy_dir';
            $f['from'] = $from;
        }
        $out[$key] = $f;
    }
    foreach ($raw['missing'] as $path) {
        $out[$path] = array('path' => $path, 'sha' => '', 'addon' => '', 'kind' => 'missing', 'severity' => 'warning');
    }
    // Customisations that are back to the release version: most likely
    // overwritten by an update. Worth a note, not an alarm.
    foreach ($accepted as $path => $a) {
        if (isset($out[$path]) || !isset($manifestFiles[$path])) {
            continue;
        }
        $out[$path] = array('path' => $path, 'sha' => $manifestFiles[$path], 'addon' => '', 'kind' => 'reverted', 'severity' => 'info');
    }
    uasort($out, function ($a, $b) {
        $rank = array('critical' => 0, 'warning' => 1, 'info' => 2, 'ok' => 3);
        $d = $rank[$a['severity']] - $rank[$b['severity']];
        return $d !== 0 ? $d : strcmp($a['path'], $b['path']);
    });
    return $out;
}

/* ---------------------------------------------------------------------
 * The check itself (called from wd_run via wd_check_integrity)
 * ------------------------------------------------------------------- */

function wd_int_result()
{
    $r = json_decode((string) wd_store_get('int_result'), true);
    return is_array($r) ? $r : array();
}

/**
 * $log['integrity'] values: "ok (N files)", "N findings (C critical)",
 * "unsigned (tag)", "not due", "error: ...", "no sodium".
 */
function wd_int_check(&$log, $force, $fullRehash = false)
{
    $cand      = wd_int_tag_candidates();
    $installed = $cand ? $cand[0] : '';
    $prev      = wd_int_result();
    $due = $force || $fullRehash
        || time() - (int) wd_get('st_int_last') >= WD_INT_INTERVAL
        || !isset($prev['installed']) || $prev['installed'] !== $installed;
    if (!$due) {
        $log['integrity'] = 'not due';
        return;
    }
    wd_set('st_int_last', time());
    if (!$fullRehash && time() - (int) wd_get('st_int_full_at') >= WD_INT_REHASH) {
        $fullRehash = true;
    }

    $result = array('installed' => $installed, 'checked_at' => time(), 'source' => wd_int_source());
    try {
        $refInfo = wd_int_reference();
    } catch (Exception $e) {
        $msg = $e->getMessage();
        $result['state'] = $msg === 'sodium' ? 'no_sodium' : 'error';
        $result['error'] = $msg === 'sodium' ? '' : $msg;
        // Keep the last findings visible; they are still the latest known state.
        foreach (array('ref', 'raw', 'scan_at') as $k) {
            if (isset($prev[$k])) {
                $result[$k] = $prev[$k];
            }
        }
        wd_store_set('int_result', json_encode($result));
        $log['integrity'] = $msg === 'sodium' ? 'no sodium' : 'error: ' . $msg;
        // A broken signature is worth an alarm; a server that is down is not.
        if ($msg !== 'sodium' && strpos($msg, 'HTTP ') === false) {
            wd_add_event('integrity', 'warning', 'integrity:verify:' . sha1($msg),
                wd_l('EV_INT_VERIFY_TITLE'), $msg . "\n" . wd_int_source());
        }
        return;
    }

    $result['ref'] = $refInfo['ref'];
    if ($refInfo['state'] === 'unsigned') {
        $result['state'] = 'unsigned';
        wd_store_set('int_result', json_encode($result));
        $log['integrity'] = 'unsigned (' . $installed . ')';
        return;
    }

    $raw = wd_int_scan($refInfo['manifest'], $fullRehash);
    $result['state']   = 'ok';
    $result['raw']     = $raw;
    $result['scan_at'] = time();
    wd_store_set('int_result', json_encode($result));

    $findings = wd_int_classify($raw, $refInfo['manifest']['files']);
    $crit = 0;
    $open = 0;
    foreach ($findings as $f) {
        if ($f['severity'] === 'critical') {
            $crit++;
        }
        if ($f['severity'] !== 'ok') {
            $open++;
        }
    }
    wd_int_report($findings, $refInfo['ref']['tag']);
    if ($raw['stats']['skipped'] > 0) {
        // Unfinished: continue in an hour instead of tomorrow.
        wd_set('st_int_last', time() - WD_INT_INTERVAL + 3600);
    }
    $log['integrity'] = $open === 0 ? 'ok (' . $raw['stats']['files'] . ' files)' : $open . ' findings (' . $crit . ' critical)';
}

/**
 * Raises events only for findings that weren't reported in this exact
 * state before (path + kind + checksum), grouped by severity: one event
 * per run and severity, never one per file.
 */
function wd_int_report(array $findings, $tag)
{
    $reported = wd_get_json('st_int_reported');
    $current  = array();
    $new      = array('critical' => array(), 'warning' => array(), 'info' => array());

    foreach ($findings as $f) {
        if ($f['severity'] === 'ok') {
            continue;
        }
        $sig = $f['kind'] . ':' . $f['sha'];
        $current[$f['path']] = $sig;
        if (isset($reported[$f['path']]) && $reported[$f['path']] === $sig) {
            continue;
        }
        $new[$f['severity']][] = $f;
    }
    wd_set('st_int_reported', json_encode($current));

    $titles = array('critical' => 'EV_INT_CRITICAL', 'warning' => 'EV_INT_WARNING', 'info' => 'EV_INT_INFO');
    foreach ($new as $sev => $list) {
        if (!$list) {
            continue;
        }
        $lines = array();
        foreach (array_slice($list, 0, WD_INT_EVENT_LINES) as $f) {
            $lines[] = wd_int_kind_label($f) . ': ' . $f['path'];
        }
        if (count($list) > WD_INT_EVENT_LINES) {
            $lines[] = sprintf(wd_l('EV_INT_MORE'), count($list) - WD_INT_EVENT_LINES);
        }
        $keySrc = array();
        foreach ($list as $f) {
            $keySrc[] = $f['path'] . '=' . $f['kind'] . ':' . $f['sha'];
        }
        wd_add_event('integrity', $sev, 'integrity:' . $sev . ':' . sha1($tag . '|' . implode('|', $keySrc)),
            sprintf(wd_l($titles[$sev] . (count($list) === 1 ? '_ONE' : '')), count($list), $tag), implode("\n", $lines));
    }
}

function wd_int_kind_label(array $f)
{
    if ($f['kind'] === 'addon_dir') {
        return sprintf(wd_l('INT_KIND_ADDON_DIR'), (int) $f['count'], $f['version'] !== '' ? $f['version'] : '?');
    }
    if ($f['kind'] === 'dir') {
        if (!empty($f['capped'])) {
            return sprintf(wd_l('INT_KIND_DIR_CAPPED'), (int) $f['count']);
        }
        return sprintf(wd_l((int) $f['count'] === 1 ? 'INT_KIND_DIR_ONE' : 'INT_KIND_DIR'), (int) $f['count']);
    }
    if ($f['kind'] === 'legacy_dir') {
        return sprintf(wd_l('INT_KIND_LEGACY_DIR'), $f['from']);
    }
    if ($f['kind'] === 'legacy') {
        return sprintf(wd_l('INT_KIND_LEGACY'), isset($f['from']) ? $f['from'] : '?');
    }
    return wd_l('INT_KIND_' . strtoupper($f['kind']));
}

/* ---------------------------------------------------------------------
 * Own customisations (accept / remove), used by tool.php
 * ------------------------------------------------------------------- */

/**
 * Accepts findings of the last scan as own customisations, all with the
 * same reason. Only paths from that scan are taken: files, core module
 * folders updated on their own ("modules/x/") and unknown top-level
 * folders ("backups/"). For files the checksum is taken from the file
 * right now, not from the form. Returns the number accepted.
 */
function wd_int_accept(array $paths, $reason, $user)
{
    $res    = wd_int_result();
    $raw    = isset($res['raw']) ? $res['raw'] : array();
    $reason = trim((string) $reason);
    if (!$raw || $reason === '') {
        return 0;
    }
    $findings = wd_int_classify($raw);
    $root  = rtrim(str_replace('\\', '/', WB_PATH), '/');
    $list  = wd_int_accepted();
    $count = 0;
    foreach (array_slice(array_unique($paths), 0, 1000) as $path) {
        $path = (string) $path;
        if (!isset($findings[$path]) || in_array($findings[$path]['kind'], array('accepted', 'missing', 'reverted'), true)) {
            continue;
        }
        $f = $findings[$path];
        $entry = array('sha' => '', 'kind' => $f['kind']);
        if ($f['kind'] === 'dir' || $f['kind'] === 'legacy_dir') {
            if (!isset($raw['dirs'][rtrim($path, '/')])) {
                continue;
            }
            $entry['kind'] = 'dir';
        } elseif ($f['kind'] === 'addon_dir' || ($f['kind'] === 'changed_again' && isset($f['version']))) {
            $entry['sha'] = $f['sha'];
            $entry['kind'] = 'addon_dir';
            $entry['version'] = $f['version'];
        } else {
            if (!WdReleaseVerifier::isSafeRelPath($path)) {
                continue;
            }
            $file = $root . '/' . wd_int_disk_path($path, wd_int_admin_dir());
            if (!is_file($file)) {
                continue;
            }
            $entry['sha'] = wd_int_file_sig($file);
        }
        $list[$path] = $entry + array(
            'reason' => wd_cut($reason, 250),
            'user'   => wd_cut((string) $user, 100),
            'at'     => time(),
            'tag'    => isset($res['ref']['tag']) ? $res['ref']['tag'] : '',
        );
        $count++;
    }
    if ($count > 0) {
        ksort($list);
        wd_set('integrity_accepted', json_encode($list));
    }
    return $count;
}

function wd_int_unaccept($path)
{
    $list = wd_int_accepted();
    if (!isset($list[$path])) {
        return false;
    }
    unset($list[$path]);
    // Report the file again if it still deviates.
    $rep = wd_get_json('st_int_reported');
    unset($rep[$path]);
    wd_set('st_int_reported', json_encode($rep));
    return wd_set('integrity_accepted', json_encode($list));
}

/** Manifest files of the cached, verified manifest (for the tab). */
function wd_int_cached_manifest_files()
{
    $c = json_decode((string) wd_store_get('int_manifest'), true);
    if (!is_array($c) || !isset($c['json'])) {
        return array();
    }
    $m = json_decode($c['json'], true);
    return isset($m['files']) && is_array($m['files']) ? $m['files'] : array();
}

/* ---------------------------------------------------------------------
 * Preview and quarantine
 *
 * Only files of the last scan can be looked at (no path in the URL, only a
 * key derived from it), and only files that are not part of the release can
 * be moved away. Nothing is ever included or executed.
 * ------------------------------------------------------------------- */

define('WD_INT_PREVIEW_MAX', 65536);   // bytes shown
define('WD_INT_PREVIEW_LINE', 2000);   // characters per line shown
define('WD_INT_ZIP_LIST', 500);        // archive entries listed

function wd_int_view_key($path)
{
    return substr(sha1('wd-view|' . $path), 0, 16);
}

/** Path of the last scan that belongs to $key, '' if none. */
function wd_int_path_by_key($key)
{
    $res = wd_int_result();
    $raw = isset($res['raw']) ? $res['raw'] : array();
    foreach (array('changed', 'extra') as $k) {
        foreach (isset($raw[$k]) ? array_keys($raw[$k]) : array() as $p) {
            if (hash_equals(wd_int_view_key((string) $p), (string) $key)) {
                return (string) $p;
            }
        }
    }
    return '';
}

/** Whether $path is a file of the last scan that is not part of the release. */
function wd_int_is_unknown_file($path)
{
    $res = wd_int_result();
    return isset($res['raw']['extra'][$path]);
}

/** Absolute path of a site file, '' if unsafe, missing or outside the site. */
function wd_int_real_file($path)
{
    if (!WdReleaseVerifier::isSafeRelPath((string) $path)) {
        return '';
    }
    $root = realpath(WB_PATH);
    $real = $root === false ? false : realpath($root . '/' . wd_int_disk_path($path, wd_int_admin_dir()));
    if ($real === false || !is_file($real)) {
        return '';
    }
    $base = rtrim(str_replace('\\', '/', $root), '/') . '/';
    return strncmp(str_replace('\\', '/', $real), $base, strlen($base)) === 0 ? $real : '';
}

/** Patterns typical for web shells, injected scripts and redirects. */
function wd_int_patterns()
{
    return array(
        'eval'     => '/\beval\s*\(|\bassert\s*\(|\bcreate_function\s*\(|new\s+Function\s*\(/i',
        'decode'   => '/\b(base64_decode|gzinflate|gzuncompress|gzdecode|str_rot13|convert_uudecode|atob|unescape)\s*\(|String\.fromCharCode/i',
        'exec'     => '/\b(system|shell_exec|passthru|exec|popen|proc_open|pcntl_exec)\s*\(/i',
        'input'    => '/\$_(GET|POST|REQUEST|COOKIE|FILES)\b[^;]{0,40}\)\s*\(|(eval|assert|include|require|include_once|require_once|system|passthru|shell_exec)\s*\(?\s*\$_(GET|POST|REQUEST|COOKIE)/i',
        'write'    => '/\b(move_uploaded_file|file_put_contents)\s*\(/i',
        'net'      => '/\b(fsockopen|stream_socket_client|curl_exec)\s*\(/i',
        'obfusc'   => '/(\\\\x[0-9a-f]{2}){8,}|(chr\s*\(\s*\d+\s*\)\s*\.\s*){5,}/i',
        'redirect' => '/\blocation(\.href)?\s*=(?!=)|\blocation\.(replace|assign)\s*\(|http-equiv\s*=\s*["\']?refresh/i',
        'inject'   => '/document\.write\s*\(|<iframe\b|<script[^>]+src\s*=\s*["\']?(https?:)?\/\//i',
        'server'   => '/^\s*(AddHandler|AddType|SetHandler|php_value|php_flag|auto_prepend_file|auto_append_file)\b/i',
    );
}

/**
 * What the preview shows of $file (named $path in the site):
 * meta data, and depending on the type text lines with marked findings,
 * the entries of a ZIP archive, or nothing (backups, binary files).
 */
function wd_int_preview($file, $path)
{
    $size = (int) @filesize($file);
    $pv = array(
        'size' => $size, 'mtime' => (int) @filemtime($file),
        'perms' => substr(sprintf('%o', (int) @fileperms($file)), -4),
        'owner' => '', 'sig' => wd_int_file_sig($file),
        'mode' => 'text', 'lines' => array(), 'hits' => array(), 'truncated' => false,
        'entries' => array(), 'entry_count' => 0,
    );
    if (function_exists('posix_getpwuid')) {
        $o = @posix_getpwuid((int) @fileowner($file));
        $pv['owner'] = is_array($o) ? (string) $o['name'] : '';
    }
    if (wd_int_is_archive($path) && !wd_int_is_source_copy($path)) {
        $pv['mode'] = 'backup';
        if (preg_match('/\.zip$/i', $path) && class_exists('ZipArchive')) {
            $zip = new ZipArchive();
            if ($zip->open($file) === true) {
                $pv['mode'] = 'zip';
                $pv['entry_count'] = $zip->numFiles;
                for ($i = 0; $i < min($zip->numFiles, WD_INT_ZIP_LIST); $i++) {
                    $st = $zip->statIndex($i);
                    if ($st) {
                        $pv['entries'][] = array('name' => (string) $st['name'], 'size' => (int) $st['size'],
                            'code' => wd_int_is_code($st['name']) || wd_int_is_script($st['name']));
                    }
                }
                $zip->close();
            }
        }
        return $pv;
    }
    $fh = @fopen($file, 'rb');
    if (!$fh) {
        // Locked, no permission, or held by a virus scanner on the server.
        $pv['mode'] = 'unreadable';
        return $pv;
    }
    $data = (string) fread($fh, WD_INT_PREVIEW_MAX);
    fclose($fh);
    $pv['truncated'] = $size > strlen($data);
    if (strpos($data, "\0") !== false) {
        $pv['mode'] = 'binary';
        return $pv;
    }
    if (function_exists('mb_check_encoding') && !mb_check_encoding($data, 'UTF-8')) {
        $data = mb_convert_encoding($data, 'UTF-8', 'Windows-1252');
    }
    $patterns = wd_int_patterns();
    foreach (preg_split('/\r\n|\r|\n/', $data) as $n => $line) {
        $hits = array();
        foreach ($patterns as $key => $re) {
            if (preg_match($re, $line)) {
                $hits[] = $key;
            }
        }
        // Never show the database password, not even to an admin.
        $line = preg_replace('/(\bDB_PASSWORD\b\W*?[,=]\s*).+/', '$1••••••', $line);
        $len = function_exists('mb_strlen') ? mb_strlen($line, 'UTF-8') : strlen($line);
        if ($len > 1000) {
            $hits[] = 'long';
        }
        if ($len > WD_INT_PREVIEW_LINE) {
            $line = (function_exists('mb_substr') ? mb_substr($line, 0, WD_INT_PREVIEW_LINE, 'UTF-8') : substr($line, 0, WD_INT_PREVIEW_LINE)) . ' …';
        }
        $pv['lines'][] = array($line, $hits);
        foreach ($hits as $h) {
            $pv['hits'][$h][] = $n + 1;
        }
    }
    return $pv;
}

function wd_int_quarantine_list()
{
    return wd_get_json('integrity_quarantine');
}

/** Quarantine folder (created and locked on first use), '' if not writable. */
function wd_int_quarantine_dir()
{
    $dir = WB_PATH . '/var/modules/' . WD_MODULE_DIR . '/quarantine';
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
    if (!is_dir($dir) || !is_writable($dir)) {
        return '';
    }
    if (!is_file($dir . '/.htaccess')) {
        @file_put_contents($dir . '/.htaccess', "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
            . "<IfModule !mod_authz_core.c>\n    Order deny,allow\n    Deny from all\n</IfModule>\n");
    }
    if (!is_file($dir . '/index.php')) {
        @file_put_contents($dir . '/index.php', "<?php\nhttp_response_code(403);\nexit;\n");
    }
    return $dir;
}

/** Stored copy of a quarantine entry, '' if the id is invalid or the file is gone. */
function wd_int_quarantine_file($id)
{
    if (!preg_match('/^[0-9a-f]{16}$/', (string) $id)) {
        return '';
    }
    $f = WB_PATH . '/var/modules/' . WD_MODULE_DIR . '/quarantine/' . $id . '.bin';
    return is_file($f) ? $f : '';
}

/** Moves $from to $to, also across file systems. */
function wd_int_move($from, $to)
{
    if (@rename($from, $to)) {
        return true;
    }
    $mtime = @filemtime($from);
    if (@copy($from, $to)) {
        if (@unlink($from)) {
            @touch($to, (int) $mtime);
            return true;
        }
        @unlink($to);
    }
    return false;
}

/**
 * Moves an unknown file out of the site. $sha must be the checksum shown in
 * the preview: if the file changed since, nothing happens.
 * Returns '' on success, else 'unknown', 'changed' or 'failed'.
 */
function wd_int_quarantine($path, $sha, $user)
{
    $path = (string) $path;
    $r = wd_int_quarantine_many(array($path => (string) $sha), $user);
    return isset($r['errors'][$path]) ? $r['errors'][$path] : '';
}

/**
 * Moves several unknown files out of the site at once. $items maps path =>
 * expected checksum; null takes the checksum of the last scan, so a file
 * that changed since the check stays where it is.
 * Returns array('moved' => path => id, 'errors' => path => 'unknown'|'changed'|'used'|'failed');
 * 'used' (named in the root .htaccess) only happens in bulk.
 */
function wd_int_quarantine_many(array $items, $user)
{
    $res   = wd_int_result();
    $extra = isset($res['raw']['extra']) ? $res['raw']['extra'] : array();
    $list  = wd_int_quarantine_list();
    $dir   = null;
    $out   = array('moved' => array(), 'errors' => array());
    foreach (array_slice($items, 0, 1000, true) as $path => $sha) {
        $path = (string) $path;
        // Only files of the last scan that the release doesn't know.
        $file = isset($extra[$path]) ? wd_int_real_file($path) : '';
        if ($file === '') {
            $out['errors'][$path] = 'unknown';
            continue;
        }
        // In bulk a file the .htaccess relies on stays; one by one the
        // preview warns about it and the user decides.
        if ($sha === null && wd_int_htaccess_uses($path)) {
            $out['errors'][$path] = 'used';
            continue;
        }
        $sig  = wd_int_file_sig($file);
        $want = $sha === null ? (string) $extra[$path] : (string) $sha;
        if ($want === '' || $sig === '' || !hash_equals($sig, $want)) {
            $out['errors'][$path] = 'changed';
            continue;
        }
        if ($dir === null) {
            $dir = wd_int_quarantine_dir();
        }
        $id    = bin2hex(random_bytes(8));
        $mtime = (int) @filemtime($file);
        $size  = (int) @filesize($file);
        if ($dir === '' || !wd_int_move($file, $dir . '/' . $id . '.bin')) {
            $out['errors'][$path] = 'failed';
            continue;
        }
        $list[$id] = array('path' => $path, 'sha' => $sig, 'size' => $size, 'mtime' => $mtime,
            'user' => wd_cut((string) $user, 100), 'at' => time());
        $out['moved'][$path] = $id;
    }
    if (!$out['moved']) {
        return $out;
    }
    wd_set('integrity_quarantine', json_encode($list));

    // The files are gone: drop them from the last result and the lists right away.
    $acc = wd_int_accepted();
    $rep = wd_get_json('st_int_reported');
    foreach ($out['moved'] as $path => $id) {
        unset($res['raw']['extra'][$path], $acc[$path], $rep[$path]);
    }
    wd_store_set('int_result', json_encode($res));
    wd_set('integrity_accepted', json_encode($acc));
    wd_set('st_int_reported', json_encode($rep));

    $by    = sprintf(wd_l('EV_INT_ACTION_BY'), $user);
    $first = reset($out['moved']);
    if (count($out['moved']) === 1) {
        $path = key($out['moved']);
        wd_add_event('integrity', 'info', 'integrity:quarantine:' . $first, sprintf(wd_l('EV_INT_QUARANTINED'), $path),
            $by . "\nSHA256: " . $list[$first]['sha']);
    } else {
        $paths = array_keys($out['moved']);
        $lines = array_slice($paths, 0, WD_INT_EVENT_LINES);
        if (count($paths) > WD_INT_EVENT_LINES) {
            $lines[] = sprintf(wd_l('EV_INT_MORE'), count($paths) - WD_INT_EVENT_LINES);
        }
        wd_add_event('integrity', 'info', 'integrity:quarantine:' . $first, sprintf(wd_l('EV_INT_QUARANTINED_MANY'), count($paths)),
            $by . "\n" . implode("\n", $lines));
    }
    return $out;
}

/** Puts a quarantined file back. Returns '' on success, else 'unknown', 'exists' or 'failed'. */
function wd_int_restore($id, $user)
{
    $list = wd_int_quarantine_list();
    $src  = wd_int_quarantine_file($id);
    if (!isset($list[$id]) || $src === '' || !WdReleaseVerifier::isSafeRelPath($list[$id]['path'])) {
        return 'unknown';
    }
    $e    = $list[$id];
    $root = realpath(WB_PATH);
    $dest = $root . '/' . wd_int_disk_path($e['path'], wd_int_admin_dir());
    if (file_exists($dest)) {
        return 'exists';
    }
    if (!is_dir(dirname($dest))) {
        @mkdir(dirname($dest), 0755, true);
    }
    $realDir = realpath(dirname($dest));
    $base    = rtrim(str_replace('\\', '/', $root), '/') . '/';
    if ($realDir === false || strncmp(str_replace('\\', '/', $realDir) . '/', $base, strlen($base)) !== 0
        || !wd_int_move($src, $dest)) {
        return 'failed';
    }
    unset($list[$id]);
    wd_set('integrity_quarantine', json_encode($list));
    // Shown again at once; the next check confirms it.
    $res = wd_int_result();
    if (isset($res['raw']['extra'])) {
        $res['raw']['extra'][$e['path']] = $e['sha'];
        ksort($res['raw']['extra']);
        wd_store_set('int_result', json_encode($res));
    }
    wd_add_event('integrity', 'info', 'integrity:restore:' . $id, sprintf(wd_l('EV_INT_RESTORED'), $e['path']),
        sprintf(wd_l('EV_INT_ACTION_BY'), $user));
    return '';
}

/** Deletes a quarantined file for good. */
function wd_int_purge($id, $user)
{
    $list = wd_int_quarantine_list();
    if (!isset($list[$id])) {
        return false;
    }
    $src = wd_int_quarantine_file($id);
    if ($src !== '' && !@unlink($src)) {
        return false;
    }
    $path = $list[$id]['path'];
    unset($list[$id]);
    wd_set('integrity_quarantine', json_encode($list));
    wd_add_event('integrity', 'info', 'integrity:purge:' . $id, sprintf(wd_l('EV_INT_PURGED'), $path),
        sprintf(wd_l('EV_INT_ACTION_BY'), $user));
    return true;
}
