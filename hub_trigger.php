<?php
/**
 * WBCE Watchdog – hub_trigger.php
 *
 * Hub-side endpoint: a Satellite pings this with nothing but its
 * trigger_token ("?t=...") when a critical event needs the Hub's
 * attention now. No payload, no data returned beyond ok/forbidden -
 * this token can only mark one satellite urgent, nothing else, so a
 * plain query-string param is an accepted trade-off (least-privilege
 * token, low blast radius if it ever leaks).
 *
 * @module    wbce_watchdog
 * @version   0.7.0
 * @author    Jürgen Auerbach
 * @license   GNU General Public License
 * @platform  WBCE 1.5+
 */
require('../../config.php');
require_once __DIR__ . '/functions.php';

header('Content-Type: application/json; charset=utf-8');

if (wd_mode() !== 'hub') {
    http_response_code(404);
    echo json_encode(array('ok' => false));
    exit;
}

$token = isset($_GET['t']) ? trim($_GET['t']) : (isset($_POST['t']) ? trim($_POST['t']) : '');
$sat   = $token !== '' ? wd_satellite_by_trigger_token($token) : null;

if (!$sat) {
    http_response_code(403);
    echo json_encode(array('ok' => false));
    exit;
}

wd_satellite_update((int) $sat['id'], array('urgent' => 1));
echo json_encode(array('ok' => true));
exit;
