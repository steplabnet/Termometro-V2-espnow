#!/usr/bin/env python3
"""Bagno fan: forced run on interior humidity (hysteresis), in the background.

Every LOOP seconds, read the latest interior humidity (hMobile, logged once a
minute by meteo.py into /dev/shm/meteo.db). When it reaches h_max the fan is
switched on and kept on until it falls to h_min; bagno.php sets the
thresholds (bagno_hum.json) and shows the state this writes (STATE_PATH).

The fan is always switched on with toggle_after (ON_SPAN) and the timer is
renewed every RENEW while the forced run lasts: if this service or the Pi dies,
the Shelly turns the fan off by itself within ON_SPAN.

The Shelly script ("Inverno") adopts an external Switch.Set as its own
state, so it does not fight the forced run; its 50-min-per-hour limit can
still cut the relay, and then this waits PAUSE before switching it on again.
At the end the fan is switched off only if the wall switch is off: with the
switch on, the script owns the fan.

It acts only on a fan that is off: with the relay already on (wall switch,
the script's own cycles, a manual command) a forced run does not start, and
waits for the relay to go off with the humidity still high.

Pressing "Spegni" on bagno.php writes CMD_PATH: the current forced run ends
and no new one starts until the humidity has gone back under h_max.
"""
import json
import os
import sqlite3
import time
import urllib.request

CFG_PATH = "/var/www/html/bagno_hum.json"     # written by bagno.php (SD, changes rarely)
CMD_PATH = "/dev/shm/bagno_hum_cmd.json"       # bagno.php: {"cancel_at": ts}
STATE_PATH = "/dev/shm/bagno_hum_state.json"   # read by bagno.php
METEO_DB = "/dev/shm/meteo.db"
BAGNO_DB = "/dev/shm/bagno.db"                 # relay state, from mqtt_receiver.py
MAC = "4c:11:ae:1d:ca:98"
HOST = "shelly1minig3-4c11ae1dca98.local"

LOOP = 30            # s between checks
FRESH = 300          # s: a humidity reading older than this is not used
STALE_END = 900      # s without a reading during a forced run: end it
ON_SPAN = 900        # s: toggle_after sent with every "on"
RENEW = 300          # s between toggle_after renewals while on
PAUSE = 600          # s off (cut by the script's limit) before switching on again
COOLDOWN = 3600      # s after a run cut by max_min before another may start
OFF_RETRIES = 10     # tries to switch off at the end (then toggle_after does it)

DEFAULT_CFG = {"enabled": False, "h_max": 75, "h_min": 65, "max_min": 180}


def log(msg):
    print(msg, flush=True)


def load_json(path, default):
    try:
        with open(path) as f:
            v = json.load(f)
        return v if isinstance(v, dict) else default
    except (OSError, ValueError):
        return default


def load_cfg():
    c = dict(DEFAULT_CFG)
    c.update(load_json(CFG_PATH, {}))
    try:
        c["h_max"], c["h_min"], c["max_min"] = int(c["h_max"]), int(c["h_min"]), int(c["max_min"])
    except (TypeError, ValueError):
        return dict(DEFAULT_CFG)
    if not (30 <= c["h_min"] < c["h_max"] <= 95):
        c["enabled"] = False
    c["enabled"] = bool(c["enabled"])
    return c


def humidity():
    """(hMobile, unix ts) of the newest valid reading, or (None, None)."""
    try:
        con = sqlite3.connect(f"file:{METEO_DB}?mode=ro", uri=True, timeout=5)
        try:
            r = con.execute("SELECT CAST(strftime('%s', timestamp) AS INTEGER), hMobile FROM meteo "
                            "WHERE hMobile >= 0 ORDER BY id DESC LIMIT 1").fetchone()
        finally:
            con.close()
    except sqlite3.Error as e:
        log(f"meteo.db: {e}")
        return None, None
    return (float(r[1]), int(r[0])) if r else (None, None)


def relay_logged_on():
    """Last relay state logged from MQTT: True/False, None if unknown or offline."""
    try:
        con = sqlite3.connect(f"file:{BAGNO_DB}?mode=ro", uri=True, timeout=5)
        try:
            r = con.execute("SELECT output, online FROM bagno WHERE output IS NOT NULL "
                            "ORDER BY ts DESC LIMIT 1").fetchone()
        finally:
            con.close()
    except sqlite3.Error:
        return None
    return None if r is None or r[1] == 0 else bool(r[0])


def shelly_host():
    try:
        with open("/proc/net/arp") as f:
            for line in f:
                p = line.split()
                if len(p) > 3 and p[3].lower() == MAC and p[2] != "0x0":
                    return p[0]
    except OSError:
        pass
    return HOST


def rpc(method, params):
    body = json.dumps({"id": 1, "method": method, "params": params}).encode()
    req = urllib.request.Request(f"http://{shelly_host()}/rpc", data=body,
                                 headers={"Content-Type": "application/json"})
    try:
        with urllib.request.urlopen(req, timeout=5) as r:
            j = json.load(r)
    except (OSError, ValueError) as e:
        log(f"{method}: {e}")
        return None
    if "result" not in j:
        log(f"{method}: {j.get('error')}")
        return None
    return j["result"]


