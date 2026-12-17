<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
$user = require_login();
page_head('BZF Prüfungstrainer', $user);
?>
<div class="hero">
  <svg class="bg" viewBox="0 0 200 200" aria-hidden="true"><circle cx="100" cy="100" r="80" fill="none" stroke="#fff" stroke-width="4" stroke-dasharray="18 10"/><circle cx="100" cy="100" r="50" fill="none" stroke="#fff" stroke-width="2"/><path d="M100 20v160M20 100h160" stroke="#fff" stroke-width="2"/><path d="M100 70l22 40h-44z" fill="#fff"/></svg>
  <div class="wrap">
    <p class="lead">Hallo <?= h($user['display_name'] ?: $user['username']) ?>. Alle 261 Kenntnisfragen BZF I / BZF II, Antworten gemischt wie in der Prüfung.</p>
    <nav role="tablist" id="nav">
      <button role="tab" data-v="ueben" aria-selected="true">Üben</button>
      <button role="tab" data-v="karten">Karteikarten</button>
      <button role="tab" data-v="pruefung">Probeprüfung</button>
      <button role="tab" data-v="stand">Lernstand</button>
      <button role="tab" data-v="katalog">Katalog</button>
    </nav>
  </div>
</div>

<main class="wrap trainer">
  <p id="loading" class="muted">Fragen werden geladen …</p>
  <p id="sync" class="sync" aria-live="polite"></p>

  <section id="v-ueben" class="hide">
    <div class="bar">
      <select id="topicU" aria-label="Themenbereich"></select>
      <select id="filtU" aria-label="Auswahl">
        <option value="plan">Lernplan: fällige Wiederholungen und neue Fragen</option>
        <option value="adaptive">Adaptiv: alle Fragen, unsichere häufiger</option>
        <option value="random">Zufällig: alle Fragen gleich oft</option>
        <option value="run">Kompletter Durchlauf: jede Frage einmal</option>
        <option value="weak">Nur unsichere Fragen (Stufe 0–2)</option>
        <option value="wrong">Fehlertraining: zuletzt falsch beantwortet</option>
      </select>
    </div>
    <p class="plan" id="planU" aria-live="polite"></p>
    <div class="card" id="cardU"></div>
    <p class="hint">Tasten: 1–4 wählen, Enter = weiter. Jede richtige Antwort zur fälligen Zeit hebt eine Frage eine Stufe höher; danach kommt sie erst nach 10 Minuten, 1, 3, 7 und 14 Tagen wieder. Ab Stufe 3 gilt sie als sicher. Eine falsche Antwort setzt sie auf Stufe 0 zurück.</p>
  </section>

  <section id="v-karten" class="hide">
    <div class="bar"><select id="topicK" aria-label="Themenbereich"></select>
      <select id="filtK" aria-label="Auswahl">
        <option value="adaptive">Adaptiv: alle Fragen, unsichere häufiger</option>
        <option value="random">Zufällig: alle Fragen gleich oft</option>
        <option value="weak">Nur unsichere Fragen (Stufe 0–2)</option>
        <option value="wrong">Fehlertraining: zuletzt falsch beantwortet</option>
      </select></div>
    <div class="card" id="cardK"></div>
    <p class="hint">Erst selbst überlegen, dann aufdecken. Leertaste = aufdecken, J = gewusst, N = nicht gewusst.</p>
  </section>

  <section id="v-pruefung" class="hide">
    <div class="card" id="cardP"></div>
  </section>

  <section id="v-stand" class="hide">
    <div class="ready" id="ready"></div>
    <div class="stats" id="stats"></div>
    <h2>Nach Themenbereich</h2>
    <div class="legend"><span><i class="lg-s"></i>sicher</span><span><i class="lg-l"></i>im Lernen</span><span><i class="lg-w"></i>zuletzt falsch</span></div>
    <div class="rows" id="rows"></div>
    <h2>Wiederholungen der nächsten 7 Tage</h2>
    <div id="forecast" class="forecast"></div>
    <h2>Trefferquote nach Lernart</h2>
    <div id="modes" class="modes"></div>
    <h2>Häufigste Fehler</h2>
    <div id="topwrong"><p class="muted">Noch keine Fehler – oder noch nichts geübt.</p></div>
    <h2>Letzte Prüfungen</h2>
    <div id="exams" class="exams"><p class="muted">Noch keine Prüfung abgelegt.</p></div>
  </section>

  <section id="v-katalog" class="hide">
    <div class="bar"><input type="search" id="search" placeholder="Suchen, z. B. QDM, Transponder, 7600 …"><select id="topicC" aria-label="Themenbereich"></select></div>
    <p class="hint" id="ccount"></p>
    <div id="list"></div>
  </section>
</main>
<script src="assets/queue.js?v=4"></script>
<script src="assets/select.js?v=5"></script>
<script src="assets/app.js?v=5"></script>
<?php page_foot();
