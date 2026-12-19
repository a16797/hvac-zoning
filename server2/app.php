<?php

use \Thermostat\iThermostat;
use Monolog\Logger;

class App {
    // List of thermostats and full configuration
    private $zoneConfig;
    // General app configuration;
    private $appConfig;
    // thermostat adapters using iThermostat
    private $tstatInstance;
    // Master zone id (one whose thermostat is connected to equipment)
    private $masterZoneId;
    // All vents by thermostat ID
    private $ventInstance;
    // Logger instance
    private $log;
    // State persistence
    private $state;
    // Seconds between vent moves (tests set 0)
    private $ventMoveDelay = 2;

    // Tstats file should have a json definition for all room tstats and their vents
    public function __construct($configFile, Logger $log) {
        $this->log = $log;
        $config = json_decode(file_get_contents(__DIR__ . '/' . $configFile));
        if (empty($config)) {
            throw new Exception('Invalid zone JSON file.');
        }
        $this->zoneConfig = $config->zones;
        $this->appConfig = $config->parameters;
    }

    public function run() {
        $this->initState();
        $this->initEquipment();
        $this->control();
    }

    // One control pass: read thermostats, decide vent positions and master override, move vents, save state.
    private function control() {
        // Target vent positions, initialize all to open
        $ventTarget = [];
        foreach ($this->tstatInstance as $id=>$tstat) {
            $ventTarget[$id] = 100;
        }
        $master = $this->tstatInstance[$this->masterZoneId];
        $masterMode = $master->getMode();
        // Override mode to the call type, if it's in auto, as that's the only surefire way to figure out what's going to happen
        if ($masterMode == iThermostat::MODE_AUTO) {
            $masterMode = $master->getCall();
        }
        
        // If master mode is auto switching, then we don't know what'll happen until master makes a call

        if ($masterMode == iThermostat::MODE_OFF) {
            // We need to close master thermostat vent, and open all others
            $ventTarget[$this->masterZoneId] = 0;
            $this->log->addDebug("Thermostat in auto mode, closing master, and leaving others open.");
            $this->executeVentMoves($ventTarget);
            // Nothing more to do here
            return;
        }

        // Only calls matching mode would be respected
        $zonesOpen = 0; // increment each time we have zone that we don't want to close, except master
        $zonesOpenNames = [];
        $zonesOpenIds = [];
        foreach ($this->tstatInstance as $id=>$tstat) {
            // Skipping master
            if ($this->masterZoneId == $id) {
                continue;
            }
            // A non-master zone whose thermostat can't be read (e.g. offline / gone from Homebridge)
            // is treated as not calling, so the rest of the system keeps working.
            try {
                $call = $tstat->getCall();
            } catch (\Exception $e) {
                $this->log->addWarning("Can't read thermostat for zone {$this->zoneConfig->{$id}->name}; treating as off: " . $e->getMessage());
                $call = iThermostat::MODE_OFF;
            }
            // if call type does not match master mode, then we're closing this zone
            if ($call != $masterMode) {
                $ventTarget[$id] = 0;
            } else {
                // Should be already 100, as it was initialized, but just in case...
                $ventTarget[$id] = 100;
                $zonesOpen++;
                $zonesOpenNames[] = $this->zoneConfig->{$id}->name;
                $zonesOpenIds[] = $id;
            }
        }
        $this->log->addDebug("Number of non-master zones to open: ", $zonesOpenNames);
        // No-progress watchdog: abort zoning if a zone we're serving doesn't change temperature.
        if ($this->progressWatchdog($zonesOpenIds, $masterMode, $master)) {
            $this->saveState();
            return;
        }
        // See if we want to override master zone (not supported in "auto" mode, as heat/cool difference might collide)
        // Also need to make sure we've been uninterrupted with state file for long enough.
        do {
            if ($zonesOpen == 0) {
                // No additional zones are open, so override is not necessary
                break;
            }
            if ($master->getCall() != iThermostat::MODE_OFF) {
                // Master zone is already on, so no override necessary.
                break;
            }
            if ($this->state->override_present) {
                // Override was already set, so no need to do anything.
                $this->log->addDebug("Override was already set at {$this->state->override_set_time}. Not adding another one");
                break;
            }
            if ($masterMode == iThermostat::MODE_AUTO) {
                $this->log->addDebug("Overrides are not supported in auto mode");
                break;
            }
            if ((time() - $this->state->init_time) < $this->appConfig->override_activate_time) {
                $this->log->addDebug("State data is too new, needs to work for a bit longer to be sure.");
                break;
            }
            // Override master by threshold
            $this->log->addInfo("Setting override for master zone");
            $master->setOverride();
            $this->state->override_present = true;
            $this->state->master_checksum = $master->getChecksum();
            $this->state->override_set_time = date('Y-m-d H:i:s');
            $this->log->addInfo("New checksum: " . $this->state->master_checksum);
        } while (false); // run above code only once, so that we can use breaks for more readability
        // Override flag will not be removed until all zones reach target temperatures
        // If temperature was overwritten in the meantime (e.g. override rolled back by user), we'll not try again
        if ($zonesOpen == 0 && $this->state->override_present) {
            // remove master override
            // keep all zones open?
            if ($this->state->master_checksum == $master->getChecksum()) {
                $this->log->addInfo("Setting temperature back to remove override.");
                $master->removeOverride();
            } else {
                $this->log->addInfo("Thermostat data was externally modified. Override flag removed, but temperature not changed. ");
                $this->log->addInfo("Old: " . $this->state->master_checksum . "; New: " . $master->getChecksum());
            }
            $this->state->override_present = false;
            $this->state->master_checksum = $master->getChecksum();
            $this->state->override_set_time = '';
        } else { // NOTE: vent moves will not be executed if we've removed the override. This is to prevent conditioning master zone for an extra minute.
            // Close master zone if some others are open
            if ($zonesOpen > 0) {
                $ventTarget[$this->masterZoneId] = 0;
            }
            // If all non-master zones are closed, while master mode is "off" - revert all vents to default position for recirculation
            if ($zonesOpen == 0 && $master->getCall() == iThermostat::MODE_OFF) {
                $this->log->addInfo("Everything's off, moving to default positions to allow for recirculation");
                $ventTarget = $this->getDefaultVentTarget(); // full override
            }
            // Execute all moves
            $this->executeVentMoves($ventTarget);
        }
        $this->saveState();
    }

