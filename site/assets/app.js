'use strict';
{
const $ = id => document.getElementById(id);
const esc = s => String(s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const shuffle = a => { a = a.slice(); for (let i = a.length - 1; i > 0; i--) { const j = Math.random() * (i + 1) | 0; [a[i], a[j]] = [a[j], a[i]]; } return a; };
const L = 'ABCD';
const uuid = () => crypto.randomUUID ? crypto.randomUUID()
  : ([1e7]+-1e3+-4e3+-8e3+-1e11).replace(/[018]/g, c => (c ^ crypto.getRandomValues(new Uint8Array(1))[0] & 15 >> c / 4).toString(16));
const store = {
  get(k) { try { return JSON.parse(localStorage.getItem(k) || 'null'); } catch (e) { return null; } },
  set(k, v) { try { v == null ? localStorage.removeItem(k) : localStorage.setItem(k, JSON.stringify(v)); } catch (e) {} }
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

async function api(a, body) {
  const r = await fetch('api.php?a=' + a, body === undefined
    ? { credentials: 'same-origin' }
    : { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF': CSRF }, body: JSON.stringify(body) });
  if (r.status === 401) { location.href = 'login.php'; throw new Error('login'); }
  if (r.status === 403) { location.href = 'account.php'; throw new Error('forbidden'); }
  if (!r.ok) { const e = new Error('HTTP ' + r.status); e.status = r.status; throw e; }
  return r.json();
}

// ---------- Warteschlange (übersteht Neuladen und Browser-Neustart) ----------
// Jede Antwort hat eine eindeutige ID; der Server zählt jede ID nur einmal.
const qKey = () => 'bzf-queue-' + UID;
let queue = [];
let flushing = false;
const saveQueue = () => store.set(qKey(), queue.length ? queue : null);
const pendingFor = n => queue.some(e => e.n === n);

function applyLocal(n, k) {
  const ok = k === 0, p = P[n] ? { ...P[n] } : { b: 0, w: false, c: 0 };
  p.c++; if (ok) { p.b = Math.min(5, p.b + 1); p.w = false; } else { p.b = 0; p.w = true; }
  P[n] = p;
}

async function flush() {
  if (flushing || !queue.length) return;
  flushing = true;
  try {
    while (queue.length) {
      const batch = queue.slice(0, 50);
      const res = await api('answers', { items: batch });
      const done = new Set(res.saved);
      queue = queue.filter(e => !done.has(e.id));
      saveQueue();
      // Server ist maßgeblich – aber nur für Fragen ohne noch ausstehende Antworten
      for (const [n, p] of Object.entries(res.progress || {})) if (!pendingFor(+n)) P[n] = p;
    }
    status('');
  } catch (e) {
    status('Nicht gespeichert – Verbindung prüfen. Deine Antworten bleiben in diesem Browser und werden automatisch nachgereicht.', true);
  } finally { flushing = false; }
}
setInterval(flush, 15000);
addEventListener('online', flush);
document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') flush(); });

function rec(n, k, mode) {
  applyLocal(n, k);
  queue.push({ id: uuid(), n, chosen: L[k], mode });
  saveQueue();
  flush();
}

// ---------- Auswahl ----------
const pool = (tid, f) => Q.filter(q => (tid < 0 || q.t === tid) && (f === 'weak' ? box(q.n) < 3 : f === 'wrong' ? P[q.n]?.w : true));
let recent = [];
function pick(list) {
  if (!list.length) return null;
  const c = list.filter(q => !recent.includes(q.n)), src = c.length ? c : list;
  const min = Math.min(...src.map(q => box(q.n)));
  const cand = src.filter(q => box(q.n) <= min + 1);
  const q = cand[Math.random() * cand.length | 0];
  recent.push(q.n); if (recent.length > Math.min(8, list.length - 1)) recent.shift();
  return q;
}
const qHead = (q, extra = '') => `<div class="meta"><span><span class="nr">Frage ${q.n}</span> · ${esc(topicName(q))}</span>${extra}</div><p class="q">${esc(q.q)}</p>${SYM[q.n] || ''}`;
const dots = n => `<span class="dots" title="Lernstufe">${[0, 1, 2].map(i => `<i class="${box(n) > i ? 'on' : ''}"></i>`).join('')}</span>`;

// ---------- Üben ----------
let U = null;
function nextU() {
  const list = pool(+$('topicU').value, $('filtU').value), q = pick(list);
  if (!q) { $('cardU').innerHTML = '<p class="q">Keine Fragen in dieser Auswahl.</p><p>Wähle „Alle Fragen dieses Bereichs“ oder einen anderen Themenbereich.</p>'; U = null; return; }
  U = { q, order: shuffle([0, 1, 2, 3]), done: false, left: list.length };
  drawU();
}
function drawU() {
  const { q, order, done, choice } = U;
  $('cardU').innerHTML = qHead(q, dots(q.n)) + `<div class="opts">${order.map((k, i) => {
    let c = ''; if (done) { if (k === 0) c = 'ok'; else if (k === choice) c = 'bad'; }
    return `<button class="opt ${c}" data-k="${k}" ${done ? 'disabled' : ''}><b>${i + 1}</b><span>${esc(q.a[k])}</span></button>`;
  }).join('')}</div>
  <div class="foot"><span class="msg ${done ? (choice === 0 ? 'ok' : 'bad') : ''}">${done ? (choice === 0 ? 'Richtig.' : 'Leider falsch – die grün markierte Antwort ist richtig.') : ''}</span><span class="hint">${U.left} Fragen in der Auswahl</span><button class="btn" id="nxU" ${done ? '' : 'disabled'}>Weiter</button></div>`;
  if (done) $('nxU').focus();
}
const answerU = k => { U.choice = k; U.done = true; rec(U.q.n, k, 'practice'); drawU(); };
$('cardU').addEventListener('click', e => {
  const b = e.target.closest('.opt');
  if (b && U && !U.done) return answerU(+b.dataset.k);
  if (e.target.id === 'nxU') nextU();
});
$('topicU').onchange = $('filtU').onchange = () => { recent = []; nextU(); };

// ---------- Karteikarten ----------
let K = null;
function nextK() { const q = pick(pool(+$('topicK').value, 'all')); K = { q, open: false }; drawK(); }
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
$('topicK').onchange = () => { recent = []; nextK(); };

// ---------- Prüfung ----------
// Zustände: running → submitting → done | failed (failed → submitting bei erneutem Versuch)
const xKey = () => 'bzf-exam-' + UID;
let X = null, tick = null;
const saveX = () => store.set(xKey(), X && (X.state === 'running' || X.state === 'failed') ? X : null);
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
        i: 0, started: now, deadline: kind === 'official' ? now + OFF.seconds * 1000 : null, state: 'running' };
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
  const head = `<div class="ehead"><span><strong>${i + 1}</strong> / ${X.qs.length}</span><span>${answered} beantwortet</span>${X.deadline ? `<span class="timer">Restzeit <strong id="ptime">${fmtTime(left())}</strong></span>` : ''}</div>`;
  const grid = X.kind === 'official' || X.qs.length <= 100
    ? `<div class="grid" role="navigation" aria-label="Fragenübersicht">${X.qs.map((_, j) => `<button class="g${X.ans[j] != null ? ' a' : ''}${X.mark[j] ? ' m' : ''}${j === i ? ' c' : ''}" data-j="${j}" aria-label="Frage ${j + 1}">${j + 1}</button>`).join('')}</div>
       <div class="legend small"><span><i class="lg-a"></i>beantwortet</span><span><i class="lg-m"></i>markiert</span><span><i class="lg-c"></i>aktuell</span></div>` : '';
  $('cardP').innerHTML = head + `<div class="meta"><span><span class="nr">Frage ${q.n}</span></span><button class="mini${X.mark[i] ? ' on' : ''}" id="pmark">${X.mark[i] ? 'Markierung entfernen' : 'Markieren'}</button></div><p class="q">${esc(q.q)}</p>${SYM[q.n] || ''}` +
    `<div class="opts">${o.map((k, j) => `<button class="opt ${a === k ? 'pick' : ''}" data-k="${k}"><b>${j + 1}</b><span>${esc(q.a[k])}</span></button>`).join('')}</div>
    <div class="foot"><button class="btn alt" id="pb" ${i ? '' : 'disabled'}>Zurück</button>${i < X.qs.length - 1 ? '<button class="btn" id="pn">Weiter</button>' : '<span></span>'}<button class="btn mag" id="pf">Abgeben</button></div>` + grid;
}

async function submitExam(timeout) {
  if (!X || X.state === 'submitting') return;
  X.state = 'submitting'; clearInterval(tick); drawP();
  // Eingefrorene Kopie: Die Auswertung nutzt nur diesen Stand
  const snap = JSON.parse(JSON.stringify(X));
  const items = snap.qs.map((n, j) => ({ n, chosen: snap.ans[j] == null ? null : L[snap.ans[j]] }));
  let res;
  for (let attempt = 0; attempt < 3; attempt++) {
    try { res = await api('exam', { id: snap.id, kind: snap.kind, started: snap.started, items }); break; }
    catch (e) { if (e.status !== 409) { res = null; break; } }
  }
  if (!res) { X.state = 'failed'; saveX(); drawP(); return; }
  for (const [n, p] of Object.entries(res.progress || {})) if (!pendingFor(+n)) P[n] = p;
  X = null; saveX(); exams = null;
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
let exams = null;
async function drawS() {
  const seen = Q.filter(q => P[q.n]).length, sure = Q.filter(q => box(q.n) >= 3).length, wr = Q.filter(q => P[q.n]?.w).length;
  $('stats').innerHTML = [[sure, 'sicher (3× richtig in Folge)'], [seen, 'schon gesehen'], [wr, 'zuletzt falsch'], [Q.length - seen, 'noch nie gesehen']]
    .map(([v, l]) => `<div class="stat"><strong>${v}</strong><span>${l}</span></div>`).join('');
  $('rows').innerHTML = T.map(t => {
    const qs = Q.filter(q => q.t === t.id), n = qs.length || 1;
    const s = qs.filter(q => box(q.n) >= 3).length, w = qs.filter(q => P[q.n]?.w).length, l = qs.filter(q => P[q.n] && box(q.n) < 3 && !P[q.n].w).length;
    return `<div class="row"><span class="lbl">${esc(t.name)} <span class="hint">· Fragen ${t.from}–${t.to}</span></span><span class="pct">${Math.round(s / n * 100)} %</span><div class="track"><div class="s" style="width:${s / n * 100}%"></div><div class="l" style="width:${l / n * 100}%"></div><div class="w" style="width:${w / n * 100}%"></div></div></div>`;
  }).join('');
  if (!exams) {
    try { exams = (await api('exams')).exams; } catch (e) { return; }
  }
  if (exams.length) {
    $('exams').innerHTML = exams.map(e => {
      const pct = Math.round(e.correct / e.total * 100), d = new Date(e.at);
      const label = e.kind === 'official' ? `Simulation · <span class="${e.passed ? 'good' : 'bad'}">${e.passed ? 'bestanden' : 'nicht bestanden'}</span>` : 'Freier Test';
      const dur = e.duration != null ? ` · ${Math.round(e.duration / 60)} min` : '';
      return `<div class="row"><span class="lbl">${d.toLocaleDateString('de-DE')} ${d.toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' })} <span class="hint">· ${label} · ${e.correct} von ${e.total}${dur}</span></span><span class="pct">${pct} %</span><div class="track"><div class="s" style="width:${pct}%"></div><div class="w" style="width:${100 - pct}%"></div></div></div>`;
    }).join('');
  }
}

// ---------- Katalog ----------
function drawC() {
  const s = $('search').value.trim().toLowerCase(), tid = +$('topicC').value;
  const list = Q.filter(q => (tid < 0 || q.t === tid) && (!s || (q.n + ' ' + q.q + ' ' + q.a.join(' ')).toLowerCase().includes(s)));
  $('ccount').textContent = `${list.length} Fragen · richtige Antwort jeweils zuerst und grün`;
  $('list').innerHTML = list.map(q => `<div class="kq"><h3><span class="nr">${q.n}</span> ${esc(q.q)}</h3>${SYM[q.n] || ''}<ol>${q.a.map(a => `<li>${esc(a)}</li>`).join('')}</ol></div>`).join('');
}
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
    Q = d.questions; T = d.topics; P = d.progress || {}; CSRF = d.csrf; UID = d.user; OFF = d.official || OFF;
  } catch (e) {
    $('loading').textContent = 'Die Fragen konnten nicht geladen werden. Bitte Seite neu laden.';
    return;
  }
  for (const q of Q) byN[q.n] = q;
  $('loading').remove();

  // Nicht übertragene Antworten aus einer früheren Sitzung nachreichen und lokal anzeigen
  queue = (store.get(qKey()) || []).filter(e => e && byN[e.n] && e.id);
  for (const e of queue) applyLocal(e.n, L.indexOf(e.chosen));
  if (queue.length) { status(`${queue.length} gespeicherte Antworten werden übertragen …`); flush(); }

  const opts = `<option value="-1">Alle Themenbereiche (${Q.length})</option>` + T.map(t => `<option value="${t.id}">${esc(t.name)} (${Q.filter(q => q.t === t.id).length})</option>`).join('');
  for (const id of ['topicU', 'topicK', 'topicC']) $(id).innerHTML = opts;
  nextU();

  // Laufende oder nicht gespeicherte Prüfung fortsetzen
  const saved = store.get(xKey());
  let h = location.hash.slice(1);
  if (saved && Array.isArray(saved.qs) && saved.qs.every(n => byN[n])) {
    X = saved;
    if (X.state === 'running' && X.deadline && left() <= 0) { show('pruefung'); return submitExam(true); }
    if (X.state === 'running') runExam(); else drawP();
    h = 'pruefung';
  }
  show(VIEWS.includes(h) ? h : 'ueben');
})();
}
