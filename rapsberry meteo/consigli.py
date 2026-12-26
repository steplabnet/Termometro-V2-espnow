#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""When to run the appliances: all the maths behind elettrodomestici.html.

The Pi works everything out and publishes the finished advice, retained, on
casa/consigli. The web server only stores that message (mqtt_ingest.py ->
consigli_api.php) and shows it.

  1. Weather: Open-Meteo irradiance on the plane of the panels, so clouds, rain
     and snow are already in it. One request gives the last 31 days (to learn
     from) and the next 7.
  2. Yield per local hour: measured production / (irradiance x kWp) over 30
     days. Mountains, dirt and the model's own bias end up in it.
  3. Background consumption per local hour: lower quartile of 14 days. The
     median would already contain the appliances, mostly run around noon.
  4. The battery is simulated quarter by quarter, and every appliance is tried,
     with its consumption profile, at every half hour of the week.

Measured hours come from meteo.db. That file is in RAM and starts empty after a
reboot, so finished hours are kept in consigli.db on the SD card (one write an
hour) and any hole is filled from the hours the server has stored.

  python3 consigli.py           the service (meteo-consigli.service)
  python3 consigli.py --prova   works it out once, prints it, publishes nothing
"""

import json
import math
import os
import sqlite3
import sys
import time
from datetime import datetime, timedelta, timezone
from zoneinfo import ZoneInfo

import requests

from presa_profilo import Profili

# ── Remote broker (same account meteo.py uses) ──────────────────────────────
MQTT_HOST = "mqtt1.steplab.net"
MQTT_PORT = 1883
MQTT_USER = "mark"
MQTT_PASSWORD = "78f25d"
TOPIC = "casa/consigli"

# ── Local sources ───────────────────────────────────────────────────────────
METEO_DB = "/dev/shm/meteo.db"
ENERGY_LATEST = "/dev/shm/energy_latest.json"
BATTERY_LATEST = "/dev/shm/battery_latest.json"
PREVISTO = "/dev/shm/pv_previsto.json"   # today's PV forecast, for shelly_emulator.py
ORE_DB = os.environ.get("CONSIGLI_DB", "/home/admin/Desktop/meteo/consigli.db")
STORICO_URL = "https://cesana.steplab.net/energia_api.php"
LETTURA_MAX_ETA = 180       # seconds; older readings are not "now"

# ── Plant: same figures as PV_* / BATT_* / CARICHI_* in instant_lib.php ─────
TZ = ZoneInfo("Europe/Rome")
LAT, LON = 46.0186, 11.9931
KWP, TILT, AZIMUT = 3.0, 28, -30      # azimuth: 0 = south, - towards east
RESA_BASE = 0.85                      # yield before anything has been learnt
PV_ZERO = 10.0                        # W; below this the panels are off
BATT_WH = 5120.0
BATT_RISERVA = 12.0                   # %; the pack stops here
BATT_MIN = 30.0                       # %; below this the battery is left alone
BATT_MAX_W = 800.0                    # W it can give
BATT_RESA = 0.85                      # of what goes in

# ── Appliances ──────────────────────────────────────────────────────────────
# profilo: mean W of each 15 minutes of one use. ore: local hours in which a
# start makes sense. soglia: solar surplus (W) that, with the battery, carries
# it right now. The profiles are typical figures, not measurements (fonte
# "stima"). Where the Shelly smart plug has recorded at least one use of an
# appliance, apparecchi() puts its measured average in their place (fonte
# "presa"): see presa_profilo.py. The names here are the ones the page offers.
APPARECCHI = [
    {"nome": "Piastra induzione", "icona": "piastra", "ore": (10, 20), "soglia": 100,
     "profilo": [1500, 1000, 700]},
    {"nome": "Lavatrice", "icona": "lavatrice", "ore": (7, 20), "soglia": 700,
     "profilo": [200, 1800, 1000, 150, 150, 150, 200, 300]},
    {"nome": "Lavastoviglie", "icona": "lavastoviglie", "ore": (7, 21), "soglia": 700,
     "profilo": [80, 1700, 700, 80, 80, 80, 60, 1500, 200, 20, 20, 20]},
    {"nome": "Forno", "icona": "forno", "ore": (10, 20), "soglia": 1200,
     "profilo": [2200, 1200, 900, 900]},
]

# ── Tuning ──────────────────────────────────────────────────────────────────
PASSO = 900                 # seconds in a step of the profiles
CICLO = 10                  # seconds between two looks at the live readings
RICALCOLO = 300             # seconds between two weeks worked out
METEO_OGNI = 1800           # seconds between two weather downloads
METEO_MAX_ETA = 6 * 3600    # older forecasts are not used
GIORNI_RESA = 30
GIORNI_FONDO = 14
GTI_MIN = 30.0              # W/m2; darker hours teach nothing
PRIOR_WH = 3000.0           # weight of the starting value, as in pv_learn_lib.php


def log(msg):
    print(msg, flush=True)


misurati = {}               # appliance -> profile measured by the plug


def apparecchi():
    return [dict(a, profilo=misurati[a["nome"]], fonte="presa") if misurati.get(a["nome"])
            else dict(a, fonte="stima") for a in APPARECCHI]


def locale(ts):
    return datetime.fromtimestamp(ts, TZ)


# ── Measured hours ──────────────────────────────────────────────────────────
def ore_db():
    con = sqlite3.connect(ORE_DB, timeout=10)
    con.execute("CREATE TABLE IF NOT EXISTS ore (ora INTEGER PRIMARY KEY, pv REAL, casa REAL)")
    return con


def utc(ts):
    return datetime.fromtimestamp(ts, timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")


def ore_da_meteo(con, adesso):
    """Average the minute rows of meteo.db into the finished hours not yet kept."""
    fine = int(adesso) // 3600 * 3600
    note = {r[0] for r in con.execute("SELECT ora FROM ore WHERE ora >= ?", (fine - 3 * 86400,))}
    src = sqlite3.connect(f"file:{METEO_DB}?mode=ro", uri=True, timeout=5)
    nuove = 0
    try:
        for ora in range(fine - 2 * 86400, fine, 3600):
            if ora in note:
                continue
            a, b = utc(ora), utc(ora + 3600)
            pv, rete, minuti = src.execute(
                "SELECT AVG(MAX(pv_power, 0)), AVG(grid_power), COUNT(DISTINCT substr(timestamp, 1, 16)) "
                "FROM energia WHERE timestamp >= ? AND timestamp < ? "
                "AND pv_power IS NOT NULL AND grid_power IS NOT NULL", (a, b)).fetchone()
            if minuti < 45:
                continue        # a reboot in the middle: the server fills it in
            # ac_power > 0 = the battery is giving: the house uses it on top.
            batt = src.execute("SELECT AVG(ac_power) FROM batteria WHERE timestamp >= ? AND timestamp < ?",
                               (a, b)).fetchone()[0]
            con.execute("INSERT OR REPLACE INTO ore VALUES (?, ?, ?)",
                        (ora, round(pv, 1), round(max(0.0, pv + rete + (batt or 0.0)), 1)))
            nuove += 1
    finally:
        src.close()
    con.commit()
    return nuove


def ore_dal_server(con, adesso):
    """Fill the holes of the last GIORNI_RESA days from the server's history."""
    fine = int(adesso) // 3600 * 3600
    note = {r[0] for r in con.execute("SELECT ora FROM ore")}
    oggi = locale(adesso).replace(hour=0, minute=0, second=0, microsecond=0)
    nuove = 0
    for k in range(GIORNI_RESA, -1, -1):
        g = oggi - timedelta(days=k)
        ore = [int(g.replace(hour=h).timestamp()) for h in range(24)]
        if all(o in note or o >= fine for o in ore):
            continue
        r = requests.get(STORICO_URL, params={"giorno": g.strftime("%Y-%m-%d")}, timeout=20)
        r.raise_for_status()
        for v in r.json().get("voci", []):
            o = ore[int(v["k"])]
            if o in note or o >= fine or v.get("pv") is None or v.get("casa") is None:
                continue
            con.execute("INSERT OR REPLACE INTO ore VALUES (?, ?, ?)", (o, v["pv"], v["casa"]))
            nuove += 1
    con.execute("DELETE FROM ore WHERE ora < ?", (fine - 400 * 86400,))
    con.commit()
    return nuove


