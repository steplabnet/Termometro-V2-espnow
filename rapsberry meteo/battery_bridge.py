#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""Marstek Venus E 3.0 -> MQTT bridge, over Modbus TCP.

The battery has no user-configurable MQTT client (its own client talks to the
Marstek cloud), so this polls it locally and republishes the reading on the
house broker as a single JSON object:

    Venus E -- Modbus TCP :502 (LAN cablata) --> battery_bridge.py
                                                        |
                                                        | MQTT casa/batteria/data
                                                        v
                                                mqtt_receiver.py -> batteria

Field names are the canonical ones mqtt_receiver.py expects, so nothing
downstream needs changing.

Modbus TCP on the Venus E v3 is served on the WIRED LAN port only -- port 502
does not answer over the battery's wifi at all -- and needs firmware V144 or
newer. The Marstek local API ("Open API", JSON over UDP :30000) this bridge
used before is gone from here: it never exposed the pack side at all -- no
voltage, no current, no cell temperatures and no DC power, so battery_power
had to be stood in for by the inverter's AC figure. Modbus gives all of it
directly.

The register map comes from ViperRNMC/marstek_venus_modbus
(registers/e_v3.yaml), whose author flags the v3 map as only partially
validated on real hardware. Hence check_once() below: `--check` prints one
decoded reading so the signs and magnitudes can be eyeballed before the
service is left running.

