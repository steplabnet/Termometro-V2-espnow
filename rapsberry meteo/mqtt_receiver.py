#!/usr/bin/env python3
# -*- coding: utf-8 -*-

import json
import os
import sqlite3
import datetime
import threading
import urllib.request
from time import monotonic, sleep

import paho.mqtt.client as mqtt

# -------- MQTT --------
MQTT_HOST = "stazionemeteo.local"
MQTT_PORT = 1883
MQTT_USER = "stzionemeteo"
MQTT_PASSWORD = "78f25d_78"
# Incoming generic IN-sensor messages (sensors table).
MQTT_TOPIC = "casa/stazionemeteo/IN"
# Office thermostat board (Termometro V2 espnow) telemetry (ufficio table).
MQTT_TOPIC_UFFICIO = "casa/ufficio/data"
# Shelly Pro EM-50 energy meter (energia table). One topic per clamp:
#   em1:1 -> photovoltaic production (always >= 0)
#   em1:0 -> grid exchange: act_power > 0 while importing, < 0 while exporting
MQTT_TOPIC_EM_PV = "centralino/status/em1:1"
MQTT_TOPIC_EM_GRID = "centralino/status/em1:0"
# Marstek Venus E 3.0 home battery (batteria table). Two shapes are accepted so
# whichever bridge ends up feeding it works without touching this file again:
#   MQTT_TOPIC_BATTERY        one JSON object per message, all fields together
#   MQTT_TOPIC_BATTERY_FIELDS one scalar per leaf topic (the Home Assistant /
#                             marstek2mqtt style), merged by leaf name
# Field names are matched through BATTERY_ALIASES, not hardcoded.
MQTT_TOPIC_BATTERY = "casa/batteria/data"
MQTT_TOPIC_BATTERY_FIELDS = "marstek/venus/+"
DB_PATH = "/dev/shm/meteo.db"

IN_SENSOR_KEYS = {"sensoreId", "sensorName", "temp", "pressure", "status"}

# The Shelly publishes every couple of seconds; the dashboards only need the
# same ~1/min cadence as the weather logger, so rows are throttled.
ENERGY_WRITE_INTERVAL = 60   # seconds between energia rows
ENERGY_MAX_AGE = 150         # a clamp's reading is ignored once this stale
ENERGY_STARTUP_GRACE = 120   # wait this long for the second clamp before logging
PV_ZERO_THRESHOLD = 10.0     # PV production below this is noise -> recorded as 0 W

# ── Shelly HTTP fallback ─────────────────────────────────────────────────────
# The Pro EM-50 (fw 2.0.0) notifies status/em1:0 every couple of seconds but
# almost never status/em1:1: measured on 2026-09-03, ONE PV message in forty
# minutes while EM1.GetStatus?id=1 read 2.2 kW over HTTP the whole time. The
# device is not misconfigured (status_ntf is on, the clamp reads fine, its
# em1data:1 energy totals do arrive) — it simply does not notify that channel.
# Without it pv_power, and the casa_power derived from it, stay NULL and both
# dashboards show "—" for production and house load.
#
# So a channel that has gone quiet on MQTT is read straight off the device over
# HTTP and fed through the same path as a message. Whenever the notifications
# do work the poller finds the channel fresh and does nothing.
# By mDNS name, not IP: DHCP moved the meter from .182 to .183 (seen
# 2026-10-30) and the poller went silent, leaving PV and house load NULL.
#
# But the name is not reliable either: from 2026-12 the Shelly's mDNS responder
# stopped answering (every lookup a 5 s timeout, while the device answered by
# IP in half a second), and PV went NULL for hours at a time, whenever the
# meter happened not to notify em1:1. So the address is now found by MAC in the
# Pi's ARP table -- always populated, the meter holds an MQTT connection to the
# broker here -- with the last address that answered remembered, and mDNS only
# as the last resort.
SHELLY_HTTP_HOST = "shellyproem50-441d6474e384.local"
SHELLY_HTTP_MAC = "44:1d:64:74:e3:84"
SHELLY_HTTP_INTERVAL = 5             # seconds between checks
SHELLY_HTTP_STALE = 15               # a channel quiet this long is polled
SHELLY_HTTP_TIMEOUT = 3
SHELLY_HTTP_CHANNELS = (1, 0)        # PV first: it is the one that goes quiet

# Live snapshot, rewritten on EVERY clamp message. The energia table stays on
# its one-minute cadence for history, but meteo.py reads this file instead, so
# a change at the meter reaches the remote server in a second or two rather
# than waiting out ENERGY_WRITE_INTERVAL.
ENERGY_LATEST_PATH = "/dev/shm/energy_latest.json"

# Latest reading per clamp: channel -> (monotonic_seconds, payload dict).
energy_latest = {}
energy_last_write = 0.0
energy_start = monotonic()
# handle_energy() runs from the MQTT thread and from the HTTP poller below.
energy_lock = threading.Lock()

