"use strict";
const $ = id => document.getElementById(id);
const store = {
  get(k) { try { return localStorage.getItem("parkapp_" + k); } catch { return null; } },
  set(k, v) { try { localStorage.setItem("parkapp_" + k, v); } catch { /* privat */ } }
};
let lang = store.get("lang") || (/^de/i.test(navigator.language || "de") ? "de" : "en");
let S = null, A = null, offline = "", installEvent = null;
let pendingCode = "", pendingGive = 0;

function t(key, vars = {}) {
  const s = TEXT[lang][key] ?? TEXT.de[key] ?? key;
  return typeof s === "string" ? s.replace(/\{(\w+)\}/g, (m, k) => vars[k] ?? m) : s;
}
/** Element bauen; Texte werden immer als Text eingesetzt, nie als HTML. */
function h(tag, attrs, ...kids) {
  const el = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs || {})) {
    if (v === null || v === undefined || v === false) continue;
    if (k.startsWith("on")) el.addEventListener(k.slice(2), v);
    else if (k === "value") el.value = v;
    else el.setAttribute(k, v === true ? "" : v);
  }
  el.append(...kids.flat().filter(x => x !== null && x !== undefined && x !== false));
  return el;
}
const btn = (label, onclick, cls = "") => h("button", { type: "button", class: "btn " + cls, onclick }, label);

// --- Zeit: immer in der Zeitzone der Gemeinschaft ---
const isoDay = ts => new Date(ts * 1000).toLocaleDateString("sv-SE", { timeZone: S.tz });
const toLocal = ts => isoDay(ts) + "T" + new Date(ts * 1000).toLocaleTimeString("sv-SE", { timeZone: S.tz, hour: "2-digit", minute: "2-digit" });
function when(ts) {
  const loc = lang === "de" ? "de-AT" : "en-GB", d = new Date(ts * 1000);
  const time = d.toLocaleTimeString(loc, { timeZone: S.tz, hour: "2-digit", minute: "2-digit" });
  if (isoDay(ts) === isoDay(Date.now() / 1000)) return time;
  const far = Math.abs(ts - Date.now() / 1000) > 300 * 86400;
  return d.toLocaleDateString(loc, { timeZone: S.tz, weekday: "short", day: "numeric", month: "numeric", year: far ? "numeric" : undefined }) + ", " + time;
}
const range = x => t("range", { a: when(x.start_at ?? x.start), b: when(x.end_at ?? x.end) });

// --- Server ---
async function api(action, data = {}) {
  let r, j;
  try {
    r = await fetch("api.php?a=" + action, { method: "POST", headers: { "Content-Type": "application/json", "X-Parkapp": "1" }, body: JSON.stringify(data) });
  } catch { throw new Error("offline"); }
  try { j = await r.json(); } catch { throw new Error("server"); } // Absturz am Server liefert kein JSON
  if (j.error) throw new Error(j.error);
  return j;
}
const errText = e => TEXT[lang]["e_" + e.message] || t("e_other");
let toastTimer;
function toast(msg) {
  const el = $("toast");
  el.textContent = msg;
  if (el.showPopover) { try { el.hidePopover(); el.showPopover(); } catch { /* ohne Vordergrund */ } } // auch über offenen Dialogen sichtbar
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => { el.textContent = ""; try { el.hidePopover?.(); } catch { /* schon zu */ } }, 5000);
}
/** Knopf sperren, Aktion ausführen, Fehler verständlich melden. */
async function act(button, fn) {
  if (button) button.disabled = true;
  try { await fn(); return true; }
  catch (e) {
    toast(errText(e));
    if (e.message === "login_required") { closeDlg(); await refresh(); }
    else if (["not_found", "taken", "request_gone"].includes(e.message)) await refresh();
    return false;
  }
  finally { if (button) button.disabled = false; }
}
async function refresh() {
  try {
    S = await api("state");
    offline = "";
  } catch (e) {
    if (e.message === "not_installed") { location.href = "install.php"; return; }
    if (e.message === "https_required") { $("view").replaceChildren(h("p", { class: "notice bad" }, errText(e))); return; }
    offline = e.message === "server" ? "server" : "offline";
  }
  render();
  if (!S?.me) pushSynced = pushOn = false;
  else if (!offline) {
    if (!pushSynced) { pushSynced = true; syncPush(); }
    if (pendingGive) {
      const r = S.requests.find(x => x.id === pendingGive && !x.mine);
      pendingGive = 0;
      if (r && S.me.spot) giveDlg(r); else toast(t("e_request_gone"));
    }
  }
}

// --- Push-Nachrichten: je Gerät ein- und ausschaltbar ---
const PUSH_KEY = "push" + new URL("./", location.href).pathname; // Beta und Live getrennt merken
const pushSupported = "serviceWorker" in navigator && "PushManager" in window && "Notification" in window;
const isIos = /iPhone|iPad|iPod/.test(navigator.userAgent) || (/Mac/.test(navigator.userAgent) && navigator.maxTouchPoints > 1);
const isApp = () => matchMedia("(display-mode: standalone)").matches || !!navigator.standalone;
let pushOn = false, pushSynced = false;
/** Was auf diesem Gerät gilt: on, off, denied, ios (erst installieren), none (geht nicht) */
function pushState() {
  if (isIos && !isApp()) return "ios";
  if (!pushSupported || !S.vapid) return "none";
  if (Notification.permission === "denied") return "denied";
  return pushOn ? "on" : "off";
}
const swReady = () => Promise.race([navigator.serviceWorker.ready, new Promise((_, no) => setTimeout(() => no(new Error("push_service")), 10000))]);
async function subscribe(reg) {
  const key = Uint8Array.from(atob(S.vapid.replace(/-/g, "+").replace(/_/g, "/")), c => c.charCodeAt(0));
  let sub = await reg.pushManager.getSubscription();
  const old = sub?.options?.applicationServerKey;
  if (old && String(new Uint8Array(old)) !== String(key)) { await sub.unsubscribe(); sub = null; } // App wurde neu eingerichtet
  try { sub ??= await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key }); }
  catch { throw new Error("push_service"); }
  const j = sub.toJSON();
  await api("push_on", { endpoint: j.endpoint, p256dh: j.keys.p256dh, auth: j.keys.auth, lang });
  pushOn = true;
}
/** Beim Start: Anmeldung des Geräts am Server auffrischen (neue Sitzung, neue Adresse, andere Sprache). */
async function syncPush() {
  if (!pushSupported || !S?.vapid || Notification.permission !== "granted" || store.get(PUSH_KEY) === "0") return;
  try {
    const reg = await swReady();
    if (store.get(PUSH_KEY) !== "1" && !await reg.pushManager.getSubscription()) return;
    await subscribe(reg);
  } catch { pushOn = false; }
  if (!dlg.open && !weekDrag && ["home", "settings"].includes($("view").dataset.route)) render();
}
async function pushEnable() {
  if (await Notification.requestPermission() !== "granted") { render(); throw new Error("push_denied"); }
  await subscribe(await swReady());
  store.set(PUSH_KEY, "1");
  render();
  toast(t("pushIsOn"));
}
async function pushDisable() {
  await api("push_off");
  store.set(PUSH_KEY, "0");
  pushOn = false;
  render();
  try { await (await (await swReady()).pushManager.getSubscription())?.unsubscribe(); } catch { /* am Server ist es schon aus */ }
}
function pushSettings() {
  const s = pushState();
  return [h("h2", {}, t("pushT")), h("p", {}, t("pushP_" + s)),
    s === "off" ? btn(t("pushEnable"), e => act(e.currentTarget, pushEnable), "primary") : null,
    s === "on" ? h("div", { class: "row" },
      btn(t("pushTest"), e => act(e.currentTarget, async () => { await api("push_test"); toast(t("pushTested")); })),
      btn(t("pushDisable"), e => act(e.currentTarget, pushDisable))) : null];
}
/** Einmaliger Vorschlag auf der Übersicht, bis er angenommen oder weggetippt wird. */
function pushCard() {
  const s = pushState();
  if (!["off", "ios"].includes(s) || store.get(PUSH_KEY) !== null) return null;
  return h("div", { class: "notice" }, h("strong", {}, t("pushCard")), h("p", {}, t("pushP_" + s)), h("div", { class: "row" },
    s === "off" ? btn(t("pushEnable"), e => act(e.currentTarget, pushEnable), "small primary") : null,
    btn(t(s === "off" ? "notNow" : "ok"), () => { store.set(PUSH_KEY, "0"); render(); }, "small")));
}

