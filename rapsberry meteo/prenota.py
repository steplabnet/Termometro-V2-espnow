#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""Booked cycles on the smart plugs (prese.json): service meteo-prenota.

A plug in "libera" watches its appliance. When the power rises above SALITA_W
(the cycle was started) it switches the plug off ATTESA seconds later: the cycle
is now booked ("prenotata"). The plug is switched on again, and the appliance
picks up its programme, when

  - the sun gives AVANZO_W more than the house uses, for AVANZO_PER seconds,
    and the battery holds at least BATT_MIN;
  - or, on a day of little sun (poco_sole(): the PV forecast for the rest of
    the day is less than the battery lacks to be full), between sunrise and
    sunset, when there has been any surplus for AVANZO_PER seconds, whatever
    the battery holds;
  - or at ORA_LIMITE (11:00) local time, the next one after the booking, so a
    cycle booked in the evening runs the next morning;
  - or when the page asks for it ("Avvia adesso"), or the plug is switched on
    by hand.

When those conditions of sun and battery already hold at the start, the plug is
not switched off at all: the cycle simply runs. So it does for the dishwasher
booked from POMERIGGIO (12:00) local until sunset (pomeriggio()), whatever the
sun gives: unless another plug is heating, then it starts once that is over,
if the sun is still up. From then on ("attiva") nothing
is switched off; DURATA after the start the cycle
counts as over and a new rise books again. Two automatic starts are DISTACCO
apart, so two heaters never start together, and none starts by itself while
another plug draws more than CARICO_W (its appliance is heating water): it
waits until that plug has stayed below for CARICO_FINE.

Washing machine after the dishwasher: when the washing machine is booked and
the dishwasher's cycle is running (it started first, or was already on), the
washing machine waits for the end of the dishwasher's TERZO_CALDO-th heating
(3: the acquired profile heats 4 times, the 3rd ends ~47 min after the start,
then ~55 min at 50 W) and starts DOPO_CALDO seconds after it, without the
DISTACCO. That is when the dishwasher's cycle is a daytime one (it started for
the sun or the hour) or the washing machine's own sun or hour has come;
otherwise, or with a programme that heats fewer times, the usual rules hold
once the dishwasher is past its heatings.

If the Pi is down nothing is booked and the appliances simply run. The state
is kept on the SD card (STATO, written only when it changes), so a reboot keeps
the bookings. The pages read RAM (what is shown, rewritten every few seconds)
and write COMANDI (presa.php?setprenota). presa_profilo.py reads the cut times
from RAM, so the few seconds before a booking are not taken for a use.

The phase of a running dishwasher or washing machine cycle (fase_lavastoviglie,
fase_lavatrice) is worked out here too, from the plug's log, for the plug that
presa_profilo.json says feeds the "Lavastoviglie" or the "Lavatrice":
energia.html shows it.

Telegram (the zbot.py bot, its private chat) is told when a cycle is booked,
when it starts and when it ends. The end is the plug's own: the use found by
presa_profilo.cerca() (QUIETE below ACCESO_W) or the phase "Finito", not the
DURATA after which the plug is free again; it is noted in the state
("finito"), so a restart does not tell it twice.

  python3 prenota.py           the service
