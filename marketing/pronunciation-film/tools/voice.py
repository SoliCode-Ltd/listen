"""Builds the film's voice track and the loudness curves its bars follow, from the recorded words.

Run from this film's folder (marketing/pronunciation-film):  python3 tools/voice.py
Writes nutq/audio/vo.wav and nutq/assets/voice.json. Each word starts on its beat (nutq/beats.json).
"""
import array, json, math, os, struct, subprocess, wave

R = 48000
A = os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', 'nutq') + os.sep
CLIPS = (('ilm', 'ar-ilm.mp3'), ('alam', 'ar-alam.mp3'), ('alima', 'ar-alima.mp3'), ('umr', 'ar-umr.wav'), ('umar', 'ar-umar.wav'))
PLAYS = [('ilm', 2), ('alam', 4), ('alima', 6), ('alam', 22), ('umr', 26), ('umar', 28), ('umar', 37)]   # the word, the beat
MATCHED = ('umr', 'umar')   # recorded apart from the first three: brought to their level

beats = json.load(open(A + 'beats.json'))
period, offset, dur = beats['period'], beats['offset'], beats['duration']


def decode(name):
    raw = subprocess.run(['ffmpeg', '-v', 'error', '-i', A + 'audio/' + name, '-ac', '1', '-ar', str(R), '-f', 'f32le', '-'], capture_output=True).stdout
    x = array.array('f', raw)
    n = int(0.006 * R)   # a 6 ms fade at both ends: no click where a clip was trimmed tight
    for i in range(min(n, len(x))):
        g = i / n; x[i] *= g; x[len(x) - 1 - i] *= g
    return x


clips = {}
for key, file in CLIPS:
    x = decode(file); n = len(x); fps = 120; hop = R // fps; win = hop * 2
    env = []
    for i in range(0, n, hop):
        seg = x[max(0, i - win // 2):i + win // 2]; env.append(math.sqrt(sum(v * v for v in seg) / max(1, len(seg))))
    pk = max(env) or 1; env = [round(min(1, v / pk), 3) for v in env]
    onset = next((i for i, v in enumerate(env) if v > 0.12), 0) / fps
    clips[key] = {'fps': fps, 'env': env, 'onset': round(onset, 3), 'seconds': round(n / R, 3), '_pcm': x, '_peak': max(abs(v) for v in x)}

ref = sum(clips[k]['_peak'] for k, _ in CLIPS if k not in MATCHED) / (len(CLIPS) - len(MATCHED))
out = array.array('f', [0.0]) * int(dur * R)
plays = []
for key, beat in PLAYS:
    c = clips[key]; start = offset + beat * period + 0.04 - c['onset']; i0 = int(round(start * R))
    g = ref / c['_peak'] if key in MATCHED else 1.0
    for i, v in enumerate(c['_pcm']):
        j = i0 + i
        if 0 <= j < len(out): out[j] += v * g
    plays.append({'clip': key, 'beat': beat, 'start': round(start, 4)})
pk = max(abs(v) for v in out); g = min(1.0, 0.89 / pk) if pk > 0 else 1
w = wave.open(A + 'audio/vo.wav', 'wb'); w.setnchannels(2); w.setsampwidth(2); w.setframerate(R)
frames = bytearray()
for v in out:
    s = int(max(-1, min(1, v * g)) * 32767); frames += struct.pack('<hh', s, s)
w.writeframes(bytes(frames)); w.close()
json.dump({'clips': {k: {kk: vv for kk, vv in c.items() if not kk.startswith('_')} for k, c in clips.items()}, 'plays': plays}, open(A + 'assets/voice.json', 'w'))
print('vo.wav', round(len(out) / R, 2), 's;', [(p['clip'], p['beat']) for p in plays])
