// aws-bedrock · maliyet sayfası
const $ = (id) => document.getElementById(id);
const LS = "aws-bedrock:";
const state = { range: localStorage.getItem(LS + "costRange") || "30d", data: null, prices: null, me: null, editing: null };

// ------------------------------------------------------------ biçimlendirme
const nf = new Intl.NumberFormat("tr-TR");
function usd(x) {
  if (!x) return "$0";
  // Küçük tutarlar (0,0004 $ gibi) kaybolmasın: en az 2 anlamlı basamak
  const decimals = Math.min(8, Math.max(2, Math.ceil(-Math.log10(Math.abs(x))) + 2));
  return new Intl.NumberFormat("tr-TR", { style: "currency", currency: "USD", minimumFractionDigits: decimals, maximumFractionDigits: decimals }).format(x);
}
function tl(x) {
  return new Intl.NumberFormat("tr-TR", { style: "currency", currency: "TRY", minimumFractionDigits: 2, maximumFractionDigits: x && x < 1 ? 4 : 2 }).format(x);
}
function price(x) {
  return new Intl.NumberFormat("tr-TR", { style: "currency", currency: "USD", minimumFractionDigits: 2, maximumFractionDigits: 4 }).format(x);
}
function compact(n) {
  return new Intl.NumberFormat("tr-TR", { notation: n >= 10000 ? "compact" : "standard", maximumFractionDigits: 1 }).format(n);
}
function dateTime(ts) {
  return ts ? new Date(ts * 1000).toLocaleString("tr-TR", { dateStyle: "short", timeStyle: "short" }) : "–";
}
function dayLabel(day) {
  const [y, m, d] = day.split("-").map(Number);
  return new Date(Date.UTC(y, m - 1, d)).toLocaleDateString("tr-TR", { day: "numeric", month: "short", timeZone: "UTC" });
}
function shortUA(ua) {
  if (!ua) return "–";
  const b = /Edg\//.test(ua) ? "Edge" : /Chrome\//.test(ua) ? "Chrome" : /Firefox\//.test(ua) ? "Firefox"
    : /Safari\//.test(ua) ? "Safari" : /curl\//.test(ua) ? "curl" : /python/i.test(ua) ? "Python" : ua.split(/[ /]/)[0];
  const os = /Mac OS X|Macintosh/.test(ua) ? "macOS" : /Windows/.test(ua) ? "Windows" : /Android/.test(ua) ? "Android"
    : /iPhone|iPad/.test(ua) ? "iOS" : /Linux/.test(ua) ? "Linux" : "";
  return os ? `${b} · ${os}` : b;
}
function rate() {
  const r = parseFloat($("rate").value);
  return r > 0 ? r : null;
}

// ------------------------------------------------------------ api
async function api(path, opts = {}) {
  const res = await fetch(path, { ...opts, headers: opts.body ? { "Content-Type": "application/json" } : {} });
  if (res.status === 401) { location.replace("/login?next=/costs"); throw new Error("Oturum sona erdi."); }
  if (!res.ok) {
    let d = res.statusText; try { d = (await res.json()).detail || d; } catch {}
    throw new Error(`${res.status} ${d}`);
  }
  return res.json();
}

function rangeBounds(range) {
  const now = new Date();
  const startOfDay = new Date(now.getFullYear(), now.getMonth(), now.getDate());
  switch (range) {
    case "today": return { from: startOfDay / 1000 };
    case "7d": return { from: (startOfDay - 6 * 864e5) / 1000 };
    case "30d": return { from: (startOfDay - 29 * 864e5) / 1000 };
    case "month": return { from: new Date(now.getFullYear(), now.getMonth(), 1) / 1000 };
    default: return {};
  }
}

async function load() {
  // Yenilerken önceki görüntü soluk kalır (iskelet/zıplama yok)
  $("content").classList.add("loading");
  try {
    const b = rangeBounds(state.range);
    const q = b.from ? `?from=${Math.floor(b.from)}` : "";
    const [data, prices] = await Promise.all([api("/api/costs" + q), state.prices ? state.prices : api("/api/prices")]);
    state.data = data;
    state.prices = prices;
    render();
  } catch (e) {
    $("note").textContent = "Veri alınamadı: " + e.message;
  } finally {
    $("content").classList.remove("loading");
  }
}