"""

import json
import math
import os
import sqlite3
import threading
import time
from datetime import datetime, timedelta, timezone
from zoneinfo import ZoneInfo

import presa_profilo

PRESE = os.path.join(os.path.dirname(os.path.abspath(__file__)), "prese.json")
STATO = os.environ.get("PRENOTA_STATO", "/home/admin/Desktop/meteo/prenota.json")
RAM = os.environ.get("PRENOTA_RAM", "/dev/shm/prenota.json")
COMANDI = os.environ.get("PRENOTA_CMD", "/var/www/html/prenota_cmd.json")
CICLI_DB = os.environ.get("CONSIGLI_DB", "/home/admin/Desktop/meteo/consigli.db")   # presa_profilo.py's uses
ENERGY_LATEST = "/dev/shm/energy_latest.json"
BATTERY_LATEST = "/dev/shm/battery_latest.json"
PREVISTO = "/dev/shm/pv_previsto.json"   # consigli.py: today's PV forecast

MQTT_HOST = "stazionemeteo.local"       # local broker, as mqtt_receiver.py
MQTT_PORT = 1883
MQTT_USER = "stzionemeteo"
MQTT_PASSWORD = "78f25d_78"

TZ = ZoneInfo("Europe/Rome")
SALITA_W = 5.0          # W; a cycle starts above (as ACCESO_W in presa_profilo.py)
ATTESA = 10             # s from the rise to the cut
AVANZO_W = 1000.0       # W of sun over what the house uses...
AVANZO_PER = 300        # ...for this many seconds in a row
BATT_MIN = 25.0         # % of battery needed too
BATTERIA_WH = 5120      # Venus E 3.0, as BATTERY_WH in shelly_emulator.py
PREVISTO_MAX_ETA = 6 * 3600     # s; an older weather download is not used
POMERIGGIO = 12         # local hour from which a dishwasher booked starts at once, until sunset
LAT, LON = 46.0186, 11.9931     # house, as in shelly_emulator.py: the sunset
TRAMONTO = -0.833       # degrees of sun elevation at sunset
ORA_LIMITE = 11         # local hour at which a booked cycle starts anyway
DURATA = 4 * 3600       # s after the start: the cycle is over
DISTACCO = 30 * 60      # s between two automatic starts
RITARDO_MAX = 8 * 3600  # a start missed by more (Pi down) moves to the next day
LETTURA_MAX_ETA = 60    # s; older energy readings are not "now"
PV_ZERO = 10.0          # W; below this the panels are off
RIPROVA = 5             # s between two Switch.Set while the plug has not obeyed
TAGLIO_MAX = 30         # s to obey a cut; then it is taken as switched on by hand
AVVIO_MAX = 20          # s to obey a start before trying again
CARICO_W = 100.0        # W; another plug above this is heating: a booked cycle waits
CARICO_FINE = 120       # s below CARICO_W that end its heating (dips inside it are shorter)
CMD_MAX_ETA = 120       # s; an older request from the page is ignored
GIRO = 1.0
FASE_OGNI = 10          # s between two looks at the phase
CALDO_W = 1000.0        # W; above this the dishwasher is heating its water
CALDO_MIN = 60          # s of heating that count as a heating
CALDO_BUCO = 120        # s below CALDO_W that do not split one heating
GIRI_W = 250.0          # W; washing machine between this and CALDO_W: spinning
GIRI_ORA = 20           # s of it that make the spin of now
GIRI_MIN = 60           # s of it that count as a spin done
GIRI_BUCO = 30          # s outside it that do not split one spin
TERZO_CALDO = 3         # the washing machine starts after this heating of the dishwasher...
DOPO_CALDO = 10         # ...this many s after the dishwasher went below CALDO_W
FINE_DOPO = 180         # s below SALITA_W after a spin: the washing machine is done
SCRIVI_OGNI = 5         # s between two RAM writes when nothing changes


def log(msg):
    print(msg, flush=True)


def ora_txt(ts, adesso):
    """'11:00', 'domani alle 11:00' or '24/12 alle 11:00'."""
    d, oggi = datetime.fromtimestamp(ts, TZ), datetime.fromtimestamp(adesso, TZ).date()
    if d.date() == oggi:
        return f"alle {d:%H:%M}"
    if d.date() == oggi + timedelta(days=1):
        return f"domani alle {d:%H:%M}"
    return f"il {d:%d/%m} alle {d:%H:%M}"


def durata_txt(s):
    m = max(1, round(s / 60))
    return f"{m // 60} h {m % 60:02d} min" if m >= 60 else f"{m} min"


class Telegram:
    """Messages to the zbot.py bot, sent by a thread so the plugs never wait on
    the network; a failed one is tried again for a few minutes, then dropped."""

    def __init__(self):
        import queue
        from zbot import BOT_TOKEN, CHAT_ID     # /var/www/html, as alarm_watcher.py
        self.url, self.chat = f"https://api.telegram.org/bot{BOT_TOKEN}/sendMessage", CHAT_ID
        self.coda = queue.Queue()
        threading.Thread(target=self.lavora, daemon=True).start()

    def __call__(self, testo):
        log(f"[telegram] {testo}")
        self.coda.put(testo)

    def lavora(self):
        import requests
        while True:
            testo = self.coda.get()
            for attesa in (0, 10, 30, 60, 120, 300):
                time.sleep(attesa)
                try:
                    r = requests.post(self.url, data={"chat_id": self.chat, "text": testo}, timeout=10)
                    if r.ok:
                        break
                    log(f"[telegram] {r.status_code}: {r.text[:200]}")
                    if r.status_code < 500 and r.status_code != 429:
                        break           # a wrong request does not get better
                except requests.exceptions.RequestException as e:
                    log(f"[telegram] {e}")


def sun_elevation(ts, lat=LAT, lon=LON):
    """Elevation of the sun in degrees at unix time ts (within ~0.5 degrees),
    as in shelly_emulator.py."""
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


def pomeriggio(ts):
    """From POMERIGGIO local to sunset."""
    return datetime.fromtimestamp(ts, TZ).hour >= POMERIGGIO and sun_elevation(ts) > TRAMONTO


def prossimo_limite(ts):
    """The first ORA_LIMITE:00 local after ts."""
    d = datetime.fromtimestamp(ts, TZ)
    t = d.replace(hour=ORA_LIMITE, minute=0, second=0, microsecond=0)
    if t <= d:
        t = (t + timedelta(days=1)).replace(hour=ORA_LIMITE)
    return int(t.timestamp())


def leggi_json(path):
    try:
        with open(path, encoding="utf-8") as f:
            v = json.load(f)
        return v if isinstance(v, dict) else {}
    except (OSError, ValueError):
        return {}


def scrivi_json(path, v, disco=False):
    """Atomic write; disco: also down to the SD card, so a power cut right after
    does not lose a booking."""
    tmp = f"{path}.{os.getpid()}.tmp"
    with open(tmp, "w", encoding="utf-8") as f:
        json.dump(v, f, ensure_ascii=False, separators=(",", ":"))
        if disco:
            f.flush()
            os.fsync(f.fileno())
    os.replace(tmp, path)
    if disco:
        d = os.open(os.path.dirname(path) or ".", os.O_RDONLY)
        try:
            os.fsync(d)
        finally:
            os.close(d)


def lettura(path, adesso):
    r = leggi_json(path)
    try:
        t = datetime.strptime(r["timestamp"], "%Y-%m-%dT%H:%M:%SZ").replace(tzinfo=timezone.utc).timestamp()
    except (KeyError, TypeError, ValueError):
        return {}
    return r if adesso - t <= LETTURA_MAX_ETA else {}


def riscaldamenti(pezzi, minimo=CALDO_MIN, da=CALDO_W, a_w=float("inf"), buco=CALDO_BUCO):
    """[(start, end)] of the heatings in a use's pieces (ts, end, W); with da,
    a_w and buco, of any stretch drawing between da and a_w."""
    out = []
    for a, b, w in pezzi:
        if not da <= w < a_w:
            continue
        if out and a - out[-1][1] <= buco:
            out[-1][1] = b
        else:
            out.append([a, b])
    return [(a, b) for a, b in out if b - a >= minimo]


def riscaldamenti_curva(v):
    """How many heatings in a recorded use (mean W of each minute)."""
    return len(riscaldamenti([(60 * i, 60 * (i + 1), w) for i, w in enumerate(v)]))


def profilo_lavastoviglie(path=None):
    """(heatings of the dishwasher's last uses, s from its start to the end of
    its TERZO_CALDO-th heating), each the median of up to 3, or None."""
    try:
        con = sqlite3.connect(f"file:{path or CICLI_DB}?mode=ro", uri=True, timeout=5)
        try:
            curve = [json.loads(c) for (c,) in con.execute(
                "SELECT curva FROM cicli WHERE apparecchio = 'Lavastoviglie' AND NOT interrotto "
                "ORDER BY da DESC LIMIT 3")]
        finally:
            con.close()
    except (sqlite3.Error, ValueError, TypeError):
        return None, None
    n, terzo = [], []
    for v in curve:
        r = riscaldamenti([(60 * i, 60 * (i + 1), w) for i, w in enumerate(v)])
        if r:
            n.append(len(r))
        if len(r) >= TERZO_CALDO:
            terzo.append(r[TERZO_CALDO - 1][1])
    mediana = lambda x: sorted(x)[len(x) // 2] if x else None
    return mediana(n), mediana(terzo)


def attesi(path=None):
    """Heatings of the dishwasher's last uses (median of up to 3), or None."""
    return profilo_lavastoviglie(path)[0]


