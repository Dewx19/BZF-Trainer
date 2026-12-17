'use strict';
// Auswahl der nächsten Frage. Reine Funktionen ohne DOM, damit sie in tests/select_test.js geprüft werden können.
// Jede Funktion bekommt die Kandidaten als Liste von Fragennummern und den Lernstand über Rückruffunktionen.
(function (root) {
  const COOLDOWN = 20; // so viele zuletzt gezeigte Fragen werden (wenn möglich) nicht wiederholt

  /** Gewicht für die adaptive Auswahl: Stufe 0 → 6, Stufe 5 → 1. Keine Frage hat Gewicht 0. */
  const weight = b => Math.max(1, 6 - b);

  function weighted(ns, boxOf, rnd) {
    if (!ns.length) return null;
    const w = ns.map(n => weight(boxOf(n)));
    let r = rnd() * w.reduce((a, b) => a + b, 0);
    for (let i = 0; i < ns.length; i++) { r -= w[i]; if (r < 0) return ns[i]; }
    return ns[ns.length - 1];
  }

  const uniform = (ns, rnd) => ns.length ? ns[Math.floor(rnd() * ns.length)] : null;

  /** Zuletzt gezeigte Fragen ausblenden – außer es bliebe dann nichts übrig. */
  function fresh(ns, recent) {
    const lim = Math.min(COOLDOWN, ns.length - 1);
    if (lim <= 0) return ns;
    const block = new Set(recent.slice(-lim));
    const rest = ns.filter(n => !block.has(n));
    return rest.length ? rest : ns;
  }

  function shuffle(ns, rnd) {
    const a = ns.slice();
    for (let i = a.length - 1; i > 0; i--) { const j = Math.floor(rnd() * (i + 1)); [a[i], a[j]] = [a[j], a[i]]; }
    return a;
  }

  /**
   * Nächste Frage.
   * mode: 'adaptive' (gewichtet nach Stufe), 'random' (gleichmäßig), 'weak' (nur Stufe 0–2, gewichtet),
   *       'wrong' (nur zuletzt falsch), 'plan' (fällige Wiederholungen + neue Fragen)
   * st:   { box(n), seen(n), wrong(n), due(n) }
   */
  function next(mode, ns, st, recent, rnd = Math.random) {
    let pool = ns;
    if (mode === 'weak') pool = ns.filter(n => st.box(n) < 3);
    if (mode === 'wrong') pool = ns.filter(n => st.wrong(n));
    if (mode === 'plan') {
      const due = ns.filter(n => st.seen(n) && st.due(n)), neu = ns.filter(n => !st.seen(n));
      // Fällige Wiederholungen haben Vorrang, aber neue Fragen kommen regelmäßig dazu (jede vierte im Mittel),
      // damit viele Fehler nicht alles Neue blockieren. Unter den fälligen: gewichtet nach Stufe.
      const takeNew = neu.length && (!due.length || rnd() < 0.25);
      if (takeNew) return uniform(fresh(neu, recent), rnd);
      if (due.length) return weighted(fresh(due, recent), st.box, rnd);
      return null;
    }
    if (!pool.length) return null;
    const cand = fresh(pool, recent);
    return mode === 'random' ? uniform(cand, rnd) : weighted(cand, st.box, rnd);
  }

  root.BzfSelect = { COOLDOWN, weight, weighted, uniform, fresh, shuffle, next };
})(typeof window !== 'undefined' ? window : globalThis);
