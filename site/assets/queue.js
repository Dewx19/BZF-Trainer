'use strict';
// Dauerhafte Warteschlange für noch nicht übertragene Antworten.
// Jede Antwort ist ein eigener Datensatz in IndexedDB (Schlüssel = Event-ID). Dadurch überschreiben sich
// mehrere Tabs nicht gegenseitig, und die Antworten überstehen Neuladen und Browser-Neustart.
// Ist IndexedDB nicht verfügbar (z. B. privater Modus mancher Browser), bleibt die Warteschlange nur im
// Arbeitsspeicher – app.js zeigt dann eine Warnung und warnt vor dem Schließen des Tabs.
window.BzfQueue = (() => {
  const DB = 'bzf-trainer', STORE = 'events';
  let dbp = null, memory = null; // memory: Map, wenn IndexedDB nicht nutzbar ist

  const req = r => new Promise((ok, fail) => { r.onsuccess = () => ok(r.result); r.onerror = () => fail(r.error); });
  const tx = (db, mode, fn) => new Promise((ok, fail) => {
    const t = db.transaction(STORE, mode), res = fn(t.objectStore(STORE));
    t.oncomplete = () => ok(res); t.onerror = () => fail(t.error); t.onabort = () => fail(t.error);
  });

  function open() {
    if (dbp) return dbp;
    dbp = new Promise((ok, fail) => {
      if (!('indexedDB' in window)) return fail(new Error('no indexedDB'));
      const r = indexedDB.open(DB, 1);
      r.onupgradeneeded = () => r.result.createObjectStore(STORE, { keyPath: 'id' }).createIndex('uid', 'uid');
      r.onsuccess = () => ok(r.result);
      r.onerror = () => fail(r.error);
      r.onblocked = () => fail(new Error('blocked'));
    });
    return dbp;
  }

  return {
    /** true = dauerhaft gespeichert, false = nur im Arbeitsspeicher */
    async init() {
      try { await open(); return true; } catch (e) { memory = new Map(); return false; }
    },
    get durable() { return memory === null; },
    async add(ev) {
      if (memory) { memory.set(ev.id, ev); return false; }
      try { await tx(await open(), 'readwrite', s => s.put(ev)); return true; }
      catch (e) { memory = memory || new Map(); memory.set(ev.id, ev); return false; } // z. B. Speicher voll
    },
    async all(uid) {
      const mem = memory ? [...memory.values()].filter(e => e.uid === uid) : [];
      if (memory && !dbp) return mem;
      try {
        const db = await open();
        const rows = await tx(db, 'readonly', s => req(s.index('uid').getAll(uid)));
        return (await rows).concat(mem).sort((a, b) => a.t - b.t);
      } catch (e) { return mem; }
    },
    async remove(ids) {
      if (!ids.length) return;
      if (memory) ids.forEach(id => memory.delete(id));
      try { const db = await open(); await tx(db, 'readwrite', s => ids.forEach(id => s.delete(id))); } catch (e) {}
    },
    memoryCount(uid) { return memory ? [...memory.values()].filter(e => e.uid === uid).length : 0; },
  };
})();
