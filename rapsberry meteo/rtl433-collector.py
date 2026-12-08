#!/usr/bin/env python3
"""Run rtl_433 and keep a table of every 433 MHz device heard.

State is written atomically to /run/rtl433/devices.json (RAM: it changes up to
once a second), which /var/www/html/radioscan.php and meteo.py read. A copy goes
to /var/lib/rtl433/devices.json on the SD card every PERSIST_INTERVAL and at
stop, so the device history survives a reboot without wearing the card.
"""
import json
import os
import signal
import subprocess
import sys
import threading
import time
from collections import deque

RUN_DIR = os.environ.get("RUNTIME_DIRECTORY", "/run/rtl433")    # tmpfs
STATE_DIR = os.environ.get("STATE_DIRECTORY", "/var/lib/rtl433")  # SD card
STATE_FILE = os.path.join(RUN_DIR, "devices.json")
PERSIST_FILE = os.path.join(STATE_DIR, "devices.json")
FREQ = os.environ.get("RTL433_FREQ", "433.92M")   # one or more, space separated
HOP = os.environ.get("RTL433_HOP", "30")           # seconds per frequency when several
RATE = os.environ.get("RTL433_RATE", "")           # sample rate, e.g. 1024k; empty = default
GAIN = os.environ.get("RTL433_GAIN", "")          # empty = automatic gain
WRITE_INTERVAL = 1.0                               # seconds between state writes
HEARTBEAT = 10.0                                   # write at least this often
PERSIST_INTERVAL = 1800.0                          # seconds between copies to the SD card
MAX_EVENTS = 100

# Fields that identify a device (others are readings / metadata).
KEY_FIELDS = ("model", "subtype", "id", "channel", "house_id", "address", "unit")
META_FIELDS = {"time", "model", "mic", "mod", "freq", "freq1", "freq2",
               "rssi", "snr", "noise", "protocol"}

devices = {}
events = deque(maxlen=MAX_EVENTS)
hop_info = {"freqs": [], "t0": 0.0, "hop": 1.0}  # set when hopping between frequencies
started = time.time()


def load_state():
    # The RAM copy is newer when only the service restarted; after a reboot
    # only the SD copy is left.
    for path in (STATE_FILE, PERSIST_FILE):
        try:
            with open(path) as f:
                data = json.load(f)
        except (OSError, ValueError):
            continue
        devices.update(data.get("devices", {}))
        events.extend(data.get("events", [])[-MAX_EVENTS:])
        return


def write_state(status, path=STATE_FILE):
    data = {
        "updated": time.time(),
        "started": started,
        "status": status,
        "frequency": FREQ,
        "devices": devices,
        "events": list(events),
    }
    tmp = path + ".tmp"
    with open(tmp, "w") as f:
        json.dump(data, f, separators=(",", ":"))
    os.chmod(tmp, 0o644)
    os.replace(tmp, path)


def persist_state(status):
    try:
        write_state(status, PERSIST_FILE)
    except OSError as e:  # SD read-only or full: the RAM copy still works
        print(f"persist failed: {e}", file=sys.stderr)


def device_key(msg):
    return "|".join(f"{k}={msg[k]}" for k in KEY_FIELDS if k in msg)


def handle(msg, now):
    if "model" not in msg:
        return
    key = device_key(msg)
    readings = {k: v for k, v in msg.items() if k not in META_FIELDS and k not in KEY_FIELDS}
    signal_info = {k: msg[k] for k in ("rssi", "snr", "noise", "freq", "mod", "protocol", "mic") if k in msg}
    if "freq" not in signal_info and "freq1" in msg:
        signal_info["freq"] = msg["freq1"]
    if hop_info["freqs"]:
        # rtl_433 does not say which hop a packet came from; estimate it from the
        # time since start (it tunes to the first frequency at start).
        slot = int((now - hop_info["t0"]) / hop_info["hop"]) % len(hop_info["freqs"])
        signal_info["band"] = hop_info["freqs"][slot]
    dev = devices.get(key)
    if dev is None:
        dev = devices[key] = {
            "ident": {k: msg[k] for k in KEY_FIELDS if k in msg},
            "first_seen": now,
            "count": 0,
        }
    dev["last_seen"] = now
    dev["count"] += 1
    dev["readings"] = readings
    dev["signal"] = signal_info
    events.append({"t": now, "key": key, "model": msg["model"],
                   "readings": readings, "rssi": msg.get("rssi")})


def main():
    os.makedirs(RUN_DIR, exist_ok=True)
    os.makedirs(STATE_DIR, exist_ok=True)
    load_state()
    freqs = FREQ.split()
    cmd = ["rtl_433"]
    for f in freqs:
        cmd += ["-f", f]
    if len(freqs) > 1:
        cmd += ["-H", HOP]
    # Sample rate override (rtl_433 default is 250k). 1024k is what rtl_433
    # suggests for 868 MHz FSK, but at stazionemeteo it stopped every 433 MHz
    # decode, so it is only used when asked for.
    if RATE:
        cmd += ["-s", RATE]
    cmd += ["-M", "level", "-M", "protocol", "-F", "json"]
    if GAIN:
        cmd += ["-g", GAIN]
    write_state("starting")
    proc = subprocess.Popen(cmd, stdout=subprocess.PIPE, stderr=sys.stderr, text=True, bufsize=1)
    if len(freqs) > 1:
        hop_info.update(freqs=freqs, t0=time.time(), hop=float(HOP))

    stopping = {"flag": False}

    def stop(*_):
        stopping["flag"] = True
        proc.terminate()
    signal.signal(signal.SIGTERM, stop)
    signal.signal(signal.SIGINT, stop)

    lock = threading.Lock()
    flags = {"dirty": False}

    def reader():
        for line in proc.stdout:
            try:
                msg = json.loads(line)
            except ValueError:
                continue
            with lock:
                handle(msg, time.time())
                flags["dirty"] = True

    t = threading.Thread(target=reader, daemon=True)
    t.start()
    last_write = 0.0
    last_persist = time.time()
    while t.is_alive():
        t.join(WRITE_INTERVAL)
        now = time.time()
        with lock:
            if flags["dirty"] or now - last_write >= HEARTBEAT:
                write_state("running")
                last_write, flags["dirty"] = now, False
            if now - last_persist >= PERSIST_INTERVAL:
                persist_state("running")
                last_persist = now
    rc = proc.wait()
    if stopping["flag"]:
        write_state("stopped")
        persist_state("stopped")
        sys.exit(0)  # asked to stop (systemctl stop/restart): not a failure
    write_state(f"stopped (rtl_433 exit {rc})")
    persist_state(f"stopped (rtl_433 exit {rc})")
    sys.exit(rc or 1)  # rtl_433 died on its own: non-zero so systemd restarts us


if __name__ == "__main__":
    main()
