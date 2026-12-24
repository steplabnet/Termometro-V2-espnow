#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""Bridge between the Pi's fan and smart plug pages and their remote views on cesana.

The Pi stays in charge: the Shellys are reached only from the local network,
through the local pages. This script lets the remote ventole.php see and drive
them, over the same public broker crono_remote.py uses:

  casa/ventole/req        remote page -> Pi: {"id", "ts"}, asks for the state
  casa/ventole/resp/<id>  Pi -> remote page: JSON snapshot (both fans, 48 h log)
  casa/ventole/cmd        remote page -> Pi: {"id", "ts", "fan", "act", "min"}
  casa/ventole/ack/<id>   Pi -> remote page: {"ok", "msg"}

The smart plugs (local presa.php, remote presa.php) use the same scheme; "presa"
is the key of one of them in prese.json (the first when missing):

  casa/presa/req        {"id", "ts", "presa", "what": "live" | "data" | "profilo" | "prenote", "hours"}
  casa/presa/resp/<id>  what presa.php?live=1, ?data=1&hours=N, ?profilo=1 or ?prenote=1 answers
  casa/presa/cmd        {"id", "ts", "presa", "act": "on" | "off", "min"}, or
                        {"presa", "act": "apparecchio" | "scarta" | "riprendi", "nome" | "uso"}, or
                        {"presa", "act": "forza" | "annulla" | "fine" | "attiva" | "disattiva"} (prenota.py)
  casa/presa/ack/<id>   {"ok", "msg", "live"}

It has its own thread, so a plug that does not answer never delays the fans.

The emulated Shelly the battery follows (local shelly_emu.php, remote
meter.php) likewise, in a thread of its own:

  casa/meter/req        {"id", "ts"}
  casa/meter/resp/<id>  what shelly_emu.php?data=1 answers
  casa/meter/cmd        {"id", "ts", "cfg": {"mode", "soc_start", ...}}, or
                        {"id", "ts", "calib": 1 | 0} (recalibration: start, stop)
  casa/meter/ack/<id>   {"ok", "msg", "cfg"}