Sign of battery_power is published exactly as the battery reports it. The
house-wide convention (+ = charging) is applied in ONE place only,
BATTERY_POWER_SIGN in mqtt_receiver.py; do not flip it here as well.
"""

import argparse
import inspect
import json
import os
import re
import sys
import threading
import time
import urllib.parse
import urllib.request
from datetime import datetime, timezone

import logging

import paho.mqtt.client as mqtt

try:
    from pymodbus.client import ModbusTcpClient
except ImportError:
    ModbusTcpClient = None

# -------- Battery --------
# Give the Venus a DHCP reservation on its WIRED port and put its address here.
# It has to be the cabled interface, which is a SECOND address with its own MAC:
# the wifi one (192.168.1.217 here) answers on the LAN but refuses port 502.
BATTERY_HOST = "192.168.1.153"  # Venus E, wired port (MAC dc:04:5a:7d:ef:ec)
BATTERY_PORT = 502
BATTERY_UNIT = 1                # Modbus unit/slave id; 2, 3... for further units
POLL_INTERVAL = 5               # seconds between reads
CONNECT_TIMEOUT = 5

# -------- MQTT --------
MQTT_HOST = "stazionemeteo.local"
MQTT_PORT = 1883
MQTT_USER = "stzionemeteo"
MQTT_PASSWORD = "78f25d_78"
MQTT_TOPIC = "casa/batteria/data"

# Holding-register blocks to read, (start, count). Grouped so one poll is a
# handful of reads instead of one per field; the gaps inside a block are read
# and discarded, which is cheaper than a separate round trip.
#
# The grouping is NOT free to widen: a block that runs over a register the
# battery does not implement is refused, and the Venus answers a refusal by
# dropping the TCP session AND refusing new connections for several seconds,
# so one bad block costs the whole poll and the two after it. 35000..35002 and
# 35010..35011 exist, 35003 does not — hence the split. Verified 2026-09-04:
# all eight blocks below read clean in one session. 33004..33011 and 34003
# were probed one by one on 2026-09-21 before the two blocks were widened to
# cover them: all implemented, values matching the app and the integrals.
BLOCKS = [
    (30001, 6),    # battery_power .. ac_power
    (30100, 2),    # battery voltage, current
    (32200, 1),    # AC voltage
    (32204, 1),    # AC frequency
    (33000, 12),   # charge / discharge energy: lifetime, today, this month
    (34002, 2),    # soc, cycle count
    (35000, 3),    # internal + MOS1 + MOS2 temperatures
    (35010, 2),    # max / min cell temperature
    (35100, 1),    # inverter state
    (37007, 2),    # max / min cell voltage
    (43000, 1),    # user work mode
    (42000, 1),    # RS485 control mode (forced charge)
    (42010, 1),    # force mode (forced charge)
    (42020, 1),    # forced charge power (forced charge)
]

# Register 37004 is "ac_current" in the community map and is NOT read: on this
# firmware it returns the AC POWER, byte for byte the same word as 30006
# (checked over three samples on 2026-09-04: -796/-796, -797/-797, -797/-796).
# The dashboards derive the AC current from |ac_power| / ac_voltage instead and
# label it as derived, rather than publishing a mislabelled register.

# name -> (register, data_type, scale). Names match BATTERY_ALIASES in
# mqtt_receiver.py, so the receiver stores them without any mapping.
FIELDS = {
    "battery_power":   (30001, "int16", 1),
    "ac_power":        (30006, "int16", 1),
    "battery_voltage": (30100, "uint16", 0.01),
    "battery_current": (30101, "int16", 0.1),
    "charge_total":    (33000, "uint32", 0.01),
    "discharge_total": (33002, "int32", 0.01),
    # The battery's own daily and monthly totals, reset by it at midnight and
    # on the 1st. 2026-09-21 14:30: 3.46 / 1.65 kWh today, against 3.37 / 1.7
    # integrated from the ten-minute power samples on the server.
    "charge_today":    (33004, "uint32", 0.01),
    "discharge_today": (33006, "int32", 0.01),
    "charge_month":    (33008, "uint32", 0.01),
    "discharge_month": (33010, "int32", 0.01),
    # Full cycles counted by the BMS: 11 at 51.9 kWh discharged, which is the
    # ~10 that discharged / 5.12 kWh gives -- a real counter, not a guess.
    "cycle_count":     (34003, "uint16", 1),
    "soc":             (34002, "uint16", 0.1),
    "temperature":     (35000, "int16", 0.1),
    # Cell temperatures are the ones worth alarming on: `temperature` above is
    # the electronics/MOS area, which normally runs well hotter than the pack.
    "cell_temp_max":   (35010, "int16", 0.1),
    "cell_temp_min":   (35011, "int16", 0.1),
    # The two MOS sensors sit in the block 35000 was already reading, so they
    # cost nothing: worth having, because a MOS running away from the internal
    # reading is a cooling problem the cell temperatures would not show.
    "temp_mos1":       (35001, "int16", 0.1),
    "temp_mos2":       (35002, "int16", 0.1),
    # Cell extremes. Their spread is the balance indicator: a healthy pack sits
    # within a few mV, and 37007/37008 are what say so without reading all 16.
    "cell_voltage_max": (37007, "int16", 0.001),
    "cell_voltage_min": (37008, "int16", 0.001),
    "ac_voltage":      (32200, "uint16", 0.1),
    "ac_frequency":    (32204, "uint16", 0.1),
    # Read back by ForceCharge; mqtt_receiver.py ignores unknown keys.
    "rs485_control":   (42000, "uint16", 1),
    "force_mode":      (42010, "uint16", 1),
    "force_charge_w":  (42020, "uint16", 1),
}

# Enum registers, decoded to the text the dashboard shows as-is.
INVERTER_STATES = {
    0: "Sleep", 1: "Standby", 2: "Charge", 3: "Discharge",
    4: "Backup", 5: "OTA", 6: "Bypass",
}
WORK_MODES = {0: "Manual", 1: "Anti-feed", 2: "Trade"}


# pymodbus logs a full ERROR line for every refused connection, which would put
# one line per POLL_INTERVAL in the journal while the battery is down and undo
# the log-once-per-transition handling below. The reason is kept: it still
# reaches the log through last_error.
logging.getLogger("pymodbus").setLevel(logging.CRITICAL)


def now():
    return datetime.utcnow().strftime("%Y-%m-%dT%H:%M:%SZ")


def log(msg):
    print(f"[{now()}] {msg}", flush=True)


# Reason the last read failed, reported once when the battery goes offline
# rather than on every poll -- an unreachable battery would otherwise write a
# line per block per POLL_INTERVAL into the journal.
last_error = None


def unit_keyword(client):
    """Which keyword this pymodbus wants for the unit id.

    It was renamed across 3.x (slave -> device_id), and the older versions
    take **kwargs, so passing the wrong spelling is NOT a TypeError there: it
    is swallowed and the request goes out to unit 0. Hence reading the real
    signature instead of trying one and catching the failure. The Pi has
    3.0.0 (slave=), a current pip install has device_id=.
    """
    try:
        params = inspect.signature(client.read_holding_registers).parameters
    except (TypeError, ValueError):
        return "slave"
    for kw in ("device_id", "slave", "unit"):
        if kw in params:
            return kw
    return "slave"


def read_block(client, start, count, kw):
    """One block of holding registers as {address: raw_word}, or None."""
    global last_error

    try:
        rr = client.read_holding_registers(start, count=count,
                                           **{kw: BATTERY_UNIT})
    except Exception as e:
        last_error = f"{e} (register {start})"
        return None
    if rr is None or rr.isError():
        last_error = f"error response for register {start}"
        return None
    if len(rr.registers) != count:
        # A late reply to an earlier request: the session is out of step.
        last_error = (f"register {start}: {len(rr.registers)} words "
                      f"for {count} asked (stale reply)")
        return None
    return {start + i: v for i, v in enumerate(rr.registers)}


def out_of_step(words):
    """Why a reading looks shifted by one request, or None if it is sane.

    pymodbus 3.8 goes on after a timeout ("continue with next request"), and
    the reply that arrives late is then taken as the answer to the NEXT read,
    so every block lands on the wrong registers. Same-sized blocks pass the
    length check, so a few registers spread over the map are checked for
    values that can only be right: on 2026-12-08 a shifted read gave SoC 0 %
    and started a forced charge from the grid.
    """
    freq = words.get(32204)
    if freq is not None and not 450 <= freq <= 550:
        return f"ac_frequency raw {freq}"
    soc = words.get(34002)
    if soc is not None and soc > 1000:
        return f"soc raw {soc}"
    state = words.get(35100)
    if state is not None and state not in INVERTER_STATES:
        return f"inverter state {state}"
    mode = words.get(43000)
    if mode is not None and mode not in WORK_MODES:
        return f"work mode {mode}"
    return None


def decode(words, register, data_type, scale):
    """One field out of the raw word map, scaled. None when it was not read."""
    lo = words.get(register)
    if lo is None:
        return None

    if data_type in ("uint32", "int32"):
        hi = words.get(register + 1)
        if hi is None:
            return None
        # Big-endian word order: the first register holds the high half.
        raw = (lo << 16) | hi
        if data_type == "int32" and raw >= 0x80000000:
            raw -= 0x100000000
    else:
        raw = lo
        if data_type == "int16" and raw >= 0x8000:
            raw -= 0x10000

    value = raw * scale
    # 0.1-scaled ints come out as 24.700000000000003; keep the payload tidy.
    return round(value, 3)


def read_battery(client):
    """(payload or None, session still good).

    A partial read is still published: a flaky block should cost that field,
    not the whole message. But the remaining blocks are abandoned as soon as
    one fails, because on this battery a failure means the session is gone --
    every later read in the same poll would fail too, and each attempt extends
    the lockout. The caller reconnects on `clean` being False.
    """
    global last_error
    kw = unit_keyword(client)
    words = {}
    ok = 0
    clean = True
    for start, count in BLOCKS:
        block = read_block(client, start, count, kw)
        if block is None:
            clean = False
            break
        words.update(block)
        ok += 1
    if ok == 0:
        return None, False
    bad = out_of_step(words)
    if bad:
        last_error = f"reading out of step ({bad}), discarded"
        log(last_error)
        return None, False

    payload = {}
    for name, (register, data_type, scale) in FIELDS.items():
        value = decode(words, register, data_type, scale)
        if value is not None:
            payload[name] = value

    state = words.get(35100)
    if state is not None:
        payload["state"] = INVERTER_STATES.get(state, f"Sconosciuto ({state})")
    mode = words.get(43000)
    if mode is not None:
        payload["mode"] = WORK_MODES.get(mode, f"Sconosciuto ({mode})")

    return (payload or None), clean


def connect_mqtt():
    client = mqtt.Client(mqtt.CallbackAPIVersion.VERSION2)
    client.username_pw_set(MQTT_USER, MQTT_PASSWORD)
    client.connect(MQTT_HOST, MQTT_PORT, keepalive=60)
    client.loop_start()
    return client


def open_modbus():
    if ModbusTcpClient is None:
        log("pymodbus is not installed: sudo apt install python3-pymodbus "
            "(or pip3 install --break-system-packages pymodbus)")
        return None
    return ModbusTcpClient(BATTERY_HOST, port=BATTERY_PORT,
                           timeout=CONNECT_TIMEOUT)


def check_once():
    """Print one decoded reading and exit -- used to verify the register map
    against the real device before leaving the service running."""
    client = open_modbus()
    if client is None:
        return 1
    if not client.connect():
        log(f"cannot reach {BATTERY_HOST}:{BATTERY_PORT} -- is the battery on "
            "the WIRED LAN port? firmware >= V144?")
        return 1
    payload, _ = read_battery(client)
    client.close()
    if payload is None:
        log("connected, but no register block could be read (wrong unit id?)"
            + (f": {last_error}" if last_error else ""))
        return 1

    print(json.dumps(payload, indent=2))
    log("check the signs and magnitudes above before enabling the service")
    return 0


def make_poller():
    """A zero-argument function returning the next reading, or None.

    The client keeps its socket across polls and drops it only when a read
    fails, so a battery that rebooted is picked up again on the next one.
    """
    modbus = open_modbus()
    if modbus is None:
        return None

    def poll():
        if not modbus.connect():
            return None
        payload, clean = read_battery(modbus)
        if not clean:
            # Drop the socket so the next loop reconnects from scratch rather
            # than reusing one the battery has already dropped its end of.
            modbus.close()
        return payload

    poll.modbus = modbus
    return poll


# -------- Forced charge --------
FORCE_SOC = 11.0            # % at or below which a charge starts (20 until 2026-12-08)
FORCE_REARM_SOC = 12.0      # must be seen above this before the next charge
FORCE_WATTS = 500
FORCE_SECONDS = 3600
FORCE_STATE_PATH = "/dev/shm/battery_force.json"
# On disk, not tmpfs: the total has to survive a reboot. Read by meteo.py.
FORCE_COUNT_PATH = "/var/www/html/battery_topups.json"
# Register 42000 as read back from the battery, for meteo.py.
CONTROL_PATH = "/dev/shm/battery_control.json"
# Charge to 100 %, asked for on Telegram (see check_full_charge in alarm_watcher.py).
FULL_LAST_PATH = "/var/www/html/battery_last_full.json"   # written here
FULL_REQUEST_PATH = "/var/www/html/battery_full_request.json"  # written there
FULL_START = "20:00"        # local time a requested charge may start
FULL_MAX_SECONDS = 12 * 3600  # gives up if 100 % is never reported
FULL_SAVE_INTERVAL = 600    # s between updates of FULL_LAST_PATH while at 100 %
FORCE_START_W = 500         # a charge only starts with house load below this
FORCE_BUSY_W = 2000         # above this it needs a run of quiet readings first
FORCE_QUIET_READINGS = 10   # consecutive readings below FORCE_START_W
ENERGY_LATEST_PATH = "/dev/shm/energy_latest.json"
ENERGY_MAX_AGE = 60         # s; an older Shelly snapshot counts as no reading
FORCE_WRITE_INTERVAL = 30   # s between write passes
FORCE_MAX_WRITES_DAY = 12   # passes that start or re-apply a charge, per day

REG_RS485 = 42000
REG_FORCE = 42010
REG_CHARGE_W = 42020
RS485_ON = 21930
RS485_OFF = 21947


def read_energy(now_ts):
    """(pv W, grid W, reading stamp) from the Shelly snapshot, or None if stale."""
    try:
        with open(ENERGY_LATEST_PATH) as f:
            e = json.load(f)
        stamp = e["timestamp"]
        age = now_ts - datetime.strptime(stamp, "%Y-%m-%dT%H:%M:%SZ").replace(
            tzinfo=timezone.utc).timestamp()
        pv, grid = e["pv_power"], e["grid_power"]
    except (OSError, ValueError, KeyError, TypeError):
        return None
    if age > ENERGY_MAX_AGE or pv is None or grid is None:
        return None
    return pv, grid, stamp


def notify_telegram(text):
    """Send a message to the house chat, in the background: Telegram being slow
    or down must not hold up the battery poll."""
    def send():
        try:
            # Read, not imported: importing zbot sends its own test message.
            with open(os.path.join(os.path.dirname(os.path.abspath(__file__)),
                                   "zbot.py"), encoding="utf-8") as f:
                source = f.read()
            token = re.search(r'^BOT_TOKEN\s*=\s*"([^"]+)"', source, re.M).group(1)
            chat = re.search(r"^CHAT_ID\s*=\s*(-?\d+)", source, re.M).group(1)
            data = urllib.parse.urlencode({"chat_id": chat, "text": text}).encode()
            url = f"https://api.telegram.org/bot{token}/sendMessage"
            urllib.request.urlopen(url, data=data, timeout=15).read()
            log("force charge: telegram sent")
        except Exception as e:
            # str(e) can carry the URL, and so the token.
            log(f"force charge: telegram failed: {type(e).__name__}")
    threading.Thread(target=send, daemon=True).start()


def count_topup(now_ts):
    """Add one to the top-up counters. A failure here must not affect the charge."""
    day = time.strftime("%Y-%m-%d", time.localtime(now_ts))
    try:
        try:
            with open(FORCE_COUNT_PATH) as f:
                c = json.load(f)
            total, today = int(c["total"]), int(c["today"]) if c["day"] == day else 0
        except FileNotFoundError:
            total, today = 0, 0
        tmp = FORCE_COUNT_PATH + ".tmp"
        with open(tmp, "w") as f:
            json.dump({"day": day, "today": today + 1, "total": total + 1,
                       "last": int(now_ts)}, f)
        os.replace(tmp, FORCE_COUNT_PATH)
    except (OSError, ValueError, KeyError, TypeError) as e:
        log(f"force charge: counter not updated: {e}")


class ForceCharge:
    """Charges at FORCE_WATTS for FORCE_SECONDS when SoC reaches FORCE_SOC.

    Registers are read back on every poll and written only on a mismatch, so
    a charge lost to a battery restart is re-applied (the RS485 enable does not
    survive one, tested 2026-11-08). A charge found running with no record of
    it, as after a Pi reboot, is stopped rather than left to fill the pack.

    A charge adds its power to the house load, so it only starts below
    FORCE_START_W; after a load above FORCE_BUSY_W it needs
    FORCE_QUIET_READINGS consecutive meter readings below FORCE_START_W. With
    no fresh meter reading it does not start.
    """

    def __init__(self):
        self.until = 0
        self.armed = True
        self.owned = False
        self.checked = False
        self.last_write = 0
        self.writes_day = None
        self.writes = 0
        self.waiting = False
        self.quiet = 0
        self.last_stamp = None
        self.announce = None
        self.full = False
        self.full_saved = 0
        try:
            with open(FORCE_STATE_PATH) as f:
                state = json.load(f)
            self.until = float(state["until"])
            self.full = bool(state.get("full"))
            self.owned = True
            self.armed = False
        except (OSError, ValueError, KeyError, TypeError):
            pass

    def save(self):
        tmp = FORCE_STATE_PATH + ".tmp"
        with open(tmp, "w") as f:
            json.dump({"until": self.until, "full": self.full}, f)
        os.replace(tmp, FORCE_STATE_PATH)

    def finish(self, why):
        log(f"force charge: stop ({why})")
        self.until = 0
        self.full = False
        self.save()

    def write(self, modbus, register, value):
        rr = modbus.write_register(register, value,
                                   **{unit_keyword(modbus): BATTERY_UNIT})
        if rr is None or rr.isError():
            log(f"force charge: write {register}={value} refused: {rr}")
            return False
        # A write is echoed back; another echo means the session is out of
        # step (see out_of_step): drop it so the next poll starts clean.
        echo = (getattr(rr, "address", None), list(getattr(rr, "registers", []) or [])[:1])
        if echo != (register, [value]):
            log(f"force charge: write {register}={value} got echo {echo}, reconnecting")
            modbus.close()
            return False
        log(f"force charge: wrote {register}={value}")
        return True

    def load_allows_start(self, payload, now_ts):
        energy = read_energy(now_ts)
        ac = payload.get("ac_power")
        if energy is None or ac is None:
            self.quiet = 0
            return False
        pv, grid, stamp = energy
        # pv + grid alone leaves out what the battery is feeding the house.
        house = pv + grid + ac
        if not self.waiting:
            if house < FORCE_START_W:
                return True
            if house <= FORCE_BUSY_W:
                return False
            self.waiting = True
            self.quiet = 0
            self.last_stamp = stamp
            log(f"force charge: waiting, house load {house:.0f} W")
            return False
        if stamp == self.last_stamp:
            return False     # the bridge polls faster than the meter
        self.last_stamp = stamp
        self.quiet = self.quiet + 1 if house < FORCE_START_W else 0
        if self.quiet < FORCE_QUIET_READINGS:
            return False
        self.waiting = False
        log(f"force charge: house load down to {house:.0f} W")
        return True

    def publish_control(self, rs485, now_ts):
        try:
            tmp = CONTROL_PATH + ".tmp"
            with open(tmp, "w") as f:
                json.dump({"rs485": rs485, "ts": int(now_ts)}, f)
            os.replace(tmp, CONTROL_PATH)
        except OSError:
            pass    # only the dashboard label depends on it

    def note_full(self, now_ts):
        """Remember when the pack was last at 100 %, across reboots."""
        if now_ts - self.full_saved < FULL_SAVE_INTERVAL:
            return
        self.full_saved = now_ts
        try:
            tmp = FULL_LAST_PATH + ".tmp"
            with open(tmp, "w") as f:
                json.dump({"ts": int(now_ts)}, f)
            os.replace(tmp, FULL_LAST_PATH)
        except OSError as e:
            log(f"force charge: last-full not saved: {e}")

    def clear_full_request(self):
        try:
            os.remove(FULL_REQUEST_PATH)
        except OSError:
            pass

    def full_request_due(self, soc, now_ts):
        """True once tonight's requested charge may start. A request only lasts
        for the day it was made: tomorrow's 18:00 question replaces it."""
        try:
            with open(FULL_REQUEST_PATH) as f:
                day = json.load(f)["date"]
        except (OSError, ValueError, KeyError, TypeError):
            return False
        local = time.localtime(now_ts)
        if day != time.strftime("%Y-%m-%d", local) or soc >= 100:
            self.clear_full_request()
            return False
        return time.strftime("%H:%M", local) >= FULL_START

    def step(self, payload, modbus):
        rs485 = payload.get("rs485_control")
        force = payload.get("force_mode")
        watts = payload.get("force_charge_w")
        soc = payload.get("soc")
        if rs485 is None or force is None or watts is None or soc is None:
            return

        now_ts = time.time()
        self.publish_control(rs485, now_ts)
        if not self.checked:
            self.checked = True
            if rs485 == RS485_ON:
                self.owned = True

        if soc >= 100:
            self.note_full(now_ts)
        if self.until and self.full and soc >= 100:
            self.finish("reached 100 %")
        if self.until and now_ts >= self.until:
            self.finish("time elapsed")
        if not self.until:
            full_due = self.full_request_due(soc, now_ts)
            if soc > FORCE_REARM_SOC:
                self.armed = True
                if not full_due:
                    self.waiting = False
            if ((full_due or (self.armed and soc <= FORCE_SOC))
                    and self.load_allows_start(payload, now_ts)):
                self.armed = False
                self.owned = True
                self.full = full_due
                self.until = now_ts + (FULL_MAX_SECONDS if full_due else FORCE_SECONDS)
                self.save()
                length = ("fino al 100%" if full_due
                          else f"per {FORCE_SECONDS // 60} minuti")
                if full_due:
                    self.clear_full_request()
                log(f"force charge: start, SoC {soc:.1f} %, {FORCE_WATTS} W {length}")
                self.announce = (f"\U0001F50B Ricarica batteria avviata: "
                                 f"SoC {soc:.1f}%, {FORCE_WATTS} W {length}")

        if not self.owned:
            return      # never touch a setting this code did not make
        if self.until:
            want = ((REG_CHARGE_W, watts, FORCE_WATTS),
                    (REG_RS485, rs485, RS485_ON), (REG_FORCE, force, 1))
        else:
            want = ((REG_FORCE, force, 0), (REG_CHARGE_W, watts, 0),
                    (REG_RS485, rs485, RS485_OFF))
        todo = [(r, v) for r, have, v in want if have != v]
        if not todo:
            if not self.until:
                self.owned = False
            self.send_announce()
            return
        if now_ts - self.last_write < FORCE_WRITE_INTERVAL:
            return

        if self.until:
            day = time.strftime("%Y-%m-%d", time.localtime(now_ts))
            if day != self.writes_day:
                self.writes_day, self.writes = day, 0
            if self.writes >= FORCE_MAX_WRITES_DAY:
                self.finish(f"{FORCE_MAX_WRITES_DAY} write passes today")
                return
            self.writes += 1

        self.last_write = now_ts
        for register, value in todo:
            if not self.write(modbus, register, value):
                return
        self.send_announce()

    def send_announce(self):
        """Tell Telegram once, only after the battery accepted the charge."""
        if self.announce and self.until:
            notify_telegram(self.announce)
            count_topup(time.time())
        self.announce = None


