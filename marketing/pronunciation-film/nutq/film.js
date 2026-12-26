// Listen: «النُطق» (Pronunciation). A pure function of time: window.seek(t) paints frame t (lib/motion.js).
// Timing is in beats (u) on the measured grid. Every screen is the product's own, captured from the
// studio (assets/desk/*.png) with the box of each element the film points at (assets/desk/desk.json),
// so the camera, the cursor and the highlights land where the real elements are.
import * as M from './lib/motion.js';

const { W, H, FORMAT, E, prog, lerp, clamp, springU, SPRING, wobble, font, fill, rrect, TS } = M;
const pick = FORMAT.pick;

const FAM = 'Alexandria';
const C = { paper: '#FDFCFC', surface: '#FFFFFF', ink: '#0F172A', muted: '#5F6673', line: '#E8E6E6', accent: '#7659FA', soft: '#ECE8FE', idle: '#D8D2F6' };
const MARKS = /[\u064B-\u0652\u0670]/g;

// ---------------------------------------------------------------- timeline (beats)
// Two examples, both Arabic. One: a word with three readings («علم»). Two: a name («عمر»).
const T = {
  r1: 2, r2: 4, r3: 6,              // «علم»: its three readings
  toUI: 7.5, ui: 8,                 // into the studio
  pron: 10,                         // click «النُطق»
  word: 12,                         // click «علم»
  mark1: 14, lam: 15, mark2: 16,    // فتحة on ع, choose ل, فتحة on ل
  save: 18, saved: 18.5, glow: 19,
  out: 20.5, sentence: 21, said: 22,
  ex2: 24, r4: 26, r5: 28,          // «عمر»: عُمْر, عُمَر
  toUI2: 29.5, ui2: 30,             // back in the panel, on the second text
  word2: 31,                        // click «عمر»
  mark3: 32, mim: 32.5, mark4: 33,  // ضمة on ع, choose م, فتحة on م
  save2: 34, saved2: 34.5, glow2: 35,
  out2: 35.5, sentence2: 36, said2: 37,
  purpose: 40, end: 44,
};

// Every visual accent: [beat, label, sfx, opts]. scripts/sfx.mjs voices each one.
const HITS = [
  [0, 'the word', 'tick'],
  [T.r1, 'reading 1 marks', 'pop', { pitch: 'D5' }],
  [T.r2, 'reading 2 marks', 'pop', { pitch: 'F5' }],
  [T.r3, 'reading 3 marks', 'pop', { pitch: 'A5' }],
  [T.ui - 0.1, 'into the studio', 'whoosh', { len: 0.55, from: 500, to: 2200 }],
  [T.pron, 'click pronunciation', 'click'],
  [T.pron + 0.12, 'dialog opens', 'whoosh', { len: 0.35, from: 900, to: 2600 }],
  [T.word, 'click the word', 'click'],
  [T.mark1, 'first mark', 'click'],
  [T.mark1 + 0.06, 'word takes its mark', 'pop', { pitch: 'A5' }],
  [T.lam, 'choose a letter', 'tick'],
  [T.mark2, 'second mark', 'click'],
  [T.mark2 + 0.06, 'word takes its mark', 'pop', { pitch: 'D6' }],
  [T.save, 'click save', 'click'],
  [T.glow, 'saved', 'bell', { pitch: 'D6' }],
  [T.out + 0.25, 'out of the studio', 'whoosh', { len: 0.5, from: 2200, to: 500 }],
  [T.sentence, 'sentence', 'tick'],
  [T.ex2, 'the name', 'tick'],
  [T.r4, 'name reading 1 marks', 'pop', { pitch: 'F5' }],
  [T.r5, 'name reading 2 marks', 'pop', { pitch: 'A5' }],
  [T.ui2 - 0.1, 'into the panel', 'whoosh', { len: 0.45, from: 600, to: 2200 }],
  [T.word2, 'click the name', 'click'],
  [T.mark3, 'third mark', 'click'],
  [T.mark3 + 0.06, 'name takes its mark', 'pop', { pitch: 'A5' }],
  [T.mim, 'choose a letter', 'tick'],
  [T.mark4, 'fourth mark', 'click'],
  [T.mark4 + 0.06, 'name takes its mark', 'pop', { pitch: 'D6' }],
  [T.save2, 'click save', 'click'],
  [T.glow2, 'saved', 'bell', { pitch: 'F6' }],
  [T.out2 + 0.2, 'out of the panel', 'whoosh', { len: 0.45, from: 2200, to: 500 }],
  [T.sentence2, 'sentence two', 'tick'],
  [T.purpose, 'names', 'tick'],
  [T.purpose + 1, 'brands', 'tick'],
  [T.purpose + 2, 'terms', 'tick'],
  [T.end, 'end card', 'impact'],
  [T.end + 0.3, 'tagline', 'bell', { pitch: 'A5' }],
];

// ---------------------------------------------------------------- data set up in init()
let D = null;        // desk.json
let VO = null;       // voice.json: the recorded words and when each plays
let PAGE = { w: 1920, h: 1080 }, DLG = [0, 0, 540, 700];
let CARDBOX = [0, 0, 1, 1];   // the editor's card on the page: what the vertical cut shows of the studio
let pageDim = null;  // the page as it is behind the dialog: blurred and dimmed, as the product draws it
const WD = {};       // words with their marks as separate sprites

// ---------------------------------------------------------------- layout per format
// One centre for everything: the frame's own. Type is kept inside TEXTW so it clears each shape's insets.
const CX = W / 2;
const TEXTW = pick({ '16x9': 1560, '1x1': 900, '9x16': 780 });
const FOCUS = pick({ '16x9': [130, 60, 1660, 760], '1x1': [50, 40, 980, 800], '9x16': [48, 430, 984, 1090] }); // where the camera fits what it looks at
const CAP = pick({ '16x9': { x: CX, y: 962, size: 44 }, '1x1': { x: CX, y: 858, size: 40 }, '9x16': { x: CX, y: 372, size: 42 } });
const HERO = pick({ '16x9': { size: 380, base: 655 }, '1x1': { size: 350, base: 610 }, '9x16': { size: 360, base: 1030 } });
// Where each block of type sits, top to bottom (the vertical cut is centred on the frame, inside its insets).
const SENT_Y = pick({ '16x9': 560, '1x1': 520, '9x16': 940 });
const CLAIM_Y = pick({ '16x9': 640, '1x1': 610, '9x16': 1010 });
const END_Y = pick({ '16x9': 440, '1x1': 450, '9x16': 790 });

