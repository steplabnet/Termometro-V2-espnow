# -*- coding: utf-8 -*-
"""Consumption profiles of the appliances on the Shelly smart plugs (prese.json).

Used by consigli.py, which calls giro() at every round. Each plug's log
(/dev/shm/presa_<key>.db, written by mqtt_receiver.py) is searched for uses of the
appliance: a use starts when the power reaches ACCESO_W and ends when it stays
below for QUIETE. Finished uses are kept, minute by minute, in the `cicli` table
of consigli.db on the SD card: one write per use.

The page (presa.php) says which appliance is on each plug, and which uses to
leave out, in presa_profilo.json; what it shows comes from presa_profilo_<key>.json
in RAM. A use keeps the name it was recorded with, so a plug can be moved from
one appliance to the next and every profile stays.

prenota.py switches a plug off a few seconds after a start, to book the cycle:
those seconds are not a use, so its cut times (in RAM) are read here.
"""

import json
import os
import sqlite3

PRESE = os.path.join(os.path.dirname(os.path.abspath(__file__)), "prese.json")
RAM = os.environ.get("PRESA_RAM", "/dev/shm")       # logs in, states out
CONFIG = os.environ.get("PRESA_CONFIG", "/var/www/html/presa_profilo.json")
PRENOTA = os.environ.get("PRENOTA_RAM", "/dev/shm/prenota.json")

ACCESO_W = 5.0          # W; standby stays below
QUIETE = 15 * 60        # seconds below ACCESO_W that end a use (soaks are shorter)
MIN_WH = 20.0           # less than this is not a use
MIN_DURATA = 3 * 60
MAX_DURATA = 12 * 3600  # longer means always on, not a use
BUCO = 750              # seconds without rows: the receiver was down
SINGHIOZZO = 180        # seconds offline that do not spoil a use (weak Wi-Fi)
INDIETRO = 3 * 86400    # how far back the log is searched after a restart
MEDIA_SU = 10           # last uses in the average
PASSO = 15              # minutes in a step of the profile, as in consigli.py


def cerca(righe, adesso, tagli=()):
    """(finished uses, running use or None, ts from which to look next time).

    righe: (ts, output, online, power, energy) in time order; tagli: when
    prenota.py switched the plug off to book a cycle."""
    finiti, da_qui = [], None
    c = None                # the use being followed
    fermo = False           # the plug was seen idle just before
    e_ferma = None          # its counter at that moment
    nota = None             # (end, output, power, energy) of the last known stretch
    for i, (ts, output, online, power, energy) in enumerate(righe):
        fine = righe[i + 1][0] if i + 1 < len(righe) else adesso
        if online == 0 or power is None:
            if nota is None or fine - nota[0] > SINGHIOZZO:
                # Not known what happened here: a use with a hole is no profile.
                c, fermo, nota = None, False, None
                continue
            output, power, energy = nota[1:]        # it went on as before
        elif fine - ts > BUCO:
            c, fermo, nota = None, False, None
            continue
        else:
            power = 0.0 if output == 0 else power
            nota = (fine, output, power, energy)
            if c is not None and output == 0 and any(-5 <= ts - t <= 60 for t in tagli):
                c = None        # booked, not used: the cycle runs later, from its start
        if power >= ACCESO_W:
            if c is None and fermo:
                c = {"da": ts, "e0": e_ferma, "pezzi": [], "a": ts, "interrotto": False}
            if c is not None:
                c["pezzi"].append((ts, fine, power))
                c["a"] = fine
            fermo = False
        else:
            if c is not None:
                if output == 0 and ts == c["a"]:
                    c["interrotto"] = True      # switched off while it was working
                c["pezzi"].append((ts, fine, power))
                if energy is not None:
                    c["e1"] = energy
                if fine - c["a"] >= QUIETE:
                    finiti.append(c)
                    c = None
            if c is None:
                fermo, e_ferma, da_qui = True, energy, ts
        if c is not None and energy is not None:
            c["e1"] = energy
    return finiti, c, da_qui


