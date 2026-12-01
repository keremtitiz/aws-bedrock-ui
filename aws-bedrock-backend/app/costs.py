"""Token kullanımından tahmini Bedrock maliyeti.

Maliyet = giriş_token / 1e6 × giriş_fiyatı + çıkış_token / 1e6 × çıkış_fiyatı  (USD)
Gruplar: gün (UTC; AWS faturası UTC günleriyle çalışır), model, konuşma, giriş oturumu.
Tutarlar yuvarlanmaz (biçimlendirme arayüzde yapılır); böylece Python ve PHP aynı sırayla
topladığı için bit bit aynı sonucu verir.
PHP sürümü (aws-bedrock-backend-php/src/Costs.php) aynı hesabı aynı biçimde döndürür.
"""
import datetime as dt

from . import db, prices


def _empty() -> dict:
    return {"requests": 0, "input_tokens": 0, "output_tokens": 0, "cost": 0.0}


def _add(bucket: dict, inp: int, out: int, cost: float) -> None:
    bucket["requests"] += 1
    bucket["input_tokens"] += inp
    bucket["output_tokens"] += out
    bucket["cost"] += cost


def report(start: float | None, end: float | None) -> dict:
    overrides = db.price_overrides()
    price_data = prices.load()
    rows = db.usage_rows(start, end)

    totals = _empty() | {"unpriced_requests": 0}
    unpriced_models: set[str] = set()
    by_day: dict[str, dict] = {}
    by_model: dict[str, dict] = {}
    by_conv: dict[str, dict] = {}
    by_sess: dict[str, dict] = {}
    price_cache: dict[str, dict | None] = {}

    for r in rows:
        mid = r["model_id"]
        if mid not in price_cache:
            price_cache[mid] = prices.lookup(mid, overrides)
        p = price_cache[mid]
        inp, out = int(r["input_tokens"] or 0), int(r["output_tokens"] or 0)
        if p:
            cost = inp / 1e6 * p["input_per_mtok"] + out / 1e6 * p["output_per_mtok"]
        else:
            cost = 0.0
            totals["unpriced_requests"] += 1
            unpriced_models.add(mid)
        ts = r["created_at"]

        _add(totals, inp, out, cost)

        day = dt.datetime.fromtimestamp(ts, dt.timezone.utc).strftime("%Y-%m-%d")
        _add(by_day.setdefault(day, {"day": day} | _empty()), inp, out, cost)

        _add(by_model.setdefault(mid, {"model_id": mid, "price": p} | _empty()), inp, out, cost)

        cid = r["conversation_id"] or ""
        conv = by_conv.setdefault(cid, {
            "id": r["conversation_id"],
            "title": r["conversation_title"],          # None -> konuşma silinmiş
            "deleted": r["conversation_title"] is None,
            "models": [],
            "first_at": ts,
            "last_at": ts,
        } | _empty())
        _add(conv, inp, out, cost)
        conv["last_at"] = ts
        if mid not in conv["models"]:
            conv["models"].append(mid)

        sid = r["auth_session"]
        key = sid or ""
        kind = "unknown" if not sid else ("api-key" if sid == "api-key" else "login")
        sess = by_sess.setdefault(key, {
            "id": sid,
            "kind": kind,
            "username": r["session_username"],
            "ip": r["session_ip"],
            "user_agent": r["session_user_agent"],
            "started_at": r["session_started_at"],
            "first_at": ts,
            "last_at": ts,
        } | _empty())
        _add(sess, inp, out, cost)
        sess["last_at"] = ts

    def finish(items: list[dict]) -> list[dict]:
        for it in items:
            if "models" in it:
                it["models"].sort()
        return items

    totals["unpriced_models"] = sorted(unpriced_models)
    return {
        "currency": "USD",
        "range": {"from": start, "to": end},
        "prices": {
            "region": price_data.get("region"),
            "generated_at": price_data.get("generated_at"),
            "source": price_data.get("source"),
        },
        "totals": totals,
        "by_day": finish(sorted(by_day.values(), key=lambda d: d["day"])),
        "by_model": finish(sorted(by_model.values(), key=lambda m: (-m["cost"], m["model_id"]))),
        "by_conversation": finish(sorted(by_conv.values(), key=lambda c: (-c["last_at"], c["id"] or ""))),
        "by_session": finish(sorted(by_sess.values(), key=lambda s: (-s["last_at"], s["id"] or ""))),
    }


def price_table() -> dict:
    data = prices.load()
    return {
        "region": data.get("region"),
        "generated_at": data.get("generated_at"),
        "source": data.get("source"),
        "note": data.get("note"),
        "unit": "USD / 1M token",
        "models": data.get("models", {}),
        "unmatched": data.get("unmatched", []),
        "overrides": {
            k: {"input_per_mtok": v["input_per_mtok"], "output_per_mtok": v["output_per_mtok"],
                "updated_at": v["updated_at"]}
            for k, v in db.price_overrides().items()
        },
    }
