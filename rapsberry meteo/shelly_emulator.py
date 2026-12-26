#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""Emulated Shelly energy meter for the Marstek Venus E 3.0.

The battery polls its meter with Shelly RPC calls (JSON over UDP). This script
answers those calls in the place of a real meter:

    Venus E -- UDP 1010 / 2220, EM.GetStatus --> shelly_emulator.py
                                                     |
                                                     | UDP 2223, EM1.GetStatus
                                                     v
                                          real Shelly Pro EM-50 (grid clamp)

It poses as a Shelly Pro 3EM by default, on purpose: the real meter in the
house is a Pro EM-50, which answers neither those ports nor that method, so the
battery cannot mix the two up.

Every poll triggers a new read of the real meter. The battery corrects its
output by each value it is given, so an old value makes it repeat a correction
and swing: /dev/shm/energy_latest.json and the MQTT topic (one message every
4-7 s) are too slow for this. When the meter cannot be read NO answer is sent,
which to the battery is a meter that went offline.

What is sent can differ from what was read, see Control: shelly_emu.php picks
the mode ("estate" = real readings, "inverno" = recharge from the grid when the
SoC is low, no discharge below a threshold) and shows the state written to
STATE_PATH.

Sign, same as the real meter: + = importing from the grid, - = exporting.

    python3 shelly_emulator.py                  # normal use
    python3 shelly_emulator.py --fixed 150      # bench test, this machine only
    python3 shelly_emulator.py --query 127.0.0.1    # act as the battery, once

