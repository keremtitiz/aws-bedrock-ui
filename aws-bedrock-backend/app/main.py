"""aws-bedrock - web arayüzü + REST API."""
import json
import logging
import os
import time
from pathlib import Path
from urllib.parse import quote

from botocore.exceptions import BotoCoreError, ClientError
from fastapi import Depends, FastAPI, HTTPException, Query, Request, Response
from fastapi.openapi.docs import get_swagger_ui_html
from fastapi.responses import FileResponse, JSONResponse, RedirectResponse, StreamingResponse
from fastapi.staticfiles import StaticFiles
from pydantic import BaseModel, Field

from . import auth, bedrock, costs, db

log = logging.getLogger("uvicorn.error")
DEFAULT_MAX_TOKENS = int(os.getenv("DEFAULT_MAX_TOKENS", "4096"))
STATIC_DIR = Path(__file__).resolve().parent.parent / "static"

app = FastAPI(
    title="aws-bedrock API",
    version="1.1.0",
    description=(
        "Amazon Bedrock modellerine sorgu atma ve sorgu geçmişini yönetme API'si.\n\n"
        "Kimlik doğrulama: `/api/auth/login` ile alınan oturum çerezi **veya** "
        "`X-API-Key` başlığı (`APP_API_KEY` tanımlıysa)."
    ),
    # Varsayılan /docs ve /openapi.json herkese açık olurdu; aşağıda korumalı olarak tanımlanıyor.
    docs_url=None,
    redoc_url=None,
    openapi_url=None,
)

NO_CSP_PATHS = ("/docs",)  # Swagger UI satır içi script kullanıyor
CSP = (
    "default-src 'self'; script-src 'self' https://cdn.jsdelivr.net; style-src 'self'; "
    "img-src 'self' data:; connect-src 'self'; frame-ancestors 'none'; base-uri 'none'; "
    "form-action 'self'; object-src 'none'"
)


@app.middleware("http")
async def security_headers(request: Request, call_next):
    response = await call_next(request)
    h = response.headers
    h.setdefault("X-Content-Type-Options", "nosniff")
    h.setdefault("X-Frame-Options", "DENY")
    h.setdefault("Referrer-Policy", "same-origin")
    if not request.url.path.startswith(NO_CSP_PATHS):
        h.setdefault("Content-Security-Policy", CSP)
    if request.url.path.startswith("/api/"):
        h.setdefault("Cache-Control", "no-store")
    return response


@app.on_event("startup")
def _startup() -> None:
    db.init_db()
    if not auth.login_configured():
        log.warning("APP_USERNAME / APP_PASSWORD_HASH tanımlı değil: tarayıcıdan giriş yapılamaz.")
    elif not auth.APP_PASSWORD_HASH:
        log.warning("Şifre .env içinde düz metin (APP_PASSWORD). APP_PASSWORD_HASH kullanmanız önerilir.")


require_auth = auth.require_auth


def aws_error_message(e: Exception) -> str:
    if isinstance(e, ClientError):
        err = e.response.get("Error", {})
        return f"{err.get('Code', 'ClientError')}: {err.get('Message', str(e))}"
    return f"{type(e).__name__}: {e}"


# ---------------------------------------------------------------- şemalar
class ChatRequest(BaseModel):
    message: str = Field(..., min_length=1, description="Kullanıcı sorgusu")
    model_id: str = Field(..., description="Bedrock model ID veya inference profile ID")
    conversation_id: str | None = Field(None, description="Var olan konuşmaya devam etmek için")
    system: str | None = Field(None, description="Sistem talimatı (yeni konuşmada kaydedilir)")
    max_tokens: int | None = Field(None, ge=1, le=200_000)
    temperature: float | None = Field(None, ge=0, le=2)
    top_p: float | None = Field(None, ge=0, le=1)
    use_history: bool = Field(True, description="Konuşmanın önceki mesajlarını bağlam olarak gönder")
    stream: bool = Field(False, description="true ise Server-Sent Events ile akış yapar")