// ------------------------------------------------------------ çizim yardımcıları
function el(tag, props = {}, ...children) {
  const n = document.createElement(tag);
  for (const [k, v] of Object.entries(props)) {
    if (k === "class") n.className = v;
    else if (k === "text") n.textContent = v;
    else if (k.startsWith("on")) n.addEventListener(k.slice(2), v);
    else if (v !== undefined && v !== null && v !== false) n.setAttribute(k, v === true ? "" : v);
  }
  for (const c of children.flat()) if (c !== null && c !== undefined) n.append(c instanceof Node ? c : document.createTextNode(String(c)));
  return n;
}
function table(target, headers, rows, empty = "Bu aralıkta kayıt yok.") {
  const t = $(target);
  t.replaceChildren();
  t.append(el("thead", {}, el("tr", {}, headers.map((h) => el("th", { class: h.num ? "num" : "", scope: "col", text: h.label })))));
  const tb = el("tbody");
  if (!rows.length) tb.append(el("tr", {}, el("td", { class: "empty", colspan: headers.length, text: empty })));
  for (const r of rows) tb.append(el("tr", { class: r.cls || "" }, r.cells.map((c, i) => el("td", { class: headers[i].num ? "num" : "" }, c))));
  t.append(tb);
}
function badge(text, kind = "") {
  return el("span", { class: "badge " + kind, text });
}

// ------------------------------------------------------------ render
function render() {
  const d = state.data;
  const t = d.totals;
  const r = rate();
  $("kTotal").textContent = usd(t.cost);
  $("kTotalTry").textContent = r ? "≈ " + tl(t.cost * r) : "";
  $("kRequests").textContent = nf.format(t.requests);
  $("kIn").textContent = compact(t.input_tokens);
  $("kIn").title = nf.format(t.input_tokens);
  $("kOut").textContent = compact(t.output_tokens);
  $("kOut").title = nf.format(t.output_tokens);
  $("kUnpriced").textContent = nf.format(t.unpriced_requests);
  $("kUnpricedStatus").hidden = !t.unpriced_requests;
  $("kUnpricedTile").classList.toggle("warn", t.unpriced_requests > 0);

  renderChart(d);
  table("dayTable",
    [{ label: "Gün (UTC)" }, { label: "Sorgu", num: 1 }, { label: "Giriş token", num: 1 }, { label: "Çıkış token", num: 1 }, { label: "Maliyet", num: 1 }],
    d.by_day.slice().reverse().map((x) => ({ cells: [x.day, nf.format(x.requests), nf.format(x.input_tokens), nf.format(x.output_tokens), usd(x.cost)] })));

  const myId = state.me && state.me.session_id;
  table("sessionTable",
    [{ label: "Oturum" }, { label: "Kullanıcı" }, { label: "IP" }, { label: "Tarayıcı" }, { label: "Sorgu", num: 1 },
     { label: "Giriş token", num: 1 }, { label: "Çıkış token", num: 1 }, { label: "Maliyet", num: 1 }, { label: "Son kullanım" }],
    d.by_session.map((s) => {
      let first;
      if (s.kind === "api-key") first = badge("API anahtarı", "info");
      else if (s.kind === "unknown") first = el("span", {}, badge("Oturum kaydı yok", "muted"), el("small", { class: "muted", text: " bu özellikten önceki sorgular" }));
      else first = el("span", {}, dateTime(s.started_at), s.id === myId ? badge("Bu oturum", "good") : null);
      return {
        cls: s.id === myId ? "current" : "",
        cells: [first, s.username || "–", s.ip || "–", el("span", { title: s.user_agent || "", text: shortUA(s.user_agent) }),
          nf.format(s.requests), nf.format(s.input_tokens), nf.format(s.output_tokens), usd(s.cost), dateTime(s.last_at)],
      };
    }));

  table("convTable",
    [{ label: "Konuşma" }, { label: "Model" }, { label: "Sorgu", num: 1 }, { label: "Giriş token", num: 1 },
     { label: "Çıkış token", num: 1 }, { label: "Maliyet", num: 1 }, { label: "Son sorgu" }],
    d.by_conversation.map((c) => ({
      cells: [
        c.deleted ? el("span", { class: "muted", text: "(silinmiş konuşma)" }) : el("a", { href: "/?c=" + encodeURIComponent(c.id), text: c.title }),
        el("span", { class: "mono small", text: c.models.join(", ") }),
        nf.format(c.requests), nf.format(c.input_tokens), nf.format(c.output_tokens), usd(c.cost), dateTime(c.last_at),
      ],
    })));

  renderModels(d);
  renderPriceList();

  const p = d.prices;
  $("note").textContent =
    "Tahmini maliyettir: yalnızca bu uygulamadan yapılan sorguların token sayıları ile AWS'nin standart on-demand fiyatları çarpılır. " +
    "Vergi, kur farkı, önbellek/batch indirimleri ve bu uygulama dışındaki kullanım dahil değildir; kesin tutar için AWS Billing / Cost Explorer'a bakın. " +
    (p.generated_at ? `Fiyat listesi: ${p.region}, ${new Date(p.generated_at).toLocaleString("tr-TR")} (AWS Price List API).` : "Fiyat listesi bulunamadı.");
}