// --- Dialoge ---
const dlg = $("dlg");
function openDlg(title, ...body) {
  const id = "dlgTitle";
  dlg.setAttribute("aria-labelledby", id);
  dlg.classList.toggle("tall", body.some(x => x?.classList?.contains("picker")));
  dlg.replaceChildren(h("h2", { id }, title), ...body.filter(Boolean));
  if (!dlg.open) dlg.showModal();
  dlg.scrollTop = 0;
}
function closeDlg() { if (dlg.open) dlg.close(); }
dlg.addEventListener("click", e => { // nur außerhalb des Fensters schließen
  const r = dlg.getBoundingClientRect();
  if (e.target === dlg && (e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom)) closeDlg();
});
function confirmDlg(title, text, label, fn, danger = true) {
  openDlg(title, text && h("p", {}, text), h("div", { class: "foot" },
    btn(t("cancel"), closeDlg),
    btn(label, e => act(e.currentTarget, async () => { await fn(); closeDlg(); }), danger ? "danger" : "primary")));
}
const field = (label, input, hint) => h("label", { class: "field" }, h("span", {}, label), input, hint && h("small", {}, hint));

// --- Zeitraum mit dem Finger wählen: Kalender mit Griffen, darunter Stundenleiste ---
const addDays = (d, n) => { const x = new Date(d + "T00:00Z"); x.setUTCDate(x.getUTCDate() + n); return x.toISOString().slice(0, 10); };
const p2 = n => String(n).padStart(2, "0");
const at = (d, hour) => hour === 24 ? addDays(d, 1) + "T00:00" : d + "T" + p2(hour) + ":00";
const locale = () => lang === "de" ? "de-AT" : "en-GB";
const dayName = (d, o = { weekday: "short", day: "numeric", month: "numeric" }) => new Date(d + "T12:00Z").toLocaleDateString(locale(), { timeZone: "UTC", ...o });
const clamp = (x, a, b) => Math.min(b, Math.max(a, x));