def ferma(finiti, adesso, partita):
    """No use running: the phase of a started cycle that is over or did not resume."""
    if partita is None:
        return None
    if any(c["a"] >= partita for c in finiti):
        return "Finito"
    return "Ferma" if adesso - partita > 300 else "Sta partendo"


def fase_lavatrice(righe, adesso, tagli, partita=None, n=None):
    """Phase of the washing machine's cycle now, or None. Heating above
    CALDO_W, spinning between GIRI_W and CALDO_W; before the first spin it is
    washing, after it rinsing (short spins between rinses), and once it has
    stayed quiet for FINE_DOPO after a spin it is over."""
    finiti, corso, _ = presa_profilo.cerca(righe, adesso, tagli)
    if corso is None:
        return ferma(finiti, adesso, partita)
    pezzi = corso["pezzi"]
    caldo = riscaldamenti(pezzi, 0)
    if caldo and adesso - caldo[-1][1] <= CALDO_BUCO and (
            pezzi[-1][2] >= CALDO_W or caldo[-1][1] - caldo[-1][0] >= CALDO_MIN):
        return "Riscalda l'acqua"
    giri = riscaldamenti(pezzi, 0, GIRI_W, CALDO_W, GIRI_BUCO)
    if giri and adesso - giri[-1][1] <= GIRI_BUCO and giri[-1][1] - giri[-1][0] >= GIRI_ORA:
        return "Centrifuga"
    fatti = [g for g in giri if g[1] - g[0] >= GIRI_MIN]
    if not fatti:
        return "Lavaggio"
    # Quiet since the last spin: the end (the plug log says when it last drew).
    ultimo = max((b for a, b, w in pezzi if w >= SALITA_W), default=corso["da"])
    if ultimo >= fatti[-1][1] - GIRI_BUCO and adesso - ultimo >= FINE_DOPO:
        return "Finito"
    return "Risciacqui"


FASI = {"Lavastoviglie": None, "Lavatrice": fase_lavatrice}     # filled below


def fase_lavastoviglie(righe, adesso, tagli, partita=None, n=None):
    """Phase of the cycle now, from the plug log rows, or None.

    The heatings mark it (above CALDO_W; a dip shorter than CALDO_BUCO does
    not end one). n: how many a whole use has had (attesi()): the last of
    them heats the final rinse and the drying follows. Without it only the
    first is named, the wash."""
    finiti, corso, _ = presa_profilo.cerca(righe, adesso, tagli)
    if corso is None:
        return ferma(finiti, adesso, partita)
    r = riscaldamenti(corso["pezzi"])
    tutti = riscaldamenti(corso["pezzi"], 0)
    # Heating now (counted at once), or in a short dip of a heating.
    ora = tutti and adesso - tutti[-1][1] <= CALDO_BUCO and (
        corso["pezzi"][-1][2] >= CALDO_W or tutti[-1][1] - tutti[-1][0] >= CALDO_MIN)
    k = len(r) + (1 if ora and tutti[-1][1] - tutti[-1][0] < CALDO_MIN else 0)
    if ora:
        if n and k >= n and n > 1:
            return "Risciacquo caldo"
        return "Lavaggio caldo" if k == 1 else "Riscalda l'acqua"
    if k == 0:
        return "Prelavaggio"
    return "Asciugatura" if n and k >= n else "Lavaggio e risciacqui"


FASI["Lavastoviglie"] = fase_lavastoviglie


def adesso_casa(adesso):
    """(W of sun over what the house uses, battery %), each None when not known.
    The battery charging is not "use": that is where the surplus goes now."""
    e, b = lettura(ENERGY_LATEST, adesso), lettura(BATTERY_LATEST, adesso)
    pv, rete, soc = e.get("pv_power"), e.get("grid_power"), b.get("soc")
    soc = float(soc) if isinstance(soc, (int, float)) else None
    if not isinstance(pv, (int, float)) or not isinstance(rete, (int, float)):
        return None, soc
    pv = 0.0 if pv < PV_ZERO else float(pv)
    ac = b.get("ac_power")
    ac = float(ac) if isinstance(ac, (int, float)) else 0.0     # > 0: the battery is giving
    return pv - max(0.0, pv + rete + ac), soc