# ── Weather ─────────────────────────────────────────────────────────────────
def scarica_meteo():
    """Hours [{da, gti, nuvole, acqua, neve}] from 31 days ago to 7 ahead."""
    r = requests.get("https://api.open-meteo.com/v1/forecast", timeout=30, params={
        "latitude": LAT, "longitude": LON, "tilt": TILT, "azimuth": AZIMUT,
        "hourly": "global_tilted_irradiance,cloud_cover,precipitation,snowfall",
        "past_days": 31, "forecast_days": 7, "timezone": "Europe/Rome", "timeformat": "unixtime"})
    r.raise_for_status()
    h = r.json()["hourly"]
    out = []
    for t, g, c, p, s in zip(h["time"], h["global_tilted_irradiance"], h["cloud_cover"],
                             h["precipitation"], h["snowfall"]):
        if g is not None:
            # The value stamped T is the mean of the hour that ends at T.
            out.append({"da": t - 3600, "gti": g, "nuvole": c or 0, "acqua": p or 0, "neve": s or 0})
    return out


def tempo(ore):
    """[words, icon] for a group of hours."""
    if not ore:
        return ["--", "nuvola"]

    def media(k):
        return sum(o[k] for o in ore) / len(ore)
    if media("neve") >= .1:
        return ["neve", "neve"]
    if media("acqua") >= .2:
        return ["pioggia", "pioggia"]
    c = media("nuvole")
    return ["sereno", "sole"] if c < 30 else ["sole e nuvole", "velato"] if c < 75 else ["nuvoloso", "nuvola"]


