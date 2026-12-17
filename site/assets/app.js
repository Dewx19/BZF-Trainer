'use strict';
{
const $ = id => document.getElementById(id);
const esc = s => String(s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const shuffle = a => { a = a.slice(); for (let i = a.length - 1; i > 0; i--) { const j = Math.random() * (i + 1) | 0; [a[i], a[j]] = [a[j], a[i]]; } return a; };
const L = 'ABCD';
const uuid = () => crypto.randomUUID ? crypto.randomUUID()
  : ([1e7]+-1e3+-4e3+-8e3+-1e11).replace(/[018]/g, c => (c ^ crypto.getRandomValues(new Uint8Array(1))[0] & 15 >> c / 4).toString(16));
// localStorage für kleine Zustände (laufende Prüfung). set() meldet, ob das Speichern geklappt hat.
const store = {
  get(k) { try { return JSON.parse(localStorage.getItem(k) || 'null'); } catch (e) { return null; } },
  set(k, v) { try { v == null ? localStorage.removeItem(k) : localStorage.setItem(k, JSON.stringify(v)); return true; } catch (e) { return false; } }
};

// Kartensymbole zu Frage 117 und 118
const SYM = {
  117: '<svg class="sym" viewBox="0 0 60 60" role="img" aria-label="Symbol: gestrichelter Kreis mit ausgefülltem Dreieck"><circle cx="30" cy="30" r="24" fill="none" stroke="currentColor" stroke-width="5" stroke-dasharray="11 7"/><path d="M30 17l12 22H18z" fill="currentColor"/></svg>',
  118: '<svg class="sym" viewBox="0 0 60 60" role="img" aria-label="Symbol: gestrichelter Kreis mit leerem Dreieck"><circle cx="30" cy="30" r="24" fill="none" stroke="currentColor" stroke-width="5" stroke-dasharray="11 7"/><path d="M30 18l11 20H19z" fill="none" stroke="currentColor" stroke-width="2"/></svg>'
};

let Q = [], T = [], P = {}, CSRF = '', UID = 0, OFF = { count: 100, pass: 75, seconds: 3600 };
const byN = {};
const topicName = q => (T.find(t => t.id === q.t) || {}).name || '';
const box = n => P[n]?.b || 0;

// ---------- Server ----------
const status = (txt, bad) => { const s = $('sync'); s.textContent = txt; s.classList.toggle('bad', !!bad); };
let PV = 1;              // Lernstand-Version (steigt beim Zurücksetzen)
let storageWarn = '';    // Hinweis, wenn der Browser nichts dauerhaft speichern kann

class ApiError extends Error { constructor(status, code) { super('HTTP ' + status); this.status = status; this.code = code; } }

async function api(a, body, retried) {
  let r;
  try {
    r = await fetch('api.php?a=' + a, body === undefined
      ? { credentials: 'same-origin' }
      : { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF': CSRF }, body: JSON.stringify(body) });
  } catch (e) { throw new ApiError(0, 'network'); }
  let data = null; try { data = await r.json(); } catch (e) {}
  if (r.status === 401) { location.href = 'login.php'; throw new ApiError(401, 'login'); }
  if (r.status === 403 && data?.error === 'password') { location.href = 'account.php'; throw new ApiError(403, 'password'); }
  if (r.status === 403 && data?.error === 'csrf' && !retried) {
    // Token veraltet (z. B. nach Passwortwechsel in einem anderen Tab): frischen holen und einmal wiederholen
    const fresh = await api('progress');
    CSRF = fresh.csrf;
    return api(a, body, true);
  }
  if (!r.ok) throw new ApiError(r.status, data?.error || '');
  return data;
}

// ---------- Warteschlange (IndexedDB, siehe queue.js) ----------
// Jede Antwort hat eine eindeutige ID; der Server zählt jede ID nur einmal.
let pending = [];        // Kopie der Warteschlange dieses Benutzers (für Anzeige und pendingFor)
let flushing = false, backoff = 15000, nextTry = 0;
const pendingFor = n => pending.some(e => e.n === n);
const bc = 'BroadcastChannel' in window ? new BroadcastChannel('bzf-trainer') : null;

// Spaced Repetition (gleiche Regeln wie der Server in api.php):
// richtig und fällig → Stufe +1, nächster Termin nach dem Abstand der neuen Stufe; richtig, aber zu früh → unverändert;
// falsch → Stufe 0 und sofort wieder fällig.
let INTERVALS = [0, 600, 86400, 3 * 86400, 7 * 86400, 14 * 86400];
let OFFSET = 0;                               // Abweichung der Browser-Uhr von der Server-Uhr (Sekunden)
const nowS = () => Date.now() / 1000 + OFFSET;
const isDue = n => P[n] && (P[n].d == null || P[n].d <= nowS());
function applyLocal(n, k) {
  const ok = k === 0, t = nowS(), p = P[n] ? { ...P[n] } : { b: 0, w: false, c: 0, d: null };
  p.c++;
  if (ok) { if (p.d == null || p.d <= t) { p.b = Math.min(5, p.b + 1); p.d = t + INTERVALS[p.b]; } p.w = false; }
  else { p.b = 0; p.w = true; p.d = t; }
  P[n] = p;
}

function showQueueState(err) {
  const n = pending.length;
  if (err) status(`${n} Antwort${n === 1 ? '' : 'en'} noch nicht gespeichert – Verbindung prüfen. ${BzfQueue.durable ? 'Sie bleiben in diesem Browser und werden automatisch nachgereicht.' : 'Achtung: Dieser Browser kann sie nicht dauerhaft sichern – Tab bitte offen lassen.'}`, true);
  else status(storageWarn, !!storageWarn);
}

/** Lernstand vom Server neu laden (nach Reset auf anderem Gerät oder doppelter Prüfungsabgabe). */
async function reloadProgress() {
  const d = await api('progress');
  P = d.progress || {}; PV = d.pv; CSRF = d.csrf; OFFSET = d.now - Date.now() / 1000;
  for (const e of pending) if (e.pv === PV) applyLocal(e.n, L.indexOf(e.chosen));
}

async function flushNow() {
  if (flushing || Date.now() < nextTry) return;
  flushing = true;
  const run = async () => {
    pending = await BzfQueue.all(UID);
    while (pending.length) {
      const batch = pending.slice(0, 50);
      const res = await api('answers', { items: batch });
      const done = res.saved.concat(res.rejected || []);
      if (res.rejected?.length) console.warn('BZF: vom Server abgelehnte Antworten verworfen', res.rejected);
      await BzfQueue.remove(done);
      const doneSet = new Set(done);
      pending = pending.filter(e => !doneSet.has(e.id));
      if (res.pv !== PV) { await reloadProgress(); continue; } // Lernstand wurde woanders zurückgesetzt
      // Server ist maßgeblich – aber nur für Fragen ohne noch ausstehende Antworten
      for (const [n, p] of Object.entries(res.progress || {})) if (!pendingFor(+n)) P[n] = p;
    }
  };
  try {
    // Nur ein Tab sendet gleichzeitig (Web Locks); doppelte Sendungen wären harmlos, aber unnötig
    if (navigator.locks) await navigator.locks.request('bzf-flush-' + UID, run); else await run();
    backoff = 15000; nextTry = 0;
    showQueueState(false);
  } catch (e) {
    // 400 betrifft nur einen fehlerhaften Stapel: einzeln senden, damit gültige Antworten durchkommen
    if (e.status === 400 && pending.length) {
      for (const ev of pending.slice(0, 50)) {
        try { await api('answers', { items: [ev] }); await BzfQueue.remove([ev.id]); }
        catch (e2) { if (e2.status === 400) { console.warn('BZF: Antwort verworfen', ev); await BzfQueue.remove([ev.id]); } else break; }
      }
      pending = await BzfQueue.all(UID);
    }
    // Netzwerk, 409, 429, 5xx: später erneut, mit wachsendem Abstand (max. 2 Minuten)
    nextTry = Date.now() + backoff; backoff = Math.min(backoff * 2, 120000);
    showQueueState(true);
  } finally { flushing = false; }
}
const flush = () => { nextTry = 0; return flushNow(); };
setInterval(flushNow, 5000);
addEventListener('online', flush);
document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') flush(); });
// Warnen, wenn noch Antworten nur im Arbeitsspeicher liegen oder eine Abgabe läuft
addEventListener('beforeunload', e => {
  if (BzfQueue.memoryCount(UID) || X?.state === 'submitting' || examStoreFailed) { e.preventDefault(); e.returnValue = ''; }
});

async function rec(n, k, mode) {
  applyLocal(n, k);
  stats = null; // Statistik beim nächsten Öffnen neu laden
  const ev = { id: uuid(), uid: UID, n, chosen: L[k], mode, pv: PV, t: Date.now() };
  pending.push(ev);
  const durable = await BzfQueue.add(ev);
  if (!durable && !storageWarn) {
    storageWarn = 'Achtung: Dieser Browser kann Antworten nicht dauerhaft zwischenspeichern (privater Modus oder Speicher voll). Bei Verbindungsproblemen bitte den Tab nicht schließen.';
  }
  bc?.postMessage({ t: 'answer', uid: UID, n, k, pv: PV });
  flush();
}
// Antworten aus anderen Tabs sofort anzeigen
if (bc) bc.onmessage = m => { const d = m.data; if (d?.uid === UID && d.t === 'answer' && d.pv === PV) applyLocal(d.n, d.k); };

// ---------- Auswahl (Logik in select.js) ----------
const S = window.BzfSelect;
const inTopic = (q, tid) => tid < 0 || q.t === tid;
const topicNs = tid => Q.filter(q => inTopic(q, tid)).map(q => q.n);
const ST = { box, seen: n => !!P[n], wrong: n => !!P[n]?.w, due: n => isDue(n) };

// Zuletzt gezeigte Fragen (gemeinsam für Üben und Karteikarten) – bleiben über Neuladen erhalten
const rKey = () => 'bzf-recent-' + UID;
let recent = [];
const remember = n => { recent.push(n); recent = recent.slice(-2 * S.COOLDOWN); store.set(rKey(), recent); return n; };

// Gewählter Themenbereich und Modus je Ansicht werden gemerkt
const pKey = () => 'bzf-prefs-' + UID;
const savePrefs = () => store.set(pKey(), { topicU: $('topicU').value, filtU: $('filtU').value, topicK: $('topicK').value, filtK: $('filtK').value });

// Kompletter Durchlauf: jede Frage des Bereichs genau einmal in zufälliger Reihenfolge, Stand wird gespeichert
const runKey = tid => `bzf-run-${UID}-${tid}`;
function getRun(tid, restart) {
  const ns = topicNs(tid);
  let run = restart ? null : store.get(runKey(tid));
  if (!run || !Array.isArray(run.order) || run.order.length !== ns.length || !run.order.every(n => byN[n])) {
    run = { order: S.shuffle(ns, Math.random), i: 0 };
    store.set(runKey(tid), run);
  }
  return run;
}

/** Lernplan-Infos für die Anzeige: Anzahl fälliger und neuer Fragen, nächster Termin. */
function planOf(tid) {
  const ns = topicNs(tid);
  const due = ns.filter(n => ST.seen(n) && ST.due(n)), neu = ns.filter(n => !ST.seen(n));
  const next = Math.min(...ns.filter(n => ST.seen(n) && !ST.due(n)).map(n => P[n].d));
  return { due, neu, next: isFinite(next) ? next : null };
}
const when = ts => {
  const d = new Date((ts - OFFSET) * 1000), today = new Date(), mins = Math.round((ts - nowS()) / 60);
  if (mins < 60) return `in ${Math.max(1, mins)} Minute${mins === 1 ? '' : 'n'}`;
  const sameDay = d.toDateString() === today.toDateString();
  return (sameDay ? 'heute' : d.toLocaleDateString('de-DE', { weekday: 'short', day: 'numeric', month: 'numeric' })) + ', ' + d.toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' }) + ' Uhr';
};
const qHead = (q, extra = '') => `<div class="meta"><span><span class="nr">Frage ${q.n}</span> · ${esc(topicName(q))}</span>${extra}</div><p class="q">${esc(q.q)}</p>${SYM[q.n] || ''}`;
const dots = n => `<span class="dots" title="Lernstufe ${box(n)} von 5${box(n) >= 3 ? ' – sicher' : ''}">${[0, 1, 2, 3, 4].map(i => `<i class="${box(n) > i ? 'on' : ''}${i === 2 ? ' sure' : ''}"></i>`).join('')}</span>`;
const MODE_INFO = {
  adaptive: 'Alle Fragen möglich, unsichere häufiger (Stufe 0 sechsmal so oft wie Stufe 5)',
  random: 'Alle Fragen gleich wahrscheinlich',
  weak: n => `${n} Fragen auf Stufe 0–2`,
  wrong: n => `${n} zuletzt falsch beantwortete Fragen`,
};

// ---------- Üben ----------
let U = null;
function emptyU(title, text, btn) {
  $('cardU').innerHTML = `<p class="q">${title}</p><p>${text}</p>${btn ? `<div class="foot"><span></span>${btn}</div>` : ''}`;
  U = null;
}
function nextU() {
  const tid = +$('topicU').value, f = $('filtU').value, ns = topicNs(tid);
  let n = null, info = '';
  if (f === 'plan') {
    const plan = planOf(tid);
    info = `Fällig: ${plan.due.length} · Neu: ${plan.neu.length}`;
    n = S.next('plan', ns, ST, recent);
    if (n == null) {
      $('planU').textContent = info;
      return emptyU('Für jetzt ist alles wiederholt.',
        `${plan.next ? `Die nächste Wiederholung ist ${esc(when(plan.next))} fällig.` : 'In diesem Bereich gibt es nichts mehr zu tun.'} Vorzeitiges Üben ist möglich, hebt die Stufen aber nicht an.`,
        '<button class="btn alt" id="freeU">Adaptiv weiter üben</button>');
    }
  } else if (f === 'run') {
    const run = getRun(tid);
    info = `Durchlauf: ${Math.min(run.i + 1, run.order.length)} von ${run.order.length}`;
    if (run.i >= run.order.length) {
      $('planU').textContent = `Durchlauf: ${run.order.length} von ${run.order.length}`;
      return emptyU('Durchlauf abgeschlossen.', `Du hast alle ${run.order.length} Fragen dieses Bereichs einmal gesehen.`,
        '<button class="btn" id="runAgain">Neuen Durchlauf starten</button>');
    }
    n = run.order[run.i];
  } else {
    n = S.next(f, ns, ST, recent);
    const cnt = f === 'weak' ? ns.filter(x => box(x) < 3).length : f === 'wrong' ? ns.filter(ST.wrong).length : ns.length;
    info = typeof MODE_INFO[f] === 'function' ? MODE_INFO[f](cnt) : MODE_INFO[f] || '';
    if (n == null) return emptyU('Keine Fragen in dieser Auswahl.', f === 'wrong' ? 'Gerade gibt es keine zuletzt falsch beantworteten Fragen.' : 'Wähle einen anderen Modus oder Themenbereich.');
  }
  $('planU').textContent = info;
  if (f !== 'run') remember(n);
  U = { q: byN[n], order: shuffle([0, 1, 2, 3]), done: false, mode: f, tid };
  drawU();
}
function drawU() {
  const { q, order, done, choice } = U;
  $('cardU').innerHTML = qHead(q, dots(q.n)) + `<div class="opts">${order.map((k, i) => {
    let c = ''; if (done) { if (k === 0) c = 'ok'; else if (k === choice) c = 'bad'; }
    return `<button class="opt ${c}" data-k="${k}" ${done ? 'disabled' : ''}><b>${i + 1}</b><span>${esc(q.a[k])}</span></button>`;
  }).join('')}</div>
  <div class="foot"><span class="msg ${done ? (choice === 0 ? 'ok' : 'bad') : ''}">${done ? (choice === 0 ? 'Richtig.' : 'Leider falsch – die grün markierte Antwort ist richtig.') : ''}</span><span class="hint">${done && P[q.n]?.d > nowS() + 1 ? 'Nächste Wiederholung ' + esc(when(P[q.n].d)) : ''}</span><button class="btn" id="nxU" ${done ? '' : 'disabled'}>Weiter</button></div>`;
  if (done) $('nxU').focus();
}
const answerU = k => {
  U.choice = k; U.done = true;
  if (U.mode === 'run') { const run = getRun(U.tid); if (run.order[run.i] === U.q.n) { run.i++; store.set(runKey(U.tid), run); } }
  rec(U.q.n, k, 'practice'); drawU();
};
$('cardU').addEventListener('click', e => {
  const b = e.target.closest('.opt');
  if (b && U && !U.done) return answerU(+b.dataset.k);
  if (e.target.id === 'nxU') nextU();
  if (e.target.id === 'freeU') { $('filtU').value = 'adaptive'; savePrefs(); nextU(); }
  if (e.target.id === 'runAgain') { getRun(+$('topicU').value, true); nextU(); }
});
$('topicU').onchange = $('filtU').onchange = () => { savePrefs(); nextU(); };

// ---------- Karteikarten ----------
let K = null;
function nextK() {
  const tid = +$('topicK').value, f = $('filtK').value, ns = topicNs(tid);
  const n = S.next(f, ns, ST, recent);
  if (n == null) { $('cardK').innerHTML = '<p class="q">Keine Fragen in dieser Auswahl.</p><p>Wähle einen anderen Modus oder Themenbereich.</p>'; K = null; return; }
  remember(n);
  K = { q: byN[n], open: false }; drawK();
}
function drawK() {
  const { q, open } = K;
  $('cardK').innerHTML = qHead(q, dots(q.n)) + (open ? `<div class="ans">${esc(q.a[0])}</div>` : '') +
    `<div class="foot">${open ? '<button class="btn alt" id="kn">Nicht gewusst</button><button class="btn" id="ky">Gewusst</button>' : '<span></span><button class="btn mag" id="ko">Antwort aufdecken</button>'}</div>`;
}
// Karteikarte: "gewusst" zählt wie A, "nicht gewusst" wie eine falsche Antwort (in der Statistik als Modus "cards" getrennt)
const rateK = knew => { rec(K.q.n, knew ? 0 : 1, 'cards'); nextK(); };
$('cardK').addEventListener('click', e => {
  if (e.target.id === 'ko') { K.open = true; drawK(); $('ky').focus(); }
  if (e.target.id === 'ky' || e.target.id === 'kn') rateK(e.target.id === 'ky');
});
$('topicK').onchange = $('filtK').onchange = () => { savePrefs(); nextK(); };

// ---------- Prüfung ----------
// Zustände: running → submitting → done | failed (failed → submitting bei erneutem Versuch)
const xKey = () => 'bzf-exam-' + UID;
let X = null, tick = null;
// Auch der Zustand "submitting" wird gespeichert: Schließt sich der Browser während der Abgabe,
// sendet er beim nächsten Start genau denselben Stand erneut (gleiche ID → Server liefert das gespeicherte Ergebnis).
let examStoreFailed = false;
const saveX = () => { examStoreFailed = !store.set(xKey(), X || null); };
const fmtTime = s => { s = Math.max(0, Math.round(s)); return `${String(s / 60 | 0).padStart(2, '0')}:${String(s % 60).padStart(2, '0')}`; };
const left = () => X.deadline ? (X.deadline - Date.now()) / 1000 : null;

function startScreen() {
  X = null; clearInterval(tick);
  $('cardP').innerHTML = `<div class="choose">
    <div class="opt-card">
      <p class="q">Prüfungssimulation</p>
      <p>${OFF.count} zufällige Fragen, ${OFF.seconds / 60} Minuten, bestanden ab ${OFF.pass} richtigen Antworten. Unbeantwortete Fragen zählen als falsch. Ergebnis erst nach der Abgabe.</p>
      <button class="btn mag" id="pOff">Simulation starten</button>
    </div>
    <div class="opt-card">
      <p class="q">Freier Test</p>
      <p>Beliebig viele Fragen, ohne Zeitlimit.</p>
      <div class="bar"><label for="pcount">Anzahl</label><select id="pcount"><option>20</option><option selected>30</option><option>50</option><option>100</option><option value="261">Alle 261</option></select></div>
      <label class="chk"><input type="checkbox" id="pweak"> bevorzugt unsichere Fragen</label>
      <div class="foot"><span></span><button class="btn" id="pgo">Test starten</button></div>
    </div>
  </div>
  <p class="hint">Format laut verbreiteten Prüfungsbeschreibungen; verbindlich sind die Vorgaben der Bundesnetzagentur am Prüfungstag.</p>`;
}

function startExam(kind, count, weak) {
  let src = shuffle(Q);
  if (weak) src.sort((a, b) => box(a.n) - box(b.n));
  const qs = shuffle(src.slice(0, count)).map(q => q.n);
  const now = Date.now();
  X = { id: uuid(), kind, qs, ord: qs.map(() => shuffle([0, 1, 2, 3])), ans: qs.map(() => null), mark: qs.map(() => false),
        i: 0, started: now, deadline: kind === 'official' ? now + OFF.seconds * 1000 : null, state: 'running', pv: PV };
  saveX(); runExam();
}

function runExam() {
  clearInterval(tick);
  if (X.deadline) tick = setInterval(() => {
    const s = left();
    const el = $('ptime'); if (el) { el.textContent = fmtTime(s); el.classList.toggle('low', s < 300); }
    if (s <= 0 && X.state === 'running') submitExam(true);
  }, 1000);
  drawP();
}

function drawP() {
  if (X.state === 'submitting') { $('cardP').innerHTML = '<p class="q">Prüfung wird gespeichert …</p><p class="muted">Bitte einen Moment warten.</p>'; return; }
  if (X.state === 'failed') {
    $('cardP').innerHTML = `<p class="q">Speichern fehlgeschlagen</p><p class="alert">Deine Prüfung konnte nicht an den Server übertragen werden. Deine Antworten sind in diesem Browser gesichert.</p>
      <div class="foot"><span></span><button class="btn mag" id="pretry">Erneut speichern</button></div>`;
    return;
  }
  const i = X.i, q = byN[X.qs[i]], o = X.ord[i], a = X.ans[i];
  const answered = X.ans.filter(v => v != null).length;
  const warn = examStoreFailed ? '<p class="alert">Dieser Browser kann die laufende Prüfung nicht zwischenspeichern. Bitte die Seite nicht neu laden oder schließen.</p>' : '';
  const head = warn + `<div class="ehead"><span><strong>${i + 1}</strong> / ${X.qs.length}</span><span>${answered} beantwortet</span>${X.deadline ? `<span class="timer">Restzeit <strong id="ptime">${fmtTime(left())}</strong></span>` : ''}</div>`;
  const grid = X.kind === 'official' || X.qs.length <= 100
    ? `<div class="grid" role="navigation" aria-label="Fragenübersicht">${X.qs.map((_, j) => `<button class="g${X.ans[j] != null ? ' a' : ''}${X.mark[j] ? ' m' : ''}${j === i ? ' c' : ''}" data-j="${j}" aria-label="Frage ${j + 1}">${j + 1}</button>`).join('')}</div>
       <div class="legend small"><span><i class="lg-a"></i>beantwortet</span><span><i class="lg-m"></i>markiert</span><span><i class="lg-c"></i>aktuell</span></div>` : '';
  $('cardP').innerHTML = head + `<div class="meta"><span><span class="nr">Frage ${q.n}</span></span><button class="mini${X.mark[i] ? ' on' : ''}" id="pmark">${X.mark[i] ? 'Markierung entfernen' : 'Markieren'}</button></div><p class="q">${esc(q.q)}</p>${SYM[q.n] || ''}` +
    `<div class="opts">${o.map((k, j) => `<button class="opt ${a === k ? 'pick' : ''}" data-k="${k}"><b>${j + 1}</b><span>${esc(q.a[k])}</span></button>`).join('')}</div>
    <div class="foot"><button class="btn alt" id="pb" ${i ? '' : 'disabled'}>Zurück</button>${i < X.qs.length - 1 ? '<button class="btn" id="pn">Weiter</button>' : '<span></span>'}<button class="btn mag" id="pf">Abgeben</button></div>` + grid;
}

async function submitExam(timeout, resume) {
  if (!X || (X.state === 'submitting' && !resume)) return;
  X.state = 'submitting'; X.timeout = !!(timeout || X.timeout); clearInterval(tick); saveX(); drawP();
  // Eingefrorene Kopie: Die Auswertung nutzt nur diesen Stand
  const snap = JSON.parse(JSON.stringify(X));
  timeout = snap.timeout;
  const items = snap.qs.map((n, j) => ({ n, chosen: snap.ans[j] == null ? null : L[snap.ans[j]] }));
  let res;
  for (let attempt = 0; attempt < 3; attempt++) {
    try { res = await api('exam', { id: snap.id, kind: snap.kind, started: snap.started, pv: snap.pv, items }); break; }
    catch (e) { res = null; if (e.status !== 409) break; await new Promise(r => setTimeout(r, 1000)); }
  }
  if (!res) { X.state = 'failed'; saveX(); drawP(); return; }
  if (res.pv !== PV) { try { await reloadProgress(); } catch (e) {} }
  else for (const [n, p] of Object.entries(res.progress || {})) if (!pendingFor(+n)) P[n] = p;
  X = null; saveX(); exams = null; stats = null;
  showResult(snap, res, timeout);
}

function showResult(snap, res, timeout) {
  const n = res.total, r = res.correct, pct = Math.round(r / n * 100);
  const wrong = snap.qs.map((qn, j) => [byN[qn], snap.ans[j]]).filter(([, a]) => a !== 0);
  const verdict = snap.kind === 'official'
    ? `<p class="verdict ${res.passed ? 'pass' : 'fail'}">${res.passed ? 'Bestanden' : 'Nicht bestanden'} <span>(${OFF.pass} richtige nötig)</span></p>` : '';
  $('cardP').innerHTML = `${timeout ? '<p class="alert info">Die Zeit ist abgelaufen, die Prüfung wurde automatisch abgegeben.</p>' : ''}
  ${verdict}<p class="q">${r} von ${n} richtig (${pct} %)</p>
  <div class="track big"><div class="s" style="width:${pct}%"></div><div class="w" style="width:${100 - pct}%"></div></div>
  ${wrong.length ? `<h3>Deine Fehler (${wrong.length})</h3>` + wrong.map(([q, a]) => `<div class="kq"><h3><span class="nr">${q.n}</span> ${esc(q.q)}</h3><div class="good">✓ ${esc(q.a[0])}</div><div class="bad">✗ ${a != null ? esc(q.a[a]) : 'nicht beantwortet'}</div></div>`).join('') : '<p>Fehlerfrei – stark!</p>'}
  <div class="foot"><span></span><button class="btn" id="pagain">Neue Prüfung</button></div>`;
}

const setAns = k => { if (X?.state !== 'running') return; X.ans[X.i] = k; saveX(); drawP(); };
const go = i => { if (X?.state !== 'running') return; X.i = Math.max(0, Math.min(X.qs.length - 1, i)); saveX(); drawP(); };

$('cardP').addEventListener('click', e => {
  const t = e.target, id = t.id;
  if (id === 'pOff') return startExam('official', OFF.count, false);
  if (id === 'pgo') return startExam('custom', +$('pcount').value, $('pweak').checked);
  if (id === 'pagain') return startScreen();
  if (id === 'pretry') { X.state = 'running'; return submitExam(false); }
  if (!X || X.state !== 'running') return; // während des Speicherns nichts mehr ändern
  const b = t.closest('.opt'); if (b) return setAns(+b.dataset.k);
  const g = t.closest('.g'); if (g) return go(+g.dataset.j);
  if (id === 'pn') return go(X.i + 1);
  if (id === 'pb') return go(X.i - 1);
  if (id === 'pmark') { X.mark[X.i] = !X.mark[X.i]; saveX(); return drawP(); }
  if (id === 'pf') {
    const open = X.ans.filter(v => v == null).length, marked = X.mark.filter(Boolean).length;
    if ((open || marked) && !t.dataset.sure) {
      t.dataset.sure = 1;
      t.textContent = [open && `${open} offen`, marked && `${marked} markiert`].filter(Boolean).join(', ') + ' – trotzdem abgeben';
      return;
    }
    submitExam(false);
  }
});

// ---------- Lernstand ----------
let exams = null, stats = null;
const pct = (c, n) => n ? Math.round(c / n * 100) : 0;
async function drawS() {
  const seen = Q.filter(q => P[q.n]).length, sure = Q.filter(q => box(q.n) >= 3).length, wr = Q.filter(q => P[q.n]?.w).length;
  const due = Q.filter(q => isDue(q.n)).length;
  $('stats').innerHTML = [[sure, 'sicher (Stufe 3 oder höher)'], [due, 'jetzt fällig'], [wr, 'zuletzt falsch'], [Q.length - seen, 'noch nie gesehen']]
    .map(([v, l]) => `<div class="stat"><strong>${v}</strong><span>${l}</span></div>`).join('');
  $('rows').innerHTML = T.map(t => {
    const qs = Q.filter(q => q.t === t.id), n = qs.length || 1;
    const s = qs.filter(q => box(q.n) >= 3).length, w = qs.filter(q => P[q.n]?.w).length, l = qs.filter(q => P[q.n] && box(q.n) < 3 && !P[q.n].w).length;
    return `<div class="row"><span class="lbl">${esc(t.name)} <span class="hint">· Fragen ${t.from}–${t.to}</span></span><span class="pct">${Math.round(s / n * 100)} %</span><div class="track"><div class="s" style="width:${s / n * 100}%"></div><div class="l" style="width:${l / n * 100}%"></div><div class="w" style="width:${w / n * 100}%"></div></div></div>`;
  }).join('');

  // Wiederholungen der nächsten 7 Tage (heute inkl. bereits fälliger)
  const day0 = new Date(); day0.setHours(0, 0, 0, 0);
  const days = [...Array(7)].map((_, i) => { const d = new Date(day0); d.setDate(d.getDate() + i); return d; });
  const counts = days.map((d, i) => Q.filter(q => {
    if (!P[q.n]) return false;
    const due = ((P[q.n].d ?? 0) - OFFSET) * 1000;
    return i === 0 ? due < days[1].getTime() : due >= d.getTime() && (i === 6 || due < days[i + 1].getTime());
  }).length);
  const max = Math.max(1, ...counts);
  $('forecast').innerHTML = days.map((d, i) => `<div class="fc"><span class="fcn">${counts[i]}</span><div class="fcb"><i style="height:${counts[i] / max * 100}%"></i></div><span class="fcd">${i === 0 ? 'heute' : d.toLocaleDateString('de-DE', { weekday: 'short' })}</span></div>`).join('');

  if (!exams || !stats) {
    try { [exams, stats] = await Promise.all([api('exams').then(r => r.exams), api('stats')]); } catch (e) { return; }
  }

  // Prüfungsbereitschaft: eigene Faustregel aus drei nachvollziehbaren Kriterien
  const sims = exams.filter(e => e.kind === 'official').slice(0, 3);
  const simAvg = sims.length ? Math.round(sims.reduce((s, e) => s + e.correct / e.total * 100, 0) / sims.length) : 0;
  const crit = [
    { ok: sure / Q.length >= 0.9, title: 'Katalog gefestigt', val: `${pct(sure, Q.length)} %`, goal: 'mindestens 90 % der Fragen auf Stufe 3+', bar: Math.min(100, sure / Q.length / 0.9 * 100) },
    { ok: wr <= 5 && seen > 0, title: 'Wenig offene Fehler', val: `${wr}`, goal: 'höchstens 5 Fragen zuletzt falsch', bar: seen ? Math.max(0, 100 - Math.max(0, wr - 5) * 5) : 0 },
    { ok: sims.length === 3 && sims.every(e => e.passed) && simAvg >= 85, title: 'Simulationen sicher bestanden',
      val: sims.length ? `${sims.filter(e => e.passed).length}/${sims.length} · Ø ${simAvg} %` : 'keine', goal: 'die letzten 3 bestanden, im Schnitt mindestens 85 %', bar: sims.length ? sims.filter(e => e.passed).length / 3 * 100 : 0 },
  ];
  const okCount = crit.filter(c => c.ok).length;
  const verdict = okCount === 3 ? ['go', 'Prüfungsreif'] : okCount === 2 ? ['near', 'Fast so weit'] : ['no', 'Noch nicht prüfungsreif'];
  $('ready').innerHTML = `<div class="ready-head ${verdict[0]}"><strong>${verdict[1]}</strong><span>${okCount} von 3 Kriterien erfüllt</span></div>
    <div class="crit">${crit.map(c => `<div class="ci ${c.ok ? 'ok' : ''}"><span class="ct">${c.ok ? '✓' : '○'} ${c.title}</span><strong>${esc(c.val)}</strong><span class="cg">${c.goal}</span><div class="track"><div class="s" style="width:${c.bar}%"></div></div></div>`).join('')}</div>
    <p class="hint">Eigene Faustregel des Trainers, keine offizielle Vorgabe.</p>`;

  const M = stats.modes || {}, row = (key, label, note) => {
    const m = M[key] || { n: 0, c: 0, n30: 0, c30: 0 };
    return `<div class="row"><span class="lbl">${label} <span class="hint">· ${m.n} Antworten${m.n30 !== m.n ? `, davon ${m.n30} in 30 Tagen (${pct(m.c30, m.n30)} %)` : ''}${note ? ' · ' + note : ''}</span></span><span class="pct">${pct(m.c, m.n)} %</span><div class="track"><div class="s" style="width:${pct(m.c, m.n)}%"></div><div class="w" style="width:${m.n ? 100 - pct(m.c, m.n) : 0}%"></div></div></div>`;
  };
  $('modes').innerHTML = row('practice', 'Üben (Multiple Choice)') + row('exam', 'Prüfungen (Multiple Choice)') + row('cards', 'Karteikarten', 'eigene Einschätzung „gewusst“')
    + `<p class="hint">An ${stats.days30} von 30 Tagen gelernt.</p>`;

  if (stats.top_wrong?.length) {
    $('topwrong').innerHTML = stats.top_wrong.filter(t => byN[t.n]).map(t => `<button class="tw" data-n="${t.n}"><span class="nr">${t.n}</span><span class="twq">${esc(byN[t.n].q)}</span><span class="twc bad">${t.w}× falsch</span><span class="hint">von ${t.s}</span></button>`).join('');
  }

  if (exams.length) {
    $('exams').innerHTML = exams.map(e => {
      const p = Math.round(e.correct / e.total * 100), d = new Date(e.at);
      const label = e.kind === 'official' ? `Simulation · <span class="${e.passed ? 'good' : 'bad'}">${e.passed ? 'bestanden' : 'nicht bestanden'}</span>` : 'Freier Test';
      const dur = e.duration != null ? ` · ${Math.round(e.duration / 60)} min` : '';
      return `<div class="row"><span class="lbl">${d.toLocaleDateString('de-DE')} ${d.toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' })} <span class="hint">· ${label} · ${e.correct} von ${e.total}${dur}</span></span><span class="pct">${p} %</span><div class="track"><div class="s" style="width:${p}%"></div><div class="w" style="width:${100 - p}%"></div></div></div>`;
    }).join('');
  }
}
// Klick auf einen häufigen Fehler: im Katalog mit Verlauf öffnen
$('topwrong').addEventListener('click', e => {
  const b = e.target.closest('.tw'); if (!b) return;
  $('search').value = '#' + b.dataset.n; $('topicC').value = '-1';
  show('katalog');
  openHistory(+b.dataset.n);
});

// ---------- Katalog ----------
const MODE = { practice: 'Üben', cards: 'Karteikarte', exam: 'Prüfung' };
function drawC() {
  const s = $('search').value.trim().toLowerCase(), tid = +$('topicC').value;
  const exact = s.match(/^#(\d+)$/);
  const list = Q.filter(q => exact ? q.n === +exact[1] : (inTopic(q, tid) && (!s || (q.n + ' ' + q.q + ' ' + q.a.join(' ')).toLowerCase().includes(s))));
  $('ccount').textContent = `${list.length} Fragen · richtige Antwort jeweils zuerst und grün · „#12“ sucht genau Frage 12`;
  $('list').innerHTML = list.map(q => {
    const p = P[q.n];
    const meta = p ? `Stufe ${p.b} · ${p.c}× beantwortet${p.w ? ' · <span class="bad">zuletzt falsch</span>' : ''} · ${isDue(q.n) ? 'jetzt fällig' : 'fällig ' + esc(when(p.d))}` : 'noch nicht geübt';
    return `<div class="kq" id="kq${q.n}"><h3><span class="nr">${q.n}</span> ${esc(q.q)}</h3>${SYM[q.n] || ''}<ol>${q.a.map(a => `<li>${esc(a)}</li>`).join('')}</ol>
      <div class="kmeta"><span class="hint">${meta}</span>${p ? `<button class="mini hist" data-n="${q.n}">Mein Verlauf</button>` : ''}</div><div class="histbox" id="h${q.n}"></div></div>`;
  }).join('');
}
async function openHistory(n) {
  const box = document.getElementById('h' + n); if (!box) return;
  if (box.dataset.open) { box.innerHTML = ''; delete box.dataset.open; return; }
  box.dataset.open = 1; box.innerHTML = '<p class="hint">Wird geladen …</p>';
  try {
    const h = await api('history&n=' + n), q = byN[n];
    box.innerHTML = h.answers.length ? `<ul class="hist-list">${h.answers.map(a => {
      const d = new Date(a.at), k = a.chosen ? 'ABCD'.indexOf(a.chosen) : -1;
      return `<li class="${a.ok ? 'good' : 'bad'}">${a.ok ? '✓' : '✗'} <span>${d.toLocaleDateString('de-DE')} ${d.toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' })} · ${MODE[a.mode] || a.mode}${a.applied ? '' : ' · vor Reset, nicht gewertet'}</span>${!a.ok ? `<em>${k >= 0 && a.mode !== 'cards' ? '„' + esc(q.a[k]) + '“' : a.mode === 'cards' ? 'nicht gewusst' : 'nicht beantwortet'}</em>` : ''}</li>`;
    }).join('')}</ul>` : '<p class="hint">Noch keine Antworten.</p>';
  } catch (e) { box.innerHTML = '<p class="hint bad">Verlauf konnte nicht geladen werden.</p>'; }
}
$('list').addEventListener('click', e => { const b = e.target.closest('.hist'); if (b) openHistory(+b.dataset.n); });
$('search').oninput = $('topicC').onchange = drawC;

// ---------- Navigation ----------
const VIEWS = ['ueben', 'karten', 'pruefung', 'stand', 'katalog'];
function show(v) {
  document.querySelectorAll('#nav button').forEach(b => b.setAttribute('aria-selected', b.dataset.v === v));
  document.querySelectorAll('main > section').forEach(s => s.classList.toggle('hide', s.id !== 'v-' + v));
  if (v === 'stand') drawS();
  if (v === 'katalog') drawC();
  if (v === 'karten' && !K) nextK();
  if (v === 'pruefung' && !X && !$('cardP').innerHTML) startScreen();
  if (location.hash.slice(1) !== v) history.replaceState(null, '', '#' + v);
}
$('nav').onclick = e => { const b = e.target.closest('button'); if (b) show(b.dataset.v); };
addEventListener('hashchange', () => { const h = location.hash.slice(1); if (VIEWS.includes(h)) show(h); });

document.addEventListener('keydown', e => {
  if (!Q.length || e.target.matches('input,select,textarea') || e.ctrlKey || e.metaKey || e.altKey) return;
  const vis = v => !$('v-' + v).classList.contains('hide');
  if (vis('ueben') && U) {
    if (!U.done && /^[1-4]$/.test(e.key)) answerU(U.order[+e.key - 1]);
    else if (U.done && e.key === 'Enter') { e.preventDefault(); nextU(); }
  }
  if (vis('karten') && K) {
    if (!K.open && e.key === ' ') { e.preventDefault(); K.open = true; drawK(); }
    else if (K.open && /^[jn]$/i.test(e.key)) rateK(e.key.toLowerCase() === 'j');
  }
  if (vis('pruefung') && X?.state === 'running') {
    if (/^[1-4]$/.test(e.key)) setAns(X.ord[X.i][+e.key - 1]);
    else if (e.key === 'ArrowRight') go(X.i + 1);
    else if (e.key === 'ArrowLeft') go(X.i - 1);
    else if (e.key.toLowerCase() === 'm') { X.mark[X.i] = !X.mark[X.i]; saveX(); drawP(); }
  }
});

// ---------- Start ----------
(async () => {
  try {
    const d = await api('init');
    Q = d.questions; T = d.topics; P = d.progress || {}; CSRF = d.csrf; UID = d.user; PV = d.pv || 1; OFF = d.official || OFF;
    OFFSET = (d.now || Date.now() / 1000) - Date.now() / 1000; if (d.intervals) INTERVALS = d.intervals;
  } catch (e) {
    $('loading').textContent = 'Die Fragen konnten nicht geladen werden. Bitte Seite neu laden.';
    return;
  }
  for (const q of Q) byN[q.n] = q;
  $('loading').remove();

  // Warteschlange öffnen; Antworten aus Version 1.1 (localStorage) übernehmen
  if (!await BzfQueue.init()) {
    storageWarn = 'Achtung: Dieser Browser kann Antworten nicht dauerhaft zwischenspeichern (privater Modus oder deaktivierter Speicher). Bei Verbindungsproblemen bitte den Tab nicht schließen.';
    status(storageWarn, true);
  }
  const legacy = store.get('bzf-queue-' + UID);
  if (Array.isArray(legacy)) {
    for (const e of legacy) if (e?.id && byN[e.n]) await BzfQueue.add({ ...e, uid: UID, pv: e.pv || PV, t: e.t || Date.now() });
    store.set('bzf-queue-' + UID, null);
  }
  // Nicht übertragene Antworten (auch aus anderen Tabs oder früheren Sitzungen) anzeigen und nachreichen
  pending = (await BzfQueue.all(UID)).filter(e => byN[e.n]);
  for (const e of pending) if (e.pv === PV) applyLocal(e.n, L.indexOf(e.chosen));
  if (pending.length) { status(`${pending.length} gespeicherte Antworten werden übertragen …`); flush(); }

  const opts = `<option value="-1">Alle Themenbereiche (${Q.length})</option>` + T.map(t => `<option value="${t.id}">${esc(t.name)} (${Q.filter(q => q.t === t.id).length})</option>`).join('');
  for (const id of ['topicU', 'topicK', 'topicC']) $(id).innerHTML = opts;
  recent = (store.get(rKey()) || []).filter(n => byN[n]);
  const prefs = store.get(pKey()) || {};
  for (const id of ['topicU', 'filtU', 'topicK', 'filtK'])
    if (prefs[id] != null && [...$(id).options].some(o => o.value === prefs[id])) $(id).value = prefs[id];
  nextU();

  // Laufende, abgebrochene oder nicht gespeicherte Prüfung fortsetzen
  const saved = store.get(xKey());
  let h = location.hash.slice(1);
  if (saved && Array.isArray(saved.qs) && saved.qs.every(n => byN[n])) {
    X = saved;
    show('pruefung');
    if (X.state === 'submitting') return submitExam(false, true);            // Abgabe war unterbrochen
    if (X.state === 'running' && X.deadline && left() <= 0) return submitExam(true);
    if (X.state === 'running') runExam(); else drawP();
    return;
  }
  show(VIEWS.includes(h) ? h : 'ueben');
})();
}