# ── Battery (Marstek Venus E) ────────────────────────────────────────────────
BATTERY_WRITE_INTERVAL = 60          # seconds between batteria rows
BATTERY_LATEST_PATH = "/dev/shm/battery_latest.json"
# Sign convention stored and displayed: battery_power > 0 charging, < 0
# discharging. Set to -1 if the source publishes it the other way round.
# It was -1 while the source was the Marstek local API, whose ongrid_power is
# the AC side and reads negative while charging. Since 2026-09-04 the source is
# the pack's own figure over Modbus (register 30001), which reads POSITIVE while
# charging: measured +786 W with state=Charge, 53.96 V x 13.8 A = 745 W DC.
# So: no flip. Do not change this without re-measuring with --check.
BATTERY_POWER_SIGN = 1

# Source field name -> canonical column. Every alias a bridge might publish is
# listed here so the mapping lives in one place; unknown keys are ignored.
BATTERY_ALIASES = {
    "soc": (
        "soc", "bat_soc", "battery_soc", "state_of_charge",
        "battery_state_of_charge", "capacity", "soc_percent",
    ),
    "battery_power": (
        "battery_power", "bat_power", "batpower", "battery_charge_power",
        "charge_power", "p_battery", "power",
    ),
    "ac_power": (
        "ac_power", "p_ac", "inverter_power", "output_power", "ongrid_power",
        "grid_power", "ac_output_power",
    ),
    "battery_voltage": (
        "battery_voltage", "bat_voltage", "vbat", "voltage",
    ),
    "battery_current": (
        "battery_current", "bat_current", "ibat", "current",
    ),
    "temperature": (
        "temperature", "temp", "bat_temp", "battery_temperature",
        "internal_temp", "internal_temperature",
    ),
    # Hottest / coldest cell. Kept apart from `temperature` above (the
    # electronics area, normally much warmer) because these are the figures a
    # temperature alarm should look at, and their spread flags a weak cell.
    "cell_temp_max": (
        "cell_temp_max", "max_cell_temperature", "cell_temperature_max",
        "cell_temp", "max_cell_temp",
    ),
    "cell_temp_min": (
        "cell_temp_min", "min_cell_temperature", "cell_temperature_min",
        "min_cell_temp",
    ),
    "charge_total": (
        "charge_total", "total_charging_energy", "total_charge_energy",
        "charge_energy", "energy_charged",
    ),
    "discharge_total": (
        "discharge_total", "total_discharging_energy", "total_discharge_energy",
        "discharge_energy", "energy_discharged",
    ),
    # The battery's own daily / monthly totals and its BMS cycle counter.
    # Not stored in `batteria` (the local page integrates its own daily kWh):
    # they are here so they reach the snapshot meteo.py forwards.
    "charge_today": ("charge_today", "total_daily_charging_energy"),
    "discharge_today": ("discharge_today", "total_daily_discharging_energy"),
    "charge_month": ("charge_month", "total_monthly_charging_energy"),
    "discharge_month": ("discharge_month", "total_monthly_discharging_energy"),
    "cycle_count": ("cycle_count", "battery_cycle_count", "cycles"),
    # The two MOS sensors, kept apart from `temperature` (the internal
    # reading) so a cooling problem is visible as a divergence between them.
    "temp_mos1": ("temp_mos1", "internal_mos1_temperature", "mos1_temp"),
    "temp_mos2": ("temp_mos2", "internal_mos2_temperature", "mos2_temp"),
    # Cell voltage extremes: their spread is the pack-balance indicator.
    "cell_voltage_max": (
        "cell_voltage_max", "max_cell_voltage", "cell_volt_max",
    ),
    "cell_voltage_min": (
        "cell_voltage_min", "min_cell_voltage", "cell_volt_min",
    ),
    "ac_voltage": ("ac_voltage", "grid_voltage", "voltage_ac"),
    "ac_frequency": ("ac_frequency", "freq", "frequency", "grid_frequency"),
    "mode": ("mode", "work_mode", "workmode", "working_mode"),
    "state": ("state", "status", "device_state", "work_state", "battery_state"),
}

BATTERY_NUMERIC = {
    "soc", "battery_power", "ac_power", "battery_voltage", "battery_current",
    "temperature", "cell_temp_max", "cell_temp_min",
    "temp_mos1", "temp_mos2", "cell_voltage_max", "cell_voltage_min",
    "ac_voltage", "ac_frequency",
    "charge_total", "discharge_total",
    "charge_today", "discharge_today", "charge_month", "discharge_month",
    "cycle_count",
}

# canonical field -> latest value seen. Kept across messages so the per-field
# topics, which arrive one at a time, still produce a complete row.
battery_fields = {}
battery_last_seen = 0.0
battery_last_write = 0.0

# ── Shelly fan relays (Shelly 1 Mini Gen3) ──────────────────────────────────
# Each fan Shelly publishes under its own prefix: the wall switch (input:0) and
# the fan relay (switch:0). The Shelly notifies only on change, so a row is
# written whenever the switch, the relay or the online flag changes, plus a
# heartbeat so a quiet week still shows the device was alive. Each device has
# its own tmpfs file (never flash), pruned to its keep_days.
#   bagno           bathroom fan, a Shelly script drives the relay (bagno.php)
#   ventolaufficio  office fan, relay follows the switch (ventola_ufficio.php)
# The smart plugs with power metering (presa.php) are listed in prese.json.
FAN_HEARTBEAT = 600        # seconds: re-log an unchanged state this often
FAN_PRUNE_INTERVAL = 3600  # seconds between retention passes


