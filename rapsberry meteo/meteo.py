#!/usr/bin/env python3
# -*- coding: utf-8 -*-

import os
import json
import sqlite3
import calendar
import datetime
from time import sleep, time

import numpy as np
import board
import busio
from RPi import GPIO

# -------- ADS1115 (temporaneamente disattivato) --------
# import adafruit_ads1x15.ads1115 as ADS
# from adafruit_ads1x15.analog_in import AnalogIn

# -------- Ricevitore radio --------
# "rtl433": chiavetta Nooelec RTL-SDR v5, letta tramite rtl433-collector.service
#           (/run/rtl433/devices.json, lo stesso file di radioscan.php).
# "tinkerforge": vecchio Outdoor Weather Bricklet (ultima versione solo
#           Tinkerforge: commit f4de18e; copia sul Pi in
#           /home/admin/Desktop/meteo/backup-tinkerforge-20261208).
# Dettagli: RADIO_RTL433.md.
RADIO_SOURCE = "rtl433"
RTL433_STATE = "/run/rtl433/devices.json"

if RADIO_SOURCE == "tinkerforge":
    from tinkerforge.ip_connection import IPConnection
    from tinkerforge.bricklet_outdoor_weather import BrickletOutdoorWeather

# -------- MQTT --------
import paho.mqtt.client as mqtt

# -------- GPIO / FAN --------
GPIO.setmode(GPIO.BCM)
GPIO.setup(15, GPIO.OUT)
GPIO.output(15, GPIO.LOW)
fanMode = 0  # ventola spenta

# -------- ADS1115 / I2C (temporaneamente disattivato) --------
# i2c = busio.I2C(board.SCL, board.SDA)
# ads = ADS.ADS1115(i2c)
# chan = AnalogIn(ads, 0, 1)  # differential
#
# ADCgains = [1, 2, 4, 8, 16]
# ads.gain = 1
# adcGainIdx = 0

# -------- Tinkerforge --------
HOST = "localhost"
PORT = 4223
UID = "EEL"  # weather bricklet uid
mainStation = 146
sensoreTemperatura = 138
sensoreTemperatura2 = 96

# -------- MQTT --------
# Telemetry goes straight to the broker the remote server subscribes to; the
# HTTP call to carica_dati.php it used to make is gone.
MQTT_HOST = "mqtt1.steplab.net"
MQTT_PORT = 1883
MQTT_USER = "mark"
MQTT_PASSWORD = "78f25d"
MQTT_TOPIC = "casa/stazionemeteo"           # weather + the station's own state
MQTT_TOPIC_ENERGY = "casa/energia"          # PV, grid, house, battery
MQTT_TOPIC_STATUS = "casa/stazionemeteo/status"  # retained online/offline (LWT)

# -------- Publish cadence --------
# A reading goes out as soon as it changes, so the dashboard follows the sensors
# instead of a one-minute timer. What stops that from flooding the broker is the
# per-field deadband below plus a floor between two publishes.
PUBLISH_MIN_INTERVAL = 2      # seconds; never publish more often than this
PUBLISH_HEARTBEAT = 60        # seconds; publish anyway, so the retained message
                              # never goes stale and the server keeps sampling
SENSOR_POLL_INTERVAL = 5      # seconds between Tinkerforge reads
CPU_POLL_INTERVAL = 60        # seconds between vcgencmd calls (drives the fan
                              # average, whose window must not change)
LOCAL_LOG_INTERVAL = 60       # seconds between rows in the local /dev/shm DB

# How much a field must move before it counts as "changed". Sized above each
# sensor's own noise: without this the ADC alone would publish every cycle.
PUBLISH_DEADBAND = {
    "temp": 0.1, "tombra": 0.1, "tMobile": 0.1, "chip": 0.1,
    "humi": 1, "hombra": 1, "hMobile": 1,
    "wind": 0.1, "gust": 0.1, "rain": 0.1,
    "pres": 1, "tempCpu": 0.5,
    # "power": 20,   # ADS1115 temporaneamente disattivato
    "pvPower": 10, "gridPower": 10, "casaPower": 10,
    "battPower": 10, "battSoc": 0.5, "battTemp": 0.5,
    # The diagnostic set moves constantly and must not drive publishes on its
    # own: wide deadbands, so it rides along with a reading that was going out
    # anyway. battAcV in particular wanders a volt at a time all day.
    "battTempMin": 0.5, "battTempInt": 1, "battTempMos1": 1, "battTempMos2": 1,
    "battVolt": 0.1, "battCurr": 0.5, "battAcV": 2, "battAcHz": 0.1,
    "battAcW": 20,
    "battCellVMax": 0.01, "battCellVMin": 0.01,
    # Shelly clamp detail: same rule. Mains voltage drifts a volt at a time all
    # day and the currents follow every appliance, so the bands are wide enough
    # that these ride along with a publish rather than causing one.
    "emPvV": 2, "emGridV": 2, "emPvA": 0.2, "emGridA": 0.2,
    "emPvPf": 0.05, "emGridPf": 0.05, "emHz": 0.05,
}

# Diagnostics that ride along in the payload but must never trigger a publish
# on their own. The raw ADC figures used to be here; they are gone while the
# ADS1115 is disconnected, but the names stay listed so restoring the sensor
# needs no change here.
# battTs rides along for the same reason: it moves on every single read, and
# it is only there so the server can tell a fresh battery reading from a stale
# one -- it must never be the reason a message goes out.
# The battery's lifetime kWh counters belong here too: they tick up by 0.01 kWh
# every few tens of seconds while the pack works, and the 60 s heartbeat is
# plenty for a figure that only feeds daily and lifetime totals.
PUBLISH_IGNORE = {"timestamp", "mean_voltage", "adc_voltage", "adc_raw",
                  "battTs", "battChgTot", "battDisTot",
                  "battChgDay", "battDisDay", "battChgMon", "battDisMon",
                  "battCycles"}

# -------- Globals --------
log_int = 1000  # seconds
tb = 0

# ADS1115 temporaneamente disattivato
# tensioni = [0.0] * 20
# powerPrev = 0
fanHistory = np.array([48] * 10, dtype=float)  # moving avg of CPU temp