    /**
     * No-progress watchdog (added 2026-12-19).
     *
     * On 2026-12-19 Homebridge lost its Nest login and kept serving frozen thermostat values. The master
     * bedroom stayed "67F, calling for heat", so zoning sent all air there and kept the master-zone override
     * on for 2.5h: the room reached 79F. Now: if a non-master zone we keep open for heat (or cool) shows no
     * temperature change in that direction while the master is calling (equipment running) for `progress_timeout` seconds (default 1800, 0 disables),
     * remove the override, move all vents to default, and stay there (lockout) until that zone stops calling.
     * The lockout and the last trip are kept in the state file, which nagios_check.php reports (Checkmk
     * "Bedroom AC" -> Pushover).
     *
     * Returns true when zoning is aborted for this run (vents were moved to defaults already).
     */
    private function progressWatchdog($zonesOpenIds, $masterMode, $master) {
        $timeout = isset($this->appConfig->progress_timeout) ? (int)$this->appConfig->progress_timeout : 1800;
        if ($timeout <= 0) {
            return false;
        }
        $now = time();
        if (empty($this->state->progress)) {
            $this->state->progress = new stdClass();
        }

        // Lockout after a trip: stay at defaults until the tripped zone stops calling.
        if (!empty($this->state->watchdog_lockout)) {
            $lock = $this->state->watchdog_lockout;
            if (in_array($lock->zone, $zonesOpenIds)) {
                $this->log->addWarning("Watchdog lockout since " . date('Y-m-d H:i:s', $lock->since)
                    . ": {$lock->name} is still calling; keeping vents at default.");
                $this->executeVentMoves($this->getDefaultVentTarget());
                return true;
            }
            $this->log->addInfo("Watchdog lockout cleared: {$lock->name} stopped calling. Resuming zoning.");
            $this->state->watchdog_lockout = null;
            $this->state->progress = new stdClass();
        }

        $progress = $this->state->progress;
        // Forget zones we no longer serve
        foreach (array_keys(get_object_vars($progress)) as $id) {
            if (!in_array($id, $zonesOpenIds)) {
                unset($progress->$id);
            }
        }
        // Only time with the equipment running counts (e.g. no override yet in the first hour = no airflow).
        $equipmentOn = ($master->getCall() == $masterMode);
        foreach ($zonesOpenIds as $id) {
            $tstat = $this->tstatInstance[$id];
            if (!method_exists($tstat, 'getCurrentTemperature')) {
                continue; // adapter can't report temperature (nest/cli): no watchdog for it
            }
            $temp = $tstat->getCurrentTemperature();
            $p = isset($progress->$id) ? $progress->$id : null;
            // New baseline: zone just opened, mode changed, equipment idle, or not seen for 5 min (runs skipped)
            if (empty($p) || $p->mode != $masterMode || !$equipmentOn || ($now - $p->last_seen) > 300) {
                $progress->$id = (object)['since' => $now, 'temp' => $temp, 'mode' => $masterMode, 'last_seen' => $now];
                continue;
            }
            $p->last_seen = $now;
            if (($masterMode == iThermostat::MODE_HEAT && $temp > $p->temp)
                || ($masterMode == iThermostat::MODE_COOL && $temp < $p->temp)) {
                // Moving the right way: restart the window from here
                $p->since = $now;
                $p->temp = $temp;
                continue;
            }
            if ($now - $p->since >= $timeout) {
                $this->tripWatchdog($id, $p, $temp, $masterMode, $master);
                return true;
            }
        }
        return false;
    }

