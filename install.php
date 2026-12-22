<?php
/**
 * WBCE Watchdog – install.php
 *
 * @module    wbce_watchdog
 * @version   0.7.0
 * @author    Jürgen Auerbach
 * @license   GNU General Public License
 * @platform  WBCE 1.5+
 */
defined('WB_PATH') or die("This file can't be accessed directly!");

require_once __DIR__ . '/functions.php';

if (!wd_install_tables() && isset($admin) && is_object($admin) && method_exists($admin, 'print_error')) {
    $admin->print_error('WBCE Watchdog: ' . $GLOBALS['wd_db_error']);
}