DB_PATH = "/dev/shm/meteo.db"
ENERGY_MAX_AGE = 300  # seconds; older Shelly readings are not forwarded
# mqtt_receiver.py rewrites this on every clamp message, so meter changes reach
# the payload (and the remote server) within a loop instead of waiting for the
# throttled `energia` row.
ENERGY_LATEST_PATH = "/dev/shm/energy_latest.json"
# Marstek Venus E, written by mqtt_receiver.py on every battery message. Same
# arrangement as the Shelly snapshot above, and the same reason: the remote
# dashboard should see the battery move when it moves, not a minute later.
BATTERY_LATEST_PATH = "/dev/shm/battery_latest.json"
BATTERY_MAX_AGE = 300        # seconds; an older battery reading is not forwarded
# Forced-charge counters, written by battery_bridge.py when a top-up starts.
TOPUPS_PATH = "/var/www/html/battery_topups.json"
CONTROL_PATH = "/dev/shm/battery_control.json"
CONTROL_MAX_AGE = 120        # seconds; older means the bridge is not reading it
RS485_ON = 21930
PV_ZERO_THRESHOLD = 10.0     # PV production below this is noise -> treated as 0 W
ROLES_PATH = "/var/www/html/sensor_roles.json"  # persisted role->id map; survives reboot
# Roles fixed by hand on sensori.php (written by PHP, only read here). A role
# listed there keeps that id until it is changed on the page: no boot scan, no
# automatic switch when the device goes silent.
MANUAL_ROLES_PATH = "/var/www/html/sensor_roles_manual.json"
ROLE_NAMES = ("main", "mobile", "ombra")
ONLINE_THRESHOLD = 1200  # seconds; a sensor is "online" if it transmitted more recently than this


class RtlOutdoorWeather:
    """Drop-in replacement for BrickletOutdoorWeather, fed by rtl_433.

    rtl433-collector.service owns the dongle and keeps every device heard in
    RTL433_STATE; this class reads that file and answers with the same tuples
    the bricklet returned, so read_weather() and the boot scan work unchanged:

      get_station_data(id) -> (temp 1/10 C, humidity %, wind 1/10 m/s,
                               gust 1/10 m/s, rain 1/10 mm, wind dir 0..15,
                               battery_low, seconds since last reading)
      get_sensor_data(id)  -> (temp 1/10 C, humidity %, seconds since last reading)

    Only Fine Offset devices count (the protocol family the bricklet itself
    received); anything else on 433 MHz -- neighbours' sensors, misdecodes --
    is ignored. A device with wind or rain fields is a station, one with only
    temperature/humidity is a sensor. Unknown ids raise, like the bricklet.
    """

    MODEL_PREFIX = "Fineoffset-"
    WIND_DIR_ERROR = 255  # what the bricklet reports when the direction is unknown

    def __init__(self, path=RTL433_STATE):
        self.path = path
        self._cache = None
        self._cache_mtime = None

    def _devices(self):
        """{(kind, id): (device, age_s)} for plausible Fine Offset devices."""
        try:
            mtime = os.stat(self.path).st_mtime
            if mtime != self._cache_mtime:
                with open(self.path) as f:
                    self._cache = json.load(f).get("devices", {})
                self._cache_mtime = mtime
        except (OSError, ValueError):
            if self._cache is None:
                return {}
        now = time()
        out = {}
        for dev in (self._cache or {}).values():
            ident = dev.get("ident", {})
            r = dev.get("readings", {})
            if not str(ident.get("model", "")).startswith(self.MODEL_PREFIX) or "id" not in ident:
                continue
            t = r.get("temperature_C")
            if t is None or not -40 <= t <= 70:
                continue
            kind = "station" if any(k.startswith(("wind_", "rain_")) for k in r) else "sensor"
            age = max(0, int(now - dev.get("last_seen", 0)))
            key = (kind, int(ident["id"]))
            # Same id heard from two models: keep the fresher one.
            if key not in out or age < out[key][1]:
                out[key] = (dev, age)
        return out

    def _ids(self, kind):
        return [i for (k, i) in self._devices() if k == kind]

    def _get(self, kind, sid):
        found = self._devices().get((kind, int(sid)))
        if found is None:
            raise LookupError(f"rtl433: no {kind} with id {sid}")
        return found

    def get_station_identifiers(self):
        return self._ids("station")

    def get_sensor_identifiers(self):
        return self._ids("sensor")

    def get_station_data(self, sid):
        dev, age = self._get("station", sid)
        r = dev["readings"]
        wind = r.get("wind_avg_m_s", r.get("wind_avg_km_h", 0) / 3.6)
        gust = r.get("wind_max_m_s", r.get("wind_max_km_h", 0) / 3.6)
        deg = r.get("wind_dir_deg")
        wdir = int(round(deg / 22.5)) % 16 if deg is not None else self.WIND_DIR_ERROR
        return (
            int(round(r["temperature_C"] * 10)),
            int(r.get("humidity", 0)),
            int(round(wind * 10)),
            int(round(gust * 10)),
            int(round(r.get("rain_mm", 0) * 10)),
            wdir,
            r.get("battery_ok", 1) == 0,
            age,
        )

    def station_info(self, sid):
        """{'model', 'first_seen', 'last_seen', 'count'} of a station, None if never heard."""
        found = self._devices().get(("station", int(sid)))
        if found is None:
            return None
        dev = found[0]
        return {
            "model": dev.get("ident", {}).get("model"),
            "first_seen": dev.get("first_seen", 0),
            "last_seen": dev.get("last_seen", 0),
            "count": dev.get("count", 0),
        }

    def get_sensor_data(self, sid):
        dev, age = self._get("sensor", sid)
        r = dev["readings"]
        return (int(round(r["temperature_C"] * 10)), int(r.get("humidity", 0)), age)


