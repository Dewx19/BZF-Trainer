"""
Browser-Tests (Playwright) für Offline-Warteschlange, mehrere Tabs, Neuladen und Prüfungsabgabe.

Läuft nach tests/run.php gegen dieselbe Instanz:
  BASE_URL=http://127.0.0.1:8000 ADMIN_USER=admin ADMIN_PW=Admin-Test-Passwort-1 python3 tests/browser_test.py
Benötigt: pip install playwright && python -m playwright install chromium
"""
import os, sys, json, asyncio
from playwright.async_api import async_playwright

BASE = os.environ.get('BASE_URL', 'http://127.0.0.1:8000').rstrip('/') + '/'
USER = os.environ.get('ADMIN_USER', 'admin')
PW = os.environ.get('ADMIN_PW', 'Admin-Test-Passwort-1')
fails = 0; count = 0

def ok(cond, name):
    global fails, count
    count += 1
    print(('  ✓ ' if cond else '  ✗ ') + name)
    if not cond: fails += 1

async def login(ctx):
    pg = await ctx.new_page()
    await pg.goto(BASE + 'login.php')
    await pg.fill('#username', USER); await pg.fill('#password', PW); await pg.click('button[type=submit]')
    await pg.wait_for_selector('#cardU .opt')
    return pg

async def server_progress(pg):
    return await pg.evaluate("fetch('api.php?a=progress').then(r => r.json())")

async def wait_synced(pg, timeout=15):
    """Wartet, bis keine Antworten mehr ausstehen (eigene Schleife: die CSP der App verbietet eval)."""
    for _ in range(int(timeout * 4)):
        if await pg.inner_text('#sync') == '' and await queue_len(pg) == 0: return True
        await pg.wait_for_timeout(250)
    return False

async def answer_first(pg, times=1):
    for _ in range(times):
        await pg.click('#cardU .opt >> nth=0'); await pg.click('#nxU')

async def queue_len(pg):
    return await pg.evaluate("""new Promise(res => { const r = indexedDB.open('bzf-trainer', 1);
      r.onsuccess = () => { const q = r.result.transaction('events').objectStore('events').count(); q.onsuccess = () => res(q.result); }; })""")