// ---------------------------------------------------------------- small helpers
const easeCam = E.bezier(0.66, 0, 0.14, 1);
const rect = (b, pad = 0) => [b[0] - pad, b[1] - pad, b[2] + pad * 2, b[3] + pad * 2];
const inDlg = (b) => [DLG[0] + b[0], DLG[1] + b[1], b[2], b[3]];
const mid = (b) => [b[0] + b[2] / 2, b[1] + b[3] / 2];

function ar(ctx, str, x, y, f, color, align = 'center') {
  ctx.font = f; ctx.direction = 'rtl'; ctx.textAlign = align; ctx.textBaseline = 'alphabetic'; ctx.fillStyle = color;
  ctx.fillText(str, x, y);
}
function widthOf(ctx, str, f) { ctx.font = f; ctx.direction = 'rtl'; return ctx.measureText(str).width; }
function fitFont(ctx, str, weight, maxW, maxSize) {
  const w100 = widthOf(ctx, str, font(100, weight, FAM));
  return Math.min(maxSize, Math.floor((100 * maxW) / w100));
}
// A line that rolls in from below and out upward, inside its own band.
function roll(ctx, str, x, y, f, color, u, uIn, uOut, dist = 44, align = 'center') {
  const a = E.outQuint(prog(u, uIn, uIn + 0.42)), b = E.inCubic(prog(u, uOut - 0.26, uOut));
  if (a <= 0 || b >= 1) return;
  ctx.save(); ctx.globalAlpha *= a * (1 - b);
  ar(ctx, str, x, y + (1 - a) * dist - b * dist, f, color, align);
  ctx.restore();
}

// A word whose vowel marks are separate sprites in the accent colour. A browser colours a mark only
// with its letter, so the marks are cut out once: the marked word, minus its bare letters.
function buildWord(marked, size, weight = 800) {
  const bare = marked.replace(MARKS, '');
  const f = font(size, weight, FAM);
  const cv = document.createElement('canvas');
  let c = cv.getContext('2d', { willReadFrequently: true });
  c.font = f; c.direction = 'rtl';
  const wM = c.measureText(marked).width, wB = c.measureText(bare).width;
  cv.width = Math.ceil(Math.max(wM, wB) + size); cv.height = Math.ceil(size * 2.6);
  c = cv.getContext('2d', { willReadFrequently: true });
  const ox = Math.round(cv.width / 2), oy = Math.round(size * 1.55);
  c.font = f; c.direction = 'rtl'; c.textAlign = 'center'; c.textBaseline = 'alphabetic';
  c.fillStyle = '#000'; c.fillText(marked, ox, oy);
  c.globalCompositeOperation = 'destination-out';
  c.lineJoin = 'round'; c.lineWidth = Math.max(2.5, size * 0.014);
  c.fillText(bare, ox, oy); c.strokeText(bare, ox, oy);
  c.globalCompositeOperation = 'source-over';
  const w = cv.width, h = cv.height, data = c.getImageData(0, 0, w, h).data;
  const lab = new Uint8Array(w * h), comps = [], stack = [];
  for (let y = 0; y < h; y++) for (let x = 0; x < w; x++) {
    const i = y * w + x;
    if (lab[i] || data[i * 4 + 3] < 40) continue;
    const b = { x0: x, x1: x, y0: y, y1: y, n: 0 };
    stack.push(i); lab[i] = 1;
    while (stack.length) {
      const j = stack.pop(), px = j % w, py = (j - px) / w;
      b.n++; b.x0 = Math.min(b.x0, px); b.x1 = Math.max(b.x1, px); b.y0 = Math.min(b.y0, py); b.y1 = Math.max(b.y1, py);
      for (let dy = -1; dy <= 1; dy++) for (let dx = -1; dx <= 1; dx++) {
        const qx = px + dx, qy = py + dy;
        if (qx < 0 || qy < 0 || qx >= w || qy >= h) continue;
        const q = qy * w + qx;
        if (!lab[q] && data[q * 4 + 3] >= 40) { lab[q] = 1; stack.push(q); }
      }
    }
    comps.push(b);
  }
  const marks = comps.filter((b) => b.n >= size * size * 0.0012).sort((a, b) => b.x1 - a.x1).map((b) => {
    const p = 3, mw = b.x1 - b.x0 + 1 + p * 2, mh = b.y1 - b.y0 + 1 + p * 2;
    const m = document.createElement('canvas'); m.width = mw; m.height = mh;
    const mc = m.getContext('2d');
    mc.drawImage(cv, b.x0 - p, b.y0 - p, mw, mh, 0, 0, mw, mh);
    mc.globalCompositeOperation = 'source-in'; mc.fillStyle = C.accent; mc.fillRect(0, 0, mw, mh);
    return { cv: m, dx: b.x0 - p - ox, dy: b.y0 - p - oy, w: mw, h: mh, above: (b.y0 + b.y1) / 2 < oy - size * 0.25 };
  });
  return { marked, bare, f, size, weight, width: wB, drift: Math.abs(wM - wB), marks };
}
// k(i): how far mark i has arrived (0 gone, 1 in place; a spring may pass 1).
function drawWord(ctx, wd, x, base, { ink = C.ink, k = () => 1, s = 1, alpha = 1 } = {}) {
  ctx.save(); ctx.translate(x, base); ctx.scale(s, s); ctx.globalAlpha *= alpha;
  ar(ctx, wd.bare, 0, 0, wd.f, ink);
  wd.marks.forEach((m, i) => {
    const kk = k(i);
    if (kk <= 0.002) return;
    const drop = (1 - Math.min(1, kk)) * wd.size * 0.16 * (m.above ? -1 : 1);
    ctx.save(); ctx.globalAlpha *= clamp(kk * 1.8);
    ctx.translate(m.dx + m.w / 2, m.dy + m.h / 2 + drop); ctx.scale(kk, kk);
    ctx.drawImage(m.cv, -m.w / 2, -m.h / 2);
    ctx.restore();
  });
  ctx.restore();
}

// ---------------------------------------------------------------- the recorded words
function envOf(name, t) {
  const c = VO.clips[name];
  const i = t * c.fps;
  if (i < 0 || i >= c.env.length - 1) return 0;
  const a = Math.floor(i);
  return lerp(c.env[a], c.env[a + 1], i - a);
}
function level(t) { let v = 0; for (const p of VO.plays) v = Math.max(v, envOf(p.clip, t - p.start)); return v; }
// The brand's own wave: bars at rest are dots; they rise with the recorded word as it is heard.
const BAR = [0.28, 0.5, 0.74, 0.96, 0.62, 1, 0.58, 0.86, 0.52, 0.36, 0.22];
function bars(ctx, x, y, t, { bw = 14, gap = 14, maxH = 92, alpha = 1 } = {}) {
  if (alpha <= 0) return;
  const n = BAR.length, total = n * bw + (n - 1) * gap;
  ctx.save(); ctx.globalAlpha *= alpha;
  for (let i = 0; i < n; i++) {
    const lv = level(t - Math.abs(i - (n - 1) / 2) * 0.012);
    const wob = 0.82 + 0.18 * Math.sin(t * 34 + i * 1.7);
    const h = bw + (maxH - bw) * BAR[i] * clamp(lv * 1.25) * wob;
    ctx.fillStyle = M.mix(C.idle, C.accent, clamp(lv * 3));
    rrect(ctx, x - total / 2 + i * (bw + gap), y - h / 2, bw, h, bw / 2); ctx.fill();
  }
  ctx.restore();
}

