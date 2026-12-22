<?php
/**
 * WBCE Watchdog – uninstall.php
 *
 * @module    wbce_watchdog
 * @version   0.7.0
 * @author    Jürgen Auerbach
 * @license   GNU General Public License
 * @platform  WBCE 1.5+
 */
defined('WB_PATH') or die("This file can't be accessed directly!");

$database->query("DROP TABLE IF EXISTS `" . TABLE_PREFIX . "mod_wbce_watchdog_events`");
$database->query("DROP TABLE IF EXISTS `" . TABLE_PREFIX . "mod_wbce_watchdog_seen`");
$database->query("DROP TABLE IF EXISTS `" . TABLE_PREFIX . "mod_wbce_watchdog_satellites`");
$database->query("DROP TABLE IF EXISTS `" . TABLE_PREFIX . "mod_wbce_watchdog_sat_polls`");
$database->query("DROP TABLE IF EXISTS `" . TABLE_PREFIX . "mod_wbce_watchdog_settings`");

$lock = WB_PATH . '/temp/wbce_watchdog.lock';
if (is_file($lock)) {
    @unlink($lock);
}
