// Can calls start on the live voice as the agents now set it up? (ops only, run by
// .github/workflows/agent-voice-test.yml with test=lock). It makes no sound: a session is
// opened and its setup answered, and nothing is ever said to it.
//
//   1. Each agent setup in setups-dir (from `php artisan agents:live-setup`), locked into a
//      short-lived key the way GeminiClient::liveToken does it, then opened the way the call
//      button's browser opens it (a setup holding the model's name only).
//   2. Every voice an agent can speak as, by name, on the same model with the Arabic language
//      set; and a made-up name, to learn whether a voice the model lacks is refused here at all.
//   3. Optional, listening only (SAME_VOICE="clip=sample ..."): is a clip recorded on this
//      model the same speaker as the studio's sample of that voice?
//
// Usage: LIVE_KEY=... node scripts/agents/live_lock_probe.mjs setups-dir out-dir
// Writes out-dir/lock.json. Exit 1 when a setup or a real voice is refused.

import fs from 'node:fs';
import path from 'node:path';

const KEY = process.env.LIVE_KEY || '';
const [SETUPS = 'setups', OUT = 'out'] = process.argv.slice(2);
const API = 'https://generativelanguage.googleapis.com/v1beta';
const WS = 'wss://generativelanguage.googleapis.com/ws/google.ai.generativelanguage.v1beta.GenerativeService.BidiGenerateContentConstrained';
// GeminiTtsProvider::VOICES: the voices a library speaker can have on a live call.
const VOICES = ('Zephyr Puck Charon Kore Fenrir Leda Orus Aoede Callirrhoe Autonoe Enceladus Iapetus Umbriel Algieba Despina Erinome '
  + 'Gacrux Laomedeia Achernar Achird Algenib Alnilam Pulcherrima Rasalgethi Sadachbia Sadaltager Schedar Sulafat Vindemiatrix Zubenelgenubi').split(' ');
const MADE_UP = 'NoSuchVoice-zz9';

if (!KEY) { console.error('LIVE_KEY is not set'); process.exit(1); }
fs.mkdirSync(OUT, { recursive: true });

/** A key with the whole setup locked inside, as GeminiClient::liveToken asks for it. */
async function lockedKey(setup) {
  const now = Date.now();
  const res = await fetch(`${API}/auth_tokens`, {
    method: 'POST',
    headers: { 'x-goog-api-key': KEY, 'Content-Type': 'application/json' },
    body: JSON.stringify({
      uses: 1,
      expireTime: new Date(now + 10 * 60000).toISOString(),
      newSessionExpireTime: new Date(now + 90000).toISOString(),
      bidiGenerateContentSetup: setup,
    }),
  });
  const text = await res.text();
  if (!res.ok) throw new Error(`key HTTP ${res.status}: ${text.slice(0, 300)}`);
  const name = JSON.parse(text).name;
  if (!name) throw new Error('the key reply had no name');
  return name;
}

/** Locks the setup in a key and opens the session as the browser does. Nothing is said to it. */
async function opens(setup) {
  let token;
  try { token = await lockedKey(setup); } catch (e) { return { ok: false, why: String(e.message || e) }; }
  return new Promise((resolve) => {
    const ws = new WebSocket(`${WS}?access_token=${encodeURIComponent(token)}`);
    let done = false;
    const end = (r) => { if (done) return; done = true; clearTimeout(timer); try { ws.close(); } catch {} resolve(r); };
    const timer = setTimeout(() => end({ ok: false, why: 'no answer in 15 seconds' }), 15000);
    ws.onopen = () => ws.send(JSON.stringify({ setup: { model: setup.model } }));
    ws.onmessage = async (ev) => {
      const raw = typeof ev.data === 'string' ? ev.data : Buffer.from(await ev.data.arrayBuffer()).toString('utf8');
      try { if (JSON.parse(raw).setupComplete) end({ ok: true }); } catch {}
    };
    ws.onerror = (e) => end({ ok: false, why: `socket error: ${e?.message || 'unknown'}` });
    ws.onclose = (e) => end({ ok: false, why: `closed ${e.code} ${String(e.reason || '').slice(0, 240)}` });
  });
}