// ---------------------------------------------------------------- the two visits to the studio
// Each is a span of beats with its own shots, pointer and screens. The first opens on the page; the
// second goes straight back into the panel, on the English text.
const SEG = [
  { from: T.toUI, ui: T.ui, out: T.out, next: T.sentence, dimAt: T.pron, popAt: T.pron, start: 'wide' },
  { from: T.toUI2, ui: T.ui2, out: T.out2, next: T.sentence2, dimAt: T.toUI2 - 9, popAt: T.ui2 - 0.22, start: 'dlg2' },
];
const segOf = (u) => (u < (T.out + T.toUI2) / 2 ? 0 : 1);
function uiAlpha(u) {
  const g = SEG[segOf(u)];
  return E.outCubic(prog(u, g.from + 0.05, g.ui - 0.02)) * (1 - E.inOutCubic(prog(u, g.out, g.out + 0.5)));
}

// ---------------------------------------------------------------- camera over the page
// Each target is a rectangle of the page (CSS px) fitted inside FOCUS. Moves ease in and out, zooms
// run in log space, and between moves the camera keeps drifting in a little.
let SHOT = {};
function setShots() {
  const p = D.page, s = D.shots, whole = rect(inDlg([0, 0, DLG[2], DLG[3]]), 30);
  if (FORMAT.portrait) {
    // A tall frame shows the studio as its editor card and the panel as a card, both whole, at one scale.
    const c = rect(CARDBOX, 30);
    SHOT = { wide: c, tool: c, dlg: whole, word: whole, save: whole, row: whole, dlg2: whole, word2: whole, save2: whole, row2: whole };
    return;
  }
  const saveShot = (v) => rect(inDlg([0, v.marks[0][1] + pick({ '16x9': 44, '1x1': 20, '9x16': 0 }), DLG[2], 223]), 30);
  const wordShot = (v) => rect(inDlg([v.marks[4][0], v.q[0][1], v.marks[0][0] + v.marks[0][2] - v.marks[4][0], v.marks[0][1] + v.marks[0][3] - v.q[0][1]]), 26);
  SHOT = {
    wide: pick({ '16x9': [0, 0, PAGE.w, PAGE.h], '1x1': rect(p.card, 40), '9x16': rect(p.card, 0) }),
    tool: rect([p.pron[0] - 30, p.toolbar[1] - 14, p.toolbar[0] + p.toolbar[2] - p.pron[0] + 60, p.toolbar[3] + 110], 0),
    dlg: rect(inDlg([0, 0, DLG[2], s.pick.other[0][1] + s.pick.other[0][3] + 40]), 36),
    word: wordShot(s.w0),
    save: saveShot(s.w4),
    row: rect(inDlg([0, s.saved.tabs[0][1] - 30, DLG[2], s.saved.row[0][1] + s.saved.row[0][3] - s.saved.tabs[0][1] + 110]), 30),
    dlg2: rect(inDlg([0, 0, DLG[2], s.pick2.other[0][1] + s.pick2.other[0][3] + 40]), 36),
    word2: wordShot(s.x0),
    save2: saveShot(s.x4),
    row2: rect(inDlg([0, s.saved2.tabs[0][1] - 30, DLG[2], s.saved2.row[1][1] + s.saved2.row[1][3] - s.saved2.tabs[0][1] + 90]), 30),
  };
}
const MOVES = [
  [
    { a: 8.75, b: 9.78, to: 'tool' },
    { a: T.pron + 0.02, b: T.pron + 0.95, to: 'dlg' },
    { a: T.word + 0.08, b: T.word + 0.95, to: 'word' },
    { a: 17.02, b: 17.86, to: 'save' },
    { a: T.save + 0.14, b: T.saved + 0.24, to: 'row' },
  ],
  [
    { a: T.word2 + 0.08, b: T.word2 + 0.9, to: 'word2' },
    { a: T.mark4 + 0.22, b: T.save2 - 0.12, to: 'save2' },
    { a: T.save2 + 0.14, b: T.saved2 + 0.24, to: 'row2' },
  ],
];
let minZoom = 1;   // the page always covers the frame (set in init, from the captured page's own size)
function fit(r) {
  const z = Math.max(FORMAT.portrait ? 0 : minZoom, Math.min(FOCUS[2] / r[2], FOCUS[3] / r[3], 3.2));
  return { cx: r[0] + r[2] / 2, cy: r[1] + r[3] / 2, z };
}
function camera(u) {
  const si = segOf(u), g = SEG[si], moves = MOVES[si];
  let cur = fit(SHOT[g.start]);
  for (let i = 0; i < moves.length; i++) {
    const m = moves[i], prevEnd = i ? moves[i - 1].b : g.from;
    if (u < m.a) { cur = { ...cur, z: cur.z * (1 + 0.035 * prog(u, prevEnd, m.a)) }; return clampCam(cur, u, g); }
    const from = { ...cur, z: cur.z * 1.035 }, to = fit(SHOT[m.to]);
    const p = easeCam(prog(u, m.a, m.b));
    cur = { cx: lerp(from.cx, to.cx, p), cy: lerp(from.cy, to.cy, p), z: from.z * (to.z / from.z) ** p };
    if (u < m.b) return clampCam(cur, u, g);
    cur = to;
  }
  const last = moves[moves.length - 1];
  return clampCam({ ...cur, z: cur.z * (1 + 0.035 * prog(u, last.b, g.next)) }, u, g);
}
function clampCam(c, u, g) {
  const fx = FOCUS[0] + FOCUS[2] / 2, fy = FOCUS[1] + FOCUS[3] / 2;
  // The vertical cut holds still: cards at one scale, nothing drifting.
  if (FORMAT.portrait) return { cx: c.cx, cy: c.cy, z: fit(SHOT.dlg).z, fx, fy };
  // A small push as each mark lands, then into and out of the studio.
  let z = c.z;
  for (const [u0, amt] of [[T.mark1, 0.04], [T.mark2, 0.04], [T.mark3, 0.04], [T.mark4, 0.04]]) if (u >= u0) z *= 1 + amt * prog(u, u0, u0 + 0.1) * Math.exp(-3.2 * Math.max(0, u - u0 - 0.1));
  z *= 1 + 0.07 * (1 - E.outCubic(prog(u, g.from, g.ui + 0.5)));
  z *= 1 - 0.05 * E.inCubic(prog(u, g.out - 0.05, g.next));
  z = Math.max(minZoom, z);
  // Kept on the page; where the page is only just the frame's size, centred on it.
  const within = (v, lo, hi) => (lo <= hi ? clamp(v, lo, hi) : (lo + hi) / 2);
  const cx = within(c.cx, fx / z, PAGE.w - (W - fx) / z), cy = within(c.cy, fy / z, PAGE.h - (H - fy) / z);
  return { cx, cy, z, fx, fy };
}
const project = (cam, x, y) => [cam.fx + (x - cam.cx) * cam.z, cam.fy + (y - cam.cy) * cam.z];

