// Is every agent voice still its own speaker on the live model? (ops only, run by
// .github/workflows/agent-voice-test.yml with test=voices.)
//
// Opening a call does not prove a voice exists: the live model takes a made-up voice name too
// (live_lock_probe.mjs). So each voice says one short sentence on the model the agents use,
// with the Arabic language set as an Arabic agent's call sets it, and a text model that only
// listens says whether the clip is the same speaker as the studio's sample of that voice.
//
// Two checks on the listener itself, so that "the same" means something:
//   - a made-up voice name says the line first: what a voice the model lacks falls back to.
//     Each clip is then also asked: the same speaker as that fallback?
//   - each clip is also compared with another voice's sample, where the right answer is no.
//
//   out/voice-<name>.wav   what each voice said, 24 kHz mono
//   out/voices.json        seconds made, and for each voice: same speaker or not, and why
//
// The same voices on another model, to tell a voice that changed from a listener that is hard
// to please: LIVE_MODEL=gemini-3.8-live CODE=none ONLY="Kore Leda" TAG=old makes
// out/voice-Kore-old.wav the way calls were set up before, and each is also compared with the
// untagged clip of the same voice in CLIPS (the same line on the agents' model).
//
// ASK=gender makes no audio at all: each clip kept in CLIPS and that voice's studio sample are
// each asked "a man or a woman?", and a voice whose answers differ is listed.
//
// CLIPS (a folder, default "clips"): a voice-<name>.mp3 already there, from an earlier run, is
// listened to again and not made again, so the listening can be repeated with no new audio.
//
// Usage: LIVE_KEY=... node scripts/agents/live_voices_check.mjs samples.json out
// samples.json maps a voice to its studio samples: {"Kore": ["public/audio/voice-previews/ar-lamya.mp3", ...]}.
// The first is the one compared; the next two are a second opinion when the answer is no.
// BUDGET_SECONDS (110) stops it: voices not reached are listed, never made. SKIP names voices
// already heard. About three seconds of audio a voice.

import fs from 'node:fs';
import path from 'node:path';

const KEY = process.env.LIVE_KEY || '';
const [SAMPLES = 'samples.json', OUT = 'out'] = process.argv.slice(2);
const MODEL = process.env.LIVE_MODEL || 'gemini-4-live';
const BUDGET = Math.max(5, parseFloat(process.env.BUDGET_SECONDS || '110'));
const SKIP = (process.env.SKIP || '').split(/[\s,]+/).filter(Boolean);
const ONLY = (process.env.ONLY || '').split(/[\s,]+/).filter(Boolean);
const CODE = ['', 'none'].includes(process.env.CODE ?? 'ar') ? null : (process.env.CODE ?? 'ar');
const TAG = process.env.TAG ? `-${process.env.TAG}` : '';
const CLIPS = process.env.CLIPS || 'clips';
const MADE_UP = 'NoSuchVoice-zz9';
// SAY=en: an English line, for the voices only English agents can have.
const LINE = process.env.SAY === 'en' ? 'Hello, thanks for calling. How can I help you today?' : 'أهلاً وسهلاً، معك فريق خدمة العملاء.';
const API = 'https://generativelanguage.googleapis.com/v1beta';
const WS = 'wss://generativelanguage.googleapis.com/ws/google.ai.generativelanguage.v1beta.GenerativeService.BidiGenerateContentConstrained';

if (!KEY) { console.error('LIVE_KEY is not set'); process.exit(1); }
fs.mkdirSync(OUT, { recursive: true });
const samples = Object.fromEntries(Object.entries(JSON.parse(fs.readFileSync(SAMPLES, 'utf8'))).map(([v, f]) => [v, [].concat(f)]));

function wav(pcm, rate = 24000) {
  const h = Buffer.alloc(44);
  h.write('RIFF', 0); h.writeUInt32LE(36 + pcm.length, 4); h.write('WAVE', 8);
  h.write('fmt ', 12); h.writeUInt32LE(16, 16); h.writeUInt16LE(1, 20); h.writeUInt16LE(1, 22);
  h.writeUInt32LE(rate, 24); h.writeUInt32LE(rate * 2, 28); h.writeUInt16LE(2, 32); h.writeUInt16LE(16, 34);
  h.write('data', 36); h.writeUInt32LE(pcm.length, 40);
  return Buffer.concat([h, pcm]);
}

