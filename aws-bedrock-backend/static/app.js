const $ = (id) => document.getElementById(id);
const state = { models: [], conversationId: null, busy: false };
const LS = "aws-bedrock:";

// Eski addan ("bedrock-connector:") kalan tarayıcı ayarlarını bir kez yeni öneke taşı
(() => {
  const OLD = "bedrock-connector:";
  for (const k of Object.keys(localStorage)) {
    if (!k.startsWith(OLD)) continue;
    const nk = LS + k.slice(OLD.length);
    if (localStorage.getItem(nk) === null) localStorage.setItem(nk, localStorage.getItem(k));
    localStorage.removeItem(k);
  }
})();

// ------------------------------------------------------------ yardımcılar
// Kimlik doğrulama HttpOnly oturum çereziyle yapılır; fetch aynı origin'de çerezi otomatik gönderir.
function headers(json = true) {
  return json ? { "Content-Type": "application/json" } : {};
}

function toLogin() {
  location.replace("/login?next=" + encodeURIComponent(location.pathname));
}

async function api(path, opts = {}) {
  const res = await fetch(path, { ...opts, headers: { ...headers(!!opts.body), ...(opts.headers || {}) } });
  if (res.status === 401) { toLogin(); throw new Error("Oturum sona erdi."); }
  if (!res.ok) {
    let detail = res.statusText;
    try { const j = await res.json(); detail = j.detail || j.error || detail; } catch {}
    throw new Error(`${res.status} ${detail}`);
  }
  return res.json();
}

function renderMarkdown(el, text) {
  if (window.marked && window.DOMPurify) {
    el.classList.remove("plain");
    el.innerHTML = DOMPurify.sanitize(marked.parse(text || ""));
  } else {
    el.classList.add("plain");
    el.textContent = text || "";
  }
}

function fmtDate(ts) {
  return new Date(ts * 1000).toLocaleString("tr-TR", { dateStyle: "short", timeStyle: "short" });
}

function persist() {
  for (const id of ["systemPrompt", "maxTokens", "temperature", "topP", "customModel"])
    localStorage.setItem(LS + id, $(id).value);
  localStorage.setItem(LS + "useHistory", $("useHistory").checked ? "1" : "0");
  // Modeller henüz yüklenmemişken kayıtlı seçimin üzerine yazma
  const model = $("modelSelect").value;
  if (state.models.some((m) => m.id === model)) localStorage.setItem(LS + "model", model);
}

function restore() {
  for (const id of ["systemPrompt", "maxTokens", "temperature", "topP", "customModel"]) {
    const v = localStorage.getItem(LS + id);
    if (v !== null) $(id).value = v;
  }
  $("useHistory").checked = localStorage.getItem(LS + "useHistory") !== "0";
}

function currentModel() {
  return $("customModel").value.trim() || $("modelSelect").value;
}

// ------------------------------------------------------------ modeller
async function loadModels(refresh = false) {
  $("modelSelect").innerHTML = "<option value=''>Yükleniyor…</option>";
  try {
    const data = await api(`/api/models${refresh ? "?refresh=true" : ""}`);
    state.models = data.models;
    $("region").textContent = data.region;
    if (data.errors?.length) console.warn("Model listesi uyarıları:", data.errors);
    if (!data.models.length) {
      $("modelSelect").innerHTML = "<option value=''>Model bulunamadı</option>";
      showError("Model listesi alınamadı. AWS kimlik bilgilerini/izinlerini kontrol edin.\n" + (data.errors || []).join("\n"));
      return;
    }
    renderModelOptions();
  } catch (e) {
    $("modelSelect").innerHTML = "<option value=''>Hata</option>";
    showError("Modeller yüklenemedi: " + e.message);
  }
}

function renderModelOptions() {
  const f = $("modelFilter").value.toLowerCase();
  const saved = localStorage.getItem(LS + "model");
  const sel = $("modelSelect");
  // Geçerli seçim gerçek bir modelse onu koru; değilse (ilk açılış/yenileme) kayıtlı modeli kullan.
  const prev = state.models.some((m) => m.id === sel.value) ? sel.value : saved;
  sel.innerHTML = "";
  const groups = {};
  for (const m of state.models) {
    if (f && !(`${m.id} ${m.name} ${m.provider}`.toLowerCase().includes(f))) continue;
    (groups[m.provider || "Diğer"] ||= []).push(m);
  }
  for (const [prov, list] of Object.entries(groups)) {
    const og = document.createElement("optgroup");
    og.label = prov;
    for (const m of list) {
      const o = document.createElement("option");
      o.value = m.id;
      o.textContent = `${m.name}  —  ${m.id}${m.type === "inference-profile" ? "  (profil)" : ""}`;
      og.appendChild(o);
    }
    sel.appendChild(og);
  }
  if (prev && [...sel.options].some((o) => o.value === prev)) sel.value = prev;
}