// ---------------------------------------------------------------- the pointer
let PATHS = [[], []];
const POINTER = [{ in: [8.8, 9.15], out: [18.3, 18.8] }, { in: [T.ui2 + 0.02, T.ui2 + 0.3], out: [T.save2 + 0.3, T.save2 + 0.8] }];
function setPath() {
  const p = D.page, s = D.shots;
  const pron = mid(p.pron), chip = mid(inDlg(s.pick.words[2])), fatha = mid(inDlg(s.w0.marks[0])), lam = mid(inDlg(s.w0.letters[1])), save = mid(inDlg(s.w4.save[0]));
  const name = mid(inDlg(s.pick2.words.find((w) => w[4] === 'عمر'))), damma = mid(inDlg(s.x0.marks[1])), mim = mid(inDlg(s.x0.letters[1])), fatha2 = mid(inDlg(s.x0.marks[0])), save2 = mid(inDlg(s.x4.save[0]));
  PATHS = [
    [
      { u: 8.9, at: [pron[0] + 230, pron[1] + 190] },
      { u: 9.78, at: pron, click: T.pron },
      { u: 11.6, at: chip, from: 10.6, click: T.word },
      { u: 13.6, at: fatha, from: 12.7, click: T.mark1 },
      { u: 14.82, at: lam, from: 14.28, click: T.lam },
      { u: 15.82, at: fatha, from: 15.28, click: T.mark2 },
      { u: 17.82, at: [save[0] - 90, save[1] + 4], from: 16.9, click: T.save },
      { u: 18.9, at: [save[0] - 60, save[1] - 46], from: 18.3 },
    ],
    [
      { u: T.ui2 + 0.05, at: [name[0] - 150, name[1] + 150] },
      { u: T.word2 - 0.14, at: name, from: T.ui2 + 0.25, click: T.word2 },
      { u: T.mark3 - 0.14, at: damma, from: T.word2 + 0.3, click: T.mark3 },
      { u: T.mim - 0.08, at: mim, from: T.mark3 + 0.1, click: T.mim },
      { u: T.mark4 - 0.08, at: fatha2, from: T.mim + 0.1, click: T.mark4 },
      { u: T.save2 - 0.14, at: [save2[0] - 90, save2[1] + 4], from: T.mark4 + 0.25, click: T.save2 },
      { u: T.saved2 + 0.4, at: [save2[0] - 60, save2[1] - 46], from: T.save2 + 0.3 },
    ],
  ];
}
function pointerAt(path, u) {
  let pos = path[0].at;
  for (let i = 1; i < path.length; i++) {
    const k = path[i], from = k.from ?? path[i - 1].u;
    if (u <= from) break;
    const p = E.inOutCubic(prog(u, from, k.u)), a = pos, b = k.at;
    const nx = -(b[1] - a[1]), ny = b[0] - a[0], bow = Math.sin(Math.PI * p) * 0.08;   // a slight arc, as a hand moves
    pos = [lerp(a[0], b[0], p) + nx * bow, lerp(a[1], b[1], p) + ny * bow];
    if (u < k.u) break;
    pos = b;
  }
  return pos;
}
function drawPointer(ctx, u, cam, alphaUI, si) {
  const w = POINTER[si], path = PATHS[si];
  const a = E.outCubic(prog(u, w.in[0], w.in[1])) * (1 - prog(u, w.out[0], w.out[1])) * alphaUI;
  if (a <= 0) return;
  const [wx, wy] = pointerAt(path, u), [x, y] = project(cam, wx, wy);
  for (const k of path) {
    if (k.click === undefined || u < k.click) continue;
    const q = prog(u, k.click, k.click + 0.75);
    if (q >= 1) continue;
    const [cx, cy] = project(cam, k.at[0], k.at[1]);
    ctx.save(); ctx.globalAlpha = a * (1 - q) * 0.55; ctx.strokeStyle = C.accent; ctx.lineWidth = 5 * (1 - q) + 1.5;
    ctx.beginPath(); ctx.arc(cx, cy, 10 + E.outCubic(q) * 54, 0, M.TAU); ctx.stroke(); ctx.restore();
  }
  let press = 0;
  for (const k of path) if (k.click !== undefined) press = Math.max(press, 1 - Math.abs(prog(u, k.click - 0.1, k.click + 0.16) * 2 - 1));
  const s = pick({ '16x9': 1.5, '1x1': 1.35, '9x16': 1.45 }) * (1 - 0.14 * press);
  ctx.save(); ctx.globalAlpha = a; ctx.translate(x, y); ctx.scale(s, s);
  ctx.shadowColor = 'rgba(15, 23, 42, 0.28)'; ctx.shadowBlur = 10; ctx.shadowOffsetY = 4;
  ctx.beginPath();   // the arrow, its tip at 0,0
  ctx.moveTo(0, 0); ctx.lineTo(0, 25); ctx.lineTo(6.4, 19.2); ctx.lineTo(10.6, 28.6); ctx.lineTo(14.6, 26.9); ctx.lineTo(10.5, 17.6); ctx.lineTo(18.4, 17.6); ctx.closePath();
  ctx.fillStyle = '#0F172A'; ctx.fill();
  ctx.shadowColor = 'transparent'; ctx.lineJoin = 'round'; ctx.lineWidth = 2.2; ctx.strokeStyle = '#FFFFFF'; ctx.stroke();
  ctx.restore();
}