Port 1010 needs root or CAP_NET_BIND_SERVICE (see meteo-shelly-emu.service).
"""

import argparse
import json
import math
import os
import select
import socket
import sys
from collections import deque
import time as _time
from time import monotonic, time

# -------- Real meter --------
METER_MAC = "44:1d:64:74:e3:84"   # Shelly Pro EM-50; its address is DHCP
METER_PORT = 2223                 # "RPC over UDP" listen port on the Shelly
METER_CHANNEL = 0                 # em1:0 = grid clamp (em1:1 is the PV)
METER_TIMEOUT = 0.5               # seconds per try; it normally takes 0.03
METER_TRIES = 2

# -------- Emulated meter --------
# type -> (UDP ports, device id). Venus firmwares use 1010 or 2220 for the 3EM.
DEVICES = {
    "pro3em": ((1010, 2220), "shellypro3em-c0ffee001010"),
    "proem50": ((2223,), "shellyproem50-c0ffee002223"),
}

# -------- Modes --------
CFG_PATH = "/var/www/html/shelly_emu.json"       # written by shelly_emu.php
STATE_PATH = "/dev/shm/shelly_emu_state.json"    # read by shelly_emu.php
RECAL_PATH = "/var/www/html/shelly_emu_calib.json"   # shelly_emu.php: recalibration asked by hand
RECAL_NEAR_W = 30                 # W from it at which the battery is there: sent 0 from then on (it ignores ~10 W)
RECAL_FAR_W = 60                  # ...until it is this far off
RECAL_GAIN = 0.4                  # part of the distance sent at each poll: the battery may answer late
RECAL_PAUSE_W = 2000              # W from the grid (its charge included) that suspend it...
RECAL_RESUME_W = 1000             # ...until the grid is back below this
RECAL_ROOM_W = 100                # W kept free below RECAL_PAUSE_W when it resumes
BATTERY_PATH = "/dev/shm/battery_latest.json"    # mqtt_receiver.py, every ~7 s
ENERGY_PATH = "/dev/shm/energy_latest.json"      # mqtt_receiver.py, PV power every 4-7 s
RS485_PATH = "/dev/shm/battery_control.json"     # battery_bridge.py
RS485_ON = 21930                  # battery driven over Modbus, meter ignored
BATTERY_MAX_AGE = 60              # s; older battery data = real readings only
STATE_INTERVAL = 2                # s between state files
HISTORY_STEP = 5                  # s between points of the page's chart
HISTORY_POINTS = 180              # 15 minutes
HOLD_RELEASE = 1                  # %, above soc_hold before discharging again
IDLE_W = 20                       # W, a battery below this counts as stopped
TRIM_GAIN = 0.1
TRIM_MAX = 200                    # W
SMALL_HYST = 30                   # W, a discharge stops this far below min_discharge_w
SMALL_SOC_MAX = 99                # %, from here min_discharge_w is not applied
LAT, LON = 46.0186, 11.9931       # house, as in consigli.py: sunset and sunrise
SUN_DOWN = -0.833                 # degrees: the sun's upper edge on the horizon
AFTERNOON_FROM = 12               # local hour the afternoon starts; it ends at sunset
PV_MAX_AGE = 60                   # s; older PV data = no afternoon cap
PV_START_W = 20                   # W of PV that start the winter morning
OVER_PV_W = 30                    # W; a charge this far above the PV comes from the grid
FORECAST_PATH = "/dev/shm/pv_previsto.json"   # consigli.py: today's PV forecast
FORECAST_MAX_AGE = 6 * 3600       # s; an older weather download is not used
FULL_PATH = "/home/admin/Desktop/meteo/batt_full.json"   # SD: when the SoC last reached 100 %
FULL_SAVE_EVERY = 600             # s between two writes while it stays at 100 %
BATTERY_WH = 5120                 # Venus E 3.0, as BATT_WH in consigli.py
NIGHT_KEEP_WH = 1000              # Wh the winter night leaves in the battery
NIGHT_UNTIL = 9                   # local hour the rest has to last until
RESERVE_SOC = 80                  # %; below this at sunset the night depends on tomorrow's sun:
RESERVE_PV_WH = 4000              # Wh forecast for tomorrow it takes to discharge
RESERVE_FLOOR = 40                # %; at RESERVE_SOC or more, little sun tomorrow: discharge down to this
RESERVE_PATH = "/home/admin/Desktop/meteo/batt_riserva.json"   # SD: tonight's decision
GUARD_LOG_EVERY = 60              # s between two journal lines of the grid-charge guard

# name -> (default, min, max); shelly_emu.php checks the same ranges
PARAMS = {
    "soc_start": (16, 12, 90),        # %, winter: a charge starts at or below
    "soc_hold": (18, 12, 100),        # %, winter: no discharge at or below
    "soc_stop": (20, 13, 100),        # %, winter: and ends at or above
    "charge_w": (500, 100, 2500),     # W, winter charge power
    "max_grid_w": (3000, 500, 6000),  # W, the charge is cut back above this
    "offset_w": (0, -500, 500),       # W added to the real readings
    "min_discharge_w": (150, 0, 1000),  # W, no discharge for a smaller demand; 0 = off
    "night_max_w": (150, 0, 2500),    # W, winter: lowest discharge cap from sunset to sunrise; 0 = no cap
    "afternoon_soc": (70, 0, 100),    # %, winter afternoon below this: discharge <= PV; 0 = off
    "morning_soc": (30, 0, 100),      # %, winter PV start to noon below this: no discharge; 0 = off
    "calib_days": (3, 0, 30),         # days without 100 % before the calibration; 0 = off
    "recal_w": (500, 100, 1000),      # W, charge of the recalibration asked by hand
    "solo_free_soc": (80, 0, 100),    # %, "solo carica" ends here for the rest of the day; 0 = no solo carica
}

STATS_INTERVAL = 600              # seconds between summary lines in the journal
METER_LOG_AFTER = 10              # s without the meter before it is logged: single
                                  # lost reads are routine, once a minute or so
CLIENT_QUIET = 120                # a client silent this long is reported


def log(msg):
    # No timestamp: journald adds its own.
    print(msg, flush=True)


class Meter:
    """Reads the grid power from the real Shelly over UDP."""

    def __init__(self, host=None):
        self.fixed_host = host
        self.host = host
        self.request_id = 0

    def find(self):
        """Current address of the meter, from its MAC in the ARP table."""
        if self.fixed_host:
            return self.fixed_host
        try:
            with open("/proc/net/arp") as f:
                for line in f:
                    cols = line.split()
                    # Flags 0x0 is an entry the kernel never resolved.
                    if (len(cols) >= 4 and cols[3].lower() == METER_MAC
                            and cols[2] != "0x0"):
                        return cols[0]
        except OSError:
            pass
        return None

    def read(self):
        """Grid power in W. Raises OSError when the meter does not answer."""
        error = OSError("meter not in the ARP table")
        for _ in range(METER_TRIES):
            host = self.host or self.find()
            if not host:
                break
            try:
                power = self._ask(host)
            except (OSError, ValueError) as e:
                error = e
                self.host = None          # look its address up again
            else:
                self.host = host
                return power
        raise OSError(f"meter unreadable: {error}")

    def _ask(self, host):
        self.request_id += 1
        request = {"id": self.request_id, "src": "shelly_emulator",
                   "method": "EM1.GetStatus", "params": {"id": METER_CHANNEL}}
        # A new socket per read: a late answer to an earlier read is dropped.
        with socket.socket(socket.AF_INET, socket.SOCK_DGRAM) as s:
            s.settimeout(METER_TIMEOUT)
            s.connect((host, METER_PORT))
            s.send(json.dumps(request).encode())
            reply = json.loads(s.recv(4096))
        try:
            return float(reply["result"]["act_power"])
        except (KeyError, TypeError) as e:
            raise ValueError(f"unexpected answer {reply}") from e


def sun_elevation(ts, lat=LAT, lon=LON):
    """Elevation of the sun in degrees at unix time ts (within ~0.5 degrees)."""
    d = ts / 86400 - 10957.5              # days since J2000.0
    g = math.radians((357.529 + 0.98560028 * d) % 360)
    q = (280.459 + 0.98564736 * d) % 360
    ecl = math.radians(q + 1.915 * math.sin(g) + 0.020 * math.sin(2 * g))
    tilt = math.radians(23.439 - 0.00000036 * d)
    ra = math.atan2(math.cos(tilt) * math.sin(ecl), math.cos(ecl))
    dec = math.asin(math.sin(tilt) * math.sin(ecl))
    hour = math.radians((280.46061837 + 360.98564736629 * d + lon) % 360) - ra
    lat = math.radians(lat)
    return math.degrees(math.asin(math.sin(lat) * math.sin(dec)
                                  + math.cos(lat) * math.cos(dec) * math.cos(hour)))


def load_json(path):
    try:
        with open(path, encoding="utf-8") as f:
            v = json.load(f)
        return v if isinstance(v, dict) else {}
    except (OSError, ValueError):
        return {}


def clean_cfg(raw):
    """A usable configuration whatever the file holds."""
    cfg = {"mode": "inverno" if raw.get("mode") == "inverno" else "estate"}
    for key, (default, low, high) in PARAMS.items():
        value = raw.get(key, default)
        if isinstance(value, bool) or not isinstance(value, (int, float)):
            value = default
        cfg[key] = min(high, max(low, value))
    if cfg["soc_stop"] <= cfg["soc_start"]:
        cfg["soc_stop"] = cfg["soc_start"] + 1
    cfg["soc_hold"] = max(cfg["soc_hold"], cfg["soc_start"])
    return cfg


class Control:
    """Decides what the battery is told, given what the meter really reads.

    The battery drives the reading to zero by adding it to its own output, so
    a constant fake value would ramp it to full power. To charge at charge_w it
    is sent the DISTANCE from that power instead: "exporting 500 W" while it is
    idle, about zero once it charges at 500 W.

    Its real power is only measured every ~7 s, too slow for that. In between
    it is worked out from the meter: at each battery measurement the rest of
    the house is grid - charge, and until the next one charge = grid - rest.

    At or below soc_hold the grid import is hidden, so the battery does not
    discharge; PV surplus is still shown, so it can charge. A battery that is
    discharging when the hold begins is first sent the value that stops it: a
    plain 0 means "carry on as you are" and it would keep discharging.

    On real readings, a house demand below min_discharge_w is hidden the same
    way, so the battery does not discharge for it, unless it is at
    SMALL_SOC_MAX or above. The demand is the house without the battery
    (`rest`), known exactly only at battery measurements: it is judged there,
    except that an idle battery is let go at once when the reading itself
    reaches the threshold.

    In winter, from sunset to sunrise, the discharge is capped at what makes
    the battery last until NIGHT_UNTIL: its energy less NIGHT_KEEP_WH, divided
    by the hours left until then, worked out again at every poll and never
    below night_max_w (user's rule, 2026-12-24; 0 = no cap at all). The cap is
    held the same way the charge is held at charge_w: the battery is sent its
    distance from that discharge. The distance is also kept within cap minus
    the last measured discharge, so a load switching on between two
    measurements cannot push it past the cap.

    In the winter afternoon (AFTERNOON_FROM to sunset), with the SoC below
    afternoon_soc, the same cap is the power the PV is producing, so the
    battery gives the house no more than the sun puts back. With less PV than
    min_discharge_w the cap is 0: it gives nothing, and once it is still,
    while the PV is also below the house use, it is sent a fixed 0. Released
    HOLD_RELEASE above the threshold; skipped without fresh PV data.

    In the winter morning, from the first fresh PV reading of the day at
    PV_START_W or more until AFTERNOON_FROM, with the SoC below morning_soc,
    the battery gives nothing at all (a cloud later on does not end the
    morning; no PV data, no morning): the reading is held as at
    soc_hold, so it only charges, from PV surplus. This comes before the night
    cap and before min_discharge_w. Released HOLD_RELEASE above the threshold.

    Calibration, in both modes: when the SoC has not reached 100 % for more
    than calib_days days (FULL_PATH, on the SD card), the battery gives
    nothing at all, day and night, and only charges from PV surplus
    (hold_reading), until it reaches 100 %: its SoC reading drifts without a
    full charge now and then. It comes before "solo carica" and every other
    rule on real readings; the winter grid charge and soc_hold go on as before.

    Recalibration by hand (the button of shelly_emu.php, RECAL_PATH), in both
    modes: the battery charges from the grid at recal_w, like the winter
    charge, until it reaches 100 %; then the usual rules are back. It comes
    before everything else. It runs while the request is newer than the last
    100 % (FULL_PATH), both on the SD card, so it goes on after a reboot.
    max_grid_w does not apply: above RECAL_PAUSE_W from the grid the charge is
    suspended, and it goes on as soon as the grid is below RECAL_RESUME_W. The
    battery never discharges meanwhile, suspended or not.

    "Solo carica", in both modes: from sunrise to sunset, when the PV forecast
    for the rest of the day (consigli.py, FORECAST_PATH) is less than what the
    battery lacks to be full ((100 - SoC) % of BATTERY_WH), the battery gives
    nothing at all and only charges from PV surplus (hold_reading). It is
    decided once a day, the first time after sunrise that a fresh forecast and
    SoC are there, and holds until sunset, a restart included, unless the SoC
    reaches solo_free_soc first (80 %): then it ends for the rest of the day
    and the usual rules apply (user's choice, 2026-12-23). solo_free_soc = 0
    turns the rule off. This comes
    before every other rule on real readings; the winter grid charge and the
    soc_hold block go on as before.

    Night reserve, in both modes (user's rules, 2026-12-25), when the PV
    forecast for the next day is RESERVE_PV_WH or less: with the SoC at sunset
    below RESERVE_SOC the battery gives nothing until sunrise (hold_reading);
    from RESERVE_SOC up it discharges down to RESERVE_FLOOR, then gives nothing
    until sunrise, and the night cap spreads what is above that floor. Decided
    at the first poll after sunset with fresh battery data, and kept on the SD
    card (RESERVE_PATH), so a restart does not decide again on a lower SoC. No
    fresh forecast counts as little sun, until it comes. It comes after the
    calibration and before the night cap.

    Outside the winter charge from the grid, the battery must never charge
    from the grid. A battery that is not discharging is never sent less than
    the real export: a reading worked out from a wrong `rest` (a load switching
    at a battery measurement) once sent -1345 W with +28 W on the grid, and the
    battery charged at 1336 W with 371 W of PV. A discharging one may still
    be sent down to minus its discharge, which stops it. And when the measured
    charge is over the PV by OVER_PV_W while the grid imports, it is sent at
    least the real import (at most its charge), so it comes down at once. Both
    are real readings, taken at every poll, so the correction ends by itself
    as the battery comes down. See no_grid_charge().

    With no fresh battery data, or while battery_bridge.py is charging it over
    Modbus, the readings go out unaltered, except in a recalibration.
    """

    def __init__(self):
        self.cfg = clean_cfg({})
        self.charging = False
        self.holding = False
        self.since = None
        self.soc = self.charge = None
        self.battery_ts = 0           # mtime of the last battery data used
        self.rest = None              # W, grid power without the battery
        self.trim = 0.0
        self.limited = False
        self.small = True             # house demand below min_discharge_w
        self.small_on = False         # ...and the reading hidden for it
        self.night = False            # sun below the horizon
        self.capped = False           # discharge held at a cap...
        self.cap_why = None           # ..."notte" or "pomeriggio"
        self.cap_w = None
        self.afternoon_low = False    # SoC under afternoon_soc (with hysteresis)
        self.morning_low = False      # SoC under morning_soc (with hysteresis)
        self.pv_day = None            # local date the PV started producing
        self.full_ts = self.load_full()   # last time the SoC was at 100 %
        self.calib = False            # calibration running
        self.request = None           # when a recalibration was asked, None if cancelled
        self.forced = None            # the same, while that recalibration runs
        self.paused = False           # ...and it is suspended, too much from the grid
        self.solo = None              # {"giorno", "on", "previsto_wh", "manca_wh", "soc"}: today's "solo carica"
        self.reserve = None           # {"giorno", "on", "floor", "previsto_wh", "soc"}: the night before "giorno"
        self.kept = False             # held by it now
        self.guard = False            # the last value was raised by no_grid_charge()
        self.standby = False          # a still battery is sent its few W of grid charge
        self.guard_log = 0
        self.pv = None                # W, from ENERGY_PATH
        self.pv_ts = 0
        self.grid_log = deque(maxlen=40)
        self.recal_moves = deque()    # recalibration: (time, W) the charge moved since the last measurement
        self.recal_sent = deque(maxlen=3)     # ...the last values sent
        self.recal_grid = None        # ...and the last grid reading
        self.steady = False           # ...it charges at recal_w: sent a plain 0
        self.note = ""
        self.real = self.sent = None
        self.sent_ts = None
        self.history = deque(maxlen=HISTORY_POINTS)
        self.next_state = self.next_point = 0

    @staticmethod
    def load_full():
        """When the SoC last reached 100 %; a missing file counts as now, so a
        new install does not start a calibration out of the blue."""
        ts = load_json(FULL_PATH).get("ts")
        if isinstance(ts, (int, float)) and not isinstance(ts, bool):
            return float(ts)
        now = time()
        Control.save_full(now)
        return now

    @staticmethod
    def save_full(ts):
        try:
            tmp = FULL_PATH + ".tmp"
            with open(tmp, "w") as f:
                json.dump({"ts": int(ts)}, f)
                f.flush()
                os.fsync(f.fileno())
            os.replace(tmp, FULL_PATH)
        except OSError as e:
            log(f"last full charge not saved: {e}")

    def calibrating(self, now):
        """Whether the calibration runs: see the class notes."""
        days = self.cfg["calib_days"]
        on = bool(days) and now - self.full_ts > days * 86400
        if on != self.calib:
            when = _time.strftime("%d/%m %H:%M", _time.localtime(self.full_ts))
            log(f"calibration {'ON' if on else 'off'}: last 100 % on {when}, SoC {self.soc} %")
            self.calib = on
        return on

    def resume(self, now):
        """Pick up a charge that was running before a restart."""
        reserve = load_json(RESERVE_PATH)
        if isinstance(reserve.get("on"), bool):
            self.reserve = reserve
        old = load_json(STATE_PATH)
        if now - old.get("ts", 0) >= 600:
            return
        self.holding = old.get("holding") is True
        solo = old.get("solo")
        if isinstance(solo, dict) and solo.get("giorno") == _time.strftime("%Y-%m-%d", _time.localtime(now)):
            self.solo = solo
        if old.get("charging") is True:
            self.charging = True
            self.since = old.get("since")
            log("resuming the winter charge")

    def refresh(self, now):
        cfg = clean_cfg(load_json(CFG_PATH))
        if cfg != self.cfg:
            log(f"settings: {cfg}")
            if cfg["recal_w"] != self.cfg["recal_w"]:
                self.steady = False       # go to the new power, however near
            self.cfg = cfg
        ask = load_json(RECAL_PATH)
        ts = ask.get("ts")
        self.request = (ts if ask.get("on") is True and isinstance(ts, (int, float))
                        and not isinstance(ts, bool) else None)
        try:
            ts = os.stat(BATTERY_PATH).st_mtime
        except OSError:
            ts = 0
        battery = load_json(BATTERY_PATH) if ts != self.battery_ts else {}
        try:
            pv_ts = os.stat(ENERGY_PATH).st_mtime
        except OSError:
            pv_ts = 0
        if pv_ts != self.pv_ts:
            pv = load_json(ENERGY_PATH).get("pv_power")
            if isinstance(pv, (int, float)) and not isinstance(pv, bool):
                self.pv, self.pv_ts = max(0.0, float(pv)), pv_ts
        rs485 = load_json(RS485_PATH)
        modbus = (rs485.get("rs485") == RS485_ON
                  and now - rs485.get("ts", 0) < BATTERY_MAX_AGE)
        self.update(now, ts, battery, modbus)

    def update(self, now, battery_ts, battery, modbus):
        """Take in a battery measurement and move the winter charge along."""
        soc, ac = battery.get("soc"), battery.get("ac_power")
        if soc is not None and ac is not None:
            self.battery_ts = battery_ts
            self.soc = soc
            self.charge = -ac         # ac_power is negative while charging
            self.measured()
            if soc >= 100 and (now - self.full_ts >= FULL_SAVE_EVERY or self.forced
                               or (self.request or 0) > self.full_ts):
                self.full_ts = now
                self.save_full(now)
        if self.recalibrate(now):
            # Also without fresh battery data (its Modbus drops for ~35 min now
            # and then): the real readings would let it discharge.
            self.note = "carica"
        elif self.cfg["mode"] != "inverno":
            self.stop("letture reali")
            self.holding = False
        elif ((self.holding or self.kept and self.night)
                and now - self.battery_ts > BATTERY_MAX_AGE):
            self.note = "blocco scarica"      # the safe side without a SoC
        elif now - self.battery_ts > BATTERY_MAX_AGE:
            # Not the end of the charge: it goes on when the data is back.
            self.note = "dati batteria assenti: letture reali"
        elif modbus:
            self.note = "carica via Modbus in corso: letture reali"
        elif self.charging and self.soc >= self.cfg["soc_stop"]:
            self.stop("letture reali")
            self.hold()
        elif not self.charging and self.soc <= self.cfg["soc_start"]:
            self.charging, self.since = True, int(now)
            self.trim = 0.0
            self.note = "carica"
            log(f"winter charge: start, SoC {self.soc} %")
        elif self.charging:
            self.note = "carica"
        else:
            self.hold()

    def recalibrate(self, now):
        """Whether a recalibration asked by hand runs: see the class notes."""
        forced = self.request if (self.request or 0) > self.full_ts else None
        if forced and not self.forced:
            log(f"recalibration: start, SoC {self.soc} %")
            if not self.charging:
                self.charging, self.since = True, int(now)
            self.holding = False
            self.trim = 0.0
            self.recal_moves.clear()
            self.recal_sent.clear()
            self.steady = False
            self.recal_grid = None
        elif self.forced and not forced:
            log(f"recalibration: {'cancelled' if self.request is None else 'done'}, SoC {self.soc} %")
            self.charging = False
            self.stop("letture reali")
        if not forced:
            self.paused = False
        self.forced = forced
        return forced is not None

    def hold(self):
        """Whether discharging is blocked, when no charge is running."""
        limit = self.cfg["soc_hold"]
        if self.holding:
            limit += HOLD_RELEASE - 0.01      # released AT the upper level
        holding = self.soc <= limit
        if holding != self.holding:
            log(f"discharge {'blocked' if holding else 'allowed'}, "
                f"SoC {self.soc} %")
        self.holding = holding
        self.note = "blocco scarica" if holding else "letture reali"

    def stop(self, note):
        if self.charging:
            log(f"winter charge: stop, SoC {self.soc} %")
        self.charging, self.since = False, None
        self.trim = 0.0
        self.note = note

    def measured(self):
        if self.grid_log:
            # The reading taken with the measurement, about 1 s before its file.
            when = self.battery_ts - 1
            ts, grid = min(self.grid_log, key=lambda e: abs(e[0] - when))
            if abs(ts - when) < 5:
                self.rest = grid - self.charge
                demand = self.rest + self.cfg["offset_w"]
                limit = self.cfg["min_discharge_w"]
                if not self.small:
                    limit -= SMALL_HYST
                # Surplus (demand <= 0) is left to the battery: it charges.
                self.small = 0 < demand < limit
        if self.charging and not self.limited and not self.forced:
            # Takes out a constant error: the battery does not hold exactly 0.
            self.trim += TRIM_GAIN * (self.cfg["charge_w"] - self.charge)
            self.trim = min(TRIM_MAX, max(-TRIM_MAX, self.trim))

    def reading(self, grid, now):
        """The value to send for a real reading of `grid` W."""
        self.grid_log.append((now, grid))
        self.limited = False
        self.small_on = False
        self.capped = False
        self.cap_why = self.cap_w = None
        self.guard = False
        self.standby = False
        self.night = sun_elevation(now) < SUN_DOWN
        if self.note == "blocco scarica":
            value = self.hold_reading(grid)
        elif self.note != "carica":
            value = grid + self.cfg["offset_w"]
            if (self.small and abs(self.charge or 0) <= IDLE_W
                    and value >= self.cfg["min_discharge_w"]):
                self.small = False            # a load came on: act now
            winter = self.cfg["mode"] == "inverno" and self.note == "letture reali"
            if self.note == "letture reali" and self.calibrating(now):
                value = self.hold_reading(grid)
                self.capped, self.cap_why, self.cap_w = True, "calibrazione", 0
            elif self.note == "letture reali" and self.solo_carica(now):
                value = self.hold_reading(grid)
                self.capped, self.cap_why, self.cap_w = True, "solo carica", 0
            elif self.note == "letture reali" and self.night_reserve(now):
                value = self.hold_reading(grid)
                self.capped, self.cap_why, self.cap_w = True, "riserva", 0
            elif winter and self.morning_hold(now):
                value = self.hold_reading(grid)
                self.capped, self.cap_why, self.cap_w = True, "mattina", 0
            elif (self.note == "letture reali" and self.cfg["min_discharge_w"]
                    and self.small and now - self.battery_ts <= BATTERY_MAX_AGE
                    and self.soc is not None and self.soc < SMALL_SOC_MAX):
                value = self.hold_reading(grid)
                self.small_on = True
            elif winter:
                cap, why = self.winter_cap(now)
                if cap is not None:
                    value = self.cap_reading(grid, value, cap, why)
        elif self.forced:
            value = self.recal_reading(grid, now)
        else:
            if self.rest is None:
                self.rest = grid - (self.charge or 0)
            target = self.cfg["charge_w"] + self.trim
            value = (grid - self.rest) - target
            # A load switching on looks like charge until the next measurement:
            # do not let it throw the battery into a deep discharge.
            value = min(300, max(-target, value))
            value = min(value, grid)          # more PV surplus than that: take it
            over = grid - self.cfg["max_grid_w"]
            if over > value:
                value, self.limited = over, True
        if self.note in ("letture reali", "blocco scarica"):
            value = self.no_grid_charge(grid, value, now)
        self.real, self.sent, self.sent_ts = grid, value, int(now)
        return value

    def recal_reading(self, grid, now):
        """What brings the battery to the recalibration's charge, then a plain
        0 ("carry on as you are") until it is full; what stops it while
        suspended. Never a value that makes it discharge.

        On the way there, between two battery measurements its charge is
        followed on the grid: of each change there, what the last values sent
        can explain is the battery, the rest is a load switching. So a value
        is repeated until the battery really moves (it ignores a single one,
        seen 2026-12-24), and a load is not taken for charge. PV surplus is
        not followed."""
        if self.charge is None:
            return 0                      # just started: carry on until it is measured
        if self.recal_grid is not None and self.recal_sent:
            low, high = min(0, -max(self.recal_sent)), max(0, -min(self.recal_sent))
            self.recal_moves.append((now, min(high, max(low, grid - self.recal_grid))))
        self.recal_grid = grid
        while self.recal_moves and self.recal_moves[0][0] <= self.battery_ts - 1:
            self.recal_moves.popleft()
        charge = self.charge + sum(v for _, v in self.recal_moves)
        # The battery's own swings are left out, or near 1000 W it would suspend
        # itself, find the grid free and start again, over and over: what it
        # charges beyond its power, and what it gives while it is being stopped.
        # For the same reason it resumes only if its charge then fits, which
        # is stricter than RECAL_RESUME_W above 900 W only.
        power = self.cfg["recal_w"]
        if self.paused:
            paused = (grid - min(0, charge) >= RECAL_RESUME_W
                      or grid - charge + power > RECAL_PAUSE_W - RECAL_ROOM_W)
        else:
            paused = grid - max(0, charge - power) > RECAL_PAUSE_W
        if paused != self.paused:
            log(f"recalibration: {'suspended' if paused else 'resumed'}, grid {grid:.0f} W")
            self.paused = paused
        self.limited = paused
        # Judged on the measured charge: the one worked out can be a little off.
        self.steady = not paused and abs(self.charge - self.cfg["recal_w"]) <= (
            RECAL_FAR_W if self.steady else RECAL_NEAR_W)
        if self.steady:
            value = 0
        elif paused:
            # To 0 from either side: a discharge is stopped as well.
            value = charge * (RECAL_GAIN if abs(charge) > IDLE_W else 1)
        else:
            value = RECAL_GAIN * (charge - self.cfg["recal_w"])
        self.recal_sent.append(value)
        return value

    def no_grid_charge(self, grid, value, now):
        """`value`, raised so a battery that is not discharging does not
        charge from the grid; see the class notes."""
        if now - self.battery_ts > BATTERY_MAX_AGE:
            return value
        charge = self.charge or 0
        # No more than the real export; a discharging battery may still be
        # told to stop (down to -its discharge), not to turn to grid charging.
        floor = min(0, grid + self.cfg["offset_w"], charge)
        over_pv = (charge > IDLE_W and grid > 0 and self.pv is not None
                   and now - self.pv_ts <= PV_MAX_AGE
                   and charge > self.pv + OVER_PV_W)
        if over_pv:
            floor = max(floor, min(grid, charge))
        if value >= floor:
            return value
        self.guard = True
        if now - self.guard_log >= GUARD_LOG_EVERY:
            self.guard_log = now
            pv = "?" if self.pv is None else f"{self.pv:.0f}"
            log(f"grid charge stopped: sent {floor:.0f} W instead of {value:.0f} W "
                f"(grid {grid:.0f} W, charge {charge:.0f} W, PV {pv} W)")
        return floor

    def solo_carica(self, now):
        """Whether today, sun up, is a "solo carica" day: see the class notes."""
        if self.night or not self.cfg["solo_free_soc"]:
            return False
        giorno = _time.strftime("%Y-%m-%d", _time.localtime(now))
        if self.solo and self.solo.get("giorno") == giorno:
            free = self.cfg["solo_free_soc"]
            if (self.solo["on"] and self.soc is not None and self.soc >= free
                    and now - self.battery_ts <= BATTERY_MAX_AGE):
                self.solo = dict(self.solo, on=False, libera=int(now))
                log(f"solo carica released: SoC {self.soc} % >= {free} %")
            return self.solo["on"]
        f = load_json(FORECAST_PATH)
        prev = f.get("resto_wh")
        if (f.get("giorno") != giorno or not isinstance(prev, (int, float))
                or now - f.get("meteo", 0) > FORECAST_MAX_AGE
                or self.soc is None or now - self.battery_ts > BATTERY_MAX_AGE):
            return False                  # not decided yet: tried again at the next poll
        manca = (100 - self.soc) / 100 * BATTERY_WH
        on = prev < manca
        self.solo = {"giorno": giorno, "on": on, "previsto_wh": round(prev),
                     "manca_wh": round(manca), "soc": self.soc}
        log(f"solo carica {'ON' if on else 'off'} today: forecast {prev / 1000:.2f} kWh, "
            f"battery lacks {manca / 1000:.2f} kWh (SoC {self.soc} %)")
        return on

    def night_reserve(self, now):
        """Whether the battery is kept as it is now, at night: see the class notes."""
        self.kept = False
        if not self.night:
            return False
        # The day this night ends in: tomorrow until midnight, then today.
        giorno = _time.strftime("%Y-%m-%d", _time.localtime(now + 12 * 3600))
        fresh = self.soc is not None and now - self.battery_ts <= BATTERY_MAX_AGE
        old = self.reserve if (self.reserve or {}).get("giorno") == giorno else None
        r = old
        if r is None:
            if not fresh:
                return False              # not decided yet: tried again at the next poll
            r = {"giorno": giorno, "soc": self.soc, "previsto_wh": None}
        if r["previsto_wh"] is None:
            f = load_json(FORECAST_PATH)
            prev = None
            if now - f.get("meteo", 0) <= FORECAST_MAX_AGE and isinstance(f.get("giorni"), dict):
                prev = f["giorni"].get(giorno)
            if old is None or prev is not None:
                # No forecast counts as little sun, until it comes.
                poor = prev is None or prev <= RESERVE_PV_WH
                r = {"giorno": giorno, "soc": r["soc"], "previsto_wh": prev,
                     "on": poor and r["soc"] < RESERVE_SOC,
                     "floor": RESERVE_FLOOR if poor and r["soc"] >= RESERVE_SOC else None}
                log(f"night reserve {'ON' if r['on'] else 'to %d %%' % r['floor'] if r['floor'] else 'off'}: "
                    f"SoC {r['soc']} % at sunset, forecast for {giorno} "
                    + ("missing" if prev is None else f"{prev / 1000:.2f} kWh"))
        if r.get("floor") and not r["on"] and fresh and self.soc <= r["floor"]:
            r = dict(r, on=True)          # until sunrise, whatever the SoC does
            log(f"night reserve: SoC {self.soc} %, no more discharge until sunrise")
        if r is not old:
            self.reserve = r
            self.save_reserve()
        self.kept = r["on"]
        return self.kept

    def save_reserve(self):
        try:
            tmp = RESERVE_PATH + ".tmp"
            with open(tmp, "w") as f:
                json.dump(self.reserve, f)
                f.flush()
                os.fsync(f.fileno())
            os.replace(tmp, RESERVE_PATH)
        except OSError as e:
            log(f"night reserve not saved: {e}")

    def morning_hold(self, now):
        """Whether it is a winter morning with the SoC under morning_soc."""
        local = _time.localtime(now)
        if local.tm_hour >= AFTERNOON_FROM:
            return False
        today = local.tm_yday
        if (self.pv_day != today and not self.night and self.pv is not None
                and self.pv >= PV_START_W and now - self.pv_ts <= PV_MAX_AGE):
            log(f"PV started: {self.pv:.0f} W")
            self.pv_day = today
        if self.pv_day != today:
            return False
        limit = self.cfg["morning_soc"]
        if self.morning_low:
            limit += HOLD_RELEASE - 0.01      # released AT the upper level
        low = bool(self.cfg["morning_soc"]) and self.soc is not None and self.soc < limit
        if low != self.morning_low:
            log(f"morning hold {'on' if low else 'off'}, SoC {self.soc} %")
            self.morning_low = low
        return low

    def night_cap(self, now):
        """W the winter night discharge is capped at, None for no cap."""
        low = self.cfg["night_max_w"]
        if not low:
            return None
        if self.soc is None:
            return low
        t = _time.localtime(now)
        day = t.tm_mday + (t.tm_hour >= NIGHT_UNTIL)
        # mktime takes a day past the end of the month, and the DST change.
        end = _time.mktime((t.tm_year, t.tm_mon, day, NIGHT_UNTIL, 0, 0, 0, 0, -1))
        keep = NIGHT_KEEP_WH
        if (self.reserve or {}).get("giorno") == _time.strftime("%Y-%m-%d", _time.localtime(now + 12 * 3600)):
            keep = max(keep, (self.reserve.get("floor") or 0) / 100 * BATTERY_WH)
        spare = self.soc / 100 * BATTERY_WH - keep
        return max(low, round(spare / ((end - now) / 3600)))

    def winter_cap(self, now):
        """(W, why) the winter discharge is capped at now, or (None, None)."""
        if self.night:
            cap = self.night_cap(now)
            return (cap, "notte") if cap else (None, None)
        limit = self.cfg["afternoon_soc"]
        if self.afternoon_low:
            limit += HOLD_RELEASE - 0.01      # released AT the upper level
        low = self.soc is not None and self.soc < limit
        if low != self.afternoon_low:
            log(f"afternoon cap {'on' if low else 'off'}, SoC {self.soc} %")
            self.afternoon_low = low
        if (low and self.cfg["afternoon_soc"]
                and _time.localtime(now).tm_hour >= AFTERNOON_FROM
                and now - self.pv_ts <= PV_MAX_AGE and self.pv is not None):
            # Less sun than the smallest discharge allowed: no discharge at all.
            pv = self.pv if self.pv >= self.cfg["min_discharge_w"] else 0
            return pv, "pomeriggio"
        return None, None

    def cap_reading(self, grid, value, cap, why):
        """`value`, cut so the battery discharges at most `cap` W."""
        charge = self.charge or 0
        if self.rest is None:
            self.rest = grid - charge
        if (why == "pomeriggio" and cap == 0 and abs(charge) <= IDLE_W
                and self.pv is not None and self.pv < self.rest):
            # Little sun, and less than the house uses: a still battery is
            # sent a plain 0, so it stays still. The estimate below would
            # wander by a few W between two battery measurements. One still
            # moving is first sent the value that stops it: to the battery a
            # 0 means "carry on as you are".
            self.capped, self.cap_why, self.cap_w = True, why, 0
            return 0.0
        limit = min(grid - self.rest + cap, charge + cap)
        if limit < value:
            self.capped, self.cap_why, self.cap_w = True, why, round(cap)
            return limit
        return value

    def hold_reading(self, grid):
        charge = self.charge or 0
        now_charge = charge if self.rest is None else grid - self.rest
        if charge < -IDLE_W:              # still discharging: make it stop
            return max(charge, min(0, now_charge))
        if charge > IDLE_W:               # on PV surplus: follow it, never below 0
            return min(grid, now_charge, charge)
        if charge > 0 and grid > 0:
            # A few W of grid charge: send them, so it comes to 0. A 0 means
            # "carry on" to the battery: it stayed in Charge at ~10 W AC with
            # ~22 W off the pack instead of its ~10 W Standby (2026-12-23).
            # Only while importing: with PV surplus it must see the export, or
            # it never starts to charge (2026-12-24).
            self.standby = True
            return min(grid, charge)
        return min(0, grid, charge)       # PV surplus, or the last few W of discharge

    def publish(self, now, clients):
        if now >= self.next_point and self.real is not None:
            self.next_point = now + HISTORY_STEP
            self.history.append([int(now), round(self.real), round(self.sent),
                                 None if self.charge is None else round(self.charge)])
        if now < self.next_state:
            return
        self.next_state = now + STATE_INTERVAL
        state = {"ts": int(now), "mode": self.cfg["mode"], "note": self.note,
                 "charging": self.charging, "holding": self.holding,
                 "small": self.small_on, "night": self.night, "guard": self.guard, "standby": self.standby,
                 "night_cap_w": self.night_cap(now) if self.night else None,
                 "capped": self.capped, "cap_why": self.cap_why, "cap_w": self.cap_w,
                 "solo": self.solo, "reserve": self.reserve, "full_ts": int(self.full_ts), "calib": self.calib,
                 "forced": self.forced, "paused": self.paused,
                 "since": self.since,
                 "limited": self.limited, "soc": self.soc, "charge": self.charge,
                 "battery_ts": int(self.battery_ts), "real": self.real,
                 "sent": self.sent, "sent_ts": self.sent_ts,
                 "clients": clients, "history": list(self.history)}
        try:
            tmp = STATE_PATH + ".tmp"
            with open(tmp, "w") as f:
                json.dump(state, f)
            os.replace(tmp, STATE_PATH)
        except OSError as e:
            log(f"state not written: {e}")


class FixedMeter:
    def __init__(self, power):
        self.power = power

    def read(self):
        return self.power


def decimal(power):
    """Batteries are known to misread whole numbers: always send decimals."""
    power = round(power, 1)
    return power + 0.001 if power == int(power) else power


def parse_request(data):
    """The RPC call in a datagram, or None if it is not one we serve."""
    try:
        request = json.loads(data)
    except ValueError:                    # also covers non-UTF-8 bytes
        return None
    if (isinstance(request, dict)
            and request.get("method") in ("EM.GetStatus", "EM1.GetStatus")):
        return request
    return None


def build_reply(request, device_id, power):
    if request["method"] == "EM.GetStatus":
        # Single-phase house: everything on phase A.
        result = {"a_act_power": decimal(power), "b_act_power": decimal(0),
                  "c_act_power": decimal(0), "total_act_power": decimal(power)}
    else:
        result = {"act_power": decimal(power)}
    return {"id": request.get("id", 0), "src": device_id,
            "dst": request.get("src", "unknown"), "result": result}


def serve(meter, ports, device_id, bind, control=None):
    socks = []
    for port in ports:
        s = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
        s.setblocking(False)
        try:
            s.bind((bind, port))
        except OSError as e:
            log(f"cannot listen on UDP {port}: {e}")
            s.close()
            continue
        socks.append(s)
        log(f"listening on UDP {port} as {device_id}")
    if not socks:
        sys.exit("no UDP port available")

    clients = {}          # ip -> time of its last poll
    quiet = set()
    meter_ok = True
    last_read = monotonic()
    answered = failed = 0
    last_power = None
    next_stats = monotonic() + STATS_INTERVAL

    if control:
        control.resume(time())

    while True:
        ready = select.select(socks, [], [], 2)[0]
        if control:
            control.refresh(time())
        for s in ready:
            # Keep only the newest poll of each client: answering a backlog
            # would hand the battery the same correction several times.
            pending = {}
            while True:
                try:
                    data, addr = s.recvfrom(4096)
                except BlockingIOError:
                    break
                except OSError:           # e.g. ICMP refusal of an old answer
                    continue
                request = parse_request(data)
                if request:
                    pending[addr[0]] = (addr, request)
            if not pending:
                continue

            for ip, (_, request) in pending.items():
                if ip not in clients or ip in quiet:
                    log(f"client {ip} polling {request['method']} "
                        f"on UDP {s.getsockname()[1]}")
                    quiet.discard(ip)
                clients[ip] = monotonic()

            try:
                power = meter.read()
            except OSError as e:
                failed += len(pending)
                if meter_ok and monotonic() - last_read > METER_LOG_AFTER:
                    log(f"{e} -- not answering until it is back")
                    meter_ok = False
                continue
            last_read = monotonic()
            if not meter_ok:
                log("meter back")
                meter_ok = True
            if control:
                power = control.reading(power, time())
            last_power = power

            for addr, request in pending.values():
                reply = build_reply(request, device_id, power)
                try:
                    s.sendto(json.dumps(reply, separators=(",", ":")).encode(),
                             addr)
                    answered += 1
                except OSError as e:
                    failed += 1
                    log(f"cannot answer {addr[0]}: {e}")

        mono = monotonic()
        if control:
            control.publish(time(), {ip: round(mono - seen)
                                     for ip, seen in clients.items()})
        for ip, seen in clients.items():
            if ip not in quiet and mono - seen > CLIENT_QUIET:
                log(f"client {ip} stopped polling")
                quiet.add(ip)
        if mono >= next_stats:
            next_stats = mono + STATS_INTERVAL
            if answered or failed:
                log(f"last {STATS_INTERVAL // 60} min: {answered} answered, "
                    f"{failed} not, last value sent {last_power} W")
            answered = failed = 0


def query(host, ports, method):
    """Ask an emulator what the battery would ask it. True if any answered."""
    found = False
    for port in ports:
        with socket.socket(socket.AF_INET, socket.SOCK_DGRAM) as s:
            s.settimeout(2)
            try:
                s.connect((host, port))
                start = monotonic()
                s.send(json.dumps({"id": 1, "src": "test", "method": method,
                                   "params": {"id": 0}}).encode())
                data = s.recv(4096).decode()
            except OSError as e:
                print(f"UDP {port}: no answer ({e})")
                continue
            found = True
            print(f"UDP {port}: {(monotonic() - start) * 1000:.0f} ms  {data}")
    return found


def main():
    p = argparse.ArgumentParser(
        description="Emulated Shelly energy meter for the Marstek Venus E")
    p.add_argument("--type", choices=DEVICES, default="pro3em",
                   help="meter to pose as (default: %(default)s)")
    p.add_argument("--meter", metavar="IP",
                   help="address of the real Shelly (default: found by MAC)")
    p.add_argument("--fixed", type=float, metavar="W",
                   help="always answer this value; reachable from this machine "
                        "only, because a battery fed a constant never sees its "
                        "own effect and ramps to full power")
    p.add_argument("--query", metavar="HOST",
                   help="poll an emulator once, as the battery does, and exit")
    args = p.parse_args()

    ports, device_id = DEVICES[args.type]
    if args.query:
        method = "EM.GetStatus" if args.type == "pro3em" else "EM1.GetStatus"
        sys.exit(0 if query(args.query, ports, method) else 1)

    if args.fixed is not None:
        meter, bind, control = FixedMeter(args.fixed), "127.0.0.1", None
    else:
        meter, bind, control = Meter(args.meter), "", Control()
    try:
        serve(meter, ports, device_id, bind, control)
    except KeyboardInterrupt:
        pass


if __name__ == "__main__":
    main()