    private function tripWatchdog($id, $p, $temp, $masterMode, $master) {
        $name = $this->zoneConfig->{$id}->name;
        $minutes = round((time() - $p->since) / 60);
        $reason = "{$name} open for {$masterMode} for {$minutes} min with no temperature change "
            . "({$p->temp}F -> {$temp}F); stale thermostat data (Homebridge/Nest) or an equipment problem?";
        $this->log->addError("Watchdog tripped: {$reason} Removing override, vents to default until {$name} stops calling.");
        if ($this->state->override_present) {
            try {
                if ($this->state->master_checksum == $master->getChecksum()) {
                    $this->log->addInfo("Watchdog: setting master temperature back to remove override.");
                    $master->removeOverride();
                } else {
                    $this->log->addInfo("Watchdog: master thermostat was changed externally; override flag removed, temperature not changed.");
                }
            } catch (\Exception $e) {
                $this->log->addError("Watchdog: failed to remove master override: " . $e->getMessage());
            }
            $this->state->override_present = false;
            $this->state->override_set_time = '';
            try {
                $this->state->master_checksum = $master->getChecksum();
            } catch (\Exception $e) {
                $this->state->master_checksum = '';
            }
        }
        $trip = (object)['zone' => $id, 'name' => $name, 'since' => time(), 'reason' => $reason];
        $this->state->watchdog_lockout = $trip;
        $this->state->watchdog_last_trip = $trip;
        $this->state->progress = new stdClass();
        // Persist before moving vents: if a vent move throws, the override must not be removed twice.
        $this->saveState();
        $this->executeVentMoves($this->getDefaultVentTarget());
    }

    private function getDefaultVentTarget() {
        $ventTarget = [];
        foreach ($this->zoneConfig as $id=>$zone) {
            // When not set, leave fully open
            $ventTarget[$id] = (empty($zone->defaultOpen) ? 100 : $zone->defaultOpen);
        }
        return $ventTarget;
    }

    private function initState() {
        $file = getenv('STATE_FILE');
        if (!empty($file) && is_readable($file)) {
            $state = json_decode(file_get_contents($file));
            if (empty($state) // Don't have a valid state file
                || empty($state->last_update) // State last update is unknown
                || (time()-$state->last_update) > $this->appConfig->state_expiration // Last state update is too old
            ) {
                $this->log->addInfo("Invalid state file or it's been too long since update. Reinit to empty.");
                $this->state = $this->getEmptyState();
                return;
            }
            if (empty($state->homebridge_unique_id)) {
                $state->homebridge_unique_id = new stdClass();
            }
            $this->state = $state;
            return;
        }
        $this->log->addDebug("State file is not present");
        $this->state = $this->getEmptyState();
        return;
    }

    // Builds a state construct, when we don't have any, or when it's expired
    private function getEmptyState() {
        return (object)[
            'last_update' => time(),
            // Indicates how long we've had uninterrupted operation
            'init_time' => time(),
            'master_checksum' => '',
            'override_present' =>  false,
            'vent_error_timestamp' => new stdClass(),
            // Homebridge accessory uniqueId cache, keyed by serial number (uniqueId is not stable across Homebridge restarts)
            'homebridge_unique_id' => new stdClass(),
            // No-progress watchdog: per-zone baseline {since, temp, mode, last_seen}, active lockout, last trip
            'progress' => new stdClass(),
            'watchdog_lockout' => null,
            'watchdog_last_trip' => null,
        ];
    }

    private function saveState() {
        $file = getenv('STATE_FILE');
        if (empty($file)) {
            return;
        }
        $this->state->last_update = time();
        file_put_contents($file, json_encode($this->state, JSON_PRETTY_PRINT));
    }