// ---------------------------------------------------------------- the studio and the dialog
const VIEWS = [
  [['pick', T.pron], ['w0', T.word + 0.1], ['w2', T.mark1 + 0.05], ['w3', T.lam + 0.05], ['w4', T.mark2 + 0.05], ['saved', T.saved]],
  [['pick2', T.toUI2 - 9], ['x0', T.word2 + 0.1], ['x2', T.mark3 + 0.05], ['x3', T.mim + 0.05], ['x4', T.mark4 + 0.05], ['saved2', T.saved2]],
];
const DIM = '#787683';   // the paper under the product's own backdrop tint
const SOFT = new Set(['w0', 'saved', 'x0', 'saved2']);   // screens that arrive with a short crossfade and a lift
const PULSE = [[T.mark1 + 0.05, 'w2', 0.14], [T.mark2 + 0.05, 'w4', 0.14], [T.mark3 + 0.05, 'x2', 0.14], [T.mark4 + 0.05, 'x4', 0.14]];   // the word answers each mark it takes
const GLOW = [[T.glow, 'saved'], [T.glow2, 'saved2']];
function drawUI(ctx, u, IMG) {
  const a = uiAlpha(u);
  if (a <= 0) return null;
  const si = segOf(u), g = SEG[si], cam = camera(u), s = D.shots, views = VIEWS[si];
  const back = E.outCubic(prog(u, g.dimAt, g.dimAt + 0.4));
  ctx.save(); ctx.globalAlpha = a; ctx.imageSmoothingQuality = 'high';
  ctx.translate(cam.fx, cam.fy); ctx.scale(cam.z, cam.z); ctx.translate(-cam.cx, -cam.cy);
  if (FORMAT.portrait) {
    // The studio as its editor card, cut from the real page, on the page's own paper.
    const [bx, by, bw, bh] = CARDBOX;
    if (back < 1) {
      ctx.save(); ctx.globalAlpha = a * (1 - back);
      ctx.save(); ctx.shadowColor = 'rgba(31, 22, 80, 0.16)'; ctx.shadowBlur = 46; ctx.shadowOffsetY = 16;
      ctx.beginPath(); ctx.roundRect(bx, by, bw, bh, 18); ctx.fillStyle = C.surface; ctx.fill(); ctx.restore();
      ctx.save(); ctx.beginPath(); ctx.roundRect(bx, by, bw, bh, 18); ctx.clip();
      ctx.drawImage(IMG.page, 0, 0, PAGE.w, PAGE.h);
      ctx.restore();
      ctx.beginPath(); ctx.roundRect(bx, by, bw, bh, 18); ctx.lineWidth = 1; ctx.strokeStyle = 'rgba(15, 23, 42, 0.10)'; ctx.stroke();
      ctx.restore();
    }
    // When the panel opens, the card and the paper dim to one even tone behind it.
    if (back > 0) { ctx.save(); ctx.globalAlpha = a * back; ctx.fillStyle = DIM; ctx.fillRect(-6000, -6000, 14000, 14000); ctx.restore(); }
  } else {
    ctx.drawImage(IMG.page, 0, 0, PAGE.w, PAGE.h);
    if (back > 0) { ctx.save(); ctx.globalAlpha = a * back; ctx.drawImage(pageDim, 0, 0, PAGE.w, PAGE.h); ctx.restore(); }
  }

  // Before the click: the button the film is about, ringed.
  const ring = si === 0 ? springU(u, 9.15, SPRING.snappy) * (1 - prog(u, T.pron, T.pron + 0.25)) : 0;
  if (ring > 0.01) {
    const b = rect(D.page.pron, 5 + (1 - Math.min(1, ring)) * 10);
    ctx.save(); ctx.globalAlpha = a * clamp(ring);
    rrect(ctx, b[0], b[1], b[2], b[3], 13); ctx.fillStyle = 'rgba(118, 89, 250, 0.10)'; ctx.fill();
    ctx.lineWidth = 2; ctx.strokeStyle = C.accent; ctx.stroke(); ctx.restore();
  }

  // The dialog, as the product opens it: the page behind blurs and dims, the dialog pops in.
  if (u >= g.popAt) {
    const pop = springU(u, g.popAt, SPRING.snappy);
    const [dx, dy, dw, dh] = DLG, mx = dx + dw / 2, my = dy + dh / 2, sc = 0.955 + 0.045 * pop;
    ctx.save(); ctx.globalAlpha = a * clamp(pop * 1.6);
    ctx.translate(mx, my); ctx.scale(sc, sc); ctx.translate(-mx, -my);
    rrect(ctx, dx, dy, dw, dh, 22); ctx.fillStyle = C.surface; ctx.fill();
    ctx.save(); rrect(ctx, dx, dy, dw, dh, 22); ctx.clip();
    let cur = 0;
    for (let i = 0; i < views.length; i++) if (u >= views[i][1]) cur = i;
    const name = views[cur][0], soft = SOFT.has(name);
    const mixIn = cur ? E.outCubic(prog(u, views[cur][1], views[cur][1] + (soft ? 0.3 : 0.1))) : 1;
    if (mixIn < 1) ctx.drawImage(IMG[views[cur - 1][0]], dx, dy, dw, dh);
    ctx.save(); ctx.globalAlpha *= mixIn;
    ctx.drawImage(IMG[name], dx, dy + (1 - mixIn) * (soft ? 10 : 0), dw, dh);
    ctx.restore();
    for (const [u0, view, amt] of PULSE) {
      const q = u - u0;
      if (q < 0 || q > 1.2 || name !== view) continue;
      const w0 = s[view].to[0], b = [w0[0] - 26, w0[1] - 12, w0[2] + 52, w0[3] + 20], [qx, qy, qw, qh] = inDlg(b), k = 1 + amt * wobble(q, 1.5, 3.4);
      ctx.save(); ctx.fillStyle = C.surface; ctx.fillRect(qx, qy, qw, qh);
      ctx.translate(qx + qw / 2, qy + qh * 0.62); ctx.scale(k, k); ctx.translate(-(qx + qw / 2), -(qy + qh * 0.62));
      ctx.drawImage(IMG[view], b[0] * 4, b[1] * 4, b[2] * 4, b[3] * 4, qx, qy, qw, qh);
      ctx.restore();
    }
    ctx.restore();
    rrect(ctx, dx, dy, dw, dh, 22); ctx.lineWidth = 1; ctx.strokeStyle = 'rgba(15, 23, 42, 0.08)'; ctx.stroke();
    // Saved: the new row's edge lights once.
    for (const [u0, view] of GLOW) {
      const gl = prog(u, u0, u0 + 1.1);
      if (gl <= 0 || gl >= 1 || name !== view) continue;
      const b = inDlg(rect(s[view].row[0], 2 + E.outCubic(gl) * 9));
      ctx.save(); ctx.globalAlpha = a * (1 - gl) * 0.9; rrect(ctx, b[0], b[1], b[2], b[3], 16 + E.outCubic(gl) * 6);
      ctx.lineWidth = 3 * (1 - gl) + 0.8; ctx.strokeStyle = C.accent; ctx.stroke(); ctx.restore();
    }
    ctx.restore();
  }
  ctx.restore();
  drawPointer(ctx, u, cam, a, si);
  return cam;
}