def poco_sole(adesso, soc):
    """Sun up, and the PV forecast for the rest of the day is less than what
    the battery lacks to be full; False without a fresh forecast or SoC."""
    if soc is None or sun_elevation(adesso) <= TRAMONTO:
        return False
    f = leggi_json(PREVISTO)
    resto, meteo = f.get("resto_wh"), f.get("meteo")
    if (f.get("giorno") != f"{datetime.fromtimestamp(adesso, TZ):%Y-%m-%d}"
            or not isinstance(resto, (int, float)) or not isinstance(meteo, (int, float))
            or adesso - meteo > PREVISTO_MAX_ETA):
        return False
    return resto < (100 - soc) / 100 * BATTERIA_WH


class Presa:
    """What the plug says (MQTT) plus what this service is doing with it."""

    def __init__(self, key, p):
        self.key, self.nome, self.topic = key, str(p.get("nome", key)), str(p["topic"])
        self.output = self.power = self.online = None
        self.armata = False     # seen below SALITA_W while on: a rise is a start
        self.salita = None      # when the rise was seen
        self.taglio = None      # when the cut was asked, until the plug is off
        self.avvio = None       # (when, why) a start was asked, until the plug is on
        self.inviato = 0.0      # last Switch.Set sent
        self.forza = False
        self.riarma = None      # cancelled: when the plug was asked on again, armed at once
        self.tagli = []         # cut times, for presa_profilo.py
        self.carico = None      # last time it drew more than CARICO_W
        self.sotto_caldo = None  # since when it draws below CALDO_W (None: above, or not known)


