"""Amazon Bedrock erişimi (Converse API - tüm sağlayıcılar için ortak arayüz)."""
import os
import time
from functools import lru_cache

import boto3
from botocore.config import Config

REGION = os.getenv("AWS_REGION") or os.getenv("AWS_DEFAULT_REGION") or "us-east-1"

_cfg = Config(
    region_name=REGION,
    read_timeout=int(os.getenv("BEDROCK_READ_TIMEOUT", "600")),
    connect_timeout=10,
    retries={"max_attempts": 3, "mode": "adaptive"},
)


@lru_cache
def control_client():
    return boto3.client("bedrock", config=_cfg)


@lru_cache
def runtime_client():
    return boto3.client("bedrock-runtime", config=_cfg)


_models_cache: dict = {"ts": 0.0, "data": None}
MODELS_TTL = 600


def list_models(refresh: bool = False) -> dict:
    """On-demand metin modelleri + sistem tanımlı inference profilleri."""
    if not refresh and _models_cache["data"] and time.time() - _models_cache["ts"] < MODELS_TTL:
        return _models_cache["data"]

    models: list[dict] = []
    errors: list[str] = []
    bedrock = control_client()

    try:
        resp = bedrock.list_foundation_models(byOutputModality="TEXT")
        for m in resp.get("modelSummaries", []):
            if m.get("modelLifecycle", {}).get("status") != "ACTIVE":
                continue
            if "ON_DEMAND" not in m.get("inferenceTypesSupported", []):
                continue
            models.append(
                {
                    "id": m["modelId"],
                    "name": m.get("modelName", m["modelId"]),
                    "provider": m.get("providerName", ""),
                    "type": "foundation-model",
                    "streaming": m.get("responseStreamingSupported", True),
                }
            )
    except Exception as e:  # noqa: BLE001 - kullanıcıya gösterilecek
        errors.append(f"list_foundation_models: {e}")

    try:
        token = None
        while True:
            kwargs = {"typeEquals": "SYSTEM_DEFINED", "maxResults": 100}
            if token:
                kwargs["nextToken"] = token
            resp = bedrock.list_inference_profiles(**kwargs)
            for p in resp.get("inferenceProfileSummaries", []):
                if p.get("status") != "ACTIVE":
                    continue
                pid = p["inferenceProfileId"]
                # "us.anthropic.claude-..." -> "Anthropic"
                parts = pid.split(".")
                provider = parts[1].capitalize() if len(parts) > 2 else ""
                models.append(
                    {
                        "id": pid,
                        "name": p.get("inferenceProfileName", pid),
                        "provider": provider,
                        "type": "inference-profile",
                        "streaming": True,
                    }
                )
            token = resp.get("nextToken")
            if not token:
                break
    except Exception as e:  # noqa: BLE001
        errors.append(f"list_inference_profiles: {e}")

    extra = [x.strip() for x in os.getenv("EXTRA_MODEL_IDS", "").split(",") if x.strip()]
    known = {m["id"] for m in models}
    for mid in extra:
        if mid not in known:
            models.append({"id": mid, "name": mid, "provider": "custom", "type": "custom", "streaming": True})

    models.sort(key=lambda m: (m["provider"].lower(), m["name"].lower()))
    data = {"region": REGION, "models": models, "errors": errors}
    if models:
        _models_cache.update(ts=time.time(), data=data)
    return data


def build_messages(history: list[dict]) -> list[dict]:
    """DB mesajlarını Converse formatına çevirir.

    Converse; user ile başlayan ve user/assistant olarak sırayla ilerleyen bir
    liste ister. Hata kayıtlarını atlar, ardışık aynı roldeki mesajları birleştirir.
    """
    out: list[dict] = []
    for m in history:
        role = m["role"]
        if role not in ("user", "assistant") or not m["content"].strip():
            continue
        if out and out[-1]["role"] == role:
            out[-1]["content"][0]["text"] += "\n\n" + m["content"]
        else:
            out.append({"role": role, "content": [{"text": m["content"]}]})
    while out and out[0]["role"] != "user":
        out.pop(0)
    return out


def build_request(
    model_id: str,
    messages: list[dict],
    system: str | None,
    max_tokens: int | None,
    temperature: float | None,
    top_p: float | None,
) -> dict:
    req: dict = {"modelId": model_id, "messages": messages}
    if system and system.strip():
        req["system"] = [{"text": system}]
    inf: dict = {}
    if max_tokens:
        inf["maxTokens"] = int(max_tokens)
    # Bazı yeni modeller sampling parametrelerini reddediyor; yalnızca verilirse gönder.
    if temperature is not None:
        inf["temperature"] = float(temperature)
    if top_p is not None:
        inf["topP"] = float(top_p)
    if inf:
        req["inferenceConfig"] = inf
    return req


def converse(req: dict) -> dict:
    resp = runtime_client().converse(**req)
    blocks = resp.get("output", {}).get("message", {}).get("content", [])
    text = "".join(b.get("text", "") for b in blocks)
    reasoning = "".join(
        b.get("reasoningContent", {}).get("reasoningText", {}).get("text", "") for b in blocks
    )
    usage = resp.get("usage", {})
    return {
        "text": text,
        "reasoning": reasoning or None,
        "stop_reason": resp.get("stopReason"),
        "input_tokens": usage.get("inputTokens"),
        "output_tokens": usage.get("outputTokens"),
        "latency_ms": resp.get("metrics", {}).get("latencyMs"),
    }


def converse_stream(req: dict):
    """(tip, veri) çiftleri üretir: ('text', str) | ('reasoning', str) | ('stop', str) | ('usage', dict)."""
    resp = runtime_client().converse_stream(**req)
    for event in resp["stream"]:
        if "contentBlockDelta" in event:
            delta = event["contentBlockDelta"].get("delta", {})
            if "text" in delta:
                yield "text", delta["text"]
            elif "reasoningContent" in delta:
                rt = delta["reasoningContent"].get("text")
                if rt:
                    yield "reasoning", rt
        elif "messageStop" in event:
            yield "stop", event["messageStop"].get("stopReason")
        elif "metadata" in event:
            md = event["metadata"]
            yield "usage", {
                "input_tokens": md.get("usage", {}).get("inputTokens"),
                "output_tokens": md.get("usage", {}).get("outputTokens"),
                "latency_ms": md.get("metrics", {}).get("latencyMs"),
            }
        else:
            for key in (
                "internalServerException",
                "modelStreamErrorException",
                "validationException",
                "throttlingException",
                "serviceUnavailableException",
            ):
                if key in event:
                    raise RuntimeError(f"{key}: {event[key].get('message', '')}")
