<?php
/**
 * WBCE Watchdog – upgrade.php
 *
 * Table DDL lives in functions.php (wd_install_tables) and is idempotent,
 * so install and upgrade can never drift apart.
 *
 * @module    wbce_watchdog
 * @version   0.9.0
 * @author    Jürgen Auerbach
 * @license   GNU General Public License
 * @platform  WBCE 1.5+
 */
defined('WB_PATH') or die("This file can't be accessed directly!");

require_once __DIR__ . '/functions.php';

if (!wd_install_tables() && isset($admin) && is_object($admin) && method_exists($admin, 'print_error')) {
    $admin->print_error('WBCE Watchdog: ' . $GLOBALS['wd_db_error']);
}

// 0.5.1: forum feeds moved from forum.wbce.org to community.wbce.org
wd_migrate_feeds();

// 0.7.0: poll history table for the Satellites tab is created by wd_install_tables() above.
// 0.8.0: no schema change (satellites report admin_url inside last_data).
// 0.9.0: table mod_wbce_watchdog_store (core file check, WBCE 1.6.11+) is created by wd_install_tables() above.