Nothing is retained and nothing is stored off the Pi: the remote page asks
for the state on every load and the broker only passes the answer along (a
retained message could end up in the broker's persistence file). No answer
within a few seconds means the Pi is not reachable. On the Pi the log itself
lives in /dev/shm.

A command is replayed as the same POST the local page's buttons send
(bagno.php?setfan=1 / ventola_ufficio.php?setfan=1), so a remote action goes
through exactly the code a tap on the local page does, including the end of
a forced humidity run on a manual "Spegni" in the bathroom.

Kept out of mqtt_receiver.py on purpose: if the internet or this bridge
misbehaves, the local logging and pages are not affected.
"""

import json
import os
import queue
import re
import sqlite3
import threading
import time
from collections import deque

import paho.mqtt.client as mqtt
import requests

# ── Remote broker (same account crono_remote.py uses) ───────────────────────
MQTT_HOST = "mqtt1.steplab.net"
MQTT_PORT = 1883
MQTT_USER = "mark"
MQTT_PASSWORD = "78f25d"
TOPIC_REQ = "casa/ventole/req"
TOPIC_RESP = "casa/ventole/resp/"
TOPIC_CMD = "casa/ventole/cmd"
TOPIC_ACK = "casa/ventole/ack/"
PLUG_REQ = "casa/presa/req"
PLUG_RESP = "casa/presa/resp/"
PLUG_CMD = "casa/presa/cmd"
PLUG_ACK = "casa/presa/ack/"
METER_REQ = "casa/meter/req"
METER_RESP = "casa/meter/resp/"
METER_CMD = "casa/meter/cmd"
METER_ACK = "casa/meter/ack/"

# ── Local sources ───────────────────────────────────────────────────────────
# key: (sqlite file, table, local page with ?setfan=1, minutes it accepts for "on")
FANS = {
    "bagno": ("/dev/shm/bagno.db", "bagno", "http://127.0.0.1/bagno.php", (10, 20, 30)),
    "ufficio": ("/dev/shm/ventolaufficio.db", "ventola", "http://127.0.0.1/ventola_ufficio.php",
                (10, 20, 30)),
}
PLUG_PAGE = "http://127.0.0.1/presa.php"         # checks hours, act and min itself
METER_PAGE = "http://127.0.0.1/shelly_emu.php"   # checks every setting itself
METER_FIELDS = ("mode", "soc_start", "soc_hold", "soc_stop", "charge_w", "max_grid_w",
                "offset_w", "min_discharge_w", "night_max_w", "afternoon_soc", "morning_soc",
                "solo_free_soc", "calib_days", "recal_w")
HUM_CFG = "/var/www/html/bagno_hum.json"
HUM_STATE = "/dev/shm/bagno_hum_state.json"
SCRIPT_CACHE = "/dev/shm/bagno_scripts.json"
MANUAL_LOG = "/dev/shm/bagno_manual.json"      # bagno.php: {"starts": [{"ts", "min"}]}
METEO_DB = "/dev/shm/meteo.db"

# ── Tuning ──────────────────────────────────────────────────────────────────
HISTORY = 48 * 3600        # seconds of log sent in the snapshot
SNAPSHOT_CACHE = 2         # seconds a read snapshot is reused for further requests
CMD_MAX_AGE = 120          # drop commands older than this (delayed by an outage)
CMD_MAX_SKEW = 60          # ...or stamped this far in the future

commands: "queue.Queue[dict]" = queue.Queue()
requests_q: "queue.Queue[str]" = queue.Queue()
plug_q: "queue.PriorityQueue[tuple]" = queue.PriorityQueue()   # (0 command | 1 request, time, message)
meter_q: "queue.PriorityQueue[tuple]" = queue.PriorityQueue()  # same layout as plug_q
seen_ids = deque(maxlen=200)


def log(msg):
    print(msg, flush=True)


def read_json(path):
    try:
        with open(path, encoding="utf-8") as f:
            v = json.load(f)
        return v if isinstance(v, dict) else None
    except (OSError, ValueError):
        return None


def fan_log(db_path, table, since):
    """Rows [ts, input, output, online] since `since`, the last row before it
    (state at the left edge) and the oldest ts; None if there is no log."""
    if not os.path.exists(db_path):
        return None
    con = sqlite3.connect(f"file:{db_path}?mode=ro", uri=True, timeout=2)
    try:
        cols = "ts, input, output, online"
        prev = con.execute(f"SELECT {cols} FROM {table} WHERE ts < ? ORDER BY ts DESC LIMIT 1",
                           (since,)).fetchone()
        rows = con.execute(f"SELECT {cols} FROM {table} WHERE ts >= ? ORDER BY ts",
                           (since,)).fetchall()
        oldest = con.execute(f"SELECT MIN(ts) FROM {table}").fetchone()[0]
        temp = con.execute(f"SELECT temp FROM {table} WHERE temp IS NOT NULL "
                           "ORDER BY ts DESC LIMIT 1").fetchone()
    finally:
        con.close()
    return {
        "rows": [list(r) for r in rows],
        "prev": list(prev) if prev else None,
        "oldest": oldest,
        "temp": temp[0] if temp else None,
    }


def start_reasons(f, hum, manual):
    """[[ts, why], ...] for every off -> on change of the bathroom relay in the log.

    Nothing logs the reason itself, so it is worked out: buttons from bagno.php's
    list, humidity runs from bagno_humidity.py's events, the rest from the wall
    switch and the delays of the Shelly script "Inverno" (AFTER_WAIT 5 min,
    POST_WAIT 30 min, IDLE_MAX 20 h): change them there, change them here."""
    def near(items, ts):
        return next((i for i in items if isinstance(i, dict) and abs(i.get("ts", 0) - ts) <= 15), None)

    buttons = manual.get("starts") or []
    events = [e for e in hum.get("events") or []
              if str(e.get("msg", "")).startswith(("Avvio forzato", "Ventola riaccesa"))]
    out, switch_off, relay_off = [], None, None
    inp = rel = None
    for ts, i, o, _online in ([f["prev"]] if f["prev"] else []) + f["rows"]:
        if inp == 1 and i == 0:
            switch_off = ts
        if rel == 1 and o == 0:
            relay_off = ts
        if rel == 0 and o == 1:
            b, e = near(buttons, ts), near(events, ts)
            since_switch = None if switch_off is None else ts - switch_off
            if b:
                why = f"Pulsante della pagina ({b.get('min')} min)"
            elif e:
                m = str(e["msg"])
                why = "Umidità" + (m.split("umidità", 1)[1] if "umidità" in m else " ancora alta, dopo la pausa")
            elif i == 1:
                why = "Interruttore a muro"
            elif since_switch is not None and (since_switch <= 10 or 290 <= since_switch <= 320):
                why = "Ciclo dopo l'uso dell'interruttore"
            elif since_switch is not None and 1790 <= since_switch <= 1830:
                why = "Ciclo dopo un uso prolungato dell'interruttore"
            elif relay_off is not None and ts - relay_off >= 20 * 3600 - 60:
                why = "Ciclo automatico (ferma da 20 ore)"
            else:
                why = "Non riconosciuto (script o app Shelly)"
            out.append([ts, why])
        inp = i if i is not None else inp
        rel = o if o is not None else rel
    return out


def interior():
    """Last interior reading (tMobile / hMobile) from meteo.db.

    meteo.py logs a row every minute even when the radio sensor is silent (it
    repeats the last value for up to 20 min), so "ts" is not the age of the
    reading: "seen" is when the sensor was last heard, from sensor_status."""
    try:
        con = sqlite3.connect(f"file:{METEO_DB}?mode=ro", uri=True, timeout=2)
        try:
            r = con.execute("SELECT CAST(strftime('%s', timestamp) AS INTEGER), tMobile, hMobile "
                            "FROM meteo WHERE tMobile > -99 ORDER BY id DESC LIMIT 1").fetchone()
            try:
                seen = con.execute("SELECT CAST(strftime('%s', last_seen) AS INTEGER) "
                                   "FROM sensor_status WHERE sensor_key = 'mobile'").fetchone()
            except sqlite3.Error:
                seen = None
        finally:
            con.close()
    except sqlite3.Error:
        return None
    if not r:
        return None
    return {"ts": r[0], "seen": seen[0] if seen and seen[0] else r[0],
            "temp": r[1], "hum": r[2] if r[2] is not None and r[2] >= 0 else None}


def office():
    """Last office reading (temp / hum) from the ufficio table of meteo.db:
    the Termometro V2 board crono.php regulates on."""
    try:
        con = sqlite3.connect(f"file:{METEO_DB}?mode=ro", uri=True, timeout=2)
        try:
            r = con.execute("SELECT CAST(strftime('%s', timestamp) AS INTEGER), temp, hum "
                            "FROM ufficio WHERE temp IS NOT NULL ORDER BY id DESC LIMIT 1").fetchone()
        finally:
            con.close()
    except sqlite3.Error:
        return None
    if not r:
        return None
    return {"ts": r[0], "temp": r[1], "hum": round(r[2]) if r[2] is not None else None}


def read_snapshot():
    since = int(time.time()) - HISTORY
    fans = {}
    for key, (db, table, _url, minutes) in FANS.items():
        try:
            fans[key] = fan_log(db, table, since)
        except sqlite3.Error as e:
            fans[key] = {"error": str(e)}
        if fans[key] is not None:
            fans[key]["minutes"] = list(minutes)
    b = fans.get("bagno")
    if b is not None:
        hum = read_json(HUM_STATE) or {}
        cfg = read_json(HUM_CFG) or {}
        b["hum"] = {
            "enabled": bool(cfg.get("enabled")), "h_max": cfg.get("h_max"), "h_min": cfg.get("h_min"),
            "ts": hum.get("ts"), "status": hum.get("status"), "forced": hum.get("forced"),
            "since": hum.get("since"),
        }
        if "rows" in b:
            b["starts"] = start_reasons(b, hum, read_json(MANUAL_LOG) or {})
        sc = read_json(SCRIPT_CACHE) or {}
        b["script"] = [s.get("name") or f"Script {s.get('id')}" for s in sc.get("scripts", []) if s.get("running")]
    return {"fans": fans, "interior": interior(), "office": office()}


def on_connect(client, userdata, flags, reason_code, properties):
    if reason_code != 0:
        log(f"[mqtt] connect refused: {reason_code}")
        return
    log(f"[mqtt] connected to {MQTT_HOST}")
    client.subscribe([(TOPIC_CMD, 1), (TOPIC_REQ, 0), (PLUG_CMD, 1), (PLUG_REQ, 0),
                      (METER_CMD, 1), (METER_REQ, 0)])


def on_disconnect(client, userdata, flags, reason_code, properties):
    log(f"[mqtt] disconnected: {reason_code}")


def on_message(client, userdata, msg):
    try:
        cmd = json.loads(msg.payload.decode("utf-8"))
    except (UnicodeDecodeError, json.JSONDecodeError):
        log("[cmd] ignoring unparseable message")
        return
    if not isinstance(cmd, dict):
        return
    cid = str(cmd.get("id", ""))
    if not re.fullmatch(r"[A-Za-z0-9_-]{8,64}", cid):
        log("[cmd] ignoring message without a valid id")
        return
    if msg.topic == TOPIC_REQ:
        requests_q.put(cid)
        return
    if msg.topic == PLUG_REQ:
        plug_q.put((1, time.monotonic(), cid, cmd))
        return
    if msg.topic == METER_REQ:
        meter_q.put((1, time.monotonic(), cid, cmd))
        return
    if cid in seen_ids:
        return
    seen_ids.append(cid)
    plug = msg.topic == PLUG_CMD
    meter = msg.topic == METER_CMD
    try:
        age = time.time() - float(cmd.get("ts", 0))
    except (TypeError, ValueError):
        age = float("inf")
    if age > CMD_MAX_AGE or age < -CMD_MAX_SKEW:
        log(f"[cmd] {cid}: dropped, {int(age)}s old")
        ack(client, cid, False, "Comando scaduto, non applicato",
            PLUG_ACK if plug else METER_ACK if meter else TOPIC_ACK)
        return
    if meter:
        meter_q.put((0, time.monotonic(), cid, cmd))
    elif plug:
        plug_q.put((0, time.monotonic(), cid, cmd))
    else:
        commands.put(cmd)


def ack(client, cid, ok, text, topic=TOPIC_ACK):
    client.publish(topic + cid, json.dumps({"ok": ok, "msg": text}), qos=1)


def apply_command(cmd):
    """Replay one remote command as the local page's button POST; returns (ok, msg)."""
    fan = FANS.get(str(cmd.get("fan")))
    act = cmd.get("act")
    if not fan or act not in ("on", "off"):
        return False, "Comando non valido"
    form = {"act": act}
    if act == "on":
        try:
            minutes = int(cmd.get("min", -1))
        except (TypeError, ValueError):
            minutes = -1
        if minutes not in fan[3]:
            return False, "Durata non ammessa"
        form["min"] = str(minutes)
    try:
        r = requests.post(fan[2], params={"setfan": 1}, data=form, timeout=15)
        res = r.json()
    except Exception as e:
        return False, f"Errore sul Pi: {e}"
    if res.get("error"):
        ok, text = False, str(res["error"])
    elif res.get("output") is True:
        off_at = res.get("off_at")
        ok, text = True, "Ventola accesa" + (time.strftime(", si spegne alle %H:%M", time.localtime(off_at))
                                             if off_at else "")
    elif res.get("output") is False:
        ok, text = True, "Ventola spenta"
    else:
        ok, text = True, "Comando inviato"
    log(f"[cmd] {cmd['id']} {cmd.get('fan')} {form} -> {'ok' if ok else 'FAIL'}: {text}")
    return ok, text


def plug_params(msg, **params):
    return dict(params, p=str(msg["presa"])) if msg.get("presa") else params


def plug_command(cmd):
    """Replay one remote plug command as the local page's button POST."""
    act = str(cmd.get("act"))
    if act in ("forza", "annulla", "fine", "attiva", "disattiva"):
        try:
            res = requests.post(PLUG_PAGE, params=plug_params(cmd, setprenota=1), data={"act": act}, timeout=12).json()
        except Exception as e:
            return {"ok": False, "msg": f"Errore sul Pi: {e}"}
        out = {"ok": False, "msg": str(res["error"])} if res.get("error") else {"ok": True, "msg": "Fatto", "prenota": res.get("prenota")}
        log(f"[presa] {cmd['id']} {cmd.get('presa')} {act} -> {'ok' if out['ok'] else 'FAIL'}: {out['msg']}")
        return out
    profile = act in ("apparecchio", "scarta", "riprendi")
    form = ({"act": act, "nome": str(cmd.get("nome", "")), "id": str(cmd.get("uso", 0))} if profile
            else {"act": act, "min": str(cmd.get("min", 0))})
    try:
        res = requests.post(PLUG_PAGE, params=plug_params(cmd, **{"setprofilo" if profile else "set": 1}), data=form, timeout=12).json()
    except Exception as e:
        return {"ok": False, "msg": f"Errore sul Pi: {e}"}
    if res.get("error"):
        out = {"ok": False, "msg": str(res["error"])}
    elif profile:
        out = {"ok": True, "msg": "Salvato"}
    else:
        text = "Presa accesa" if res.get("output") else "Presa spenta"
        if res.get("output") and res.get("off_at"):
            text += time.strftime(", si spegne alle %H:%M", time.localtime(res["off_at"]))
        out = {"ok": True, "msg": text, "live": res}
    log(f"[presa] {cmd['id']} {cmd.get('presa')} {form} -> {'ok' if out['ok'] else 'FAIL'}: {out['msg']}")
    return out


def plug_answer(req):
    """What the local page answers to the same question."""
    if req.get("what") == "data":
        params = {"data": 1, "hours": str(req.get("hours", 24))}
    elif req.get("what") == "profilo":
        params = {"profilo": 1}
    elif req.get("what") == "prenote":
        params = {"prenote": 1}
    else:
        params = {"live": 1}
    try:
        return requests.get(PLUG_PAGE, params=plug_params(req, **params), timeout=8).json()
    except Exception as e:
        return {"error": f"Errore sul Pi: {e}"}


def plug_loop(client):
    while True:
        prio, queued, cid, msg = plug_q.get()
        try:
            if prio == 0:
                client.publish(PLUG_ACK + cid, json.dumps(plug_command(msg)), qos=1)
            elif time.monotonic() - queued < 8:      # else the page has given up
                client.publish(PLUG_RESP + cid, json.dumps(plug_answer(msg), separators=(",", ":")),
                               qos=0, retain=False)
        except Exception as e:
            log(f"[presa] {e}")


def meter_command(cmd):
    """Replay a remote settings change as the local page's "Salva", or its
    recalibration button."""
    if "calib" in cmd:
        if cmd["calib"] not in (0, 1):
            return {"ok": False, "msg": "Comando non valido"}
        try:
            res = requests.post(METER_PAGE, params={"calib": 1},
                                data={"on": int(cmd["calib"])}, timeout=8).json()
        except Exception as e:
            return {"ok": False, "msg": f"Errore sul Pi: {e}"}
        ok = res.get("ok") is True
        msg = str(res.get("msg" if ok else "error") or "Risposta non valida")
        log(f"[meter] {cmd['id']} calib {cmd['calib']} -> {'ok' if ok else 'FAIL'}: {msg}")
        return {"ok": ok, "msg": msg}
    cfg = cmd.get("cfg")
    if not isinstance(cfg, dict):
        return {"ok": False, "msg": "Comando non valido"}
    form = {k: str(cfg.get(k, "")) for k in METER_FIELDS}
    try:
        res = requests.post(METER_PAGE, params={"set": 1}, data=form, timeout=8).json()
    except Exception as e:
        return {"ok": False, "msg": f"Errore sul Pi: {e}"}
    out = ({"ok": False, "msg": str(res["error"])} if res.get("error")
           else {"ok": True, "msg": "Salvato, attivo entro 2 secondi", "cfg": res.get("cfg")})
    log(f"[meter] {cmd['id']} {form} -> {'ok' if out['ok'] else 'FAIL'}: {out['msg']}")
    return out


def meter_loop(client):
    while True:
        prio, queued, cid, msg = meter_q.get()
        try:
            if prio == 0:
                client.publish(METER_ACK + cid, json.dumps(meter_command(msg)), qos=1)
            elif time.monotonic() - queued < 8:      # else the page has given up
                try:
                    body = requests.get(METER_PAGE, params={"data": 1}, timeout=5).json()
                except Exception as e:
                    body = {"error": f"Errore sul Pi: {e}"}
                client.publish(METER_RESP + cid, json.dumps(body, separators=(",", ":")),
                               qos=0, retain=False)
        except Exception as e:
            log(f"[meter] {e}")


class Snapshots:
    """Answers state requests, reusing a read for SNAPSHOT_CACHE seconds so a
    burst of page loads costs one read of the local files."""

    def __init__(self, client):
        self.client = client
        self.body = None
        self.read_at = 0.0

    def answer(self, rid, fresh=False):
        now = time.time()
        if fresh or self.body is None or now - self.read_at > SNAPSHOT_CACHE:
            try:
                snap = read_snapshot()
            except Exception as e:
                log(f"[snapshot] {e}")
                snap = {"error": f"Errore sul Pi: {e}"}
            snap["ts"] = int(now)
            self.body, self.read_at = json.dumps(snap, separators=(",", ":")), now
        self.client.publish(TOPIC_RESP + rid, self.body, qos=0, retain=False)


def main():
    log("Fan remote bridge starting…")
    client = mqtt.Client(mqtt.CallbackAPIVersion.VERSION2, client_id="fan-remote-pi")
    client.username_pw_set(MQTT_USER, MQTT_PASSWORD)
    client.on_connect = on_connect
    client.on_disconnect = on_disconnect
    client.on_message = on_message
    client.reconnect_delay_set(min_delay=2, max_delay=60)
    client.connect_async(MQTT_HOST, MQTT_PORT, keepalive=60)
    client.loop_start()
    threading.Thread(target=plug_loop, args=(client,), daemon=True).start()
    threading.Thread(target=meter_loop, args=(client,), daemon=True).start()

    snaps = Snapshots(client)
    while True:
        # Commands first: they are rare and someone is waiting on the ack.
        try:
            cmd = commands.get_nowait()
        except queue.Empty:
            cmd = None
        if cmd:
            ok, text = apply_command(cmd)
            # The relay change reaches the local log over MQTT a moment after
            # the Shelly answers: wait, so the page's next request sees it.
            time.sleep(1.5)
            snaps.body = None
            ack(client, cmd["id"], ok, text)
            continue
        try:
            rid = requests_q.get(timeout=0.2)
        except queue.Empty:
            continue
        snaps.answer(rid)


if __name__ == "__main__":
    try:
        main()
    except KeyboardInterrupt:
        log("Stopped.")