/** free, busy: freie und belegte Zeiträume [von, bis] (busy nur bei einem bestimmten Platz); hours: übliche Stunden für ganze Tage; onchange(zeitraum) */
function rangePicker({ free, busy = null, hours, quick, onchange }) {
  const nowLocal = toLocal(Date.now() / 1000), today = nowLocal.slice(0, 10), last = addDays(today, 365);
  const nowHour = +nowLocal.slice(11, 13), late = +nowLocal.slice(14, 16) >= 30 ? 1 : 0;
  const zones = free.map(([a, b]) => [toLocal(a), toLocal(b)]), taken = (busy || []).map(([a, b]) => [toLocal(a), toLocal(b)]);
  const isBusy = (d, hour) => taken.some(([a, b]) => a < at(d, hour + 1) && b > at(d, hour));
  // Tag einfärben: die Breite des Feldes entspricht 24 Stunden
  const frac = (d, l) => l.slice(0, 10) < d ? 0 : l.slice(0, 10) > d ? 100 : (+l.slice(11, 13) + l.slice(14, 16) / 60) / 24 * 100;
  const layers = (d, list, color) => list.map(([a, b]) => [frac(d, a < nowLocal ? nowLocal : a), frac(d, b)]).filter(([a, b]) => b > a)
    .map(([a, b]) => `linear-gradient(90deg,transparent ${a}%,var(${color}) ${a}%,var(${color}) ${b}%,transparent ${b}%)`);
  const isFree = (d, hour) => { const from = d === today && hour === nowHour ? nowLocal : at(d, hour); return zones.some(([a, b]) => a <= from && b >= at(d, hour + 1)); };
  let d1 = today, d2 = today, h1 = nowHour, h2 = 24, own = false, month = today.slice(0, 7), shown = "";

  function setDays(a, b) {
    [d1, d2] = [a, b].map(d => d < today ? today : d > last ? last : d).sort();
    if (!own) { h1 = d1 === today ? nowHour : hours[0]; h2 = hours[1]; }
    update();
  }
  function span(n) {
    const end = nowHour + n + late;
    d1 = today; h1 = nowHour; own = false;
    [d2, h2] = end > 24 ? [addDays(today, 1), end - 24] : [today, end];
    month = today.slice(0, 7);
    update();
  }
  function setHour(which, hour) {
    own = true;
    if (which === "a") h1 = clamp(hour, d1 === today ? nowHour : 0, d1 === d2 ? h2 - 1 : 23);
    else h2 = clamp(hour, d1 === d2 ? h1 + 1 : 1, 24);
    update();
  }

  // Kalender
  const title = h("strong", { "aria-live": "polite" });
  const move = n => { const x = new Date(month + "-15T00:00Z"); x.setUTCMonth(x.getUTCMonth() + n); const m = x.toISOString().slice(0, 7); if (m >= today.slice(0, 7) && m <= last.slice(0, 7)) { month = m; update(false); } };
  const nav = (n, sign, label) => h("button", { type: "button", class: "iconbtn", "data-nav": n, "aria-label": label, onclick: () => move(n) }, sign);
  const cells = h("div", { class: "days" });
  const grips = { a: h("i", { class: "grip a", "data-grip": "a" }), b: h("i", { class: "grip b", "data-grip": "b" }) };
  const grid = h("div", { class: "grid", role: "group", "aria-label": t("pickDays") }, cells, grips.a, grips.b);
  function drawMonth() {
    shown = month;
    title.textContent = dayName(month + "-01", { month: "long", year: "numeric" });
    const first = month + "-01", offset = (new Date(first + "T00:00Z").getUTCDay() + 6) % 7;
    const len = new Date(Date.UTC(+month.slice(0, 4), +month.slice(5), 0)).getUTCDate();
    cells.replaceChildren(...Array.from({ length: Math.ceil((offset + len) / 7) * 7 }, (_, i) => {
      const d = addDays(first, i - offset), red = layers(d, taken, "--busy-day"), green = layers(d, zones, "--free-day");
      const el = h("button", { type: "button", "data-day": d, disabled: d < today || d > last, tabindex: -1,
        class: (d.slice(0, 7) !== month ? "other " : "") + (d === today ? "today" : ""),
        "aria-label": dayName(d, { weekday: "long", day: "numeric", month: "long" }) + (green.length ? ", " + t("legendFree") : "") + (red.length ? ", " + t("legendBusy") : "") }, String(+d.slice(8)));
      el.style.backgroundImage = [...red, ...green].join(",");
      return el;
    }));
  }
  let anchor = null, navTimer = 0;
  const stopNav = () => { clearInterval(navTimer); navTimer = 0; };
  grid.addEventListener("pointerdown", e => {
    const g = e.target.closest("[data-grip]"), c = e.target.closest("[data-day]");
    if (g) anchor = g.dataset.grip === "a" ? d2 : d1;
    else if (c && !c.disabled) { anchor = c.dataset.day; setDays(anchor, anchor); }
    else return;
    e.preventDefault();
    grid.setPointerCapture(e.pointerId);
    grid.classList.add("dragging");
  });
  grid.addEventListener("pointermove", e => {
    if (!anchor) return;
    const el = document.elementFromPoint(e.clientX, e.clientY);
    const n = el?.closest("[data-nav]"); // Finger auf dem Pfeil halten blättert weiter
    if (n && !navTimer) navTimer = setInterval(() => move(+n.dataset.nav), 600);
    if (!n) stopNav();
    const c = el?.closest("[data-day]");
    if (c && cells.contains(c)) { const [a, b] = [anchor, c.dataset.day].sort(); if (a !== d1 || b !== d2) setDays(a, b); }
  });
  const drop = () => { anchor = null; stopNav(); grid.classList.remove("dragging"); };
  grid.addEventListener("pointerup", drop);
  grid.addEventListener("pointercancel", drop);
  grid.addEventListener("keydown", e => {
    const step = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7 }[e.key];
    if (!step) return;
    e.preventDefault();
    const to = clampDay(addDays(e.shiftKey ? d2 : d1, step));
    if (e.shiftKey) setDays(d1, to < d1 ? d1 : to); else setDays(to, to);
    const f = e.shiftKey ? d2 : d1;
    if (f.slice(0, 7) !== month) { month = f.slice(0, 7); update(false); }
    cells.querySelector(`[data-day="${f}"]`)?.focus();
  });
  const clampDay = d => d < today ? today : d > last ? last : d;

  // Stundenleisten: eine für einen Tag, zwei bei mehreren Tagen (erster und letzter Tag)
  function hourBar() {
    const seg = Array.from({ length: 24 }, () => h("i"));
    const fill = h("b");
    const knob = w => h("span", { class: "knob", role: "slider", tabindex: 0, "aria-label": t(w === "a" ? "timeFrom" : "timeTo"), "aria-valuemin": 0, "aria-valuemax": 24, onkeydown: e => {
      const s = { ArrowLeft: -1, ArrowDown: -1, ArrowRight: 1, ArrowUp: 1 }[e.key];
      if (s) { e.preventDefault(); setHour(w, (w === "a" ? h1 : h2) + s); }
    } });
    const a = knob("a"), b = knob("b"), label = h("div", { class: "barday" });
    const track = h("div", { class: "track" }, h("div", { class: "segs" }, seg), fill, a, b);
    const el = h("div", { class: "hourbar" }, label, h("div", { class: "hit" }, track, h("div", { class: "ticks", "aria-hidden": "true" }, [0, 6, 12, 18, 24].map(x => h("span", {}, String(x))))));
    const hit = el.lastChild;
    let which = null;
    const hour = e => { const r = track.getBoundingClientRect(); return Math.round((e.clientX - r.left) / r.width * 24); };
    hit.addEventListener("pointerdown", e => {
      const x = hour(e);
      which = b.hidden ? "a" : a.hidden ? "b" : Math.abs(x - h1) < Math.abs(x - h2) || (x < h1) ? "a" : "b";
      hit.setPointerCapture(e.pointerId);
      e.preventDefault();
      setHour(which, x);
    });
    hit.addEventListener("pointermove", e => { if (which) { const x = hour(e); if (x !== (which === "a" ? h1 : h2)) setHour(which, x); } });
    const end = () => { which = null; };
    hit.addEventListener("pointerup", end);
    hit.addEventListener("pointercancel", end);
    function show(day, from, to) {
      label.textContent = dayName(day);
      const lo = from ?? 0, hi = to ?? 24;
      fill.style.left = lo / 24 * 100 + "%";
      fill.style.width = (hi - lo) / 24 * 100 + "%";
      for (const [k, v] of [[a, from], [b, to]]) {
        k.hidden = v === null;
        if (v === null) continue;
        const text = k === a && day === today && v === nowHour ? t("now") : p2(v) + ":00";
        k.style.left = v / 24 * 100 + "%";
        k.textContent = text;
        k.setAttribute("aria-valuenow", v);
        k.setAttribute("aria-valuetext", text);
      }
      // Beschriftungen auseinanderschieben, wenn die Griffe eng beieinander liegen
      el.classList.toggle("tight", from !== null && to !== null && to - from < 5);
      seg.forEach((s, x) => { s.className = (day === today && x < nowHour ? "past" : isBusy(day, x) ? "busy" : isFree(day, x) ? "free" : ""); });
    }
    return { el, show };
  }
  const bar1 = hourBar(), bar2 = hourBar();
  const summary = h("p", { class: "sum", "aria-live": "polite" });

  function update(changed = true) {
    if (d1 === today && h1 < nowHour) h1 = nowHour;
    if (d1 === d2 && h2 <= h1) h2 = h1 + 1;
    if (shown !== month) drawMonth();
    for (const c of cells.children) {
      const d = c.dataset.day, on = d >= d1 && d <= d2;
      c.classList.toggle("sel", on);
      c.setAttribute("aria-pressed", on);
      c.tabIndex = d === d1 ? 0 : -1;
    }
    requestAnimationFrame(() => {
      for (const [k, d] of [["a", d1], ["b", d2]]) {
        const c = cells.querySelector(`[data-day="${d}"]`);
        grips[k].hidden = !c;
        if (c) { grips[k].style.left = c.offsetLeft + (k === "b" ? c.offsetWidth : 0) + "px"; grips[k].style.top = c.offsetTop + (k === "b" ? c.offsetHeight : 0) + "px"; }
      }
    });
    const one = d1 === d2;
    bar1.show(d1, h1, one ? h2 : null);
    bar2.el.hidden = one;
    if (!one) bar2.show(d2, null, h2);
    const from = d1 === today && h1 === nowHour ? t("now") : dayName(d1) + ", " + p2(h1) + ":00";
    summary.textContent = t("range", { a: from, b: (one ? "" : dayName(d2) + ", ") + p2(h2) + ":00" });
    if (changed) onchange(value());
  }
  const value = () => ({ start: d1 === today && h1 === nowHour ? "now" : at(d1, h1), end: at(d2, h2) });
  const el = h("div", { class: "picker" },
    h("div", { class: "chips" }, quick.map(([label, n]) => h("button", { type: "button", class: "btn small", onclick: () => n === "day" ? (month = today.slice(0, 7), own = false, d1 = d2 = today, h1 = nowHour, h2 = 24, update()) : span(n) }, label))),
    h("div", { class: "calhead" }, nav(-1, "‹", t("prevMonth")), title, nav(1, "›", t("nextMonth"))),
    h("div", { class: "weekdays", "aria-hidden": "true" }, Array.from({ length: 7 }, (_, i) => h("span", {}, dayName(addDays("2024-01-01", i), { weekday: "short" })))),
    grid, summary, bar1.el, bar2.el,
    busy ? h("p", { class: "legend" }, h("i"), t("legendFree"), h("i", { class: "busy" }), t("legendBusy"), h("i", { class: "none" }), t("st_unknown")) : zones.length ? h("p", { class: "legend" }, h("i"), t("legendFree")) : null);
  return { el, value, start: n => n === "day" ? update() : span(n),
    days(a, b) { month = a.slice(0, 7); setDays(a, b); } };
}