def init_db():
    con = sqlite3.connect(DB_PATH)
    con.execute("""
        CREATE TABLE IF NOT EXISTS sensors (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            timestamp  TEXT,
            sensoreId  INTEGER,
            sensorName TEXT,
            temp       REAL,
            pressure   REAL,
            status     TEXT
        )
    """)
    # Office thermostat telemetry, fed by the casa/ufficio/data topic.
    con.execute("""
        CREATE TABLE IF NOT EXISTS ufficio (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            timestamp   TEXT,
            temp        REAL,
            hum         REAL,
            pres        REAL,
            setpoint    REAL,
            heater      TEXT,
            preset      TEXT,
            malfunction INTEGER
        )
    """)
    # Shelly Pro EM-50 readings, fed by the centralino/status/em1:* topics.
    # casa_power is the derived house load (production + grid exchange).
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
    # pv_power_raw was added after the first deploys; older DB files (and the
    # copy meteo.py may have created) lack it.
    cols = {r[1] for r in con.execute("PRAGMA table_info(energia)")}
    if "pv_power_raw" not in cols:
        con.execute("ALTER TABLE energia ADD COLUMN pv_power_raw REAL")
    # Marstek Venus E readings. pv_power / casa_power are copied from the
    # Shelly snapshot at write time so batteria.php can draw the battery
    # against the rest of the plant from a single table.
    con.execute("""
        CREATE TABLE IF NOT EXISTS batteria (
            id              INTEGER PRIMARY KEY AUTOINCREMENT,
            timestamp       TEXT,
            soc             REAL,
            battery_power   REAL,
            ac_power        REAL,
            battery_voltage REAL,
            battery_current REAL,
            temperature     REAL,
            cell_temp_max   REAL,
            cell_temp_min   REAL,
            temp_mos1       REAL,
            temp_mos2       REAL,
            cell_voltage_max REAL,
            cell_voltage_min REAL,
            ac_voltage      REAL,
            ac_frequency    REAL,
            charge_total    REAL,
            discharge_total REAL,
            mode            TEXT,
            state           TEXT,
            pv_power        REAL,
            casa_power      REAL
        )
    """)
    # Columns added after the battery page first shipped; a meteo.db created
    # before them has the table without them. The cell temperatures came with
    # the first version, the rest when the bridge moved to Modbus and could
    # finally read the pack in detail.
    bcols = {r[1] for r in con.execute("PRAGMA table_info(batteria)")}
    for col in ("cell_temp_max", "cell_temp_min", "temp_mos1", "temp_mos2",
                "cell_voltage_max", "cell_voltage_min", "ac_voltage",
                "ac_frequency"):
        if col not in bcols:
            con.execute(f"ALTER TABLE batteria ADD COLUMN {col} REAL")
    con.commit()
    con.close()


def db_store_sensor(payload, timestamp):
    try:
        con = sqlite3.connect(DB_PATH)
        con.execute("""
            INSERT INTO sensors (timestamp, sensoreId, sensorName, temp, pressure, status)
            VALUES (:timestamp, :sensoreId, :sensorName, :temp, :pressure, :status)
        """, {**payload, "timestamp": timestamp})
        con.commit()
        con.close()
    except Exception as e:
        print("DB write error:", e)


def db_store_ufficio(payload, timestamp):
    try:
        con = sqlite3.connect(DB_PATH)
        con.execute("""
            INSERT INTO ufficio (timestamp, temp, hum, pres, setpoint, heater, preset, malfunction)
            VALUES (:timestamp, :temp, :hum, :pres, :setpoint, :heater, :preset, :malfunction)
        """, {
            "timestamp":   timestamp,
            "temp":        payload.get("temp"),
            "hum":         payload.get("hum"),
            "pres":        payload.get("pres"),
            "setpoint":    payload.get("setpoint"),
            "heater":      payload.get("heater"),
            "preset":      payload.get("preset"),
            "malfunction": 1 if payload.get("malfunction") else 0,
        })
        con.commit()
        con.close()
    except Exception as e:
        print("DB write error (ufficio):", e)


def db_store_energy(row):
    try:
        con = sqlite3.connect(DB_PATH)
        con.execute("""
            INSERT INTO energia (
                timestamp, pv_power, pv_power_raw, grid_power, casa_power,
                pv_voltage, pv_current, pv_pf,
                grid_voltage, grid_current, grid_pf, freq
            ) VALUES (
                :timestamp, :pv_power, :pv_power_raw, :grid_power, :casa_power,
                :pv_voltage, :pv_current, :pv_pf,
                :grid_voltage, :grid_current, :grid_pf, :freq
            )
        """, row)
        con.commit()
        con.close()
    except Exception as e:
        print("DB write error (energia):", e)


shelly_good_host = None   # last address that answered