const results = { ran_at: new Date().toISOString(), setups: [], voices: [], same_voice: [] };
let failed = 0;

// 1. The agents' own setups.
let model = null;
for (const file of fs.readdirSync(SETUPS).filter((f) => f.endsWith('.json')).sort()) {
  const setup = JSON.parse(fs.readFileSync(path.join(SETUPS, file), 'utf8'));
  model = model || setup.model;
  const speech = setup.generationConfig?.speechConfig || {};
  const r = await opens(setup);
  if (!r.ok) failed++;
  results.setups.push({ setup: file, model: setup.model, voice: speech.voiceConfig?.prebuiltVoiceConfig?.voiceName, language_code: speech.languageCode ?? null, tools: (setup.tools?.[0]?.functionDeclarations || []).map((t) => t.name), ...r });
  console.log(`${file} (${setup.model}, ${speech.voiceConfig?.prebuiltVoiceConfig?.voiceName}, language ${speech.languageCode ?? 'not set'}): ${r.ok ? 'the call opens' : 'REFUSED: ' + r.why}`);
}

// 2. Every voice by name.
for (const voice of [...VOICES, MADE_UP]) {
  const r = await opens({
    model,
    generationConfig: { responseModalities: ['AUDIO'], speechConfig: { voiceConfig: { prebuiltVoiceConfig: { voiceName: voice } }, languageCode: 'ar' } },
    systemInstruction: { parts: [{ text: 'You answer callers briefly.' }] },
  });
  if (!r.ok && voice !== MADE_UP) failed++;
  results.voices.push({ voice, ...r });
  console.log(`voice ${voice}: ${r.ok ? 'taken' : 'refused: ' + r.why}`);
}
const madeUp = results.voices.find((v) => v.voice === MADE_UP);
results.names_are_checked = !madeUp.ok;
console.log(madeUp.ok
  ? 'A made-up voice name is taken too: opening a call does not prove a voice exists. Only listening does.'
  : 'A made-up voice name is refused: the voices taken above exist on this model.');

// 3. The same speaker? (listening only)
const SAME = { type: 'OBJECT', properties: { same: { type: 'BOOLEAN' }, confidence: { type: 'NUMBER', description: '0 to 1' }, why: { type: 'STRING' } }, required: ['same', 'confidence', 'why'] };
const part = (f) => ({ inlineData: { mimeType: f.endsWith('.mp3') ? 'audio/mp3' : 'audio/wav', data: fs.readFileSync(f).toString('base64') } });
for (const pair of (process.env.SAME_VOICE || '').split(/\s+/).filter(Boolean)) {
  const [a, b] = pair.split('=');
  if (!fs.existsSync(a) || !fs.existsSync(b)) { results.same_voice.push({ a, b, error: 'missing file' }); console.log(`same voice? ${a} vs ${b}: a file is missing`); continue; }
  let answer = { error: 'no model answered' };
  for (const m of ['gemini-3.8-flash', 'gemini-3.6-flash']) {
    const res = await fetch(`${API}/models/${m}:generateContent`, {
      method: 'POST', headers: { 'x-goog-api-key': KEY, 'Content-Type': 'application/json' },
      body: JSON.stringify({
        contents: [{ role: 'user', parts: [{ text: 'Two recordings follow. Is it the same speaker (the same voice: timbre, pitch, age, gender), whatever the words, the dialect or the recording quality? Judge the voice only.' }, part(a), part(b)] }],
        generationConfig: { responseMimeType: 'application/json', responseSchema: SAME, temperature: 0.1 },
      }),
    });
    const text = await res.text();
    if (!res.ok) continue;
    try { answer = { by: m, ...JSON.parse(JSON.parse(text).candidates[0].content.parts[0].text) }; break; } catch { /* the next model */ }
  }
  results.same_voice.push({ a, b, ...answer });
  console.log(`same voice? ${a} vs ${b}: ${JSON.stringify(answer)}`);
}

fs.writeFileSync(path.join(OUT, 'lock.json'), JSON.stringify(results, null, 2));
console.log(failed ? `${failed} refused` : 'every setup and voice opened');
process.exit(failed ? 1 : 0);