    private function initEquipment() {
        foreach ($this->zoneConfig as $id=>$zone) {
            $adapter = \Thermostat\Factory::get($zone->thermostat, $this->state);
            $adapter->setLogger($this->log);
//            $this->log->addDebug("Seconds since check-in for {$id}: " . $adapter->getSecondsSinceLastUpdate());
            $this->tstatInstance[$id] = $adapter;
            if (!empty($zone->master) && $zone->master === true) {
                if (!empty($this->masterZoneId)) {
                    throw new Exception("Cannot have more than 1 master zone. ({$this->masterZoneId} and {$id} found)");
                }
                $this->masterZoneId = $id;
            }
            $this->ventInstance[$id] = [];
            // Assign all vents to this thermostat
            if (!empty($zone->vents)) {
                foreach ($zone->vents as $vent) {
                    $this->ventInstance[$id][] = VentFactory::get($vent);
                }
            }
        }
        if (empty($this->masterZoneId)) {
            throw new Exception("Must have exactly one master zone (one that's connected to equipment), but none found in config.");
        }
    }

    // Sorts all target states from most open to most closed, and executes all moves
    private function executeVentMoves($ventTarget, $delay=null) {
        if ($delay === null) {
            $delay = $this->ventMoveDelay;
        }
        // sorting all zones
        $ventTarget = $this->enforceMinAirflow($ventTarget);
        arsort($ventTarget);

        // Debug information about zone moves
        $ventTargetsText = "";
        foreach ($ventTarget as $id=>$percent) {
            $ventTargetsText .= $this->zoneConfig->{"$id"}->name . " = $percent%; ";
        }
        $this->log->addDebug($ventTargetsText);

        // Try and do the moves
        try {
            // First go through all vents and check if they're in the error state
            // if config parameter is enabled
            if (!empty($this->appConfig->check_vent_errors) && $this->appConfig->check_vent_errors === true) {
                foreach ($ventTarget as $id=>$percent) {
                    foreach ($this->ventInstance[$id] as $vent) {
                        if ($vent->errorPresent()) {
                            $this->log->addError("Vent ".$vent->getHumanReadableName()." error: " . $vent->errorReason() . "; Trying to self-heal.");
                            if (!empty($this->state->vent_error_timestamp) && 
                                property_exists($this->state->vent_error_timestamp, $id) && 
                                (time() - $this->state->vent_error_timestamp->$id) < 7200) {
                                throw new Exception("Can't self-heal vent ".$vent->getHumanReadableName()." as last attempt was too recently.");
                            } else {
                                // Make sure vent_error_timestamp exists
                                if (empty($this->state->vent_error_timestamp)) {
                                    $this->state->vent_error_timestamp = new stdClass();
                                }
                                $this->state->vent_error_timestamp->$id = time();
                                $vent->selfHeal();
                            }
                        }
                    }
                }
            }
            foreach ($ventTarget as $id=>$percent) {
                $ventTargetsText .= $this->zoneConfig->{"$id"}->name . " = $percent%; ";
                foreach ($this->ventInstance[$id] as $vent) {
                    //if ($id == 1) {$percent = 100-$percent;}
                    //$this->log->addDebug("{$id} => {$percent}%");
                    $vent->setOpen($percent);
                    sleep($delay);
                }
            }
        } catch (\Exception $e) {
            // If any of the vent moves fail
            // => moving everything to default
            $this->log->addError("Exception moving vent {$id} (" . $vent->getHumanReadableName() . ") for zone " . $this->zoneConfig->{"$id"}->name);
            foreach ($this->zoneConfig as $id=>$zoneData) {
                $this->log->addError("Resetting vents for zone " . $this->zoneConfig->{"$id"}->name . " to default " . $zoneData->defaultOpen . "%");
                foreach ($this->ventInstance[$id] as $vent) {
                    sleep($delay); // delay before the move, as if we have an exception thrown, we don't want delay to be skipped.
                    try {
                        $vent->setOpen($zoneData->defaultOpen);
                    } catch (\Exception $null) {
                        // nothing; we know there's going to be a problem anyways
                    }
                }
            }
            // Re-throw the original exception so we can let upstream processes know something went wrong.
            throw $e;
        }
    }

    // min_airflow enforcement
    private function enforceMinAirflow($ventTarget) {
        $flow = new Airflow($ventTarget);
        foreach ($ventTarget as $id=>$percent) {
            $flow->addZone($id, $this->zoneConfig->{$id}->airflow, ($id==$this->masterZoneId));
        }
        return $flow->getEnforced($this->appConfig->min_airflow);
    }

    // Reusable function to get environment variable, and throw an exception if none found
    // (as opposed to returning false by default)
    public static function getRequiredEnv($var) {
        $data = getenv($var);
        if (empty($data)) {
            throw new Exception("Please specify $var as environment variable to run.");
        }
        return $data;
    }
}
