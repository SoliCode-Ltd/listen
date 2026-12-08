// Side-by-side of how one agent's live voice sounds (ops only, run by
// .github/workflows/agent-voice-test.yml with test=compare).
//
// A member's test call (December 2026): "it's not natural". The call setup never told the
// voice which language it speaks, and the voice's makers say a voice without it is shaped as
// US English, which can override the accent the instructions ask for. This asks the same agent
// the same two questions in three setups and keeps each reply for the owner's ear:
//
//   a  the setup as the agents use it today
//   b  today's model, told the language it speaks (speechConfig.languageCode)
//   c  the newest live model, told the language too
//
// Before any audio it finds out, without making a sound, which language codes each model
// takes (a setup either completes or is refused). Then:
//   out/<a|b|c>-<turn>.wav   each reply, 24 kHz mono
//   out/results.json         what was taken and refused, the delay to the first sound, the
//                            words said, and a native listener's notes on each clip (a text
//                            model that only listens)
//
// Usage: LIVE_KEY=... node scripts/agents/live_voice_compare.mjs setup.json out
// setup.json is one agent's setup from `php artisan agents:live-setup`. Needs Node 22+.
// Makes about a minute of audio.

import fs from 'node:fs';
import path from 'node:path';

const KEY = process.env.LIVE_KEY || '';
const [SETUP = 'setup.json', OUT = 'out'] = process.argv.slice(2);
const NEWEST = process.env.NEWEST_MODEL || 'gemini-4-live';
// The codes to try, best first: the one the API's own list has, then the regional ones.
const CODES = (process.env.CODES || 'ar ar-EG ar-JO ar-XA').split(/\s+/).filter(Boolean);
const DIALECT = process.env.DIALECT_NAME || 'Jordanian Arabic (Amman)';
const TURNS = (process.env.TURNS || 'مرحبا، قديش الرصيد اللي ضايل بحسابي؟|طيب، شو الباقات اللي عندكم وقديش أسعارها؟').split('|');
const API = 'https://generativelanguage.googleapis.com/v1beta';
const WS = 'wss://generativelanguage.googleapis.com/ws/google.ai.generativelanguage.v1beta.GenerativeService.BidiGenerateContentConstrained';

if (!KEY) { console.error('LIVE_KEY is not set'); process.exit(1); }
fs.mkdirSync(OUT, { recursive: true });
const base = JSON.parse(fs.readFileSync(SETUP, 'utf8'));

function wav(pcm, rate = 24000) {
  const h = Buffer.alloc(44);
  h.write('RIFF', 0); h.writeUInt32LE(36 + pcm.length, 4); h.write('WAVE', 8);
  h.write('fmt ', 12); h.writeUInt32LE(16, 16); h.writeUInt16LE(1, 20); h.writeUInt16LE(1, 22);
  h.writeUInt32LE(rate, 24); h.writeUInt32LE(rate * 2, 28); h.writeUInt16LE(2, 32); h.writeUInt16LE(16, 34);
  h.write('data', 36); h.writeUInt32LE(pcm.length, 40);
  return Buffer.concat([h, pcm]);
}

async function mintToken() {
  const now = Date.now();
  const res = await fetch(`${API}/auth_tokens`, {
    method: 'POST',
    headers: { 'x-goog-api-key': KEY, 'Content-Type': 'application/json' },
    body: JSON.stringify({
      uses: 1,
      expireTime: new Date(now + 10 * 60 * 1000).toISOString(),
      newSessionExpireTime: new Date(now + 2 * 60 * 1000).toISOString(),
    }),
  });
  const body = await res.text();
  if (!res.ok) throw new Error(`token HTTP ${res.status}: ${body.slice(0, 300)}`);
  const name = JSON.parse(body).name;
  if (!name) throw new Error('token reply had no name');
  return name;
}

/** The agent's setup with another model and, when given, the language its voice speaks. */
function variant(model, code, slim = false) {
  const s = JSON.parse(JSON.stringify(base));
  s.model = model.startsWith('models/') ? model : `models/${model}`;
  if (code) s.generationConfig.speechConfig.languageCode = code;
  if (slim) {
    // The least a call needs, for a model that refuses one of the other settings.
    return { model: s.model, generationConfig: s.generationConfig, systemInstruction: s.systemInstruction, outputAudioTranscription: {} };
  }
  return s;
}

