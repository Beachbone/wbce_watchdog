<?php
/**
 * WBCE Watchdog – uninstall.php
 *
 * @module    wbce_watchdog
 * @version   0.9.0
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
$database->query("DROP TABLE IF EXISTS `" . TABLE_PREFIX . "mod_wbce_watchdog_store`");

// Quarantined files and the module's folder below var/
$wdVarDir = WB_PATH . '/var/modules/wbce_watchdog';
if (is_dir($wdVarDir)) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($wdVarDir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($wdVarDir);
}

$lock = WB_PATH . '/temp/wbce_watchdog.lock';
if (is_file($lock)) {
    @unlink($lock);
}