/** Buchen oder anfragen; mit spot für einen bestimmten Platz. */
function bookDlg(spot = null, days = null) {
  let seq = 0, timer;
  const result = h("div", { class: "result", "aria-live": "polite" });
  const note = h("input", { maxlength: 120, placeholder: t("notePh") });
  const search = v => { clearTimeout(timer); const my = ++seq; timer = setTimeout(() => run(v, my), 250); };
  const p = rangePicker({
    free: spot ? spot.free : S.spots.filter(s => s.id !== S.me.spot).flatMap(s => s.free),
    busy: spot ? spot.busy : null,
    hours: [8, 20], quick: [[t("hrs", { n: 2 }), 2], [t("hrs", { n: 4 }), 4], [t("hrs", { n: 24 }), 24]], onchange: search
  });
  const ask = (v, to, label, cls) => btn(label, e => act(e.currentTarget, async () => {
    await api("request", { ...v, note: note.value, spot: to ? to.id : null });
    closeDlg(); toast(to ? t("askedOne", { s: to.label }) : t("asked")); await refresh();
  }), cls);
  const book = (v, s, label, cls) => btn(label, e => act(e.currentTarget, async () => {
    await api("book", { ...v, spot: s.id });
    closeDlg(); toast(t("booked", { s: s.label })); await refresh();
  }).then(ok => { if (!ok && dlg.open) search(p.value()); }), cls);
  async function run(v, my) {
    let r;
    try { r = await api("find", v); }
    catch (e) { if (my === seq) result.replaceChildren(h("p", { class: "notice bad" }, errText(e))); return; }
    if (my !== seq) return;
    if (spot && r.spots.some(s => s.id === spot.id)) {
      result.replaceChildren(h("p", { class: "st free" }, "✓ " + t("spotFree", { s: spot.label })), book(v, spot, t("bookX", { s: spot.label }), "primary wide"));
      return;
    }
    const others = r.spots.length ? h("ul", { class: "list" }, r.spots.map(s => h("li", {}, h("span", { class: "sign free", "aria-hidden": "true" }, "✓"), h("span", { class: "grow" }, s.label), book(v, s, t("bookShort"), "primary small")))) : null;
    const body = [];
    if (spot) body.push(h("p", {}, t("spotNotFree", { s: spot.label })));
    if (!spot && !others) body.push(h("p", {}, t("noneFree")));
    if (!spot && others) { result.replaceChildren(others); return; }
    body.push(field(t("note"), note), h("div", { class: "actions" },
      spot?.askable ? ask(v, spot, t("askX", { s: spot.label }), "primary") : null, ask(v, null, t("ask"), spot?.askable ? "" : "primary")));
    if (others) body.push(h("p", { class: "gap" }, t("othersFree")), others);
    result.replaceChildren(...body);
  }
  openDlg(spot ? spot.label : t("book"), p.el, result, h("div", { class: "foot" }, btn(t("cancel"), closeDlg)));
  days ? p.days(...days) : p.start(2);
}

function releaseDlg(days = null) {
  const mine = S.spots.find(s => s.id === S.me.spot);
  const p = rangePicker({ free: mine ? mine.free : [], busy: mine ? mine.busy : [], hours: [0, 24], quick: [[t("untilNight"), "day"], [t("hrs", { n: 4 }), 4], [t("hrs", { n: 24 }), 24]], onchange: () => {} });
  openDlg(t("release"), p.el, h("div", { class: "foot" }, btn(t("cancel"), closeDlg),
    btn(t("releaseShort"), e => act(e.currentTarget, async () => {
      await api("release", p.value());
      closeDlg(); toast(t("released")); await refresh();
    }), "primary")));
  days ? p.days(...days) : p.start("day");
}

function codeDlg(name, code, community) {
  const url = location.href.split("#")[0] + "#code=" + code;
  const text = t("invite", { n: name, c: community, u: url, k: code });
  openDlg(t("codeFor", { n: name }), h("p", { class: "code" }, code), h("p", {}, t("codeP")), h("div", { class: "foot" }, btn(t("close"), closeDlg),
    btn(t("share"), async () => {
      if (navigator.share) { try { await navigator.share({ text }); } catch { /* abgebrochen */ } return; }
      try { await navigator.clipboard.writeText(text); toast(t("copied")); } catch { toast(t("e_other")); }
    }, "primary")));
}

// --- Ansichten ---
const signs = { free: "✓", busy: "✕", unknown: "?" };
function spotRow(s) {
  const own = s.id === S.me.spot;
  return h("li", {}, h("button", { type: "button", class: "spot", onclick: () => spotOpen(s) },
    h("span", { class: "sign " + s.status, "aria-hidden": "true" }, signs[s.status]),
    h("span", { class: "grow" }, h("strong", {}, s.label), own ? h("span", { class: "soft" }, " · " + t("you")) : null,
      h("span", { class: "line st " + s.status }, spotText(s)), s.by ? h("small", {}, t("by", { n: s.by })) : null),
    h("span", { class: "chev", "aria-hidden": "true" }, "›")));
}
const withdrawBtn = r => btn(t("withdraw"), e => act(e.currentTarget, async () => { await api("unrequest", { id: r.id }); await refresh(); }), "small");
function giveDlg(r) {
  const note = h("input", { maxlength: 120, placeholder: t("giveNotePh") });
  openDlg(t("giveQ", { n: r.name }), r.note ? h("p", { class: "notice" }, "„" + r.note + "“") : null, h("p", {}, t("giveT", { r: range(r) })),
    field(t("giveNote", { n: r.name }), note), h("div", { class: "foot" }, btn(t("cancel"), closeDlg),
      btn(t("give"), e => act(e.currentTarget, async () => {
        await api("accept", { id: r.id, note: note.value });
        closeDlg(); toast(t("gave", { n: r.name })); await refresh();
      }), "primary")));
}
function requestRow(r) {
  return h("li", {}, h("div", { class: "grow" }, h("strong", {}, r.mine ? (r.spot ? t("myRequestTo", { s: r.spot }) : t("myRequest")) : t(r.spot ? "needsYours" : "needs", { n: r.name })), h("div", {}, range(r)), r.note ? h("small", {}, r.note) : null),
    r.mine ? withdrawBtn(r) : S.me.spot ? btn(t("give"), () => giveDlg(r), "small") : null);
}
const list = (items, empty, cls = "") => items.length ? h("ul", { class: "list " + cls }, items) : h("p", { class: "empty" }, empty);