def init_db():
    con = sqlite3.connect(DB_PATH)
    con.execute("""
        CREATE TABLE IF NOT EXISTS meteo (
            id        INTEGER PRIMARY KEY AUTOINCREMENT,
            timestamp TEXT,
            tMobile   REAL, hMobile INTEGER, fan INTEGER, tempCpu REAL,
            temp      REAL, humi INTEGER,
            wind      REAL, gust REAL, rain REAL, wdir INTEGER,
            tombra    REAL, hombra INTEGER,
            chip      REAL, pres INTEGER, power INTEGER,
            mean_voltage REAL, adc_voltage REAL, adc_raw INTEGER,
            station_id INTEGER, data_valid INTEGER
        )
    """)
    # Safe migration: add hMobile to pre-existing tmpfs DBs (ignored if already present)
    try:
        con.execute("ALTER TABLE meteo ADD COLUMN hMobile INTEGER")
    except sqlite3.OperationalError:
        pass

    # Per-sensor transmission health: one row per remote sensor, upserted each cycle.
    con.execute("""
        CREATE TABLE IF NOT EXISTS sensor_status (
            sensor_key  TEXT PRIMARY KEY,   -- 'main' / 'mobile' / 'ombra'
            kind        TEXT,               -- 'station' or 'sensor'
            identifier  INTEGER,            -- Tinkerforge station/sensor id
            last_change INTEGER,            -- seconds since last reading (as reported by Tinkerforge)
            last_seen   TEXT,               -- absolute UTC time the sensor last transmitted
            updated_at  TEXT,               -- when this row was last refreshed
            online      INTEGER             -- 1 if last_change < ONLINE_THRESHOLD, else 0
        )
    """)
    # Shelly Pro EM-50 readings. Written by mqtt_receiver.py; created here too so
    # read_latest_energy() works even before the receiver has run once.
    con.execute("""
        CREATE TABLE IF NOT EXISTS energia (
            id           INTEGER PRIMARY KEY AUTOINCREMENT,
            timestamp    TEXT,
            pv_power     REAL,
            pv_power_raw REAL,
            grid_power   REAL,
            casa_power   REAL,
            pv_voltage   REAL,
            pv_current   REAL,
            pv_pf        REAL,
            grid_voltage REAL,
            grid_current REAL,
            grid_pf      REAL,
            freq         REAL
        )
    """)
    # Added after the first deploys — see mqtt_receiver.py, which does the same.
    cols = {r[1] for r in con.execute("PRAGMA table_info(energia)")}
    if "pv_power_raw" not in cols:
        con.execute("ALTER TABLE energia ADD COLUMN pv_power_raw REAL")
    con.commit()
    con.close()


def _energy_is_fresh(row, max_age):
    """True while the snapshot's own timestamp is inside max_age."""
    try:
        stamp = datetime.datetime.strptime(row["timestamp"], "%Y-%m-%dT%H:%M:%SZ")
    except (TypeError, ValueError, KeyError):
        return False
    return (datetime.datetime.utcnow() - stamp).total_seconds() <= max_age


def _energy_from_file(max_age):
    """The live snapshot mqtt_receiver.py writes on every Shelly message."""
    try:
        with open(ENERGY_LATEST_PATH) as f:
            row = json.load(f)
    except FileNotFoundError:
        return {}
    except Exception as e:
        print("Energy snapshot read error:", e)
        return {}
    if not isinstance(row, dict) or not _energy_is_fresh(row, max_age):
        return {}
    return row


def _energy_from_db(max_age):
    """Fallback: the freshest `energia` row, for the moments after a restart
    when the snapshot file does not exist yet."""
    try:
        con = sqlite3.connect(DB_PATH)
        con.row_factory = sqlite3.Row
        row = con.execute("SELECT * FROM energia ORDER BY id DESC LIMIT 1").fetchone()
        con.close()
    except Exception as e:
        print("Energy read error:", e)
        return {}

    if row is None:
        return {}
    row = {k: row[k] for k in row.keys()}
    if not _energy_is_fresh(row, max_age):
        print("Energy data is stale, skipping:", row.get("timestamp"))
        return {}
    return row


def read_latest_energy(max_age=ENERGY_MAX_AGE):
    """Latest Shelly Pro EM-50 snapshot, or {} when it is missing/stale.

    Prefers the tmpfs snapshot, which mqtt_receiver.py rewrites the instant a
    clamp reports, so production and grid exchange ride out to the remote
    server as soon as they change rather than on the energia table's cadence.
    """
    energy = _energy_from_file(max_age)
    if not energy:
        energy = _energy_from_db(max_age)
    if not energy:
        return {}

    # Same deadband mqtt_receiver.py applies when writing: anything under
    # PV_ZERO_THRESHOLD is not real production. Re-applied here so older rows
    # are cleaned too, and casa_power stays consistent with pv_power.
    pv = energy.get("pv_power")
    if pv is not None and abs(pv) < PV_ZERO_THRESHOLD:
        energy["pv_power"] = 0.0
        grid = energy.get("grid_power")
        energy["casa_power"] = grid if grid is not None else energy.get("casa_power")

    return energy


def _battery_read_ts(row):
    """When the bridge read the battery (the snapshot's own UTC timestamp).

    Not time(): the payload is rebuilt every couple of seconds while the bridge
    polls every 5, so a build-time stamp gives the same reading several
    timestamps, and the server's efficiency cards count each reading by it.
    """
    try:
        stamp = datetime.datetime.strptime(row["timestamp"], "%Y-%m-%dT%H:%M:%SZ")
    except (TypeError, ValueError, KeyError):
        return int(time())
    return calendar.timegm(stamp.timetuple())