def curva(c):
    """Mean W of each minute of a use."""
    n = max(1, -(-(c["a"] - c["da"]) // 60))
    wh = [0.0] * n
    for a, b, w in c["pezzi"]:
        b = min(b, c["a"])
        while a < b:
            k = (a - c["da"]) // 60
            x = min(b, c["da"] + (k + 1) * 60)
            wh[k] += w * (x - a) / 60
            a = x
    # The plug's own counter sees what falls between two readings: trust it for
    # the total, unless it was reset or says something else altogether.
    tot = sum(wh) / 60
    if tot > 0 and c.get("e0") is not None and c.get("e1") is not None:
        k = (c["e1"] - c["e0"]) / tot
        if .8 <= k <= 1.25:
            wh = [w * k for w in wh]
    return [round(w, 1) for w in wh]


def media(curve):
    """Mean W of each PASSO minutes over several uses. As long as the median
    use, with the mean energy of them all."""
    quarti = [[sum(v[i:i + PASSO]) / PASSO for i in range(0, len(v), PASSO)] for v in curve]
    n = sorted(len(q) for q in quarti)[len(quarti) // 2]
    out = [sum(q[i] for q in quarti if i < len(q)) / len(quarti) for i in range(n)]
    tot = sum(sum(q) for q in quarti) / len(quarti)
    k = tot / sum(out) if sum(out) > 0 else 1
    return [round(w * k) for w in out]


def leggi_config():
    """({plug: appliance}, {ids of the uses left out, "<plug>:<start>"})"""
    try:
        with open(CONFIG, encoding="utf-8") as f:
            c = json.load(f)
        nomi = {k: str(v).strip() for k, v in dict(c.get("apparecchi") or {}).items()}
        return nomi, {str(x) for x in c.get("scartati") or []}
    except (OSError, ValueError, TypeError, AttributeError):
        return {}, set()


class Profili:
    def __init__(self, con):
        self.con = con
        con.execute("CREATE TABLE IF NOT EXISTS cicli (presa TEXT NOT NULL, da INTEGER NOT NULL, a INTEGER, "
                    "apparecchio TEXT NOT NULL, wh REAL, interrotto INTEGER, curva TEXT, "
                    "PRIMARY KEY (presa, da))")
        con.commit()
        with open(PRESE, encoding="utf-8") as f:
            self.prese = list(json.load(f))
        self.medie = {}         # appliance -> measured profile, for consigli.py
        self.da = {}            # plug -> ts from which to search its log
        self.scartati = set()
        self.calcola_medie(leggi_config()[1])

    def cicli(self, nome, presa, quanti=-1):
        """Last uses of an appliance, whichever plug recorded them; with no name,
        those of the plug still waiting for one."""
        return self.con.execute(
            "SELECT presa || ':' || da, da, a, wh, interrotto, curva FROM cicli "
            "WHERE apparecchio = ? AND (apparecchio <> '' OR presa = ?) ORDER BY da DESC LIMIT ?",
            (nome, presa, quanti)).fetchall()

    def buoni(self, nome, presa=""):
        return [json.loads(r[5]) for r in self.cicli(nome, presa)
                if not r[4] and r[0] not in self.scartati][:MEDIA_SU]

    def calcola_medie(self, scartati):
        self.scartati = scartati
        self.medie = {}
        for (nome,) in self.con.execute("SELECT DISTINCT apparecchio FROM cicli WHERE apparecchio <> ''").fetchall():
            v = self.buoni(nome)
            if v:
                self.medie[nome] = media(v)

    def giro(self, adesso, scelte):
        """Look for new uses and refresh what the page shows. True if a profile
        may have changed."""
        adesso = int(adesso)
        nomi, scartati = leggi_config()
        corsi, nuovi = {}, 0
        for presa in self.prese:
            corsi[presa], n = self.cerca_nuovi(presa, nomi.get(presa, ""), adesso)
            nuovi += n
        self.con.commit()
        cambiato = nuovi > 0 or scartati != self.scartati
        if cambiato:
            self.calcola_medie(scartati)
        for presa in self.prese:
            self.scrivi_stato(presa, adesso, nomi.get(presa, ""), corsi[presa], scelte)
        return cambiato

    def cerca_nuovi(self, presa, nome, adesso):
        """Keep the finished uses in one plug's log: (running use, how many new)."""
        righe, db = [], f"{RAM}/presa_{presa}.db"
        if os.path.exists(db):
            src = sqlite3.connect(f"file:{db}?mode=ro", uri=True, timeout=5)
            try:
                righe = src.execute("SELECT ts, output, online, power, energy FROM presa WHERE ts >= ? "
                                    "ORDER BY ts, rowid", (self.da.get(presa) or adesso - INDIETRO,)).fetchall()
            finally:
                src.close()
        try:
            with open(PRENOTA, encoding="utf-8") as f:
                tagli = json.load(f)["prese"][presa]["tagli"]
        except (OSError, ValueError, KeyError, TypeError):
            tagli = []
        finiti, corso, da = cerca(righe, adesso, tagli)
        nuovi = 0
        for c in finiti:
            v = curva(c)
            wh = sum(v) / 60
            if wh < MIN_WH or not MIN_DURATA <= c["a"] - c["da"] <= MAX_DURATA:
                continue
            nuovi += self.con.execute("INSERT OR IGNORE INTO cicli VALUES (?, ?, ?, ?, ?, ?, ?)", (
                presa, c["da"], c["a"], nome, round(wh, 1), int(c["interrotto"]),
                json.dumps(v, separators=(",", ":")))).rowcount
        # Uses recorded before anyone said what the plug feeds.
        if nome and self.con.execute("SELECT 1 FROM cicli WHERE presa = ? AND apparecchio = '' LIMIT 1",
                                     (presa,)).fetchone():
            nuovi += self.con.execute("UPDATE cicli SET apparecchio = ? WHERE presa = ? AND apparecchio = ''",
                                      (nome, presa)).rowcount
        if da:
            self.da[presa] = da
        return corso, nuovi

    def scrivi_stato(self, presa, adesso, nome, corso, scelte):
        cicli = []
        for uso, da, a, wh, interrotto, testo in self.cicli(nome, presa, MEDIA_SU):
            v = json.loads(testo)
            passo = -(-len(v) // 180)       # at most 180 points for the chart
            cicli.append({"id": uso, "da": da, "a": a, "wh": wh, "picco": round(max(v)),
                          "interrotto": bool(interrotto), "scartato": uso in self.scartati, "passo": passo,
                          "curva": [round(sum(v[i:i + passo]) / len(v[i:i + passo]), 1)
                                    for i in range(0, len(v), passo)]})
        buoni = self.buoni(nome, presa)
        m = media(buoni) if buoni else None
        stato = {
            "ts": adesso, "apparecchio": nome, "scelte": scelte,
            "neiConsigli": nome in scelte and m is not None,
            "corso": corso and {"da": corso["da"], "wh": round(sum(curva(corso)) / 60, 1),
                                "fermoDa": corso["a"] if corso["a"] < adesso else None},
            "media": m and {"cicli": len(buoni), "passo": PASSO, "wh": round(sum(m) * PASSO / 60),
                            "minuti": sorted(len(v) for v in buoni)[len(buoni) // 2], "curva": m},
            "cicli": cicli,
        }
        path = f"{RAM}/presa_profilo_{presa}.json"
        with open(path + ".tmp", "w", encoding="utf-8") as f:
            json.dump(stato, f, ensure_ascii=False, separators=(",", ":"))
        os.replace(path + ".tmp", path)
