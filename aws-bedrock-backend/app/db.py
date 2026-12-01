"""SQLite tabanlı sorgu/konuşma geçmişi."""
import os
import sqlite3
import time
import uuid
from contextlib import contextmanager

DB_PATH = os.getenv("DB_PATH", "/data/bedrock.db")

SCHEMA = """
CREATE TABLE IF NOT EXISTS conversations (
    id            TEXT PRIMARY KEY,
    title         TEXT NOT NULL,
    model_id      TEXT,
    system_prompt TEXT,
    created_at    REAL NOT NULL,
    updated_at    REAL NOT NULL
);
CREATE TABLE IF NOT EXISTS messages (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    conversation_id TEXT NOT NULL REFERENCES conversations(id) ON DELETE CASCADE,
    role            TEXT NOT NULL,          -- user | assistant | error
    content         TEXT NOT NULL,
    model_id        TEXT,
    input_tokens    INTEGER,
    output_tokens   INTEGER,
    latency_ms      INTEGER,
    stop_reason     TEXT,
    created_at      REAL NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_messages_conv ON messages(conversation_id, id);
CREATE INDEX IF NOT EXISTS idx_conv_updated ON conversations(updated_at DESC);
CREATE TABLE IF NOT EXISTS sessions (
    token_hash  TEXT PRIMARY KEY,           -- çerezdeki token'ın SHA-256'sı (token'ın kendisi saklanmaz)
    username    TEXT NOT NULL,
    created_at  REAL NOT NULL,
    expires_at  REAL NOT NULL,
    ip          TEXT,
    user_agent  TEXT
);
-- Her Bedrock çağrısının token kaydı. Konuşma silinse de kalır (maliyet geçmişi kaybolmasın).
CREATE TABLE IF NOT EXISTS usage_log (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    message_id      INTEGER UNIQUE,
    conversation_id TEXT,
    model_id        TEXT NOT NULL,
    input_tokens    INTEGER NOT NULL DEFAULT 0,
    output_tokens   INTEGER NOT NULL DEFAULT 0,
    auth_session    TEXT,                    -- giriş oturumu kimliği (token hash'inin ilk 16 hanesi) | 'api-key' | NULL
    created_at      REAL NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_usage_time ON usage_log(created_at);
-- Giriş oturumlarının kalıcı kaydı (sessions tablosu çıkışta/süre dolunca temizlenir, bu tablo temizlenmez)
CREATE TABLE IF NOT EXISTS auth_session_log (
    id          TEXT PRIMARY KEY,
    username    TEXT,
    ip          TEXT,
    user_agent  TEXT,
    started_at  REAL NOT NULL
);
-- Arayüzden elle girilen fiyatlar (USD / 1M token); AWS fiyat listesinin önüne geçer
CREATE TABLE IF NOT EXISTS model_prices (
    model_id        TEXT PRIMARY KEY,
    input_per_mtok  REAL NOT NULL,
    output_per_mtok REAL NOT NULL,
    updated_at      REAL NOT NULL
);
"""

# Eski kayıtları yeni tablolara aktarır; her açılışta güvenle tekrar çalışabilir (INSERT OR IGNORE).
BACKFILL = """
INSERT OR IGNORE INTO usage_log (message_id, conversation_id, model_id, input_tokens, output_tokens, auth_session, created_at)
    SELECT id, conversation_id, model_id, COALESCE(input_tokens, 0), COALESCE(output_tokens, 0), NULL, created_at
    FROM messages
    WHERE role = 'assistant' AND model_id IS NOT NULL AND (input_tokens IS NOT NULL OR output_tokens IS NOT NULL);
INSERT OR IGNORE INTO auth_session_log (id, username, ip, user_agent, started_at)
    SELECT substr(token_hash, 1, 16), username, ip, user_agent, created_at FROM sessions;
"""


