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
        <option value="all">Alle Fragen dieses Bereichs</option>
        <option value="weak">Nur noch nicht sichere</option>
        <option value="wrong">Nur zuletzt falsch beantwortete</option>
      </select>
    </div>
    <div class="card" id="cardU"></div>
    <p class="hint">Tasten: 1–4 wählen, Enter = weiter. Eine Frage gilt als sicher, wenn du sie dreimal hintereinander richtig beantwortet hast.</p>
  </section>

  <section id="v-karten" class="hide">
    <div class="bar"><select id="topicK" aria-label="Themenbereich"></select></div>
    <div class="card" id="cardK"></div>
    <p class="hint">Erst selbst überlegen, dann aufdecken. Leertaste = aufdecken, J = gewusst, N = nicht gewusst.</p>
  </section>

  <section id="v-pruefung" class="hide">
    <div class="card" id="cardP"></div>
  </section>

  <section id="v-stand" class="hide">
    <div class="stats" id="stats"></div>
    <h2>Nach Themenbereich</h2>
    <div class="legend"><span><i class="lg-s"></i>sicher</span><span><i class="lg-l"></i>im Lernen</span><span><i class="lg-w"></i>zuletzt falsch</span></div>
    <div class="rows" id="rows"></div>
    <h2>Letzte Probeprüfungen</h2>
    <div id="exams" class="exams"><p class="muted">Noch keine Probeprüfung abgelegt.</p></div>
  </section>

  <section id="v-katalog" class="hide">
    <div class="bar"><input type="search" id="search" placeholder="Suchen, z. B. QDM, Transponder, 7600 …"><select id="topicC" aria-label="Themenbereich"></select></div>
    <p class="hint" id="ccount"></p>
    <div id="list"></div>
  </section>
</main>
<script src="assets/queue.js?v=3"></script>
<script src="assets/app.js?v=3"></script>
<?php page_foot();
