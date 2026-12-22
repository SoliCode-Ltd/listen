"""Measures where things sit on full-size stills of the film, per format.

Type scenes (on the paper): every line of ink, its centre against the frame's centre and its edges
against the format's safe insets. Studio scenes: the panel (or the editor card) and the caption chip,
each against the frame's centre and the insets. Prints one row per thing and a list of problems.

  python3 -I measure.py <stills dir> <format> <beat:kind> [<beat:kind> ...]     kind = type | ui
"""
import sys
import numpy as np
from PIL import Image

PERIOD, OFFSET = 0.625, 0.0016
PAPER = np.array([0xFD, 0xFC, 0xFC])
DIM = np.array([0x78, 0x76, 0x83])
# What must stay clear of each edge: (top, right, bottom, left). The vertical cut keeps the bands that
# phone apps draw over (their top bar; the caption and buttons at the bottom).
SAFE = {'16x9': (60, 80, 60, 80), '1x1': (48, 48, 48, 48), '9x16': (250, 60, 430, 60)}
TYPE_TOL, BOX_TOL = 6, 2   # px: a line of type is centred by its advance, so its ink may sit a few px off


def runs(mask, gap=10, least=3):
    """Contiguous stretches of True in a 1-D mask, joined across short gaps."""
    idx = np.flatnonzero(mask)
    if idx.size == 0:
        return []
    out, a, prev = [], idx[0], idx[0]
    for i in idx[1:]:
        if i - prev > gap:
            out.append((a, prev)); a = i
        prev = i
    out.append((a, prev))
    return [r for r in out if r[1] - r[0] + 1 >= least]


def main():
    folder, fmt, specs = sys.argv[1], sys.argv[2], sys.argv[3:]
    top, right, bottom, left = SAFE[fmt]
    problems = []
    for spec in specs:
        beat, kind = spec.split(':')
        t = float(beat) * PERIOD + OFFSET
        suffix = '' if fmt == '16x9' else '_' + fmt
        img = np.asarray(Image.open(f'{folder}/t{t:.3f}{suffix}.png').convert('RGB')).astype(int)
        H, W, _ = img.shape
        cx = W / 2
        if kind == 'type':
            # Lines of type: dark or coloured ink only, so the soft tint behind a highlighted word (which hangs
            # outside its line on purpose) is not read as part of the line. Marks and dots are narrow: not lines.
            diff = np.abs(img - PAPER).max(axis=2)
            ink, soft = diff > 48, diff > 14
            for (y0, y1) in runs(ink.sum(axis=1) > 0, gap=6):
                cols = np.flatnonzero(ink[y0:y1 + 1].sum(axis=0) > 0)
                x0, x1 = cols[0], cols[-1]
                if x1 - x0 < 150: continue
                off = (x0 + x1 + 1) / 2 - cx
                flag = []
                if abs(off) > TYPE_TOL: flag.append(f'off-centre {off:+.1f}')
                print(f'  {fmt} beat {beat:>5} line  y {y0:4d}-{y1:4d}  x {x0:4d}-{x1:4d}  w {x1 - x0 + 1:4d}  centre {off:+5.1f}  {"; ".join(flag)}')
                if flag: problems.append(f'{fmt} beat {beat} line at y {y0}: ' + '; '.join(flag))
            ys, xs = np.flatnonzero(soft.sum(axis=1) > 0), np.flatnonzero(soft.sum(axis=0) > 0)
            flag = []
            if xs[0] < left or xs[-1] > W - right: flag.append('past a side inset')
            if ys[0] < top or ys[-1] > H - bottom: flag.append('past the top or bottom inset')
            print(f'  {fmt} beat {beat:>5} block y {ys[0]:4d}-{ys[-1]:4d}  x {xs[0]:4d}-{xs[-1]:4d}  middle y {(ys[0] + ys[-1]) / 2:6.1f}  {"; ".join(flag)}')
            if flag: problems.append(f'{fmt} beat {beat} block: ' + '; '.join(flag))
        else:
            # Vertical cut only: the caption chip over the panel, and the panel (or the editor card) itself.
            white = (img.min(axis=2) >= 254)
            for name, ya, yb in (('chip ', 250, 440), ('panel', 441, H)):
                band = white[ya:yb]
                rows = np.flatnonzero(band.sum(axis=1) > 150)
                if rows.size == 0:
                    print(f'  {fmt} beat {beat:>5} {name} none'); continue
                y0, y1 = ya + rows[0], ya + rows[-1]
                cols = np.flatnonzero(white[y0:y1 + 1].sum(axis=0) > 0.25 * (y1 - y0 + 1))
                x0, x1 = cols[0], cols[-1]
                off = (x0 + x1 + 1) / 2 - cx
                flag = []
                if abs(off) > BOX_TOL: flag.append(f'off-centre {off:+.1f}')
                if x0 < 16 or x1 > W - 16: flag.append('past the side gutter')
                if y0 < top or y1 > H - bottom: flag.append('past the top or bottom inset')
                print(f'  {fmt} beat {beat:>5} {name} y {y0:4d}-{y1:4d}  x {x0:4d}-{x1:4d}  w {x1 - x0 + 1:4d} h {y1 - y0 + 1:4d}  centre {off:+5.1f}  {"; ".join(flag)}')
                if flag: problems.append(f'{fmt} beat {beat} {name.strip()}: ' + '; '.join(flag))
    print('PROBLEMS:', len(problems))
    for p in problems: print('  -', p)


main()