function priceCell(m) {
  if (!m.price) return el("span", {}, badge("Fiyat yok", "warn"));
  const src = m.price.source === "manual" ? badge("Elle", "info") : badge("AWS", "muted");
  return el("span", {}, `${price(m.price.input_per_mtok)} / ${price(m.price.output_per_mtok)} `, src);
}

function renderModels(d) {
  const overrides = state.prices ? state.prices.overrides : {};
  table("modelTable",
    [{ label: "Model" }, { label: "Fiyat (giriş / çıkış)" }, { label: "Sorgu", num: 1 }, { label: "Giriş token", num: 1 },
     { label: "Çıkış token", num: 1 }, { label: "Maliyet", num: 1 }, { label: "" }],
    d.by_model.map((m) => {
      const editing = state.editing === m.model_id;
      let priceTd, actions;
      if (editing) {
        const cur = m.price || { input_per_mtok: "", output_per_mtok: "" };
        const inI = el("input", { type: "number", min: "0", step: "0.0001", value: cur.input_per_mtok, "aria-label": "Giriş fiyatı (USD / 1M token)", class: "price-in" });
        const outI = el("input", { type: "number", min: "0", step: "0.0001", value: cur.output_per_mtok, "aria-label": "Çıkış fiyatı (USD / 1M token)", class: "price-in" });
        priceTd = el("span", { class: "price-edit" }, inI, " / ", outI);
        actions = el("span", { class: "actions" },
          el("button", { type: "button", class: "primary", text: "Kaydet", onclick: () => savePrice(m.model_id, inI.value, outI.value) }),
          el("button", { type: "button", text: "İptal", onclick: () => { state.editing = null; render(); } }));
      } else {
        priceTd = priceCell(m);
        actions = el("span", { class: "actions" },
          el("button", { type: "button", text: "Fiyatı düzenle", onclick: () => { state.editing = m.model_id; render(); } }),
          overrides[m.model_id] ? el("button", { type: "button", text: "AWS fiyatına dön", onclick: () => savePrice(m.model_id, null, null) }) : null);
      }
      return { cls: m.price ? "" : "warn-row", cells: [el("span", { class: "mono", text: m.model_id }), priceTd, nf.format(m.requests),
        nf.format(m.input_tokens), nf.format(m.output_tokens), m.price ? usd(m.cost) : "–", actions] };
    }));
}

function renderPriceList() {
  const p = state.prices;
  if (!p) return;
  $("priceMeta").textContent = p.generated_at
    ? `${Object.keys(p.models).length} model · ${p.region} · ${new Date(p.generated_at).toLocaleString("tr-TR")}. ${p.note || ""} ` +
      `Güncellemek için: docker compose exec aws-bedrock-backend python -m app.prices update`
    : "Fiyat dosyası bulunamadı (pricing/bedrock-prices.json).";
  const f = $("priceFilter").value.toLowerCase();
  const rows = Object.entries(p.models)
    .filter(([id, v]) => !f || id.toLowerCase().includes(f) || (v.name || "").toLowerCase().includes(f))
    .map(([id, v]) => {
      const o = p.overrides[id];
      return { cells: [el("span", { class: "mono", text: id }), v.name, v.scope === "global" ? "global" : "bölgesel",
        price(v.input_per_mtok), price(v.output_per_mtok), o ? el("span", {}, `${price(o.input_per_mtok)} / ${price(o.output_per_mtok)} `, badge("Elle", "info")) : "–"] };
    });
  for (const id of p.unmatched.filter((id) => !f || id.toLowerCase().includes(f))) {
    const o = p.overrides[id];
    rows.push({ cls: "warn-row", cells: [el("span", { class: "mono", text: id }), badge("AWS listesinde yok", "warn"), "–", "–", "–",
      o ? el("span", {}, `${price(o.input_per_mtok)} / ${price(o.output_per_mtok)} `, badge("Elle", "info")) : "–"] });
  }
  table("priceTable", [{ label: "Model ID" }, { label: "AWS adı" }, { label: "Kapsam" }, { label: "Giriş", num: 1 }, { label: "Çıkış", num: 1 }, { label: "Elle girilen" }],
    rows, "Eşleşen model yok.");
}

