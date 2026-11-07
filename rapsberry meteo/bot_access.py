"""
Shared Telegram chat access control for the Pi's bot pollers.

Every poller (alarm_watcher.py, crono_watcher.py, timbratura_bot.py) passes
each incoming update to BotAccess.check(): it records the chat that wrote in
seen.db and says whether the poller may answer it. Chats are authorized or
blocked per bot on telegram_chats.php.

Two files, each written by a single user, so no shared write permissions:
  /var/lib/bot_access/seen.db   written by the pollers (admin), read by the page
  /var/lib/bot_access/acl.json  written by the page (www-data), read by the pollers
Both live outside the web root: Apache serves *.db files from /var/www/html.

A chat with no decision on the page falls back to the poller's own default
list (the chats it hardcoded before), so a missing or broken acl.json never
locks out the chats that already worked. Any error here falls back the same way.
"""

import json
import os
import sqlite3
import time
import urllib.request

ACCESS_DIR = "/var/lib/bot_access"
SEEN_DB = os.path.join(ACCESS_DIR, "seen.db")
ACL_PATH = os.path.join(ACCESS_DIR, "acl.json")
LAST_TEXT_MAX = 200


def _int_chats(chats):
    out = set()
    for c in chats:
        try:
            out.add(int(c))
        except (TypeError, ValueError):
            pass  # e.g. an "@channel" name: can't match an incoming chat id
    return out


class BotAccess:
    def __init__(self, token, service, default_chats=(), log=print):
        self.token = str(token)
        self.bot_id = self.token.split(":", 1)[0]
        self.service = service
        self.defaults = _int_chats(default_chats)
        self.log = log
        self._acl = {}
        self._acl_mtime = None
        self._warned = set()
        try:
            self._register()
        except Exception as e:
            self._warn("register", e)

    # ── storage ─────────────────────────────────────────────────────────────
    def _connect(self):
        con = sqlite3.connect(SEEN_DB, timeout=5)
        con.execute("""CREATE TABLE IF NOT EXISTS bots (
            bot_id        TEXT PRIMARY KEY,
            username      TEXT,
            service       TEXT,
            default_chats TEXT,
            started_at    INTEGER)""")
        con.execute("""CREATE TABLE IF NOT EXISTS chats (
            bot_id     TEXT,
            chat_id    INTEGER,
            chat_type  TEXT,
            title      TEXT,
            username   TEXT,
            first_seen INTEGER,
            last_seen  INTEGER,
            last_text  TEXT,
            messages   INTEGER NOT NULL DEFAULT 0,
            PRIMARY KEY (bot_id, chat_id))""")
        return con

    def _register(self):
        username = None
        try:
            with urllib.request.urlopen(f"https://api.telegram.org/bot{self.token}/getMe", timeout=5) as r:
                username = json.load(r).get("result", {}).get("username")
        except Exception as e:
            self._warn("getMe", e)
        con = self._connect()
        with con:
            con.execute(
                "INSERT INTO bots (bot_id, username, service, default_chats, started_at) VALUES (?, ?, ?, ?, ?) "
                "ON CONFLICT(bot_id) DO UPDATE SET username = COALESCE(excluded.username, bots.username), "
                "service = excluded.service, default_chats = excluded.default_chats, started_at = excluded.started_at",
                (self.bot_id, username, self.service, json.dumps(sorted(self.defaults)), int(time.time())))
        con.close()

    def _record(self, chat, sender, text):
        if chat.get("type") == "private":
            title = " ".join(p for p in (chat.get("first_name"), chat.get("last_name")) if p)
        else:
            title = chat.get("title") or ""
        username = chat.get("username") or sender.get("username")
        now = int(time.time())
        con = self._connect()
        with con:
            con.execute(
                "INSERT INTO chats (bot_id, chat_id, chat_type, title, username, first_seen, last_seen, last_text, messages) "
                "VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1) "
                "ON CONFLICT(bot_id, chat_id) DO UPDATE SET chat_type = excluded.chat_type, title = excluded.title, "
                "username = excluded.username, last_seen = excluded.last_seen, last_text = excluded.last_text, "
                "messages = chats.messages + 1",
                (self.bot_id, chat["id"], chat.get("type"), title, username, now, now, text[:LAST_TEXT_MAX]))
        con.close()

    def _load_acl(self):
        try:
            mtime = os.stat(ACL_PATH).st_mtime
            if mtime != self._acl_mtime:
                with open(ACL_PATH, encoding="utf-8") as f:
                    self._acl = json.load(f) or {}
                self._acl_mtime = mtime
        except FileNotFoundError:
            self._acl, self._acl_mtime = {}, None
        except Exception as e:
            self._warn("acl", e)  # keep the last good copy
        return self._acl

    def _warn(self, what, e):
        # Log each kind of failure once, not on every message
        if what not in self._warned:
            self._warned.add(what)
            self.log(f"[access] {what} failed: {e}")

    # ── public API ──────────────────────────────────────────────────────────
    def is_allowed(self, chat_id):
        status = self._load_acl().get(self.bot_id, {}).get(str(chat_id))
        if status == "allowed":
            return True
        if status == "blocked":
            return False
        return int(chat_id) in self.defaults

    def check(self, update):
        """Record the chat behind a Telegram update and return whether it may be answered."""
        cq = update.get("callback_query")
        msg = update.get("message") or update.get("edited_message")
        chat = (msg or (cq or {}).get("message") or {}).get("chat") or {}
        if chat.get("id") is None:
            return False
        sender = (msg or cq or {}).get("from") or {}
        if msg:
            text = msg.get("text") or msg.get("caption") or "[non testo]"
        else:
            text = f"[pulsante] {cq.get('data', '')}"
        try:
            self._record(chat, sender, text)
        except Exception as e:
            self._warn("record", e)
        return self.is_allowed(chat["id"])
