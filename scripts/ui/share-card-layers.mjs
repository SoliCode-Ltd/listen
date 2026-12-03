// The fixed layers of a shared voice's link card (App\Support\ShareCard puts them together on the
// server with the voice's portrait and length): public/images/share/*.png and layout.json.
// The server has no font for Arabic letters, so the picture holds no words: the logo is a picture,
// and the length is drawn from the digit pictures made here.
//
// Run again after changing the look:  node scripts/ui/share-card-layers.mjs
// (Playwright with its Chromium, as the repo's other picture scripts; fonts from Google Fonts.)
import { chromium } from 'playwright';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const OUT = path.join(ROOT, 'public/images/share');
fs.mkdirSync(path.join(OUT, 'digits'), { recursive: true });
const data = (file, type) => 'data:' + type + ';base64,' + fs.readFileSync(path.join(ROOT, 'public/images', file)).toString('base64');
const FONT = "'Montserrat', system-ui, sans-serif";
const HEAD = '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Montserrat:wght@700&display=block"><style>*{box-sizing:border-box}html,body{margin:0;background:transparent}</style>';

const W = 1200, H = 630, CX = 600, CY = 315;
const FACE_R = 155;             // the portrait's circle, inside a 10px white ring and a 9px violet one
const PLAY = { size: 132, x: CX + 95, y: CY + 85, pad: 44 };
const LOGO = { x: 56, y: 48, h: 58 };
const PILL = { right: 56, y: 50, font: 40 };

const bars = () => {
  const hs = [58, 92, 140, 104, 176, 122, 200, 150, 96, 168, 118, 74, 132, 88, 52, 70, 40];
  return hs.map((v, i) => `<i style="height:${v}px;opacity:${(1 - i / hs.length * 0.85).toFixed(2)}"></i>`).join('');
};
const node = (a, r) => `<span class="node" style="left:${CX - 8 + Math.cos(a) * r}px;top:${CY - 8 + Math.sin(a) * r}px"></span>`;

// The background: glow, circles, bars and the portrait's rings; for the orb, the orb itself in the middle.
const background = (orb) => `${HEAD}<style>
  .c { position: relative; width: ${W}px; height: ${H}px; overflow: hidden; font-family: ${FONT};
    background: radial-gradient(520px 520px at 50% 50%, rgba(118,89,250,.62), rgba(118,89,250,.12) 55%, transparent 75%), radial-gradient(900px 500px at 50% 120%, #2a1a6e, transparent 70%), #0c0a16; }
  .ring { position: absolute; left: 50%; top: 50%; border-radius: 50%; transform: translate(-50%, -50%); }
  .r1 { width: 430px; height: 430px; border: 2px solid rgba(169,156,255,.34); }
  .r2 { width: 560px; height: 560px; border: 2px dashed rgba(169,156,255,.18); }
  .r3 { width: 700px; height: 700px; border: 2px dashed rgba(169,156,255,.18); opacity: .7; }
  .node { position: absolute; width: 16px; height: 16px; border-radius: 50%; background: #A99CFF; box-shadow: 0 0 0 6px rgba(169,156,255,.18); }
  .face { position: absolute; left: 50%; top: 50%; width: ${2 * FACE_R + 20}px; height: ${2 * FACE_R + 20}px; margin: ${-(FACE_R + 10)}px 0 0 ${-(FACE_R + 10)}px; border-radius: 50%;
    border: 10px solid #fff; background: #2A2160; box-shadow: 0 0 0 9px #7659FA, 0 0 90px 20px rgba(118,89,250,.75), 0 24px 60px rgba(20,10,60,.35); }
  .orb { display: grid; place-items: center; border: 0; background: radial-gradient(circle at 34% 28%, #efe9ff 0%, #b7a6ff 18%, #8a6eff 42%, #6343f0 70%, #3f1fc4 100%); }
  .bars { position: absolute; top: 50%; display: flex; align-items: center; gap: 11px; transform: translateY(-50%); }
  .bars i { display: block; width: 13px; border-radius: 7px; background: linear-gradient(180deg,#b9acff,#7659FA); }
  .bl { right: calc(50% + 300px); flex-direction: row-reverse; } .br { left: calc(50% + 300px); }
</style><div class="c">
  <div class="ring r3"></div><div class="ring r2"></div><div class="ring r1"></div>
  ${node(-2.4, 280)}${node(-0.5, 280)}${node(2.5, 350)}
  <div class="bars bl">${bars()}</div><div class="bars br">${bars()}</div>
  ${orb ? `<div class="face orb"><svg viewBox="0 0 64 64" width="120" height="120"><g fill="#fff"><rect x="8" y="26" width="6" height="12" rx="3"/><rect x="19" y="16" width="6" height="32" rx="3"/><rect x="30" y="8" width="6" height="48" rx="3"/><rect x="41" y="18" width="6" height="28" rx="3"/><rect x="52" y="25" width="6" height="14" rx="3"/></g></svg></div>` : '<div class="face"></div>'}
</div>`;