// --- Kalender: eine Woche, je Stellplatz eine Zeile; ziehen wählt Tage ---
let week = 0, weekDrag = false;
const tabs = cur => h("nav", { class: "tabs", "aria-label": t("spots") }, [["home", "now"], S.plan && ["plan", "plan"], ["calendar", "calendar"]].filter(Boolean).map(([k, l]) => h("a", { href: "#" + k, "aria-current": cur === k ? "page" : null }, t(l))));
function weekRow(s, days, today) {
  const own = s.id === S.me.spot;
  const pos = ts => { const l = toLocal(ts); return clamp((Date.parse(l.slice(0, 10)) - Date.parse(days[0])) / 864e5 + (+l.slice(11, 13) + l.slice(14, 16) / 60) / 24, 0, 7); };
  const bars = (list, cls) => list.map(([a, b]) => [pos(a), pos(b)]).filter(([a, b]) => b > a).map(([a, b]) => h("i", { class: cls, "data-l": a, "data-r": b }));
  const hits = (list, d) => list.some(([a, b]) => toLocal(a) < addDays(d, 1) + "T00:00" && toLocal(b) > d + "T00:00");
  const open = (a, b) => own ? releaseDlg([a, b]) : bookDlg(s, [a, b]);
  const cells = days.map(d => h("button", { type: "button", "data-day": d, disabled: d < today,
    "aria-label": [s.label, dayName(d, { weekday: "long", day: "numeric", month: "long" }), hits(s.free, d) ? t("legendFree") : "", hits(s.busy, d) ? t("legendBusy") : ""].filter(Boolean).join(", "),
    onclick: e => { if (e.detail === 0) open(d, d); } }));
  const marks = [...bars(s.free, "free"), ...bars(s.busy, "busy")];
  for (const m of marks) { m.style.left = m.dataset.l / 7 * 100 + "%"; m.style.width = (m.dataset.r - m.dataset.l) / 7 * 100 + "%"; }
  const row = h("div", { class: "wrow" }, cells, marks);
  let from = null, to = null;
  const paint = () => { const [a, b] = [from, to].sort(); cells.forEach(c => c.classList.toggle("sel", from !== null && c.dataset.day >= a && c.dataset.day <= b)); };
  const dayAt = e => { const r = row.getBoundingClientRect(); const d = days[clamp(Math.floor((e.clientX - r.left) / r.width * 7), 0, 6)]; return d < today ? today : d; };
  row.addEventListener("pointerdown", e => {
    if (e.button || !e.target.closest("button:not(:disabled)")) return;
    from = to = dayAt(e); weekDrag = true; row.setPointerCapture(e.pointerId); paint();
  });
  row.addEventListener("pointermove", e => { if (from) { to = dayAt(e); paint(); } });
  row.addEventListener("pointerup", () => { if (!from) return; const r = [from, to].sort(); from = to = null; weekDrag = false; paint(); open(...r); });
  row.addEventListener("pointercancel", () => { from = to = null; weekDrag = false; paint(); }); // Seite wird gescrollt
  return h("div", { class: "wspot" }, h("div", {}, h("strong", {}, s.label), own ? h("span", { class: "soft" }, " · " + t("you")) : null), row);
}
function calendarView() {
  const today = isoDay(Date.now() / 1000);
  const monday = addDays(today, -((new Date(today + "T00:00Z").getUTCDay() + 6) % 7) + week * 7);
  const days = Array.from({ length: 7 }, (_, i) => addDays(monday, i));
  const go = n => { week = clamp(n, 0, 52); render(); };
  const nav = (n, sign, label) => h("button", { type: "button", class: "iconbtn", "aria-label": label, disabled: n < 0 || n > 52, onclick: () => go(n) }, sign);
  return [
    tabs("calendar"),
    h("div", { class: "calhead" }, nav(week - 1, "‹", t("prevWeek")), h("strong", { "aria-live": "polite" }, dayName(days[0], { day: "numeric", month: "short" }) + " – " + dayName(days[6], { day: "numeric", month: "short", year: "numeric" })), nav(week + 1, "›", t("nextWeek"))),
    h("div", { class: "week" },
      h("div", { class: "wdays", "aria-hidden": "true" }, days.map(d => h("span", { class: d === today ? "today" : d < today ? "past" : null }, dayName(d, { weekday: "short" }), h("b", {}, String(+d.slice(8)))))),
      S.spots.map(s => weekRow(s, days, today))),
    h("p", { class: "legend" }, h("i"), t("legendFree"), h("i", { class: "busy" }), t("legendBusy"), h("i", { class: "unknown" }), t("st_unknown")),
    h("p", { class: "soft" }, t(S.me.spot ? "calHintOwn" : "calHint")),
    week ? h("p", {}, btn(t("toToday"), () => go(0), "small")) : null
  ];
}

