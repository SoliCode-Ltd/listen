// Draws the picture a newsletter shows for the film (public/images/videos/pronunciation-email-ar.png):
// the word from the film (email-picture-word.png, a crop of the wide cut at 2.95 s) and a play button.
const { chromium } = require('playwright');
(async () => {
  const b = await chromium.launch(); const p = await b.newPage({ viewport: { width: 1100, height: 660 }, deviceScaleFactor: 1 });
  await p.goto('file://' + __dirname + '/email-picture.html'); await p.evaluate(() => document.fonts.ready); await p.waitForTimeout(300);
  const fonts = await p.evaluate(() => [...document.fonts].filter((f) => f.status === 'loaded').length);
  await (await p.$('#card')).screenshot({ path: __dirname + '/pronunciation-email-ar.png', omitBackground: true });
  console.log('fonts loaded', fonts); await b.close();
})().catch((e) => { console.error('ERROR', e.message); process.exit(1); });