class ConversationCreate(BaseModel):
    title: str = "Yeni konuşma"
    model_id: str | None = None
    system_prompt: str | None = None


class ConversationUpdate(BaseModel):
    title: str | None = None
    model_id: str | None = None
    system_prompt: str | None = None


# ---------------------------------------------------------------- uç noktalar
@app.get("/api/health", include_in_schema=False)
def health():
    return {"status": "ok"}


# ---------------------------------------------------------------- giriş / çıkış
class LoginRequest(BaseModel):
    username: str = Field(..., max_length=200)
    password: str = Field(..., max_length=1000)


def _client_ip(request: Request) -> str:
    return request.client.host if request.client else "unknown"


@app.post("/api/auth/login", tags=["auth"])
def login(body: LoginRequest, request: Request, response: Response):
    """Kullanıcı adı/şifre ile giriş; başarılıysa HttpOnly oturum çerezi döner."""
    if not auth.login_configured():
        raise HTTPException(503, "Giriş yapılandırılmamış (APP_USERNAME / APP_PASSWORD_HASH).")
    ip = _client_ip(request)
    wait = auth.is_locked(ip)
    if wait:
        raise HTTPException(429, f"Çok fazla hatalı deneme. {wait} saniye sonra tekrar deneyin.",
                            headers={"Retry-After": str(wait)})
    if not auth.check_credentials(body.username, body.password):
        auth.record_failure(ip)
        log.warning("Hatalı giriş denemesi: ip=%s kullanıcı=%r", ip, body.username[:50])
        time.sleep(0.5)
        raise HTTPException(401, "Kullanıcı adı veya şifre hatalı.")
    auth.clear_failures(ip)
    token = auth.create_session(auth.APP_USERNAME, ip, request.headers.get("user-agent"))
    response.set_cookie(
        auth.SESSION_COOKIE,
        token,
        max_age=int(auth.SESSION_HOURS * 3600),
        httponly=True,
        secure=auth.COOKIE_SECURE,
        samesite="lax",
        path="/",
    )
    log.info("Giriş başarılı: ip=%s kullanıcı=%s", ip, auth.APP_USERNAME)
    return {"username": auth.APP_USERNAME, "expires_in": int(auth.SESSION_HOURS * 3600)}


@app.post("/api/auth/logout", tags=["auth"])
def logout(request: Request, response: Response):
    auth.destroy_session(request.cookies.get(auth.SESSION_COOKIE))
    response.delete_cookie(auth.SESSION_COOKIE, path="/")
    return {"ok": True}


@app.get("/api/auth/me", tags=["auth"])
def me(request: Request, identity: str = Depends(require_auth)):
    # session_id: maliyet sayfasında "bu oturum"u işaretlemek için (çerez değil, hash öneki)
    return {"username": identity, "session_id": auth.session_ref(request)}


@app.get("/api/models", dependencies=[Depends(require_auth)])
def models(refresh: bool = False):
    return bedrock.list_models(refresh=refresh)


@app.get("/api/conversations", dependencies=[Depends(require_auth)])
def conversations(q: str | None = None, limit: int = Query(200, le=1000)):
    return db.list_conversations(q=q, limit=limit)


@app.post("/api/conversations", dependencies=[Depends(require_auth)], status_code=201)
def create_conversation(body: ConversationCreate):
    return db.create_conversation(body.title, body.model_id, body.system_prompt)


@app.get("/api/conversations/{cid}", dependencies=[Depends(require_auth)])
def get_conversation(cid: str):
    conv = db.get_conversation(cid)
    if not conv:
        raise HTTPException(404, "Konuşma bulunamadı")
    return conv


@app.patch("/api/conversations/{cid}", dependencies=[Depends(require_auth)])
def patch_conversation(cid: str, body: ConversationUpdate):
    if not db.get_conversation(cid, with_messages=False):
        raise HTTPException(404, "Konuşma bulunamadı")
    return db.update_conversation(cid, **body.model_dump(exclude_none=True))


