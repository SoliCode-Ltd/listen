> **The film as it is now (second cut):** 30 s on the same 96 bpm grid (48 beats), two Arabic examples («علم», then the name «عمر»). Its timeline is the `T` table at the top of `film.js`, and its checks are in `critique.md`. The table below is the first cut's.

> **As built (22 Dec, first cut):** light theme, desktop screens at the owner's layout (1536 px wide window), 16:9 main with 1:1 and 9:16 cuts, 20 s on a 96 bpm grid (32 beats).
> Beats: 0 hook «علم» · 2 / 4 / 6 the three readings (recorded clips) · 8 the studio page, whole · 10 click «النُطق» · 12 pick «علم» · 14 فتحة on ع · 15 choose ل · 16 فتحة on ل · 18 save → the saved list · 21 the sentence, said the saved way (clip at 22) · 25 «كلماتك، بنُطقك أنت» (names, brands, terms) · 28 end card.
> The table below is the earlier phone / dark plan, kept for the record.

# Listen: «النطق» (Pronunciation): shot list
20 s · 96 bpm · 32 beats (0.625 s each) · formats: 1x1 (primary), 9x16
Music: synthesized lofi bed, D dorian (sections: intro @0, main @8, end @28) · VO: none.
Recorded examples (the product's own, already in `public/audio/pronunciation/`): `audio/ar-ilm.mp3`, `ar-alam.mp3`, `ar-alima.mp3` (about 1 s each); the music ducks under them.
Language: Arabic. Type: Alexandria (the site's own face). Accent: #7659FA on near-black. Vowel marks in the accent colour, as in the panel's help box.

| # | beats | time | shot | on screen (asset) | motion | out (transition) | sound (hits) |
|---|-------|------|------|-------------------|--------|------------------|--------------|
| 1 | 0-2 | 0.00-1.25 | Hook: one spelling | Type only: the bare word «علم», very large, and above it «كلمة واحدة» | The word is already on screen at frame 0; a caret sweeps under its three letters | The letters stay; only their marks will change | soft tick @0 |
| 2 | 2-8 | 1.25-5.00 | Three readings | Type only: the same word takes its marks, one reading every 2 beats: «عِلْم» معرفة, «عَلَم» راية, «عَلِمَ» عرَف. Line above becomes «ثلاث قراءات» | Marks drop onto the letters with a small spring, in purple; the meaning slides in under the word; brand wave bars pulse with each clip | The third word shrinks toward the toolbar button of the next shot | `ar-ilm` @2, `ar-alam` @4, `ar-alima` @6; pop on each mark |
| 3 | 8-10 | 5.00-6.25 | You decide | `assets/panel/01-studio-dark.png`, cropped on the text box and its toolbar, the «النطق» button ringed. Caption: «أنت تحدّد كيف تُقال» | The studio card rises into frame; the ring draws around the button | A tap on the button; the sheet slides up from the bottom edge | tap @9.5 |
| 4 | 10-13 | 6.25-8.13 | Pick the word | `assets/panel/02-pick-sheet-dark.png` (the member's own sentence as buttons: رفع، محمد، علم، بلاده، عاليا). Caption: «اختر الكلمة من نصّك» | Sheet settles; a tap ring lands on «علم» | The tapped word carries up to become the big word of the next screen | whoosh @10, tap @12 |
| 5 | 13-18 | 8.13-11.25 | Mark its letters | `03-word-plain-dark.png` → `04-word-one-mark-dark.png` → `05-word-marked-dark.png` (real screens, cut on the beat): ع takes a fatha, then ل. Caption: «اضغط الحرف، واختر حركته» | Tap rings on the letter, then on «فتحة»; slow 6% push in toward the big word as it becomes «عَلَم» | The push continues into the save button | tap @14, pop @15, tap @16, pop @17 |
| 6 | 18-21 | 11.25-13.13 | Save once | `05-word-marked-dark.png` (the «احفظ» button), then `06-saved-dark.png` (the row «علم تُقال عَلَم» in «كلماتي»). Caption: «احفظها مرة واحدة» | Tap on «احفظ»; the saved row slides in and its edge lights once | The row's word lifts out of the list to the centre | tap @18, chime @19 |
| 7 | 21-25 | 13.13-15.63 | Every new voice | Type only: the sentence «رفع محمد عَلَم بلاده عاليا», the saved word marked in purple, brand wave bars under it. Caption: «وتُقال هكذا في كل صوت جديد» | The sentence types on word by word; the bars move as the recorded word plays | Bars gather into the logo's own wave | `ar-alam` @22 |
| 8 | 25-28 | 15.63-17.50 | What it is for | Type only: three words tick through one slot: «الأسماء»، «العلامات التجارية»، «المصطلحات», over the line «كلماتك، بنطقك أنت» | Slot rolls one word per beat; the line holds | The line slides up to make room for the logo | tick @25, @26, @27 |
| 9 | 28-32 | 17.50-20.00 | End card (2.5 s) | `assets/logo/logo_img.svg`, «ميزة «النطق» الجديدة في الاستوديو», `listenai.studio` | Logo wave draws in once, then everything holds still | (end) | soft impact @28 |

Formats:
- 1x1: the phone sheet sits on the left two thirds as a tilted-free flat card, captions on the right, right-aligned; shots 1, 2, 7, 8 centre the type.
- 9x16: the sheet fills the lower two thirds full width, captions above it; type shots stack the line above the word, larger.

Longest gap without a new event: beats 28-32 (2.5 s, the end card hold).

Notes
- Every screen is the real panel, captured from the product at phone size (3x), dark theme. Nothing is drawn to look like a screen.
- The only spoken audio is the three recorded example words. No new speech is generated, so it uses no quota.
- No other company is named and nothing claims to be first.
- For the email: a still from shot 2 with a play button, linking to the video on the site.