def read_latest_battery(max_age=BATTERY_MAX_AGE):
    """Latest Venus E snapshot, or {} when it is missing or stale.

    Returns what the remote dashboard displays: power, SoC and temperature,
    the diagnostics card's figures, and the two lifetime kWh counters behind
    its Energia card. `mode` and `state` stay on the LAN, where batteria.php
    reads the full row.

    Staleness matters more here than for the Shelly. A battery bridge that
    died would otherwise leave a fixed battPower in the payload, and the house
    load derived from it (pvPower + gridPower - battPower) would be wrong by
    that amount for as long as it took someone to notice.
    """
    try:
        with open(BATTERY_LATEST_PATH) as f:
            row = json.load(f)
    except FileNotFoundError:
        return {}
    except Exception as e:
        print("Battery snapshot read error:", e)
        return {}
    if not isinstance(row, dict) or not _energy_is_fresh(row, max_age):
        return {}
    # battTs is when the battery was read, not when this payload was built:
    # the server keeps the last value it was sent for every field, so without
    # an age of its own a bridge that died at 800 W would keep subtracting
    # 800 W from the house load indefinitely.
    # The temperature forwarded is the HOTTEST CELL, not the `temperature`
    # field: that one is the electronics/MOS area, which runs a good 6 degrees
    # above the pack and is not what the BMS limits work from. The MOS figure
    # stands in only when the cell registers were not read, so the card shows
    # something rather than nothing.
    temp = row.get("cell_temp_max")
    if temp is None:
        temp = row.get("temperature")

    return {
        "battPower": row.get("battery_power"),
        "battSoc": row.get("soc"),
        "battTemp": temp,
        # The rest of what the pack reports about itself, for the remote
        # dashboard's diagnostics card. AC current is deliberately absent: the
        # register the map calls ac_current returns the AC power on this
        # firmware, so the dashboards derive it from |W| / V instead.
        "battTempMin": row.get("cell_temp_min"),
        "battTempInt": row.get("temperature"),
        "battTempMos1": row.get("temp_mos1"),
        "battTempMos2": row.get("temp_mos2"),
        "battVolt": row.get("battery_voltage"),
        "battCurr": row.get("battery_current"),
        "battCellVMax": row.get("cell_voltage_max"),
        "battCellVMin": row.get("cell_voltage_min"),
        "battAcV": row.get("ac_voltage"),
        "battAcHz": row.get("ac_frequency"),
        "battAcW": row.get("ac_power"),
        # Lifetime counters, kWh (registers 33000 / 33002). The server takes
        # "caricato / scaricato oggi" from their difference since midnight,
        # which is the battery's own measurement rather than an integral of
        # one power sample every ten minutes.
        "battChgTot": row.get("charge_total"),
        "battDisTot": row.get("discharge_total"),
        # The battery's own daily / monthly totals (33004..33011) and its BMS
        # cycle counter (34003): exact from the first day, no midnight
        # baseline needed on the server.
        "battChgDay": row.get("charge_today"),
        "battDisDay": row.get("discharge_today"),
        "battChgMon": row.get("charge_month"),
        "battDisMon": row.get("discharge_month"),
        "battCycles": row.get("cycle_count"),
        "battTs": _battery_read_ts(row),
    }


def read_topups():
    """Top-up counters for the remote Statistiche card; {} until the first one."""
    try:
        with open(TOPUPS_PATH) as f:
            c = json.load(f)
        return {"battTopDay": c["today"], "battTopTot": c["total"],
                "battTopTs": c["last"]}
    except (OSError, ValueError, KeyError, TypeError):
        return {}


def read_control():
    """battCtrl: 1 while the Pi controls the battery (RS485 on), 0 when automatic."""
    try:
        with open(CONTROL_PATH) as f:
            c = json.load(f)
        if time() - c["ts"] > CONTROL_MAX_AGE:
            return {}
        return {"battCtrl": 1 if c["rs485"] == RS485_ON else 0}
    except (OSError, ValueError, KeyError, TypeError):
        return {}


def db_store_payload(payload):
    try:
        con = sqlite3.connect(DB_PATH)
        con.execute("""
            INSERT INTO meteo (
                timestamp, tMobile, hMobile, fan, tempCpu, temp, humi,
                wind, gust, rain, wdir, tombra, hombra,
                chip, pres,
                station_id, data_valid
            ) VALUES (
                :timestamp, :tMobile, :hMobile, :fan, :tempCpu, :temp, :humi,
                :wind, :gust, :rain, :wdir, :tombra, :hombra,
                :chip, :pres,
                :station_id, :data_valid
            )
        """, payload)
        con.commit()
        con.close()
    except Exception as e:
        print("DB write error:", e)


def db_update_sensor_status(sensor_key, kind, identifier, last_change):
    """Record when a remote sensor last transmitted to the Tinkerforge bricklet.

    last_change is the "seconds since last reading" reported by Tinkerforge, so the
    absolute last-seen time is (now - last_change). One row per sensor_key (upsert),
    letting a monitor query whether each sensor is still transmitting.
    """
    try:
        now = datetime.datetime.utcnow()
        last_seen = (now - datetime.timedelta(seconds=int(last_change))).strftime(
            "%Y-%m-%dT%H:%M:%SZ"
        )
        con = sqlite3.connect(DB_PATH)
        con.execute("""
            INSERT INTO sensor_status (
                sensor_key, kind, identifier, last_change, last_seen, updated_at, online
            ) VALUES (
                :sensor_key, :kind, :identifier, :last_change, :last_seen, :updated_at, :online
            )
            ON CONFLICT(sensor_key) DO UPDATE SET
                kind        = excluded.kind,
                identifier  = excluded.identifier,
                last_change = excluded.last_change,
                last_seen   = excluded.last_seen,
                updated_at  = excluded.updated_at,
                online      = excluded.online
        """, {
            "sensor_key": sensor_key,
            "kind": kind,
            "identifier": identifier,
            "last_change": int(last_change),
            "last_seen": last_seen,
            "updated_at": now.strftime("%Y-%m-%dT%H:%M:%SZ"),
            "online": 1 if int(last_change) < ONLINE_THRESHOLD else 0,
        })
        con.commit()
        con.close()
    except Exception as e:
        print("Sensor status write error:", e)


def get_active_station_ids(ow):
    """Return station ids that transmitted recently, freshest first.

    Uses the bricklet's own list of heard-from stations; falls back to a 1-255
    sweep if that call is unavailable on the installed firmware/bindings.
    """
    try:
        candidates = list(ow.get_station_identifiers())
    except Exception:
        candidates = range(1, 256)

    active = []
    for sid in candidates:
        try:
            data = ow.get_station_data(sid)
            if data[7] < ONLINE_THRESHOLD:  # data[7] = seconds since last reading
                active.append((sid, data[7]))
        except Exception:
            continue
    active.sort(key=lambda x: x[1])
    return [sid for sid, _ in active]