// --- Grafischer Plan: Bild mit eingefärbten Stellplätzen ---
const spotOpen = s => s.id === S.me.spot ? releaseDlg() : bookDlg(s);
const spotNo = (s, i) => s.label.match(/\d+/)?.[0] ?? String(i + 1);
const spotText = s => s.status === "unknown" ? (s.from ? t("st_unknown_from", { t: when(s.from) }) : t("st_unknown")) : t("st_" + s.status, { t: when(s.until) });
const setPos = (el, p) => ["left", "top", "width", "height"].forEach((k, i) => { el.style[k] = p[i] * 100 + "%"; });
let planImg = null;
function planView() {
  const { v, w, h: ht } = S.plan;
  if (planImg?.dataset.v !== String(v)) planImg = h("img", { src: "api.php?a=plan&v=" + v, alt: t("plan"), "data-v": v, draggable: "false" });
  const stage = h("div", { class: "stage" }, planImg, S.spots.map((s, i) => {
    if (!s.pos) return null;
    const own = s.id === S.me.spot;
    const m = h("button", { type: "button", class: "mark " + s.status + (own ? " own" : ""), "aria-label": [s.label, own ? t("you") : "", spotText(s)].filter(Boolean).join(", "), onclick: () => spotOpen(s) }, spotNo(s, i));
    setPos(m, s.pos);
    return m;
  }));
  stage.style.aspectRatio = w + "/" + ht;
  const missing = S.spots.filter(s => !s.pos), key = (cls, k) => [h("i", { class: cls }), t(k)];
  return [tabs("plan"),
    h("p", { class: "legend plankey" }, key("", "freeNow"), key("busy", "legendBusy"), key("solid", "st_unknown"), S.spots.some(s => s.pos && s.id === S.me.spot) ? key("own", "you") : null),
    stage,
    missing.length ? h("p", { class: "soft" }, t("planMissing", { s: missing.map(s => s.label).join(", ") })) : null];
}
/** Verwaltung: Bild wählen, Stellplätze mit dem Finger an ihre Stelle ziehen. */
function planDlg() {
  let canvas = null, size = S.plan ? [S.plan.w, S.plan.h] : null;
  let pos = S.spots.map(s => s.pos);
  const stage = h("div", { class: "stage edit" }), save = h("button", { type: "button", class: "btn primary", onclick: e => act(e.currentTarget, async () => {
    const data = { pos: S.spots.map((s, i) => ({ id: s.id, p: pos[i] })) };
    if (canvas) data.image = canvas.toDataURL("image/jpeg", 0.85).split(",")[1];
    await adminDone(await api("adm_plan", data)); closeDlg(); toast(t("saved"));
  }) }, t("save"));
  function draw() {
    save.disabled = !size;
    stage.hidden = !size;
    if (!size) return;
    const [w, ht] = size, unit = Math.min(w, ht) * 0.16;
    pos = pos.map((p, i) => p || [0.05 + (i % 4) * unit * 1.3 / w, 0.05 + Math.floor(i / 4) % 5 * unit * 1.3 / ht, unit / w, unit / ht].map(x => clamp(x, 0, 1)));
    stage.style.aspectRatio = w + "/" + ht;
    stage.replaceChildren(canvas || h("img", { src: "api.php?a=plan&v=" + S.plan.v, alt: t("plan"), draggable: "false" }), ...S.spots.map((s, i) => {
      const el = h("div", { class: "mark unknown", tabindex: 0, role: "group", "aria-label": s.label }, spotNo(s, i), h("i", {}));
      const move = (p, dx, dy, resize) => {
        const [x, y, a, b] = p;
        pos[i] = resize ? [x, y, clamp(a + dx, 0.02, 1 - x), clamp(b + dy, 0.01, 1 - y)] : [clamp(x + dx, 0, 1 - a), clamp(y + dy, 0, 1 - b), a, b];
        setPos(el, pos[i]);
      };
      let from = null;
      el.addEventListener("pointerdown", e => { from = { x: e.clientX, y: e.clientY, p: pos[i], r: e.target !== el }; el.setPointerCapture(e.pointerId); e.preventDefault(); el.focus({ preventScroll: true }); });
      el.addEventListener("pointermove", e => { if (from) move(from.p, (e.clientX - from.x) / stage.offsetWidth, (e.clientY - from.y) / stage.offsetHeight, from.r); });
      el.addEventListener("pointerup", () => { from = null; });
      el.addEventListener("pointercancel", () => { from = null; });
      el.addEventListener("keydown", e => {
        const d = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] }[e.key];
        if (d) { e.preventDefault(); move(pos[i], d[0] * 0.005, d[1] * 0.005, e.shiftKey); }
      });
      setPos(el, pos[i]);
      return el;
    }));
  }
  const file = h("input", { type: "file", accept: "image/*", onchange: () => act(null, async () => {
    const f = file.files[0];
    if (!f) return;
    let bmp;
    try { bmp = await createImageBitmap(f); } catch { throw new Error("bad_image"); }
    const k = Math.min(1, 2200 / Math.max(bmp.width, bmp.height));
    canvas = h("canvas", { width: Math.round(bmp.width * k), height: Math.round(bmp.height * k) });
    const c = canvas.getContext("2d");
    c.fillStyle = "#fff";
    c.fillRect(0, 0, canvas.width, canvas.height);
    c.drawImage(bmp, 0, 0, canvas.width, canvas.height);
    const same = size && Math.abs(size[0] / size[1] / (canvas.width / canvas.height) - 1) < 0.02;
    if (!same) pos = pos.map(() => null); // anderes Format: alte Lage passt nicht mehr
    size = [canvas.width, canvas.height];
    // Vorbereitete Pläne bringen die Lage der Stellplätze als Bildkommentar mit: parkplan:[[x,y,breite,höhe],...]
    const m = new TextDecoder("latin1").decode(await f.slice(0, 20000).arrayBuffer()).match(/parkplan:(\[[\d.,[\]]+\])/);
    try {
      const ps = JSON.parse(m[1]);
      pos = pos.map((p, i) => ps[i]?.length === 4 ? ps[i] : p);
    } catch { /* gewöhnliches Bild */ }
    draw();
  }) });
  openDlg(t("planTitle"), field(t(S.plan ? "planReplace" : "planFile"), file), h("p", { class: "soft" }, t("planHint")), stage, h("div", { class: "foot" }, btn(t("cancel"), closeDlg), save));
  draw();
}

