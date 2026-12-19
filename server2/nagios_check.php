#!/usr/bin/php
<?php

$envFile = __DIR__ . '/zones/.env.bedrooms';
$bedEnv = getCustomEnv($envFile);
$state = json_decode(file_get_contents($bedEnv['STATE_FILE']), true);

$exitState = 0; // OK

$timeSinceUpdate =  time() - $state['last_update'];
$message = "Last update: {$timeSinceUpdate}s; ";
if ($timeSinceUpdate > 1800) {
    $exitState = 2;
}
// No-progress watchdog (app.php, 2026-12-19): CRITICAL while locked out, WARNING for 1h after it clears.
if (!empty($state['watchdog_lockout'])) {
    $exitState = 2;
    $message = "ZONING ABORTED since " . date('Y-m-d H:i', $state['watchdog_lockout']['since']) . ": "
        . $state['watchdog_lockout']['reason'] . " Vents at default until the zone stops calling. " . $message;
} elseif (!empty($state['watchdog_last_trip']) && (time() - $state['watchdog_last_trip']['since']) < 3600) {
    $exitState = max($exitState, 1);
    $message = "Zoning watchdog tripped at " . date('H:i', $state['watchdog_last_trip']['since'])
        . " (cleared since): " . $state['watchdog_last_trip']['reason'] . " " . $message;
}
/* NEST is disabled; Switched to Homebridge
$nestFile = $bedEnv['NEST_CACHE_FILE_PREFIX'] . md5($bedEnv['NEST_TOKEN']);
$nest = json_decode(file_get_contents($nestFile), true);

foreach ($nest as $tstat) {
    $connectionTimeDiff = time() - strtotime($tstat['last_connection']);
    $message .= "{$tstat['name']}: {$connectionTimeDiff}s; ";
    if ($connectionTimeDiff > 1800) {
        $exitState = 2;
    }
}
*/

$labels = [0 => 'OK ', 1 => 'WARNING ', 2 => 'CRITICAL '];
echo $labels[$exitState] . $message;
exit($exitState);

function getCustomEnv($file) {
    $contents = file_get_contents($file);
    preg_match_all('%(?P<key>.*)=(?P<val>.*)%', $contents, $matches);
    $res = [];
    foreach ($matches['key'] as $id => $key) {
        $res[$key] = $matches['val'][$id];
    }
    return $res;
}