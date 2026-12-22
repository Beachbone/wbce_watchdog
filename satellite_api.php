<?php
/**
 * WBCE Watchdog – satellite_api.php
 *
 * Satellite-side endpoint, called directly by a Hub's poll (never
 * included by WBCE) - so no WB_PATH guard, boot the framework ourselves.
 * Auth: "Authorization: Bearer <sat_api_key>". Disabled unless mode is
 * 'satellite' and the endpoint is explicitly switched on.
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

// Dependency self-test (see wd_selftest_auth_header()): reveals nothing but
// "did an Authorization header arrive at all" - safe to answer regardless
// of mode/enabled, so an admin can check this *before* switching to
// Satellite mode. No api_key needed; this proves nothing about identity.
if (isset($_GET['selftest'])) {
    echo json_encode(array('ok' => true, 'selftest' => true, 'header_seen' => wd_get_bearer_token() !== ''));
    exit;
}

if (wd_mode() !== 'satellite' || wd_get('sat_enabled') !== '1') {
    http_response_code(404);
    echo json_encode(array('ok' => false, 'error' => 'not available'));
    exit;
}

$expected = wd_get('sat_api_key');
$token    = wd_get_bearer_token();
if ($expected === '' || $token === '' || !hash_equals($expected, $token)) {
    http_response_code(403);
    echo json_encode(array('ok' => false, 'error' => 'forbidden'));
    exit;
}

echo json_encode(wd_satellite_build_response());
exit;