def get_active_sensor_ids(ow):
    """Return sensor ids that transmitted recently, freshest first.

    Uses the bricklet's own list of heard-from sensors; falls back to a 1-255
    sweep if that call is unavailable on the installed firmware/bindings.
    """
    try:
        candidates = list(ow.get_sensor_identifiers())
    except Exception:
        candidates = range(1, 256)

    active = []
    for sid in candidates:
        try:
            data = ow.get_sensor_data(sid)
            if data[2] < ONLINE_THRESHOLD:  # data[2] = seconds since last reading
                active.append((sid, data[2]))
        except Exception:
            continue
    active.sort(key=lambda x: x[1])
    return [sid for sid, _ in active]


def scan_for_active_station(ow):
    """Return the first station id returning fresh data, or None."""
    ids = get_active_station_ids(ow)
    if ids:
        print(f"Found active station: {ids[0]}")
        return ids[0]
    return None


def load_sensor_roles():
    """Load the persisted role->id map from the web dir.

    Falls back to the hardcoded defaults for any role missing from the file (or
    if the file does not yet exist / is unreadable). Returns {'main','mobile','ombra'}.
    """
    defaults = {
        "main": mainStation,
        "mobile": sensoreTemperatura2,
        "ombra": sensoreTemperatura,
    }
    try:
        with open(ROLES_PATH) as f:
            data = json.load(f)
    except Exception:
        return dict(defaults)

    roles = {}
    for role, dflt in defaults.items():
        entry = data.get(role)
        if isinstance(entry, dict) and "id" in entry:
            roles[role] = int(entry["id"])
        elif isinstance(entry, int):
            roles[role] = entry
        else:
            roles[role] = dflt
    print("Loaded persisted sensor roles:", roles)
    return roles


def save_sensor_roles(roles):
    """Persist the role->id map to the web dir (atomic write).

    Each entry stores the id plus 'updated_at', which is refreshed only when the
    id actually changes, so the file records when each role was last reassigned.
    """
    try:
        now = datetime.datetime.utcnow().strftime("%Y-%m-%dT%H:%M:%SZ")
        try:
            with open(ROLES_PATH) as f:
                prev = json.load(f)
        except Exception:
            prev = {}

        payload = {}
        for role, sid in roles.items():
            prev_entry = prev.get(role) if isinstance(prev.get(role), dict) else {}
            unchanged = prev_entry.get("id") == sid and "updated_at" in prev_entry
            payload[role] = {
                "id": sid,
                "updated_at": prev_entry["updated_at"] if unchanged else now,
            }

        tmp = ROLES_PATH + ".tmp"
        with open(tmp, "w") as f:
            json.dump(payload, f, indent=2)
        os.replace(tmp, ROLES_PATH)  # atomic: readers never see a half-written file
    except Exception as e:
        print("Sensor roles save error:", e)


_manual_cache = {"mtime": None, "roles": {}}


def load_manual_roles():
    """{role: id} for the roles fixed by hand on sensori.php ({} if none).

    Re-read only when the file changes, so this is cheap to call every poll.
    A missing file means every role is automatic; an unreadable one keeps the
    last good copy rather than silently unlocking the roles.
    """
    try:
        mtime = os.stat(MANUAL_ROLES_PATH).st_mtime
    except OSError:
        _manual_cache.update(mtime=None, roles={})
        return {}
    if mtime != _manual_cache["mtime"]:
        try:
            with open(MANUAL_ROLES_PATH) as f:
                data = json.load(f)
            roles = {}
            for role in ROLE_NAMES:
                entry = data.get(role)
                if isinstance(entry, dict) and isinstance(entry.get("id"), int):
                    roles[role] = entry["id"]
            _manual_cache.update(mtime=mtime, roles=roles)
            print("Manual sensor roles:", roles)
            log_write(f"manual roles {roles}")
        except (OSError, ValueError, AttributeError) as e:
            print("Manual roles read error:", e)
    return dict(_manual_cache["roles"])


def apply_manual_roles(roles):
    """Force the hand-picked ids into `roles`; returns the manual map."""
    manual = load_manual_roles()
    for role, sid in manual.items():
        update_role_if_changed(roles, role, sid)
    return manual


def follow_reset_station(ow, roles, manual):
    """Keep a hand-picked station when it comes back with a new id.

    A WHx080 picks a new random id at every reset or battery change (on
    2026-12-22 id 42 went quiet at 12:06:36 and came back as 143 17 s later),
    and the manual lock kept the dead id for 10 h. So: when the hand-picked id
    has been silent for ONLINE_THRESHOLD and a station of the same model was
    first heard only after that silence began and is transmitting now, the new
    id takes the role and is written back to the manual file (the role stays
    "Manuale" on sensori.php). A neighbour's station heard all along never
    qualifies. Returns the (possibly updated) manual map.
    """
    old = manual.get("main")
    if old is None or not hasattr(ow, "station_info"):
        return manual
    info = ow.station_info(old)
    now = time()
    if info is None or now - info["last_seen"] < ONLINE_THRESHOLD:
        return manual  # still alive, or not known since the receiver started
    best = None
    for sid in ow.get_station_identifiers():
        if sid == old:
            continue
        c = ow.station_info(sid)
        if (c and c["model"] == info["model"] and c["first_seen"] > info["last_seen"]
                and now - c["last_seen"] < ONLINE_THRESHOLD and c["count"] >= 2
                and (best is None or c["last_seen"] > best[1]["last_seen"])):
            best = (sid, c)
    if best is None:
        return manual
    new = best[0]
    try:
        with open(MANUAL_ROLES_PATH) as f:
            data = json.load(f)
    except (OSError, ValueError):
        data = {}
    data["main"] = {
        "id": new,
        "set_at": datetime.datetime.utcnow().strftime("%Y-%m-%dT%H:%M:%SZ"),
        "followed_from": old,
    }
    tmp = MANUAL_ROLES_PATH + ".tmp"
    with open(tmp, "w") as f:
        json.dump(data, f, indent=4)
        f.write("\n")
    os.chmod(tmp, 0o666)  # sensori.php (www-data) rewrites it later
    os.replace(tmp, MANUAL_ROLES_PATH)
    print(f"Manual station {old} silent, {info['model']} came back as {new}: following it")
    log_write(f"manual station {old} -> {new} (new id after reset)")
    update_role_if_changed(roles, "main", new)
    return {**manual, "main": new}