// ------------------------------------------------------------ konuşmalar
async function loadConversations() {
  const q = $("search").value.trim();
  try {
    const list = await api(`/api/conversations${q ? "?q=" + encodeURIComponent(q) : ""}`);
    const ul = $("convList");
    ul.innerHTML = "";
    for (const c of list) {
      const li = document.createElement("li");
      if (c.id === state.conversationId) li.classList.add("active");
      li.innerHTML = `<div class="t"><b></b><small></small></div><button class="del" title="Sil">✕</button>`;
      li.querySelector("b").textContent = c.title;
      li.querySelector("small").textContent = `${fmtDate(c.updated_at)} · ${c.message_count} mesaj · ${c.model_id || ""}`;
      li.onclick = () => openConversation(c.id);
      li.querySelector(".del").onclick = async (ev) => {
        ev.stopPropagation();
        if (!confirm(`"${c.title}" silinsin mi?`)) return;
        await api(`/api/conversations/${c.id}`, { method: "DELETE" });
        if (state.conversationId === c.id) newConversation();
        loadConversations();
      };
      ul.appendChild(li);
    }
  } catch (e) {
    console.error(e);
  }
}

async function openConversation(id) {
  if (state.busy) return;
  const conv = await api(`/api/conversations/${id}`);
  state.conversationId = id;
  $("messages").innerHTML = "";
  if (conv.system_prompt !== null && conv.system_prompt !== undefined) $("systemPrompt").value = conv.system_prompt;
  if (conv.model_id) {
    if (state.models.some((m) => m.id === conv.model_id)) { $("modelSelect").value = conv.model_id; $("customModel").value = ""; }
    else $("customModel").value = conv.model_id;
  }
  for (const m of conv.messages) addMessage(m.role, m.content, m);
  if (!conv.messages.length) $("messages").innerHTML = `<div class="empty">Boş konuşma.</div>`;
  loadConversations();
}

function newConversation() {
  state.conversationId = null;
  $("messages").innerHTML = `<div class="empty">Bir model seçin ve sorgunuzu yazın.</div>`;
  loadConversations();
  $("input").focus();
}

// ------------------------------------------------------------ mesajlar
function addMessage(role, content, meta = {}) {
  const box = $("messages");
  box.querySelector(".empty")?.remove();
  const div = document.createElement("div");
  div.className = `msg ${role}`;
  const head = document.createElement("div");
  head.className = "head";
  const left = document.createElement("span");
  const label = role === "user" ? "Siz" : role === "error" ? "Hata" : meta.model_id || "Model";
  left.textContent = label + (meta.created_at ? " · " + fmtDate(meta.created_at) : "");
  const right = document.createElement("span");
  right.className = "meta";
  head.append(left, right);
  const body = document.createElement("div");
  body.className = "body";
  div.append(head, body);
  if (role === "assistant") {
    div.dataset.raw = content;
    renderMarkdown(body, content);
    setMeta(div, meta);
  } else {
    body.textContent = content;
  }
  box.appendChild(div);
  box.scrollTop = box.scrollHeight;
  return div;
}

function setMeta(div, meta) {
  const right = div.querySelector(".meta");
  right.innerHTML = "";
  const parts = [];
  if (meta.input_tokens != null) parts.push(`giriş ${meta.input_tokens}`);
  if (meta.output_tokens != null) parts.push(`çıkış ${meta.output_tokens} token`);
  if (meta.latency_ms != null) parts.push(`${(meta.latency_ms / 1000).toFixed(1)} sn`);
  if (meta.stop_reason && meta.stop_reason !== "end_turn") parts.push(`durma: ${meta.stop_reason}`);
  right.append(parts.join(" · ") + " ");
  const copy = document.createElement("button");
  copy.className = "copy";
  copy.textContent = "kopyala";
  copy.onclick = () => navigator.clipboard.writeText(div.dataset.raw || div.querySelector(".body").innerText);
  right.appendChild(copy);
}

function showError(msg) {
  addMessage("error", msg);
}