const play = `${HEAD}<div style="position:relative;width:${PLAY.size + 2 * PLAY.pad}px;height:${PLAY.size + 2 * PLAY.pad}px">
  <div style="position:absolute;left:${PLAY.pad}px;top:${PLAY.pad}px;width:${PLAY.size}px;height:${PLAY.size}px;border-radius:50%;background:#7659FA;border:9px solid #fff;display:grid;place-items:center;box-shadow:0 16px 40px rgba(76,45,235,.55)">
  <svg viewBox="0 0 24 24" width="58" height="58"><path d="M8.5 5.2v13.6L19.5 12z" fill="#fff"/></svg></div></div>`;

const logo = (file) => `${HEAD}<img id="l" src="${data(file, 'image/svg+xml')}" style="display:block;height:${LOGO.h}px">`;

// The length's pill: one for "0:21" (four marks) and one for "12:40" (five); each mark's place is measured.
const pill = (text, hideText) => `${HEAD}<div id="p" style="display:inline-flex;align-items:center;gap:12px;padding:10px 24px 10px 18px;border-radius:999px;background:rgba(255,255,255,.12);border:2px solid rgba(255,255,255,.22);
  color:${hideText ? 'transparent' : '#fff'};font:700 ${PILL.font}px/1 ${FONT};font-variant-numeric:tabular-nums;white-space:nowrap">
  <svg viewBox="0 0 24 24" style="width:30px;height:30px"><path d="M4 10v4M8 7v10M12 4v16M16 8v8M20 11v2" stroke="#7659FA" stroke-width="2.6" stroke-linecap="round"/></svg><span id="t">${[...text].map((ch) => `<b style="font-weight:700">${ch}</b>`).join('')}</span></div>`;

const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: W, height: H }, deviceScaleFactor: 1 });
const layout = { width: W, height: H, face: { cx: CX, cy: CY, r: FACE_R } };

const shoot = async (html, file, selector) => {
  await page.setContent(html, { waitUntil: 'networkidle' });
  await page.evaluate(() => document.fonts.ready);
  const el = page.locator(selector).first();
  await el.screenshot({ path: path.join(OUT, file), omitBackground: true });
  return el.boundingBox();
};

await shoot(background(false), 'bg-face.png', '.c');
await shoot(background(true), 'bg-orb.png', '.c');
await shoot(play, 'play.png', 'div');
layout.play = { x: PLAY.x - PLAY.pad, y: PLAY.y - PLAY.pad };
for (const [locale, file] of [['en', 'logo-dark.svg'], ['ar', 'logo-ar-dark.svg']]) {
  const box = await shoot(logo(file), `logo-${locale}.png`, '#l');
  layout['logo_' + locale] = { x: LOGO.x, y: LOGO.y, w: Math.round(box.width), h: Math.round(box.height) };
}

for (const sample of ['0:00', '00:00']) {
  const key = 'pill' + sample.length;
  const box = await shoot(pill(sample, true), key + '.png', '#p');
  const slots = await page.evaluate(() => {
    const p = document.getElementById('p').getBoundingClientRect();
    return [...document.querySelectorAll('#t b')].map((b) => { const r = b.getBoundingClientRect(); return [r.left - p.left, r.top - p.top, r.width, r.height]; });
  });
  layout[key] = { x: Math.round(W - PILL.right - box.width), y: PILL.y, w: Math.round(box.width), h: Math.round(box.height), slots: slots.map((s) => s.map((n) => Math.round(n * 100) / 100)) };
}

// Each mark on its own, the size of its place in the pill (digits all one width), white on nothing.
await page.setContent(`${HEAD}<div id="g" style="display:inline-block;font:700 ${PILL.font}px/1 ${FONT};font-variant-numeric:tabular-nums;color:#fff"><b id="c" style="font-weight:700"></b></div>`, { waitUntil: 'networkidle' });
for (const ch of '0123456789:') {
  await page.evaluate((c) => { document.getElementById('c').textContent = c; }, ch);
  await page.evaluate(() => document.fonts.ready);
  await page.locator('#c').screenshot({ path: path.join(OUT, 'digits', (ch === ':' ? 'colon' : ch) + '.png'), omitBackground: true });
}

fs.writeFileSync(path.join(OUT, 'layout.json'), JSON.stringify(layout, null, 2) + '\n');
await browser.close();
console.log('share card layers written to public/images/share');
