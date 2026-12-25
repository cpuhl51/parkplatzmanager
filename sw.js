// Netz zuerst, Zwischenspeicher nur als Reserve. Die Version hier mit version.json gleich halten.
importScripts("i18n.js");
const CACHE = "parkapp-" + self.registration.scope + "-1.0.1";
const SHELL = ["./", "style.css", "i18n.js", "app.js", "version.json", "img/icon-192.png"];
self.addEventListener("install", e => {
  e.waitUntil(caches.open(CACHE).then(c => c.addAll(SHELL)).then(() => self.skipWaiting()));
});
self.addEventListener("activate", e => {
  const mine = "parkapp-" + self.registration.scope + "-";
  e.waitUntil(caches.keys()
    .then(ks => Promise.all(ks.filter(k => k.startsWith(mine) && k !== CACHE).map(k => caches.delete(k))))
    .then(() => self.clients.claim()));
});
self.addEventListener("fetch", e => {
  const u = new URL(e.request.url);
  if (e.request.method !== "GET" || u.origin !== location.origin || u.pathname.endsWith(".php")) return;
  e.respondWith(fetch(e.request).then(r => {
    if (r.ok && r.type === "basic") {
      const copy = r.clone();
      e.waitUntil(caches.open(CACHE).then(c => c.put(e.request, copy)));
    }
    return r;
  }).catch(async () => (await caches.match(e.request)) || (e.request.mode === "navigate" && await caches.match("./")) || Response.error()));
});


// --- Push: Der Server schickt nur Bausteine, Text und Datum entstehen hier in der Sprache des Geräts. ---
function period(m) {
  const loc = m.l === "en" ? "en-GB" : "de-AT", d = x => new Date(x * 1000);
  const day = x => d(x).toLocaleDateString(loc, { timeZone: m.tz, weekday: "short", day: "numeric", month: "numeric" });
  const time = x => d(x).toLocaleTimeString(loc, { timeZone: m.tz, hour: "2-digit", minute: "2-digit" });
  const a = day(m.s) + ", " + time(m.s), b = (day(m.s) === day(m.e) ? "" : day(m.e) + ", ") + time(m.e);
  return (TEXT[m.l] || TEXT.de).range.replace("{a}", () => a).replace("{b}", () => b);
}
self.addEventListener("push", e => {
  // Es muss immer etwas angezeigt werden, sonst sperrt das iPhone die Nachrichten.
  let title = "Parkplatzmanager", body = "", m = {};
  try {
    m = e.data.json();
    const x = (TEXT[m.l] || TEXT.de).push[m.k], v = { ...m.v, r: m.s ? period(m) : "" };
    const fill = s => s.replace(/\{(\w+)\}/g, (_, k) => v[k] ?? "");
    title = fill(x[0]);
    body = fill(x[1]) + (m.v.m ? "\n" + m.v.m : "");
  } catch { /* allgemeine Nachricht */ }
  e.waitUntil(Promise.all([
    self.registration.showNotification(title, { body, lang: m.l, tag: m.tag, renotify: !!m.tag, icon: "img/icon-192.png", badge: "img/badge.png", data: { url: m.url || "#home" } }),
    self.clients.matchAll({ type: "window" }).then(cs => cs.forEach(c => c.postMessage({ refresh: true })))
  ]));
});
self.addEventListener("notificationclick", e => {
  e.notification.close();
  const go = e.notification.data?.url || "#home";
  e.waitUntil((async () => {
    const open = (await self.clients.matchAll({ type: "window" }))[0];
    if (open) {
      try { await open.focus(); open.postMessage({ go }); return; } catch { /* dann neu öffnen */ }
    }
    await self.clients.openWindow(new URL("./" + go, self.registration.scope).href);
  })());
});