def update_role_if_changed(roles, role, sid):
    """If a role's id changed, update the in-memory map and rewrite the file."""
    if roles.get(role) != sid:
        print(f"Role '{role}' id changed: {roles.get(role)} -> {sid}")
        log_write(f"role {role} id {roles.get(role)}->{sid}")
        roles[role] = sid
        save_sensor_roles(roles)


def identify_devices_on_boot(ow, preferred, wait_seconds=90):
    """Auto-identify the station and both sensors at startup.

    Waits up to wait_seconds for devices to transmit at least once (the bricklet
    buffer is empty right after boot). The `preferred` map (persisted role->id)
    is favoured so the physical mobile/ombra roles stay stable across reboots; a
    role whose preferred id is silent is filled from a freshly discovered id
    (e.g. after a battery swap re-randomised it). Roles fixed by hand on
    sensori.php are not scanned at all, and their ids are not handed to the
    other roles. Returns a {role: id} dict.
    """
    manual = load_manual_roles()
    if all(r in manual for r in ROLE_NAMES):
        print("Boot scan: every role is fixed by hand:", manual)
        log_write(f"boot scan skipped, manual roles {manual}")
        return dict(manual)
    preferred = {**preferred, **manual}
    print("Boot scan: waiting for stations/sensors to transmit...")
    deadline = time() + wait_seconds
    station_ids, sensor_ids = [], []
    while True:
        station_ids = get_active_station_ids(ow)
        sensor_ids = get_active_sensor_ids(ow)
        if (station_ids and sensor_ids) or time() >= deadline:
            break
        sleep(5)

    print(f"Boot scan found -> stations: {station_ids}, sensors: {sensor_ids}")

    pref_station = preferred["main"]
    pref_mobile = preferred["mobile"]
    pref_ombra = preferred["ombra"]

    # Station: prefer the remembered id if active, else freshest active, else keep it.
    if "main" in manual or pref_station in station_ids:
        station = pref_station
    elif station_ids:
        station = station_ids[0]
    else:
        station = pref_station
        print("Boot scan: no active station, keeping", pref_station)

    # Sensors: keep remembered ids where present, then fill missing roles from the pool.
    remaining = [s for s in sensor_ids if s not in (pref_ombra, pref_mobile)]
    if "mobile" in manual or pref_mobile in sensor_ids:
        mobile = pref_mobile
    elif remaining:
        mobile = remaining.pop(0)
    else:
        mobile = pref_mobile
        print("Boot scan: no id for mobile, keeping", pref_mobile)

    if "ombra" in manual or pref_ombra in sensor_ids:
        ombra = pref_ombra
    elif remaining:
        ombra = remaining.pop(0)
    else:
        ombra = pref_ombra
        print("Boot scan: no id for ombra, keeping", pref_ombra)

    result = {"main": station, "mobile": mobile, "ombra": ombra}
    print("Boot scan: using", result)
    log_write(f"boot scan station={station} mobile={mobile} ombra={ombra}")
    return result


def left_shift(arr, value):
    for i in range(len(arr) - 1):
        arr[i] = arr[i + 1]
    arr[len(arr) - 1] = value
    return arr


def volt_average(arr):
    # average first 9 elements (like original)
    s = 0.0
    for i in range(9):
        s += arr[i]
    return s / 9.0


def temperature_of_raspberry_pi():
    global fanMode, fanHistory

    cpu_temp = os.popen("vcgencmd measure_temp").readline().strip()
    cpu_temp = cpu_temp.replace("'C", "").replace("temp=", "")

    try:
        thermoTemp = float(cpu_temp)
    except ValueError:
        thermoTemp = fanHistory[-1]

    # update rolling array (size 10)
    fanHistory = np.roll(fanHistory, -1)
    fanHistory[-1] = thermoTemp
    ctMedia = fanHistory.mean()

    if ctMedia > 65:
        GPIO.output(15, GPIO.HIGH)
        fanMode = 1
    elif ctMedia < 55:
        GPIO.output(15, GPIO.LOW)
        fanMode = 0

    return float(ctMedia)


def log_write(message):
    log_paths = [
        "/home/pi/logs/logs.txt",
        "/home/admin/logs/logs.txt",
        "./logs.txt",
    ]

    now = datetime.datetime.utcnow().strftime("%Y-%m-%dT%H:%M:%SZ")

    for path in log_paths:
        try:
            (
                os.makedirs(os.path.dirname(path), exist_ok=True)
                if "/" in path and os.path.dirname(path)
                else None
            )
            with open(path, "a") as f:
                f.write(f"{message}:{now}\n")
            return
        except Exception:
            continue

    print("Log error: unable to write log file")


# ADS1115 temporaneamente disattivato: lettura ADC e autogain sospese.
# def autogain_read():
#     """Return (voltage, raw) with gain adjustment"""
#     global adcGainIdx

#     max_v = 0.0
#     max_raw = 0

#     for _ in range(6):
#         max_v = 0.0
#         max_raw = 0

#         for _ in range(100):
#             try:
#                 v = abs(chan.voltage)
#                 r = abs(chan.value)
#             except Exception as e:
#                 print("ADS1115 read error:", e)
#                 return 0.0, 0

#             if v > max_v:
#                 max_v = v
#             if r > max_raw:
#                 max_raw = r

#         if max_raw > 32000 and ads.gain > 1:
#             adcGainIdx = max(0, adcGainIdx - 1)
#             ads.gain = ADCgains[adcGainIdx]
#             print("gain:", ads.gain)
#         elif max_raw < 16000 and ads.gain < 16:
#             adcGainIdx = min(4, adcGainIdx + 1)
#             ads.gain = ADCgains[adcGainIdx]
#             print("gain:", ads.gain)
#         else:
#             return max_v, max_raw

#     return max_v, max_raw


def _on_mqtt_connect(client, userdata, flags, reason_code, properties):
    if reason_code == 0:
        print(f"MQTT connected to {MQTT_HOST}:{MQTT_PORT}")
        # Retained, so a subscriber that connects later learns we are alive
        # without waiting for the next reading.
        client.publish(MQTT_TOPIC_STATUS, "online", qos=1, retain=True)
    else:
        print("MQTT connection refused, reason code:", reason_code)