/** One locked session: the voice says the line once. Cut off at eight seconds, whatever it says. */
async function say(voice) {
  const kept = path.join(CLIPS, `voice-${voice}${TAG}.mp3`);
  if (fs.existsSync(kept)) {
    fs.copyFileSync(kept, path.join(OUT, `voice-${voice}${TAG}.mp3`));
    return { voice, audio_seconds: 0, said: '', error: null, reused: true, clip: path.join(OUT, `voice-${voice}${TAG}.mp3`) };
  }
  const setup = {
    model: `models/${MODEL}`,
    generationConfig: { responseModalities: ['AUDIO'], speechConfig: { voiceConfig: { prebuiltVoiceConfig: { voiceName: voice } }, ...(CODE ? { languageCode: CODE } : {}) } },
    systemInstruction: { parts: [{ text: 'Say exactly the words the user gives you, once, and nothing else.' }] },
    outputAudioTranscription: {},
  };
  const out = { voice, audio_seconds: 0, said: '', error: null };
  const now = Date.now();
  const res = await fetch(`${API}/auth_tokens`, {
    method: 'POST',
    headers: { 'x-goog-api-key': KEY, 'Content-Type': 'application/json' },
    body: JSON.stringify({ uses: 1, expireTime: new Date(now + 10 * 60000).toISOString(), newSessionExpireTime: new Date(now + 90000).toISOString(), bidiGenerateContentSetup: setup }),
  });
  const text = await res.text();
  if (!res.ok) { out.error = `key HTTP ${res.status}: ${text.slice(0, 200)}`; return out; }
  const token = JSON.parse(text).name;
  return new Promise((resolve) => {
    const ws = new WebSocket(`${WS}?access_token=${encodeURIComponent(token)}`);
    const chunks = [];
    let bytes = 0;
    let done = false;
    const end = () => {
      if (done) return;
      done = true;
      clearTimeout(timer);
      const pcm = Buffer.concat(chunks);
      out.audio_seconds = +(pcm.length / 48000).toFixed(2);
      if (pcm.length) { out.clip = path.join(OUT, `voice-${voice}${TAG}.wav`); fs.writeFileSync(out.clip, wav(pcm)); }
      try { ws.close(); } catch {}
      resolve(out);
    };
    const timer = setTimeout(() => { out.error = out.error || 'timed out'; end(); }, 30000);
    ws.onopen = () => ws.send(JSON.stringify({ setup: { model: setup.model } }));
    ws.onmessage = async (ev) => {
      const raw = typeof ev.data === 'string' ? ev.data : Buffer.from(await ev.data.arrayBuffer()).toString('utf8');
      let m;
      try { m = JSON.parse(raw); } catch { return; }
      if (m.setupComplete) { ws.send(JSON.stringify({ realtimeInput: { text: LINE } })); return; }
      const sc = m.serverContent;
      if (!sc) return;
      for (const p of sc.modelTurn?.parts || []) {
        if (p.inlineData?.data) { const b = Buffer.from(p.inlineData.data, 'base64'); chunks.push(b); bytes += b.length; }
      }
      if (sc.outputTranscription?.text) out.said += sc.outputTranscription.text;
      if (bytes > 8 * 48000) { out.error = 'cut off at eight seconds'; end(); return; }
      if (sc.turnComplete && chunks.length) setTimeout(end, 500);
    };
    ws.onerror = (e) => { out.error = out.error || `socket error: ${e?.message || 'unknown'}`; };
    ws.onclose = (e) => { if (![1000, 1005].includes(e.code) && !out.error && !done) out.error = `closed ${e.code} ${String(e.reason || '').slice(0, 200)}`; end(); };
  });
}

