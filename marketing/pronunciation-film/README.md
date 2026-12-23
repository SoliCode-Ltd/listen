# The «النُطق» film

The 30-second film that announces members' own pronunciations (the «النُطق» button in the studio):
one spelling with three readings («علم»), then a name («عمر»), each set in the panel, saved, and heard
in a sentence. Arabic only. Three cuts: wide (16:9), square (1:1) and tall (9:16).

Where it is shown: `public/videos/pronunciation-wide.mp4` and `pronunciation-tall.mp4`, on the page
`/{ar|en}/watch/pronunciation` (`App\Support\SiteVideos`), and as a picture in the newsletter that
announces the button (`scripts/support/newsletter_draft_pronunciations.php`).

## What is here

- `nutq/film.js`: the film, a pure function of time (frame t is `window.seek(t)`), timed in beats.
  `nutq/lib/motion.js` is its drawing kit; `nutq/index.html` loads it.
- `nutq/assets/desk/`: the product's own screens the film moves over (the studio page and each step
  of the panel), with `desk.json`: the box of every element the film points at.
- `nutq/audio/`: the recorded words (`ar-*.mp3`, `ar-*.wav`) and the music (`music.flac`, with its
  beat grid in `nutq/beats.json`).
- `nutq/docs/`: the shot list and the notes of each round of checks.
- `tools/capture.js`: takes the screens again from a copy of the site (set `FILM_BASE`, `FILM_LOGIN`,
  `FILM_PASSWORD`: a test account on a paid plan, never a member's).
- `tools/voice.py`: builds the voice track and the loudness curves the bars follow.
- `tools/measure.py`: measures, on full-size frames, how far each line, panel and caption sits from
  the centre line and from the edges phone apps cover.
- `tools/email-picture.*`: draws the picture the newsletter shows.

## Rendering it again

The film is rendered with the motion-reel kit's scripts (not kept here): from this folder,

    ffmpeg -i nutq/audio/music.flac nutq/audio/music.wav
    python3 tools/voice.py
    node <kit>/scripts/sfx.mjs nutq
    node <kit>/scripts/render.mjs --film nutq --format 16x9 --video-only   # then 1x1, 9x16
    node <kit>/scripts/mix.mjs nutq                                         # out/nutq/final*.mp4

The files on the site are web-sized copies of the finished cuts, at 30 frames a second and H.264
level 4.0 so that older phones decode them too (the finished cuts are 60 frames a second):

    ffmpeg -i final.mp4 -r 30 -c:v libx264 -preset slow -crf 23 -profile:v high -level:v 4.0 -refs 4 -g 60 \
           -pix_fmt yuv420p -movflags +faststart -c:a aac -b:a 128k public/videos/pronunciation-wide.mp4

## The recorded words

`ar-ilm`, `ar-alam`, `ar-alima` are the panel's own examples (`public/audio/pronunciation/`).
`ar-umr` («عُمْر») and `ar-umar` («عُمَر») were recorded for this film on 22 December 2026 with the
same studio voice. A new take of a word replaces its file here; then run `tools/voice.py` and render.