// ---------------------------------------------------------------- captions over the studio
const CAPS = [
  { a: 8.35, b: T.pron + 0.1, text: 'أنت تحدّد كيف تُقال', y: pick({ '16x9': undefined, '1x1': 742, '9x16': undefined }) },   // square: inside the empty text box, clear of the field under it
  { a: T.pron + 0.45, b: T.word + 0.15, n: '1', text: 'اختر الكلمة من نصّك' },
  { a: T.word + 0.5, b: 17.1, n: '2', text: 'اختر الحرف، ثم حركته' },
  { a: 17.4, b: T.out - 0.05, n: '3', text: 'احفظها مرة واحدة', y: pick({ '16x9': undefined, '1x1': 675, '9x16': undefined }) },   // square: over the panel's empty band, never over the save button
  { a: T.ui2 + 0.35, b: FORMAT.portrait ? T.out2 - 0.05 : T.mark4 + 0.3, text: 'بالخطوات نفسها' },   // gone before the camera reaches the save button, except where the panel is shown whole
];
function drawCaptions(ctx, u) {
  for (const c of CAPS) {
    const inn = springU(u, c.a, SPRING.snappy), out = E.inCubic(prog(u, c.b - 0.3, c.b));
    if (inn <= 0.001 || out >= 1) continue;
    const f = font(CAP.size, 700, FAM), tw = widthOf(ctx, c.text, f);
    const chip = c.n ? CAP.size * 1.2 : 0, gap = c.n ? CAP.size * 0.4 : 0, padX = CAP.size * 0.8, h = CAP.size * 2.15;
    const w = tw + chip + gap + padX * 2, x = CAP.x - w / 2, y = (c.y ?? CAP.y) - h / 2 + (1 - Math.min(1, inn)) * 34 + out * 26;
    ctx.save(); ctx.globalAlpha = clamp(inn * 1.4) * (1 - out);
    ctx.shadowColor = 'rgba(31, 22, 80, 0.20)'; ctx.shadowBlur = 44; ctx.shadowOffsetY = 16;
    rrect(ctx, x, y, w, h, h / 2); ctx.fillStyle = C.surface; ctx.fill();
    ctx.shadowColor = 'transparent';
    rrect(ctx, x, y, w, h, h / 2); ctx.lineWidth = 1; ctx.strokeStyle = 'rgba(15, 23, 42, 0.07)'; ctx.stroke();
    let right = x + w - padX;
    if (c.n) {   // the three steps are a real sequence, so they are numbered
      ctx.beginPath(); ctx.arc(right - chip / 2, y + h / 2, chip / 2, 0, M.TAU); ctx.fillStyle = C.accent; ctx.fill();
      ctx.font = font(CAP.size * 0.66, 700, FAM); ctx.direction = 'ltr'; ctx.textAlign = 'center'; ctx.textBaseline = 'alphabetic'; ctx.fillStyle = '#FFFFFF';
      ctx.fillText(c.n, right - chip / 2, y + h / 2 + CAP.size * 0.235);
      right -= chip + gap;
    }
    ar(ctx, c.text, right - tw / 2, y + h / 2 + CAP.size * 0.33, f, C.ink);
    ctx.restore();
  }
}

// ---------------------------------------------------------------- one spelling, several readings
// Both examples open the same way: the bare word, then each of its readings with its marks, as it is heard.
// Then the word flies into the studio, where it is one word of a text.
const HOOKS = [
  { from: -1, toUI: T.toUI, ui: T.ui, land: T.ui + 0.05, barsIn: 1.2,
    kick: [['كلمة واحدة', -1, T.r1 - 0.12], ['ثلاث قراءات', T.r1 - 0.06, T.toUI + 0.1]],
    reads: [['r1', T.r1, T.r2, 'معرفة'], ['r2', T.r2, T.r3, 'راية'], ['r3', T.r3, T.toUI + 0.2, 'عرَف']],
    // into the sentence in the text box
    target: (cam) => { const b = D.page.words[2]; return [...project(cam, b[0] + b[2] / 2, b[1] + b[3] * 0.8), parseFloat(D.page.textFont[0]) * cam.z]; } },
  { from: T.ex2, toUI: T.toUI2, ui: T.ui2, land: T.ui2 - 0.05, barsIn: T.ex2 + 0.9,
    kick: [['والأسماء؟', T.ex2 - 0.25, T.r4 - 0.12], ['قراءتان', T.r4 - 0.06, T.toUI2 + 0.1]],
    reads: [['u1', T.r4, T.r5, 'حياة'], ['u2', T.r5, T.toUI2 + 0.2, 'اسم']],
    // into its button among the text's words, in the panel
    target: (cam) => { const b = inDlg(D.shots.pick2.words.find((w) => w[4] === 'عمر')); return [...project(cam, b[0] + b[2] / 2, b[1] + b[3] * 0.62), 16 * cam.z]; } },
];
function sceneHook(ctx, u, t, cam, h) {
  if (u < h.from - 0.5 || u > h.ui + 0.4) return;
  const first = h.from < 0, inn = first ? 1 : E.outQuint(prog(u, h.from - 0.27, h.from + 0.2));
  if (inn <= 0) return;
  const { size, base } = HERO, kick = font(size * 0.115, 500, FAM), gloss = font(size * 0.16, 600, FAM);
  ctx.save(); ctx.globalAlpha = inn;
  for (const [str, a, b] of h.kick) roll(ctx, str, CX, base - size * 1.36, kick, C.muted, u, a, b);
  h.reads.forEach(([, u0, u1, g], i) => roll(ctx, g, CX, base + size * 0.5, gloss, C.ink, u, u0 + 0.1, u1 + (i === h.reads.length - 1 ? 0 : 0.05), 40));
  bars(ctx, CX, base + size * 0.8, t, { bw: size * 0.034, gap: size * 0.034, maxH: size * 0.24, alpha: E.outCubic(prog(u, h.barsIn, h.barsIn + 0.7)) * (1 - prog(u, h.toUI - 0.1, h.toUI + 0.15)) });
  ctx.restore();

  // The word itself never changes: only its marks do.
  let wd = WD[h.reads[0][0]], k = () => 0, breath = 0;
  for (const [name, u0, u1] of h.reads) {
    if (u < u0 - 0.02) continue;
    wd = WD[name]; breath = wobble(u - u0, 2, 5);
    const out = E.inCubic(prog(u, u1 - 0.3, u1 - 0.06));
    k = (i) => springU(u, u0 + i * 0.09, SPRING.bouncy) * (1 - out);
  }
  const p = E.inOutCubic(prog(u, h.toUI, h.land));
  let x = CX, y = base + (1 - inn) * 60, s = (first ? 1 + 0.05 * (1 - springU(u, -0.9, SPRING.gentle)) : 1) * (1 + 0.012 * breath), alpha = inn;
  if (p > 0 && cam) {
    const [tx, ty, px] = h.target(cam), ts = px / size;
    x = lerp(CX, tx, p); y = lerp(base, ty, p); s = s * (ts / s) ** p; alpha = 1 - prog(p, 0.7, 0.96);
  }
  drawWord(ctx, wd, x, y, { k, s, alpha });
}