def _on_mqtt_disconnect(client, userdata, flags, reason_code, properties):
    print("MQTT disconnected, reason code:", reason_code)


def mqtt_connect():
    """Connect in the background so a broker that is down cannot block boot.

    connect_async + loop_start means paho keeps retrying on its own; the main
    loop goes on reading sensors and publishes as soon as the link is back.
    """
    client = mqtt.Client(mqtt.CallbackAPIVersion.VERSION2)
    client.username_pw_set(MQTT_USER, MQTT_PASSWORD)
    client.on_connect = _on_mqtt_connect
    client.on_disconnect = _on_mqtt_disconnect
    # Last will: if this process dies or the link drops, the server sees it.
    client.will_set(MQTT_TOPIC_STATUS, "offline", qos=1, retain=True)
    client.reconnect_delay_set(min_delay=1, max_delay=60)
    client.connect_async(MQTT_HOST, MQTT_PORT, keepalive=60)
    client.loop_start()
    return client


def mqtt_publish_payload(client, topic, payload):
    """Publish retained at QoS 1.

    Retained so the server-side subscriber gets the current readings the moment
    it (re)connects rather than waiting for the next change; QoS 1 so a brief
    drop does not silently swallow a reading.
    """
    try:
        info = client.publish(topic, json.dumps(payload), qos=1, retain=True)
        if info.rc != mqtt.MQTT_ERR_SUCCESS:
            print("MQTT publish queued with rc:", info.rc)
    except Exception as e:
        print("MQTT publish error:", e)


def payload_changed(new_payload, old_payload):
    """True when any monitored field moved past its deadband.

    Fields in PUBLISH_IGNORE are skipped; fields with no deadband (fan,
    data_valid, station_id, wdir) compare exactly, so a state flip always
    publishes. A value appearing or disappearing counts as a change.
    """
    if old_payload is None:
        return True

    for key, value in new_payload.items():
        if key in PUBLISH_IGNORE:
            continue
        previous = old_payload.get(key)
        if previous is None or value is None:
            if previous != value:
                return True
            continue

        band = PUBLISH_DEADBAND.get(key)
        if band is None:
            if previous != value:
                return True
            continue
        try:
            if abs(float(value) - float(previous)) >= band:
                return True
        except (TypeError, ValueError):
            if previous != value:
                return True

    return False


class TopicPublisher:
    """Publishes one topic on change, with its own rate floor and heartbeat."""

    def __init__(self, topic):
        self.topic = topic
        self.last_publish = 0.0
        self.last_payload = None

    def publish_if_due(self, client, payload, now):
        """Publish if changed or if the heartbeat is due; True when sent.

        PUBLISH_MIN_INTERVAL keeps a jittery sensor from flooding the broker,
        and the heartbeat refreshes the retained message even through a
        completely still night.
        """
        since = now - self.last_publish
        if since < PUBLISH_HEARTBEAT and not (
            since >= PUBLISH_MIN_INTERVAL and payload_changed(payload, self.last_payload)
        ):
            return False
        mqtt_publish_payload(client, self.topic, payload)
        self.last_publish = now
        self.last_payload = payload
        return True


def read_weather(ow, roles):
    """One full read of the Tinkerforge station plus both remote sensors.

    Cheap: the bricklet answers from its own buffer, so this can run every few
    seconds even though the remote devices only transmit about once a minute.
    Mutates `roles` (and the persisted file) if the main station had to be
    replaced by a freshly discovered one.
    """
    data_valid = False
    dati = None
    temp = -100

    # 0. Roles fixed by hand on sensori.php win, and are never switched below.
    try:
        manual = apply_manual_roles(roles)
    except Exception as e:
        print("Manual roles error:", e)
        manual = {}
    try:
        manual = follow_reset_station(ow, roles, manual)
    except Exception as e:
        print("Station follow error:", e)

    # 1. Try to read from the current known station
    try:
        dati = ow.get_station_data(roles["main"])
        lastChangeStation = dati[7]
        db_update_sensor_status("main", "station", roles["main"], lastChangeStation)

        # Check if data is fresh (less than 20 mins old)
        if lastChangeStation < ONLINE_THRESHOLD:
            temp = dati[0] / 10.0
            data_valid = True
        else:
            print(f"Main station {roles['main']} data is too old ({lastChangeStation}s).")
    except Exception:
        print(f"Main station {roles['main']} not responding.")

    # 2. If current station failed or is old, scan for a new one
    #    (not when the station was picked by hand: it stays, even if silent)
    if not data_valid and "main" not in manual:
        new_id = scan_for_active_station(ow)
        if new_id:
            try:
                dati = ow.get_station_data(new_id)
                temp = dati[0] / 10.0
                data_valid = True
                db_update_sensor_status("main", "station", new_id, dati[7])
                update_role_if_changed(roles, "main", new_id)
                print(f"Switched to active station: {new_id}")
            except Exception:
                data_valid = False

    # 3. Final fallback if everything failed
    if not data_valid:
        temp = -100
        print("No active weather station found.")

    # A sensor role whose id the receiver has never heard at all (e.g. the old
    # Tinkerforge ids after switching to rtl_433, or a sensor that arrived after
    # the boot scan) takes a free active sensor. A known id that is only silent
    # for a while keeps its role, so a neighbour's sensor cannot take over.
    try:
        known_sensors = set(ow.get_sensor_identifiers())
        active_sensors = get_active_sensor_ids(ow)
        for role, other in (("mobile", "ombra"), ("ombra", "mobile")):
            # Also when the other role was just given this id by hand.
            taken = other in manual and roles[role] == roles[other]
            if role not in manual and (taken or roles[role] not in known_sensors):
                free = [s for s in active_sensors if s != roles[other]]
                if free:
                    update_role_if_changed(roles, role, free[0])
    except Exception as e:
        print("Sensor role refill error:", e)

    # --- Sensor 2 (Mobile) ---
    try:
        tMobile = ow.get_sensor_data(roles["mobile"])
        db_update_sensor_status("mobile", "sensor", roles["mobile"], tMobile[2])
        temp2 = tMobile[0] / 10.0
        hum_mobile = tMobile[1]
        if tMobile[2] > ONLINE_THRESHOLD:  # data too old
            temp2 = -100
            hum_mobile = -1
    except Exception:
        temp2 = -100
        hum_mobile = -1

    # --- Sensor 1 (Ombra) ---
    try:
        ombra = ow.get_sensor_data(roles["ombra"])
        db_update_sensor_status("ombra", "sensor", roles["ombra"], ombra[2])
        temp1 = ombra[0] / 10.0
        hum_ombra = ombra[1]
        if ombra[2] > ONLINE_THRESHOLD:
            # Temperature only: humidity keeps the bricklet's last buffered
            # value, as it always has -- the server's forecast gating treats a
            # non-positive humidity as "unknown" and changes its conclusions.
            temp1 = -100
    except Exception:
        temp1 = -100
        hum_ombra = -1

    return {
        "temp": temp,
        "humi": dati[1] if data_valid else 0,
        "wind": dati[2] / 10.0 if data_valid else 0,
        "gust": dati[3] / 10.0 if data_valid else 0,
        "rain": dati[4] / 10.0 if data_valid else 0,
        "wdir": dati[5] if data_valid else 0,
        "tombra": temp1,
        "hombra": hum_ombra,
        "tMobile": temp2,
        "hMobile": hum_mobile,
        "station_id": roles["main"] if data_valid else -1,
        "data_valid": data_valid,
    }


