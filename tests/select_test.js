// Tests der Fragenauswahl (site/assets/select.js) mit Node, ohne Bibliotheken:  node tests/select_test.js
'use strict';
require('../site/assets/select.js');
const S = globalThis.BzfSelect;

let fails = 0, count = 0;
const ok = (cond, name) => { count++; console.log((cond ? '  ✓ ' : '  ✗ ') + name); if (!cond) fails++; };
const section = s => console.log('\n' + s);
// Reproduzierbarer Zufall (mulberry32)
const seeded = seed => () => { seed |= 0; seed = seed + 0x6D2B79F5 | 0; let t = Math.imul(seed ^ seed >>> 15, 1 | seed); t = t + Math.imul(t ^ t >>> 7, 61 | t) ^ t; return ((t ^ t >>> 14) >>> 0) / 4294967296; };

// Beispiel-Lernstand aus dem Audit: Stufe 0–5 mit 15/20/40/80/60/46 Fragen
const ALL = Array.from({ length: 261 }, (_, i) => i + 1);
const dist = [15, 20, 40, 80, 60, 46];
const BOX = {}; { let n = 1; dist.forEach((c, b) => { for (let i = 0; i < c; i++) BOX[n++] = b; }); }
const st = (over = {}) => Object.assign({ box: n => BOX[n], seen: () => true, wrong: n => BOX[n] === 0, due: () => true }, over);

section('Adaptive Auswahl (gewichtet)');
{
  const rnd = seeded(1), hits = {}, perBox = [0, 0, 0, 0, 0, 0], N = 300000;
  for (let i = 0; i < N; i++) { const n = S.next('adaptive', ALL, st(), [], rnd); hits[n] = (hits[n] || 0) + 1; perBox[BOX[n]]++; }
  ok(Object.keys(hits).length === 261, 'alle 261 Fragen können gezogen werden (vorher nur 35 im Audit-Beispiel)');
  const total = dist.reduce((s, c, b) => s + c * (6 - b), 0); // 756
  const expected = dist.map((c, b) => c * (6 - b) / total);
  const maxDev = Math.max(...perBox.map((h, b) => Math.abs(h / N - expected[b])));
  ok(maxDev < 0.01, `Anteile je Stufe wie erwartet (Stufe 3: ${(perBox[3] / N * 100).toFixed(1)} % ≈ ${(expected[3] * 100).toFixed(1)} %)`);
  const r0 = hits[1] / N, r5 = hits[261] / N;
  ok(Math.abs(r0 / r5 - 6) < 0.8, `Frage auf Stufe 0 etwa sechsmal so oft wie auf Stufe 5 (${(r0 / r5).toFixed(2)}×)`);
}

section('Zufällige Auswahl (gleichmäßig)');
{
  const rnd = seeded(2), hits = {}, N = 261 * 1000;
  for (let i = 0; i < N; i++) { const n = S.next('random', ALL, st(), [], rnd); hits[n] = (hits[n] || 0) + 1; }
  const vals = Object.values(hits);
  ok(vals.length === 261 && Math.min(...vals) > 850 && Math.max(...vals) < 1150, 'jede Frage etwa gleich oft (±15 %), unabhängig von der Stufe');
}

section('Wiederholungsschutz');
{
  const rnd = seeded(3), recent = []; let repeat = 0;
  for (let i = 0; i < 5000; i++) {
    const n = S.next('adaptive', ALL, st(), recent, rnd);
    if (recent.slice(-S.COOLDOWN).includes(n)) repeat++;
    recent.push(n); if (recent.length > 40) recent.shift();
  }
  ok(S.COOLDOWN === 20 && repeat === 0, 'keine Frage kommt innerhalb der letzten 20 wieder');
  const small = [1, 2, 3, 4, 5], rec = [1, 2, 3, 4];
  ok(S.next('adaptive', small, st(), rec, seeded(4)) === 5, 'kleiner Pool: alle außer der einen noch nicht gezeigten gesperrt');
  ok(S.next('adaptive', [7], st(), [7], seeded(5)) === 7, 'Pool mit einer Frage: diese Frage trotz Sperre');
}

section('Unsichere Fragen und Fehlertraining');
{
  const rnd = seeded(6), seenW = new Set(), seenF = new Set();
  for (let i = 0; i < 20000; i++) { seenW.add(S.next('weak', ALL, st(), [], rnd)); seenF.add(S.next('wrong', ALL, st(), [], rnd)); }
  ok([...seenW].every(n => BOX[n] <= 2) && seenW.size === 75, 'nur Stufe 0–2, alle 75 davon erreichbar');
  ok([...seenF].every(n => BOX[n] === 0) && seenF.size === 15, 'Fehlertraining: nur zuletzt falsche, alle 15 erreichbar');
  ok(S.next('wrong', ALL, st({ wrong: () => false }), [], rnd) === null, 'ohne Fehler: keine Frage');
}

section('Lernplan');
{
  const rnd = seeded(7);
  const plan = st({ seen: n => n <= 200, due: n => n <= 50 }); // 50 fällig, 61 neu, 150 nicht fällig
  let neu = 0, due = 0, other = 0; const N = 40000;
  for (let i = 0; i < N; i++) { const n = S.next('plan', ALL, plan, [], rnd); if (n > 200) neu++; else if (n <= 50) due++; else other++; }
  ok(other === 0, 'nicht fällige Fragen kommen im Lernplan nicht');
  ok(Math.abs(neu / N - 0.25) < 0.01, `neue Fragen mischen sich ein, auch wenn viele fällig sind (${(neu / N * 100).toFixed(1)} %)`);
  const onlyNew = st({ seen: n => n <= 200, due: () => false });
  ok(S.next('plan', ALL, onlyNew, [], rnd) > 200, 'nichts fällig: neue Fragen');
  ok(S.next('plan', ALL, st({ due: () => false }), [], rnd) === null, 'nichts fällig und nichts neu: Pause');
  const hits = new Set(); for (let i = 0; i < 20000; i++) hits.add(S.next('plan', ALL, st({ due: n => n <= 50 }), [], rnd));
  ok(hits.size === 50, 'alle fälligen Fragen sind erreichbar, nicht nur die ersten fünf');
}

section('Durchlauf (Mischen)');
{
  const order = S.shuffle(ALL, seeded(8));
  ok(order.length === 261 && new Set(order).size === 261 && order.every(n => n >= 1 && n <= 261), 'jede Frage genau einmal');
  ok(order.some((n, i) => n !== i + 1), 'Reihenfolge ist gemischt');
  ok(ALL[0] === 1 && ALL[260] === 261, 'Originalliste unverändert');
}

console.log('\n' + (fails ? `FEHLGESCHLAGEN: ${fails} von ${count} Auswahl-Tests` : `Alle ${count} Auswahl-Tests bestanden`));
process.exit(fails ? 1 : 0);