// ---------------------------------------------------------------- the sentence, said the saved way
const SENTS = [
  { words: ['رفع', 'محمد', 'عَلَم', 'بلاده', 'عاليا'], hi: 2, lines: pick({ '16x9': [[0, 1, 2, 3, 4]], '1x1': [[0, 1, 2], [3, 4]], '9x16': [[0, 1, 2], [3, 4]] }),
    kicker: 'وتُقال هكذا في كل صوت جديد', out: T.out, at: T.sentence, said: T.said, next: T.ex2, view: 'saved' },
  { words: ['حضر', 'عُمَر', 'الاجتماع'], hi: 1, lines: pick({ '16x9': [[0, 1, 2]], '1x1': [[0, 1], [2]], '9x16': [[0, 1], [2]] }),
    kicker: 'والاسم كما تنطقه أنت', out: T.out2, at: T.sentence2, said: T.said2, next: T.purpose, view: 'saved2' },
];
function layoutSentence(ctx, S) {
  const bare = S.words.map((w) => w.replace(MARKS, ''));
  const widest = S.lines.map((l) => l.map((i) => bare[i]).join(' ')).sort((a, b) => widthOf(ctx, b, font(100, 700, FAM)) - widthOf(ctx, a, font(100, 700, FAM)))[0];
  const size = fitFont(ctx, widest, 700, TEXTW, 150);
  const f = font(size, 700, FAM), sp = widthOf(ctx, ' ', f), lineH = size * 1.55;
  const y0 = SENT_Y - ((S.lines.length - 1) * lineH) / 2;
  const words = [];
  S.lines.forEach((line, li) => {
    const ws = line.map((i) => widthOf(ctx, bare[i], f)), total = ws.reduce((a, b) => a + b, 0) + sp * (line.length - 1);
    let right = CX + total / 2;
    line.forEach((i, j) => { words[i] = { cx: right - ws[j] / 2, w: ws[j], y: y0 + li * lineH }; right -= ws[j] + sp; });
  });
  S.wd = buildWord(S.words[S.hi], size, 700);
  S.L = { size, f, words, y0, lineH, bottom: y0 + (S.lines.length - 1) * lineH };
}
function sceneSentence(ctx, u, t, cam, S) {
  if (u < S.out - 0.1 || u > S.next + 0.5) return;
  const L = S.L, out = E.inCubic(prog(u, S.next - 0.62, S.next - 0.27)), lift = -out * 70;
  ctx.save(); ctx.globalAlpha = 1 - out;
  roll(ctx, S.kicker, CX, L.y0 - L.size * 1.62 + lift, font(L.size * 0.36, 500, FAM), C.muted, u, S.at + 0.1, 99);
  // The saved word comes out of the list it was saved to, and takes its place in the sentence.
  const me = L.words[S.hi], p = E.inOutCubic(prog(u, S.out + 0.02, S.at + 0.12));
  let x = me.cx, y = me.y + lift, s = 1;
  if (p < 1 && cam) {
    const b = inDlg(D.shots[S.view].spoken[0]), [fx, fy] = project(cam, b[0] + b[2] / 2, b[1] + b[3] * 0.74);
    const fs = (b[3] * 0.56 * cam.z) / L.size;
    x = lerp(fx, me.cx, p); y = lerp(fy, me.y, p) - Math.sin(Math.PI * p) * 40; s = fs * (1 / fs) ** p;
  }
  const lv = level(t), pill = springU(u, S.at + 0.2, SPRING.snappy);
  if (pill > 0.01) {
    const padX = L.size * 0.13, w = (me.w + padX * 2) * Math.min(1.04, pill) * (1 + 0.03 * lv), h = L.size * 1.66;
    ctx.save(); ctx.globalAlpha *= clamp(pill);
    rrect(ctx, me.cx - w / 2, me.y - L.size * 1.2 + lift, w, h, L.size * 0.24); ctx.fillStyle = M.mix(C.soft, '#DDD5FD', lv); ctx.fill();
    ctx.restore();
  }
  let order = 0;
  L.words.forEach((wv, i) => {
    if (i === S.hi) return;
    const o = order++, k = E.outQuint(prog(u, S.at - 0.1 + o * 0.11, S.at + 0.42 + o * 0.11));
    if (k <= 0) return;
    ctx.save(); ctx.globalAlpha *= k;
    ar(ctx, S.words[i], wv.cx, wv.y + (1 - k) * 44 + lift, L.f, C.ink);
    ctx.restore();
  });
  drawWord(ctx, S.wd, x, y, { s, k: (i) => 1 + 0.22 * wobble(u - S.said - i * 0.08, 2.2, 4.5) * (u >= S.said ? 1 : 0) });
  bars(ctx, CX, L.bottom + L.size * 1.05 + lift, t, { bw: L.size * 0.1, gap: L.size * 0.1, maxH: L.size * 0.78, alpha: E.outCubic(prog(u, S.at + 0.35, S.at + 0.9)) });
  ctx.restore();
}

// ---------------------------------------------------------------- what it is for
const FOR = ['الأسماء', 'العلامات التجارية', 'المصطلحات'];
const CLAIM = pick({ '16x9': ['كلماتك، بنُطقك أنت'], '1x1': ['كلماتك،', 'بنُطقك أنت'], '9x16': ['كلماتك،', 'بنُطقك أنت'] });
const PAN = (u) => E.inOutCubic(prog(u, T.end - 0.55, T.end));   // the last cut: the claim slides up and out as the end card slides in under it
function scenePurpose(ctx, u) {
  if (u < T.purpose - 0.3 || u > T.end + 0.05) return;
  const size = fitFont(ctx, CLAIM.slice().sort((a, b) => b.length - a.length)[0], 800, Math.min(TEXTW, 1500), 190);
  const f = font(size, 800, FAM), lineH = size * 1.36;
  const y0 = CLAIM_Y - ((CLAIM.length - 1) * lineH) / 2;
  ctx.save(); ctx.translate(0, -PAN(u) * H);
  FOR.forEach((w, i) => roll(ctx, w, CX, y0 - size * 1.5, font(size * 0.42, 600, FAM), C.accent, u, T.purpose + i - (i ? 0.04 : 0.22), i < 2 ? T.purpose + i + 1.02 : 99, size * 0.34));
  CLAIM.forEach((line, i) => {
    const k = E.outQuint(prog(u, T.purpose - 0.24 + i * 0.12, T.purpose + 0.24 + i * 0.12));
    if (k <= 0) return;
    ctx.save(); ctx.globalAlpha *= k;
    ar(ctx, line, CX, y0 + i * lineH + (1 - k) * 60, f, C.ink);
    ctx.restore();
  });
  ctx.restore();
}