def main():
    global tb

    # connect once
    if RADIO_SOURCE == "tinkerforge":
        ipcon = IPConnection()
        ow = BrickletOutdoorWeather(UID, ipcon)
        ipcon.connect(HOST, PORT)
    else:
        ow = RtlOutdoorWeather()

    mqtt_client = mqtt_connect()
    init_db()

    # Load persisted roles, auto-identify at boot, persist any changes
    roles = load_sensor_roles()
    roles = identify_devices_on_boot(ow, roles)
    save_sensor_roles(roles)

    # BME280 removed: use neutral fallback values
    temperature = 0.0
    pressure = 0

    weather = read_weather(ow, roles)
    tempCpu = temperature_of_raspberry_pi()

    last_sensor_poll = time()
    last_cpu_poll = last_sensor_poll
    last_local_log = 0.0
    weather_pub = TopicPublisher(MQTT_TOPIC)
    energy_pub = TopicPublisher(MQTT_TOPIC_ENERGY)

    while True:
        # ADS1115 temporaneamente disattivato: senza la lettura ADC il ritmo
        # del ciclo lo detta il solo sleep(1) in fondo.
        now = time()

        if now - tb > log_int:
            log_write("meteo up")
            tb = now

        # The remote sensors transmit about once a minute; re-reading the
        # bricklet every few seconds is enough to catch each one promptly.
        if now - last_sensor_poll >= SENSOR_POLL_INTERVAL:
            last_sensor_poll = now
            weather = read_weather(ow, roles)

        # vcgencmd is a subprocess, and its readings feed the fan's 10-sample
        # moving average: keeping the old 60 s cadence keeps that window (and
        # so the fan hysteresis) exactly as it was.
        if now - last_cpu_poll >= CPU_POLL_INTERVAL:
            last_cpu_poll = now
            tempCpu = temperature_of_raspberry_pi()

        # Shelly Pro EM-50, written to the local DB by mqtt_receiver.py.
        energy = read_latest_energy()
        battery = read_latest_battery()

        payload = {
            "tMobile": weather["tMobile"],
            "hMobile": weather["hMobile"],
            "fan": fanMode,
            "tempCpu": round(tempCpu, 2),
            "temp": weather["temp"],
            "humi": weather["humi"],
            "wind": weather["wind"],
            "gust": weather["gust"],
            "rain": weather["rain"],
            "wdir": weather["wdir"],
            "tombra": weather["tombra"],
            "hombra": weather["hombra"],
            "chip": temperature,
            "pres": round(pressure),
            # ADS1115 temporaneamente disattivato: power / mean_voltage /
            # adc_voltage / adc_raw non vengono piu' calcolati ne' inviati.
            "station_id": weather["station_id"],
            "data_valid": weather["data_valid"],
            "timestamp": datetime.datetime.utcnow().strftime("%Y-%m-%dT%H:%M:%SZ"),
        }

        # PV, grid, house and battery travel on their own topic.
        energy_payload = {
            "pvPower": energy.get("pv_power"),
            "gridPower": energy.get("grid_power"),
            "casaPower": energy.get("casa_power"),
            # What the clamps measure besides power. Absent (not None) is not
            # possible here -- a missing clamp simply yields None, which
            # ingest.php skips, leaving the stored value alone.
            "emPvV": energy.get("pv_voltage"),
            "emPvA": energy.get("pv_current"),
            "emPvPf": energy.get("pv_pf"),
            "emGridV": energy.get("grid_voltage"),
            "emGridA": energy.get("grid_current"),
            "emGridPf": energy.get("grid_pf"),
            "emHz": energy.get("freq"),
            # Absent (not null) when the battery is silent, so ingest.php
            # leaves the stored value alone rather than blanking it. Both keys
            # appear together or not at all.
            **battery,
            **read_topups(),
            **read_control(),
            "timestamp": payload["timestamp"],
        }

        # Publish on change, not on a timer: a reading reaches the dashboard as
        # soon as it exists. Each topic has its own change detection and
        # heartbeat, so a busy meter does not resend the weather.
        # Energy goes first: while moving from the old single payload, the
        # server must never see a weather message with no energy to go with it.
        if energy_pub.publish_if_due(mqtt_client, energy_payload, now):
            print(f"[{energy_payload['timestamp']}] published energy "
                  f"pv={energy_payload['pvPower']} grid={energy_payload['gridPower']}")
        if weather_pub.publish_if_due(mqtt_client, payload, now):
            print(f"[{payload['timestamp']}] published weather "
                  f"temp={payload['temp']} tombra={payload['tombra']}")

        # The local tmpfs log stays at its original cadence: it feeds the Pi's
        # own pages and alarm watchers, which do not need per-second history.
        if now - last_local_log >= LOCAL_LOG_INTERVAL:
            last_local_log = now
            db_store_payload(payload)

        sleep(1)

if __name__ == "__main__":
    try:
        main()
    finally:
        GPIO.cleanup()
