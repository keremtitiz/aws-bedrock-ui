function safeNext() {
  const n = new URLSearchParams(location.search).get("next") || "/";
  // Yalnızca site içi yollar (açık yönlendirme önlemi)
  return n.startsWith("/") && !n.startsWith("//") && !n.startsWith("/\\") ? n : "/";
}

document.getElementById("loginForm").addEventListener("submit", async (ev) => {
  ev.preventDefault();
  const err = document.getElementById("loginError");
  const btn = document.getElementById("loginBtn");
  err.hidden = true;
  btn.disabled = true;
  try {
    const res = await fetch("/api/auth/login", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({
        username: document.getElementById("username").value,
        password: document.getElementById("password").value,
      }),
    });
    if (res.ok) {
      location.replace(safeNext());
      return;
    }
    let msg = "Giriş başarısız.";
    try { msg = (await res.json()).detail || msg; } catch {}
    err.textContent = msg;
    err.hidden = false;
    document.getElementById("password").value = "";
    document.getElementById("password").focus();
  } catch (e) {
    err.textContent = "Sunucuya ulaşılamadı: " + e.message;
    err.hidden = false;
  } finally {
    btn.disabled = false;
  }
});