@app.delete("/api/conversations/{cid}", dependencies=[Depends(require_auth)])
def delete_conversation(cid: str):
    if not db.delete_conversation(cid):
        raise HTTPException(404, "Konuşma bulunamadı")
    return {"deleted": cid}


@app.get("/api/history", dependencies=[Depends(require_auth)])
def history(q: str | None = None, limit: int = Query(500, le=5000)):
    """Atılan tüm sorguların düz listesi (en yeni önce)."""
    return db.list_queries(q=q, limit=limit)


# ---------------------------------------------------------------- maliyet
class PriceUpdate(BaseModel):
    model_id: str = Field(..., min_length=1, max_length=300)
    input_per_mtok: float | None = Field(None, ge=0, le=100_000, description="USD / 1M giriş token; null ise elle girilen fiyat silinir")
    output_per_mtok: float | None = Field(None, ge=0, le=100_000, description="USD / 1M çıkış token")


@app.get("/api/costs", tags=["costs"], dependencies=[Depends(require_auth)])
def cost_report(
    start: float | None = Query(None, alias="from", description="Başlangıç (Unix zaman damgası, saniye)"),
    end: float | None = Query(None, alias="to", description="Bitiş (hariç, Unix zaman damgası)"),
):
    """Tahmini Bedrock maliyeti: toplam, gün (UTC), model, konuşma ve giriş oturumu bazında."""
    return costs.report(start, end)


@app.get("/api/prices", tags=["costs"], dependencies=[Depends(require_auth)])
def price_list():
    """AWS fiyat listesinden eşlenen fiyatlar ve elle girilenler (USD / 1M token)."""
    return costs.price_table()


@app.post("/api/prices", tags=["costs"], dependencies=[Depends(require_auth)])
def price_update(body: PriceUpdate):
    """Bir model için fiyatı elle girer; iki fiyat da null ise elle girilen fiyatı siler (AWS fiyatına döner)."""
    if body.input_per_mtok is None and body.output_per_mtok is None:
        db.delete_price_override(body.model_id)
        return {"model_id": body.model_id, "override": None}
    if body.input_per_mtok is None or body.output_per_mtok is None:
        raise HTTPException(422, "Giriş ve çıkış fiyatı birlikte verilmeli.")
    db.set_price_override(body.model_id, body.input_per_mtok, body.output_per_mtok)
    return {"model_id": body.model_id, "override": costs.price_table()["overrides"][body.model_id]}