async def main():
    async with async_playwright() as p:
        b = await p.chromium.launch()
        errors = []

        print('\nOffline-Warteschlange und mehrere Tabs')
        ctx = await b.new_context()
        t1 = await login(ctx)
        t1.on('pageerror', lambda e: errors.append(str(e)))
        t2 = await ctx.new_page(); await t2.goto(BASE + 'app.php'); await t2.wait_for_selector('#cardU .opt')
        t2.on('pageerror', lambda e: errors.append(str(e)))
        before = await server_progress(t1)
        seen_before = sum(v['c'] for v in before['progress'].values())
        await ctx.set_offline(True)
        await answer_first(t1, 3)
        await answer_first(t2, 2)
        await answer_first(t1, 1)
        await t1.wait_for_timeout(400)
        ok(await queue_len(t1) == 6, 'sechs Offline-Antworten aus zwei Tabs liegen getrennt in IndexedDB (keine überschreibt die andere)')
        ok('noch nicht gespeichert' in (await t1.inner_text('#sync')), 'Hinweis „noch nicht gespeichert“ sichtbar')
        await t1.close(); await t2.close()       # Tabs schließen wie bei einem Browser-Neustart
        await ctx.set_offline(False)
        t3 = await ctx.new_page(); await t3.goto(BASE + 'app.php'); await t3.wait_for_selector('#cardU .opt')
        await wait_synced(t3)
        after = await server_progress(t3)
        seen_after = sum(v['c'] for v in after['progress'].values())
        ok(seen_after - seen_before == 6, 'nach Neustart online: alle 6 Antworten beim Server angekommen')
        ok(await queue_len(t3) == 0, 'Warteschlange danach leer')

        print('\nLernstand-Reset mit noch ausstehenden Antworten')
        await ctx.set_offline(True)
        await answer_first(t3, 4)
        await t3.wait_for_timeout(300)
        ctx2 = await b.new_context()                 # zweites Gerät
        d2 = await login(ctx2)
        await d2.goto(BASE + 'account.php')
        await d2.click('form:has(input[value=reset_progress]) button'); await d2.click('form:has(input[value=reset_progress]) button')
        await d2.wait_for_url('**/account.php?ok=reset')
        await ctx.set_offline(False)
        await t3.evaluate("window.dispatchEvent(new Event('online'))")
        await wait_synced(t3)
        await t3.wait_for_timeout(500)
        prog = await server_progress(d2)
        ok(prog['progress'] == {}, 'alte Offline-Antworten stellen den zurückgesetzten Lernstand nicht wieder her')
        await t3.reload(); await t3.wait_for_selector('#cardU .opt')
        ok(await t3.evaluate("document.querySelectorAll('.dots i.on').length") == 0, 'Gerät zeigt nach Neuladen den zurückgesetzten Lernstand')
        await ctx2.close()

        print('\nLernplan und Lernstand')
        plan = await t3.inner_text('#planU')
        ok(plan.startswith('Fällig:') and 'Neu:' in plan, 'Lernplan zeigt fällige und neue Fragen')
        neu_vorher = int(plan.split('Neu:')[1])
        await answer_first(t3, 1)
        neu_nachher = int((await t3.inner_text('#planU')).split('Neu:')[1])
        ok(neu_nachher == neu_vorher - 1, 'beantwortete neue Frage verlässt den Stapel „Neu“')
        await t3.click('#nav button[data-v=stand]')
        await t3.wait_for_selector('.ready-head strong')
        ok('rüfungsreif' in await t3.inner_text('.ready-head') or 'Fast' in await t3.inner_text('.ready-head'), 'Prüfungsbereitschaft wird angezeigt')
        ok(await t3.locator('.ci').count() == 3, 'drei Kriterien zur Prüfungsbereitschaft')
        ok(await t3.locator('.fc').count() == 7, 'Vorschau der Wiederholungen für 7 Tage')
        ok('Karteikarten' in await t3.inner_text('#modes'), 'Trefferquote getrennt nach Lernart')
        await t3.click('#nav button[data-v=katalog]')
        await t3.fill('#search', '#1'); await t3.wait_for_timeout(200)
        ok(await t3.locator('#list .kq').count() == 1, 'Suche „#1“ findet genau Frage 1')

        print('\nKompletter Durchlauf und gemerkte Auswahl')
        await t3.click('#nav button[data-v=ueben]')
        await t3.select_option('#filtU', 'run')
        ok((await t3.inner_text('#planU')).startswith('Durchlauf: 1 von 261'), 'Durchlauf startet bei 1 von 261')
        shown = []
        for _ in range(3):
            shown.append(await t3.inner_text('#cardU .nr')); await answer_first(t3, 1)
        cur = await t3.inner_text('#cardU .nr')
        await t3.reload(); await t3.wait_for_selector('#cardU .opt')
        ok(await t3.input_value('#filtU') == 'run', 'gewählter Modus bleibt nach Neuladen erhalten')
        ok((await t3.inner_text('#planU')).startswith('Durchlauf: 4 von 261') and await t3.inner_text('#cardU .nr') == cur,
           'Durchlauf setzt nach Neuladen an derselben Frage fort')
        ok(len(set(shown + [cur])) == 4, 'keine Frage doppelt im Durchlauf')
        await t3.select_option('#filtU', 'plan')
        await t3.click('#nav button[data-v=karten]')
        ok(await t3.locator('#filtK option').count() == 4, 'Karteikarten mit eigener Modus-Auswahl')

        print('\nPrüfung: Neuladen während der Abgabe')
        exams_before = len((await t3.evaluate("fetch('api.php?a=exams').then(r => r.json())"))['exams'])
        await t3.click('#nav button[data-v=pruefung]'); await t3.click('#pgo')
        for _ in range(5):
            await t3.click('#cardP .opt >> nth=0'); await t3.click('#pn')
        # Abgabe starten, Server-Antwort aber nie ankommen lassen; dann neu laden
        await t3.route('**/api.php?a=exam', lambda route: None)
        await t3.click('#pf'); await t3.click('#pf')
        await t3.wait_for_selector('text=Prüfung wird gespeichert')
        state = await t3.evaluate("JSON.parse(localStorage.getItem(Object.keys(localStorage).find(k => k.startsWith('bzf-exam-')))).state")
        ok(state == 'submitting', 'Zustand „submitting“ ist im Browser gespeichert')
        snap = await t3.evaluate("localStorage.getItem(Object.keys(localStorage).find(k => k.startsWith('bzf-exam-')))")
        await t3.close()   # Browser/Tab wird während der Abgabe geschlossen
        t4 = await ctx.new_page(); await t4.goto(BASE + 'app.php')
        await t4.wait_for_selector('#cardP .q >> text=von', timeout=15000)
        res_text = await t4.inner_text('#cardP .q')
        exams_after = (await t4.evaluate("fetch('api.php?a=exams').then(r => r.json())"))['exams']
        ok(len(exams_after) == exams_before + 1, 'nach Neuladen wurde genau dieselbe Prüfung einmal gespeichert')
        expected = sum(1 for a in json.loads(snap)['ans'] if a == 0)
        ok(exams_after[0]['correct'] == expected and res_text.startswith(f'{expected} von'), 'Ergebnis entspricht dem gespeicherten Stand vor dem Neuladen')
        ok(await t4.evaluate("Object.keys(localStorage).some(k => k.startsWith('bzf-exam-'))") is False, 'Prüfungszustand danach aufgeräumt')

        print('\nPrüfungssimulation')
        await t4.click('#pagain'); await t4.click('#pOff')
        ok(await t4.locator('.grid .g').count() == 100, '100 Fragen in der Übersicht')
        ok((await t4.inner_text('#ptime')).startswith('60') or (await t4.inner_text('#ptime')).startswith('59'), 'Timer startet bei 60 Minuten')
        await t4.click('#cardP .opt >> nth=0'); await t4.click('#pmark')
        await t4.reload(); await t4.wait_for_selector('#ptime')
        ok(await t4.locator('.grid .g.a').count() == 1 and await t4.locator('.grid .g.m').count() == 1, 'Antwort und Markierung überstehen Neuladen')
        # Zeit ablaufen lassen: Frist in die Vergangenheit setzen und neu laden → automatische Abgabe
        await t4.evaluate("""(() => { const k = Object.keys(localStorage).find(k => k.startsWith('bzf-exam-'));
            const x = JSON.parse(localStorage.getItem(k)); x.deadline = Date.now() - 1000; localStorage.setItem(k, JSON.stringify(x)); })()""")
        await t4.reload()
        await t4.wait_for_selector('.verdict', timeout=15000)
        ok('Zeit ist abgelaufen' in await t4.inner_text('#cardP') and 'Nicht bestanden' in await t4.inner_text('.verdict'), 'Zeitablauf gibt automatisch ab, unbeantwortet zählt falsch')

        ok(errors == [], 'keine JavaScript-Fehler' + ('' if not errors else ': ' + '; '.join(errors)))
        await b.close()

    print(f"\n{'FEHLGESCHLAGEN: %d von %d Browser-Tests' % (fails, count) if fails else 'Alle %d Browser-Tests bestanden' % count}")
    sys.exit(1 if fails else 0)

asyncio.run(main())
