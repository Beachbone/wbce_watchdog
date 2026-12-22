<?php
/**
 * WBCE Watchdog – preinit.php
 *
 * Frontend/backend trigger. Loaded by framework/initialize.php on every
 * request (module function contains 'preinit'). Does one cheap query to
 * see whether a check is due and, if so, schedules the run for shutdown
 * so the visitor never waits for network calls.
 *
 * @module    wbce_watchdog
 * @version   0.7.0
 * @author    Jürgen Auerbach
 * @license   GNU General Public License
 * @platform  WBCE 1.5+
 */
defined('WB_PATH') or die("This file can't be accessed directly!");

if (PHP_SAPI === 'cli' || defined('WD_NO_TRIGGER')) {
    return;
}
// Only piggyback on plain GET requests – never on form posts, uploads or AJAX.
if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'GET') {
    return;
}
// The tool page has its own "check now" button; don't race with it.
if (isset($_SERVER['REQUEST_URI']) && strpos($_SERVER['REQUEST_URI'], 'tool=' . basename(__DIR__)) !== false) {
    return;
}
if (!isset($database) || !is_object($database)) {
    return;
}

require_once __DIR__ . '/functions.php';

if (wd_is_due()) {
    register_shutdown_function('wd_shutdown_run');
}
