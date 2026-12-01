"""Kimlik doğrulama: kullanıcı adı/şifre ile oturum + programatik erişim için API anahtarı.

Şifre hash'i üretmek için:
    docker compose exec -it aws-bedrock-backend python -m app.auth hash-password
"""
import getpass
import hashlib
import hmac
import os
import secrets
import sys
import threading
import time

from fastapi import HTTPException, Request

from . import db

APP_USERNAME = os.getenv("APP_USERNAME", "").strip()
APP_PASSWORD_HASH = os.getenv("APP_PASSWORD_HASH", "").strip()
APP_PASSWORD = os.getenv("APP_PASSWORD", "")  # hash yoksa düz şifre (önerilmez)
APP_API_KEY = os.getenv("APP_API_KEY", "").strip()

SESSION_COOKIE = "bc_session"
SESSION_HOURS = float(os.getenv("SESSION_HOURS", "12"))
COOKIE_SECURE = os.getenv("COOKIE_SECURE", "false").lower() in ("1", "true", "yes")

MAX_FAILURES = int(os.getenv("LOGIN_MAX_FAILURES", "5"))
LOCKOUT_SECONDS = int(os.getenv("LOGIN_LOCKOUT_SECONDS", "900"))

PBKDF2_ITERATIONS = 600_000


# ---------------------------------------------------------------- şifre
def hash_password(password: str, iterations: int = PBKDF2_ITERATIONS) -> str:
    # Biçimde "$" kullanılmıyor; docker compose .env içinde "$" karakterini değişken sanar.
    salt = secrets.token_bytes(16)
    dk = hashlib.pbkdf2_hmac("sha256", password.encode(), salt, iterations)
    return f"pbkdf2_sha256:{iterations}:{salt.hex()}:{dk.hex()}"


def _verify_hash(password: str, stored: str) -> bool:
    try:
        algo, iterations, salt_hex, hash_hex = stored.split(":")
        if algo != "pbkdf2_sha256":
            return False
        dk = hashlib.pbkdf2_hmac("sha256", password.encode(), bytes.fromhex(salt_hex), int(iterations))
        return hmac.compare_digest(dk.hex(), hash_hex)
    except (ValueError, TypeError):
        return False


_DUMMY_HASH = hash_password(secrets.token_hex(8), iterations=PBKDF2_ITERATIONS)


def login_configured() -> bool:
    return bool(APP_USERNAME and (APP_PASSWORD_HASH or APP_PASSWORD))


def check_credentials(username: str, password: str) -> bool:
    if not login_configured():
        return False
    user_ok = hmac.compare_digest(username.encode(), APP_USERNAME.encode())
    if APP_PASSWORD_HASH:
        # Kullanıcı adı yanlış olsa da hash hesaplanır (zamanlama ile kullanıcı tespiti önlenir).
        pw_ok = _verify_hash(password, APP_PASSWORD_HASH if user_ok else _DUMMY_HASH)
    else:
        pw_ok = hmac.compare_digest(password.encode(), APP_PASSWORD.encode())
    return user_ok and pw_ok


# ---------------------------------------------------------------- deneme sınırı
_failures: dict[str, list[float]] = {}
_lock = threading.Lock()


def _recent(key: str) -> list[float]:
    cutoff = time.time() - LOCKOUT_SECONDS
    lst = [t for t in _failures.get(key, []) if t > cutoff]
    _failures[key] = lst
    return lst


def is_locked(key: str) -> int:
    """Kilitliyse kalan saniyeyi, değilse 0 döndürür."""
    with _lock:
        lst = _recent(key)
        if len(lst) >= MAX_FAILURES:
            return int(lst[0] + LOCKOUT_SECONDS - time.time()) + 1
        return 0


def record_failure(key: str) -> None:
    with _lock:
        _recent(key).append(time.time())


def clear_failures(key: str) -> None:
    with _lock:
        _failures.pop(key, None)


# ---------------------------------------------------------------- oturum
def _token_hash(token: str) -> str:
    return hashlib.sha256(token.encode()).hexdigest()


def create_session(username: str, ip: str | None, user_agent: str | None) -> str:
    token = secrets.token_urlsafe(32)
    db.create_session(_token_hash(token), username, time.time() + SESSION_HOURS * 3600, ip, user_agent)
    return token


def destroy_session(token: str | None) -> None:
    if token:
        db.delete_session(_token_hash(token))


def session_user(request: Request) -> str | None:
    token = request.cookies.get(SESSION_COOKIE)
    if not token:
        return None
    sess = db.get_session(_token_hash(token))
    # Kullanıcı adı değiştiyse eski oturumlar geçersiz
    if not sess or sess["username"] != APP_USERNAME:
        return None
    return sess["username"]


def _api_key_ok(request: Request) -> bool:
    if not APP_API_KEY:
        return False
    supplied = request.headers.get("x-api-key", "")
    auth = request.headers.get("authorization", "")
    if not supplied and auth.lower().startswith("bearer "):
        supplied = auth[7:].strip()
    return bool(supplied) and hmac.compare_digest(supplied.encode(), APP_API_KEY.encode())


def current_identity(request: Request) -> str | None:
    user = session_user(request)
    if user:
        return user
    if _api_key_ok(request):
        return "api-key"
    return None


def session_ref(request: Request) -> str | None:
    """Maliyet kaydı için oturum kimliği: token hash'inin ilk 16 hanesi | 'api-key' | None.

    Hash öneki çerezin kendisi değildir; kimlik doğrulamada kullanılamaz.
    """
    token = request.cookies.get(SESSION_COOKIE)
    if token and session_user(request):
        return _token_hash(token)[:16]
    if _api_key_ok(request):
        return "api-key"
    return None


def require_auth(request: Request) -> str:
    """FastAPI bağımlılığı: oturum çerezi veya API anahtarı zorunlu."""
    ident = current_identity(request)
    if not ident:
        raise HTTPException(status_code=401, detail="Kimlik doğrulama gerekli.")
    return ident


# ---------------------------------------------------------------- CLI
def _cli() -> None:
    if len(sys.argv) < 2 or sys.argv[1] != "hash-password":
        print("Kullanım: python -m app.auth hash-password")
        sys.exit(1)
    pw = getpass.getpass("Yeni şifre: ")
    if len(pw) < 10:
        print("Şifre en az 10 karakter olmalı.")
        sys.exit(1)
    if pw != getpass.getpass("Tekrar: "):
        print("Şifreler eşleşmiyor.")
        sys.exit(1)
    print("\n.env dosyasına ekleyin:\nAPP_PASSWORD_HASH=" + hash_password(pw))


if __name__ == "__main__":
    _cli()