const SAME = { type: 'OBJECT', properties: { same: { type: 'BOOLEAN' }, confidence: { type: 'NUMBER', description: '0 to 1' }, why: { type: 'STRING' } }, required: ['same', 'confidence', 'why'] };
const part = (f) => ({ inlineData: { mimeType: f.endsWith('.mp3') ? 'audio/mp3' : 'audio/wav', data: fs.readFileSync(f).toString('base64') } });

/** A text model listens to both: the same speaker? It only listens. */
async function sameSpeaker(a, b) {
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
    try { return { by: m, ...JSON.parse(JSON.parse(text).candidates[0].content.parts[0].text) }; } catch { /* the next model */ }
  }
  return { error: 'no model answered' };
}

// A man or a woman? Listening only: clips from an earlier run against the studio's samples.
if (process.env.ASK === 'gender') {
  const WHO = { type: 'OBJECT', properties: { speaker: { type: 'STRING', enum: ['man', 'woman', 'unclear'] } }, required: ['speaker'] };
  const who = async (f) => {
    for (const m of ['gemini-3.8-flash', 'gemini-3.6-flash']) {
      const res = await fetch(`${API}/models/${m}:generateContent`, {
        method: 'POST', headers: { 'x-goog-api-key': KEY, 'Content-Type': 'application/json' },
        body: JSON.stringify({ contents: [{ role: 'user', parts: [{ text: 'One recording follows. Is the speaker a man or a woman? Judge the voice only.' }, part(f)] }], generationConfig: { responseMimeType: 'application/json', responseSchema: WHO, temperature: 0 } }),
      });
      const text = await res.text();
      if (!res.ok) continue;
      try { return JSON.parse(JSON.parse(text).candidates[0].content.parts[0].text).speaker; } catch { /* the next model */ }
    }
    return 'not judged';
  };
  const rows = [];
  for (const voice of Object.keys(samples)) {
    const clip = path.join(CLIPS, `voice-${voice}${TAG}.mp3`);
    if (!fs.existsSync(clip)) { console.log(`${voice}: no clip kept`); continue; }
    const row = { voice, clip: await who(clip), sample: fs.existsSync(samples[voice][0]) ? await who(samples[voice][0]) : 'no sample' };
    rows.push(row);
    console.log(`${voice}: the call's clip is a ${row.clip}, the studio sample a ${row.sample}${row.clip !== row.sample ? '  <-- DIFFERENT' : ''}`);
  }
  fs.writeFileSync(path.join(OUT, 'voices.json'), JSON.stringify({ ran_at: new Date().toISOString(), asked: 'gender', rows }, null, 2));
  console.log(`done: ${rows.length} voices asked, no audio made; a man in one and a woman in the other: ${rows.filter((r) => r.clip !== r.sample).map((r) => r.voice).join(', ') || 'none'}`);
  process.exit(0);
}

const results = { ran_at: new Date().toISOString(), model: MODEL, language_code: CODE, budget_seconds: BUDGET, seconds: 0, fallback: null, voices: [], not_reached: [] };
const all = Object.keys(samples);
const names = all.filter((v) => !SKIP.includes(v) && (!ONLY.length || ONLY.includes(v)));
const verdict = (s) => (!s ? 'not asked' : s.error ? 'not judged: ' + s.error : `${s.same ? 'yes' : 'no'} (${s.confidence})`);

// What a voice the model lacks sounds like (not asked again when only some voices are heard).
const fb = ONLY.length ? { voice: MADE_UP, audio_seconds: 0, said: '', error: 'not asked' } : await say(MADE_UP);
results.seconds = +(results.seconds + fb.audio_seconds).toFixed(2);
results.fallback = fb;
console.log(`model ${MODEL}, language ${CODE || 'not set'}`);
console.log(`${MADE_UP}: ${fb.reused ? 'kept from an earlier run' : fb.audio_seconds + ' s'}${fb.error ? ' ERROR ' + fb.error : ''}; said ${JSON.stringify(fb.said.trim())}`);

