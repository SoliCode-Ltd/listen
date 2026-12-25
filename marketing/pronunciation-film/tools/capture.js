// Desktop screens for the film (light theme, a paying member, 1440x900): the studio page as the viewer sees it,
// and the «النطق» dialog step by step, each with the boxes of what the film points at (CSS px).
//   pass "page": the viewport at 3x, with boxes relative to the viewport.   pass "dialog": the dialog alone at 4x.
const { chromium } = require('playwright');
const fs = require('fs');
const OUT = __dirname + '/../nutq/assets/desk/';
const SENTENCE = 'رفع محمد علم بلاده عاليا';
const SENTENCE2 = 'حضر عمر الاجتماع';
// The owner's own layout: a 1536-wide window (their 1920 screen at 125%), 16:9 so the page fills the film's frame.
const VW = +(process.env.FILM_VW || 1536), VH = +(process.env.FILM_VH || 864);
const BASE_URL = process.env.FILM_BASE;   // a copy of the site with the studio open to the account below
const LOGIN = process.env.FILM_LOGIN, PASSWORD = process.env.FILM_PASSWORD;   // a test account on a paid plan, never a member's
if (!BASE_URL || !LOGIN || !PASSWORD) { console.error('Set FILM_BASE, FILM_LOGIN and FILM_PASSWORD.'); process.exit(1); }
async function open(b, dpr) {
  const ctx = await b.newContext({ viewport: { width: VW, height: VH }, deviceScaleFactor: dpr, colorScheme: 'light' });
  await ctx.addInitScript(() => { try { localStorage.setItem('listen_theme', 'light'); localStorage.setItem('listen:pron-example', 'closed'); } catch (e) {} });
  const p = await ctx.newPage();
  await p.goto(BASE_URL + '/en/login'); await p.fill('#email', LOGIN); await p.fill('#password', PASSWORD);
  await Promise.all([p.waitForNavigation(), p.click('.submit-btn')]);
  await p.goto(BASE_URL + '/ar/dashboard'); await p.click('a[href="#generateVoiceSection"]:visible').catch(() => {});
  await p.waitForSelector('#contentTextarea', { state: 'visible' }); await p.fill('#contentTextarea', SENTENCE); await p.waitForTimeout(400);
  // The toolbar and the text a little above the middle of the window.
  // As in the owner's own screenshot: the "read my text as is" row just under the header, the generate button in view.
  await p.evaluate(() => { const k = document.querySelector('.vs-keepwords').getBoundingClientRect(); window.scrollBy(0, k.top - 96); document.querySelector('#contentTextarea').blur(); });
  await p.waitForTimeout(500);
  return { ctx, p };
}
const rel = `(q, o) => [+(q.left - o.left).toFixed(1), +(q.top - o.top).toFixed(1), +q.width.toFixed(1), +q.height.toFixed(1)]`;
(async () => {
  const b = await chromium.launch(); const meta = { vw: VW, vh: VH, sentence: SENTENCE, shots: {} };
  // ---------------------------------------------------------------- the page
  { const { ctx, p } = await open(b, 5760 / VW);
    meta.page = await p.evaluate(([sentence, relSrc]) => { const rel = eval(relSrc); const O = { left: 0, top: 0 };
      const ta = document.querySelector('#contentTextarea'); const cs = getComputedStyle(ta); const r = ta.getBoundingClientRect(); const m = document.createElement('div');
      for (const k of ['fontFamily', 'fontSize', 'fontWeight', 'lineHeight', 'letterSpacing', 'wordSpacing', 'paddingTop', 'paddingRight', 'paddingBottom', 'paddingLeft', 'borderTopWidth', 'borderRightWidth', 'borderLeftWidth', 'borderBottomWidth', 'direction', 'textAlign', 'boxSizing', 'fontFeatureSettings', 'fontKerning']) m.style[k] = cs[k];
      Object.assign(m.style, { position: 'fixed', left: r.left + 'px', top: r.top + 'px', width: r.width + 'px', borderStyle: 'solid', borderColor: 'transparent', visibility: 'hidden', whiteSpace: 'pre-wrap' });
      m.innerHTML = sentence.split(' ').map((w) => '<span>' + w + '</span>').join(' '); document.body.appendChild(m);
      const words = [...m.querySelectorAll('span')].map((s) => [...rel(s.getBoundingClientRect(), O), s.textContent]); m.remove();
      const one = (sel) => { const e = document.querySelector(sel); return e ? rel(e.getBoundingClientRect(), O) : null; };
      let card = ta; const btn = document.querySelector('.vs-tb-pron button'); while (card && !card.contains(btn)) card = card.parentElement;
      const gen = [...document.querySelectorAll('button')].filter((x) => /توليد الصوت/.test(x.textContent) && x.getBoundingClientRect().width > 0)[0];
      return { generate: gen ? rel(gen.getBoundingClientRect(), O) : null, header: one('header'), pron: one('.vs-tb-pron button'), text: one('#contentTextarea'), toolbar: one('.vs-toolbar'), card: rel(card.getBoundingClientRect(), O), words, textFont: [cs.fontSize, cs.lineHeight, cs.fontWeight, cs.color],
        chips: [...document.querySelectorAll('.vs-toolbar .vs-tb-item')].map((e) => [...rel(e.getBoundingClientRect(), O), e.textContent.trim().slice(0, 20)]), bg: getComputedStyle(document.body).backgroundColor, scrollY: window.scrollY }; }, [SENTENCE, rel]);
    await p.screenshot({ path: OUT + 'page.png' });
    await p.click('.vs-tb-pron button'); await p.waitForSelector('.vs-pron:not([hidden]) .vs-modal-dialog'); await p.waitForTimeout(900);
    // Leave nothing saved from an earlier run.
    for (let i = 0; i < 6; i++) { const had = await p.evaluate(() => { const d = document.querySelector('.vs-pron-row [data-delete]'); if (d) { d.click(); return true; } return false; }); if (!had) break; await p.waitForTimeout(700); }
    meta.dialog = await p.evaluate((relSrc) => { const rel = eval(relSrc); const d = document.querySelector('.vs-pron .vs-modal-dialog'); const bd = document.querySelector('.vs-pron .vs-modal-backdrop'); const cd = getComputedStyle(d); const cb = bd ? getComputedStyle(bd) : {};
      return { box: rel(d.getBoundingClientRect(), { left: 0, top: 0 }), radius: cd.borderRadius, shadow: cd.boxShadow, bg: cd.backgroundColor, border: cd.border, backdrop: cb.backgroundColor, backdropFilter: cb.backdropFilter || cb.webkitBackdropFilter, anim: cd.animationName + ' ' + cd.animationDuration }; }, rel);
    await p.screenshot({ path: OUT + 'page-with-dialog.png' });
    await ctx.close(); }
  // ---------------------------------------------------------------- the dialog, step by step
  { const { ctx, p } = await open(b, 4); const errs = []; p.on('pageerror', (e) => errs.push(e.message.slice(0, 120)));
    const dlg = '.vs-pron .vs-modal-dialog';
    const snap = async (name, map) => { await (await p.$(dlg)).screenshot({ path: OUT + name + '.png', omitBackground: false });
      meta.shots[name] = await p.evaluate(([dlg, map, relSrc]) => { const rel = eval(relSrc); const o = document.querySelector(dlg).getBoundingClientRect(); const out = { _size: [o.width, o.height] };
        for (const [k, sel] of Object.entries(map)) out[k] = [...document.querySelectorAll(sel)].filter((e) => e.getBoundingClientRect().width > 0).map((e) => [...rel(e.getBoundingClientRect(), o), (e.textContent || '').trim().slice(0, 24)]); return out; }, [dlg, map, rel]); };
    await p.click('.vs-tb-pron button'); await p.waitForSelector('.vs-pron:not([hidden]) .vs-modal-dialog'); await p.waitForTimeout(900);
    await snap('pick', { title: '.vs-pron-head h2', q: '#vsPronPickQ', words: '.vs-pron-pick button', other: '.vs-pron-other', tabs: '.vs-pron-tabs button' });
    await p.locator('.vs-pron-pick button', { hasText: /^علم$/ }).first().click(); await p.waitForTimeout(700);
    const wordMap = { q: '.vs-pron-view:not([hidden]) .vs-pron-q', to: '.vs-pron-to', letters: '.vs-pron-letter', marks: '.vs-pron-mark', save: '.vs-pron-save', note: '.vs-pron-save-note', tabs: '.vs-pron-tabs button' };
    await p.mouse.move(5, 5); await snap('w0', wordMap);
    await p.locator('.vs-pron-letter').nth(0).click(); await p.mouse.move(5, 5); await p.waitForTimeout(350); await snap('w1', wordMap);
    await p.locator('.vs-pron-mark[data-mark="\u064E"]').click(); await p.mouse.move(5, 5); await p.waitForTimeout(350); await snap('w2', wordMap);
    await p.locator('.vs-pron-letter').nth(1).click(); await p.mouse.move(5, 5); await p.waitForTimeout(350); await snap('w3', wordMap);
    await p.locator('.vs-pron-mark[data-mark="\u064E"]').click(); await p.mouse.move(5, 5); await p.waitForTimeout(350); await snap('w4', wordMap);
    meta.markedAs = await p.evaluate(() => (document.querySelector('.vs-pron-to') || {}).textContent);
    await p.click('.vs-pron-save'); await p.mouse.move(5, 5); await p.waitForTimeout(1100);
    await snap('saved', { tabs: '.vs-pron-tabs button', row: '.vs-pron-row', word: '.vs-pron-row .vs-pron-word', spoken: '.vs-pron-row .vs-pron-spoken', tag: '.vs-pron-row .vs-pron-tag' });
    meta.rows = await p.$$eval('.vs-pron-row', (r) => r.map((x) => x.textContent.trim().slice(0, 30)));
    // ---- example two (Arabic, a name): the first saved word stays, as it would for a member
    await p.click('.vs-pron .vs-modal-close, .vs-pron [data-close], .vs-pron-head button:last-child').catch(() => {}); await p.keyboard.press('Escape').catch(() => {}); await p.waitForTimeout(600);
    meta.closed = await p.evaluate(() => { const m = document.querySelector('.vs-pron'); return !m || m.hidden; });
    await p.fill('#contentTextarea', SENTENCE2); await p.waitForTimeout(500); await p.evaluate(() => document.querySelector('#contentTextarea').blur());
    meta.sentence2 = SENTENCE2;
    await p.click('.vs-tb-pron button'); await p.waitForSelector('.vs-pron:not([hidden]) .vs-modal-dialog'); await p.waitForTimeout(900);
    await p.locator('.vs-pron-tabs button').first().click().catch(() => {}); await p.waitForTimeout(500);
    await p.mouse.move(5, 5); await snap('pick2', { title: '.vs-pron-head h2', q: '#vsPronPickQ', words: '.vs-pron-pick button', other: '.vs-pron-other', tabs: '.vs-pron-tabs button' });
    await p.locator('.vs-pron-pick button', { hasText: /^عمر$/ }).first().click(); await p.waitForTimeout(700);
    await p.mouse.move(5, 5); await snap('x0', wordMap);
    await p.locator('.vs-pron-letter').nth(0).click(); await p.mouse.move(5, 5); await p.waitForTimeout(350); await snap('x1', wordMap);
    await p.locator('.vs-pron-mark[data-mark="\u064F"]').click(); await p.mouse.move(5, 5); await p.waitForTimeout(350); await snap('x2', wordMap);
    await p.locator('.vs-pron-letter').nth(1).click(); await p.mouse.move(5, 5); await p.waitForTimeout(350); await snap('x3', wordMap);
    await p.locator('.vs-pron-mark[data-mark="\u064E"]').click(); await p.mouse.move(5, 5); await p.waitForTimeout(350); await snap('x4', wordMap);
    meta.said2 = await p.evaluate(() => (document.querySelector('.vs-pron-to') || {}).textContent);
    await p.click('.vs-pron-save'); await p.mouse.move(5, 5); await p.waitForTimeout(1100);
    await snap('saved2', { tabs: '.vs-pron-tabs button', row: '.vs-pron-row', word: '.vs-pron-row .vs-pron-word', spoken: '.vs-pron-row .vs-pron-spoken', tag: '.vs-pron-row .vs-pron-tag' });
    meta.rows2 = await p.$$eval('.vs-pron-row', (r) => r.map((x) => x.textContent.trim().slice(0, 30)));
    // leave nothing saved
    for (let i = 0; i < 4; i++) { const had = await p.evaluate(() => { const d = document.querySelector('.vs-pron-row:not(.is-undo) [data-delete]'); if (d) { d.click(); return true; } return false; }); if (!had) break; await p.waitForTimeout(7200); }
    meta.left = await p.$$eval('.vs-pron-row:not(.is-undo)', (r) => r.length);
    meta.errors = errs; await ctx.close(); }
  fs.writeFileSync(OUT + 'desk.json', JSON.stringify(meta, null, 1));
  console.log(JSON.stringify({ dialog: meta.dialog.box, markedAs: meta.markedAs, rows: meta.rows, closed: meta.closed, said2: meta.said2, rows2: meta.rows2, left: meta.left, pick2: meta.shots.pick2 && meta.shots.pick2.words, x4to: meta.shots.x4 && meta.shots.x4.to, x0marks: meta.shots.x0 && meta.shots.x0.marks.map((m) => m[4]), saved2: meta.shots.saved2, errors: meta.errors }));
  await b.close();
})().catch((e) => { console.error('ERROR', e.message); process.exit(1); });