def _connect() -> sqlite3.Connection:
    conn = sqlite3.connect(DB_PATH, timeout=30)
    conn.row_factory = sqlite3.Row
    conn.execute("PRAGMA foreign_keys = ON")
    conn.execute("PRAGMA journal_mode = WAL")
    return conn


@contextmanager
def get_conn():
    conn = _connect()
    try:
        yield conn
        conn.commit()
    finally:
        conn.close()


def init_db() -> None:
    os.makedirs(os.path.dirname(DB_PATH) or ".", exist_ok=True)
    with get_conn() as c:
        c.executescript(SCHEMA)
        c.executescript(BACKFILL)


def create_conversation(title: str, model_id: str | None, system_prompt: str | None) -> dict:
    now = time.time()
    cid = uuid.uuid4().hex
    with get_conn() as c:
        c.execute(
            "INSERT INTO conversations (id, title, model_id, system_prompt, created_at, updated_at)"
            " VALUES (?, ?, ?, ?, ?, ?)",
            (cid, title, model_id, system_prompt, now, now),
        )
    return get_conversation(cid, with_messages=False)


def get_conversation(cid: str, with_messages: bool = True) -> dict | None:
    with get_conn() as c:
        row = c.execute("SELECT * FROM conversations WHERE id = ?", (cid,)).fetchone()
        if not row:
            return None
        conv = dict(row)
        if with_messages:
            conv["messages"] = [
                dict(r)
                for r in c.execute(
                    "SELECT * FROM messages WHERE conversation_id = ? ORDER BY id", (cid,)
                ).fetchall()
            ]
    return conv


def list_conversations(q: str | None = None, limit: int = 200) -> list[dict]:
    sql = """
        SELECT c.*,
               (SELECT COUNT(*) FROM messages m WHERE m.conversation_id = c.id) AS message_count
        FROM conversations c
    """
    params: list = []
    if q:
        sql += """
        WHERE c.title LIKE ? OR EXISTS (
            SELECT 1 FROM messages m WHERE m.conversation_id = c.id AND m.content LIKE ?
        )"""
        like = f"%{q}%"
        params += [like, like]
    sql += " ORDER BY c.updated_at DESC LIMIT ?"
    params.append(limit)
    with get_conn() as c:
        return [dict(r) for r in c.execute(sql, params).fetchall()]


def update_conversation(cid: str, **fields) -> dict | None:
    allowed = {k: v for k, v in fields.items() if k in {"title", "model_id", "system_prompt"}}
    allowed["updated_at"] = time.time()
    sets = ", ".join(f"{k} = ?" for k in allowed)
    with get_conn() as c:
        c.execute(f"UPDATE conversations SET {sets} WHERE id = ?", (*allowed.values(), cid))
    return get_conversation(cid, with_messages=False)


def delete_conversation(cid: str) -> bool:
    with get_conn() as c:
        cur = c.execute("DELETE FROM conversations WHERE id = ?", (cid,))
        return cur.rowcount > 0


def add_message(cid: str, role: str, content: str, **meta) -> int:
    now = time.time()
    with get_conn() as c:
        cur = c.execute(
            "INSERT INTO messages (conversation_id, role, content, model_id, input_tokens,"
            " output_tokens, latency_ms, stop_reason, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
            (
                cid,
                role,
                content,
                meta.get("model_id"),
                meta.get("input_tokens"),
                meta.get("output_tokens"),
                meta.get("latency_ms"),
                meta.get("stop_reason"),
                now,
            ),
        )
        c.execute("UPDATE conversations SET updated_at = ? WHERE id = ?", (now, cid))
        mid = cur.lastrowid
        if role == "assistant" and meta.get("model_id") and (
            meta.get("input_tokens") is not None or meta.get("output_tokens") is not None
        ):
            c.execute(
                "INSERT INTO usage_log (message_id, conversation_id, model_id, input_tokens, output_tokens,"
                " auth_session, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)",
                (mid, cid, meta["model_id"], meta.get("input_tokens") or 0, meta.get("output_tokens") or 0,
                 meta.get("auth_session"), now),
            )
        return mid