// ------------------------------------------------------------ gönder
async function send(ev) {
  ev?.preventDefault();
  const text = $("input").value.trim();
  const model = currentModel();
  if (!text || state.busy) return;
  if (!model) return showError("Lütfen bir model seçin.");
  persist();

  state.busy = true;
  $("send").disabled = true;
  $("input").value = "";
  addMessage("user", text);
  const out = addMessage("assistant", "", { model_id: model });
  const body = out.querySelector(".body");
  body.classList.add("cursor");

  const payload = {
    message: text,
    model_id: model,
    conversation_id: state.conversationId,
    system: $("systemPrompt").value,
    max_tokens: parseInt($("maxTokens").value) || null,
    temperature: $("temperature").value === "" ? null : parseFloat($("temperature").value),
    top_p: $("topP").value === "" ? null : parseFloat($("topP").value),
    use_history: $("useHistory").checked,
    stream: true,
  };

  let answer = "", reasoning = "", reasoningEl = null;
  try {
    const res = await fetch("/api/chat", { method: "POST", headers: headers(), body: JSON.stringify(payload) });
    if (res.status === 401) { $("input").value = text; toLogin(); throw new Error("Oturum sona erdi."); }
    if (!res.ok) {
      let d = res.statusText; try { d = (await res.json()).detail || d; } catch {}
      throw new Error(`${res.status} ${d}`);
    }
    const reader = res.body.getReader();
    const dec = new TextDecoder();
    let buf = "";
    let lastRender = 0;
    while (true) {
      const { value, done } = await reader.read();
      if (done) break;
      buf += dec.decode(value, { stream: true });
      let idx;
      while ((idx = buf.indexOf("\n\n")) >= 0) {
        const chunk = buf.slice(0, idx); buf = buf.slice(idx + 2);
        if (!chunk.startsWith("data: ")) continue;
        const evt = JSON.parse(chunk.slice(6));
        if (evt.type === "meta") {
          const isNew = !state.conversationId;
          state.conversationId = evt.conversation_id;
          if (isNew) loadConversations();
        } else if (evt.type === "delta") {
          answer += evt.text;
          if (performance.now() - lastRender > 60) { renderMarkdown(body, answer); lastRender = performance.now(); $("messages").scrollTop = $("messages").scrollHeight; }
        } else if (evt.type === "reasoning") {
          reasoning += evt.text;
          if (!reasoningEl) {
            reasoningEl = document.createElement("details");
            reasoningEl.innerHTML = "<summary>Düşünme</summary><div></div>";
            out.insertBefore(reasoningEl, body);
          }
          reasoningEl.querySelector("div").textContent = reasoning;
        } else if (evt.type === "done") {
          setMeta(out, { ...evt.usage, latency_ms: evt.latency_ms, stop_reason: evt.stop_reason });
        } else if (evt.type === "error") {
          throw new Error(evt.error);
        }
      }
    }
    renderMarkdown(body, answer);
    out.dataset.raw = answer;
  } catch (e) {
    if (!answer) out.remove(); else renderMarkdown(body, answer);
    showError(e.message);
  } finally {
    body.classList.remove("cursor");
    state.busy = false;
    $("send").disabled = false;
    $("messages").scrollTop = $("messages").scrollHeight;
    loadConversations();
  }
}

// ------------------------------------------------------------ olaylar
window.addEventListener("DOMContentLoaded", () => {
  restore();
  $("composer").addEventListener("submit", send);
  $("input").addEventListener("keydown", (e) => {
    if (e.key === "Enter" && !e.shiftKey && !e.isComposing) { e.preventDefault(); send(); }
  });
  $("newChat").onclick = newConversation;
  $("toggleSettings").onclick = () => ($("settings").hidden = !$("settings").hidden);
  $("refreshModels").onclick = () => loadModels(true);
  $("modelFilter").oninput = renderModelOptions;
  $("modelSelect").onchange = persist;
  let t; $("search").oninput = () => { clearTimeout(t); t = setTimeout(loadConversations, 250); };
  for (const id of ["systemPrompt", "maxTokens", "temperature", "topP", "customModel", "useHistory"]) $(id).onchange = persist;
  localStorage.removeItem(LS + "apiKey"); // eski sürümden kalan kayıt
  $("logout").onclick = async () => {
    await fetch("/api/auth/logout", { method: "POST" }).catch(() => {});
    location.replace("/login");
  };
  api("/api/auth/me").then((u) => ($("whoami").textContent = u.username)).catch(() => {});

  loadModels().then(() => {
    // Maliyet sayfasından gelen bağlantı: /?c=<konuşma id>
    const c = new URLSearchParams(location.search).get("c");
    if (c) { history.replaceState(null, "", "/"); openConversation(c).catch((e) => showError("Konuşma açılamadı: " + e.message)); }
  });
  loadConversations();
});