# ── What the house has taught us ────────────────────────────────────────────
def impara(con, meteo, adesso):
    """(yield, background W), both per local hour 0..23."""
    gti = {o["da"]: o["gti"] for o in meteo}
    pv, pot = [0.0] * 24, [0.0] * 24
    for ora, wh in con.execute("SELECT ora, pv FROM ore WHERE ora >= ?", (adesso - GIORNI_RESA * 86400,)):
        g = gti.get(ora)
        if g is not None and g >= GTI_MIN:
            h = locale(ora).hour
            pv[h] += wh
            pot[h] += g * KWP

    def limita(v):
        return max(.05, min(1.2, v))
    tutte = limita((sum(pv) + PRIOR_WH * RESA_BASE) / (sum(pot) + PRIOR_WH))
    resa = [limita((pv[h] + PRIOR_WH * tutte) / (pot[h] + PRIOR_WH)) for h in range(24)]

    casa = [[] for _ in range(24)]
    for ora, wh in con.execute("SELECT ora, casa FROM ore WHERE ora >= ? AND casa > 0",
                               (adesso - GIORNI_FONDO * 86400,)):
        casa[locale(ora).hour].append(wh)
    fondo = [sorted(v)[len(v) // 4] if len(v) >= 3 else 250.0 for v in casa]
    return resa, fondo


# ── The week ────────────────────────────────────────────────────────────────
def quarto(wh, avanzo, w, usa):
    """A quarter of an hour: (Wh left in the battery, Wh bought).

    avanzo: solar surplus over the background; w: what the appliance draws;
    usa: the battery may help the appliance too, not just the house."""
    x = avanzo - w
    if x >= 0:
        return min(BATT_WH, wh + x / 4 * BATT_RESA), 0.0
    minimo = BATT_RISERVA / 100 * BATT_WH
    da = min(-x if usa else max(0.0, -avanzo), BATT_MAX_W, max(0.0, wh - minimo) * 4)
    return wh - da / 4, (-x - da) / 4


def prova(a, q, i):
    """One use of appliance `a` starting at quarter `i`: where its energy comes from."""
    con = q[i]["wh"]
    usa = con / BATT_WH * 100 >= BATT_MIN
    tot = sole = rete = 0.0
    ore = []
    for k, w in enumerate(a["profilo"]):
        x = q[i + k]
        con, r = quarto(con, x["avanzo"], w, usa)
        senza = quarto(x["wh"], x["avanzo"], 0, True)[1]
        tot += w / 4
        sole += min(w, max(0.0, x["avanzo"])) / 4
        rete += max(0.0, r - senza)
        if not ore or ore[-1] is not x["ora"]:
            ore.append(x["ora"])
    rete = min(rete, tot - sole)
    s, r = sole / tot, rete / tot
    b = max(0.0, 1 - s - r)
    return {"da": q[i]["t"], "a": q[i]["t"] + len(a["profilo"]) * PASSO,
            "sole": round(s, 3), "batt": round(b, 3), "rete": round(r, 3), "tempo": tempo(ore)[0],
            "livello": "ideale" if r <= .15 else "buono" if r <= .5 else "scarso",
            # What goes through the battery is partly lost.
            "voto": s + .75 * b}


def settimana(meteo, resa, fondo, soc, adesso):
    giorni, per_data, q = [], {}, []
    for o in meteo:
        if o["da"] + 3600 <= adesso:
            continue
        d = locale(o["da"])
        o = dict(o, h=d.hour)
        sole = o["gti"] * KWP * resa[d.hour]
        g = per_data.get(d.date())
        if g is None:
            g = per_data[d.date()] = {"iso": d.date().isoformat(), "t": o["da"], "wh": 0.0, "ore": [], "i": len(giorni)}
            giorni.append(g)
        g["wh"] += sole * min(1, (o["da"] + 3600 - adesso) / 3600)
        g["ore"].append(o)
        for t in range(o["da"], o["da"] + 3600, PASSO):
            if t >= adesso:
                q.append({"t": t, "ora": o, "g": g["i"], "avanzo": sole - fondo[d.hour]})

    wh = soc / 100 * BATT_WH
    for x in q:
        x["wh"] = wh
        wh = quarto(wh, x["avanzo"], 0, True)[0]

    out = []
    for a in apparecchi():
        prove = [None] * len(giorni)
        for i, x in enumerate(q):
            if x["t"] % 1800 or not a["ore"][0] <= x["ora"]["h"] < a["ore"][1] or i + len(a["profilo"]) > len(q):
                continue
            p = prova(a, q, i)
            if prove[x["g"]] is None or p["voto"] > prove[x["g"]]["voto"] + .005:
                prove[x["g"]] = p
        # On a par the nearest day wins: far ones are forecast worse.
        fatte = [i for i, p in enumerate(prove) if p]
        migliore = max(fatte, key=lambda i: (prove[i]["voto"] - .02 * i, -i), default=None)
        altre = [i for i in fatte if i != migliore and prove[i]["livello"] != "scarso"]
        altra = max(altre, key=lambda i: prove[i]["voto"], default=None)
        out.append({"nome": a["nome"], "icona": a["icona"], "fonte": a["fonte"],
                    "minuti": len(a["profilo"]) * PASSO // 60, "wh": round(sum(a["profilo"]) / 4),
                    "migliore": migliore, "altra": altra,
                    "giorni": [p and {k: v for k, v in p.items() if k != "voto"} for p in prove]})

    for g in giorni:
        luce = [o for o in g["ore"] if 8 <= o["h"] < 17]
        g["tempo"], g["icona"] = tempo(luce or g["ore"])
        g["wh"] = round(g["wh"])
        del g["ore"], g["i"]
    sole = max(range(len(giorni)), key=lambda i: giorni[i]["wh"], default=None)
    # The day to recommend: the first with at least one appliance the sun and the
    # battery can carry ("ideale", green on the page). None when there is none.
    verde = next((i for i in range(len(giorni))
                  if any(a["giorni"][i] and a["giorni"][i]["livello"] == "ideale" for a in out)), None)
    return {"giorni": giorni, "piuSole": sole, "consigliato": verde, "apparecchi": out}


# ── Right now ───────────────────────────────────────────────────────────────
def lettura(path, adesso):
    """A snapshot of the receiver, or {} when missing or old."""
    try:
        with open(path, encoding="utf-8") as f:
            r = json.load(f)
        t = datetime.strptime(r["timestamp"], "%Y-%m-%dT%H:%M:%SZ").replace(tzinfo=timezone.utc).timestamp()
        return r if adesso - t <= LETTURA_MAX_ETA else {}
    except (OSError, ValueError, KeyError, TypeError):
        return {}


def subito(adesso, meteo, resa):
    """Which appliances are worth starting now: the panels must exceed what the
    house uses and the battery must hold at least BATT_MIN."""
    e, b = lettura(ENERGY_LATEST, adesso), lettura(BATTERY_LATEST, adesso)
    pv, rete, soc = e.get("pv_power"), e.get("grid_power"), b.get("soc")
    out = {"manca": "dati", "minBatteria": BATT_MIN, "si": [], "conRete": [], "sole": False, "cala": None}
    if pv is None or rete is None:
        return out, soc
    pv = 0.0 if pv < PV_ZERO else pv
    avanzo = pv - max(0.0, pv + rete + (b.get("ac_power") or 0.0))
    out["sole"] = pv > 0
    out["manca"] = ("sole" if avanzo <= 0 else "dati" if soc is None else
                    "batteria" if soc < BATT_MIN else None)
    if out["manca"] is None:
        for a in sorted(apparecchi(), key=lambda a: a["soglia"]):
            out["si" if avanzo >= a["soglia"] else "conRete"].append(a["nome"])
    if out["si"]:
        dopo = next((o for o in meteo if o["da"] > adesso), None)
        if dopo and dopo["gti"] * KWP * resa[locale(dopo["da"]).hour] < pv * .6:
            out["cala"] = {"da": dopo["da"], "tempo": tempo([dopo])[0]}
    return out, soc


class Consigli:
    def __init__(self):
        self.con = ore_db()
        self.meteo, self.meteo_ts, self.meteo_prova = [], 0.0, 0.0
        self.resa, self.fondo = [RESA_BASE] * 24, [250.0] * 24
        self.ora_fatta = None
        self.server_prova = 0.0
        self.server_giorno = None
        self.soc = None
        self.sett, self.sett_ts = None, 0.0
        self.profili = Profili(self.con)
        misurati.update(self.profili.medie)

    def presa(self, adesso):
        """New uses recorded by the smart plugs."""
        try:
            if self.profili.giro(adesso, [a["nome"] for a in APPARECCHI]):
                misurati.clear()
                misurati.update(self.profili.medie)
                self.sett = None
                log(f"[presa] profiles: {misurati}")
        except (sqlite3.Error, OSError, ValueError) as e:
            self.con.rollback()
            log(f"[presa] {type(e).__name__}: {e}")

    def aggiorna(self, adesso):
        """The slow part: measured hours, weather and what is learnt from them."""
        ora = int(adesso) // 3600
        nuovo = False
        # Five minutes into the hour, so its last rows are in.
        if ora != self.ora_fatta and adesso % 3600 >= 300 or self.ora_fatta is None:
            try:
                ore_da_meteo(self.con, adesso)
                nuovo = True
            except sqlite3.Error as e:
                log(f"[ore] {e}")
            self.ora_fatta = ora
        oggi = locale(adesso).date()
        if self.server_giorno != oggi and adesso - self.server_prova >= 600:
            self.server_prova = adesso
            try:
                n = ore_dal_server(self.con, adesso)
                self.server_giorno = oggi
                nuovo = True
                if n:
                    log(f"[ore] {n} filled from the server")
            except (requests.RequestException, ValueError, KeyError, IndexError, sqlite3.Error) as e:
                self.con.rollback()
                log(f"[ore] server history: {e}")
        if adesso - self.meteo_ts >= METEO_OGNI and adesso - self.meteo_prova >= 60:
            self.meteo_prova = adesso
            try:
                self.meteo = scarica_meteo()
                self.meteo_ts = adesso
                nuovo = True
            except (requests.RequestException, ValueError, KeyError) as e:
                log(f"[meteo] {e}")
        if nuovo and self.meteo:
            self.resa, self.fondo = impara(self.con, self.meteo, adesso)
            self.sett = None

    def previsto(self, adesso):
        """The PV forecast (Wh: today, today from now on, and each day from
        today) to PREVISTO, for shelly_emulator.py's "solo carica" and night
        reserve; nothing without a fresh forecast."""
        if not self.meteo or adesso - self.meteo_ts > METEO_MAX_ETA:
            return
        oggi, tutto, resto, giorni = locale(adesso).date(), 0.0, 0.0, {}
        for o in self.meteo:
            d = locale(o["da"])
            if d.date() < oggi:
                continue
            wh = o["gti"] * KWP * self.resa[d.hour]
            g = d.date().isoformat()
            giorni[g] = giorni.get(g, 0.0) + wh
            if d.date() != oggi:
                continue
            tutto += wh
            fine = o["da"] + 3600
            if fine > adesso:
                resto += wh * (min(1.0, (fine - adesso) / 3600))
        v = {"ts": int(adesso), "meteo": int(self.meteo_ts), "giorno": oggi.isoformat(),
             "giorno_wh": round(tutto), "resto_wh": round(resto),
             "giorni": {g: round(wh) for g, wh in giorni.items()}}
        try:
            with open(PREVISTO + ".tmp", "w", encoding="utf-8") as f:
                json.dump(v, f)
            os.replace(PREVISTO + ".tmp", PREVISTO)
        except OSError as e:
            log(f"[previsto] {e}")

    def calcola(self, adesso):
        """The message, or None until there is a forecast to give."""
        self.aggiorna(adesso)
        self.previsto(adesso)
        ora_si, soc = subito(adesso, self.meteo, self.resa)
        prima = self.soc is None
        if soc is not None:
            self.soc = soc
            if prima:
                self.sett = None
        if not self.meteo or adesso - self.meteo_ts > METEO_MAX_ETA:
            self.sett = None
        elif self.sett is None or adesso - self.sett_ts >= RICALCOLO:
            # Battery never heard: start from the reserve, the prudent answer.
            self.sett = settimana(self.meteo, self.resa, self.fondo,
                                  BATT_RISERVA if self.soc is None else self.soc, adesso)
            self.sett_ts = adesso
        return {"ts": int(adesso), "adesso": ora_si, "settimana": self.sett}


def main():
    c = Consigli()
    if "--prova" in sys.argv:
        m = c.calcola(time.time())
        log("resa  " + " ".join(f"{h:02d}:{v:.2f}" for h, v in enumerate(c.resa)))
        log("fondo " + " ".join(f"{h:02d}:{v:.0f}" for h, v in enumerate(c.fondo)))
        log(json.dumps(m, ensure_ascii=False))
        return

    import paho.mqtt.client as mqtt
    client = mqtt.Client(mqtt.CallbackAPIVersion.VERSION2, client_id="consigli-pi")
    client.username_pw_set(MQTT_USER, MQTT_PASSWORD)
    client.on_connect = lambda cl, u, f, rc, p: log(f"[mqtt] connected: {rc}")
    client.on_disconnect = lambda cl, u, f, rc, p: log(f"[mqtt] disconnected: {rc}")
    client.reconnect_delay_set(min_delay=2, max_delay=60)
    client.connect_async(MQTT_HOST, MQTT_PORT, keepalive=60)
    client.loop_start()

    mandato, quando = None, -math.inf
    while True:
        adesso = time.time()
        c.presa(adesso)
        try:
            m = c.calcola(adesso)
            corpo = (m["adesso"], m["settimana"])
            # On change, and every RICALCOLO anyway: the page tells a quiet Pi
            # from a dead one by the age of the last message.
            if client.is_connected() and (corpo != mandato or adesso - quando >= RICALCOLO):
                client.publish(TOPIC, json.dumps(m, ensure_ascii=False, separators=(",", ":")), qos=1, retain=True)
                mandato, quando = corpo, adesso
        except Exception as e:          # keep going: the next round may succeed
            log(f"[consigli] {type(e).__name__}: {e}")
        time.sleep(CICLO)


if __name__ == "__main__":
    try:
        main()
    except KeyboardInterrupt:
        log("Stopped.")