class Ctl:
    def __init__(self):
        self.forced = False
        self.since = None          # forced run start
        self.blocked = False       # cancelled from the page: wait for hum < h_max
        self.cool_until = 0
        self.last_renew = 0
        self.off_since = None      # relay seen off during the run
        self.pending_off = 0       # switch-off tries left
        self.cancel_seen = load_json(CMD_PATH, {}).get("cancel_at", 0)
        self.events = []
        self.status = ""

    def event(self, msg):
        log(msg)
        self.events = ([{"ts": int(time.time()), "msg": msg}] + self.events)[:20]

    def turn_on(self):
        return rpc("Switch.Set", {"id": 0, "on": True, "toggle_after": ON_SPAN}) is not None

    def start(self, hum, cfg):
        """Start a forced run; None if started, else why not (for the status)."""
        # Only a fan that is off: the MQTT log first (no Shelly call while the
        # relay is on), then the Shelly itself right before switching.
        busy = "Ventola già accesa: non interviene"
        if relay_logged_on():
            return busy
        st = rpc("Switch.GetStatus", {"id": 0})
        if st is None:
            return "Shelly non raggiungibile, riprovo"
        if st.get("output"):
            return busy
        if not self.turn_on():
            return "Shelly non raggiungibile, riprovo"
        self.forced, self.since, self.off_since = True, time.time(), None
        self.last_renew, self.pending_off = time.time(), 0
        self.event(f"Avvio forzato: umidità {hum:.0f}% ≥ {cfg['h_max']}%")
        return None

    def end(self, why, switch_off=True):
        self.forced, self.since, self.off_since = False, None, None
        self.event(f"Fine avvio forzato: {why}")
        self.pending_off = OFF_RETRIES if switch_off else 0

    def try_off(self):
        """Switch the fan off unless the wall switch is on (the script owns it then)."""
        inp = rpc("Input.GetStatus", {"id": 0})
        if inp is None:
            self.pending_off -= 1
            return
        self.pending_off = 0
        if inp.get("state"):
            log("wall switch on: fan left to the script")
            return
        st = rpc("Switch.GetStatus", {"id": 0})
        if st and st.get("output") and rpc("Switch.Set", {"id": 0, "on": False}) is None:
            self.pending_off = OFF_RETRIES // 2

    def keep_on(self):
        """During the run: renew toggle_after while on; switch on again after PAUSE off."""
        now = time.time()
        if now - self.last_renew < (RENEW if self.off_since is None else LOOP):
            return
        st = rpc("Switch.GetStatus", {"id": 0})
        if st is None:
            return
        if st.get("output"):
            self.off_since = None
            if self.turn_on():
                self.last_renew = now
            return
        if self.off_since is None:
            self.off_since = now
            log("relay off during the forced run (script limit?): waiting")
        elif now - self.off_since >= PAUSE and self.turn_on():
            self.off_since, self.last_renew = None, now
            self.event("Ventola riaccesa dopo la pausa")

    def step(self):
        cfg = load_cfg()
        now = time.time()
        hum, ts = humidity()
        age = None if ts is None else now - ts

        cancel = load_json(CMD_PATH, {}).get("cancel_at", 0)
        if isinstance(cancel, (int, float)) and cancel > self.cancel_seen:
            self.cancel_seen = cancel
            if self.forced:
                self.end("spenta a mano dalla pagina", switch_off=False)
                self.blocked = True

        if not cfg["enabled"]:
            if self.forced:
                self.end("controllo disabilitato")
            self.blocked, self.cool_until = False, 0
            self.status = "Disabilitato"
        elif age is None or age > FRESH:
            self.status = "Umidità non ricevuta"
            if self.forced and (age is None or age > STALE_END):
                self.end("sensore di umidità assente")
        else:
            if self.blocked and hum < cfg["h_max"]:
                self.blocked = False
            why = None
            if self.forced:
                if hum <= cfg["h_min"]:
                    self.end(f"umidità {hum:.0f}% ≤ {cfg['h_min']}%")
                elif now - self.since >= cfg["max_min"] * 60:
                    self.end(f"durata massima {cfg['max_min']} min, pausa {COOLDOWN // 60} min")
                    self.cool_until = now + COOLDOWN
                else:
                    self.keep_on()
            elif hum >= cfg["h_max"] and not self.blocked and now >= self.cool_until:
                why = self.start(hum, cfg)
            if self.forced:
                self.status = "In corso" if self.off_since is None else "In pausa (limite dello script)"
            elif self.blocked:
                self.status = f"Sospeso a mano fino a umidità < {cfg['h_max']}%"
            elif now < self.cool_until:
                self.status = "Pausa dopo la durata massima"
            else:
                self.status = why or "In attesa"

        if self.pending_off > 0 and not self.forced:
            self.try_off()

        state = {
            "ts": int(now), "status": self.status, "forced": self.forced,
            "since": None if self.since is None else int(self.since),
            "cool_until": int(self.cool_until) if now < self.cool_until else None,
            "hum": hum, "hum_ts": ts, "events": self.events,
        }
        tmp = STATE_PATH + ".tmp"
        with open(tmp, "w") as f:
            json.dump(state, f)
        os.chmod(tmp, 0o644)
        os.replace(tmp, STATE_PATH)


def main():
    ctl = Ctl()
    log("bagno_humidity started")
    while True:
        try:
            ctl.step()
        except Exception as e:      # keep running: the next loop may succeed
            log(f"step failed: {e!r}")
        time.sleep(LOOP)


if __name__ == "__main__":
    main()