def shelly_arp_ip():
    """The meter's current IPv4 address from the kernel ARP table, or None."""
    try:
        with open("/proc/net/arp") as f:
            next(f, None)  # header
            for line in f:
                cols = line.split()
                # cols: IP, HW type, Flags, HW address, Mask, Device.
                # Flags 0x0 is an incomplete entry, not a live address.
                if (len(cols) >= 4 and cols[3].lower() == SHELLY_HTTP_MAC
                        and cols[2] != "0x0"):
                    return cols[0]
    except OSError:
        pass
    return None


def shelly_hosts():
    """Addresses to try, best first, without duplicates."""
    hosts = []
    for h in (shelly_good_host, shelly_arp_ip(), SHELLY_HTTP_HOST):
        if h and h not in hosts:
            hosts.append(h)
    return hosts


def shelly_em1_status(channel):
    """One clamp read over HTTP, in the same shape the MQTT topic carries."""
    global shelly_good_host
    error = None
    for host in shelly_hosts():
        url = f"http://{host}/rpc/EM1.GetStatus?id={channel}"
        try:
            with urllib.request.urlopen(url, timeout=SHELLY_HTTP_TIMEOUT) as response:
                payload = json.loads(response.read().decode("utf-8"))
        except Exception as e:
            error = e
            if host == shelly_good_host:
                shelly_good_host = None
            continue
        if host != shelly_good_host:
            print(f"[{now()}] Shelly HTTP address: {host}")
            shelly_good_host = host
        if isinstance(payload, dict) and "act_power" in payload:
            return payload
        return None
    raise error if error else OSError("no address for the Shelly")


def shelly_poll_loop():
    """Fill in whatever the meter is not notifying, forever.

    Only channels that have gone quiet are fetched, so this costs one HTTP
    request every SHELLY_HTTP_INTERVAL while em1:1 stays silent and nothing at
    all if the notifications ever start working properly.
    """
    reachable = None
    while True:
        sleep(SHELLY_HTTP_INTERVAL)
        mono = monotonic()
        stale = [ch for ch in SHELLY_HTTP_CHANNELS
                 if ch not in energy_latest
                 or mono - energy_latest[ch][0] > SHELLY_HTTP_STALE]
        if not stale:
            continue

        polled = []
        error = None
        for channel in stale:
            try:
                payload = shelly_em1_status(channel)
            except Exception as e:
                error = e
                break
            if payload is not None:
                handle_energy(channel, payload)
                polled.append(channel)

        # As everywhere else here, only transitions are logged: the meter is
        # polled every few seconds and must not write a line each time.
        if error is not None:
            if reachable is not False:
                print(f"[{now()}] Shelly unreachable at {SHELLY_HTTP_HOST}: {error}")
                reachable = False
        elif polled and reachable is not True:
            print(f"[{now()}] Shelly polled over HTTP for channel(s) "
                  f"{', '.join(f'em1:{c}' for c in polled)} — not notified over MQTT")
            reachable = True


def merge_energy(mono):
    """Current PV + grid figures merged from the two clamp topics.

    Each clamp arrives on its own topic, so the two are combined here. A clamp
    that stopped publishing drops out (ENERGY_MAX_AGE) instead of freezing its
    last value into every subsequent reading. Returns None when neither clamp
    has anything fresh to say.
    """
    def fresh(ch):
        entry = energy_latest.get(ch)
        if not entry or mono - entry[0] > ENERGY_MAX_AGE:
            return {}
        return entry[1]

    pv = fresh(1)
    grid = fresh(0)
    if not pv and not grid:
        return None

    pv_power = pv.get("act_power")
    # Kept unclamped so the alarm rules can tell "no production at all" (the
    # inverter is down: the meter really reads 0) from the noise band that the
    # deadband below flattens to 0 anyway.
    pv_power_raw = pv_power
    # Below the threshold the inverter is not really producing (clamp leakage,
    # standby draw); record a clean 0 W so the series and the derived house
    # load do not carry that noise.
    if pv_power is not None and abs(pv_power) < PV_ZERO_THRESHOLD:
        pv_power = 0.0
    grid_power = grid.get("act_power")
    # House load = what the panels make plus what the grid supplies (a negative
    # grid_power means surplus is being exported, so it subtracts).
    casa_power = (
        pv_power + grid_power
        if pv_power is not None and grid_power is not None
        else None
    )

    return {
        "timestamp":    now(),
        "pv_power":     pv_power,
        "pv_power_raw": pv_power_raw,
        "grid_power":   grid_power,
        "casa_power":   casa_power,
        "pv_voltage":   pv.get("voltage"),
        "pv_current":   pv.get("current"),
        "pv_pf":        pv.get("pf"),
        "grid_voltage": grid.get("voltage"),
        "grid_current": grid.get("current"),
        "grid_pf":      grid.get("pf"),
        "freq":         pv.get("freq", grid.get("freq")),
    }


def write_energy_latest(row):
    """Publish the snapshot to tmpfs for meteo.py, atomically.

    Written via a temp file + rename so meteo.py, which polls this about once a
    second, can never read a half-written file.
    """
    try:
        tmp = ENERGY_LATEST_PATH + ".tmp"
        with open(tmp, "w") as f:
            json.dump(row, f)
        os.replace(tmp, ENERGY_LATEST_PATH)
    except Exception as e:
        print("Energy snapshot write error:", e)


