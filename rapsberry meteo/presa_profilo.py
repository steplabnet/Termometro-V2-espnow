# -*- coding: utf-8 -*-
"""Consumption profile of the appliance on the Shelly smart plug.

Used by consigli.py, which calls giro() at every round. The plug's log
(/dev/shm/presa.db, written by mqtt_receiver.py) is searched for uses of the
appliance: a use starts when the power reaches ACCESO_W and ends when it stays
below for QUIETE. Finished uses are kept, minute by minute, in the `cicli` table
of consigli.db on the SD card: one write per use.

The page (presa.php) says which appliance is on the plug, and which uses to
leave out, in presa_profilo.json; what it shows comes from STATO. A use keeps
the name it was recorded with, so the plug can be moved from one appliance to
the next and every profile stays.
"""

import json
import os
import sqlite3

PRESA_DB = os.environ.get("PRESA_DB", "/dev/shm/presa.db")
CONFIG = os.environ.get("PRESA_CONFIG", "/var/www/html/presa_profilo.json")
STATO = os.environ.get("PRESA_STATO", "/dev/shm/presa_profilo.json")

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


def cerca(righe, adesso):
    """(finished uses, running use or None, ts from which to look next time).

    righe: (ts, output, online, power, energy) in time order."""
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
    try:
        with open(CONFIG, encoding="utf-8") as f:
            c = json.load(f)
        nome = str(c.get("apparecchio") or "").strip()
        return nome, {int(x) for x in c.get("scartati") or []}
    except (OSError, ValueError, TypeError, AttributeError):
        return "", set()


class Profili:
    def __init__(self, con):
        self.con = con
        con.execute("CREATE TABLE IF NOT EXISTS cicli (da INTEGER PRIMARY KEY, a INTEGER, "
                    "apparecchio TEXT NOT NULL, wh REAL, interrotto INTEGER, curva TEXT)")
        con.commit()
        self.medie = {}         # appliance -> measured profile, for consigli.py
        self.da = None
        self.visto = None       # what the averages were worked out from
        self.scartati = set()
        self.calcola_medie(leggi_config()[1])

    def cicli(self, nome=None, quanti=-1):
        q = "SELECT da, a, apparecchio, wh, interrotto, curva FROM cicli"
        p = ()
        if nome is not None:
            q, p = q + " WHERE apparecchio = ?", (nome,)
        return self.con.execute(q + " ORDER BY da DESC LIMIT ?", p + (quanti,)).fetchall()

    def buoni(self, nome):
        return [json.loads(r[5]) for r in self.cicli(nome) if not r[4] and r[0] not in self.scartati][:MEDIA_SU]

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
        nome, scartati = leggi_config()
        righe = []
        if os.path.exists(PRESA_DB):
            src = sqlite3.connect(f"file:{PRESA_DB}?mode=ro", uri=True, timeout=5)
            try:
                righe = src.execute("SELECT ts, output, online, power, energy FROM presa WHERE ts >= ? "
                                    "ORDER BY ts, rowid", (self.da or adesso - INDIETRO,)).fetchall()
            finally:
                src.close()
        finiti, corso, da = cerca(righe, adesso)
        nuovi = 0
        for c in finiti:
            v = curva(c)
            wh = sum(v) / 60
            if wh < MIN_WH or not MIN_DURATA <= c["a"] - c["da"] <= MAX_DURATA:
                continue
            nuovi += self.con.execute("INSERT OR IGNORE INTO cicli VALUES (?, ?, ?, ?, ?, ?)", (
                c["da"], c["a"], nome, round(wh, 1), int(c["interrotto"]),
                json.dumps(v, separators=(",", ":")))).rowcount
        # Uses recorded before anyone said what the plug feeds.
        if nome and self.con.execute("SELECT 1 FROM cicli WHERE apparecchio = '' LIMIT 1").fetchone():
            nuovi += self.con.execute("UPDATE cicli SET apparecchio = ? WHERE apparecchio = ''", (nome,)).rowcount
        self.con.commit()
        self.da = da or self.da

        cambiato = nuovi > 0 or scartati != self.scartati
        if cambiato:
            self.calcola_medie(scartati)
        self.scrivi_stato(adesso, nome, corso, scelte)
        return cambiato

    def scrivi_stato(self, adesso, nome, corso, scelte):
        cicli = []
        for da, a, _n, wh, interrotto, testo in self.cicli(nome, MEDIA_SU):
            v = json.loads(testo)
            passo = -(-len(v) // 180)       # at most 180 points for the chart
            cicli.append({"da": da, "a": a, "wh": wh, "picco": round(max(v)),
                          "interrotto": bool(interrotto), "scartato": da in self.scartati, "passo": passo,
                          "curva": [round(sum(v[i:i + passo]) / len(v[i:i + passo]), 1)
                                    for i in range(0, len(v), passo)]})
        buoni = self.buoni(nome)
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
        with open(STATO + ".tmp", "w", encoding="utf-8") as f:
            json.dump(stato, f, ensure_ascii=False, separators=(",", ":"))
        os.replace(STATO + ".tmp", STATO)
