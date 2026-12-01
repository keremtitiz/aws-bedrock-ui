"""Bedrock token fiyatları.

Fiyatlar AWS Price List API'den (herkese açık, kimlik doğrulama gerektirmez) alınır, hesaptaki
model ID'leriyle eşlenir ve pricing/bedrock-prices.json dosyasına yazılır. Her iki backend
(Python ve PHP) çalışma anında yalnızca bu JSON dosyasını okur.

Güncellemek için:
    docker compose exec aws-bedrock-backend python -m app.prices update
"""
import argparse
import datetime as dt
import json
import os
import re
import sys
import urllib.request

PRICES_FILE = os.getenv("PRICES_FILE", "/pricing/bedrock-prices.json")
PRICE_LIST_URL = "https://pricing.us-east-1.amazonaws.com/offers/v1.0/aws/{service}/current/{region}/index.json"
# Bedrock fiyatları üç ayrı "servis" altında yayımlanıyor (Amazon modelleri, pazar yeri modelleri, Anthropic vb.)
SERVICES = ("AmazonBedrock", "AmazonBedrockFoundationModels", "AmazonBedrockService")
REGION_PREFIXES = {"us", "eu", "apac", "global", "jp", "au", "ca", "us-gov", "sa", "mx"}

# Standart on-demand metin token kayıtları; batch, önbellek, priority, flex, uzun bağlam vb. hariç
_TOKEN_TYPE = re.compile(r"^(text )?(input|output) tokens?( global)?$", re.I)
_EXCLUDE = re.compile(r"batch|cache|priority|flex|ultrafast|long|provision|custom|training|reserved|"
                      r"image|video|audio|speech|latency", re.I)
_UNIT_PER_MTOK = {"1k tokens": 1000.0, "1m tokens": 1.0}
_STOPWORDS = {"instruct", "chat", "it", "model", "text", "edition", "amazon", "bedrock"}


# ---------------------------------------------------------------- çalışma anı
_cache: dict = {"mtime": None, "data": None}


def load() -> dict:
    """Fiyat dosyasını okur (değişmediyse önbellekten)."""
    try:
        mtime = os.path.getmtime(PRICES_FILE)
    except OSError:
        return {"models": {}, "region": None, "generated_at": None}
    if _cache["mtime"] != mtime:
        with open(PRICES_FILE, encoding="utf-8") as f:
            _cache.update(mtime=mtime, data=json.load(f))
    return _cache["data"]


def base_id(model_id: str) -> str:
    """'us.anthropic.claude-x' -> 'anthropic.claude-x' (bölge öneki atılır)."""
    head, _, rest = model_id.partition(".")
    return rest if rest and head.lower() in REGION_PREFIXES else model_id


def lookup(model_id: str | None, overrides: dict) -> dict | None:
    """Etkin fiyat: elle girilen > AWS listesi (tam ID) > AWS listesi (bölge öneki olmadan)."""
    if not model_id:
        return None
    if model_id in overrides:
        o = overrides[model_id]
        return {"input_per_mtok": o["input_per_mtok"], "output_per_mtok": o["output_per_mtok"], "source": "manual"}
    models = load().get("models", {})
    p = models.get(model_id) or models.get(base_id(model_id))
    if p:
        return {"input_per_mtok": p["input_per_mtok"], "output_per_mtok": p["output_per_mtok"], "source": "aws"}
    return None


# ---------------------------------------------------------------- güncelleme (CLI)
def _tokens(text: str, drop: set[str]) -> tuple:
    text = re.sub(r"([a-z])(\d)|(\d)([a-z])", lambda m: " ".join(x for x in m.groups() if x), text.lower())
    toks = [t for t in re.split(r"[^a-z0-9]+", text) if t and t != "0" and t not in _STOPWORDS and t not in drop]
    return tuple(sorted(toks))


def _strip_version(model_base: str) -> str:
    # 'anthropic.claude-haiku-4-5-20251001-v1:0' -> 'anthropic.claude-haiku-4-5'
    return re.sub(r"(-\d{8})?(-v\d+)?(:\d+)*$", "", model_base)


def fetch_price_records(region: str) -> list[dict]:
    records = []
    for service in SERVICES:
        url = PRICE_LIST_URL.format(service=service, region=region)
        with urllib.request.urlopen(url, timeout=120) as r:
            data = json.load(r)
        terms = data.get("terms", {}).get("OnDemand", {})
        for sku, prod in data.get("products", {}).items():
            a = prod.get("attributes", {})
            itype = (a.get("inferenceType") or a.get("mantleinferencetypes") or "").strip()
            usage = a.get("usagetype", "")
            tier = a.get("service_tier", "")
            if not _TOKEN_TYPE.match(itype) or _EXCLUDE.search(usage + " " + a.get("feature", "")):
                continue
            if tier not in ("", "standard", "global-standard"):
                continue
            for term in terms.get(sku, {}).values():
                for dim in term.get("priceDimensions", {}).values():
                    factor = _UNIT_PER_MTOK.get(dim.get("unit", "").lower())
                    usd = dim.get("pricePerUnit", {}).get("USD")
                    if factor is None or usd is None:
                        continue
                    records.append({
                        "name": a.get("model", ""),
                        "provider": a.get("provider", ""),
                        "usagetype": usage,
                        "kind": "input" if "input" in itype.lower() else "output",
                        "scope": "global" if ("global" in usage.lower() or "global" in itype.lower()
                                              or tier == "global-standard") else "regional",
                        "mantle": "mantle" in usage.lower(),
                        "per_mtok": round(float(usd) * factor, 6),
                    })
    return records