def handle_energy(channel, payload):
    """Buffer one clamp reading, publish it for meteo.py at once, and log it to
    the energia table at most once per ENERGY_WRITE_INTERVAL.

    Two different cadences on purpose: the snapshot has to be immediate so the
    dashboard follows the meter, while the history table only needs a row a
    minute and would otherwise grow by a row every couple of seconds.
    """
    with energy_lock:
        _handle_energy(channel, payload)


def _handle_energy(channel, payload):
    global energy_last_write

    mono = monotonic()
    energy_latest[channel] = (mono, payload)

    row = merge_energy(mono)
    if row is None:
        return

    # Immediate: this is what meteo.py picks up on its next loop.
    write_energy_latest(row)

    if mono - energy_last_write < ENERGY_WRITE_INTERVAL:
        return

    # Right after startup only one clamp may have reported yet; hold off briefly
    # so the first row carries both. Past the grace period a silent clamp is
    # recorded as NULL instead of blocking the log.
    if len(energy_latest) < 2 and mono - energy_start < ENERGY_STARTUP_GRACE:
        return

    energy_last_write = mono
    db_store_energy(row)
    print(f"[{row['timestamp']}] Energy stored to DB "
          f"(pv={row['pv_power']}, grid={row['grid_power']}, casa={row['casa_power']})")


def db_store_battery(row):
    try:
        con = sqlite3.connect(DB_PATH)
        con.execute("""
            INSERT INTO batteria (
                timestamp, soc, battery_power, ac_power,
                battery_voltage, battery_current, temperature,
                cell_temp_max, cell_temp_min, temp_mos1, temp_mos2,
                cell_voltage_max, cell_voltage_min, ac_voltage, ac_frequency,
                charge_total, discharge_total, mode, state,
                pv_power, casa_power
            ) VALUES (
                :timestamp, :soc, :battery_power, :ac_power,
                :battery_voltage, :battery_current, :temperature,
                :cell_temp_max, :cell_temp_min, :temp_mos1, :temp_mos2,
                :cell_voltage_max, :cell_voltage_min, :ac_voltage, :ac_frequency,
                :charge_total, :discharge_total, :mode, :state,
                :pv_power, :casa_power
            )
        """, row)
        con.commit()
        con.close()
    except Exception as e:
        print("DB write error (batteria):", e)


def battery_canonical(name):
    """Canonical column for one published field name, or None if unknown."""
    key = str(name).strip().lower().replace("-", "_").replace(" ", "_")
    for canon, aliases in BATTERY_ALIASES.items():
        if key == canon or key in aliases:
            return canon
    return None


def battery_value(canon, value):
    """Coerce one published value; None means "unusable, keep the old one"."""
    if isinstance(value, dict):
        # Bridges that wrap the reading, e.g. {"value": 71, "unit": "%"}.
        value = value.get("value", value.get("state"))
    if value is None:
        return None
    if canon in BATTERY_NUMERIC:
        try:
            return float(value)
        except (TypeError, ValueError):
            return None
    return str(value)


def battery_merge(payload):
    """Fold a payload (or a single scalar under its topic leaf) into the
    running field set. Returns True when something usable was found."""
    got = False
    for name, raw in payload.items():
        canon = battery_canonical(name)
        if canon is None:
            continue
        val = battery_value(canon, raw)
        if val is None:
            continue
        if canon == "battery_power":
            val *= BATTERY_POWER_SIGN
        battery_fields[canon] = val
        got = True
    return got


def battery_row():
    """Current battery figures as a `batteria` row, with the live PV / house
    load from the Shelly snapshot alongside them."""
    row = {"timestamp": now()}
    for canon in BATTERY_ALIASES:
        row[canon] = battery_fields.get(canon)

    energy = merge_energy(monotonic()) or {}
    row["pv_power"] = energy.get("pv_power")
    row["casa_power"] = energy.get("casa_power")
    return row


def write_battery_latest(row):
    """Publish the snapshot to tmpfs for batteria.php, atomically (temp file +
    rename), so a reader never sees a half-written file."""
    try:
        tmp = BATTERY_LATEST_PATH + ".tmp"
        with open(tmp, "w") as f:
            json.dump(row, f)
        os.replace(tmp, BATTERY_LATEST_PATH)
    except Exception as e:
        print("Battery snapshot write error:", e)


def handle_battery(payload):
    """Same two cadences as the energy meter: the snapshot is rewritten on
    every message so the dashboard follows the device, the batteria table gets
    one row per BATTERY_WRITE_INTERVAL."""
    global battery_last_write, battery_last_seen

    if not battery_merge(payload):
        return

    mono = monotonic()
    battery_last_seen = mono
    row = battery_row()
    write_battery_latest(row)

    if mono - battery_last_write < BATTERY_WRITE_INTERVAL:
        return

    battery_last_write = mono
    db_store_battery(row)
    print(f"[{row['timestamp']}] Battery stored to DB "
          f"(soc={row['soc']}, power={row['battery_power']})")