const views = {
  plan: planView,
  calendar: calendarView,
  home: () => [
    S.notices.map(n => h("div", { class: "notice bad", role: "alert" }, h("strong", {}, t("cancelledT", { s: n.label })), h("p", {}, t("cancelledP", { r: range(n) })),
      h("div", { class: "row" }, btn(t("ok"), e => act(e.currentTarget, async () => { await api("noticeok", { id: n.id }); await refresh(); }), "small"), btn(t("book"), () => bookDlg(), "small")))),
    pushCard(),
    tabs("home"),
    h("ul", { class: "list spots" }, S.spots.map(spotRow)),
    h("p", {}),
    h("div", { class: "actions" }, btn(t("book"), () => bookDlg(), "primary"), S.me.spot ? btn(t("release"), () => releaseDlg()) : null),
    S.requests.length ? [h("h2", {}, t("requests")), h("ul", { class: "list stack" }, S.requests.map(requestRow))] : null
  ],
  mine: () => [
    h("h1", { class: "withsub" }, t("mine")),
    h("p", { class: "soft sub" }, (S.me.spotLabel || t("noSpot")) + " · " + S.me.name),
    h("h2", {}, t("myBookings")),
    list(S.bookings.map(b => h("li", {}, h("div", { class: "grow" }, h("strong", {}, b.label), h("div", {}, range(b)), b.note ? h("small", {}, "„" + b.note + "“") : null),
      btn(t("unbook"), () => confirmDlg(t("unbookQ"), b.label + ": " + range(b), t("unbook"), async () => { await api("unbook", { id: b.id }); toast(t("unbooked")); await refresh(); }), "small"))), t("noBookings")),
    S.me.spot ? [h("h2", {}, t("myReleases", { s: S.me.spotLabel })),
      list(S.releases.map(r => h("li", {}, h("div", { class: "grow" }, h("strong", {}, range(r)), r.bookings.map(b => h("small", {}, t("by", { n: b.name }) + ": " + range(b)))),
        btn(t("withdraw"), () => confirmDlg(t("unrelQ"), range(r) + ". " + (r.bookings.length ? t("unrelT", { n: r.bookings.map(b => `${b.name} (${range(b)})`).join(", ") }) : ""), t("withdraw"), async () => { const x = await api("unrelease", { id: r.id }); toast(t(x.cancelled ? "unrelCancelled" : "unrel")); await refresh(); }), "small"))), t("noReleases")),
      h("p", {}, btn(t("release"), () => releaseDlg()))] : null,
    h("h2", {}, t("myRequests")),
    list(S.requests.filter(r => r.mine).map(requestRow), t("noRequests"))
  ],
  admin: () => {
    if (!A) { loadAdmin(); return [h("h1", {}, t("admin"))]; }
    const name = h("input", { value: A.community, maxlength: 60, required: true });
    const count = h("input", { type: "number", min: 1, max: 200, value: A.spots.length, required: true });
    const contact = h("input", { value: A.contact, maxlength: 200 });
    const group = (s, users) => h("li", {}, h("div", { class: "grow" }, h("strong", {}, s ? s.label : t("noSpot")),
      users.length ? null : h("small", {}, t("noUsers")),
      users.map(u => h("div", { class: "row" }, h("button", { type: "button", class: "btn small", onclick: () => userDlg(u) }, u.name),
        h("span", { class: "soft" }, [u.is_admin ? t("adminTag") : "", u.active ? "" : t("notYet")].filter(Boolean).join(", "))))),
      s ? h("div", { class: "row" }, btn(t("rename"), () => labelDlg(s), "small"), users.length ? btn(t("sold"), () => soldDlg(s, users), "small danger") : null) : null);
    const free = A.users.filter(u => !u.spot_id);
    return [
      h("h1", {}, t("admin")),
      h("h2", {}, t("users")),
      h("p", {}, btn(t("addUser"), addUserDlg, "primary")),
      h("ul", { class: "list stack admin" }, A.spots.map(s => group(s, A.users.filter(u => u.spot_id === s.id))), free.length ? group(null, free) : null),
      h("h2", {}, t("planTitle")),
      h("p", {}, t(S.plan ? "planHas" : "planNone")),
      h("div", { class: "row" }, btn(t(S.plan ? "planEdit" : "planAdd"), planDlg),
        S.plan ? btn(t("planDel"), () => confirmDlg(t("planDelQ"), t("planDelT"), t("del"), async () => { await adminDone(await api("adm_plandel")); toast(t("deleted")); }), "danger") : null),
      h("h2", {}, t("settings")),
      h("form", { onsubmit: e => { 
        e.preventDefault();
        const n = count.valueAsNumber || 0, gone = n > 0 ? A.spots.slice(n) : [];
        const save = async () => { A = await api("adm_settings", { community: name.value, count: n, contact: contact.value }); toast(t("saved")); await refresh(); };
        if (!gone.length) { act(e.submitter, save); return; }
        const used = gone.filter(s => A.users.some(u => u.spot_id === s.id)).map(s => s.label).join(", ");
        if (used) { openDlg(t("fewerNo"), h("p", {}, t("fewerNoT", { s: used })), h("div", { class: "foot" }, btn(t("ok"), closeDlg, "primary"))); return; }
        confirmDlg(t(gone.length === 1 ? "fewerQ1" : "fewerQ", { n: gone.length }), t("fewerT", { s: gone.map(s => s.label).join(", ") }), t("fewerB"), save);
      } },
        field(t("community"), name), field(t("count"), count, A.hidden.length ? t("hiddenH", { s: A.hidden.join(", ") }) : null), field(t("contact"), contact, t("contactH")), h("button", { class: "btn primary" }, t("save")))
    ];
  },
  settings: () => [
    h("h1", {}, t("settings")),
    h("fieldset", {}, h("legend", {}, t("lang")), h("div", { class: "seg" }, [["de", "Deutsch"], ["en", "English"]].map(([v, l]) =>
      h("label", {}, h("input", { type: "radio", name: "lang", value: v, checked: lang === v, onchange: () => { lang = v; store.set("lang", v); render(); syncPush(); document.querySelector(`input[value=${v}]`).focus(); } }), l)))),
    S.me ? pushSettings() : null,
    S.me ? [h("h2", {}, t("device")), h("p", {}, t("deviceP")), btn(t("deviceB"), e => act(e.currentTarget, async () => {
      const r = await api("devicecode");
      openDlg(t("device"), h("p", { class: "code" }, r.code), h("p", {}, t("deviceP")), h("div", { class: "foot" }, btn(t("close"), closeDlg)));
    }))] : null
  ],
  about: () => {
    const v = h("p", { class: "soft" }), hist = h("div", {});
    fetch("version.json").then(r => r.json()).then(j => {
      v.textContent = t("version", { v: j.version });
      hist.replaceChildren(...j.verlauf.map(x => h("div", {}, h("p", {}, h("strong", {}, x.version), " · " + x.datum), h("ul", {}, (lang === "en" && x.changes || x.aenderungen).map(c => h("li", {}, c))))));
    }).catch(() => {});
    return [h("h1", {}, "Parkplatzmanager"), v,
      h("p", {}, t("aboutP").map(x => typeof x === "string" ? x : h("a", { href: x[1], target: "_blank", rel: "noopener" }, x[0]))),
      h("p", {}, t("selfhost")),
      h("details", {}, h("summary", {}, t("history")), hist),
      h("details", {}, h("summary", {}, t("licenses")), h("p", {}, t("licensesP"))),
      h("p", {}, h("a", { href: "#privacy" }, t("privacy")))];
  },
  privacy: () => [h("h1", {}, t("privacy")), h("p", { class: "soft" }, t("privacyD")),
    t("privacyL").map(([a, b]) => [h("h2", {}, a), h("p", {}, b.replace("{contact}", () => S.contact || t("noContact")))]).flat()],
  login: () => {
    const code = h("input", { value: pendingCode, autocomplete: "one-time-code", autocapitalize: "characters", spellcheck: "false", maxlength: 12, required: true, placeholder: "ABCD-2345" });
    return [h("h1", {}, S.community || t("loginT")), h("p", {}, t("loginP")),
      h("form", { onsubmit: e => { e.preventDefault(); act(e.submitter, async () => { await api("login", { code: code.value }); pendingCode = ""; await refresh(); }); } },
        field(t("code"), code), h("button", { class: "btn primary" }, t("login"))),
      /iPhone|iPad/.test(navigator.userAgent) && !navigator.standalone ? h("p", { class: "notice" }, t("loginIos")) : null,
      h("details", { class: "lost" }, h("summary", {}, t("lostT")), h("p", {}, t("lostUser")), h("p", {}, t("lostAdmin") + " ", h("a", { href: "install.php" + (lang === "en" ? "?lang=en" : "") }, t("lostLink"))))];
  }
};

/** Vor dem Abmelden einen Code zum Wiederanmelden zeigen, damit sich niemand aussperrt. */
async function logoutDlg() {
  const { code } = await api("devicecode", { relogin: true });
  openDlg(t("logoutQ"), h("p", {}, t("logoutT")), h("p", { class: "code" }, code),
    S.me.admin ? h("p", { class: "soft" }, t("logoutAdmin")) : null,
    h("div", { class: "foot" }, btn(t("cancel"), closeDlg),
      btn(t("copy"), async () => { try { await navigator.clipboard.writeText(code); toast(t("codeCopied")); } catch { toast(t("e_other")); } }),
      btn(t("logout"), e => act(e.currentTarget, async () => { await api("logout"); A = null; closeDlg(); location.hash = ""; await refresh(); }), "danger")));
}