/** Is this setup taken? Opens a session, sends the setup and waits for its answer: no audio is made. */
async function probe(setup) {
  let token;
  try { token = await mintToken(); } catch (e) { return { ok: false, why: String(e.message || e) }; }
  return new Promise((resolve) => {
    const ws = new WebSocket(`${WS}?access_token=${encodeURIComponent(token)}`);
    let done = false;
    const end = (r) => { if (done) return; done = true; clearTimeout(timer); try { ws.close(); } catch {} resolve(r); };
    const timer = setTimeout(() => end({ ok: false, why: 'no answer in 15 seconds' }), 15000);
    ws.onopen = () => ws.send(JSON.stringify({ setup }));
    ws.onmessage = async (ev) => {
      const raw = typeof ev.data === 'string' ? ev.data : Buffer.from(await ev.data.arrayBuffer()).toString('utf8');
      try { if (JSON.parse(raw).setupComplete) end({ ok: true }); } catch {}
    };
    ws.onerror = (e) => end({ ok: false, why: `socket error: ${e?.message || 'unknown'}` });
    ws.onclose = (e) => end({ ok: false, why: `closed ${e.code} ${String(e.reason || '').slice(0, 240)}` });
  });
}

/** One call: the caller's lines are typed, the agent answers with its live voice, and the answers are kept. */
async function call(id, setup) {
  const token = await mintToken();
  return new Promise((resolve) => {
    const result = { id, model: setup.model, language_code: setup.generationConfig?.speechConfig?.languageCode ?? null, turns: [], error: null };
    const ws = new WebSocket(`${WS}?access_token=${encodeURIComponent(token)}`);
    let turn = -1;
    let cur = null;
    const timer = setTimeout(() => { result.error = result.error || 'timed out'; try { ws.close(); } catch {} }, 90000);

    const next = () => {
      if (cur) {
        const pcm = Buffer.concat(cur.chunks);
        const file = `${id}-${turn + 1}.wav`;
        fs.writeFileSync(path.join(OUT, file), wav(pcm));
        result.turns.push({ asked: cur.asked, file, said: cur.said.trim(), first_sound_ms: cur.firstSound, done_ms: cur.done, audio_seconds: +(pcm.length / 48000).toFixed(2) });
      }
      turn++;
      if (turn >= TURNS.length) { clearTimeout(timer); ws.close(); return; }
      cur = { asked: TURNS[turn], chunks: [], said: '', firstSound: null, done: null, sent: performance.now() };
      ws.send(JSON.stringify({ realtimeInput: { text: TURNS[turn] } }));
    };

    ws.onopen = () => ws.send(JSON.stringify({ setup }));
    ws.onmessage = async (ev) => {
      const raw = typeof ev.data === 'string' ? ev.data : Buffer.from(await ev.data.arrayBuffer()).toString('utf8');
      let msg;
      try { msg = JSON.parse(raw); } catch { return; }
      if (msg.setupComplete) { next(); return; }
      // A tool the agent calls gets a plain answer, so the call goes on.
      if (msg.toolCall?.functionCalls?.length) {
        ws.send(JSON.stringify({ toolResponse: { functionResponses: msg.toolCall.functionCalls.map((f) => ({ id: f.id, name: f.name, response: { result: 'ok' } })) } }));
        return;
      }
      const sc = msg.serverContent;
      if (!sc || !cur) return;
      for (const p of sc.modelTurn?.parts || []) {
        if (p.inlineData?.data) {
          if (cur.firstSound === null) cur.firstSound = Math.round(performance.now() - cur.sent);
          cur.chunks.push(Buffer.from(p.inlineData.data, 'base64'));
        }
      }
      if (sc.outputTranscription?.text) cur.said += sc.outputTranscription.text;
      if (sc.turnComplete) {
        // A turn with no sound yet (a tool call's own turn) is not the reply: wait for the spoken one.
        if (!cur.chunks.length) return;
        cur.done = Math.round(performance.now() - cur.sent);
        setTimeout(next, 600);
      }
    };
    ws.onerror = (e) => { result.error = `socket error: ${e?.message || 'unknown'}`; };
    ws.onclose = (e) => {
      clearTimeout(timer);
      if (e.code !== 1000 && e.code !== 1005 && !result.error) result.error = `closed ${e.code} ${String(e.reason || '').slice(0, 240)}`;
      resolve(result);
    };
  });
}

const HEARD = {
  type: 'OBJECT',
  properties: {
    transcript: { type: 'STRING', description: 'Exactly what is said, in Arabic letters' },
    accent: { type: 'STRING', description: 'How the speaker sounds to a native: a native of this dialect, a native of another Arabic dialect (which), or a foreigner speaking Arabic (what accent)' },
    human: { type: 'INTEGER', description: '1 to 10: how much it sounds like a real person talking on the phone (10) and not a machine or someone reading (1)' },
    machine_signs: { type: 'ARRAY', items: { type: 'STRING' }, description: 'What gives it away as a machine: flat or sing-song melody, even pace, wrong stress, over-clear letters, no breaths or pauses, a reading tone' },
    glitches: { type: 'ARRAY', items: { type: 'STRING' }, description: 'Audio problems: cut words, clicks, stutters, garbled sound' },
  },
  required: ['transcript', 'accent', 'human', 'machine_signs', 'glitches'],
};