class FanLog:
    """Change log of one fan Shelly: topics <prefix>/#, rows in <table> of
    <db_path> (ts unix seconds UTC; input / output / online 0, 1 or NULL)."""

    def __init__(self, prefix, db_path, table, keep_days, label):
        self.prefix = prefix
        self.topic = prefix + "/#"
        self.db_path = db_path
        self.table = table
        self.keep_days = keep_days
        self.label = label
        # input / output / online are True/False/None (unknown).
        self.state = {"input": None, "output": None, "online": None}
        self.last_write = 0.0
        self.last_prune = 0.0
        self.lock = threading.Lock()

    def init_db(self):
        con = sqlite3.connect(self.db_path)
        con.execute(f"""
            CREATE TABLE IF NOT EXISTS {self.table} (
                ts     INTEGER NOT NULL,
                input  INTEGER,
                output INTEGER,
                online INTEGER,
                temp   REAL
            )
        """)
        con.execute(f"CREATE INDEX IF NOT EXISTS {self.table}_ts ON {self.table}(ts)")
        con.commit()
        # Carry the switch / relay state across a receiver restart: the Shelly
        # sends them only on change, so without this they stay unknown (a blank
        # lane on the page) until the next flip. online is left to the retained
        # <prefix>/online message that arrives on subscribe.
        for col in ("input", "output"):
            last = con.execute(f"SELECT {col} FROM {self.table} WHERE {col} IS NOT NULL "
                               "ORDER BY ts DESC LIMIT 1").fetchone()
            if last:
                self.state[col] = bool(last[0])
        con.close()

    def handle(self, topic, raw):
        """Fold one <prefix>/* message into the state and log it if anything
        changed (or the heartbeat is due)."""
        leaf = topic[len(self.prefix) + 1:]
        upd = {}
        temp = None
        if leaf == "online":
            b = fan_bool(raw)
            if b is not None:
                upd["online"] = b
        else:
            try:
                payload = json.loads(raw)
            except json.JSONDecodeError:
                return
            if not isinstance(payload, dict):
                return
            if leaf == "status/switch:0":
                sw, inp = payload, None
            elif leaf == "status/input:0":
                sw, inp = None, payload
            elif leaf == "events/rpc" and payload.get("method") == "NotifyStatus":
                params = payload.get("params") or {}
                sw, inp = params.get("switch:0"), params.get("input:0")
            elif leaf == "pi/rpc" and isinstance(payload.get("result"), dict):
                # Answer to the Shelly.GetStatus asked in request_status().
                res = payload["result"]
                sw, inp = res.get("switch:0"), res.get("input:0")
            else:
                return
            if isinstance(sw, dict):
                if isinstance(sw.get("output"), bool):
                    upd["output"] = sw["output"]
                t = (sw.get("temperature") or {}).get("tC")
                if isinstance(t, (int, float)):
                    temp = float(t)
            if isinstance(inp, dict) and isinstance(inp.get("state"), bool):
                upd["input"] = inp["state"]
            # Any status message means the device is connected.
            if upd:
                upd["online"] = True
        if not upd and temp is None:
            return
        self.log(upd, temp)

    def request_status(self, client):
        """Ask the Shelly for its full status over MQTT RPC. It notifies only
        on change, so without this a fresh log stays unknown until the switch
        is next flipped. The answer comes back on <prefix>/pi/rpc."""
        client.publish(self.prefix + "/rpc", json.dumps(
            {"id": 1, "src": self.prefix + "/pi", "method": "Shelly.GetStatus"}))

    def log(self, upd, temp=None):
        """Apply `upd` to the state and write a row if it changed something or
        the heartbeat is due. Called with {} by fan_heartbeat_loop, so an idle
        Shelly (it notifies only on change, and nothing at all while offline)
        still gets a row every FAN_HEARTBEAT: a gap in the log then means the
        receiver itself was down, which the page shades as "no data"."""
        with self.lock:
            changed = any(self.state.get(k) != v for k, v in upd.items())
            self.state.update(upd)
            mono = monotonic()
            if not changed and mono - self.last_write < FAN_HEARTBEAT:
                return
            if all(v is None for v in self.state.values()):
                return
            self.last_write = mono
            row = {k: (None if v is None else int(v)) for k, v in self.state.items()}
            row["ts"] = int(datetime.datetime.now(datetime.timezone.utc).timestamp())
            row["temp"] = temp
            try:
                con = sqlite3.connect(self.db_path)
                con.execute(f"INSERT INTO {self.table} (ts, input, output, online, temp) "
                            "VALUES (:ts, :input, :output, :online, :temp)", row)
                if mono - self.last_prune > FAN_PRUNE_INTERVAL or self.last_prune == 0.0:
                    self.last_prune = mono
                    con.execute(f"DELETE FROM {self.table} WHERE ts < ?",
                                (row["ts"] - self.keep_days * 86400,))
                con.commit()
                con.close()
            except Exception as e:
                print(f"DB write error ({self.prefix}):", e)
                return
        if changed:
            print(f"[{now()}] {self.label}: input={row['input']} output={row['output']} "
                  f"online={row['online']}")


