<?php
/**
 * WBCE Watchdog – info.php
 *
 * @module    wbce_watchdog
 * @version   0.9.0
 * @author    Jürgen Auerbach
 * @license   GNU General Public License
 * @platform  WBCE 1.5+
 */
defined('WB_PATH') or die("This file can't be accessed directly!");

$module_directory   = 'wbce_watchdog';
$module_name        = 'WBCE Watchdog';
$module_function    = 'tool,preinit';
$module_version     = '0.9.0';
$module_platform    = '1.5';
$module_author      = 'Jürgen Auerbach';
$module_license     = 'GNU General Public License';
$module_description = 'Watchdog: checks for core updates, security advisories (RSS), new errorlog entries and changes to critical user groups, on WBCE 1.6.11+ also core files against the signed release – notifies via ntfy and/or e-mail.';
$module_icon        = 'fa fa-shield';