def match_models(models: list[dict], records: list[dict]) -> tuple[dict, list[str]]:
    by_name: dict[tuple, list[dict]] = {}
    for rec in records:
        drop = set(_tokens(rec["provider"], set()))
        by_name.setdefault(_tokens(rec["name"], drop), []).append(rec)

    out, unmatched = {}, []
    for m in models:
        mid = m["id"]
        base = base_id(mid)
        stem = _strip_version(base)
        provider_seg, _, model_part = stem.partition(".")
        scope = "global" if mid.lower().startswith("global.") else "regional"

        # 1) usagetype içinde model ID'si geçen kayıtlar (ör. 'USE1-nvidia.nemotron-super-3-120b-input-tokens')
        #    Sürüm ekli ('...-nano-9b-v2') ve eksiz ('...-haiku-4-5') biçimler denenir.
        id_cands = []
        for s in dict.fromkeys([re.sub(r"(:\d+)+$", "", base), stem]):
            hint = re.compile(re.escape(s) + r"-(mantle|input|output)", re.I)
            id_cands = [r for r in records if hint.search(r["usagetype"])]
            if id_cands:
                break
        # 2) Ada göre: model ID'sinden ve Bedrock'taki model adından türetilen kelime kümeleri
        keys = {_tokens(model_part or stem, {provider_seg})}
        name = re.sub(r"^(us|eu|apac|global|jp|au|ca)\s+", "", m.get("name", ""), flags=re.I)
        keys.add(_tokens(name, set(_tokens(m.get("provider", ""), set())) | {provider_seg}))
        name_cands = [r for k in keys for r in by_name.get(k, [])]
        if len({c["name"] for c in name_cands}) > 1:
            name_cands = []  # belirsiz: birden çok farklı model adı eşleşti, tahmin etme
        if not id_cands and not name_cands:
            unmatched.append(mid)
            continue

        def pick(kind):
            # Önce istenen kapsam (global/bölgesel) ID kayıtlarında, sonra ad kayıtlarında aranır;
            # ikisinde de yoksa diğer kapsama düşülür.
            other = "regional" if scope == "global" else "global"
            for want_scope in (scope, other):
                for how, pool in (("id", id_cands), ("name", name_cands)):
                    same = [c for c in pool if c["kind"] == kind and c["scope"] == want_scope]
                    same.sort(key=lambda c: c["mantle"])  # bedrock-runtime kaydı mantle'dan önce
                    if same:
                        return same[0], how
            return None, None

        (i, how), (o, _) = pick("input"), pick("output")
        if not i or not o:
            unmatched.append(mid)
            continue
        out[mid] = {
            "name": i["name"],
            "input_per_mtok": i["per_mtok"],
            "output_per_mtok": o["per_mtok"],
            "scope": i["scope"],
            "match": how,
        }
    return out, unmatched


def update(region: str | None = None, path: str = PRICES_FILE) -> dict:
    from . import bedrock

    region = region or bedrock.REGION
    listing = bedrock.list_models(refresh=True)
    if not listing["models"]:
        raise RuntimeError("Bedrock model listesi alınamadı: " + "; ".join(listing["errors"]))
    records = fetch_price_records(region)
    prices, unmatched = match_models(listing["models"], records)
    data = {
        "region": region,
        "currency": "USD",
        "unit": "USD / 1M token",
        "generated_at": dt.datetime.now(dt.timezone.utc).replace(microsecond=0).isoformat().replace("+00:00", "Z"),
        "source": "AWS Price List API: " + ", ".join(SERVICES),
        "note": "Standart on-demand metin token fiyatları. 'global.' profilleri global fiyatı, diğerleri bölgesel fiyatı kullanır.",
        "models": dict(sorted(prices.items())),
        "unmatched": sorted(unmatched),
    }
    tmp = path + ".tmp"
    with open(tmp, "w", encoding="utf-8") as f:
        json.dump(data, f, ensure_ascii=False, indent=1)
        f.write("\n")
    os.replace(tmp, path)
    return data


def _cli() -> None:
    ap = argparse.ArgumentParser(prog="python -m app.prices")
    sub = ap.add_subparsers(dest="cmd", required=True)
    up = sub.add_parser("update", help="AWS Price List API'den fiyatları çekip eşle")
    up.add_argument("--region", help="Varsayılan: AWS_REGION")
    up.add_argument("--out", default=PRICES_FILE)
    args = ap.parse_args()
    if args.cmd == "update":
        d = update(args.region, args.out)
        print(f"{len(d['models'])} model fiyatlandırıldı, {len(d['unmatched'])} model eşleşmedi -> {args.out}")
        if d["unmatched"]:
            print("Eşleşmeyenler (arayüzden elle fiyat girilebilir):", file=sys.stderr)
            for mid in d["unmatched"]:
                print("  " + mid, file=sys.stderr)


if __name__ == "__main__":
    _cli()