class PlugLog(FanLog):
    """Measurement log of a Shelly smart plug (presa.php): relay, power and the
    plug's own energy counter. Same topics and housekeeping as FanLog, but the
    power moves all the time, so a row is written when the relay or the
    connection changes, when the power moves appreciably, or on the heartbeat."""

    HEARTBEAT = 300      # seconds; presa.php's GAP must stay well above this
    MIN_INTERVAL = 10    # seconds between two rows caused by power alone

    def __init__(self, prefix, db_path, table, keep_days, label):
        super().__init__(prefix, db_path, table, keep_days, label)
        self.state = {"output": None, "online": None}
        self.meas = {"power": None, "voltage": None, "current": None,
                     "energy": None, "temp": None}
        self.logged_power = None

    def init_db(self):
        # energy is the plug's lifetime counter in Wh, power in W.
        con = sqlite3.connect(self.db_path)
        con.execute(f"""
            CREATE TABLE IF NOT EXISTS {self.table} (
                ts      INTEGER NOT NULL,
                output  INTEGER,
                online  INTEGER,
                power   REAL,
                voltage REAL,
                current REAL,
                energy  REAL,
                temp    REAL
            )
        """)
        con.execute(f"CREATE INDEX IF NOT EXISTS {self.table}_ts ON {self.table}(ts)")
        con.commit()
        con.close()

    def handle(self, topic, raw):
        leaf = topic[len(self.prefix) + 1:]
        if leaf == "online":
            b = fan_bool(raw)
            if b is not None:
                self.log({"online": b})
            return
        try:
            payload = json.loads(raw)
        except json.JSONDecodeError:
            return
        if not isinstance(payload, dict):
            return
        if leaf == "status/switch:0":
            sw = payload
        elif leaf == "events/rpc" and payload.get("method") == "NotifyStatus":
            sw = (payload.get("params") or {}).get("switch:0")
        elif leaf == "pi/rpc" and isinstance(payload.get("result"), dict):
            sw = payload["result"].get("switch:0")
        else:
            return
        if not isinstance(sw, dict):
            return
        # A notification carries only the fields that changed.
        meas = {
            "power": sw.get("apower"),
            "voltage": sw.get("voltage"),
            "current": sw.get("current"),
            "energy": (sw.get("aenergy") or {}).get("total"),
            "temp": (sw.get("temperature") or {}).get("tC"),
        }
        upd = {"online": True}
        if isinstance(sw.get("output"), bool):
            upd["output"] = sw["output"]
        self.log(upd, {k: float(v) for k, v in meas.items()
                       if isinstance(v, (int, float))})

    def log(self, upd, meas=None):
        with self.lock:
            changed = any(self.state.get(k) != v for k, v in upd.items())
            self.state.update(upd)
            self.meas.update(meas or {})
            if all(v is None for v in self.state.values()):
                return
            mono = monotonic()
            age = mono - self.last_write
            power, old = self.meas["power"], self.logged_power
            moved = power is not None and (
                old is None or abs(power - old) >= max(2.0, 0.05 * old))
            if not (changed or (moved and age >= self.MIN_INTERVAL)
                    or age >= self.HEARTBEAT):
                return
            self.last_write = mono
            self.logged_power = power
            row = {k: (None if v is None else int(v)) for k, v in self.state.items()}
            # Offline: the last measurements are no longer true.
            offline = self.state["online"] is False
            row.update({k: (None if offline else v) for k, v in self.meas.items()})
            row["ts"] = int(datetime.datetime.now(datetime.timezone.utc).timestamp())
            try:
                con = sqlite3.connect(self.db_path)
                con.execute(f"INSERT INTO {self.table} "
                            "(ts, output, online, power, voltage, current, energy, temp) VALUES "
                            "(:ts, :output, :online, :power, :voltage, :current, :energy, :temp)", row)
                if mono - self.last_prune > FAN_PRUNE_INTERVAL or self.last_prune == 0.0:
                    self.last_prune = mono
                    con.execute(f"DELETE FROM {self.table} WHERE ts < ?",
                                (row["ts"] - self.keep_days * 86400,))
                con.commit()
                con.close()
            except Exception as e:
                print(f"DB write error ({self.prefix}):", e)
                return
        if changed:
            print(f"[{now()}] {self.label}: output={row['output']} online={row['online']} "
                  f"power={row['power']}")


def plug_logs():
    """One log per plug of prese.json: /dev/shm/presa_<key>.db."""
    path = os.path.join(os.path.dirname(os.path.abspath(__file__)), "prese.json")
    try:
        with open(path, encoding="utf-8") as f:
            return [PlugLog(p["topic"], f"/dev/shm/presa_{key}.db", "presa", 31, "Presa " + p["nome"])
                    for key, p in json.load(f).items()]
    except (OSError, ValueError, KeyError, TypeError, AttributeError) as e:
        print("prese.json not usable, no plug is logged:", e)   # the rest must run
        return []


FAN_LOGS = [
    FanLog("bagno", "/dev/shm/bagno.db", "bagno", 7, "Bagno"),
    FanLog("ventolaufficio", "/dev/shm/ventolaufficio.db", "ventola", 31, "Ventola ufficio"),
] + plug_logs()