@app.post("/api/chat", dependencies=[Depends(require_auth)])
def chat(body: ChatRequest, request: Request):
    session_ref = auth.session_ref(request)
    # Konuşmayı bul veya oluştur
    if body.conversation_id:
        conv = db.get_conversation(body.conversation_id)
        if not conv:
            raise HTTPException(404, "Konuşma bulunamadı")
        system = body.system if body.system is not None else conv.get("system_prompt")
        if body.system is not None and body.system != conv.get("system_prompt"):
            db.update_conversation(conv["id"], system_prompt=body.system)
        prior = conv["messages"] if body.use_history else []
    else:
        title = body.message.strip().splitlines()[0][:80]
        conv = db.create_conversation(title, body.model_id, body.system)
        system = body.system
        prior = []

    cid = conv["id"]
    db.update_conversation(cid, model_id=body.model_id)
    db.add_message(cid, "user", body.message, model_id=body.model_id)

    messages = bedrock.build_messages(prior + [{"role": "user", "content": body.message}])
    req = bedrock.build_request(
        body.model_id,
        messages,
        system,
        body.max_tokens or DEFAULT_MAX_TOKENS,
        body.temperature,
        body.top_p,
    )

    if not body.stream:
        started = time.time()
        try:
            result = bedrock.converse(req)
        except (ClientError, BotoCoreError, Exception) as e:  # noqa: BLE001
            msg = aws_error_message(e)
            db.add_message(cid, "error", msg, model_id=body.model_id)
            return JSONResponse(status_code=502, content={"conversation_id": cid, "error": msg})
        latency = result["latency_ms"] or int((time.time() - started) * 1000)
        mid = db.add_message(
            cid,
            "assistant",
            result["text"],
            model_id=body.model_id,
            auth_session=session_ref,
            input_tokens=result["input_tokens"],
            output_tokens=result["output_tokens"],
            latency_ms=latency,
            stop_reason=result["stop_reason"],
        )
        return {
            "conversation_id": cid,
            "message_id": mid,
            "model_id": body.model_id,
            "answer": result["text"],
            "reasoning": result["reasoning"],
            "stop_reason": result["stop_reason"],
            "usage": {"input_tokens": result["input_tokens"], "output_tokens": result["output_tokens"]},
            "latency_ms": latency,
        }

    def sse(payload: dict) -> str:
        return f"data: {json.dumps(payload, ensure_ascii=False)}\n\n"

    def event_stream():
        yield sse({"type": "meta", "conversation_id": cid, "title": conv["title"]})
        text_parts: list[str] = []
        usage: dict = {}
        stop_reason = None
        started = time.time()
        try:
            for kind, data in bedrock.converse_stream(req):
                if kind == "text":
                    text_parts.append(data)
                    yield sse({"type": "delta", "text": data})
                elif kind == "reasoning":
                    yield sse({"type": "reasoning", "text": data})
                elif kind == "stop":
                    stop_reason = data
                elif kind == "usage":
                    usage = data
        except Exception as e:  # noqa: BLE001
            msg = aws_error_message(e)
            if text_parts:
                db.add_message(cid, "assistant", "".join(text_parts), model_id=body.model_id,
                               stop_reason="error")
            db.add_message(cid, "error", msg, model_id=body.model_id)
            yield sse({"type": "error", "error": msg})
            return
        latency = usage.get("latency_ms") or int((time.time() - started) * 1000)
        mid = db.add_message(
            cid,
            "assistant",
            "".join(text_parts),
            model_id=body.model_id,
            auth_session=session_ref,
            input_tokens=usage.get("input_tokens"),
            output_tokens=usage.get("output_tokens"),
            latency_ms=latency,
            stop_reason=stop_reason,
        )
        yield sse(
            {
                "type": "done",
                "message_id": mid,
                "stop_reason": stop_reason,
                "usage": {
                    "input_tokens": usage.get("input_tokens"),
                    "output_tokens": usage.get("output_tokens"),
                },
                "latency_ms": latency,
            }
        )

    return StreamingResponse(
        event_stream(),
        media_type="text/event-stream",
        headers={"Cache-Control": "no-cache", "X-Accel-Buffering": "no"},
    )


# ---------------------------------------------------------------- arayüz
app.mount("/static", StaticFiles(directory=STATIC_DIR), name="static")


def _login_redirect(next_path: str) -> RedirectResponse:
    return RedirectResponse(f"/login?next={quote(next_path)}", status_code=303)


@app.get("/", include_in_schema=False)
def index(request: Request):
    if not auth.session_user(request):
        return _login_redirect("/")
    return FileResponse(STATIC_DIR / "index.html", headers={"Cache-Control": "no-store"})


@app.get("/costs", include_in_schema=False)
def costs_page(request: Request):
    if not auth.session_user(request):
        return _login_redirect("/costs")
    return FileResponse(STATIC_DIR / "costs.html", headers={"Cache-Control": "no-store"})


@app.get("/login", include_in_schema=False)
def login_page(request: Request):
    if auth.session_user(request):
        return RedirectResponse("/", status_code=303)
    return FileResponse(STATIC_DIR / "login.html", headers={"Cache-Control": "no-store"})


@app.get("/openapi.json", include_in_schema=False, dependencies=[Depends(require_auth)])
def openapi_schema():
    return JSONResponse(app.openapi())


@app.get("/docs", include_in_schema=False)
def docs(request: Request):
    if not auth.current_identity(request):
        return _login_redirect("/docs")
    return get_swagger_ui_html(openapi_url="/openapi.json", title="aws-bedrock API")