class Prenota:
    def __init__(self, prese, send, stato=None, avvisa=None):
        """prese: {key: prese.json entry}; send(presa, on): publish a Switch.Set;
        avvisa(text): a message for the user (Telegram), None for none."""
        self.prese = {k: Presa(k, p) for k, p in prese.items()}
        self.send = send
        self.avvisa = avvisa
        s = stato if stato is not None else leggi_json(STATO)
        self.stato = {k: dict(s.get("prese", {}).get(k) or {"stato": "libera"}) for k in self.prese}
        self.ultimo_avvio = int(s.get("ultimoAvvio") or 0)
        self.cmd_fatti = dict(s.get("cmdFatti") or {})
        self.disattivate = set(s.get("disattivate") or [])
        self.avanzo, self.soc, self.sopra_da = None, None, None
        self.surplus_da = None  # since when there is any surplus, on a day of little sun
        self.cmd_mtime = None
        self.cambiato = False
        self.fasi = {}          # plug -> phase of the dishwasher on it
        self.caldi = {}         # dishwasher plug -> {"da": start of its use, "caldi": [(a, b)]}
        self.attesi, self.terzo = None, None     # profilo_lavastoviglie()
        self.lock = threading.Lock()

    # ── what the plug says ──
    def messaggio(self, presa, leaf, raw):
        if leaf == "online":
            s = raw.strip().lower()
            if s in ("true", "false"):
                presa.online = s == "true"
                if not presa.online:
                    presa.armata, presa.salita = False, None
            return
        try:
            v = json.loads(raw)
        except ValueError:
            return
        if not isinstance(v, dict):
            return
        if leaf == "status/switch:0":
            sw = v
        elif leaf == "events/rpc" and v.get("method") == "NotifyStatus":
            sw = (v.get("params") or {}).get("switch:0")
        elif leaf == "prenota/rpc" and isinstance(v.get("result"), dict):
            sw = v["result"].get("switch:0")
        else:
            return
        if not isinstance(sw, dict):
            return
        presa.online = True
        if isinstance(sw.get("output"), bool):
            presa.output = sw["output"]
        if isinstance(sw.get("apower"), (int, float)):
            presa.power = float(sw["apower"])

    # ── the page ──
    def comandi(self, adesso):
        try:
            m = os.stat(COMANDI).st_mtime
        except OSError:
            return
        if m == self.cmd_mtime:
            return
        self.cmd_mtime = m
        c = leggi_json(COMANDI)
        for k in self.prese:
            v = c.get(k) if isinstance(c.get(k), dict) else {}
            off = v.get("attiva") is False
            if off != (k in self.disattivate):
                (self.disattivate.add if off else self.disattivate.discard)(k)
                log(f"[{k}] prenotazione automatica {'disattivata' if off else 'attivata'}")
                if off:
                    self.passa(k, "libera", adesso)
                self.cambiato = True
            ts = v.get("cmdTs")
            if not isinstance(ts, (int, float)) or ts <= self.cmd_fatti.get(k, 0):
                continue
            self.cmd_fatti[k] = ts
            self.cambiato = True
            if adesso - ts > CMD_MAX_ETA:
                continue
            cmd, st = v.get("cmd"), self.stato[k]["stato"]
            log(f"[{k}] dalla pagina: {cmd} ({st})")
            if cmd == "forza" and st == "prenotata":
                self.prese[k].forza = True
            elif cmd == "annulla" and st == "prenotata":
                # The plug goes on again, ready: the next start books anew. An
                # appliance that resumes by itself is booked again at once.
                self.passa(k, "libera", adesso)
                p = self.prese[k]
                p.riarma, p.inviato = adesso, 0.0
                self.comanda(p, True, adesso)
            elif cmd == "fine" and st == "attiva":
                self.passa(k, "libera", adesso)

    # ── the machine ──
    def passa(self, k, stato, adesso, **campi):
        p = self.prese[k]
        prima = self.stato[k].get("stato")
        self.stato[k] = {"stato": stato, **campi}
        p.salita = p.avvio = p.riarma = None
        p.armata = p.forza = False
        if stato != "prenotata":
            p.taglio = None
        self.cambiato = True
        log(f"[{k}] {prima} -> {stato} {campi}")
        self.racconta(k, prima, stato, adesso)

    def nome(self, k):
        """What the plug feeds now (presa.php), else its name in prese.json."""
        return presa_profilo.leggi_config()[0].get(k) or self.prese[k].nome

    def racconta(self, k, prima, stato, adesso):
        """The Telegram message for a change of state, if it is one to tell."""
        if self.avvisa is None:
            return
        s, n = self.stato[k], self.nome(k)
        sole = f"il sole dà {AVANZO_W / 1000:g} kW più dei consumi per {AVANZO_PER // 60} min con la batteria almeno al {BATT_MIN:g}%"
        if poco_sole(adesso, self.soc):
            sole = f"c'è surplus da {AVANZO_PER // 60} min (oggi il sole previsto non basta a riempire la batteria)"
        if prima == "libera" and stato == "prenotata":
            t = self.partenze(adesso).get(k) or s.get("entro") or adesso
            lv = self.dopo_lavastoviglie(k)
            if lv:
                testo = (f"🕒 {n} prenotata. Parte {DOPO_CALDO} s dopo il {TERZO_CALDO}° riscaldamento "
                         f"della {self.nome(lv).lower()}, verso {ora_txt(t, adesso).removeprefix('alle ')}.")
            elif n == "Lavastoviglie" and pomeriggio(adesso) and self.scalda(k, adesso):
                testo = f"🕒 {n} prenotata. Parte appena {self.scalda(k, adesso).lower()} finisce di scaldare, se prima del tramonto."
            else:
                testo = f"🕒 {n} prenotata. Parte quando {sole}, al più tardi {ora_txt(t, adesso)}."
        elif stato == "attiva" and prima == "libera" and s.get("come") == "sole":
            testo = f"▶️ {n} partita subito, senza prenotazione: c'è abbastanza sole{self.energia()}."
        elif stato == "attiva" and prima == "libera" and s.get("come") == "pomeriggio":
            testo = f"▶️ {n} partita subito, senza prenotazione: è pomeriggio, prima del tramonto."
        elif stato == "attiva" and prima == "libera" and s.get("come") == "surplus":
            testo = f"▶️ {n} partita subito, senza prenotazione: c'è surplus e il sole previsto non basta a riempire la batteria."
        elif stato == "attiva" and prima == "prenotata":
            perche = {"sole": f"c'è abbastanza sole{self.energia()}",
                      "surplus": "c'è surplus e il sole previsto non basta a riempire la batteria",
                      "ora": f"è arrivata l'ora limite delle {ORA_LIMITE}:00",
                      "forzata": "avviata dalla pagina", "manuale": "presa accesa a mano",
                      "pomeriggio": "prenotata nel pomeriggio, prima del tramonto",
                      "lavastoviglie": f"la lavastoviglie ha finito il {TERZO_CALDO}° riscaldamento"}.get(s.get("come"), s.get("come"))
            testo = f"▶️ {n} partita {ora_txt(adesso, adesso)}: {perche}."
        else:
            return
        try:
            self.avvisa(testo)
        except Exception as e:
            log(f"[telegram] {type(e).__name__}: {e}")

    def energia(self):
        if self.avanzo is None or self.soc is None:
            return ""
        return f" ({self.avanzo / 1000:.1f} kW in più, batteria {self.soc:.0f}%)".replace(".", ",")

    def guarda_fine(self, adesso, ram=presa_profilo.RAM):
        """Tell once that a started cycle is over: its use in the plug log ends
        after the start (QUIETE quiet), or its phase already says "Finito"."""
        for k, p in self.prese.items():
            s = self.stato[k]
            if s["stato"] != "attiva" or s.get("finito") or not s.get("partita"):
                continue
            db = f"{ram}/presa_{k}.db"
            if not os.path.exists(db):
                continue
            con = sqlite3.connect(f"file:{db}?mode=ro", uri=True, timeout=5)
            try:
                righe = con.execute("SELECT ts, output, online, power, energy FROM presa WHERE ts >= ? "
                                    "ORDER BY ts, rowid", (int(s["partita"]) - 600,)).fetchall()
            finally:
                con.close()
            finiti, corso, _ = presa_profilo.cerca(righe, int(adesso), p.tagli)
            uso = next((c for c in finiti if c["a"] >= s["partita"]), None)
            if uso is None and not (self.fasi.get(k) == "Finito" and corso is not None):
                continue
            c = uso or corso
            wh = sum(presa_profilo.curva(c)) / 60
            with self.lock:
                if self.stato[k] is not s:
                    continue        # it changed meanwhile
                s["finito"] = int(c["a"])
                self.cambiato = True
            log(f"[{k}] cycle over at {datetime.fromtimestamp(c['a'], TZ):%H:%M} ({wh:.0f} Wh)")
            if self.avvisa is not None:
                kwh = f"{wh / 1000:.2f}".replace(".", ",")
                self.avvisa(f"✅ {self.nome(k)} finita {ora_txt(c['a'], adesso)}: "
                            f"{durata_txt(c['a'] - c['da'])}, {kwh} kWh.")

    def comanda(self, p, on, adesso):
        if adesso - p.inviato >= RIPROVA:
            p.inviato = adesso
            self.send(p, on)

    def giro(self, adesso):
        with self.lock:
            self.comandi(adesso)
            a, self.soc = adesso_casa(adesso)
            self.avanzo = a
            if a is None or a < AVANZO_W or self.soc is None or self.soc < BATT_MIN:
                self.sopra_da = None
            elif self.sopra_da is None:
                self.sopra_da = adesso
            if a is None or a <= 0 or not poco_sole(adesso, self.soc):
                self.surplus_da = None
            elif self.surplus_da is None:
                self.surplus_da = adesso
            for p in self.prese.values():
                if p.online and p.output and p.power is not None and p.power > CARICO_W:
                    p.carico = adesso
                if p.online is False or p.output is False or (p.power is not None and p.power < CALDO_W):
                    if p.sotto_caldo is None:
                        p.sotto_caldo = adesso
                elif p.power is not None:
                    p.sotto_caldo = None
            # The first booked starts first.
            for k in sorted(self.prese, key=lambda k: self.stato[k].get("da") or 0):
                st = self.stato[k]["stato"]
                if k in self.disattivate:
                    if st != "libera":
                        self.passa(k, "libera", adesso)
                    continue
                getattr(self, "g_" + st, self.g_libera)(k, self.prese[k], adesso)

    def g_libera(self, k, p, adesso):
        if self.stato[k].get("stato") != "libera":
            self.passa(k, "libera", adesso)
        if p.riarma is not None:
            if p.output is True:
                p.riarma, p.armata = None, True     # whatever it draws now is a start
            elif adesso - p.riarma < AVVIO_MAX:
                self.comanda(p, True, adesso)
                return
            else:
                p.riarma = None
                log(f"[{k}] did not switch on again after the cancel")
        if not p.online or p.output is not True or p.power is None:
            p.armata, p.salita = False, None
            return
        if p.salita is None:
            if p.power < SALITA_W:
                p.armata = True
                return
            if not p.armata:
                return
            p.salita = adesso
            log(f"[{k}] start seen ({p.power:.1f} W): off in {ATTESA} s")
        if adesso - p.salita >= ATTESA:
            sole = "sole" if self.sole_ok(adesso) else "surplus" if self.surplus_ok(adesso) else None
            if sole and not self.scalda(k, adesso) and not self.dopo_lavastoviglie(k):
                # Nothing to wait for: no off and on again.
                self.ultimo_avvio = int(adesso)
                self.passa(k, "attiva", adesso, da=int(adesso), partita=int(p.salita), come=sole)
                return
            if self.nome(k) == "Lavastoviglie" and pomeriggio(adesso) and not self.scalda(k, adesso):
                self.ultimo_avvio = int(adesso)
                self.passa(k, "attiva", adesso, da=int(adesso), partita=int(p.salita), come="pomeriggio")
                return
            self.passa(k, "prenotata", adesso, da=int(adesso), entro=prossimo_limite(adesso))
            p.taglio = adesso
            p.tagli = [t for t in p.tagli if adesso - t < 3 * 86400][-19:] + [int(adesso)]
            p.inviato = 0.0
            self.comanda(p, False, adesso)

    def scalda(self, k, adesso):
        """The name of another plug whose appliance is heating, or None."""
        return next((p.nome for j, p in self.prese.items()
                     if j != k and p.carico is not None and adesso - p.carico < CARICO_FINE), None)

    def dopo_lavastoviglie(self, k):
        """The dishwasher's plug when k feeds the washing machine and the
        dishwasher's cycle is running, else None."""
        nomi = presa_profilo.leggi_config()[0]
        if nomi.get(k) != "Lavatrice":
            return None
        return next((j for j, n in nomi.items() if n == "Lavastoviglie" and j != k and j in self.prese
                     and self.caldi.get(j) and self.stato[j]["stato"] != "prenotata"), None)

    def terzo_finito(self, j, adesso):
        """The dishwasher on j is past its TERZO_CALDO-th heating by DOPO_CALDO s."""
        c, p = self.caldi[j]["caldi"], self.prese[j]
        return (len(c) >= TERZO_CALDO and p.sotto_caldo is not None
                and p.sotto_caldo > c[TERZO_CALDO - 1][0] and adesso - p.sotto_caldo >= DOPO_CALDO)

    def giorno_ok(self, j, k, adesso):
        """The washing machine on k may go with the dishwasher on j: its cycle
        started for the sun, the hour or the afternoon, or k's own sun or hour has come."""
        s = self.stato[j]
        if s["stato"] == "attiva" and s.get("come") in ("sole", "surplus", "ora", "pomeriggio"):
            return True
        entro = int(self.stato[k].get("entro") or prossimo_limite(self.stato[k].get("da") or adesso))
        return adesso >= entro or any(da is not None and adesso - da >= AVANZO_PER
                                      for da in (self.sopra_da, self.surplus_da))

    def sole_ok(self, adesso):
        return (self.sopra_da is not None and adesso - self.sopra_da >= AVANZO_PER
                and adesso - self.ultimo_avvio >= DISTACCO)

    def surplus_ok(self, adesso):
        """As sole_ok(), on a day of little sun: any surplus will do."""
        return (self.surplus_da is not None and adesso - self.surplus_da >= AVANZO_PER
                and adesso - self.ultimo_avvio >= DISTACCO)

    def g_prenotata(self, k, p, adesso):
        s = self.stato[k]
        if p.output is True:
            if p.taglio is not None and adesso - p.taglio < TAGLIO_MAX:
                self.comanda(p, False, adesso)
                return
            perche = p.avvio[1] if p.avvio else "manuale"
            self.passa(k, "attiva", adesso, da=s.get("da"), partita=int(adesso), come=perche)
            if perche != "forzata" and perche != "manuale":
                self.ultimo_avvio = int(adesso)
            return
        if p.output is False:
            p.taglio = None
        if p.avvio is not None:
            if adesso - p.avvio[0] < AVVIO_MAX:
                self.comanda(p, True, adesso)
                return
            p.avvio = None              # not obeyed: decide again
        entro = int(s.get("entro") or prossimo_limite(s.get("da") or adesso))
        if adesso - entro > RITARDO_MAX:
            # The Pi was down at the time: start at the next one, in daylight.
            s["entro"] = prossimo_limite(adesso)
            self.cambiato = True
            log(f"[{k}] start of {datetime.fromtimestamp(entro, TZ):%d/%m %H:%M} missed: moved on")
            return
        perche = None
        lv = self.dopo_lavastoviglie(k)
        dopo = lv and self.terzo_finito(lv, adesso)
        if p.forza:
            perche = "forzata"
        elif dopo and self.giorno_ok(lv, k, adesso):
            perche = "lavastoviglie"
        elif lv and not dopo:
            pass                        # wait for the dishwasher's TERZO_CALDO-th heating
        elif self.scalda(k, adesso):
            pass                        # wait for the other one to stop heating
        elif self.nome(k) == "Lavastoviglie" and pomeriggio(adesso) and pomeriggio(s.get("da") or 0):
            perche = "pomeriggio"       # booked in the afternoon while another plug was heating
        elif adesso >= entro and adesso - self.ultimo_avvio >= DISTACCO:
            perche = "ora"
        elif self.sole_ok(adesso):
            perche = "sole"
        elif self.surplus_ok(adesso):
            perche = "surplus"
        if perche and p.online:
            if perche != "forzata":
                self.ultimo_avvio = int(adesso)     # the next one waits even if this fails
            p.avvio = (adesso, perche)
            p.inviato = 0.0
            log(f"[{k}] start: {perche} (surplus {self.avanzo} W, battery {self.soc} %)")
            self.comanda(p, True, adesso)

    def g_attiva(self, k, p, adesso):
        if adesso - (self.stato[k].get("partita") or adesso) >= DURATA:
            self.passa(k, "libera", adesso)

    def guarda_fasi(self, adesso, ram=presa_profilo.RAM):
        nomi = presa_profilo.leggi_config()[0]
        if adesso - getattr(self, "attesi_ts", 0) >= 600:
            self.attesi_ts = adesso
            self.attesi, self.terzo = profilo_lavastoviglie()
        fasi, caldi = {}, {}
        for k, p in self.prese.items():
            s = self.stato[k]
            if nomi.get(k) not in FASI or s["stato"] == "prenotata":
                continue
            partita = s.get("partita") if s["stato"] == "attiva" else None
            db = f"{ram}/presa_{k}.db"
            if not os.path.exists(db):
                continue
            con = sqlite3.connect(f"file:{db}?mode=ro", uri=True, timeout=5)
            try:
                righe = con.execute("SELECT ts, output, online, power, energy FROM presa WHERE ts >= ? "
                                    "ORDER BY ts, rowid", (int(adesso) - 6 * 3600,)).fetchall()
            finally:
                con.close()
            f = FASI[nomi[k]](righe, int(adesso), p.tagli, partita, self.attesi)
            if f:
                fasi[k] = f
            if nomi[k] == "Lavastoviglie":
                corso = presa_profilo.cerca(righe, int(adesso), p.tagli)[1]
                if corso is not None:
                    caldi[k] = {"da": corso["da"], "caldi": riscaldamenti(corso["pezzi"])}
        with self.lock:
            if fasi != self.fasi:
                log(f"[fase] {fasi}")
            self.fasi = fasi
            if {j: len(c["caldi"]) for j, c in caldi.items()} != {j: len(c["caldi"]) for j, c in self.caldi.items()}:
                log(f"[caldi] {caldi}")
            self.caldi = caldi

    # ── out ──
    def salvato(self):
        return {"prese": self.stato, "ultimoAvvio": self.ultimo_avvio,
                "cmdFatti": self.cmd_fatti, "disattivate": sorted(self.disattivate)}

    def partenze(self, adesso):
        """{plug: when its booked cycle starts if the sun does not come first}:
        its ORA_LIMITE, DISTACCO after the start before it, in booking order."""
        out, dopo = {}, self.ultimo_avvio + DISTACCO
        for k in sorted(self.prese, key=lambda k: self.stato[k].get("da") or 0):
            s = self.stato[k]
            if s["stato"] != "prenotata" or k in self.disattivate:
                continue
            lv = self.dopo_lavastoviglie(k)
            if lv:
                t = max(self.stima_terzo(lv, adesso), int(adesso))
                if not self.giorno_ok(lv, k, max(t, adesso)):
                    t = max(int(s.get("entro") or 0), t)
            else:
                t = max(int(s.get("entro") or 0), dopo, int(adesso))
            out[k] = t
            dopo = t + DISTACCO
        return out

    def stima_terzo(self, j, adesso):
        """When the dishwasher on j will be past its TERZO_CALDO-th heating."""
        c, p = self.caldi[j], self.prese[j]
        if len(c["caldi"]) >= TERZO_CALDO and p.sotto_caldo and p.sotto_caldo > c["caldi"][TERZO_CALDO - 1][0]:
            return int(p.sotto_caldo + DOPO_CALDO)
        # From the profile (48 min without one); a slower cycle: some time more.
        return int(max(c["da"] + (self.terzo or 48 * 60), adesso + 60) + DOPO_CALDO)

    def mostra(self, adesso):
        prese, partenze = {}, self.partenze(adesso)
        for k, p in self.prese.items():
            s = self.stato[k]
            v = {"nome": p.nome, "attiva": k not in self.disattivate, "stato": s["stato"],
                 "online": p.online, "output": p.output, "power": p.power, "armata": p.armata,
                 "da": s.get("da"), "entro": s.get("entro"), "partita": s.get("partita"),
                 "fine": s["partita"] + DURATA if s.get("partita") else None, "come": s.get("come"),
                 "cmdTs": self.cmd_fatti.get(k), "tagli": p.tagli, "fase": self.fasi.get(k)}
            if s["stato"] == "prenotata":
                v["attesa"] = self.ultimo_avvio + DISTACCO if adesso - self.ultimo_avvio < DISTACCO else None
                v["avvio"] = p.avvio[1] if p.avvio else ("forzata" if p.forza else None)
                v["partenza"] = partenze.get(k)
                v["aspetta"] = self.scalda(k, adesso)
                lv = self.dopo_lavastoviglie(k)
                if lv:
                    v["aspetta"] = self.nome(lv)
                    v["dopoCaldo"] = {"nome": self.nome(lv), "n": TERZO_CALDO,
                                      "fatti": len(self.caldi[lv]["caldi"]), "stima": partenze.get(k)}
            prese[k] = v
        return {"ts": int(adesso), "avanzo": None if self.avanzo is None else round(self.avanzo),
                "soc": self.soc, "battMin": BATT_MIN,
                "sopraDa": self.sopra_da and int(self.sopra_da),
                "surplusDa": self.surplus_da and int(self.surplus_da), "soglia": AVANZO_W, "per": AVANZO_PER,
                "ora": ORA_LIMITE, "durata": DURATA, "salita": SALITA_W, "attesa": ATTESA, "prese": prese}