for (const voice of names) {
  // The longest a voice may take is eight seconds: never start one that could pass the budget.
  const kept = fs.existsSync(path.join(CLIPS, `voice-${voice}${TAG}.mp3`));
  if (!kept && results.seconds + 8 > BUDGET) { results.not_reached.push(voice); continue; }
  const r = await say(voice);
  results.seconds = +(results.seconds + r.audio_seconds).toFixed(2);
  if (r.clip) {
    const own = samples[voice].filter((f) => fs.existsSync(f));
    r.same_speaker = own.length ? await sameSpeaker(r.clip, own[0]) : { error: `no studio sample at ${samples[voice][0]}` };
    // Someone else, says the listener: what does it say of the voice's other samples?
    if (r.same_speaker.same === false) {
      r.second_opinion = [];
      for (const f of own.slice(1, 3)) r.second_opinion.push({ sample: f, ...(await sameSpeaker(r.clip, f)) });
    }
    // Another voice's sample: the right answer is no.
    const other = all[(all.indexOf(voice) + 7) % all.length];
    r.wrong_pair = { with: other, ...(fs.existsSync(samples[other][0]) ? await sameSpeaker(r.clip, samples[other][0]) : { error: 'no sample' }) };
    if (fb.clip) r.same_as_fallback = await sameSpeaker(r.clip, fb.clip);
    // The same line by the same voice on the agents' model, from an earlier run.
    const twin = path.join(CLIPS, `voice-${voice}.mp3`);
    if (TAG && fs.existsSync(twin)) r.same_as_other_model = await sameSpeaker(r.clip, twin);
  } else if (/No matching speaker voice/.test(r.error || '')) r.missing = true;
  results.voices.push({ ...r, sample: samples[voice][0] });
  const s = r.same_speaker || {};
  console.log(`${voice}: ${r.reused ? 'kept from an earlier run' : r.audio_seconds + ' s'}${r.error ? ' ERROR ' + r.error : ''}; said ${JSON.stringify(r.said.trim())}; its own sample: ${s.same === false ? 'A DIFFERENT SPEAKER' : verdict(s)}${s.why ? ': ' + s.why : ''}${r.second_opinion ? '; its other samples: ' + (r.second_opinion.map((o) => `${path.basename(o.sample)} ${verdict(o)}`).join(', ') || 'none') : ''}; ${r.wrong_pair?.with}'s sample (should be no): ${verdict(r.wrong_pair)}; the fallback: ${verdict(r.same_as_fallback)}${r.same_as_other_model ? `; THE SAME LINE ON THE OTHER MODEL: ${verdict(r.same_as_other_model)}: ${r.same_as_other_model.why || ''}` : ''}`);
}

fs.writeFileSync(path.join(OUT, 'voices.json'), JSON.stringify(results, null, 2));
const heard = results.voices.filter((v) => v.clip);
const names_of = (f) => heard.filter(f).map((v) => v.voice).join(', ') || 'none';
console.log(`done: ${heard.length} voices heard, ${results.seconds} seconds of audio made in this run`);
console.log(`  not the speaker of its own sample: ${names_of((v) => v.same_speaker?.same === false)}`);
console.log(`  and not of its other samples either: ${names_of((v) => v.same_speaker?.same === false && !(v.second_opinion || []).some((o) => o.same === true))}`);
console.log(`  the listener wrongly said "same" for another voice's sample: ${heard.filter((v) => v.wrong_pair?.same === true).length} of ${heard.filter((v) => typeof v.wrong_pair?.same === 'boolean').length} (${names_of((v) => v.wrong_pair?.same === true)})`);
console.log(`  the same speaker as the fallback: ${names_of((v) => v.same_as_fallback?.same === true)}`);
if (TAG) console.log(`  the same speaker as on the other model: ${names_of((v) => v.same_as_other_model?.same === true)}; not the same: ${names_of((v) => v.same_as_other_model?.same === false)}`);
console.log(`  silent: ${results.voices.filter((v) => !v.clip).map((v) => v.voice).join(', ') || 'none'}; not reached: ${results.not_reached.join(', ') || 'none'}`);
process.exit(0);