def fan_bool(v):
    if isinstance(v, bool):
        return v
    if isinstance(v, str):
        s = v.strip().lower()
        if s in ("true", "on", "1"):
            return True
        if s in ("false", "off", "0"):
            return False
    return None


def fan_heartbeat_loop():
    while True:
        sleep(30)
        for f in FAN_LOGS:
            try:
                f.log({})
            except Exception as e:
                print(f"{f.label} heartbeat error:", e)


def on_connect(client, userdata, flags, reason_code, properties):
    if reason_code == 0:
        print(f"[{now()}] Connected to MQTT broker {MQTT_HOST}:{MQTT_PORT}")
        client.subscribe(MQTT_TOPIC)
        client.subscribe(MQTT_TOPIC_UFFICIO)
        client.subscribe(MQTT_TOPIC_EM_PV)
        client.subscribe(MQTT_TOPIC_EM_GRID)
        client.subscribe(MQTT_TOPIC_BATTERY)
        client.subscribe(MQTT_TOPIC_BATTERY_FIELDS)
        for f in FAN_LOGS:
            client.subscribe(f.topic)
            f.request_status(client)
        print(f"[{now()}] Subscribed to topics: {MQTT_TOPIC}, {MQTT_TOPIC_UFFICIO}, "
              f"{MQTT_TOPIC_EM_PV}, {MQTT_TOPIC_EM_GRID}, "
              f"{MQTT_TOPIC_BATTERY}, {MQTT_TOPIC_BATTERY_FIELDS}, "
              + ", ".join(f.topic for f in FAN_LOGS))
    else:
        print(f"[{now()}] Connection failed, reason code: {reason_code}")


def on_disconnect(client, userdata, flags, reason_code, properties):
    print(f"[{now()}] Disconnected, reason code: {reason_code}")


def topic_matches(topic, pattern):
    """MQTT single-level (+) / multi-level (#) wildcard match."""
    t = topic.split("/")
    p = pattern.split("/")
    for i, part in enumerate(p):
        if part == "#":
            return True
        if i >= len(t) or (part != "+" and part != t[i]):
            return False
    return len(t) == len(p)


def on_message(client, userdata, msg):
    timestamp = now()
    for f in FAN_LOGS:
        if topic_matches(msg.topic, f.topic):
            try:
                f.handle(msg.topic, msg.payload.decode("utf-8", errors="replace"))
            except Exception as e:
                print(f"{f.label} handler error:", e)
            return
    # Energy and battery messages arrive every couple of seconds, so they are
    # handled quietly (their handlers log only the row actually stored) and the
    # journal stays readable for the sensor topics.
    is_energy = msg.topic in (MQTT_TOPIC_EM_PV, MQTT_TOPIC_EM_GRID)
    is_battery = (msg.topic == MQTT_TOPIC_BATTERY
                  or topic_matches(msg.topic, MQTT_TOPIC_BATTERY_FIELDS))
    if not is_energy and not is_battery:
        print(f"\n[{timestamp}] Message on topic: {msg.topic}")
    try:
        raw = msg.payload.decode("utf-8")
        try:
            payload = json.loads(raw)
        except json.JSONDecodeError:
            if not is_battery:
                raise
            # Per-field topics usually carry a bare scalar ("71", "ON"), which
            # is not JSON: the topic leaf names the field.
            payload = raw
        if is_battery:
            # A per-field topic gives one value, keyed by its leaf; a JSON
            # object gives several at once.
            if not isinstance(payload, dict):
                payload = {msg.topic.rsplit("/", 1)[-1]: payload}
            handle_battery(payload)
            return
        if is_energy:
            channel = 1 if msg.topic == MQTT_TOPIC_EM_PV else 0
            handle_energy(channel, payload)
            return
        print(json.dumps(payload, indent=2))
        if msg.topic == MQTT_TOPIC_UFFICIO:
            db_store_ufficio(payload, timestamp)
            print(f"[{timestamp}] Office data stored to DB "
                  f"(temp={payload.get('temp')}, heater={payload.get('heater')})")
        elif IN_SENSOR_KEYS.issubset(payload.keys()):
            db_store_sensor(payload, timestamp)
            print(f"[{timestamp}] Sensor data stored to DB (sensoreId={payload['sensoreId']})")
    except json.JSONDecodeError:
        print("Raw payload:", msg.payload.decode("utf-8", errors="replace"))


def now():
    return datetime.datetime.utcnow().strftime("%Y-%m-%dT%H:%M:%SZ")


def main():
    client = mqtt.Client(mqtt.CallbackAPIVersion.VERSION2)
    client.username_pw_set(MQTT_USER, MQTT_PASSWORD)
    client.on_connect = on_connect
    client.on_disconnect = on_disconnect
    client.on_message = on_message

    init_db()
    for f in FAN_LOGS:
        f.init_db()
    threading.Thread(target=shelly_poll_loop, daemon=True).start()
    threading.Thread(target=fan_heartbeat_loop, daemon=True).start()
    print(f"[{now()}] Connecting to {MQTT_HOST}:{MQTT_PORT}...")
    client.connect(MQTT_HOST, MQTT_PORT, keepalive=60)
    client.loop_forever()


if __name__ == "__main__":
    main()