def main():
    import paho.mqtt.client as mqtt

    with open(PRESE, encoding="utf-8") as f:
        prese = json.load(f)
    client = mqtt.Client(mqtt.CallbackAPIVersion.VERSION2, client_id="prenota-pi")
    client.username_pw_set(MQTT_USER, MQTT_PASSWORD)
    n = [0]

    def rpc(p, method, params=None):
        n[0] += 1
        client.publish(p.topic + "/rpc", json.dumps(
            {"id": n[0], "src": p.topic + "/prenota", "method": method, "params": params or {}}))

    def send(p, on):
        log(f"[{p.key}] Switch.Set on={on}")
        rpc(p, "Switch.Set", {"id": 0, "on": on})

    try:
        avvisa = Telegram()
    except Exception as e:          # no zbot.py: the bookings work all the same
        log(f"[telegram] off: {type(e).__name__}: {e}")
        avvisa = None
    pr = Prenota(prese, send, avvisa=avvisa)
    per_topic = {p.topic: p for p in pr.prese.values()}

    def on_connect(cl, u, f, rc, props):
        log(f"[mqtt] connected: {rc}")
        for p in pr.prese.values():
            for leaf in ("online", "status/switch:0", "events/rpc", "prenota/rpc"):
                cl.subscribe(f"{p.topic}/{leaf}")
            rpc(p, "Shelly.GetStatus")

    def on_message(cl, u, msg):
        for t, p in per_topic.items():
            if msg.topic.startswith(t + "/"):
                with pr.lock:
                    pr.messaggio(p, msg.topic[len(t) + 1:], msg.payload.decode("utf-8", "replace"))
                return

    client.on_connect = on_connect
    client.on_message = on_message
    client.on_disconnect = lambda cl, u, f, rc, p: log(f"[mqtt] disconnected: {rc}")
    client.reconnect_delay_set(min_delay=2, max_delay=30)
    client.connect_async(MQTT_HOST, MQTT_PORT, keepalive=60)
    client.loop_start()

    scrivi_json(STATO, pr.salvato(), disco=True)     # also shows at once that the SD can be written
    scritto, chiesto, fase = 0.0, time.time(), 0.0
    log(f"Booking on {', '.join(pr.prese)}; state {pr.stato}")
    while True:
        adesso = time.time()
        try:
            pr.giro(adesso)
            if adesso - fase >= FASE_OGNI:
                fase = adesso
                try:
                    pr.guarda_fasi(adesso)
                except (sqlite3.Error, OSError, ValueError) as e:
                    log(f"[fase] {type(e).__name__}: {e}")
                try:
                    pr.guarda_fine(adesso)
                except (sqlite3.Error, OSError, ValueError, KeyError) as e:
                    log(f"[fine] {type(e).__name__}: {e}")
            if pr.cambiato:
                scrivi_json(STATO, pr.salvato(), disco=True)
            if pr.cambiato or adesso - scritto >= SCRIVI_OGNI:
                scrivi_json(RAM, pr.mostra(adesso))
                scritto = adesso
            pr.cambiato = False
            if adesso - chiesto >= 120 and client.is_connected():
                chiesto = adesso        # power is notified on change only: a fresh look now and then
                for p in pr.prese.values():
                    rpc(p, "Shelly.GetStatus")
        except Exception as e:          # keep going: the next round may succeed
            log(f"[prenota] {type(e).__name__}: {e}")
        time.sleep(GIRO)


if __name__ == "__main__":
    try:
        main()
    except KeyboardInterrupt:
        log("Stopped.")