/** A text model listens to one clip as a native of the dialect would. It only listens. */
async function listen(file) {
  const prompt = `You are a strict native speaker of ${DIALECT}. This is one reply of an AI assistant on a phone call with a customer. Listen to the SOUND of the voice, not only the words, and judge it as a native listener would. Be specific and short; leave a list empty when there is nothing to report.`;
  for (const model of ['gemini-3.8-flash', 'gemini-3.6-flash']) {
    const res = await fetch(`${API}/models/${model}:generateContent`, {
      method: 'POST',
      headers: { 'x-goog-api-key': KEY, 'Content-Type': 'application/json' },
      body: JSON.stringify({
        contents: [{ role: 'user', parts: [{ text: prompt }, { inlineData: { mimeType: 'audio/wav', data: fs.readFileSync(file).toString('base64') } }] }],
        generationConfig: { responseMimeType: 'application/json', responseSchema: HEARD, temperature: 0.2 },
      }),
    });
    const text = await res.text();
    if (!res.ok) { console.log(`  ${model}: HTTP ${res.status} ${text.slice(0, 160)}`); continue; }
    try { return { by: model, ...JSON.parse(JSON.parse(text).candidates[0].content.parts[0].text) }; } catch { /* the next model */ }
  }
  return { error: 'no model answered' };
}

const today = base.model.replace(/^models\//, '');
const results = { ran_at: new Date().toISOString(), today, newest: NEWEST, voice: base.generationConfig?.speechConfig?.voiceConfig?.prebuiltVoiceConfig?.voiceName, probes: [], calls: [] };

// 1. Which language codes each model takes (no audio).
const takes = {};
for (const model of [today, NEWEST]) {
  let slim = false;
  let plain = await probe(variant(model, null));
  if (!plain.ok) {
    const again = await probe(variant(model, null, true));
    if (again.ok) { slim = true; results.probes.push({ model, code: null, ok: false, why: plain.why, note: 'the whole setup was refused; the short one is used' }); plain = again; }
  }
  results.probes.push({ model, code: null, slim, ...plain });
  console.log(`${model} without a language: ${plain.ok ? 'taken' : 'refused: ' + plain.why}${slim ? ' (short setup)' : ''}`);
  takes[model] = { ok: plain.ok, slim, code: null };
  if (!plain.ok) continue;
  for (const code of CODES) {
    const r = await probe(variant(model, code, slim));
    results.probes.push({ model, code, slim, ...r });
    console.log(`${model} with ${code}: ${r.ok ? 'taken' : 'refused: ' + r.why}`);
    if (r.ok && takes[model].code === null) takes[model].code = code;
  }
}

// 2. The three calls.
const plan = [{ id: 'a', model: today, code: null, slim: false }];
if (takes[today].code) plan.push({ id: 'b', model: today, code: takes[today].code, slim: takes[today].slim });
if (takes[NEWEST]?.ok) plan.push({ id: 'c', model: NEWEST, code: takes[NEWEST].code, slim: takes[NEWEST].slim });
for (const p of plan) {
  try {
    const r = await call(p.id, variant(p.model, p.code, p.slim));
    results.calls.push(r);
    console.log(`${p.id} (${p.model}${p.code ? ', ' + p.code : ''}): ${r.error ? 'ERROR ' + r.error : 'ok'}; ` + r.turns.map((t) => `first sound ${t.first_sound_ms} ms, ${t.audio_seconds} s: ${t.said}`).join(' | '));
  } catch (e) {
    results.calls.push({ id: p.id, model: p.model, error: String(e.message || e) });
    console.log(`${p.id}: ERROR ${e.message || e}`);
  }
}

// 3. A native listener's notes on each clip (listening only).
for (const c of results.calls) {
  for (const t of c.turns || []) {
    t.heard = await listen(path.join(OUT, t.file));
    console.log(`${t.file}: human ${t.heard.human ?? '-'}/10; accent: ${t.heard.accent ?? '-'}; signs: ${JSON.stringify(t.heard.machine_signs ?? [])}; glitches: ${JSON.stringify(t.heard.glitches ?? [])}`);
  }
}

fs.writeFileSync(path.join(OUT, 'results.json'), JSON.stringify(results, null, 2));
const seconds = results.calls.flatMap((c) => c.turns || []).reduce((n, t) => n + t.audio_seconds, 0);
console.log(`done: ${results.calls.filter((c) => !c.error).length}/${plan.length} calls, ${seconds.toFixed(1)} seconds of audio`);
process.exit(results.calls.some((c) => !c.error) ? 0 : 1);