// --- Verwaltung ---
async function loadAdmin() { await act(null, async () => { A = await api("adm_state"); render(); }); }
async function adminDone(r) {
  if (r.gone) { A = null; location.hash = "#home"; } else A = r;
  await refresh();
}
function addUserDlg() {
  const name = h("input", { maxlength: 60, required: true });
  const spot = spotSelect(A.spots.find(s => !A.users.some(u => u.spot_id === s.id))?.id ?? A.spots[0].id);
  const admin = h("input", { type: "checkbox" });
  openDlg(t("addUser"), h("form", { onsubmit: e => { e.preventDefault(); act(e.submitter, async () => {
    const r = await api("adm_useradd", { name: name.value, spot: spot.value ? +spot.value : null, admin: admin.checked });
    await adminDone(r); codeDlg(r.name, r.code, r.community);
  }); } }, field(t("name"), name), field(t("spot"), spot), h("label", { class: "check" }, admin, t("isAdmin")),
    h("div", { class: "foot" }, btn(t("cancel"), closeDlg), h("button", { class: "btn primary" }, t("addUser")))));
}
function spotSelect(value) {
  return h("select", {}, A.spots.map(s => h("option", { value: s.id, selected: s.id === value }, s.label)), h("option", { value: "", selected: !value }, t("noSpot")));
}
function userDlg(u) {
  const admin = h("input", { type: "checkbox", checked: !!u.is_admin });
  const spot = spotSelect(u.spot_id);
  openDlg(t("editUser", { n: u.name }), h("form", { onsubmit: e => { e.preventDefault(); act(e.submitter, async () => {
    await adminDone(await api("adm_useredit", { id: u.id, admin: admin.checked, spot: spot.value ? +spot.value : null }));
    closeDlg(); toast(t("saved"));
  }); } }, field(t("spot"), spot, t("moveH")), h("label", { class: "check" }, admin, t("isAdmin")), h("div", { class: "foot" },
    btn(t("del"), () => confirmDlg(t("delUserQ", { n: u.name }), t("delUserT"), t("del"), async () => { await adminDone(await api("adm_userdel", { id: u.id })); toast(t("deleted")); }), "danger"),
    btn(t("newCode"), e => act(e.currentTarget, async () => { const r = await api("adm_code", { id: u.id }); A = r; codeDlg(r.name, r.code, r.community); })),
    btn(t("cancel"), closeDlg), h("button", { class: "btn primary" }, t("save")))));
}
function labelDlg(s) {
  const label = h("input", { value: s.label, maxlength: 40, required: true });
  openDlg(t("rename"), h("form", { onsubmit: e => { e.preventDefault(); act(e.submitter, async () => { await adminDone(await api("adm_label", { id: s.id, label: label.value })); closeDlg(); }); } },
    field(t("label"), label), h("div", { class: "foot" }, btn(t("cancel"), closeDlg), h("button", { class: "btn primary" }, t("save")))));
}
function soldDlg(s, users) {
  confirmDlg(t("soldQ", { s: s.label }), t("soldT", { n: users.map(u => u.name).join(", ") }), t("del"), async () => { await adminDone(await api("adm_sold", { id: s.id })); toast(t("soldOk")); });
}

// --- Rahmen ---
function route() {
  const k = location.hash.slice(1), open = ["about", "privacy", "settings"];
  if (open.includes(k)) return k;
  if (!S.me) return "login";
  if (k === "admin" && S.me.admin) return "admin";
  if (k === "plan" && S.plan) return k;
  return ["mine", "calendar"].includes(k) ? k : "home";
}
function render() {
  document.documentElement.lang = lang;
  $("menuBtn").setAttribute("aria-label", t("menu"));
  if (!S) {
    $("view").replaceChildren(h("p", { class: "notice bad" }, t(offline)), btn(t("retry"), refresh));
    return;
  }
  document.title = "Parkplatzmanager" + (S.beta ? " Beta" : "");
  $("title").textContent = S.me ? S.community : "Parkplatzmanager";
  $("beta").hidden = !S.beta;
  const view = $("view"), r = route();
  view.dataset.route = r;
  view.replaceChildren(...(offline ? [h("p", { class: "notice bad" }, t(offline))] : []), ...views[r]().flat().filter(Boolean));
  buildMenu(r);
}
function buildMenu(cur) {
  const link = k => h("a", { href: "#" + k, "aria-current": cur === k ? "page" : null, onclick: () => menu(false) }, t(k));
  $("menu").setAttribute("aria-label", t("menu"));
  $("menu").replaceChildren(
    h("button", { type: "button", class: "close", "aria-label": t("close"), onclick: () => menu(false) }, "✕"),
    ...[S.me && link("home"), S.me && S.plan && link("plan"), S.me && link("calendar"), S.me && link("mine"), S.me?.admin && link("admin"), !S.me && h("a", { href: "#login", onclick: () => menu(false) }, t("login")), h("hr"),
      link("settings"), h("button", { type: "button", onclick: () => { menu(false); install(); } }, t("install")), link("about"), link("privacy"),
      S.me && h("hr"), S.me && h("button", { type: "button", onclick: () => { menu(false); act(null, logoutDlg); } }, t("logout"))].filter(Boolean));
}
function menu(open) {
  if (open && !S) return;
  $("menu").hidden = $("shade").hidden = !open;
  $("menuBtn").setAttribute("aria-expanded", open);
  (open ? $("menu").querySelector("button") : $("menuBtn")).focus();
}
const menuClose = () => { if (!$("menu").hidden) menu(false); };
$("menuBtn").addEventListener("click", () => menu($("menu").hidden));
$("shade").addEventListener("click", () => menu(false));
document.addEventListener("keydown", e => { if (e.key === "Escape" && !$("menu").hidden) menu(false); });
$("menu").addEventListener("keydown", e => {
  if (e.key !== "Tab") return;
  const f = [...$("menu").querySelectorAll("a,button")], edge = e.shiftKey ? f[0] : f.at(-1);
  if (document.activeElement === edge) { e.preventDefault(); (e.shiftKey ? f.at(-1) : f[0]).focus(); }
});
async function install() {
  if (isApp()) return toast(t("installed"));
  if (installEvent) { const ev = installEvent; installEvent = null; ev.prompt(); return; }
  openDlg(t("install"), ...t("installP").split("\n").map(x => h("p", {}, x)), h("div", { class: "foot" }, btn(t("ok"), closeDlg, "primary")));
}
addEventListener("beforeinstallprompt", e => { e.preventDefault(); installEvent = e; });

/** Code aus dem Einladungslink übernehmen und aus der Adresszeile entfernen. */
function takeCode() {
  const m = location.hash.match(/^#code=([\w-]{8,12})$/);
  if (!m) return;
  pendingCode = m[1];
  history.replaceState(null, "", location.pathname);
}
/** Angetippte Nachricht zu einer Anfrage: Rückfrage öffnen, sobald der Stand geladen ist. */
function takeGive() {
  const m = location.hash.match(/^#give=(\d+)$/);
  if (!m) return false;
  pendingGive = +m[1];
  history.replaceState(null, "", location.pathname);
  return true;
}
navigator.serviceWorker?.addEventListener("message", e => {
  if (e.data?.refresh) poll();
  if (e.data?.go) { closeDlg(); menuClose(); if (location.hash === e.data.go) refresh(); else location.hash = e.data.go; }
});
addEventListener("hashchange", () => { if (takeGive()) { closeDlg(); refresh(); return; } takeCode(); A = null; if (S) { render(); scrollTo(0, 0); $("view").focus({ preventScroll: true }); poll(); } });

// Status aktuell halten, aber keine Eingaben überschreiben.
function poll() {
  if (document.hidden || dlg.open || weekDrag || !$("menu").hidden) return;
  if (S && !offline && !["home", "plan", "mine", "calendar"].includes($("view").dataset.route)) return;
  refresh();
}
setInterval(poll, 60000);
document.addEventListener("visibilitychange", poll);
addEventListener("online", poll);

takeCode();
takeGive();
refresh();
if ("serviceWorker" in navigator) navigator.serviceWorker.register("sw.js").catch(() => {});