// ---------------------------------------------------------------- end card
let LOGO = { dx: 0, dy: 0 };   // how far the logo's drawing sits from the middle of its file, as a share of its size
const TAG = 'ميزة «النُطق» الجديدة في الاستوديو';
function sceneEnd(ctx, u, IMG) {
  if (u < T.end - 0.6) return;
  const lw = pick({ '16x9': 640, '1x1': 560, '9x16': 600 }), lh = lw * (128 / 307);
  const cy = END_Y;
  ctx.save(); ctx.translate(0, (1 - PAN(u)) * H);
  if (IMG.logo) {
    const s = 1 + 0.05 * wobble(u - T.end, 1.6, 4) * (u >= T.end ? 1 : 0);   // it settles as it lands
    ctx.save(); ctx.translate(CX, cy); ctx.scale(s, s);
    ctx.drawImage(IMG.logo, -lw / 2 - LOGO.dx * lw, -lh / 2 - LOGO.dy * lh, lw, lh);
    ctx.restore();
  }
  const ts = Math.min(lw * 0.1, fitFont(ctx, TAG, 500, TEXTW, 200));   // the line is fitted to the shape's own width
  roll(ctx, TAG, CX, cy + lh / 2 + lw * 0.2, font(ts, 500, FAM), C.ink, u, T.end + 0.3, 99, 36);
  const a = E.outQuint(prog(u, T.end + 0.7, T.end + 1.2));
  if (a > 0) {
    ctx.save(); ctx.globalAlpha = a; ctx.font = font(lw * 0.074, 500, FAM); ctx.direction = 'ltr'; ctx.textAlign = 'center'; ctx.fillStyle = C.muted; ctx.letterSpacing = '1px';
    ctx.fillText('listenai.studio', CX, cy + lh / 2 + lw * 0.335 + (1 - a) * 24); ctx.letterSpacing = '0px';
    ctx.restore();
  }
  ctx.restore();
}

// ---------------------------------------------------------------- the film
const DESK = ['page', 'pick', 'w0', 'w2', 'w3', 'w4', 'saved', 'pick2', 'x0', 'x2', 'x3', 'x4', 'saved2'];
M.film({
  fonts: [font(100, 800, FAM), font(40, 500, FAM)],
  images: { ...Object.fromEntries(DESK.map((n) => [n, 'assets/desk/' + n + '.png'])), logo: 'assets/logo/logo-ar-light.svg' },
  hits: HITS,
  async init(ctx, IMG) {
    [D, VO] = await Promise.all([fetch('assets/desk/desk.json').then((r) => r.json()), fetch('assets/voice.json').then((r) => r.json())]);
    await Promise.all([400, 500, 600, 700, 800].map((w) => document.fonts.load(font(60, w, FAM), 'عِلْمَ نُطق عُمَر abc')));
    PAGE = { w: D.vw, h: D.vh }; DLG = D.dialog.box.slice(); minZoom = Math.max(W / PAGE.w, H / PAGE.h) * (FORMAT.landscape ? 1 : 1.012);
    // The editor's card as it is on screen: from the row over the toolbar down to the card's own foot.
    const card = D.page.card, top = D.page.toolbar[1] - 66;
    CARDBOX = [card[0], top, card[2], card[1] + card[3] - top];
    if (FORMAT.portrait) DLG[0] = card[0] + card[2] / 2 - DLG[2] / 2;   // the panel over the card's own middle
    setShots(); setPath();
    // The page behind the dialog, once: blurred and dimmed as the product's own backdrop does it.
    pageDim = document.createElement('canvas'); pageDim.width = PAGE.w * 1.5; pageDim.height = PAGE.h * 1.5;
    const pc = pageDim.getContext('2d');
    pc.filter = 'blur(9px)'; pc.drawImage(IMG.page, 0, 0, pageDim.width, pageDim.height); pc.filter = 'none';
    pc.fillStyle = D.dialog.backdrop || 'rgba(12, 8, 32, 0.55)'; pc.fillRect(0, 0, pageDim.width, pageDim.height);
    WD.r1 = buildWord('عِلْم', HERO.size); WD.r2 = buildWord('عَلَم', HERO.size); WD.r3 = buildWord('عَلِمَ', HERO.size);
    WD.u1 = buildWord('عُمْر', HERO.size); WD.u2 = buildWord('عُمَر', HERO.size);
    SENTS.forEach((S) => layoutSentence(ctx, S));
    if (IMG.logo) {   // where the logo's own drawing is inside its file
      const cw = 614, ch = 256, cv = document.createElement('canvas'); cv.width = cw; cv.height = ch;
      const c2 = cv.getContext('2d', { willReadFrequently: true }); c2.drawImage(IMG.logo, 0, 0, cw, ch);
      const px = c2.getImageData(0, 0, cw, ch).data; let x0 = cw, x1 = 0, y0 = ch, y1 = 0;
      for (let y = 0; y < ch; y++) for (let x = 0; x < cw; x++) if (px[(y * cw + x) * 4 + 3] > 24) { if (x < x0) x0 = x; if (x > x1) x1 = x; if (y < y0) y0 = y; if (y > y1) y1 = y; }
      if (x1 > x0) LOGO = { dx: ((x0 + x1 + 1) / 2 - cw / 2) / cw, dy: ((y0 + y1 + 1) / 2 - ch / 2) / ch };
    }
    window.FILM_DEBUG = { words: Object.fromEntries(Object.entries(WD).map(([k, w]) => [k, { marks: w.marks.length, drift: +w.drift.toFixed(2), width: Math.round(w.width) }])), shots: SHOT, sentences: SENTS.map((S) => S.L.size), logo: LOGO, card: CARDBOX, dlg: DLG };
  },
  draw(ctx, u, t, IMG) {
    fill(ctx, C.paper);
    const cam = drawUI(ctx, u, IMG);
    if (cam) drawCaptions(ctx, u);
    HOOKS.forEach((h) => sceneHook(ctx, u, t, cam, h));
    SENTS.forEach((S) => sceneSentence(ctx, u, t, cam, S));
    scenePurpose(ctx, u);
    sceneEnd(ctx, u, IMG);
  },
});