async function savePrice(modelId, inp, out) {
  const body = { model_id: modelId, input_per_mtok: inp === null || inp === "" ? null : Number(inp), output_per_mtok: out === null || out === "" ? null : Number(out) };
  try {
    await api("/api/prices", { method: "POST", body: JSON.stringify(body) });
    state.editing = null;
    state.prices = null; // yeniden çek
    await load();
  } catch (e) {
    alert("Fiyat kaydedilemedi: " + e.message);
  }
}

// ------------------------------------------------------------ grafik (tek seri: günlük maliyet)
function niceTicks(max, count = 4) {
  if (max <= 0) return [0];
  const raw = max / count;
  const mag = 10 ** Math.floor(Math.log10(raw));
  const step = [1, 2, 2.5, 5, 10].map((m) => m * mag).find((s) => s >= raw);
  const ticks = [];
  for (let v = 0; v <= max + step * 0.001; v += step) ticks.push(+v.toPrecision(12));
  if (ticks[ticks.length - 1] < max) ticks.push(+(ticks[ticks.length - 1] + step).toPrecision(12));
  return ticks;
}

function continuousDays(d) {
  const byDay = new Map(d.by_day.map((x) => [x.day, x]));
  const b = rangeBounds(state.range);
  const startTs = b.from ? b.from * 1000 : d.by_day.length ? Date.parse(d.by_day[0].day + "T00:00:00Z") : Date.now();
  const start = new Date(new Date(startTs).toISOString().slice(0, 10) + "T00:00:00Z");
  const end = new Date(new Date().toISOString().slice(0, 10) + "T00:00:00Z");
  const days = [];
  for (let t = start.getTime(); t <= end.getTime(); t += 864e5) {
    const key = new Date(t).toISOString().slice(0, 10);
    days.push(byDay.get(key) || { day: key, requests: 0, input_tokens: 0, output_tokens: 0, cost: 0 });
  }
  return days.length ? days : [{ day: end.toISOString().slice(0, 10), requests: 0, input_tokens: 0, output_tokens: 0, cost: 0 }];
}