def main():
    ap = argparse.ArgumentParser(description=__doc__)
    ap.add_argument("--check", action="store_true",
                    help="print one reading and exit, without publishing")
    args = ap.parse_args()

    if args.check:
        return check_once()

    poll = make_poller()
    if poll is None:
        return 1

    where = f"{BATTERY_HOST}:{BATTERY_PORT} (modbus unit {BATTERY_UNIT})"
    mqtt_client = connect_mqtt()
    log(f"publishing {where} to {MQTT_HOST}:{MQTT_PORT} {MQTT_TOPIC} "
        f"every {POLL_INTERVAL}s")

    # Only transitions are logged: a battery that has been unreachable for an
    # hour must not fill the journal with one line every POLL_INTERVAL.
    online = None
    charge = ForceCharge()

    while True:
        payload = None
        try:
            payload = poll()
        except Exception as e:
            log(f"poll error: {e}")

        if payload is None:
            if online is not False:
                log(f"battery unreachable at {where}"
                    + (f": {last_error}" if last_error else ""))
                online = False
        else:
            if online is not True:
                log(f"battery online (soc={payload.get('soc')}, "
                    f"power={payload.get('battery_power')})")
                online = True
            mqtt_client.publish(MQTT_TOPIC, json.dumps(payload))
            # A control fault must never cost the telemetry.
            try:
                charge.step(payload, poll.modbus)
            except Exception as e:
                log(f"force charge error: {e}")

        time.sleep(POLL_INTERVAL)


if __name__ == "__main__":
    try:
        sys.exit(main() or 0)
    except KeyboardInterrupt:
        pass
