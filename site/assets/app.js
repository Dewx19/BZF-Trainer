'use strict';
{
const $ = id => document.getElementById(id);
const esc = s => String(s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const shuffle = a => { a = a.slice(); for (let i = a.length - 1; i > 0; i--) { const j = Math.random() * (i + 1) | 0; [a[i], a[j]] = [a[j], a[i]]; } return a; };
const L = 'ABCD';

// Kartensymbole zu Frage 117 und 118
const SYM = {
  117: '<svg class="sym" viewBox="0 0 60 60" role="img" aria-label="Symbol: gestrichelter Kreis mit ausgefülltem Dreieck"><circle cx="30" cy="30" r="24" fill="none" stroke="currentColor" stroke-width="5" stroke-dasharray="11 7"/><path d="M30 17l12 22H18z" fill="currentColor"/></svg>',
  118: '<svg class="sym" viewBox="0 0 60 60" role="img" aria-label="Symbol: gestrichelter Kreis mit leerem Dreieck"><circle cx="30" cy="30" r="24" fill="none" stroke="currentColor" stroke-width="5" stroke-dasharray="11 7"/><path d="M30 18l11 20H19z" fill="none" stroke="currentColor" stroke-width="2"/></svg>'
};

let Q = [], T = [], P = {}, CSRF = '';
const topicName = q => (T.find(t => t.id === q.t) || {}).name || '';
const box = n => P[n]?.b || 0;

// ---------- Server ----------
const queue = [];
let flushing = false;
const status = (txt, bad) => { const s = $('sync'); s.textContent = txt; s.classList.toggle('bad', !!bad); };

async function api(a, body) {
  const r = await fetch('api.php?a=' + a, body === undefined
    ? { credentials: 'same-origin' }
    : { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF': CSRF }, body: JSON.stringify(body) });
  if (r.status === 401) { location.href = 'login.php'; throw new Error('login'); }
  if (r.status === 403) { location.href = 'account.php'; throw new Error('forbidden'); }
  if (!r.ok) throw new Error('HTTP ' + r.status);
  return r.json();
}

async function flush() {
  if (flushing || !queue.length) return;
  flushing = true;
  while (queue.length) {
    const job = queue[0];
    try {
      const res = await api(job.a, job.body);
      if (res.p) P[job.body.n] = res.p;
      queue.shift();
      status('');
    } catch (e) {
      status('Nicht gespeichert – Verbindung prüfen. Neuer Versuch läuft automatisch.', true);
      break;
    }
  }
  flushing = false;
}
setInterval(flush, 15000);
addEventListener('beforeunload', e => { if (queue.length) e.preventDefault(); });

// Sofort lokal zählen, im Hintergrund speichern
function rec(n, k, mode) {
  const ok = k === 0, p = P[n] || { b: 0, w: false, c: 0 };
  p.c++; if (ok) { p.b = Math.min(5, p.b + 1); p.w = false; } else { p.b = 0; p.w = true; }
  P[n] = p;
  queue.push({ a: 'answer', body: { n, chosen: L[k], mode } });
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
// Karteikarte: "gewusst" zählt wie A, "nicht gewusst" wie eine falsche Antwort
const rateK = knew => { rec(K.q.n, knew ? 0 : 1, 'cards'); nextK(); };
$('cardK').addEventListener('click', e => {
  if (e.target.id === 'ko') { K.open = true; drawK(); $('ky').focus(); }
  if (e.target.id === 'ky' || e.target.id === 'kn') rateK(e.target.id === 'ky');
});
$('topicK').onchange = () => { recent = []; nextK(); };

// ---------- Probeprüfung ----------
let X = null;
function startP() {
  X = null;
  $('cardP').innerHTML = `<p class="q">Probeprüfung</p><p>Zufällige Fragen aus dem ganzen Katalog, ohne Rückmeldung bis zum Ende – so wie im Prüfungsbogen. Am Schluss siehst du dein Ergebnis und alle Fehler.</p>
  <div class="bar"><label for="pcount">Anzahl Fragen</label><select id="pcount"><option>20</option><option selected>30</option><option>50</option><option>100</option><option value="261">Alle 261</option></select>
  <label class="chk"><input type="checkbox" id="pweak"> bevorzugt unsichere Fragen</label></div>
  <div class="foot"><span></span><button class="btn mag" id="pgo">Prüfung starten</button></div>`;
}
function drawP() {
  const i = X.i, q = X.qs[i], o = X.ord[i], a = X.ans[i];
  $('cardP').innerHTML = qHead(q, `<span>${i + 1} / ${X.qs.length}</span>`) + `<div class="opts">${o.map((k, j) => `<button class="opt ${a === k ? 'pick' : ''}" data-k="${k}"><b>${j + 1}</b><span>${esc(q.a[k])}</span></button>`).join('')}</div>
  <div class="foot"><button class="btn alt" id="pb" ${i ? '' : 'disabled'}>Zurück</button><span class="hint">${X.ans.filter(v => v != null).length} beantwortet</span>${i < X.qs.length - 1 ? '<button class="btn" id="pn">Weiter</button>' : '<button class="btn mag" id="pf">Abgeben</button>'}</div>`;
}
async function endP(btn) {
  btn.disabled = true; btn.textContent = 'Wird gespeichert …';
  const items = X.qs.map((q, i) => ({ n: q.n, chosen: X.ans[i] == null ? null : L[X.ans[i]] }));
  let saved = true;
  try {
    const res = await api('exam', { items });
    Object.assign(P, res.progress);
  } catch (e) {
    saved = false;
    X.qs.forEach((q, i) => { const k = X.ans[i]; const p = P[q.n] || { b: 0, w: false, c: 0 }; p.c++; if (k === 0) { p.b = Math.min(5, p.b + 1); p.w = false; } else { p.b = 0; p.w = true; } P[q.n] = p; });
  }
  const wrong = X.qs.map((q, i) => [q, X.ans[i]]).filter(([, a]) => a !== 0);
  const n = X.qs.length, r = n - wrong.length, pct = Math.round(r / n * 100);
  $('cardP').innerHTML = `<p class="q">${r} von ${n} richtig (${pct} %)</p>
  ${saved ? '' : '<p class="alert">Das Ergebnis konnte nicht gespeichert werden. Bitte Verbindung prüfen.</p>'}
  <div class="track big"><div class="s" style="width:${pct}%"></div><div class="w" style="width:${100 - pct}%"></div></div>
  ${wrong.length ? '<h3>Deine Fehler</h3>' + wrong.map(([q, a]) => `<div class="kq"><h3><span class="nr">${q.n}</span> ${esc(q.q)}</h3><div class="good">✓ ${esc(q.a[0])}</div><div class="bad">✗ ${a != null ? esc(q.a[a]) : 'nicht beantwortet'}</div></div>`).join('') : '<p>Fehlerfrei – stark!</p>'}
  <div class="foot"><span></span><button class="btn" id="pagain">Neue Probeprüfung</button></div>`;
  X = null;
  exams = null;
}
$('cardP').addEventListener('click', e => {
  const id = e.target.id;
  if (id === 'pgo') {
    const c = +$('pcount').value; let src = shuffle(Q);
    if ($('pweak').checked) src.sort((a, b) => box(a.n) - box(b.n));
    const qs = shuffle(src.slice(0, c));
    X = { qs, ord: qs.map(() => shuffle([0, 1, 2, 3])), ans: qs.map(() => null), i: 0 };
    return drawP();
  }
  const b = e.target.closest('.opt'); if (b && X) { X.ans[X.i] = +b.dataset.k; return drawP(); }
  if (id === 'pn') { X.i++; drawP(); }
  if (id === 'pb') { X.i--; drawP(); }
  if (id === 'pf') {
    const open = X.ans.filter(v => v == null).length;
    if (open && !e.target.dataset.sure) { e.target.dataset.sure = 1; e.target.textContent = `${open} offen – trotzdem abgeben`; return; }
    endP(e.target);
  }
  if (id === 'pagain') startP();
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
      return `<div class="row"><span class="lbl">${d.toLocaleDateString('de-DE')} ${d.toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' })} <span class="hint">· ${e.correct} von ${e.total}</span></span><span class="pct">${pct} %</span><div class="track"><div class="s" style="width:${pct}%"></div><div class="w" style="width:${100 - pct}%"></div></div></div>`;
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
  if (v === 'pruefung' && !X && !$('cardP').innerHTML) startP();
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
  if (vis('pruefung') && X && /^[1-4]$/.test(e.key)) { X.ans[X.i] = X.ord[X.i][+e.key - 1]; drawP(); }
});

// ---------- Start ----------
(async () => {
  try {
    const d = await api('init');
    Q = d.questions; T = d.topics; P = d.progress || {}; CSRF = d.csrf;
  } catch (e) {
    $('loading').textContent = 'Die Fragen konnten nicht geladen werden. Bitte Seite neu laden.';
    return;
  }
  $('loading').remove();
  const opts = `<option value="-1">Alle Themenbereiche (${Q.length})</option>` + T.map(t => `<option value="${t.id}">${esc(t.name)} (${Q.filter(q => q.t === t.id).length})</option>`).join('');
  for (const id of ['topicU', 'topicK', 'topicC']) $(id).innerHTML = opts;
  nextU();
  const h = location.hash.slice(1);
  show(VIEWS.includes(h) ? h : 'ueben');
})();
}