function renderChart(d) {
  const box = $("chart");
  const days = continuousDays(d);
  const W = Math.max(320, box.clientWidth || 800);
  const H = 240, padL = 72, padR = 12, padT = 22, axisH = 28;
  const plotH = H - padT - axisH, plotW = W - padL - padR;
  const max = Math.max(...days.map((x) => x.cost));
  const ticks = niceTicks(max);
  const top = ticks[ticks.length - 1] || 1;
  const y = (v) => padT + plotH - (v / top) * plotH;
  const band = plotW / days.length;
  const bw = Math.max(2, Math.min(24, band * 0.6));
  const NS = "http://www.w3.org/2000/svg";
  const s = (tag, attrs) => { const n = document.createElementNS(NS, tag); for (const [k, v] of Object.entries(attrs)) n.setAttribute(k, v); return n; };

  const svg = s("svg", { width: W, height: H, viewBox: `0 0 ${W} ${H}`, role: "img", "aria-label": "Günlük maliyet, USD" });
  // Yatay ızgara (kıl çizgi) + y ekseni etiketleri; ondalık sayısı adıma göre (0,001 / 0,002 …)
  const stepV = ticks.length > 1 ? ticks[1] - ticks[0] : top;
  const mag = Math.floor(Math.log10(stepV) + 1e-9);
  const tickDec = Math.min(8, Math.max(2, -mag + (Math.abs(stepV / 10 ** mag - Math.round(stepV / 10 ** mag)) > 1e-6 ? 1 : 0)));
  const tickFmt = new Intl.NumberFormat("tr-TR", { style: "currency", currency: "USD", minimumFractionDigits: tickDec, maximumFractionDigits: tickDec });
  for (const tv of ticks) {
    const yy = Math.round(y(tv)) + 0.5;
    svg.append(s("line", { x1: padL, x2: W - padR, y1: yy, y2: yy, class: tv === 0 ? "axis" : "grid" }));
    const lbl = s("text", { x: padL - 8, y: yy + 4, "text-anchor": "end", class: "tick" });
    lbl.textContent = tv === 0 ? "$0" : tickFmt.format(tv);
    svg.append(lbl);
  }
  // X etiketleri: çakışmasın diye seyreltilir
  const every = Math.max(1, Math.ceil(days.length / Math.floor(plotW / 64)));
  days.forEach((x, i) => {
    if (i % every && i !== days.length - 1) return;
    const lbl = s("text", { x: padL + band * i + band / 2, y: H - 8, "text-anchor": "middle", class: "tick" });
    lbl.textContent = dayLabel(x.day);
    svg.append(lbl);
  });
  // Sütunlar: üstte 4px yuvarlak, tabanda kare
  const maxIdx = days.findIndex((x) => x.cost === max && max > 0);
  days.forEach((x, i) => {
    const cx = padL + band * i + band / 2;
    const g = s("g", { class: "bar", tabindex: 0, role: "img", "aria-label": `${dayLabel(x.day)}: ${usd(x.cost)}, ${x.requests} sorgu` });
    // Görünmez geniş tıklama/hover alanı (sütundan büyük)
    g.append(s("rect", { x: padL + band * i, y: padT, width: band, height: plotH, class: "hit" }));
    if (x.cost > 0) {
      const h = Math.max(2, padT + plotH - y(x.cost));
      const r = Math.min(4, bw / 2, h);
      const x0 = cx - bw / 2, y0 = padT + plotH - h, y1 = padT + plotH;
      g.append(s("path", {
        class: "col",
        d: `M${x0},${y1} V${y0 + r} Q${x0},${y0} ${x0 + r},${y0} H${x0 + bw - r} Q${x0 + bw},${y0} ${x0 + bw},${y0 + r} V${y1} Z`,
      }));
    }
    const show = (ev) => showTip(ev, g, x);
    g.addEventListener("pointermove", show);
    g.addEventListener("focus", show);
    g.addEventListener("pointerleave", hideTip);
    g.addEventListener("blur", hideTip);
    svg.append(g);
    // Seçici doğrudan etiket: yalnızca en yüksek gün
    if (i === maxIdx) {
      const lbl = s("text", { x: cx, y: y(x.cost) - 6, "text-anchor": "middle", class: "peak" });
      lbl.textContent = usd(x.cost);
      svg.append(lbl);
    }
  });
  box.replaceChildren(svg);
}

function showTip(ev, g, x) {
  const tip = $("tooltip");
  tip.replaceChildren(
    el("div", { class: "tv", text: usd(x.cost) + (rate() ? "  ·  ≈ " + tl(x.cost * rate()) : "") }),
    el("div", { class: "tl", text: `${dayLabel(x.day)} · ${nf.format(x.requests)} sorgu` }),
    el("div", { class: "tl", text: `${nf.format(x.input_tokens)} giriş / ${nf.format(x.output_tokens)} çıkış token` }),
  );
  tip.hidden = false;
  const card = $("chart").getBoundingClientRect();
  const r = g.getBoundingClientRect();
  const px = ev && ev.clientX ? ev.clientX : r.left + r.width / 2;
  const left = Math.min(Math.max(8, px - card.left + 12), card.width - tip.offsetWidth - 8);
  tip.style.left = ($("chart").offsetLeft + left) + "px";
  tip.style.top = ($("chart").offsetTop + 40) + "px"; // tepe etiketinin altında kalsın
}
function hideTip() {
  $("tooltip").hidden = true;
}

// ------------------------------------------------------------ olaylar
function markRange() {
  for (const b of document.querySelectorAll("#ranges button")) {
    const on = b.dataset.range === state.range;
    b.classList.toggle("on", on);
    b.setAttribute("aria-checked", on ? "true" : "false");
  }
}

window.addEventListener("DOMContentLoaded", () => {
  $("rate").value = localStorage.getItem(LS + "usdTry") || "";
  markRange();
  for (const b of document.querySelectorAll("#ranges button")) {
    b.onclick = () => { state.range = b.dataset.range; localStorage.setItem(LS + "costRange", state.range); markRange(); load(); };
  }
  $("rate").oninput = () => { localStorage.setItem(LS + "usdTry", $("rate").value); if (state.data) render(); };
  $("priceFilter").oninput = renderPriceList;
  let rt; window.addEventListener("resize", () => { clearTimeout(rt); rt = setTimeout(() => state.data && renderChart(state.data), 150); });
  api("/api/auth/me").then((u) => { state.me = u; $("whoami").textContent = u.username; if (state.data) render(); }).catch(() => {});
  load();
});