def list_queries(q: str | None = None, limit: int = 500) -> list[dict]:
    """Kullanıcının attığı tüm sorgular (düz liste)."""
    sql = """
        SELECT m.id, m.conversation_id, c.title, m.content, m.model_id, m.created_at
        FROM messages m JOIN conversations c ON c.id = m.conversation_id
        WHERE m.role = 'user'
    """
    params: list = []
    if q:
        sql += " AND m.content LIKE ?"
        params.append(f"%{q}%")
    sql += " ORDER BY m.id DESC LIMIT ?"
    params.append(limit)
    with get_conn() as c:
        return [dict(r) for r in c.execute(sql, params).fetchall()]


# ---------------------------------------------------------------- oturumlar
def create_session(token_hash: str, username: str, expires_at: float, ip: str | None, user_agent: str | None) -> None:
    now = time.time()
    with get_conn() as c:
        c.execute("DELETE FROM sessions WHERE expires_at < ?", (now,))
        c.execute(
            "INSERT INTO sessions (token_hash, username, created_at, expires_at, ip, user_agent)"
            " VALUES (?, ?, ?, ?, ?, ?)",
            (token_hash, username, now, expires_at, ip, (user_agent or "")[:300]),
        )
        c.execute(
            "INSERT OR IGNORE INTO auth_session_log (id, username, ip, user_agent, started_at) VALUES (?, ?, ?, ?, ?)",
            (token_hash[:16], username, ip, (user_agent or "")[:300], now),
        )


def get_session(token_hash: str) -> dict | None:
    with get_conn() as c:
        row = c.execute(
            "SELECT * FROM sessions WHERE token_hash = ? AND expires_at > ?", (token_hash, time.time())
        ).fetchone()
    return dict(row) if row else None


def delete_session(token_hash: str) -> None:
    with get_conn() as c:
        c.execute("DELETE FROM sessions WHERE token_hash = ?", (token_hash,))


# ---------------------------------------------------------------- maliyet
def usage_rows(start: float | None, end: float | None) -> list[dict]:
    sql = """
        SELECT u.id, u.conversation_id, u.model_id, u.input_tokens, u.output_tokens, u.auth_session, u.created_at,
               c.title AS conversation_title,
               s.username AS session_username, s.ip AS session_ip, s.user_agent AS session_user_agent,
               s.started_at AS session_started_at
        FROM usage_log u
        LEFT JOIN conversations c ON c.id = u.conversation_id
        LEFT JOIN auth_session_log s ON s.id = u.auth_session
        WHERE (? IS NULL OR u.created_at >= ?) AND (? IS NULL OR u.created_at < ?)
        ORDER BY u.created_at, u.id
    """
    with get_conn() as c:
        return [dict(r) for r in c.execute(sql, (start, start, end, end)).fetchall()]


def price_overrides() -> dict:
    with get_conn() as c:
        return {
            r["model_id"]: dict(r)
            for r in c.execute("SELECT * FROM model_prices ORDER BY model_id").fetchall()
        }


def set_price_override(model_id: str, input_per_mtok: float, output_per_mtok: float) -> None:
    with get_conn() as c:
        c.execute(
            "INSERT INTO model_prices (model_id, input_per_mtok, output_per_mtok, updated_at) VALUES (?, ?, ?, ?)"
            " ON CONFLICT(model_id) DO UPDATE SET input_per_mtok = excluded.input_per_mtok,"
            " output_per_mtok = excluded.output_per_mtok, updated_at = excluded.updated_at",
            (model_id, input_per_mtok, output_per_mtok, time.time()),
        )


def delete_price_override(model_id: str) -> None:
    with get_conn() as c:
        c.execute("DELETE FROM model_prices WHERE model_id = ?", (model_id,))
