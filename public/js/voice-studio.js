/*
 * Voice studio panel (components/voice-studio/panel.blade.php), for the
 * dashboard's generator:
 *  - the voice library: every speaker as a card with avatar, gender, accent,
 *    a preview and favourites (kept on the account and in the browser);
 *  - tags inserted at the cursor from the toolbar above the text (sounds,
 *    emotions, voice and pace) and highlighted inside the text box;
 *  - pickers for dialect, performance style and emotion: a card showing the
 *    choice and a dialog with search, categories, recent picks and icons,
 *    kept in step with each select, which stays the form field;
 *  - every visible dropdown drawn as a styled list over its select.
 */

/*
 * The member's pronunciations found in a text exactly as the server finds them
 * (App\Support\Pronunciations: its class comment numbers the same steps 1–11,
 * written here in the same order). The «النطق» panel uses it for the underline in
 * the text box, the «في نصّك» badges and the joined-letters suggestion, so the panel
 * never promises what the voice will not say. No page needed (no document): the
 * tests run it in Node on every case of tests/Fixtures/pronunciations/cases.json
 * (tests/Feature/PronunciationMatcherTest.php). Offsets are the text's own string
 * indexes (UTF-16, as the browser counts); lengths and cuts count characters, as PHP
 * does. No lookbehind: older iPhone web views cannot read one, and the whole studio
 * script would stop.
 */
(function (root) {
  'use strict';

  var WORD_MAX = 60;
  var WORD_TOKENS = 3;
  var INVISIBLE = '\u200C\u200D\u200E\u200F\u061C\uFEFF';
  // Spaces written out, as the server writes them (JS's \s also takes U+FEFF).
  var SPACE = ' \\t\\n\\r\\f\\u000B\\u00A0\\u1680\\u2000-\\u200A\\u2028\\u2029\\u202F\\u205F\\u3000';
  var LINE_SPACE = ' \\t\\f\\u000B\\u00A0\\u1680\\u2000-\\u200A\\u202F\\u205F\\u3000';
  var RE_SPACES = new RegExp('[' + SPACE + ']+', 'g');
  var RE_LMN = /^[\p{L}\p{M}\p{N}]$/u;
  var RE_LMN_AT = /[\p{L}\p{M}\p{N}]/uy;
  var RE_L = /^\p{L}$/u;
  var RE_M = /^\p{M}$/u;
  var RE_LN = /^[\p{L}\p{N}]$/u;
  var RE_UPPER = /\p{Lu}/u;
  var RE_ARABIC_LETTER = /^(?=\p{Script=Arabic})\p{L}$/u;
  var RE_INVISIBLE = new RegExp('^[' + INVISIBLE + ']$');
  var RE_DROPPED = new RegExp('[' + INVISIBLE + '\u0640]', 'g');
  var RE_TAG = /<[^<>\n]{1,40}>|\[[^\[\]\n]{1,40}\]/uy;
  var RE_DOT_AFTER = new RegExp('([' + LINE_SPACE + ']*)([\\s\\S]?)', 'uy');
  var RE_PREFIX = /^(?:[وف]?[بكل]|[وف]|[وف]?[بك]?[اٱ]ل|[وف]?لل)$/u;
  var RE_PREFIX_AL = /^(?:[وف]?[بك]|[وف])$/u;
  var RE_PREFIX_DROP = /^[وف]?ل$/u;
  var RE_ARTICLE_END = /(?:[اٱ]ل|لل)$/u;
  var ALEFS = ['ا', 'أ', 'إ', 'آ', 'ٱ'];
  var BARE_ALEFS = ['ا', 'ٱ'];
  var FATHATAN = '\u064B';
  var SHADDA = '\u0651';
  var HAMZA_ALEFS = ['أ', 'إ', 'آ'];
  var BEFORE_HAMZA_ENDING = ['د', 'ذ', 'ر', 'ز', 'و'];
  var RE_JOINED_ANY = /^(?:[وف]?[بكل]|[وف]|[وف]?[بك]?[اٱ]ل|[وف]?لل)$/u;
  var RE_LAM_PREFIX = /^[وف]?لل?$/u;
  var RE_LU = /^\p{Lu}$/u;
  var SUKUN = '\u0652';
  var DAGGER_ALEF = '\u0670';
  var VOWELS = ['\u064B', '\u064C', '\u064D', '\u064E', '\u064F', '\u0650'];

  // PHP's trim(): only these characters.
  function phpTrim(text) { return text.replace(/^[ \t\n\r\0\x0B]+|[ \t\n\r\0\x0B]+$/g, ''); }
  // The text's characters (code points), each with its place in the string.
  function points(text) {
    var out = [];
    for (var i = 0; i < text.length;) {
      var n = text.codePointAt(i) > 0xFFFF ? 2 : 1;
      out.push({ c: text.substr(i, n), s: i, e: i + n });
      i += n;
    }
    return out;
  }
  function length(text) { return points(text).length; }
  function cut(text, max) { var p = points(text); return p.length > max ? text.slice(0, p[max].s) : text; }

  // The word without invisible characters and tatweel, with single spaces.
  function clean(word) {
    return phpTrim(String(word == null ? '' : word).replace(RE_DROPPED, '').replace(RE_SPACES, ' '));
  }
  function gap(text) { return text.replace(RE_SPACES, ' '); }

  // 2. Tokens, with their letters: each base character with the marks after it (NFC).
  function tokens(text, offset) {
    offset = offset || 0;
    var cps = points(text);
    var out = [];
    var i = 0;
    while (i < cps.length) {
      if (!RE_LMN.test(cps[i].c)) { i++; continue; }
      var start = i++;
      while (i < cps.length) {
        var c = cps[i].c;
        if (RE_LMN.test(c)) { i++; continue; }
        if (RE_INVISIBLE.test(c)) {
          var j = i;
          while (j < cps.length && RE_INVISIBLE.test(cps[j].c)) j++;
          if (j < cps.length && RE_LMN.test(cps[j].c)) { i = j; continue; }
          break;
        }
        if ((c === "'" || c === '\u2019') && RE_L.test(cps[i - 1].c) && i + 1 < cps.length && RE_L.test(cps[i + 1].c)) { i++; continue; }
        break;
      }
      var raw = cps.slice(start, i);
      var units = unitsOf(raw, offset);
      if (units.length) out.push({ s: offset + raw[0].s, e: offset + raw[raw.length - 1].e, units: units });
    }
    return out;
  }
  function unitsOf(cps, offset) {
    var units = [];
    cps.forEach(function (p) {
      if (RE_INVISIBLE.test(p.c) || p.c === '\u0640') return;
      if (RE_M.test(p.c)) {
        if (units.length) { units[units.length - 1].raw += p.c; units[units.length - 1].e = offset + p.e; }
        return;
      }
      units.push({ raw: p.c, s: offset + p.s, e: offset + p.e });
    });
    return units.map(function (u) {
      var composed = u.raw.normalize('NFC');
      var chars = Array.from(composed || u.raw);
      var base = chars.shift();
      var b = base === '\u2019' ? "'" : base;
      return { b: b, m: chars, s: u.s, e: u.e, k: letterKey(b) };
    });
  }
  // A letter's place in the quick index: every alef as one, any case and any digits as one (a wider net than same()).
  function letterKey(c) {
    if (ALEFS.indexOf(c) >= 0) return 'ا';
    var d = digit(c);
    return d !== null ? String(d) : c.toLowerCase();
  }
  // A digit's value, whether written ٠–٩, ۰–۹ or 0–9; null for anything else.
  function digit(c) {
    if (/^[0-9]$/.test(c)) return +c;
    var code = c.codePointAt(0);
    if (code >= 0x0660 && code <= 0x0669) return code - 0x0660;
    return code >= 0x06F0 && code <= 0x06F9 ? code - 0x06F0 : null;
  }
  function fold(units) { return units.map(function (u) { return letterKey(u.b); }).join(''); }
  // 8. Whether a word ending in these letters takes the «اً» ending.
  function takesAlefEnding(b) {
    var n = b.length;
    if (!n || ['ا', 'ة', 'ى', 'أ', 'إ', 'آ'].indexOf(b[n - 1]) >= 0) return false;
    return b[n - 1] !== 'ء' || (n >= 2 && BEFORE_HAMZA_ENDING.indexOf(b[n - 2]) >= 0);
  }
  function bases(units) { return units.map(function (u) { return u.b; }).join(''); }

  // 3. The saved word in tokens, or null when it is not one.
  function parseWord(word) {
    var toks = tokens(word);
    if (!toks.length || toks.length > WORD_TOKENS || toks[0].s !== 0) return null;
    var rest = word.slice(toks[toks.length - 1].e);
    if (rest !== '' && rest !== '.') return null;
    var gaps = [];
    for (var i = 1; i < toks.length; i++) gaps.push(gap(word.slice(toks[i - 1].e, toks[i].s)));
    toks.forEach(function (t) { t.cased = RE_UPPER.test(bases(t.units.slice(1))); });
    return { tokens: toks, gaps: gaps, dot: rest === '.' };
  }

  // The word as a key, one row per word (Pronunciations::key).
  function key(word) {
    word = clean(word);
    var parsed = parseWord(word);
    if (!parsed) return cut(word.toLowerCase(), WORD_MAX);
    var out = '';
    parsed.tokens.forEach(function (t, i) {
      if (i > 0) out += parsed.gaps[i - 1];
      t.units.forEach(function (u) {
        var b = u.b === 'ٱ' ? 'ا' : u.b;
        out += t.cased ? b : b.toLowerCase();
      });
    });
    return cut(out + (parsed.dot ? '.' : ''), WORD_MAX);
  }
  function tokenCount(text) { return tokens(clean(text)).length; }
  function isWord(word) { return parseWord(clean(word)) !== null; }

  function isArabicLetter(c) { return c !== 'ـ' && RE_ARABIC_LETTER.test(c); }

  // 9. Joined letters are offered only for an Arabic word of three letters or more whose spelling starts with an Arabic letter.
  function prefixesAllowed(word, spoken) {
    var parsed = parseWord(clean(word));
    var said = tokens(clean(spoken));
    if (!parsed || !said.length) return false;
    var letters = 0;
    parsed.tokens.forEach(function (t) { letters += t.units.length; });
    return letters >= 3 && isArabicLetter(parsed.tokens[0].units[0].b) && isArabicLetter(said[0].units[0].b);
  }

  // 4. Two letters are the same letter.
  function same(text, saved, cased) {
    if (text === saved) return true;
    if (digit(text) !== null && digit(text) === digit(saved)) return true;
    if (BARE_ALEFS.indexOf(text) >= 0 && ALEFS.indexOf(saved) >= 0) return true;
    if (BARE_ALEFS.indexOf(saved) >= 0 && ALEFS.indexOf(text) >= 0) return true;
    return !cased && text.toLowerCase() === saved.toLowerCase();
  }

  function compile(word, spoken, withPrefixes) {
    word = clean(word);
    spoken = clean(spoken);
    var parsed = parseWord(word);
    var said = tokens(spoken);
    if (!parsed || !said.length || /[<>\[\]]/.test(spoken)) return null;
    var toks = parsed.tokens;
    // A marking entry: the same letters, only marks added.
    var marking = said.length === toks.length && toks.every(function (t, k) {
      return t.units.length === said[k].units.length && t.units.every(function (u, i) { return same(said[k].units[i].b, u.b, false); });
    });
    var first = toks[0].units;
    var last = toks[toks.length - 1].units;
    var saidFirst = said[0].units;
    var letters = 0;
    toks.forEach(function (t) { letters += t.units.length; t.lower = !RE_UPPER.test(bases(t.units)); });
    // The article: the saved word and the spelling both start with a plain ا (or ٱ) and ل, the spelling's alef with no vowel.
    var al = first.length > 2 && BARE_ALEFS.indexOf(first[0].b) >= 0 && first[1].b === 'ل'
      && saidFirst.length > 2 && BARE_ALEFS.indexOf(saidFirst[0].b) >= 0 && saidFirst[1].b === 'ل'
      && !harakat(saidFirst[0].m).length;
    return {
      word: word,
      spoken: spoken,
      tokens: toks,
      gaps: parsed.gaps,
      dot: parsed.dot,
      said: said,
      marking: marking,
      letters: letters,
      prefixes: !!withPrefixes && prefixesAllowed(word, spoken),
      al: al,
      al3: al && first.length > 3 && first[2].b === 'ل' && saidFirst.length > 3 && saidFirst[2].b === 'ل',
      tail: last.length >= 3 && takesAlefEnding(last.map(function (u) { return u.b; })),
      // For the quick look in matchAt: the first word's length and last letter.
      firstLength: first.length,
      firstLast: first[first.length - 1].b,
      firstCased: toks[0].cased
    };
  }

  // The member's words made ready once, for a text that changes on every key. With probes, each
  // word whose joined letters are off also gets a twin with them on, that changes nothing and
  // claims nothing: it only tells which joined forms that word would take if the member ticked
  // it (scan), exactly as a run with only that word's option on would.
  function prepare(entries, probes) {
    var list = [];
    var twins = [];
    (entries || []).forEach(function (e) {
      var c = e ? compile(e.word, e.spoken, e.with_prefixes) : null;
      if (c) { c.order = list.length; list.push(c); }
      if (c && probes && !e.with_prefixes) {
        var twin = compile(e.word, e.spoken, true);
        if (twin && twin.prefixes) { twin.probe = true; twin.probeOf = e.id; twins.push(twin); }
      }
    });
    twins.forEach(function (twin) { twin.order = list.length; list.push(twin); });
    // 5. Longer first: more tokens, then more letters, then the one with the full stop.
    list.sort(function (a, b) {
      return (b.tokens.length - a.tokens.length) || (b.letters - a.letters) || ((b.dot ? 1 : 0) - (a.dot ? 1 : 0)) || (a.order - b.order);
    });
    // The member's one-word entries: a joined form that is another saved word is not this one.
    var whole = {};
    list.forEach(function (c) { if (c.tokens.length === 1 && !c.probe) whole[fold(c.tokens[0].units)] = true; });
    list.forEach(function (c) { c.whole = whole; });
    var groups = [];
    var at = {};
    list.forEach(function (c) {
      var k = c.tokens.length + ':' + c.letters + ':' + (c.dot ? 1 : 0);
      if (!(k in at)) { at[k] = groups.length; groups.push({ entries: [], index: {} }); }
      var group = groups[at[k]];
      // Each group's words by the last letter of their first word, so a text's word is held
      // against the few that can match it, in the same order as the whole group.
      c.pos = group.entries.length;
      group.entries.push(c);
      var key = letterKey(c.firstLast);
      (group.index[key] = group.index[key] || []).push(c);
    });
    return { prepared: true, groups: groups, size: list.length };
  }

  function escapeRegExp(text) { return text.replace(/[\^$\\.*+?()[\]{}|\/]/g, '\\$&'); }

  // 1. The tokens of each piece of the text between protected spans.
  function segments(text, labels) {
    var names = (labels || []).map(function (l) { return phpTrim(String(l == null ? '' : l)); }).filter(function (l) { return l !== ''; });
    var label = names.length ? new RegExp('[ \\t]*(?:' + names.map(escapeRegExp).join('|') + ')[ \\t]*:', 'uy') : null;
    var out = [];
    var from = 0;
    var pos = 0;
    function piece(end) { if (end > from) out.push(tokens(text.slice(from, end), from)); }
    while (pos < text.length) {
      var ch = text[pos];
      var m = null;
      if (ch === '<' || ch === '[') { RE_TAG.lastIndex = pos; m = RE_TAG.exec(text); }
      // A speaker's label at the start of a line (after a line feed only, as the server reads "^").
      if (!m && label && (pos === 0 || text[pos - 1] === '\n')) { label.lastIndex = pos; m = label.exec(text); }
      if (m) {
        piece(pos);
        pos += m[0].length;
        from = pos;
        continue;
      }
      pos += text.codePointAt(pos) > 0xFFFF ? 2 : 1;
    }
    piece(text.length);
    return out;
  }

  // The entry at the text's i-th token, or null.
  function matchAt(text, toks, i, entry, claimed) {
    var n = entry.tokens.length;
    if (i + n > toks.length || !mayMatch(toks[i].units, entry)) return null;
    for (var k = 0; k < n; k++) {
      if (claimed[i + k]) return null;
      if (k > 0 && gap(text.slice(toks[i + k - 1].e, toks[i + k].s)) !== entry.gaps[k - 1]) return null;
    }
    var end = toks[i + n - 1].e;
    if (entry.dot) {
      if (text[end] !== '.') return null;
      RE_LMN_AT.lastIndex = end + 1;
      if (RE_LMN_AT.test(text)) return null;
      end++;
    }
    var parts = [];
    var exact = true;
    for (k = 0; k < n; k++) {
      var part = matchToken(toks[i + k].units, entry, k);
      if (!part) return null;
      exact = exact && part.exact;
      parts.push(part);
    }
    return { entry: entry, parts: parts, exact: exact, s: toks[i].s, e: end };
  }

  // A quick look before the full one (a text has thousands of words and a member up to 200):
  // what matchToken needs of the first word, its length and its last letter (or the one
  // before an «اً» ending), checked first.
  function mayMatch(units, entry) {
    var n = units.length;
    var len = entry.firstLength;
    var tail = entry.tail && entry.tokens.length === 1;
    // With joined letters the text's word is longer, or one or two letters shorter where the article goes («للعلم», «لله»).
    if (entry.prefixes ? n < len - (entry.al3 ? 1 : 0) : (n !== len && !(tail && n === len + 1))) return false;
    return same(units[n - 1].b, entry.firstLast, entry.firstCased) || (tail && n >= 2 && same(units[n - 2].b, entry.firstLast, entry.firstCased));
  }

  // One token of the text against the entry's k-th token: joined letters (p), the saved
  // word's first letters left out after ل (shift: its alef, or with «الله» its alef and lam),
  // and an ا after tanween fath (t).
  function matchToken(units, entry, k) {
    var saved = entry.tokens[k];
    var len = saved.units.length;
    var kinds = [['none', 0]];
    if (k === 0 && entry.prefixes) {
      kinds.push(['joined', 0]);
      if (entry.al) kinds.push(['drop', 1]);
      if (entry.al3) kinds.push(['drop2', 2]);
    }
    var tails = k === entry.tokens.length - 1 && entry.tail ? [0, 1] : [0];
    for (var a = 0; a < kinds.length; a++) {
      for (var b = 0; b < tails.length; b++) {
        var kind = kinds[a][0];
        var shift = kinds[a][1];
        var t = tails[b];
        var avail = units.length - t;
        var p = kind === 'none' ? 0 : avail - len + shift;
        if (kind !== 'none' && p < 1) continue;
        var core = units.slice(p, Math.max(p, avail));
        var want = saved.units.slice(shift);
        if (core.length !== want.length || !core.length) continue;
        var prefix = bases(units.slice(0, p));
        if (kind !== 'none' && !prefixFits(prefix, entry.al, shift, bases(core))) continue;
        // «اً» is an indefinite ending: never after ال or لل.
        if (t === 1 && (!tailFits(units) || shift > 0 || RE_ARTICLE_END.test(prefix))) continue;
        var exact = true;
        var fits = core.every(function (u, i) {
          if (!same(u.b, want[i].b, saved.cased)) return false;
          exact = exact && u.b === want[i].b;
          return true;
        });
        if (!fits) continue;
        // A word saved with no capital is not an abbreviation written in capitals («us» is not «US»).
        if (saved.lower && isCapitals(core)) continue;
        var part = { units: units, p: p, shift: shift, t: t, core: core, exact: exact, prefix: prefix, blocked: false };
        // Joined letters never take a form that is another of the member's saved words.
        if (p > 0) {
          var own = fold(saved.units);
          for (var q = 0; q < p && !part.blocked; q++) {
            if (q > 0 && !RE_JOINED_ANY.test(bases(units.slice(0, q)))) continue;
            var rest = fold(units.slice(q, avail));
            part.blocked = rest !== own && !!entry.whole && entry.whole[rest] === true;
          }
        }
        return part;
      }
    }
    return null;
  }

  // 4. Two letters or more, all capitals, four at most: an abbreviation.
  function isCapitals(units) {
    return units.length >= 2 && units.length <= 4 && units.every(function (u) { return RE_LU.test(u.b); });
  }

  function prefixFits(prefix, al, shift, rest) {
    if (shift > 0) return RE_PREFIX_DROP.test(prefix);
    if (al) return RE_PREFIX_AL.test(prefix);
    if (!RE_PREFIX.test(prefix)) return false;
    // «للغة» before a word that starts with ل is almost always the article.
    if (RE_LAM_PREFIX.test(prefix) && rest.charAt(0) === 'ل') return false;
    // «اللهم» is not ال + «لهم».
    return !(/[اٱ]ل$/u.test(prefix) && rest === 'لهم');
  }

  // 8. The token ends in a bare ا with tanween fath on it or on the letter before.
  function tailFits(units) {
    var n = units.length;
    return n >= 2 && units[n - 1].b === 'ا' && (units[n - 1].m.indexOf(FATHATAN) >= 0 || units[n - 2].m.indexOf(FATHATAN) >= 0);
  }

  function harakat(marks) { return marks.filter(function (m) { return /^[\u064B-\u0652]$/.test(m); }); }
  function vowel(marks) {
    for (var i = 0; i < marks.length; i++) if (VOWELS.indexOf(marks[i]) >= 0) return marks[i];
    return null;
  }
  function fixedEnd(raw) { return raw.indexOf(SUKUN) >= 0 || raw.indexOf(DAGGER_ALEF) >= 0; }
  function withoutVowels(raw) { return raw.replace(/[\u064B-\u0650]/g, ''); }

  // 10. Whether the saved word's full stop stays, from what follows it.
  function dotStays(text, after) {
    RE_DOT_AFTER.lastIndex = after;
    var m = RE_DOT_AFTER.exec(text);
    if (!m) return false;
    if (m[2] === '' || /^[\n\r\u2028\u2029]$/.test(m[2])) return true;
    return m[1] !== '' && !RE_LN.test(m[2]);
  }

  // The replacement for a match, or null to read it as written (rules 6–10).
  function build(text, c) {
    var entry = c.entry;
    var said = entry.said;
    var spoken = entry.spoken;
    // 9. A joined form that is another of the member's words, read as written.
    if (c.parts[0].blocked) return null;
    var pieces = [];
    var index = [];
    var at = 0;
    said.forEach(function (tok, k) {
      index[k] = [];
      tok.units.forEach(function (u, i) {
        if (at < u.s) pieces.push(spoken.slice(at, u.s));
        index[k][i] = pieces.length;
        pieces.push(spoken.slice(u.s, u.e));
        at = u.e;
      });
    });
    pieces.push(spoken.slice(at));

    var n = entry.tokens.length;
    for (var k = 0; k < c.parts.length; k++) {
      var part = c.parts[k];
      var shift = part.shift;
      var core = part.core;
      var last = core.length - 1;
      // 4. The writer's hamza stays: an alef with a hamza takes only a spelling with that same alef there.
      for (var h = 0; h <= last; h++) {
        if (HAMZA_ALEFS.indexOf(core[h].b) < 0) continue;
        var theirsB = entry.marking ? said[k].units[h + shift].b : entry.tokens[k].units[h + shift].b;
        if (theirsB !== core[h].b) return null;
      }
      // 6. The writer's own marks before the last letter.
      for (var u = 0; u < last; u++) {
        var own = harakat(core[u].m);
        if (!own.length) continue;
        var theirs = said[k] && said[k].units[u + shift] ? said[k].units[u + shift].m : null;
        if (!entry.marking || !theirs || own.some(function (m) { return theirs.indexOf(m) < 0; })) return null;
      }
      var ks = k === n - 1 ? said.length - 1 : Math.min(k, said.length - 1);
      var lastSaid = said[ks].units.length - 1;
      var x = index[ks][lastSaid];
      // The writer's shadda on the last letter («عليٌّ») is kept.
      var addShadda = core[last].m.indexOf(SHADDA) >= 0 && pieces[x].indexOf(SHADDA) < 0;
      if (addShadda && (!entry.marking || !isArabicLetter(said[ks].units[lastSaid].b))) return null;
      if (k === n - 1 && part.t === 1) {
        // 8. «محمداً», only where the spelling can take the ending too.
        if (!isArabicLetter(said[ks].units[lastSaid].b) || fixedEnd(pieces[x])
          || !takesAlefEnding(said[ks].units.map(function (u) { return u.b; }))) return null;
        pieces[x] = withoutVowels(pieces[x]) + (addShadda ? SHADDA : '') + (core[last].m.indexOf(FATHATAN) >= 0 ? FATHATAN : '');
      } else if (entry.marking && !fixedEnd(pieces[x])) {
        // 7. The text's own case ending, its shadda, or its sukun («محمدْ»).
        var ending = vowel(core[last].m);
        var hasShadda = addShadda || pieces[x].indexOf(SHADDA) >= 0;
        if (ending === null && core[last].m.indexOf(SUKUN) >= 0 && !hasShadda) ending = SUKUN;
        if (ending !== null || addShadda) {
          var kept = ending === null ? vowel(Array.from(pieces[x])) : null;
          pieces[x] = withoutVowels(pieces[x]) + (addShadda ? SHADDA : '') + (ending !== null ? ending : kept !== null ? kept : '');
        }
      }
    }

    // 9. Joined letters.
    var first = c.parts[0];
    var prefix = '';
    if (first.p > 0) {
      prefix = text.slice(first.units[0].s, first.units[first.p].s);
      var x0 = index[0][0];
      if (first.shift > 0) {
        // «للعلم», «لله»: the article's alef (and with «الله» its first lam) left out after ل.
        for (var d = 0; d < first.shift; d++) pieces[index[0][d]] = '';
      } else if (BARE_ALEFS.indexOf(said[0].units[0].b) >= 0) pieces[x0] = pieces[x0].replace(/[\u064B-\u0652]/g, '');
      if (first.shift > 0 || RE_ARTICLE_END.test(first.prefix)) {
        var y = index[0][said[0].units.length - 1];
        pieces[y] = pieces[y].replace(/[\u064B-\u064D]/g, '');
      }
    }
    var output = prefix + pieces.join('');
    var lastPart = c.parts[n - 1];
    if (lastPart.t === 1) {
      var tail = lastPart.units[lastPart.units.length - 1];
      output += text.slice(tail.s, tail.e);
    }
    var replace = output + (entry.dot && dotStays(text, c.e) ? '.' : '');
    return { s: c.s, e: c.e, replace: replace, output: output, joined: first.p > 0, word: entry.word };
  }

  function run(text, entries, labels, probeHits) {
    text = String(text == null ? '' : text);
    var ready = entries && entries.prepared ? entries : prepare(entries);
    if (phpTrim(text) === '' || !ready.size) return [];
    var segs = segments(text, labels);
    var claimed = segs.map(function () { return {}; });
    var found = [];
    ready.groups.forEach(function (group) {
      segs.forEach(function (toks, si) {
        for (var i = 0; i < toks.length; i++) {
          if (claimed[si][i]) continue;
          var candidates = [];
          var units = toks[i].units;
          var near = group.index[units[units.length - 1].k] || [];
          if (units.length > 1 && units[units.length - 2].k !== units[units.length - 1].k) {
            near = near.concat(group.index[units[units.length - 2].k] || []).sort(function (a, b) { return a.pos - b.pos; });
          }
          var probing = [];
          near.forEach(function (entry) {
            var c = matchAt(text, toks, i, entry, claimed[si]);
            if (!c) return;
            if (!entry.probe) candidates.push(c);
            else if (probeHits && c.parts[0].p > 0) probing.push(c);
          });
          // Each twin as if its own word alone had joined letters: it takes the span only where
          // that word would (the same ties), and nothing here changes for the other words.
          probing.forEach(function (pc) {
            var trial = candidates.concat([pc]);
            var exactOnes = trial.filter(function (c) { return c.exact; });
            if (trial.length > 1 && !(exactOnes.length === 1 && exactOnes[0] === pc)) return;
            var hit = build(text, pc);
            if (hit) probeHits.push({ id: pc.entry.probeOf, word: pc.entry.word, start: hit.s, end: hit.e });
          });
          if (!candidates.length) continue;
          var winner = candidates[0];
          if (candidates.length > 1) {
            var exact = candidates.filter(function (c) { return c.exact; });
            winner = exact.length === 1 ? exact[0] : null;
          }
          // A span found is the member's, used or read as written: never matched again.
          for (var k = 0; k < candidates[0].entry.tokens.length; k++) claimed[si][i + k] = true;
          var built = winner ? build(text, winner) : null;
          if (built) found.push(built);
        }
      });
    });
    found.sort(function (a, b) { return a.s - b.s; });

    // 11. The growth cap.
    var size = length(text);
    var cap = Math.max(1.5 * size, size + 200);
    var kept = [];
    for (var f = 0; f < found.length; f++) {
      var grow = length(found[f].replace) - length(text.slice(found[f].s, found[f].e));
      if (size + grow > cap) break;
      size += grow;
      kept.push(found[f]);
    }
    return kept;
  }

  // Where the member's words change the text: [{start, end, joined, word, replace}] in text order.
  function matches(text, entries, labels) {
    return run(text, entries, labels).map(function (m) {
      return { start: m.s, end: m.e, joined: m.joined, word: m.word, replace: m.replace };
    });
  }

  // One pass for the panel's list: where the words change the text (as matches), and for each
  // word whose joined letters are off, the forms in the text it would also take with them on
  // ({id: [forms]}). Needs a list made by prepare(entries, true).
  function scan(text, ready, labels) {
    var hits = [];
    var found = run(text, ready, labels, hits).map(function (m) {
      return { start: m.s, end: m.e, joined: m.joined, word: m.word, replace: m.replace };
    });
    var also = {};
    hits.sort(function (a, b) { return a.start - b.start; }).forEach(function (h) {
      var form = String(text).slice(h.start, h.end);
      var forms = also[h.id] = also[h.id] || [];
      if (forms.indexOf(form) < 0) forms.push(form);
    });
    return { matches: found, also: also };
  }

  // The text as the voice reads it (Pronunciations::applyEntries), for the tests.
  function apply(text, entries, labels) {
    text = String(text == null ? '' : text);
    var found = run(text, entries, labels);
    var out = '';
    var at = 0;
    var spoken = [];
    found.forEach(function (m) {
      out += text.slice(at, Math.max(at, m.s)) + m.replace;
      at = m.e;
      if (spoken.indexOf(m.output) < 0) spoken.push(m.output);
    });
    return { text: found.length ? out + text.slice(at) : text, spoken: spoken };
  }

  // The text's words as the matcher cuts them (never a tag or a speaker's label), for the
  // panel's word buttons: [{start, end}] in text order. It reads only; no match depends on it.
  function words(text, labels) {
    text = String(text == null ? '' : text);
    var out = [];
    segments(text, labels).forEach(function (toks) {
      toks.forEach(function (tk) { out.push({ start: tk.s, end: tk.e }); });
    });
    return out;
  }

  root.ListenPron = {
    clean: clean,
    key: key,
    tokenCount: tokenCount,
    isWord: isWord,
    prefixesAllowed: prefixesAllowed,
    prepare: prepare,
    matches: matches,
    scan: scan,
    apply: apply,
    words: words
  };
})(typeof window !== 'undefined' ? window : globalThis);

(function () {
  'use strict';
  // The page's studio; in Node (the matcher's tests) there is no page, and only the block above runs.
  if (typeof document === 'undefined') return;

  // Arabic written either way: no vowel marks or tatweel, one form of alef, ya and ta marbuta.
  function fold(text) {
    return String(text || '')
      .toLowerCase()
      .replace(/[ً-ٰٟـ]/g, '')
      .replace(/[أإآٱ]/g, 'ا')
      .replace(/ى/g, 'ي')
      .replace(/ة/g, 'ه')
      .replace(/ؤ/g, 'و')
      .replace(/ئ/g, 'ي')
      .replace(/\s+/g, ' ')
      .trim();
  }

  // A search finds a choice when every word typed is somewhere in its text, in any order:
  // "Ghanaian English" finds the Ghanaian accent, whose text is "ghanaian accra en-gh ghana english".
  // An Arabic word typed in the feminine also finds the masculine name ("مصرية" finds "مصري").
  function hasWords(key, q) {
    return q.split(' ').every(function (word) {
      return key.indexOf(word) !== -1
        || (word.length > 3 && word.slice(-1) === 'ه' && key.indexOf(word.slice(0, -1)) !== -1);
    });
  }

  // What people add to an accent's or a dialect's name when they search for it.
  function languageWords(value) {
    if (value.indexOf('en-') === 0) return ' english accent انجليزي انجليزيه لكنه';
    if (value.indexOf('ar-') === 0) return ' arabic dialect عربي عربيه لهجه';
    return '';
  }

  function esc(text) {
    return text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
  }
  // For text placed in markup the studio builds, attributes included.
  function escAttr(text) {
    return esc(String(text == null ? '' : text)).replace(/"/g, '&quot;');
  }

  // ---------- Saving from the panel (favourite voices, pronunciations) ----------
  // The page's form token, read when sent: the dashboard renews its own.
  function pageToken(meta) {
    var node = document.querySelector('meta[name="csrf-token"]') || document.querySelector('input[name="_token"]');
    return (node ? (node.content || node.value || '') : '') || meta.token || '';
  }
  // A page left open long holds an expired token and a save comes back 419: a fresh token
  // is asked for (meta.tokenUrl), put in the page, and the save sent once more, so the
  // member never has to reload the page to save.
  function panelFetch(meta, url, options) {
    function send() {
      return fetch(url, Object.assign({}, options, {
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': pageToken(meta), 'X-Requested-With': 'XMLHttpRequest' }
      }));
    }
    return send().then(function (res) {
      if (res.status !== 419 || !meta.tokenUrl) return res;
      return fetch(meta.tokenUrl, { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
        .then(function (r) { return r.ok ? r.json() : null; })
        .then(function (data) {
          var token = data && data.token ? String(data.token) : '';
          if (!token) return res;
          meta.token = token;
          document.querySelectorAll('input[name="_token"]').forEach(function (input) { input.value = token; });
          var tag = document.querySelector('meta[name="csrf-token"]');
          if (tag) tag.setAttribute('content', token);
          return send();
        })
        .catch(function () { return res; });
    });
  }

  // ---------- Dropdowns: a styled button and list over each visible select ----------
  // The select stays the form field (page code fills it, reads it and sets it);
  // the list mirrors its options, and picking one sets it and fires "change".
  var openMenu = null;
  function closeOpenMenu() { if (openMenu) openMenu(false); }
  document.addEventListener('click', function (e) {
    // A phone's list is in a sheet at the foot of the screen (components/scripts: ListenSheet): a tap in
    // it is a tap in the list.
    if (openMenu && !(e.target.closest && e.target.closest('.vs-select, .ls-sheet'))) closeOpenMenu();
  });

  function enhanceSelect(select) {
    if (select.__vsSelect) return;
    select.__vsSelect = true;
    var wrap = document.createElement('div');
    wrap.className = 'vs-select';
    select.parentNode.insertBefore(wrap, select);
    wrap.appendChild(select);
    select.classList.add('vs-select-native');
    select.tabIndex = -1;
    // The button below stands in for it, with the field's label.
    select.setAttribute('aria-hidden', 'true');

    var button = document.createElement('button');
    button.type = 'button';
    button.className = 'vs-select-button';
    button.setAttribute('aria-haspopup', 'listbox');
    button.setAttribute('aria-expanded', 'false');
    var label = document.createElement('span');
    label.className = 'vs-select-label';
    button.appendChild(label);
    button.insertAdjacentHTML('beforeend', '<svg class="vs-select-chevron" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 9l6 6 6-6"/></svg>');
    var labelledBy = select.id && document.querySelector('label[for="' + select.id + '"]');
    if (labelledBy) {
      if (!labelledBy.id) labelledBy.id = select.id + 'Label';
      button.setAttribute('aria-labelledby', labelledBy.id + ' ' + (button.id = select.id + 'Button'));
      labelledBy.setAttribute('for', button.id);
    } else if (select.getAttribute('aria-label')) {
      button.setAttribute('aria-label', select.getAttribute('aria-label'));
    }
    wrap.appendChild(button);

    var list = document.createElement('div');
    list.className = 'vs-select-list';
    list.setAttribute('role', 'listbox');
    list.hidden = true;
    wrap.appendChild(list);
    var items = [];
    var active = -1;

    // A long list (data-vs-search="Search ..."): a search box at its top narrows it as one types,
    // by the option's text or its data-search (other names, a code).
    var search = null, none = null;
    if (select.hasAttribute('data-vs-search')) {
      wrap.classList.add('has-search');
      search = document.createElement('input');
      search.type = 'search';
      search.className = 'vs-select-search';
      search.placeholder = select.getAttribute('data-vs-search');
      search.setAttribute('aria-label', search.placeholder);
      search.autocomplete = 'off';
      search.spellcheck = false;
      none = document.createElement('div');
      none.className = 'vs-select-none';
      none.textContent = select.getAttribute('data-vs-none') || '';
      none.hidden = true;
      search.addEventListener('input', function () { narrow(search.value); });
      search.addEventListener('keydown', function (e) {
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
          e.preventDefault();
          setActive(step(active, e.key === 'ArrowDown' ? 1 : -1));
        } else if (e.key === 'Enter') {
          e.preventDefault();
          if (items[active] && !items[active].hidden) choose(items[active]);
        } else if (e.key === 'Escape') {
          e.preventDefault();
          toggle(false);
          button.focus();
        } else if (e.key === 'Tab') {
          toggle(false);
        }
      });
    }
    function narrow(query) {
      var q = fold(query), first = -1;
      items.forEach(function (item, i) {
        var on = q === '' || hasWords(fold(item.textContent + ' ' + (item.__opt.getAttribute('data-search') || '') + languageWords(item.__opt.value || '')), q);
        item.hidden = !on;
        if (on && first === -1) first = i;
      });
      if (none) none.hidden = first !== -1;
      if (q !== '') setActive(first);
    }

    // Speaker menus (data-speaker-avatar) show each speaker's avatar from the option's data-avatar.
    var withAvatars = select.hasAttribute('data-speaker-avatar');
    function avatarFor(opt) {
      var box = document.createElement('span');
      box.className = 'vs-select-avatar';
      box.setAttribute('aria-hidden', 'true');
      var url = opt ? String(opt.getAttribute('data-avatar') || '') : '';
      if (url) {
        var img = document.createElement('img');
        img.src = url; img.alt = ''; img.width = 28; img.height = 28; img.loading = 'lazy'; img.decoding = 'async';
        box.appendChild(img);
      } else {
        box.textContent = opt ? String(opt.textContent || '').trim().charAt(0).toUpperCase() : '';
      }
      return box;
    }
    // Language menus (data-vs-flags) show each option's round flag (data-flag), a globe where there is none.
    var withFlags = select.hasAttribute('data-vs-flags');
    function flagFor(opt) {
      var box = document.createElement('span');
      box.className = 'vs-flag vs-select-flag';
      box.setAttribute('aria-hidden', 'true');
      var url = opt ? String(opt.getAttribute('data-flag') || '') : '';
      var letter = opt ? String(opt.getAttribute('data-flag-letter') || '') : '';
      if (url) {
        var img = document.createElement('img');
        img.src = url; img.alt = ''; img.width = 22; img.height = 22; img.loading = 'lazy'; img.decoding = 'async';
        box.appendChild(img);
      } else if (letter) {
        // A language shown by a letter of its own alphabet rather than a country's flag.
        box.classList.add('vs-select-flag-letter');
        box.textContent = letter;
      } else {
        box.classList.add('vs-select-flag-none');
        box.innerHTML = '<svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="8.5"/><path d="M3.5 12h17M12 3.5c2.3 2.4 3.5 5.2 3.5 8.5s-1.2 6.1-3.5 8.5c-2.3-2.4-3.5-5.2-3.5-8.5s1.2-6.1 3.5-8.5z"/></svg>';
      }
      return box;
    }
    function syncLabel() {
      var picked = select.options[select.selectedIndex];
      label.textContent = picked ? picked.textContent : '';
      if (withAvatars && picked) label.insertBefore(avatarFor(picked), label.firstChild);
      if (withFlags && picked) label.insertBefore(flagFor(picked), label.firstChild);
      button.disabled = select.disabled || select.options.length === 0;
      items.forEach(function (item) {
        var on = item.__opt === picked;
        item.setAttribute('aria-selected', on ? 'true' : 'false');
      });
    }
    function build() {
      list.innerHTML = '';
      items = [];
      if (search) list.appendChild(search);
      Array.prototype.forEach.call(select.children, function (node) {
        if (node.tagName === 'OPTGROUP') {
          var head = document.createElement('div');
          head.className = 'vs-select-group';
          head.textContent = node.label;
          list.appendChild(head);
          Array.prototype.forEach.call(node.children, addItem);
        } else if (node.tagName === 'OPTION') {
          addItem(node);
        }
      });
      if (none) list.appendChild(none);
      syncLabel();
    }
    function addItem(opt) {
      if (opt.hidden) return;
      var item = document.createElement('div');
      item.className = 'vs-select-option';
      item.setAttribute('role', 'option');
      item.__opt = opt;
      item.textContent = opt.textContent;
      if (withAvatars) item.insertBefore(avatarFor(opt), item.firstChild);
      if (withFlags) {
        // The flag and the name together at the start, the tick at the end.
        var name = document.createElement('span');
        name.className = 'vs-select-name';
        name.textContent = opt.textContent;
        item.textContent = '';
        name.insertBefore(flagFor(opt), name.firstChild);
        item.appendChild(name);
      }
      item.insertAdjacentHTML('beforeend', '<svg class="vs-select-check" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>');
      if (opt.disabled) item.setAttribute('aria-disabled', 'true');
      item.addEventListener('mousemove', function () { setActive(items.indexOf(item)); });
      item.addEventListener('click', function () { choose(item); });
      list.appendChild(item);
      items.push(item);
    }
    function setActive(i) {
      if (active >= 0 && items[active]) items[active].classList.remove('is-active');
      active = i;
      if (active >= 0 && items[active]) {
        items[active].classList.add('is-active');
        var it = items[active];
        if (it.offsetTop < list.scrollTop) list.scrollTop = it.offsetTop - 6;
        else if (it.offsetTop + it.offsetHeight > list.scrollTop + list.clientHeight) list.scrollTop = it.offsetTop + it.offsetHeight - list.clientHeight + 6;
      }
    }
    function choose(item) {
      if (!item || item.getAttribute('aria-disabled') === 'true') return;
      var changed = select.value !== item.__opt.value;
      select.value = item.__opt.value;
      if (changed) select.dispatchEvent(new Event('change', { bubbles: true }));
      syncLabel();
      toggle(false);
      button.focus();
    }
    var sheet = null;
    function sheetTitle() {
      var named = button.getAttribute('aria-labelledby');
      var label = named && document.getElementById(named.split(' ')[0]);
      var text = label ? label.textContent : (select.getAttribute('aria-label') || '');
      return String(text || '').replace(/\s+/g, ' ').trim();
    }
    function toggle(open) {
      if (open && button.disabled) return;
      if (open) {
        closeOpenMenu();
        list.hidden = false;
        // A phone: the list opens as a sheet from the foot of the screen, the whole width, as every
        // list to choose from does there. Its search box waits for a tap, so no keyboard covers it.
        if (window.ListenSheet && window.ListenSheet.isPhone()) {
          wrap.classList.remove('is-up');
          if (search) { search.value = ''; narrow(''); }
          setActive(items.findIndex(function (it) { return it.__opt === select.options[select.selectedIndex]; }));
          openMenu = toggle;
          sheet = window.ListenSheet.open({
            content: list,
            title: sheetTitle(),
            returnFocus: button,
            onClose: function () { sheet = null; if (openMenu === toggle) toggle(false); }
          });
          if (items[active]) {
            var body = sheet.body;
            body.scrollTop = Math.max(0, items[active].offsetTop - body.offsetTop - body.clientHeight / 2 + items[active].offsetHeight / 2);
          }
          wrap.classList.add('is-open');
          button.setAttribute('aria-expanded', 'true');
          return;
        }
        // Open upward when the list does not fit below.
        var r = button.getBoundingClientRect();
        var below = window.innerHeight - r.bottom;
        wrap.classList.toggle('is-up', below < Math.min(list.scrollHeight, 320) + 16 && r.top > below);
        if (search) { search.value = ''; narrow(''); }
        setActive(items.findIndex(function (it) { return it.__opt === select.options[select.selectedIndex]; }));
        openMenu = toggle;
        if (search) setTimeout(function () { search.focus(); }, 0);
      } else {
        if (openMenu === toggle) openMenu = null;
        if (sheet) { var closing = sheet; sheet = null; closing.close(); }
        list.hidden = true;
      }
      wrap.classList.toggle('is-open', open);
      button.setAttribute('aria-expanded', open ? 'true' : 'false');
    }
    function step(from, dir) {
      for (var i = from + dir; i >= 0 && i < items.length; i += dir) {
        if (items[i].getAttribute('aria-disabled') !== 'true' && !items[i].hidden) return i;
      }
      return from;
    }
    button.addEventListener('click', function () { toggle(list.hidden); });
    button.addEventListener('keydown', function (e) {
      var open = !list.hidden;
      if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        e.preventDefault();
        if (!open) { toggle(true); return; }
        setActive(step(active, e.key === 'ArrowDown' ? 1 : -1));
      } else if (e.key === 'Enter' || e.key === ' ') {
        e.preventDefault();
        if (open && items[active]) choose(items[active]); else toggle(!open);
      } else if (e.key === 'Escape' || e.key === 'Tab') {
        if (open) { if (e.key === 'Escape') e.preventDefault(); toggle(false); }
      } else if (e.key === 'Home' || e.key === 'End') {
        if (open) { e.preventDefault(); setActive(e.key === 'Home' ? step(-1, 1) : step(items.length, -1)); }
      } else if (e.key.length === 1 && open) {
        var key = fold(e.key);
        for (var n = 1; n <= items.length; n++) {
          var idx = (active + n) % items.length;
          if (fold(items[idx].textContent).indexOf(key) === 0) { setActive(idx); break; }
        }
      }
    });
    // The browser points at the select when a required one is empty.
    select.addEventListener('focus', function () { button.focus(); });
    select.addEventListener('change', syncLabel);

    if (window.MutationObserver) {
      new MutationObserver(build).observe(select, { childList: true, subtree: true, characterData: true });
      new MutationObserver(syncLabel).observe(select, { attributes: true, attributeFilter: ['disabled'] });
    }
    var lastValue = select.value;
    setInterval(function () { if (select.value !== lastValue) { lastValue = select.value; syncLabel(); } }, 300);
    build();
  }

  // ---------- Picker data (components/voice-studio/panel.blade.php) ----------
  function readMeta(panel) {
    var node = panel.querySelector('[data-vs-meta]');
    try { return JSON.parse(node ? node.textContent : '{}') || {}; } catch (e) { return {}; }
  }
  function t(meta, key, vars) {
    var text = String((meta.i18n && meta.i18n[key]) || '');
    Object.keys(vars || {}).forEach(function (k) { text = text.replace(':' + k, vars[k]); });
    return text;
  }
  function icon(id, cls) {
    return window.VoiceStudioIcons ? window.VoiceStudioIcons.svg(id, cls) : '';
  }

  // Remembered per browser, so the last few picks are one click away.
  function recentList(kind) {
    try { return JSON.parse(window.localStorage.getItem('listen.studio.recent.' + kind) || '[]') || []; } catch (e) { return []; }
  }
  function remember(kind, value) {
    if (!value) return;
    try {
      var list = recentList(kind).filter(function (v) { return v !== value; });
      list.unshift(value);
      window.localStorage.setItem('listen.studio.recent.' + kind, JSON.stringify(list.slice(0, 6)));
    } catch (e) { /* storage off: no recent list */ }
  }

  // The choices of one picker, from its select (the page fills dialects per language).
  function pickerItems(kind, select, meta) {
    var isDialect = kind === 'dialect';
    var info = (isDialect ? meta.dialects : meta[kind]) || {};
    var groupNames = (isDialect ? meta.regions : meta[kind + 'Groups']) || {};
    var firstGroup = Object.keys(groupNames)[0] || '';
    return Array.prototype.filter.call(select.options, function (opt) { return !opt.hidden; }).map(function (opt) {
      var row = info[opt.value] || {};
      var item = { value: opt.value, label: String(opt.textContent || '').trim(), desc: row.d || '', disabled: opt.disabled };
      if (!opt.value) {
        // A page may say what its default does (the dubbing studio: "as in the video").
        item.desc = opt.getAttribute('data-desc') || t(meta, isDialect ? 'auto_desc' : kind + '_default_desc') || t(meta, 'default_desc');
        item.icon = icon('g-auto');
        item.group = '';
        return item;
      }
      if (isDialect) {
        item.group = row.r || 'other';
        item.section = row.c || '';
        item.icon = row.f
          ? '<span class="vs-flag"><img src="' + escAttr(row.f) + '" alt="" width="40" height="40" loading="lazy" decoding="async"></span>'
          : '<span class="vs-flag vs-flag-letter">' + (opt.value.indexOf('en-') === 0 ? 'ع' : 'ض') + '</span>';
      } else {
        item.group = row.g && groupNames[row.g] ? row.g : firstGroup;
        item.section = item.group;
        item.icon = icon(row.i || (kind === 'emotion' ? 'f-neutral' : 'g-wave'));
      }
      item.key = fold(item.label + ' ' + item.desc + ' ' + opt.value + ' ' + (isDialect ? ((meta.countries || {})[item.section] || '') + languageWords(opt.value) : ''));
      return item;
    });
  }

  // ---------- The card that shows a choice and opens its picker ----------
  function initPickButton(button, select, meta) {
    var kind = button.dataset.vsPick;
    var iconBox = button.querySelector('[data-vs-pick-icon]');
    var valueBox = button.querySelector('[data-vs-pick-value]');
    var descBox = button.querySelector('[data-vs-pick-desc]');
    var shown = null;
    function sync() {
      var items = pickerItems(kind, select, meta);
      var current = items.filter(function (it) { return it.value === select.value; })[0] || items[0];
      button.disabled = select.disabled || items.length === 0;
      var key = (current ? current.value + '|' + current.label : '') + '|' + button.disabled;
      if (key === shown) return;
      shown = key;
      if (!current) return;
      iconBox.innerHTML = current.icon || '';
      valueBox.textContent = current.label;
      descBox.textContent = current.desc || '';
      descBox.hidden = !current.desc;
      button.classList.toggle('is-default', !current.value);
    }
    button.addEventListener('click', function () {
      openPicker(kind, select, meta, button);
    });
    // The browser points at the select when it is invalid.
    select.addEventListener('focus', function () { button.focus(); });
    select.addEventListener('change', sync);
    if (window.MutationObserver) {
      new MutationObserver(sync).observe(select, { childList: true, subtree: true, attributes: true, attributeFilter: ['disabled'] });
    }
    // Pages also set the value from code (language switch, reuse a generation).
    setInterval(sync, 300);
    sync();
  }

  // ---------- The picker: one dialog, reused ----------
  var modal = null;
  function openPicker(kind, select, meta, opener) {
    var isDialect = kind === 'dialect';
    var items = pickerItems(kind, select, meta);
    var english = isDialect && items.some(function (it) { return it.value.indexOf('en-') === 0; });
    var groupNames = (isDialect ? meta.regions : meta[kind + 'Groups']) || {};
    var sectionNames = isDialect ? (meta.countries || {}) : groupNames;
    var countries = {};
    // Fusha and "Arabic accent" are listed like countries but are not one.
    items.forEach(function (it) { if (it.value && it.section && it.section !== 'XA' && it.section !== 'AR') countries[it.section] = true; });
    var choices = items.filter(function (it) { return it.value; });
    var titleKey = isDialect ? (english ? 'accent_title' : 'dialect_title') : kind + '_title';
    var hintKey = isDialect ? (english ? 'accent_hint' : 'dialect_hint') : kind + '_hint';
    var filter = '';
    var query = '';

    if (!modal) {
      modal = document.createElement('div');
      modal.className = 'vs-modal';
      modal.hidden = true;
      modal.innerHTML = '<div class="vs-modal-backdrop" data-vs-close></div>'
        + '<div class="vs-modal-dialog" role="dialog" aria-modal="true" aria-labelledby="vsModalTitle" aria-describedby="vsModalHint">'
        + '<header class="vs-modal-head"><span class="vs-modal-ico" aria-hidden="true"></span><div class="vs-modal-titles"><h2 id="vsModalTitle"></h2><p id="vsModalHint"></p></div>'
        + '<button type="button" class="vs-modal-close" data-vs-close><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg></button></header>'
        + '<div class="vs-modal-tools"><label class="vs-modal-search"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/></svg><input type="search" autocomplete="off" spellcheck="false"></label>'
        + '<div class="vs-filters" role="group"></div></div>'
        + '<div class="vs-modal-body" tabindex="-1"></div>'
        + '<p class="vs-modal-empty" hidden></p>'
        + '</div>';
      document.body.appendChild(modal);
    }
    var dialog = modal.querySelector('.vs-modal-dialog');
    var input = modal.querySelector('input');
    var filters = modal.querySelector('.vs-filters');
    var body = modal.querySelector('.vs-modal-body');
    var empty = modal.querySelector('.vs-modal-empty');
    modal.dataset.kind = kind;
    modal.querySelector('h2').textContent = t(meta, titleKey);
    modal.querySelector('#vsModalHint').textContent = t(meta, hintKey, { count: choices.length, countries: Object.keys(countries).length });
    modal.querySelector('.vs-modal-ico').innerHTML = icon(isDialect ? 'g-globe' : kind === 'emotion' ? 'f-smile' : kind === 'audio_effect' ? 'g-hall' : 'g-mic');
    modal.querySelector('.vs-modal-close').setAttribute('aria-label', t(meta, 'close'));
    input.placeholder = t(meta, isDialect ? (english ? 'search_accent' : 'search_dialect') : 'search');
    input.setAttribute('aria-label', input.placeholder);
    input.value = '';
    empty.textContent = t(meta, 'no_results');

    // Category filters, with how many choices each holds.
    var counts = {};
    choices.forEach(function (it) { counts[it.group] = (counts[it.group] || 0) + 1; });
    filters.setAttribute('aria-label', t(meta, 'all'));
    filters.innerHTML = '';
    var addFilter = function (key, label, count) {
      var b = document.createElement('button');
      b.type = 'button';
      b.className = 'vs-filter';
      b.dataset.filter = key;
      b.setAttribute('aria-pressed', key === filter ? 'true' : 'false');
      b.innerHTML = '<span>' + escAttr(label) + '</span><small>' + count + '</small>';
      b.addEventListener('click', function () {
        filter = key;
        filters.querySelectorAll('.vs-filter').forEach(function (f) { f.setAttribute('aria-pressed', f.dataset.filter === key ? 'true' : 'false'); });
        render();
        body.scrollTop = 0;
      });
      filters.appendChild(b);
    };
    addFilter('', t(meta, 'all'), choices.length);
    Object.keys(groupNames).forEach(function (key) { if (counts[key]) addFilter(key, groupNames[key], counts[key]); });

    function card(it) {
      var b = document.createElement('button');
      b.type = 'button';
      b.className = 'vs-card' + (it.value ? '' : ' vs-card-auto');
      b.dataset.value = it.value;
      b.setAttribute('aria-pressed', it.value === select.value ? 'true' : 'false');
      if (it.disabled) b.disabled = true;
      b.innerHTML = '<span class="vs-card-ico" aria-hidden="true">' + (it.icon || '') + '</span>'
        + '<span class="vs-card-text"><span class="vs-card-name">' + escAttr(it.label) + '</span>'
        + (it.desc ? '<span class="vs-card-desc">' + escAttr(it.desc) + '</span>' : '') + '</span>'
        + '<svg class="vs-card-check" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>';
      b.addEventListener('click', function () { choose(it.value); });
      return b;
    }
    function section(title, list, flagHtml) {
      var wrap = document.createElement('section');
      wrap.className = 'vs-modal-section';
      var head = document.createElement('h3');
      head.innerHTML = (flagHtml || '') + '<span>' + escAttr(title) + '</span><small>' + list.length + '</small>';
      var grid = document.createElement('div');
      grid.className = 'vs-cards';
      list.forEach(function (it) { grid.appendChild(card(it)); });
      wrap.appendChild(head);
      wrap.appendChild(grid);
      body.appendChild(wrap);
    }
    function render() {
      body.innerHTML = '';
      var q = fold(query);
      var shown = choices.filter(function (it) {
        return (!filter || it.group === filter) && (!q || hasWords(it.key, q));
      });
      if (!q && !filter) {
        // The automatic / default choice, then what was picked lately.
        var top = items.filter(function (it) { return !it.value; });
        var recent = recentList(kind).map(function (v) {
          return choices.filter(function (it) { return it.value === v; })[0];
        }).filter(Boolean);
        if (top.length || recent.length) {
          var grid = document.createElement('div');
          grid.className = 'vs-cards vs-cards-top';
          top.forEach(function (it) { grid.appendChild(card(it)); });
          body.appendChild(grid);
          if (recent.length) section(t(meta, 'recent'), recent);
        }
      }
      var order = [];
      var bySection = {};
      shown.forEach(function (it) {
        var key = it.section || '';
        if (!bySection[key]) { bySection[key] = []; order.push(key); }
        bySection[key].push(it);
      });
      // Countries and categories in their own order, not the catalog's.
      var rank = Object.keys(sectionNames);
      order.sort(function (a, b) {
        var ra = rank.indexOf(a); var rb = rank.indexOf(b);
        return (ra === -1 ? 999 : ra) - (rb === -1 ? 999 : rb);
      });
      order.forEach(function (key) {
        var first = bySection[key][0];
        var flagHtml = isDialect && first.icon ? first.icon.replace('vs-flag', 'vs-flag vs-flag-sm') : '';
        section(sectionNames[key] || key || '', bySection[key], flagHtml);
      });
      empty.hidden = shown.length > 0 || (!q && !filter);
    }
    function choose(value) {
      var changed = select.value !== value;
      select.value = value;
      if (changed) select.dispatchEvent(new Event('change', { bubbles: true }));
      remember(kind, value);
      close();
    }

    var lastFocus = opener || document.activeElement;
    function close() {
      modal.hidden = true;
      document.documentElement.classList.remove('vs-modal-open');
      document.removeEventListener('keydown', onKey, true);
      modal.removeEventListener('click', onClick);
      input.removeEventListener('input', onInput);
      if (lastFocus && lastFocus.focus) lastFocus.focus();
    }
    function onClick(e) {
      if (e.target.closest && e.target.closest('[data-vs-close]')) close();
    }
    function onInput() { query = input.value; render(); }
    function cards() { return Array.prototype.slice.call(body.querySelectorAll('.vs-card:not([disabled])')); }
    function onKey(e) {
      if (e.key === 'Escape') { e.preventDefault(); if (input.value) { input.value = ''; onInput(); } else close(); return; }
      if (e.key === 'Tab') {
        // Keep focus inside the dialog.
        var focusables = Array.prototype.slice.call(dialog.querySelectorAll('button:not([disabled]), input'));
        var first = focusables[0];
        var last = focusables[focusables.length - 1];
        if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
        else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
        return;
      }
      var list = cards();
      var at = list.indexOf(document.activeElement);
      if (e.key === 'ArrowDown' && document.activeElement === input && list.length) { e.preventDefault(); list[0].focus(); return; }
      if (at === -1 || ['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown', 'Home', 'End'].indexOf(e.key) === -1) return;
      e.preventDefault();
      var rtl = getComputedStyle(dialog).direction === 'rtl';
      var next = at;
      if (e.key === 'Home') next = 0;
      else if (e.key === 'End') next = list.length - 1;
      else if (e.key === 'ArrowRight') next = at + (rtl ? -1 : 1);
      else if (e.key === 'ArrowLeft') next = at + (rtl ? 1 : -1);
      else {
        // Up and down: the nearest card in the row above or below.
        var here = list[at].getBoundingClientRect();
        var down = e.key === 'ArrowDown';
        var best = -1;
        var bestScore = Infinity;
        list.forEach(function (c, i) {
          var r = c.getBoundingClientRect();
          var dy = down ? r.top - here.top : here.top - r.top;
          if (dy < 4) return;
          var score = dy * 1000 + Math.abs(r.left - here.left);
          if (score < bestScore) { bestScore = score; best = i; }
        });
        if (best === -1) { if (!down) input.focus(); return; }
        next = best;
      }
      next = Math.max(0, Math.min(list.length - 1, next));
      list[next].focus();
      list[next].scrollIntoView({ block: 'nearest' });
    }

    render();
    modal.hidden = false;
    body.scrollTop = 0;
    document.documentElement.classList.add('vs-modal-open');
    document.addEventListener('keydown', onKey, true);
    modal.addEventListener('click', onClick);
    input.addEventListener('input', onInput);
    var picked = body.querySelector('.vs-card[aria-pressed="true"]');
    // On phones, opening the keyboard would hide the list: start on the current choice.
    var touch = window.matchMedia && window.matchMedia('(pointer: coarse)').matches;
    if (touch) { (picked || body).focus({ preventScroll: true }); }
    else { input.focus({ preventScroll: true }); }
    if (picked && picked.scrollIntoView && !picked.closest('.vs-cards-top')) {
      // Show the current choice in its country or category.
      var inSection = body.querySelectorAll('.vs-modal-section .vs-card[aria-pressed="true"]');
      var target = inSection[inSection.length - 1] || picked;
      target.scrollIntoView({ block: 'center' });
    }
  }

  // ---------- Toolbar above the text: tags by what they do ----------
  // Built from the panel's tag chips, so the two always offer the same tags.
  function buildToolbar(form, meta, insertTag) {
    var editor = form.querySelector('[data-vs-editor]');
    var tags = meta.tagMenus || [];
    if (!editor || !tags.length || !editor.parentNode) return null;
    var menus = [
      { key: 'reactions', icon: 'f-laugh', rows: [] },
      { key: 'emotions', icon: 'f-starstruck', rows: [] },
      { key: 'voice', icon: 'g-volume', rows: [] }
    ];
    tags.forEach(function (tag) {
      var row = {
        kind: tag.k,
        label: tag.l,
        key: tag.t,
        group: tag.g,
        groupLabel: tag.gl || '',
        search: fold(tag.l + ' ' + tag.t + ' ' + (tag.o || ''))
      };
      var menu = row.kind === 'delivery' ? (row.group === 'mood' ? menus[1] : menus[2]) : (row.group === 'pauses' ? menus[2] : menus[0]);
      menu.rows.push(row);
    });

    var bar = document.createElement('div');
    bar.className = 'vs-toolbar';
    bar.setAttribute('role', 'toolbar');
    bar.setAttribute('aria-label', t(meta, 'toolbar_label'));
    var openOne = null;
    function closeAll() { if (openOne) openOne(false); }
    document.addEventListener('click', function (e) { if (openOne && !(e.target.closest && e.target.closest('.vs-tb-item'))) closeAll(); });

    menus.forEach(function (menu) {
      if (!menu.rows.length) return;
      var item = document.createElement('div');
      item.className = 'vs-tb-item';
      var button = document.createElement('button');
      button.type = 'button';
      button.className = 'vs-tb-btn';
      button.setAttribute('aria-haspopup', 'true');
      button.setAttribute('aria-expanded', 'false');
      button.innerHTML = icon(menu.icon) + '<span>' + escAttr(t(meta, 'toolbar_' + menu.key)) + '</span>'
        + '<svg class="vs-tb-chev" viewBox="0 0 24 24" aria-hidden="true"><path d="M7 10l5 5 5-5"/></svg>';
      var pop = document.createElement('div');
      pop.className = 'vs-tb-pop';
      pop.hidden = true;
      pop.innerHTML = '<p class="vs-tb-hint">' + escAttr(t(meta, 'toolbar_' + menu.key + '_hint')) + '</p>'
        + '<label class="vs-tb-search"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/></svg>'
        + '<input type="search" autocomplete="off" placeholder="' + escAttr(t(meta, 'search_tags')) + '" aria-label="' + escAttr(t(meta, 'search_tags')) + '"></label>';
      var list = document.createElement('div');
      list.className = 'vs-tb-list';
      var lastGroup = null;
      menu.rows.forEach(function (row) {
        if (row.group !== lastGroup && row.groupLabel) {
          var head = document.createElement('div');
          head.className = 'vs-tb-group';
          head.dataset.group = row.group;
          head.textContent = row.groupLabel;
          list.appendChild(head);
          lastGroup = row.group;
        }
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'vs-tb-row';
        b.dataset.group = row.group;
        b.__search = row.search;
        var written = row.kind === 'delivery' ? '[' + row.label + ']' : '<' + row.label + '>';
        b.innerHTML = icon((meta.tags && meta.tags[row.key]) || (row.kind === 'delivery' ? 'f-neutral' : 'g-wave'))
          + '<span class="vs-tb-name">' + escAttr(row.label) + '</span><code dir="auto">' + escAttr(written) + '</code>';
        b.addEventListener('click', function () {
          toggle(false);
          insertTag(row.kind, row.label);
        });
        list.appendChild(b);
      });
      var none = document.createElement('p');
      none.className = 'vs-tb-empty';
      none.hidden = true;
      none.textContent = t(meta, 'no_results');
      pop.appendChild(list);
      pop.appendChild(none);
      var search = pop.querySelector('input');
      search.addEventListener('input', function () {
        var q = fold(search.value);
        var any = 0;
        var groupsShown = {};
        list.querySelectorAll('.vs-tb-row').forEach(function (r) {
          var on = !q || r.__search.indexOf(q) !== -1;
          r.hidden = !on;
          if (on) { any++; groupsShown[r.dataset.group] = true; }
        });
        list.querySelectorAll('.vs-tb-group').forEach(function (h) { h.hidden = !groupsShown[h.dataset.group]; });
        none.hidden = any > 0;
      });

      function toggle(open) {
        if (open) {
          closeAll();
          pop.hidden = false;
          pop.style.transform = '';
          // Keep the menu on screen.
          var r = pop.getBoundingClientRect();
          var shift = r.right > window.innerWidth - 8 ? window.innerWidth - 8 - r.right : (r.left < 8 ? 8 - r.left : 0);
          if (shift) pop.style.transform = 'translateX(' + shift + 'px)';
          openOne = toggle;
          if (!(window.matchMedia && window.matchMedia('(pointer: coarse)').matches)) search.focus({ preventScroll: true });
        } else {
          pop.hidden = true;
          if (openOne === toggle) openOne = null;
        }
        item.classList.toggle('is-open', open);
        button.setAttribute('aria-expanded', open ? 'true' : 'false');
      }
      button.addEventListener('click', function () { toggle(pop.hidden); });
      item.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && !pop.hidden) { e.preventDefault(); toggle(false); button.focus(); return; }
        if ((e.key === 'ArrowDown' || e.key === 'ArrowUp') && !pop.hidden) {
          var rows = Array.prototype.filter.call(list.querySelectorAll('.vs-tb-row'), function (r) { return !r.hidden; });
          if (!rows.length) return;
          e.preventDefault();
          var at = rows.indexOf(document.activeElement);
          var next = e.key === 'ArrowDown' ? Math.min(rows.length - 1, at + 1) : at - 1;
          if (next < 0) search.focus(); else rows[next].focus();
        }
      });
      item.appendChild(button);
      item.appendChild(pop);
      bar.appendChild(item);
    });
    editor.parentNode.insertBefore(bar, editor);
    return bar;
  }

  // ---------- How words are said: the member's own pronunciations ----------
  // A word as it is written, and how every new voice should say it (with vowel
  // marks, or spelled the way it sounds). The list is the member's; the server
  // applies it before a voice is read. Words from the list are underlined in
  // the text box. Three ways in: the toolbar's button, a small button on a word
  // selected in the text box, and one line under a finished voice.
  // Every Arabic vowel mark: the five used most in one row, the rest behind "more".
  // Each button shows the mark on a letter, with its Arabic name.
  var PRON_MARKS = [
    ['main', [['َ', 'fatha', 'ب'], ['ُ', 'damma', 'ب'], ['ِ', 'kasra', 'ب'], ['ْ', 'sukun', 'ب'], ['ّ', 'shadda', 'ب']]],
    ['tanween', [['ً', 'tanween_fath', 'ب'], ['ٌ', 'tanween_damm', 'ب'], ['ٍ', 'tanween_kasr', 'ب']]],
    ['other', [['ٓ', 'madda', 'ا'], ['ٰ', 'dagger_alef', 'ه'], ['ٔ', 'hamza_above', 'ا'], ['ٕ', 'hamza_below', 'ا']]]
  ];
  // Marks are given one letter at a time. A letter has one vowel (or sukun, or tanween),
  // and may also have a shadda; madda and the hamzas sit only on the letters that carry them.
  // Madda, the dagger alef and the two hamzas are alternatives: a letter carries one of them.
  var PRON_VOWELS = '\u064B\u064C\u064D\u064E\u064F\u0650\u0652';
  var PRON_SHADDA = '\u0651';
  var PRON_SUKUN = '\u0652';
  var PRON_HOSTS = { '\u0653': 'ا', '\u0655': 'ا', '\u0654': 'اويى' };
  // Written in this order after the letter: hamza, shadda, vowel, then the rest.
  var PRON_ORDER = { '\u0654': 0, '\u0655': 0, '\u0651': 1, '\u0670': 3, '\u0653': 3 };
  var PRON_HARAKAT = /[\u064B-\u0652]/g;
  function pronKind(mark) {
    return PRON_VOWELS.indexOf(mark) >= 0 ? 'vowel' : mark === PRON_SHADDA ? 'shadda' : 'other';
  }
  // The word as letters, each with its marks; spaces and other characters are kept as they are.
  function pronLetters(value) {
    var out = [];
    Array.prototype.forEach.call(String(value || ''), function (ch) {
      var last = out[out.length - 1];
      if (/[\u064B-\u065F\u0670]/.test(ch) && last && last.arabic) { last.marks.push(ch); return; }
      out.push({ base: ch, marks: [], space: /\s/.test(ch), arabic: /[\u0621-\u063A\u0641-\u064A\u0671-\u06D3]/.test(ch) });
    });
    return out;
  }
  function pronJoin(letters) {
    return letters.map(function (l) {
      return l.base + l.marks.slice().sort(function (a, b) {
        return (a in PRON_ORDER ? PRON_ORDER[a] : 2) - (b in PRON_ORDER ? PRON_ORDER[b] : 2);
      }).join('');
    }).join('');
  }
  function pronHasArabic(value) {
    return pronLetters(value).some(function (l) { return l.arabic; });
  }
  // True when every vowel mark sits on the last letter of its word: the end of a word is
  // seldom voiced, so the word is read as if it had no marks at all («ملكِ» is still «مَلَك»).
  function pronLastOnly(letters) {
    var marked = 0, lastOnly = true, word = [];
    function endWord() {
      word.forEach(function (l, i) {
        if (!l.marks.some(function (m) { return pronKind(m) !== 'other'; })) return;
        marked++;
        if (i < word.length - 1 || word.length < 2) lastOnly = false;
      });
      word = [];
    }
    letters.forEach(function (l) { if (l.arabic) word.push(l); else endWord(); });
    endWord();
    return marked > 0 && lastOnly;
  }

  function buildPron(form, meta, toolbar, textarea) {
    var cfg = meta.pron;
    var editor = form.querySelector('[data-vs-editor]');
    var P = window.ListenPron;
    if (!cfg || !editor || !textarea || !P) return null;
    var tr = function (key, vars) { return t({ i18n: cfg.i18n || {} }, key, vars); };
    var items = Array.isArray(cfg.items) ? cfg.items.slice() : [];
    // The words made ready once for the matcher, again whenever the list changes (with the
    // joined-letters twins for the list only when it is drawn).
    var ready = P.prepare(items);
    var scanReady = null;
    var limit = cfg.limit || 200;
    function setItems(list) { items = list; ready = P.prepare(items); scanReady = null; }
    function calm() { return !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches); }
    function coarse() { return !!(window.matchMedia && window.matchMedia('(pointer: coarse)').matches); }
    function chars(text) { return Array.from ? Array.from(String(text)).length : String(text).length; }

    if (!toolbar) {
      toolbar = document.createElement('div');
      toolbar.className = 'vs-toolbar';
      toolbar.setAttribute('role', 'toolbar');
      editor.parentNode.insertBefore(toolbar, editor);
    }
    var item = document.createElement('div');
    item.className = 'vs-tb-item vs-tb-pron';
    var button = document.createElement('button');
    button.type = 'button';
    button.className = 'vs-tb-btn';
    button.setAttribute('aria-haspopup', 'dialog');
    item.appendChild(button);
    var upgrade = toolbar.querySelector('.vs-tb-upgrade');
    toolbar.insertBefore(item, upgrade || null);

    // A dialogue's speaker labels ("Sara:" at a line's start) are never changed, as on the server.
    function labels() {
      // What the form sends (js/dialogue-mode.js keeps it): a dialogue only when the voice allows one.
      var on = document.getElementById('dialogueSelect');
      if (!on || on.value !== '1') return [];
      return Array.prototype.map.call(document.querySelectorAll('[data-dialogue-name]'), function (input, i) {
        return String(input.value || '').trim() || (i === 0 ? 'A' : 'B');
      });
    }
    ['input', 'change'].forEach(function (ev) {
      document.addEventListener(ev, function (e) {
        if (e.target && e.target.matches && e.target.matches('#dialogueToggle, [data-dialogue-name], select[name="voice_tier"]')) repaint();
      });
    });

    // The word (or up to three) selected in the text box: {word, dot, start, end}, or null.
    function selectedWord() {
      var s = textarea.selectionStart, e = textarea.selectionEnd;
      if (s == null || e == null || e <= s || e - s > 60) return null;
      var raw = textarea.value.slice(s, e);
      var w = raw.replace(/^[\s«»"'“”(\[]+/, '').replace(/[\s«»"'“”)\].,،؛:!?؟]+$/, '');
      if (!(w && w.split(/\s+/).length <= 3 && /[\p{L}]/u.test(w) && !/[<>\[\]\n]/.test(w))) return null;
      // Never a speaker's label or a tag: the selection holds a word the voice reads.
      var lineStart = textarea.value.lastIndexOf('\n', s - 1) + 1;
      var lineEnd = textarea.value.indexOf('\n', e);
      if (lineEnd < 0) lineEnd = textarea.value.length;
      var inLine = P.words(textarea.value.slice(lineStart, lineEnd), labels());
      if (!inLine.some(function (x) { return lineStart + x.start < e && lineStart + x.end > s; })) return null;
      // "Dr." selected (or "Dr" with its full stop right after): a saved «Dr.» is that word.
      var from = s + raw.indexOf(w);
      var rest = raw.slice(raw.indexOf(w) + w.length);
      return { word: w, dot: rest.charAt(0) === '.' || (rest === '' && textarea.value.charAt(e) === '.'), start: from, end: from + w.length };
    }
    // The button's label never changes; the small number beside it is how many words are saved.
    function drawButton() {
      button.innerHTML = icon('g-pron') + '<span class="vs-tb-label">' + escAttr(tr('button')) + '</span>'
        + (items.length ? '<small class="vs-tb-count">' + items.length + '</small>' : '');
    }

    // ---------- The dialog ----------
    var modal = document.createElement('div');
    modal.className = 'vs-modal vs-pron';
    modal.hidden = true;
    var rtlPage = document.documentElement.getAttribute('dir') === 'rtl';
    function markButtons(group) {
      return group[1].map(function (m) {
        return '<button type="button" class="vs-pron-mark" data-mark="' + m[0] + '" data-host="' + m[2] + '" aria-pressed="false" aria-label="' + escAttr(tr('mark_' + m[1])) + '">'
          + '<span class="vs-pron-mark-glyph" aria-hidden="true" dir="rtl">' + m[2] + m[0] + '</span><span class="vs-pron-mark-name" dir="auto">' + escAttr(tr('mark_' + m[1])) + '</span></button>';
      }).join('');
    }
    var svgClose = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>';
    var svgBack = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M19 12H5M11 6l-6 6 6 6"/></svg>';
    var svgEdit = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 20h4L19 9l-4-4L4 16v4zM13.5 6.5l4 4"/></svg>';
    var svgDelete = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 7h14M10 7V4.5h4V7M7 7l.8 12.5h8.4L17 7M10 11v5M14 11v5"/></svg>';
    var svgMore = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 9l6 6 6-6"/></svg>';
    // Hear the difference: the same letters read differently, from recordings made once.
    var examples = cfg.examples || {};
    modal.innerHTML = '<div class="vs-modal-backdrop" data-vs-close></div>'
      + '<div class="vs-modal-dialog" role="dialog" aria-modal="true" aria-labelledby="vsPronTitle">'
      + '<header class="vs-pron-head"><h2 id="vsPronTitle">' + escAttr(tr('title')) + '</h2>'
      + '<button type="button" class="vs-pron-icon vs-pron-help-btn" aria-expanded="false" aria-controls="vsPronHelp" aria-label="' + escAttr(tr('help')) + '"><span aria-hidden="true">' + (rtlPage ? '؟' : '?') + '</span></button>'
      + '<button type="button" class="vs-pron-icon" data-vs-close aria-label="' + escAttr(tr('close')) + '">' + svgClose + '</button></header>'
      + '<div class="vs-pron-tabs" role="tablist" aria-label="' + escAttr(tr('title')) + '">'
      + '<button type="button" role="tab" id="vsPronTabNew" data-tab="new" aria-selected="true" aria-controls="vsPronBody">' + escAttr(tr('tab_new')) + '</button>'
      + '<button type="button" role="tab" id="vsPronTabList" data-tab="list" aria-selected="false" aria-controls="vsPronBody" tabindex="-1">' + escAttr(tr('tab_list')) + ' <span class="vs-pron-total"></span></button></div>'
      + '<div class="vs-pron-body" id="vsPronBody" role="tabpanel" aria-labelledby="vsPronTabNew">'
      // Behind «؟», and open on a first visit: the example to listen to, and what saving a word does.
      + '<div class="vs-pron-fold vs-pron-help is-folded" id="vsPronHelp" inert><div class="vs-pron-fold-in"><section class="vs-pron-help-card" aria-label="' + escAttr(tr('help')) + '">'
      + '<p class="vs-pron-help-text"></p><div class="vs-pron-example-row"></div>'
      + '<p class="vs-pron-help-foot">' + escAttr(tr('foot')) + '</p></section></div></div>'
      + '<p class="vs-pron-limit-note" hidden>' + escAttr(tr('limit_reached', { count: limit })) + '</p>'
      // Step 1: which word. The member's own text, every word a button, and one field for a word that is not in it.
      + '<section class="vs-pron-view" data-view="pick">'
      + '<h3 class="vs-pron-q" id="vsPronPickQ">' + escAttr(tr('pick_title')) + '</h3>'
      + '<div class="vs-pron-pick" role="group" aria-labelledby="vsPronPickQ" hidden></div>'
      + '<form class="vs-pron-other" novalidate><input name="word" maxlength="60" autocomplete="off" autocapitalize="off" spellcheck="false" dir="auto" enterkeyhint="next" aria-label="' + escAttr(tr('other_label')) + '">'
      + '<button type="submit" class="vs-pron-next">' + escAttr(tr('next')) + '</button></form>'
      + '<p class="vs-pron-field-error" id="vsPronOtherError" data-error="other" role="alert" hidden></p>'
      + '</section>'
      // Step 2: how it is said. One tile per letter, the marks for the chosen letter, or one field to write it as it sounds.
      + '<form class="vs-pron-view" data-view="word" id="vsPronForm" novalidate hidden>'
      + '<button type="button" class="vs-pron-link vs-pron-back">' + svgBack + '<span>' + escAttr(tr('back')) + '</span></button>'
      // The word as written is named once, in the question; the large word under it is how it will be said.
      + '<h3 class="vs-pron-q" id="vsPronSaidQ">' + escAttr(tr('said_title', { word: '\u0001' })).replace('\u0001', '<bdi class="vs-pron-from" dir="auto"></bdi>') + '</h3>'
      + '<p class="vs-pron-said"><span class="vs-pron-sr">' + escAttr(tr('said_as')) + ' </span><bdi class="vs-pron-to" dir="auto" aria-live="polite"></bdi></p>'
      + '<p class="vs-pron-field-error" id="vsPronWordError" data-error="word" role="alert" hidden></p>'
      + '<div class="vs-pron-by-marks">'
      + '<div class="vs-pron-letters" role="group" aria-label="' + escAttr(tr('letters_label')) + '" dir="rtl"></div>'
      + '<div class="vs-pron-marks" role="group" aria-label="' + escAttr(tr('marks_label')) + '">' + markButtons(PRON_MARKS[0]) + '</div>'
      + '</div>'
      + '<div class="vs-pron-by-ear" hidden><input name="spoken" maxlength="80" autocomplete="off" autocapitalize="off" spellcheck="false" dir="auto" enterkeyhint="done" aria-label="' + escAttr(tr('spoken_label')) + '"></div>'
      + '<p class="vs-pron-field-error" id="vsPronSpokenError" data-error="spoken" role="alert" hidden></p>'
      // Right under the marks, where the eye is; the letters, the marks and the save button stay where they are.
      + '<p class="vs-pron-lastnote" role="status" hidden></p>'
      + '<div class="vs-pron-links"><button type="button" class="vs-pron-link vs-pron-mode"></button>'
      + '<button type="button" class="vs-pron-link vs-pron-more-btn" aria-expanded="false" aria-controls="vsPronMore">' + '<span>' + escAttr(tr('more_marks')) + '</span>' + svgMore + '</button></div>'
      // Under the link that opens them, so the link stays where it was tapped.
      + '<div class="vs-pron-fold vs-pron-more is-folded" id="vsPronMore" inert><div class="vs-pron-fold-in">'
      + '<div class="vs-pron-marks is-three" role="group" aria-label="' + escAttr(tr('more_marks')) + '">' + markButtons(PRON_MARKS[1]) + '</div>'
      + '<div class="vs-pron-marks is-four">' + markButtons(PRON_MARKS[2]) + '</div></div></div>'
      // Joined letters («والعلم»): a tick, there only when the text holds such forms (or the word already has it on).
      + '<label class="vs-pron-also" hidden><input type="checkbox" name="with_prefixes"><span class="vs-pron-also-text"></span></label>'
      + '</form>'
      // «كلماتي»: the saved words, each with edit and delete; a deleted word leaves Undo in its place.
      + '<section class="vs-pron-view" data-view="list" hidden>'
      + '<p class="vs-pron-field-error" id="vsPronListError" data-error="list" role="alert" hidden></p>'
      + '<ul class="vs-pron-list"></ul><p class="vs-pron-empty" hidden>' + escAttr(tr('empty')) + '</p>'
      + '<p class="vs-pron-list-foot">' + escAttr(tr('foot')) + '</p>'
      + '</section>'
      + '<p class="vs-pron-sr vs-pron-status" role="status" aria-live="polite"></p>'
      + '</div>'
      // The save button stays in view however far the step is scrolled; the line above it is
      // always there, so nothing that appears in the step moves the button.
      + '<footer class="vs-pron-foot" hidden><p class="vs-pron-save-note" id="vsPronSaveNote">' + escAttr(tr('save_note')) + '</p>'
      + '<button type="submit" form="vsPronForm" class="vs-pron-save" aria-describedby="vsPronSaveNote">' + escAttr(tr('save')) + '</button></footer>'
      + '</div>';
    // Where the text box is kept out of visit recordings (the demo), so is the panel that shows its text.
    if (textarea.hasAttribute('data-clarity-mask')) modal.setAttribute('data-clarity-mask', textarea.getAttribute('data-clarity-mask'));
    document.body.appendChild(modal);
    var dialog = modal.querySelector('.vs-modal-dialog');
    var body = modal.querySelector('.vs-pron-body');
    var views = Array.prototype.slice.call(modal.querySelectorAll('.vs-pron-view'));
    var tabNew = modal.querySelector('#vsPronTabNew');
    var tabList = modal.querySelector('#vsPronTabList');
    var total = modal.querySelector('.vs-pron-total');
    var limitNote = modal.querySelector('.vs-pron-limit-note');
    var pickBox = modal.querySelector('.vs-pron-pick');
    var otherForm = modal.querySelector('.vs-pron-other');
    var otherIn = otherForm.querySelector('input');
    var wordForm = modal.querySelector('#vsPronForm');
    var fromEl = modal.querySelector('.vs-pron-from');
    var toEl = modal.querySelector('.vs-pron-to');
    var byMarks = modal.querySelector('.vs-pron-by-marks');
    var byEar = modal.querySelector('.vs-pron-by-ear');
    var spokenIn = byEar.querySelector('input');
    var lettersBox = modal.querySelector('.vs-pron-letters');
    var moreBox = modal.querySelector('.vs-pron-more');
    var moreBtn = modal.querySelector('.vs-pron-more-btn');
    var modeBtn = modal.querySelector('.vs-pron-mode');
    var alsoBox = modal.querySelector('.vs-pron-also');
    var alsoIn = alsoBox.querySelector('input');
    var alsoText = alsoBox.querySelector('.vs-pron-also-text');
    var lastNote = modal.querySelector('.vs-pron-lastnote');
    var list = modal.querySelector('.vs-pron-list');
    var empty = modal.querySelector('.vs-pron-empty');
    var statusEl = modal.querySelector('.vs-pron-status');
    var footEl = modal.querySelector('.vs-pron-foot');
    var saveBtn = modal.querySelector('.vs-pron-save');
    var marks = Array.prototype.slice.call(modal.querySelectorAll('.vs-pron-mark'));
    var view = 'pick';
    var opener = null;
    var draft = null;
    var justSaved = null;
    // The word being set: {word, spoken, mode ('marks' or 'ear'), letters, at, joined, editing, base, start}.
    var cur = null;

    function setFold(box, folded) {
      box.classList.toggle('is-folded', folded);
      if (folded) box.setAttribute('inert', ''); else box.removeAttribute('inert');
      // The room given to the step for the other marks (seeMore) goes with them.
      if (folded && box === moreBox) wordForm.style.paddingBottom = '';
    }
    // Said by a screen reader: the text arrives a frame after the line is emptied, so the same
    // news twice is said twice.
    function say(text) {
      statusEl.textContent = '';
      requestAnimationFrame(function () { statusEl.textContent = text; });
    }
    // A line in the page's own direction, each word the member wrote kept whole inside it
    // («محمد» in an English line, "Listen" in an Arabic one).
    function wordsHtml(key, vars) {
      return String((cfg.i18n || {})[key] || '').split(/(:word|:spoken)/).map(function (part) {
        var name = part === ':word' ? 'word' : part === ':spoken' ? 'spoken' : null;
        return name && vars[name] != null ? '<bdi>' + escAttr(vars[name]) + '</bdi>' : escAttr(part);
      }).join('');
    }
    // «وكذلك: «ومحمد»، «بمحمد»»: each form kept whole in either direction of the page.
    function formsHtml(key, forms) {
      var parts = tr(key, { forms: '\u0000' }).split('\u0000');
      return escAttr(parts[0]) + forms.slice(0, 3).map(function (f) { return '<bdi dir="rtl">«' + escAttr(f) + '»</bdi>'; }).join(escAttr(tr('list_sep'))) + escAttr(parts[1] || '');
    }

    // ---------- Errors, each under the field that caused it ----------
    // other: the word typed in step 1. word: the word of step 2, under the word itself.
    // spoken: how it is said, under the letters or the field. list: a row's action that failed.
    function errorInput(field) { return field === 'other' ? otherIn : field === 'spoken' && cur && cur.mode === 'ear' ? spokenIn : null; }
    function fieldError(field, text, focus) {
      var el = modal.querySelector('[data-error="' + field + '"]');
      var input = errorInput(field);
      var turn = (+el.dataset.turn || 0) + 1;
      el.dataset.turn = turn;
      el.textContent = '';
      el.hidden = false;
      requestAnimationFrame(function () { if (!el.hidden && +el.dataset.turn === turn) el.textContent = text; });
      if (input) {
        input.setAttribute('aria-invalid', 'true');
        input.setAttribute('aria-describedby', el.id);
        if (focus) input.focus({ preventScroll: true });
      }
      if (field === 'spoken') byMarks.classList.add('is-invalid');
      el.scrollIntoView({ block: 'nearest' });
    }
    function clearFieldError(field) {
      var el = modal.querySelector('[data-error="' + field + '"]');
      if (el.hidden) return;
      el.hidden = true;
      el.textContent = '';
      [otherIn, spokenIn].forEach(function (input) {
        if (input.getAttribute('aria-describedby') !== el.id) return;
        input.removeAttribute('aria-invalid');
        input.removeAttribute('aria-describedby');
      });
      if (field === 'spoken') byMarks.classList.remove('is-invalid');
    }
    function clearErrors() { ['other', 'word', 'spoken', 'list'].forEach(clearFieldError); }

    // ---------- The example, by the voice's language: Arabic letters with vowel marks, or an English spelling ----------
    var helpBox = modal.querySelector('.vs-pron-help');
    var helpBtn = modal.querySelector('.vs-pron-help-btn');
    var exText = modal.querySelector('.vs-pron-help-text');
    var exRow = modal.querySelector('.vs-pron-example-row');
    var exAudio = null;
    var exPlaying = null;
    function stopExample() {
      if (exAudio) exAudio.pause();
      if (exPlaying) { exPlaying.classList.remove('is-playing'); exPlaying.setAttribute('aria-pressed', 'false'); }
      exPlaying = null;
    }
    // The voice's language decides what helps: Arabic marks for an Arabic voice, an
    // English spelling for an English one (the marks mean nothing to it).
    function voiceLang() {
      var langSelect = form.querySelector('select[name="target_language"]');
      return langSelect && langSelect.value === 'en' ? 'en' : 'ar';
    }
    // Open or closed: the member's own choice once they have made one (kept in this browser);
    // until then open on a first visit and closed for a member who already has saved words.
    var EX_KEY = 'listen:pron-example';
    function exChoice() { try { return window.localStorage.getItem(EX_KEY); } catch (e) { return null; } }
    // helpOpen is the member's choice for this visit; step 2 keeps the card behind «؟» all the
    // same, so the word's letters and marks are in view, and the card is back with step 1 and the list.
    var helpOpen = false;
    function foldHelp(folded) {
      if (folded) stopExample();
      setFold(helpBox, folded);
      helpBtn.setAttribute('aria-expanded', folded ? 'false' : 'true');
    }
    helpBtn.addEventListener('click', function () {
      var folded = !helpBox.classList.contains('is-folded');
      foldHelp(folded);
      helpOpen = !folded;
      try { window.localStorage.setItem(EX_KEY, folded ? 'closed' : 'open'); } catch (e) {}
    });
    // An example word with its vowel marks in colour, since the marks are what it shows. A browser
    // colours a mark only with its letter, so the word is drawn twice in one place: marked, in the
    // marks' colour, and over it the bare letters in the text's colour.
    var EX_MARKS = /[\u064B-\u0652\u0670]/g;
    function exampleWord(spoken) {
      var bare = String(spoken).replace(EX_MARKS, '');
      if (bare === spoken) return escAttr(spoken);
      return '<span class="vs-pron-example-marks" data-word="' + escAttr(spoken) + '">' + escAttr(spoken) + '</span>'
        + '<span class="vs-pron-example-letters" aria-hidden="true">' + escAttr(bare) + '</span>';
    }
    // Only where the two fall on each other exactly: in a font that moves its letters for a mark,
    // the word is shown plain.
    function checkExampleMarks() {
      Array.prototype.forEach.call(exRow.querySelectorAll('.vs-pron-example-marks'), function (marked) {
        var letters = marked.nextElementSibling;
        var a = marked.getBoundingClientRect().width;
        var b = letters ? letters.getBoundingClientRect().width : 0;
        if (!a || !b || Math.abs(a - b) <= 0.5) return;
        marked.parentNode.textContent = marked.getAttribute('data-word');
      });
    }
    function drawExample() {
      stopExample();
      var lang = voiceLang();
      var ex = examples[lang] || {};
      var choice = exChoice();
      helpOpen = !(choice === 'closed' || (choice !== 'open' && items.length > 0));
      foldHelp(!helpOpen || view === 'word');
      exText.textContent = ex.text || '';
      exRow.innerHTML = '';
      exRow.hidden = !ex.items || !ex.items.length;
      (ex.items || []).forEach(function (it) {
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'vs-pron-example-item';
        b.setAttribute('aria-pressed', 'false');
        b.innerHTML = '<strong class="vs-pron-example-word" dir="auto">' + exampleWord(it.spoken) + '</strong>'
          + '<span class="vs-pron-example-cap"><span class="vs-pron-play" aria-hidden="true"><svg viewBox="0 0 24 24"><path class="vs-pron-play-on" d="M8 5.5v13l11-6.5z"/><path class="vs-pron-play-off" d="M7.5 5.5h3v13h-3zM13.5 5.5h3v13h-3z"/></svg></span>'
          + '<small class="vs-pron-example-gloss">' + escAttr(it.gloss || '') + '</small></span>';
        b.setAttribute('aria-label', tr('example_play', { word: it.spoken }) + (it.gloss ? ' (' + it.gloss + ')' : ''));
        b.addEventListener('click', function () {
          if (exPlaying === b) { stopExample(); return; }
          stopExample();
          exAudio = exAudio || new Audio();
          exAudio.src = it.audio;
          exAudio.onended = stopExample;
          exAudio.play().then(function () { exPlaying = b; b.classList.add('is-playing'); b.setAttribute('aria-pressed', 'true'); }).catch(stopExample);
        });
        exRow.appendChild(b);
      });
      // Once the panel is on screen, and again when the site's font has come.
      window.requestAnimationFrame(checkExampleMarks);
      if (document.fonts && document.fonts.ready) document.fonts.ready.then(checkExampleMarks);
    }

    // ---------- Steps and tabs: only the body changes, with a short crossfade ----------
    function show(next, quiet) {
      var changed = next !== view;
      view = next;
      views.forEach(function (v) { v.hidden = v.dataset.view !== next; });
      footEl.hidden = next !== 'word';
      var onList = next === 'list';
      tabNew.setAttribute('aria-selected', onList ? 'false' : 'true');
      tabList.setAttribute('aria-selected', onList ? 'true' : 'false');
      tabNew.tabIndex = onList ? -1 : 0;
      tabList.tabIndex = onList ? 0 : -1;
      body.setAttribute('aria-labelledby', onList ? 'vsPronTabList' : 'vsPronTabNew');
      if (changed) foldHelp(!helpOpen || next === 'word');
      drawLimit();
      body.scrollTop = 0;
      views.forEach(function (v) { v.classList.remove('is-swap'); });
      if (!quiet && changed && !modal.hidden && !calm()) {
        var shown = views.filter(function (v) { return !v.hidden; })[0];
        shown.offsetWidth; // eslint-disable-line no-unused-expressions
        shown.classList.add('is-swap');
      }
    }
    function drawLimit() {
      limitNote.hidden = !(items.length >= limit && view !== 'list' && !(view === 'word' && cur && cur.editing));
    }
    function drawTotal() { total.textContent = String(items.length); total.hidden = !items.length; }

    // ---------- Step 1: which word ----------
    function findSaved(list, word) {
      var k = P.key(word);
      return (list || []).filter(function (it) { return P.key(it.word) === k; })[0] || null;
    }
    // The text as the member wrote it: each word the voice reads is a button (never a tag or a
    // speaker's label), and a word already saved is underlined as in the text box, whole.
    function drawPick() {
      var text = textarea.value;
      var has = text.trim() !== '';
      var found = has ? underlined(text) : [];
      var words = has ? P.words(text, labels()) : [];
      var html = '';
      var at = 0;
      var mi = 0;
      var count = 0;
      words.forEach(function (w) {
        if (w.end <= at) return;
        while (mi < found.length && found[mi].end <= w.start) mi++;
        var m = found[mi] && found[mi].start < w.end && w.start < found[mi].end ? found[mi] : null;
        var s = m ? Math.min(m.start, w.start) : w.start;
        var e = m ? Math.max(m.end, w.end) : w.end;
        if (s < at) s = at;
        var shown = text.slice(s, e);
        html += esc(text.slice(at, s)) + '<button type="button" class="vs-pron-w' + (m ? ' is-saved' + (m.joined ? ' is-joined' : '') : '') + '" tabindex="' + (count ? -1 : 0) + '"'
          + (m ? ' data-saved="' + escAttr(m.word) + '" aria-label="' + escAttr(tr('edit_word', { word: shown })) + '"' : '') + '>' + esc(shown) + '</button>';
        at = e;
        count++;
      });
      html += esc(text.slice(at));
      var pageWay = window.getComputedStyle(textarea).direction === 'rtl' ? 'rtl' : 'ltr';
      if (textarea.dir === 'auto') { // lines in both languages: each runs its own way, as in the text box
        html = html.split('\n').map(function (line) {
          var words = document.createElement('div');
          words.innerHTML = line;
          var way = textDir(words.textContent, pageWay);
          return '<div dir="' + (way === 'auto' ? pageWay : way) + '">' + (line || '\n') + '</div>';
        }).join('');
      }
      pickBox.innerHTML = html;
      pickBox.hidden = !count;
      pickBox.setAttribute('dir', pageWay);
      otherIn.placeholder = tr(count ? 'other_placeholder' : 'other_label');
    }
    function toPick(quiet) {
      cur = null;
      clearErrors();
      drawPick();
      show('pick', quiet);
    }
    // A word from the text or the field: as the member's own word when it is saved already.
    function pickWord(written, dot) {
      var word = P.clean(written);
      var known = findSaved(items, word) || (dot ? findSaved(items, word + '.') : null);
      toWord(word, known);
    }
    pickBox.addEventListener('click', function (e) {
      var b = e.target.closest && e.target.closest('.vs-pron-w');
      if (!b) return;
      var known = b.dataset.saved != null ? findSaved(items, b.dataset.saved) : null;
      if (known) toWord(known.word, known); else pickWord(b.textContent, false);
      focusStep();
    });
    // One stop for Tab; the arrow keys move along the words in reading order, Home and End to either end.
    pickBox.addEventListener('keydown', function (e) {
      var here = e.target.closest && e.target.closest('.vs-pron-w');
      if (!here) return;
      var all = Array.prototype.slice.call(pickBox.querySelectorAll('.vs-pron-w'));
      var at = all.indexOf(here);
      var forward = here.closest('[dir]').getAttribute('dir') === 'rtl' ? 'ArrowLeft' : 'ArrowRight';
      var backward = forward === 'ArrowLeft' ? 'ArrowRight' : 'ArrowLeft';
      if (e.key === forward || e.key === 'ArrowDown') at++;
      else if (e.key === backward || e.key === 'ArrowUp') at--;
      else if (e.key === 'Home') at = 0;
      else if (e.key === 'End') at = all.length - 1;
      else return;
      e.preventDefault();
      if (at < 0 || at >= all.length) return;
      here.tabIndex = -1;
      all[at].tabIndex = 0;
      all[at].focus();
    });
    otherIn.addEventListener('input', function () { clearFieldError('other'); });
    otherForm.addEventListener('submit', function (e) {
      e.preventDefault();
      var typed = P.clean(otherIn.value);
      clearFieldError('other');
      var problem = checkWord(typed.replace(PRON_HARAKAT, ''));
      if (problem) { fieldError('other', tr(problem), true); return; }
      otherIn.value = '';
      pickWord(typed, false);
      focusStep();
    });

    // ---------- Step 2: how it is said ----------
    // The dialect chosen in the studio: its name, and whether it is Fusha.
    function noteDialect() {
      var select = form.querySelector('select[name="dialect"]');
      var code = select ? select.value : '';
      var option = select && select.selectedIndex >= 0 ? select.options[select.selectedIndex] : null;
      return { fusha: (cfg.fusha || []).indexOf(code) >= 0, name: code && option ? option.textContent.trim() : '' };
    }
    function arabicIndexes(letters) {
      return letters.map(function (l, i) { return l.arabic ? i : -1; }).filter(function (i) { return i >= 0; });
    }
    function tileAt(i) { return lettersBox.querySelector('.vs-pron-letter[data-i="' + i + '"]'); }
    // Joined forms of this word in the text now («الجهال», «وجهال»): what the tick would add, found
    // by the matcher itself beside the member's other words.
    function joinedForms() {
      var word = P.clean(cur.word);
      var spoken = P.clean(cur.spoken);
      if (!textarea.value.trim() || !P.prefixesAllowed(word, spoken)) return [];
      var k = P.key(word);
      var others = items.filter(function (it) { return P.key(it.word) !== k; });
      var probe = { id: 'new', word: word, spoken: spoken, with_prefixes: false };
      return P.scan(textarea.value, P.prepare(others.concat([probe]), true), labels()).also['new'] || [];
    }
    function drawAlso() {
      var allowed = P.prefixesAllowed(P.clean(cur.word), P.clean(cur.spoken));
      var forms = allowed ? joinedForms() : [];
      // A word saved with its joined forms keeps the tick in view on any text, so an edit never drops it unseen.
      var shown = allowed && (forms.length > 0 || cur.joined);
      alsoBox.hidden = !shown;
      if (shown) alsoText.innerHTML = forms.length ? formsHtml('also', forms) : escAttr(tr('also_joined'));
      alsoIn.checked = !!cur.joined;
    }
    // The large word, and the note about a last letter's mark: the only parts a mark changes
    // besides its own letter and the marks row.
    function drawSaid() {
      toEl.textContent = cur.spoken || cur.word;
      toEl.classList.toggle('is-same', !cur.spoken || cur.spoken === cur.word);
      fitSaid();
      var dialect = noteDialect();
      var letters = cur.mode === 'marks' ? cur.letters : pronLetters(cur.spoken);
      lastNote.hidden = voiceLang() !== 'ar' || dialect.fusha || !pronLastOnly(letters);
      if (!lastNote.hidden) lastNote.textContent = dialect.name ? tr('last_only', { dialect: dialect.name }) : tr('last_only_any');
    }
    function drawMarks() {
      var chosen = cur.mode === 'marks' && cur.at >= 0 ? cur.letters[cur.at] : null;
      marks.forEach(function (b) {
        var mark = b.dataset.mark;
        var fits = !!chosen && (!PRON_HOSTS[mark] || PRON_HOSTS[mark].indexOf(chosen.base) >= 0);
        var on = !!chosen && chosen.marks.indexOf(mark) >= 0;
        // Drawn on the chosen letter; a mark that letter cannot carry, on one that can.
        var glyph = (chosen && fits ? chosen.base : b.dataset.host) + mark;
        var glyphEl = b.firstChild;
        if (glyphEl.textContent !== glyph) glyphEl.textContent = glyph;
        if (b.disabled !== !fits) {
          if (!fits && document.activeElement === b) {
            // The focused mark no longer fits this letter: focus stays with the marks.
            var other = marks.filter(function (x) { return !PRON_HOSTS[x.dataset.mark]; })[0];
            if (other) other.focus({ preventScroll: true });
          }
          b.disabled = !fits;
        }
        b.setAttribute('aria-pressed', on ? 'true' : 'false');
      });
      fitMarkGlyphs();
    }
    // ---------- Marks stay inside their boxes ----------
    // A tall letter with marks stacked on it («أُّ», «لَّ») can reach past the tile or the button that
    // shows it. The ink is measured in the box's own font, and only what would leave its box is
    // moved or made smaller: every other tile and button stays exactly as it is.
    var inkCtx = null;
    var INK_EDGE = 5;
    var MARK_EDGE = 6;
    function inkOf(el, text) {
      if (!inkCtx) inkCtx = document.createElement('canvas').getContext('2d');
      var cs = window.getComputedStyle(el);
      inkCtx.font = cs.fontStyle + ' ' + cs.fontWeight + ' ' + cs.fontSize + ' ' + cs.fontFamily;
      inkCtx.direction = 'rtl';
      var m = inkCtx.measureText(text);
      var ink = { up: m.actualBoundingBoxAscent, down: m.actualBoundingBoxDescent, lineUp: m.fontBoundingBoxAscent, lineDown: m.fontBoundingBoxDescent, size: parseFloat(cs.fontSize) };
      return isFinite(ink.up + ink.down + ink.lineUp + ink.lineDown + ink.size) ? ink : null;
    }
    // A letter's tile: its text line is centred in the tile (line-height 1).
    function fitTile(b) {
      b.style.fontSize = '';
      b.style.paddingTop = '';
      b.style.paddingBottom = '';
      var h = b.clientHeight;
      var text = b.textContent;
      var ink = h && text ? inkOf(b, text) : null;
      if (!ink) return;
      var cs = window.getComputedStyle(b);
      var pt = parseFloat(cs.paddingTop) || 0;
      var pb = parseFloat(cs.paddingBottom) || 0;
      var place = function (scale) {
        var base = pt + (h - pt - pb) / 2 + (ink.lineUp - ink.lineDown) * scale / 2;
        return { top: base - ink.up * scale, bottom: base + ink.down * scale };
      };
      var at = place(1);
      if (at.top >= INK_EDGE && at.bottom <= h - INK_EDGE) return;
      var scale = Math.max(0.6, Math.min(1, (h - INK_EDGE * 2) / (ink.up + ink.down)));
      at = place(scale);
      if (scale < 1) b.style.fontSize = (ink.size * scale).toFixed(2) + 'px';
      // The line is centred between the paddings: twice the distance on one side moves it by that distance.
      if (at.top < INK_EDGE) b.style.paddingTop = (pt + (INK_EDGE - at.top) * 2).toFixed(2) + 'px';
      else if (at.bottom > h - INK_EDGE) b.style.paddingBottom = (pb + (at.bottom - (h - INK_EDGE)) * 2).toFixed(2) + 'px';
    }
    // The mark buttons, all together. Each shows the chosen letter with one mark: on a tall letter a
    // mark above reaches for the button's edge, and under a deep one a kasra reaches for the mark's
    // name. One distance for the whole set (and, only if no distance clears both, one size) keeps
    // every glyph inside, and the letters on the buttons on one line with each other. Drawn with a
    // transform, so no button changes its size.
    function fitMarkGlyphs() {
      ['--pron-glyph-scale', '--pron-glyph-shift', '--pron-glyph-base'].forEach(function (name) { wordForm.style.removeProperty(name); });
      var rows = [];
      var origin = 0;
      marks.forEach(function (b) {
        var g = b.firstChild;
        var name = b.lastChild;
        if (!b.clientHeight || !g || !name || !g.getBoundingClientRect) return;
        var ink = inkOf(g, g.textContent);
        if (!ink) return;
        var br = b.getBoundingClientRect();
        var gr = g.getBoundingClientRect();
        // The baseline, from the glyph's own top: the glyph is made smaller about this line.
        origin = (gr.height - (ink.lineUp + ink.lineDown)) / 2 + ink.lineUp;
        rows.push({ base: gr.top - br.top + origin, up: ink.up, down: ink.down, floor: name.getBoundingClientRect().top - br.top - 2 });
      });
      if (!rows.length) return;
      // At size k: the distances down that keep every glyph off its button's edge, and off its name.
      var range = function (k) {
        var least = -Infinity, most = Infinity;
        rows.forEach(function (r) {
          least = Math.max(least, MARK_EDGE - r.base + k * r.up);
          most = Math.min(most, r.floor - r.base - k * r.down);
        });
        return [least, most];
      };
      var k = 1;
      var at = range(k);
      while (at[0] > at[1] && k > 0.7) { k = Math.round((k - 0.02) * 100) / 100; at = range(k); }
      var shift = at[0] > at[1] ? (at[0] + at[1]) / 2 : at[0] > 0 ? at[0] : at[1] < 0 ? at[1] : 0;
      if (k === 1 && !shift) return;
      wordForm.style.setProperty('--pron-glyph-base', origin.toFixed(2) + 'px');
      if (k < 1) wordForm.style.setProperty('--pron-glyph-scale', String(k));
      if (shift) wordForm.style.setProperty('--pron-glyph-shift', shift.toFixed(2) + 'px');
    }
    // The word as it will be said: marks stacked on a tall letter would reach the question over it,
    // and a mark under a deep one the letters below. The word is then moved a little, or drawn a
    // little smaller about its own line, with a transform: nothing around it moves.
    function fitSaid() {
      toEl.style.transform = '';
      toEl.style.transformOrigin = '';
      var text = toEl.textContent;
      var cs = toEl.clientHeight && text ? window.getComputedStyle(toEl) : null;
      var ink = cs ? inkOf(toEl, text) : null;
      var line = cs ? parseFloat(cs.lineHeight) : 0;
      // One line only: a name that wraps has its own, smaller size.
      if (!ink || !line || toEl.clientHeight > line * 1.5) return;
      var base = (line - (ink.lineUp + ink.lineDown)) / 2 + ink.lineUp;
      // How far the marks may reach past the word's own line: toward the question, toward the letters.
      var over = 8, under = 3;
      var k = Math.max(0.72, Math.min(1, (line + over + under) / (ink.up + ink.down)));
      var least = k * ink.up - base - over;
      var most = line + under - base - k * ink.down;
      var shift = least > most ? (least + most) / 2 : least > 0 ? least : most < 0 ? most : 0;
      if (k === 1 && !shift) return;
      toEl.style.transformOrigin = '50% ' + base.toFixed(2) + 'px';
      toEl.style.transform = 'translateY(' + shift.toFixed(2) + 'px) scale(' + k.toFixed(3) + ')';
    }
    function fitGlyphs() {
      Array.prototype.forEach.call(lettersBox.querySelectorAll('.vs-pron-letter'), fitTile);
      fitMarkGlyphs();
      fitSaid();
    }
    // One tile per letter, made once for the word: a tap on a letter or a mark only changes what
    // the tiles say, never the tiles themselves. A name of several words keeps each word whole.
    function buildLetters() {
      var usable = arabicIndexes(cur.letters);
      if (usable.indexOf(cur.at) < 0) cur.at = usable.length ? usable[0] : -1;
      lettersBox.innerHTML = '';
      var group = null;
      cur.letters.forEach(function (l, i) {
        if (l.space) { group = null; return; }
        if (!group) {
          group = document.createElement('span');
          group.className = 'vs-pron-letter-word';
          lettersBox.appendChild(group);
        }
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'vs-pron-letter';
        b.dataset.i = i;
        b.disabled = !l.arabic;
        group.appendChild(b);
        drawLetter(i);
      });
      fitLetters();
    }
    function drawLetter(i) {
      var b = tileAt(i);
      if (!b) return;
      var text = pronJoin([cur.letters[i]]);
      if (b.textContent !== text) b.textContent = text;
      fitTile(b);
      b.tabIndex = i === cur.at ? 0 : -1;
      b.setAttribute('aria-pressed', i === cur.at ? 'true' : 'false');
      b.setAttribute('aria-label', tr('letter', { letter: text }));
    }
    // A long word takes two even rows (five and four, never seven and two).
    function fitLetters() {
      var groups = lettersBox.querySelectorAll('.vs-pron-letter-word');
      // A name of several words takes smaller tiles, so its marks stay in view beside them.
      wordForm.classList.toggle('is-name', groups.length > 1);
      if (!groups.length || !lettersBox.clientWidth) return;
      var first = groups[0].firstChild;
      var style = window.getComputedStyle(groups[0]);
      var gap = parseFloat(style.columnGap || style.gap) || 0;
      var tile = first.offsetWidth;
      var fit = Math.max(1, Math.floor((lettersBox.clientWidth + gap) / (tile + gap)));
      Array.prototype.forEach.call(groups, function (g) {
        var n = g.children.length;
        var rows = Math.ceil(n / fit);
        var perRow = Math.ceil(n / rows);
        g.style.maxWidth = rows > 1 ? (perRow * tile + (perRow - 1) * gap) + 'px' : '';
      });
      // The tiles have their size now (a name's are smaller): what they hold is fitted to it.
      fitGlyphs();
    }
    function selectLetter(i, focus) {
      var before = cur.at;
      cur.at = i;
      drawLetter(before);
      drawLetter(i);
      drawMarks();
      if (focus) { var b = tileAt(i); if (b) b.focus({ preventScroll: true }); }
    }
    function setMark(mark, b) {
      var l = cur.letters[cur.at];
      if (cur.mode !== 'marks' || !l || !l.arabic) return;
      var kind = pronKind(mark);
      var had = l.marks.indexOf(mark) >= 0;
      var without = function (test) { l.marks = l.marks.filter(function (m) { return !test(m); }); };
      if (had) {
        // Tapped again, the mark comes off.
        without(function (m) { return m === mark; });
      } else if (kind === 'vowel') {
        without(function (m) { return pronKind(m) === 'vowel' || (mark === PRON_SUKUN && m === PRON_SHADDA); });
        l.marks.push(mark);
      } else if (kind === 'shadda') {
        without(function (m) { return m === PRON_SUKUN; });
        l.marks.push(mark);
      } else {
        // Madda, dagger alef, hamza above or below: the new one takes the other's place.
        without(function (m) { return pronKind(m) === 'other'; });
        l.marks.push(mark);
      }
      cur.spoken = pronJoin(cur.letters);
      // The mark keeps the focus (a phone's keyboard stays closed, so the letters stay in view).
      if (b) b.focus({ preventScroll: true });
      drawLetter(cur.at);
      drawMarks();
      drawSaid();
      clearFieldError('spoken');
      clearFieldError('word');
    }
    marks.forEach(function (b) {
      b.addEventListener('mousedown', function (e) { e.preventDefault(); });
      b.addEventListener('click', function () { setMark(b.dataset.mark, b); });
    });
    lettersBox.addEventListener('click', function (e) {
      var b = e.target.closest && e.target.closest('.vs-pron-letter');
      if (b && !b.disabled) selectLetter(+b.dataset.i, true);
    });
    // Arrow keys move along the letters, in reading order (right to left); Home and End to either end.
    lettersBox.addEventListener('keydown', function (e) {
      var usable = arabicIndexes(cur.letters);
      var at = usable.indexOf(cur.at);
      if (e.key === 'ArrowLeft' || e.key === 'ArrowDown') at++;
      else if (e.key === 'ArrowRight' || e.key === 'ArrowUp') at--;
      else if (e.key === 'Home') at = 0;
      else if (e.key === 'End') at = usable.length - 1;
      else return;
      e.preventDefault();
      if (at < 0 || at >= usable.length) return;
      selectLetter(usable[at], true);
    });
    // The letters with their marks, or one field to write the word as it sounds; a link swaps them.
    function drawMode() {
      var ear = cur.mode === 'ear';
      // Another word or another way to write it: the room given for the other marks (seeMore) goes.
      wordForm.style.paddingBottom = '';
      byMarks.hidden = ear;
      byEar.hidden = !ear;
      moreBtn.hidden = ear;
      moreBox.hidden = ear;
      modeBtn.textContent = tr(ear ? 'by_marks' : 'by_ear');
      // Latin letters take no vowel marks: the way back to the letters is there only for Arabic ones.
      modeBtn.hidden = ear && !pronHasArabic(cur.spoken) && !pronHasArabic(cur.base);
      spokenIn.placeholder = tr('spoken_placeholder_' + voiceLang());
      if (ear) {
        if (spokenIn.value !== cur.spoken) spokenIn.value = cur.spoken;
      } else {
        cur.letters = pronLetters(cur.spoken);
        buildLetters();
        drawMarks();
      }
      drawSaid();
    }
    function setMode(mode) {
      clearFieldError('spoken');
      if (mode === 'marks' && !pronHasArabic(cur.spoken)) cur.spoken = cur.base;
      cur.mode = mode;
      drawMode();
      if (mode === 'marks') fitLetters();
      drawAlso();
      if (mode === 'ear') spokenIn.focus({ preventScroll: true });
      else { var b = tileAt(cur.at); if (b) b.focus({ preventScroll: true }); }
    }
    modeBtn.addEventListener('click', function () { setMode(cur.mode === 'ear' ? 'marks' : 'ear'); });
    // Opened below the fold on a small screen: brought into view once it has its whole height,
    // which on a busy phone comes later than the transition's own time. The timer is for a
    // browser that opens it at once, with no transition to end.
    var moreTimer = null, moreOpening = false;
    function seeMore() {
      if (!moreOpening || moreBox.classList.contains('is-folded')) return;
      var how = calm() ? 'auto' : 'smooth';
      var frame = body.getBoundingClientRect();
      var placeOf = function (el, edge) { return el.getBoundingClientRect()[edge] - frame.top + body.scrollTop; };
      var end = placeOf(moreBox, 'bottom');
      if (end <= body.scrollTop + body.clientHeight - 8) return;
      // The letters become the first row in view when they and every mark then fit together: the
      // word over them is never left cut in half under the tabs. The step is given the room that
      // scroll needs, until the marks are folded again.
      var first = placeOf(toEl, 'bottom') + 3.5;
      if (end - first <= body.clientHeight - 2) {
        var short = first + body.clientHeight - body.scrollHeight;
        if (short > 0) wordForm.style.paddingBottom = Math.ceil(short) + 'px';
        body.scrollTo({ top: first, behavior: how });
      } else {
        moreBox.scrollIntoView({ block: 'nearest', behavior: how });
      }
    }
    moreBox.addEventListener('transitionend', function (e) {
      if (e.target !== moreBox || e.propertyName !== 'grid-template-rows') return;
      clearTimeout(moreTimer);
      seeMore();
      moreOpening = false;
    });
    moreBtn.addEventListener('click', function () {
      var folded = !moreBox.classList.contains('is-folded');
      setFold(moreBox, folded);
      moreBtn.setAttribute('aria-expanded', folded ? 'false' : 'true');
      clearTimeout(moreTimer);
      moreOpening = !folded;
      if (!folded) moreTimer = setTimeout(seeMore, calm() ? 0 : 400);
    });
    var alsoTimer = null;
    spokenIn.addEventListener('input', function () {
      cur.spoken = spokenIn.value;
      clearFieldError('spoken');
      clearFieldError('word');
      modeBtn.hidden = !pronHasArabic(cur.spoken) && !pronHasArabic(cur.base);
      drawSaid();
      clearTimeout(alsoTimer);
      alsoTimer = setTimeout(function () { if (cur && cur.mode === 'ear') drawAlso(); }, 200);
    });
    alsoIn.addEventListener('change', function () { cur.joined = alsoIn.checked; });
    // «كلمة أخرى»: this word is let go, and step 1 is back.
    modal.querySelector('.vs-pron-back').addEventListener('click', function () { toPick(); focusStep(); });
    // The word of step 2. A saved word opens as it was saved; a new one as written, its own vowel
    // marks already on its letters (the word itself is kept without them, as the list keys it).
    function toWord(written, entry, quiet) {
      var word = entry ? entry.word : written.replace(PRON_HARAKAT, '');
      var base = entry ? entry.word : written;
      var spoken = entry ? entry.spoken : (pronHasArabic(written) ? written : '');
      cur = {
        word: word, base: base, spoken: spoken, editing: entry || null, joined: entry ? !!entry.with_prefixes : false, at: -1, letters: [],
        // The letters where only marks were added; the field where the word is spelled another way.
        mode: pronHasArabic(spoken) && P.key(spoken) === P.key(word) ? 'marks' : 'ear'
      };
      cur.start = { spoken: cur.spoken, joined: cur.joined };
      drawWord(quiet);
    }
    function drawWord(quiet) {
      clearErrors();
      justSaved = null;
      fromEl.textContent = cur.word;
      setFold(moreBox, true);
      moreBtn.setAttribute('aria-expanded', 'false');
      drawMode();
      // A word that already has a mark from behind "more" opens with those marks in view.
      if (cur.mode === 'marks' && cur.letters.some(function (l) { return l.marks.some(function (m) { return m !== PRON_SHADDA && (pronKind(m) === 'other' || '\u064B\u064C\u064D'.indexOf(m) >= 0); }); })) {
        setFold(moreBox, false);
        moreBtn.setAttribute('aria-expanded', 'true');
      }
      drawAlso();
      show('word', quiet);
      // Now that the step is on the screen its width is known.
      if (cur.mode === 'marks') fitLetters();
    }
    // Where the focus goes when a step opens. A phone's keyboard stays down on step 1, so the
    // member's words are in view; the one field of a word with no Arabic letters takes it.
    function focusStep() {
      var target = null;
      if (view === 'pick') target = pickBox.querySelector('.vs-pron-w[tabindex="0"]') || (coarse() ? tabNew : otherIn);
      else if (view === 'word') target = cur.mode === 'ear' ? spokenIn : (tileAt(cur.at) || modeBtn);
      else target = tabList;
      if (target) target.focus({ preventScroll: true });
    }

    function send(method, url, payload) {
      return panelFetch(meta, url, { method: method, body: payload ? JSON.stringify(payload) : undefined }).then(function (res) {
        return res.json().catch(function () { return {}; }).then(function (data) {
          if (!res.ok) { var err = new Error('save'); err.status = res.status; err.data = data; throw err; }
          return data;
        });
      });
    }
    // The server's own words only for a refused save (422, in the member's language); a signed-out
    // member is told so; anything else is a save that failed. Each under its field: the word's
    // under the word, the rest where the save was asked for.
    function failed(err) {
      var status = err && err.status;
      var data = (err && err.data) || {};
      var here = view === 'list' ? 'list' : 'spoken';
      if (status === 422) {
        var errors = data.errors || {};
        var field = errors.word ? 'word' : errors.spoken ? 'spoken' : null;
        if (field) { fieldError(view === 'list' ? 'list' : field, String([].concat(errors[field])[0] || ''), true); return; }
        if (data.message) { fieldError(here, String(data.message), true); return; }
      }
      fieldError(here, tr(status === 401 || status === 419 ? 'error_signed_out' : 'error_save'), true);
    }
    function applyItems(data) {
      if (data && Array.isArray(data.items)) setItems(data.items);
      drawButton();
      drawTotal();
      repaint();
    }

    // The same checks as the server, so most mistakes are shown at once, under their field.
    function checkWord(word) {
      if (!word) return 'error_empty';
      if (/[<>\[\]]/.test(word)) return 'error_tags';
      if (!/\p{L}/u.test(word)) return 'error_word';
      if (P.tokenCount(word) > 3) return 'error_words';
      if (!P.isWord(word)) return 'error_word';
      if (chars(word) > 60) return 'error_long_word';
      return null;
    }
    function check(word, spoken) {
      var problem = checkWord(word);
      if (problem) return ['word', problem];
      if (!spoken) return ['spoken', 'error_empty'];
      if (/[<>\[\]]/.test(spoken)) return ['spoken', 'error_tags'];
      if (!/\p{L}/u.test(spoken)) return ['spoken', 'error_spoken'];
      if (P.tokenCount(spoken) > 5) return ['spoken', 'error_spoken_words'];
      if (word === spoken) return ['spoken', cur && cur.mode === 'marks' ? 'error_same_marks' : 'error_same'];
      if (chars(spoken) > 80) return ['spoken', 'error_long_spoken'];
      return null;
    }
    var saving = false;
    wordForm.addEventListener('submit', function (e) {
      e.preventDefault();
      if (saving || !cur) return;
      var word = P.clean(cur.word);
      var spoken = P.clean(cur.spoken);
      clearErrors();
      var problem = check(word, spoken);
      if (problem) { fieldError(problem[0], tr(problem[1]), true); return; }
      // Busy, not disabled: a disabled button would drop the focus out of the panel.
      saving = true;
      saveBtn.setAttribute('aria-disabled', 'true');
      saveBtn.classList.add('is-busy');
      send('POST', cfg.url, { id: cur.editing ? cur.editing.id : null, word: word, spoken: spoken, with_prefixes: !!cur.joined && P.prefixesAllowed(word, spoken) })
        .then(function (data) {
          draft = null;
          var saved = findSaved(data && data.items, word);
          applyItems(data);
          // On to «كلماتي», the new word marked there: the row is the confirmation.
          toList(saved ? saved.id : null);
          if (saved) say(wordsHtmlText('saved', { word: saved.word, spoken: saved.spoken }));
          focusStep();
        })
        .catch(failed)
        .then(function () { saving = false; saveBtn.removeAttribute('aria-disabled'); saveBtn.classList.remove('is-busy'); });
    });
    function wordsHtmlText(key, vars) {
      var box = document.createElement('span');
      box.innerHTML = wordsHtml(key, vars);
      return box.textContent;
    }

    // ---------- «كلماتي»: which words the text has, and joined forms the member could add ----------
    // The same matcher as the underline (and the server), in one pass: «في نصّك» only where the voice
    // will say it, and «في نصّك أيضاً» only for forms the word would take once its joined letters are on.
    // Worked out when the list is drawn, and again only when the text or the words change.
    var stateCache = { key: null, ready: null, value: null };
    function textState() {
      var text = textarea.value;
      var lab = labels();
      if (!items.length || !text.trim()) return { here: {}, also: {} };
      var key = text + '\u0000' + lab.join('\u0001');
      if (stateCache.ready === ready && stateCache.key === key) return stateCache.value;
      scanReady = scanReady || P.prepare(items, true);
      var result = P.scan(text, scanReady, lab);
      var here = {};
      result.matches.forEach(function (m) { here[m.word] = true; });
      stateCache = { key: key, ready: ready, value: { here: here, also: result.also } };
      return stateCache.value;
    }
    // A word just deleted leaves one row in its place, with Undo, for a few seconds. It waits
    // while the pointer or the focus is on it, so a member reaching for it (with a mouse, a
    // finger or the keyboard) always finds it there.
    var UNDO_MS = 9000;
    var undo = null;
    var undoTimer = null;
    var undoLeft = 0;
    var undoFrom = 0;
    var undoHeld = { hover: false, focus: false };
    var undoRow = document.createElement('li');
    undoRow.className = 'vs-pron-row is-undo';
    undoRow.innerHTML = '<span class="vs-pron-undo-text"></span><button type="button" class="vs-pron-undo-btn">' + escAttr(tr('undo')) + '</button>';
    var undoBtn = undoRow.querySelector('button');
    function clearUndo() {
      clearTimeout(undoTimer);
      undoTimer = null;
      undo = null;
      if (undoRow.parentNode) undoRow.parentNode.removeChild(undoRow);
    }
    function undoGone() {
      undoTimer = null;
      if (!undo) return;
      if (document.activeElement === undoBtn) tabList.focus({ preventScroll: true });
      undo = null;
      if (calm() || !undoRow.parentNode) { clearUndo(); drawEmpty(); return; }
      // The row folds away; the others close up.
      undoRow.style.height = undoRow.offsetHeight + 'px';
      undoRow.offsetHeight; // eslint-disable-line no-unused-expressions
      undoRow.classList.add('is-leaving');
      setTimeout(function () {
        undoRow.classList.remove('is-leaving');
        undoRow.style.height = '';
        if (!undo) { clearUndo(); drawEmpty(); }
      }, 200);
    }
    function holdUndo(why, on) {
      undoHeld[why] = on;
      if (!undo) return;
      var held = undoHeld.hover || undoHeld.focus;
      if (held && undoTimer) {
        clearTimeout(undoTimer);
        undoTimer = null;
        undoLeft = Math.max(2000, undoLeft - (Date.now() - undoFrom));
      } else if (!held && !undoTimer) {
        undoFrom = Date.now();
        undoTimer = setTimeout(undoGone, undoLeft);
      }
    }
    function startUndo(entry, at) {
      clearUndo();
      undo = { entry: entry, at: at };
      // A row taken away under the pointer or the focus says nothing as it goes: each Undo starts unheld.
      undoHeld = { hover: false, focus: false };
      undoRow.classList.remove('is-leaving');
      undoRow.style.height = '';
      undoRow.dataset.id = entry.id;
      undoRow.querySelector('.vs-pron-undo-text').innerHTML = wordsHtml('deleted', { word: entry.word });
      undoBtn.setAttribute('aria-label', tr('undo_word', { word: entry.word }));
      undoLeft = UNDO_MS;
      undoFrom = Date.now();
      undoTimer = undoHeld.hover || undoHeld.focus ? null : setTimeout(undoGone, UNDO_MS);
    }
    undoRow.addEventListener('pointerenter', function (e) { if (e.pointerType === 'mouse') holdUndo('hover', true); });
    undoRow.addEventListener('pointerleave', function (e) { if (e.pointerType === 'mouse') holdUndo('hover', false); });
    undoRow.addEventListener('focusin', function () { holdUndo('focus', true); });
    undoRow.addEventListener('focusout', function (e) { if (!undoRow.contains(e.relatedTarget)) holdUndo('focus', false); });

    function drawEmpty() { empty.hidden = items.length > 0 || !!undo; }
    function drawList(focusId, focusWhat) {
      var state = textState();
      // Where each row stood, so the rows glide to their new places instead of jumping (FLIP).
      var moving = !calm() && !modal.hidden && view === 'list';
      var stood = {};
      if (moving) Array.prototype.forEach.call(list.children, function (row) { stood[row.dataset.id] = row.getBoundingClientRect().top; });
      list.innerHTML = '';
      // Words in the text box now come first.
      var rank = function (e) { return state.here[P.clean(e.word)] ? 2 : state.also[e.id] ? 1 : 0; };
      var sorted = items.map(function (e, i) { return [e, i]; }).sort(function (a, b) { return (rank(b[0]) - rank(a[0])) || (a[1] - b[1]); }).map(function (p) { return p[0]; });
      sorted.forEach(function (entry) {
        var li = document.createElement('li');
        li.className = 'vs-pron-row' + (justSaved === entry.id ? ' is-new' : '');
        li.dataset.id = entry.id;
        var forms = state.also[entry.id];
        // The two side by side say "said as" to the eye; a screen reader hears it.
        li.innerHTML = '<span class="vs-pron-pair"><bdi class="vs-pron-word" dir="auto">' + escAttr(entry.word) + '</bdi>'
          + '<span class="vs-pron-sr"> ' + escAttr(tr('said_as')) + ' </span>'
          + '<bdi class="vs-pron-spoken" dir="auto">' + escAttr(entry.spoken) + '</bdi>'
          + (state.here[P.clean(entry.word)] ? '<span class="vs-pron-tag is-here">' + escAttr(tr('in_text')) + '</span>' : '')
          + (entry.with_prefixes ? '<span class="vs-pron-tag">' + escAttr(tr('joined_tag')) + '</span>' : '')
          + '</span>'
          + '<span class="vs-pron-row-actions"><button type="button" data-edit aria-label="' + escAttr(tr('edit_word', { word: entry.word })) + '">' + svgEdit + '</button>'
          + '<button type="button" data-delete aria-label="' + escAttr(tr('delete_word', { word: entry.word })) + '">' + svgDelete + '</button></span>'
          + (forms ? '<span class="vs-pron-also-line"><span>' + formsHtml('in_text_also', forms) + '</span>'
            + '<button type="button" data-apply aria-label="' + escAttr(tr('apply_here_label', { forms: forms.slice(0, 3).map(function (f) { return '«' + f + '»'; }).join(tr('list_sep')) })) + '">' + escAttr(tr('apply_here')) + '</button></span>' : '');
        li.querySelector('[data-edit]').addEventListener('click', function () { toWord(entry.word, entry); focusStep(); });
        li.querySelector('[data-delete]').addEventListener('click', function () { remove(entry, li); });
        var apply = li.querySelector('[data-apply]');
        if (apply) apply.addEventListener('click', function () { applyJoined(entry, apply); });
        list.appendChild(li);
      });
      if (undo) list.insertBefore(undoRow, list.children[Math.min(undo.at, list.children.length)] || null);
      if (moving) glide(stood);
      drawEmpty();
      drawTotal();
      if (focusId != null) {
        var row = list.querySelector('.vs-pron-row[data-id="' + focusId + '"]');
        var target = row && row.querySelector(focusWhat || '[data-delete]');
        if (target) target.focus({ preventScroll: true });
        if (row) row.scrollIntoView({ block: 'nearest' });
      }
    }
    // A new (or restored) row opens from no height and the others glide from where they stood.
    function glide(stood) {
      var rows = Array.prototype.slice.call(list.children);
      var grow = rows.filter(function (row) { return !(row.dataset.id in stood) && row.classList.contains('is-new'); });
      grow.forEach(function (row) {
        row.dataset.height = row.offsetHeight;
        row.classList.add('is-growing', 'is-shut');
        row.style.height = '0px';
      });
      rows.forEach(function (row) {
        if (!(row.dataset.id in stood)) return;
        var dy = stood[row.dataset.id] - row.getBoundingClientRect().top;
        if (Math.abs(dy) < 1) return;
        row.style.transition = 'none';
        row.style.transform = 'translateY(' + dy + 'px)';
      });
      list.offsetHeight; // eslint-disable-line no-unused-expressions
      rows.forEach(function (row) {
        if (row.style.transform) { row.style.transition = 'transform .26s cubic-bezier(.2, .7, .2, 1)'; row.style.transform = ''; }
      });
      grow.forEach(function (row) { row.classList.remove('is-shut'); row.style.height = row.dataset.height + 'px'; });
      setTimeout(function () {
        rows.forEach(function (row) {
          row.style.transition = '';
          if (row.classList.contains('is-growing')) { row.classList.remove('is-growing'); row.style.height = ''; }
        });
      }, 300);
    }
    function toList(newId, quiet) {
      cur = null;
      clearErrors();
      justSaved = newId == null ? null : newId;
      show('list', quiet);
      drawList();
      var row = justSaved != null ? list.querySelector('.vs-pron-row.is-new') : null;
      if (row) row.scrollIntoView({ block: 'nearest' });
    }

    // Delete at once, with Undo in the word's place for a few seconds; focus moves to the next word.
    function remove(entry, li) {
      var rows = Array.prototype.slice.call(list.querySelectorAll('.vs-pron-row:not(.is-undo)'));
      var at = Array.prototype.indexOf.call(list.children, li);
      var next = rows[rows.indexOf(li) + 1] || rows[rows.indexOf(li) - 1];
      var nextId = next ? next.dataset.id : null;
      clearFieldError('list');
      send('DELETE', cfg.url + '/' + encodeURIComponent(entry.id))
        .then(function (data) {
          if (parked && parked.editingId === entry.id) parked = null;
          justSaved = null;
          // Its place among the words, not counting an earlier Undo row above it.
          startUndo(entry, undo && undo.at < at ? at - 1 : at);
          applyItems(data);
          drawList(nextId);
          if (nextId == null) tabList.focus({ preventScroll: true });
          say(wordsHtmlText('deleted', { word: entry.word }));
        })
        .catch(failed);
    }
    undoBtn.addEventListener('click', function () {
      var entry = undo && undo.entry;
      if (!entry) return;
      // The focus waits on the tab until the word is back.
      tabList.focus({ preventScroll: true });
      clearTimeout(undoTimer);
      undoTimer = null;
      // The same row comes back (its place in the list kept) while the server still knows it was just deleted.
      send('POST', cfg.url, { id: null, restore: entry.id, word: entry.word, spoken: entry.spoken, with_prefixes: !!entry.with_prefixes })
        .then(function (data) {
          var saved = findSaved(data && data.items, entry.word);
          // The Undo row stands where the word stood (it carries the word's id), so the word comes back in place.
          undo = null;
          justSaved = saved ? saved.id : null;
          applyItems(data);
          drawList(saved ? saved.id : null, '[data-edit]');
          if (saved) say(wordsHtmlText('restored', { word: saved.word }));
        })
        .catch(function (err) { undoLeft = 4000; holdUndo('focus', false); failed(err); });
    });
    // «في نصّك أيضاً: «ومحمد»» → the word's joined letters switched on, in one tap.
    function applyJoined(entry, btn) {
      if (btn.getAttribute('aria-disabled') === 'true') return;
      btn.setAttribute('aria-disabled', 'true');
      clearFieldError('list');
      send('POST', cfg.url, { id: entry.id, word: entry.word, spoken: entry.spoken, with_prefixes: true })
        .then(function (data) {
          var saved = findSaved(data && data.items, entry.word);
          justSaved = saved ? saved.id : null;
          applyItems(data);
          drawList(saved ? saved.id : null, '[data-edit]');
          if (saved) say(wordsHtmlText('applied', { word: saved.word }));
        })
        .catch(function (err) { btn.removeAttribute('aria-disabled'); failed(err); });
    }

    // ---------- The two tabs ----------
    // A half-made word waits while the member looks at their words, and is there when they come back.
    var parked = null;
    function onTab(which) {
      if (which === 'list') {
        if (view === 'list') return;
        parked = view === 'word' ? snapshot() : null;
        toList(null);
      } else if (view === 'list') {
        var back = parked;
        parked = null;
        if (back) restore(back, false); else toPick();
      }
    }
    [tabNew, tabList].forEach(function (tab) {
      tab.addEventListener('click', function () { onTab(tab.dataset.tab); });
      tab.addEventListener('keydown', function (e) {
        if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight' && e.key !== 'Home' && e.key !== 'End') return;
        e.preventDefault();
        var other = tab === tabNew ? tabList : tabNew;
        onTab(other.dataset.tab);
        other.focus({ preventScroll: true });
      });
    });

    // ---------- Open and close ----------
    // Focus stays inside while it is open: Tab and Shift+Tab go round its visible controls.
    function focusables() {
      return Array.prototype.filter.call(dialog.querySelectorAll('button, input, a[href], [tabindex]'), function (el) {
        if (el.disabled || el.tabIndex < 0) return false;
        if (el.closest('[hidden], [inert]')) return false;
        return el.getClientRects().length > 0;
      });
    }
    function onKey(e) {
      if (modal.hidden) return;
      if (e.key === 'Escape') { e.preventDefault(); close(); return; }
      // Ctrl+Z (⌘Z) brings back the word just deleted, unless the focus is in a field, whose own undo it stays.
      var here = document.activeElement;
      if ((e.key === 'z' || e.key === 'Z') && (e.ctrlKey || e.metaKey) && !e.shiftKey && !e.altKey && undo && view === 'list'
        && !(here && (here.tagName === 'INPUT' || here.tagName === 'TEXTAREA' || here.isContentEditable))) {
        e.preventDefault();
        undoBtn.click();
        return;
      }
      if (e.key !== 'Tab') return;
      var stops = focusables();
      if (!stops.length) return;
      e.preventDefault();
      var i = stops.indexOf(here);
      var next;
      if (i >= 0) next = stops[(i + (e.shiftKey ? -1 : 1) + stops.length) % stops.length];
      else if (dialog.contains(here)) {
        // From a word of the text or a letter that is not the group's stop: the nearest control after it (or before it).
        var after = stops.filter(function (el) { return here.compareDocumentPosition(el) & 4; });
        var before = stops.filter(function (el) { return here.compareDocumentPosition(el) & 2; });
        next = e.shiftKey ? (before[before.length - 1] || stops[stops.length - 1]) : (after[0] || stops[0]);
      } else next = e.shiftKey ? stops[stops.length - 1] : stops[0];
      next.focus();
    }
    // A phone's keyboard: the panel keeps to the part of the screen still in view, so the field
    // being typed in and the save button are never under the keyboard.
    var vv = window.visualViewport || null;
    function fitScreen() {
      if (!vv || modal.hidden) return;
      var covered = window.innerHeight - vv.height;
      var on = covered > 80 && Math.abs((vv.scale || 1) - 1) < 0.01;
      modal.classList.toggle('has-keyboard', on);
      modal.style.top = on ? vv.offsetTop + 'px' : '';
      modal.style.height = on ? vv.height + 'px' : '';
      modal.style.bottom = on ? 'auto' : '';
      var here = document.activeElement;
      if (on && here && body.contains(here) && here.tagName === 'INPUT') here.scrollIntoView({ block: 'nearest' });
    }
    if (vv) { vv.addEventListener('resize', fitScreen); vv.addEventListener('scroll', fitScreen); }
    window.addEventListener('resize', function () { wordForm.style.paddingBottom = ''; if (!modal.hidden && cur && cur.mode === 'marks') fitLetters(); });

    // The word of step 2 as it stands, to bring back later; null when nothing was changed in it.
    function snapshot() {
      if (!cur || (cur.spoken === cur.start.spoken && !!cur.joined === !!cur.start.joined)) return null;
      return { word: cur.word, base: cur.base, spoken: cur.spoken, mode: cur.mode, joined: cur.joined, at: cur.at, editingId: cur.editing ? cur.editing.id : null, start: cur.start };
    }
    function restore(back, quiet) {
      var entry = back.editingId != null ? items.filter(function (it) { return it.id === back.editingId; })[0] || null : null;
      cur = { word: back.word, base: back.base, spoken: back.spoken, mode: back.mode, joined: back.joined, at: back.at, editing: entry, letters: [], start: back.start };
      drawWord(quiet);
    }
    var closing = null;
    var closeEnded = null;
    // Opens on the word given (selected in the text box), on a half-made word, or on step 1.
    function open(sel, from) {
      if (closing) { clearTimeout(closing); closing = null; modal.classList.remove('is-closing'); }
      if (closeEnded) { dialog.removeEventListener('animationend', closeEnded); closeEnded = null; }
      hideChip(true);
      opener = from || document.activeElement;
      justSaved = null;
      clearErrors();
      otherIn.value = '';
      drawTotal();
      var known = sel ? findSaved(items, sel.word) || (sel.dot ? findSaved(items, sel.word + '.') : null) : null;
      // A half-made word comes back, unless another word is selected in the text.
      var back = draft;
      draft = null;
      parked = null;
      if (back && back.word != null && (!sel || P.key(back.word) === P.key(sel.word) || (known && back.editingId === known.id))) {
        restore(back, true);
      } else if (sel) {
        toWord(known ? known.word : sel.word, known, true);
      } else {
        toPick(true);
        if (back && back.other) otherIn.value = back.other;
      }
      drawExample();
      modal.hidden = false;
      body.scrollTop = 0;
      document.documentElement.classList.add('vs-modal-open');
      document.addEventListener('keydown', onKey, true);
      fitScreen();
      if (view === 'word' && cur.mode === 'marks') fitLetters();
      // Measured again once the site's font has come: the first measure may have used another face.
      if (document.fonts && document.fonts.ready) document.fonts.ready.then(function () { if (!modal.hidden && cur && cur.mode === 'marks') fitGlyphs(); });
      setTimeout(focusStep, 30);
    }
    function close() {
      if (modal.hidden || closing) return;
      stopExample();
      // A half-made word is kept for next time (a word only opened for a look is not).
      draft = view === 'word' ? snapshot() : view === 'list' ? parked : null;
      if (!draft && view === 'pick' && otherIn.value.trim()) draft = { other: otherIn.value };
      parked = null;
      document.removeEventListener('keydown', onKey, true);
      var done = function () {
        closing = null;
        modal.classList.remove('is-closing', 'has-keyboard');
        modal.style.top = modal.style.height = modal.style.bottom = '';
        views.forEach(function (v) { v.classList.remove('is-swap'); });
        modal.hidden = true;
        document.documentElement.classList.remove('vs-modal-open');
      };
      if (calm()) done();
      else {
        // Hidden when the dialog's own closing animation ends (not a row's or a line's inside it), or soon after at most.
        modal.classList.add('is-closing');
        closeEnded = function (e) {
          if (e.target !== dialog || !/^vs-pron-(out|sheet-out)$/.test(e.animationName)) return;
          dialog.removeEventListener('animationend', closeEnded);
          closeEnded = null;
          clearTimeout(closing);
          done();
        };
        dialog.addEventListener('animationend', closeEnded);
        closing = setTimeout(function () { if (closeEnded) dialog.removeEventListener('animationend', closeEnded); closeEnded = null; done(); }, 300);
      }
      // Back to writing: the word stays where it was, no longer selected.
      if (textarea.selectionEnd > textarea.selectionStart) textarea.setSelectionRange(textarea.selectionEnd, textarea.selectionEnd);
      if (opener && opener.focus) opener.focus({ preventScroll: true });
    }
    modal.addEventListener('click', function (e) { if (e.target.closest && e.target.closest('[data-vs-close]')) close(); });
    // The toolbar's button: on a word selected in the text box, else on step 1.
    // A selection counts only while the text box has the focus (one left there earlier does not).
    var pressedOn = null;
    function press() { pressedOn = document.activeElement === textarea ? selectedWord() : null; }
    button.addEventListener('pointerdown', press);
    button.addEventListener('mousedown', function (e) { press(); e.preventDefault(); });
    button.addEventListener('keydown', function () { pressedOn = null; });
    button.addEventListener('click', function () { var sel = pressedOn; pressedOn = null; open(sel, button); });
    // «كلمة لم تُنطق صح؟» under a finished voice: the page draws it hidden, and only here is it shown.
    Array.prototype.forEach.call(document.querySelectorAll('[data-vs-pron-fix]'), function (line) {
      line.hidden = false;
      line.addEventListener('click', function () { open(null, line); });
    });

    // ---------- On the word: a small button over a selected word, or a saved word the cursor rests in ----------
    var chip = document.createElement('button');
    chip.type = 'button';
    chip.className = 'vs-pron-chip';
    chip.hidden = true;
    document.body.appendChild(chip);
    var chipFor = null;
    var typedAt = 0;
    var chipPressed = 0;
    // A phone may drop the selection as the finger comes down on the button: while it is pressed
    // it stays, so the tap still lands on it.
    function hideChip(now) {
      if (chip.hidden) return;
      if (!now && Date.now() - chipPressed < 700) return;
      chip.hidden = true;
      chipFor = null;
    }
    // Where the text's characters from..to are drawn: the text box's coloured copy holds the same text.
    function wordRects(from, to) {
      var copy = editor.querySelector('[data-vs-backdrop]');
      if (!copy || !document.createRange) return [];
      var walker = document.createTreeWalker(copy, NodeFilter.SHOW_TEXT, null);
      var range = document.createRange();
      var at = 0;
      var started = false;
      var node;
      while ((node = walker.nextNode())) {
        var len = node.nodeValue.length;
        if (!started && from < at + len) { range.setStart(node, from - at); started = true; }
        if (started && to <= at + len) { range.setEnd(node, to - at); return Array.prototype.slice.call(range.getClientRects()); }
        at += len;
      }
      return [];
    }
    function showChip(what) {
      var rects = wordRects(what.start, what.end).filter(function (r) { return r.width > 0; });
      var box = textarea.getBoundingClientRect();
      // A phone's own Copy and Paste bar sits above the word, so there the button goes below it.
      var below = coarse();
      var r = rects.length ? rects[below ? rects.length - 1 : 0] : null;
      if (!r || r.bottom < box.top + 2 || r.top > box.bottom - 2) { hideChip(true); return; }
      var same = chipFor && chipFor.start === what.start && chipFor.end === what.end && chipFor.label === what.label && !chip.hidden;
      chipFor = what;
      chip.textContent = tr(what.label);
      chip.hidden = false;
      // Above the word it must stay inside the text box: never over the toolbar's buttons.
      if (!below && r.top - chip.offsetHeight - 10 < Math.max(4, box.top + 2)) below = true;
      chip.classList.toggle('is-below', below);
      var w = chip.offsetWidth;
      var page = document.documentElement.clientWidth;
      var mid = r.left + r.width / 2;
      var left = Math.min(page - w - 8, Math.max(8, mid - w / 2));
      chip.style.left = (left + window.pageXOffset) + 'px';
      chip.style.top = ((below ? r.bottom + 10 : r.top - chip.offsetHeight - 10) + window.pageYOffset) + 'px';
      chip.style.setProperty('--arrow', Math.min(w - 18, Math.max(18, mid - left)) + 'px');
      if (!same && !calm()) {
        chip.classList.remove('is-in');
        chip.offsetWidth; // eslint-disable-line no-unused-expressions
        chip.classList.add('is-in');
      }
    }
    // caret: true when the member has just put the cursor somewhere (a click, a tap, an arrow key);
    // typing never brings the button up.
    function onSelection(caret) {
      if (Date.now() - chipPressed < 700) return;
      if (!modal.hidden || document.activeElement !== textarea) { hideChip(); return; }
      if (Date.now() - typedAt < 400) return;
      var s = textarea.selectionStart, e = textarea.selectionEnd;
      if (e > s) {
        var sel = selectedWord();
        if (!sel) { hideChip(); return; }
        var known = findSaved(items, sel.word) || (sel.dot ? findSaved(items, sel.word + '.') : null);
        showChip({ start: sel.start, end: sel.end, word: sel.word, dot: sel.dot, known: known, label: known ? 'chip_edit' : 'chip_set' });
        return;
      }
      // The cursor resting inside a saved word (not at its edge, where the next word is typed).
      var m = items.length ? underlined(textarea.value).filter(function (x) { return s > x.start && s < x.end; })[0] : null;
      var entry = m ? findSaved(items, m.word) : null;
      if (!entry) { hideChip(); return; }
      if (!caret && !(chipFor && chipFor.known === entry && chipFor.start === m.start)) { hideChip(); return; }
      showChip({ start: m.start, end: m.end, word: entry.word, dot: false, known: entry, label: 'chip_edit' });
    }
    function typed() { typedAt = Date.now(); hideChip(true); }
    textarea.addEventListener('input', typed);
    textarea.addEventListener('beforeinput', typed);
    textarea.addEventListener('select', function () { onSelection(false); });
    ['mouseup', 'touchend'].forEach(function (ev) {
      // After the browser has moved the cursor to where the finger or the pointer was.
      textarea.addEventListener(ev, function () { setTimeout(function () { onSelection(true); }, 0); });
    });
    textarea.addEventListener('keyup', function (e) {
      if (/^(Arrow|Home|End|Page)/.test(e.key) || e.key === 'Shift') onSelection(true);
    });
    document.addEventListener('selectionchange', function () {
      if (document.activeElement === textarea) onSelection(false);
    });
    textarea.addEventListener('scroll', function () { hideChip(true); });
    // The window changes size (a phone turned, its keyboard coming up): the button follows its word.
    window.addEventListener('resize', function () { if (!chip.hidden && chipFor) showChip(chipFor); });
    textarea.addEventListener('blur', function () {
      // Kept while the button itself is pressed.
      setTimeout(function () { if (document.activeElement !== chip && document.activeElement !== textarea) hideChip(); }, 200);
    });
    // The text keeps its selection and its focus while the button is pressed.
    chip.addEventListener('mousedown', function (e) { e.preventDefault(); });
    ['pointerdown', 'touchstart'].forEach(function (ev) {
      chip.addEventListener(ev, function () { chipPressed = Date.now(); }, { passive: true });
    });
    chip.addEventListener('click', function () {
      var what = chipFor;
      chipPressed = 0;
      if (!what) return;
      open(what.known ? { word: what.known.word, dot: false } : { word: what.word, dot: what.dot }, textarea);
    });

    // ---------- Underline the words in the text box ----------
    var repaint = function () {};
    // A long text is not matched again on every key: while the member types, the lines already
    // found move with the text (a line the edit touches goes), and the matcher runs once typing
    // pauses. The letters themselves are the text box's own, so nothing lags.
    var LONG = 4000;
    var under = { text: null, ready: null, labels: null, found: [], stale: false };
    var underTimer = null;
    function shiftSpans(before, after, found) {
      var max = Math.min(before.length, after.length);
      var head = 0;
      while (head < max && before.charCodeAt(head) === after.charCodeAt(head)) head++;
      var tail = 0;
      while (tail < max - head && before.charCodeAt(before.length - 1 - tail) === after.charCodeAt(after.length - 1 - tail)) tail++;
      var edited = before.length - tail;
      var delta = after.length - before.length;
      return found.filter(function (m) { return m.end < head || m.start > edited; }).map(function (m) {
        return m.start > edited ? { start: m.start + delta, end: m.end + delta, joined: m.joined, word: m.word, replace: m.replace } : m;
      });
    }
    function underlined(text) {
      if (!items.length) return [];
      var lab = labels();
      var labKey = lab.join('\u0001');
      var known = under.ready === ready && under.labels === labKey && under.text !== null;
      if (known && under.text === text && !under.stale) return under.found;
      if (known && text.length > LONG) {
        if (under.text !== text) { under.found = shiftSpans(under.text, text, under.found); under.text = text; }
        under.stale = true;
        clearTimeout(underTimer);
        underTimer = setTimeout(function () { underTimer = null; under.text = null; repaint(); }, 220);
        return under.found;
      }
      under = { text: text, ready: ready, labels: labKey, found: P.matches(text, ready, lab), stale: false };
      return under.found;
    }
    drawButton();
    drawTotal();
    return {
      item: item,
      onPaint: function (fn) { repaint = fn; },
      // The text box's coloured copy, from the text as written: one pass of the matcher, the
      // member's words underlined (joined forms in their own lighter style), the rest by paintRest.
      paint: function (text, paintRest) {
        var found = underlined(text);
        if (!found.length) return paintRest(text);
        var html = '';
        var at = 0;
        found.forEach(function (m) {
          html += paintRest(text.slice(at, m.start)) + '<mark class="t-pron' + (m.joined ? ' is-joined' : '') + '">' + esc(text.slice(m.start, m.end)) + '</mark>';
          at = m.end;
        });
        return html + paintRest(text.slice(at));
      }
    };
  }

  // The tags need the premium voices: the menus show, dimmed, beside an upgrade button.
  function lockToolbar(bar, lock, meta) {
    bar.classList.add('is-locked');
    bar.querySelectorAll('.vs-tb-item').forEach(function (item) {
      item.setAttribute('inert', '');
      item.setAttribute('aria-hidden', 'true');
    });
    if (lock.quiet) return; // the line above the toolbar says it for all of them
    var link = document.createElement('a');
    link.className = 'vs-upgrade vs-upgrade-inline vs-tb-upgrade';
    link.href = lock.url;
    link.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="5" y="10.5" width="14" height="10" rx="2.2"/><path d="M8.5 10.5V7.8a3.5 3.5 0 0 1 7 0v2.7"/></svg><span>'
      + escAttr(lock.plan ? t(meta, 'upgrade_to_plan').replace(':plan', lock.plan) : t(meta, 'upgrade_to_unlock')) + '</span>';
    bar.appendChild(link);
  }

  // The way the text box runs: with the words written in it, whatever the page's language and the
  // language of the tags. Lines of both kinds each run their own way ('auto', as the browser reads
  // them) unless that would misread one, such as an Arabic line that opens with an English name.
  var RTL_LETTER = /[\u0590-\u08FF\uFB1D-\uFDFF\uFE70-\uFEFC]/;
  function wayOf(text) {
    var letters = text.match(/\p{L}/gu) || [];
    if (!letters.length) return '';
    var rtl = 0;
    for (var i = 0; i < letters.length; i++) if (RTL_LETTER.test(letters[i])) rtl++;
    return rtl * 2 >= letters.length ? 'rtl' : 'ltr';
  }
  function textDir(text, pageDir) {
    var said = function (part) { return part.replace(/<[^<>\n]{1,40}>|\[[^\[\]\n]{1,40}\]/g, ' '); };
    var whole = wayOf(said(text)) || wayOf(text);
    if (!whole) return pageDir;
    var ways = {};
    var plain = String(text).split('\n').every(function (line) {
      var way = wayOf(said(line));
      if (!way) return true;
      ways[way] = true;
      return wayOf((line.match(/\p{L}/u) || [''])[0]) === way;
    });
    return ways.rtl && ways.ltr && plain ? 'auto' : whole;
  }

  // ---------- Voice library: every speaker as a card ----------
  // The voice select stays the form field; the page fills it per language
  // and tier, and the library draws one card per option.
  function initLibrary(library, meta) {
    var select = library.querySelector('select[name="voice_key"]');
    var grid = library.querySelector('[data-vs-lib-grid]');
    var empty = library.querySelector('[data-vs-lib-empty]');
    var search = library.querySelector('[data-vs-lib-search]');
    var tabs = library.querySelectorAll('[data-vs-lib-tab]');
    var genders = library.querySelectorAll('[data-vs-lib-gender]');
    var ages = library.querySelectorAll('[data-vs-lib-age]');
    if (!select || !grid) return;
    var voices = meta.voices || {};
    var state = { tab: 'all', gender: '', age: '', query: '' };
    var STORE = 'listen.studio.favorites';
    var favorites = {};
    (meta.favorites || []).forEach(function (k) { favorites[k] = true; });
    try { (JSON.parse(window.localStorage.getItem(STORE) || '[]') || []).forEach(function (k) { favorites[k] = true; }); } catch (e) { /* no storage */ }
    var audio = null;
    var playing = '';
    var loadingTimer = 0;
    var frame = 0;
    var warmed = {};
    // Errors only: a screen reader is never told "playing" over the voice itself.
    var status = document.createElement('p');
    status.className = 'vs-sr';
    status.setAttribute('role', 'status');
    status.setAttribute('aria-live', 'polite');
    library.appendChild(status);

    function items() {
      return Array.prototype.filter.call(select.options, function (o) { return o.value && !o.hidden; }).map(function (o) {
        var v = voices[o.value] || {};
        // The member's own: cloned voices, and designed ones (whose take is their preview), each badged as what it is.
        var kind = o.value.indexOf('designed_') === 0 ? 'designed' : (o.value.indexOf('cloned_') === 0 ? 'cloned' : '');
        var mine = kind !== '';
        var label = String(o.textContent || '').trim();
        // "Name (Cloned voice)": the card says it with its own badge.
        if (mine) label = label.replace(/\s*\([^()]*\)\s*$/, '');
        return {
          value: o.value, label: label, mine: mine, kind: kind, gender: v.g || '', age: v.y || '', avatar: v.a || o.dataset.avatar || '',
          flag: v.f || '', dialect: v.d || o.dataset.dialect || '', preview: v.p || o.dataset.preview || '', featured: !!v.s, disabled: o.disabled,
          key: fold(label + ' ' + (v.d || '') + ' ' + (v.g ? t(meta, v.g) : '') + ' ' + (v.y ? t(meta, 'age_' + v.y) : '') + ' ' + o.value)
        };
      });
    }
    function heart(on) {
      return '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 20.5s-7.5-4.4-7.5-10A4.3 4.3 0 0 1 12 7.8a4.3 4.3 0 0 1 7.5 2.7c0 5.6-7.5 10-7.5 10z"' + (on ? ' fill="currentColor"' : '') + '/></svg>';
    }
    function saveFavorites() {
      var list = Object.keys(favorites).filter(function (k) { return favorites[k]; }).slice(0, 100);
      try { window.localStorage.setItem(STORE, JSON.stringify(list)); } catch (e) { /* no storage */ }
      if (!meta.favoritesUrl || !window.fetch) return;
      panelFetch(meta, meta.favoritesUrl, { method: 'PUT', body: JSON.stringify({ voices: list }) }).catch(function () { /* kept in this browser */ });
    }
    // Previews: one shared player. Hovering a card shows the play button on the face;
    // a click, tap, Enter or Space plays it (hover alone may not start sound), and a
    // ring around the face shows how much is left. Stopping rewinds.
    function playingCard() {
      return playing ? grid.querySelector('.vs-voice[data-value="' + playing.replace(/["\\]/g, '') + '"]') : null;
    }
    function stopPreview() {
      clearTimeout(loadingTimer);
      cancelAnimationFrame(frame);
      if (audio) { audio.pause(); try { audio.currentTime = 0; } catch (e) { /* not loaded yet */ } }
      playing = '';
      grid.querySelectorAll('.vs-voice.is-playing, .vs-voice.is-loading').forEach(function (c) {
        c.classList.remove('is-playing', 'is-loading');
        c.style.removeProperty('--vs-progress');
        var b = c.querySelector('.vs-voice-play');
        if (b) b.setAttribute('aria-pressed', 'false');
      });
    }
    function progress() {
      var card = playingCard();
      if (card && audio && audio.duration) card.style.setProperty('--vs-progress', String(Math.min(1, audio.currentTime / audio.duration)));
      frame = requestAnimationFrame(progress);
    }
    function failed() {
      if (!playing) return;
      stopPreview();
      status.textContent = t(meta, 'preview_error');
    }
    function warm(item) {
      if (!item.preview || warmed[item.value] || !window.fetch) return;
      if (navigator.connection && navigator.connection.saveData) return;
      warmed[item.value] = true;
      fetch(item.preview, { credentials: 'same-origin', priority: 'low' }).catch(function () { warmed[item.value] = false; });
    }
    function togglePreview(item, card) {
      if (playing === item.value) { stopPreview(); return; }
      stopPreview();
      status.textContent = '';
      if (!audio) {
        audio = new Audio();
        audio.preload = 'none';
        audio.addEventListener('ended', stopPreview);
        audio.addEventListener('error', failed);
      }
      audio.src = item.preview;
      playing = item.value;
      var value = item.value;
      // A spinner only if the clip is slow to start, so a cached one never flashes it.
      loadingTimer = setTimeout(function () { var c = playingCard(); if (c && playing === value) c.classList.add('is-loading'); }, 180);
      var started = audio.play();
      var begin = function () {
        if (playing !== value) return;
        clearTimeout(loadingTimer);
        var c = playingCard() || card;
        c.classList.remove('is-loading');
        c.classList.add('is-playing');
        var b = c.querySelector('.vs-voice-play');
        if (b) b.setAttribute('aria-pressed', 'true');
        document.dispatchEvent(new CustomEvent('listen:audio-play', { detail: { source: audio } }));
        cancelAnimationFrame(frame);
        frame = requestAnimationFrame(progress);
      };
      if (started && started.then) started.then(begin, function (e) { if (playing === value && (!e || e.name !== 'AbortError')) failed(); });
      else begin();
    }
    // Another voice on the page, a new generation, a hidden tab or Esc: the preview stops.
    document.addEventListener('listen:audio-play', function (e) { if (playing && (!e.detail || e.detail.source !== audio)) stopPreview(); });
    document.addEventListener('visibilitychange', function () { if (document.hidden && playing) stopPreview(); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && playing) stopPreview(); });
    var form = library.closest('form');
    if (form) form.addEventListener('submit', function () { if (playing) stopPreview(); });
    function choose(value) {
      if (select.value === value) return;
      choosing = true;
      select.value = value;
      select.dispatchEvent(new Event('change', { bubbles: true }));
      choosing = false;
      lastValue = select.value;
      render();
    }
    function card(item, ready) {
      var el = document.createElement('div');
      el.className = 'vs-voice' + (item.value === select.value ? ' is-selected' : '') + (playing === item.value ? ' is-playing' : '');
      el.setAttribute('role', 'option');
      el.setAttribute('aria-selected', item.value === select.value ? 'true' : 'false');
      el.tabIndex = item.value === select.value ? 0 : -1;
      el.dataset.value = item.value;
      if (item.disabled) el.setAttribute('aria-disabled', 'true');
      var initial = escAttr(item.label.charAt(0).toUpperCase());
      var avatar = item.avatar
        ? '<img src="' + escAttr(item.avatar) + '" alt="" width="64" height="64" ' + (ready ? 'decoding="sync"' : 'loading="lazy" decoding="async"') + '>'
        : '<span class="vs-voice-initial">' + initial + '</span>';
      // The play button sits on the face; the ring around it fills as the preview plays.
      var play = item.preview
        ? '<span class="vs-voice-ring" aria-hidden="true"></span>'
          + '<button type="button" class="vs-voice-play" aria-pressed="' + (playing === item.value ? 'true' : 'false') + '" aria-label="' + escAttr(t(meta, 'play')) + ' ' + escAttr(item.label) + '">'
          + '<span class="vs-voice-play-dot"><svg class="i-play" viewBox="0 0 24 24" aria-hidden="true"><path d="M8 5.5v13l10.5-6.5z"/></svg>'
          + '<svg class="i-stop" viewBox="0 0 24 24" aria-hidden="true"><rect x="7" y="7" width="10" height="10" rx="1.5"/></svg></span></button>'
        : '';
      var metaLine = [];
      if (item.mine) metaLine.push('<span class="vs-voice-badge is-' + item.kind + '">' + escAttr(t(meta, item.kind + '_badge') || t(meta, 'mine_badge')) + '</span>');
      // The gender filter above the cards already sorts by gender: no label on each card.
      el.innerHTML = '<button type="button" class="vs-voice-fav" aria-pressed="' + (favorites[item.value] ? 'true' : 'false') + '" aria-label="'
          + escAttr(t(meta, favorites[item.value] ? 'favorite_remove' : 'favorite_add')) + '">' + heart(favorites[item.value]) + '</button>'
        + '<span class="vs-voice-avatar">' + avatar + play + (item.flag ? '<span class="vs-voice-flag"><img src="' + escAttr(item.flag) + '" alt="" width="18" height="18"' + (ready ? '' : ' loading="lazy"') + '></span>' : '') + '</span>'
        + '<span class="vs-voice-name" dir="auto">' + escAttr(item.label) + '</span>'
        + (metaLine.length ? '<span class="vs-voice-meta">' + metaLine.join('') + '</span>' : '')
        + (item.dialect ? '<span class="vs-voice-dialect">' + escAttr(item.dialect) + '</span>' : '')
        + '<svg class="vs-voice-check" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>';
      el.querySelector('.vs-voice-fav').addEventListener('click', function (e) {
        e.stopPropagation();
        favorites[item.value] = !favorites[item.value];
        if (!favorites[item.value]) delete favorites[item.value];
        saveFavorites();
        render();
      });
      var button = el.querySelector('.vs-voice-play');
      if (button) {
        button.addEventListener('click', function (e) { e.stopPropagation(); togglePreview(item, el); });
        button.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') e.stopPropagation(); });
        // Fetch the clip while the pointer rests on the card, so the click plays at once.
        var hover = 0;
        el.addEventListener('pointerenter', function (e) { if (e.pointerType === 'mouse') hover = setTimeout(function () { warm(item); }, 65); });
        el.addEventListener('pointerleave', function () { clearTimeout(hover); });
        button.addEventListener('pointerdown', function () { warm(item); });
      }
      el.addEventListener('click', function () { if (!item.disabled) choose(item.value); });
      el.addEventListener('keydown', function (e) {
        if (e.target !== el) return;
        if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); if (!item.disabled) choose(item.value); return; }
        var cards = Array.prototype.slice.call(grid.querySelectorAll('.vs-voice'));
        var at = cards.indexOf(el);
        var rtl = getComputedStyle(grid).direction === 'rtl';
        var cols = Math.max(1, Math.round(grid.clientWidth / Math.max(1, el.offsetWidth)));
        var next = { ArrowRight: rtl ? at - 1 : at + 1, ArrowLeft: rtl ? at + 1 : at - 1, ArrowDown: at + cols, ArrowUp: at - cols, Home: 0, End: cards.length - 1 }[e.key];
        if (next === undefined) return;
        e.preventDefault();
        var target = cards[Math.max(0, Math.min(cards.length - 1, next))];
        if (target) { target.tabIndex = 0; el.tabIndex = -1; target.focus(); }
      });
      return el;
    }
    function passes(i) {
      var q = fold(state.query);
      if (state.tab === 'all' && i.mine) return false;
      if (state.tab === 'mine' && !i.mine) return false;
      if (state.tab === 'favorites' && !favorites[i.value]) return false;
      if (state.gender && i.gender && i.gender !== state.gender) return false;
      if (state.gender && !i.gender && !i.mine) return false;
      if (state.age && i.age !== state.age) return false;
      return !q || i.key.indexOf(q) !== -1;
    }
    // A speaker set by the page rather than by a card (Use in studio on a cloned or designed
    // voice, Reuse on a past generation, the page opening): its card comes first, in a tab and
    // filters that show it, scrolled into view, so it is plain who will speak.
    var choosing = false;
    var pinned = '';
    function reveal() {
      var value = select.value;
      var item = value ? items().filter(function (i) { return i.value === value; })[0] : null;
      if (!item) { render(); return; }
      pinned = value;
      if (!passes(item)) {
        state.tab = item.mine ? 'mine' : (state.tab === 'favorites' && favorites[value] ? 'favorites' : 'all');
      }
      if (!passes(item)) {
        state.gender = '';
        state.age = '';
        state.query = '';
        if (search) search.value = '';
        genders.forEach(function (b) { b.setAttribute('aria-pressed', b.dataset.vsLibGender === '' ? 'true' : 'false'); });
        ages.forEach(function (b) { b.setAttribute('aria-pressed', b.dataset.vsLibAge === '' ? 'true' : 'false'); });
      }
      render();
      grid.scrollTop = 0;
    }
    // Another language's speakers (the text's language, or the one chosen): the cards dim, and the new
    // ones come in together once the faces in view have loaded, so the list never blinks.
    var FACES = 12;
    var swapping = false;
    var ready = false;
    function voicesChanged() {
      stopPreview();
      if (swapping) return;
      var now = {};
      items().forEach(function (i) { if (!i.mine) now[i.value] = true; });
      var cards = Array.prototype.slice.call(grid.querySelectorAll('.vs-voice'));
      var stock = cards.filter(function (c) { return !/^(cloned|designed)_/.test(c.dataset.value); });
      if (!stock.length || !grid.offsetParent || stock.some(function (c) { return now[c.dataset.value]; })) { render(); return; }
      swapping = true;
      grid.classList.add('is-changing');
      // Read a moment later, when the page has also set the voice and the filters are final.
      setTimeout(function () {
        var faces = [];
        items().filter(passes).slice(0, FACES).forEach(function (i) { faces.push(i.avatar, i.flag); });
        var loaded = Promise.all(faces.filter(Boolean).map(function (src) {
          return new Promise(function (done) { var img = new Image(); img.onload = img.onerror = done; img.src = src; });
        }));
        Promise.race([loaded, new Promise(function (late) { setTimeout(late, 700); })]).then(function () {
          swapping = false;
          ready = true;
          lastValue = select.value;
          pinned = '';
          reveal();
          ready = false;
          requestAnimationFrame(function () { grid.classList.remove('is-changing'); });
        });
      }, 140);
    }
    var lastKey = '';
    function render() {
      if (swapping) return; // drawn once, when the new speakers come in
      var all = items();
      var counts = {
        all: all.filter(function (i) { return !i.mine; }).length,
        favorites: all.filter(function (i) { return favorites[i.value]; }).length,
        mine: all.filter(function (i) { return i.mine; }).length
      };
      tabs.forEach(function (tab) {
        var key = tab.dataset.vsLibTab;
        if (key === 'mine') tab.hidden = counts.mine === 0;
        var n = tab.querySelector('[data-vs-lib-count]');
        if (n) n.textContent = counts[key] ? String(counts[key]) : '';
      });
      if (state.tab === 'mine' && counts.mine === 0) state.tab = 'all';
      // An age shows only when the language has speakers of that age (children, elders ...).
      var hasAge = {};
      all.forEach(function (i) { if (i.age) hasAge[i.age] = true; });
      ages.forEach(function (b) { if (b.dataset.vsLibAge) b.hidden = !hasAge[b.dataset.vsLibAge]; });
      // "All" alone is no choice.
      if (ages[0]) ages[0].parentNode.hidden = ![].some.call(ages, function (b) { return b.dataset.vsLibAge && !b.hidden; });
      if (state.age && !hasAge[state.age]) {
        state.age = '';
        ages.forEach(function (b) { b.setAttribute('aria-pressed', b.dataset.vsLibAge === '' ? 'true' : 'false'); });
      }
      tabs.forEach(function (tab) { tab.setAttribute('aria-selected', tab.dataset.vsLibTab === state.tab ? 'true' : 'false'); });
      var shown = all.filter(passes);
      // The speaker the page picked (Use in studio, Reuse ...) leads the cards.
      for (var p = 1; p < shown.length; p++) {
        if (shown[p].value === pinned) { shown.unshift(shown.splice(p, 1)[0]); break; }
      }
      var key = JSON.stringify([state, select.value, shown.map(function (i) { return i.value + (favorites[i.value] ? '*' : ''); })]);
      if (key === lastKey) return;
      var focusedValue = grid.contains(document.activeElement) && document.activeElement.closest('.vs-voice') ? document.activeElement.closest('.vs-voice').dataset.value : null;
      lastKey = key;
      grid.innerHTML = '';
      shown.forEach(function (i, n) { grid.appendChild(card(i, ready && n < FACES)); });
      if (!grid.querySelector('.vs-voice[tabindex="0"]') && grid.firstChild) grid.firstChild.tabIndex = 0;
      if (focusedValue) {
        var again = grid.querySelector('.vs-voice[data-value="' + focusedValue.replace(/"/g, '') + '"]');
        if (again) again.focus({ preventScroll: true });
      }
      empty.hidden = shown.length > 0;
      empty.textContent = state.tab === 'favorites' && !state.query && !state.gender && !state.age ? t(meta, 'no_favorites') : (all.length ? t(meta, 'no_results') : t(meta, 'no_voices'));
    }
    tabs.forEach(function (tab) {
      tab.addEventListener('click', function () { state.tab = tab.dataset.vsLibTab; render(); });
    });
    genders.forEach(function (b) {
      b.addEventListener('click', function () {
        state.gender = b.dataset.vsLibGender;
        genders.forEach(function (x) { x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
        render();
      });
    });
    ages.forEach(function (b) {
      b.addEventListener('click', function () {
        state.age = b.dataset.vsLibAge;
        ages.forEach(function (x) { x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
        render();
      });
    });
    if (search) {
      search.addEventListener('input', function () { state.query = search.value; render(); });
      search.addEventListener('keydown', function (e) { if (e.key === 'Escape') { search.value = ''; state.query = ''; render(); } });
    }
    select.addEventListener('change', function () {
      if (choosing) return;
      lastValue = select.value;
      reveal();
    });
    // The page focuses the speaker field (a speaker chosen on the home page): show that card.
    select.addEventListener('focus', function () {
      var picked = grid.querySelector('.vs-voice.is-selected') || grid.querySelector('.vs-voice');
      if (picked) { picked.focus({ preventScroll: true }); picked.scrollIntoView({ block: 'nearest' }); }
    });
    if (window.MutationObserver) {
      new MutationObserver(voicesChanged).observe(select, { childList: true, subtree: true });
    }
    // Pages also set the speaker from code (language switch, reuse a generation).
    var lastValue = select.value;
    setInterval(function () { if (select.value !== lastValue) { lastValue = select.value; reveal(); } }, 300);
    reveal();
  }

  function initPanel(panel) {
    if (panel.__vs) return;
    panel.__vs = true;
    var form = panel.closest('form') || document;
    var textarea = form.querySelector('[data-vs-editor] textarea');
    var meta = readMeta(panel);

    // ---------- Insert tags at the cursor ----------
    // The cursor is remembered when the text box loses focus, so a menu
    // click still inserts where the member was writing.
    var caretAt = null;
    if (textarea) {
      textarea.addEventListener('blur', function () { caretAt = [textarea.selectionStart, textarea.selectionEnd]; });
    }
    function insertTag(kind, label) {
      if (!textarea) return false;
      var isDelivery = kind === 'delivery';
      var tag = isDelivery ? '[' + label + ']' : '<' + label + '>';
      var value = textarea.value;
      var start = document.activeElement === textarea || !caretAt ? textarea.selectionStart : caretAt[0];
      var end = document.activeElement === textarea || !caretAt ? textarea.selectionEnd : caretAt[1];
      if (start == null) start = value.length;
      if (end == null) end = start;
      var before = value.slice(0, start);
      var after = value.slice(end);
      var insert = (before && !/\s$/.test(before) ? ' ' : '') + tag + (after && !/^\s/.test(after) ? ' ' : (isDelivery && !after ? ' ' : ''));
      textarea.value = before + insert + after;
      var caret = before.length + insert.length;
      textarea.focus();
      textarea.setSelectionRange(caret, caret);
      caretAt = [caret, caret];
      textarea.dispatchEvent(new Event('input', { bubbles: true }));
      return true;
    }
    var toolbar = buildToolbar(form, meta, insertTag);
    if (toolbar && meta.tagsLock) lockToolbar(toolbar, meta.tagsLock, meta);
    // Pronunciations work on every voice and plan, so they stay when the tags are locked or hidden.
    var pron = buildPron(form, meta, toolbar, textarea);
    if (pron && !toolbar) toolbar = pron.item.parentNode;

    // Options the plan does not include stay visible but are never sent.
    form.querySelectorAll('[data-vs-locked] input, [data-vs-locked] select, [data-vs-locked] textarea, [data-vs-locked] button')
      .forEach(function (el) { el.disabled = true; });

    // ---------- Colour the tags inside the text box ----------
    var backdrop = form.querySelector('[data-vs-editor] [data-vs-backdrop]');
    if (backdrop && textarea) {
      var pageDir = getComputedStyle(document.documentElement).direction;
      var tagHtml = function (raw) {
        return esc(raw)
          .replace(/&lt;([^&\n]{1,40}?)&gt;/g, '<mark class="t-sound">&lt;$1&gt;</mark>')
          .replace(/\[([^\[\]\n]{1,40})\]/g, '<mark class="t-delivery">[$1]</mark>');
      };
      var paint = function () {
        // The member's words are found on the text as written, the tags coloured in the pieces between.
        var text = textarea.value;
        var dir = textDir(text, pageDir);
        if (textarea.dir !== dir) textarea.dir = dir;
        if (backdrop.dir !== dir) backdrop.dir = dir;
        backdrop.innerHTML = (pron ? pron.paint(text, tagHtml) : tagHtml(text)) + '\n ';
        backdrop.scrollTop = textarea.scrollTop;
      };
      textarea.addEventListener('input', paint);
      if (pron) pron.onPaint(paint);
      textarea.addEventListener('scroll', function () { backdrop.scrollTop = textarea.scrollTop; });
      if (window.ResizeObserver) new ResizeObserver(paint).observe(textarea);
      // Pages also fill the box from code (samples, reuse), without an input event.
      var last = textarea.value;
      setInterval(function () { if (textarea.value !== last) { last = textarea.value; paint(); } }, 400);
      paint();
    }

    // ---------- Standard voices: no tags, dialect, style or emotion ----------
    var tier = form.querySelector('select[name="voice_tier"]');
    function applyTier() {
      var hd = !tier || tier.value === 'hd';
      // Standard voices take no tags; the pronunciation button stays.
      if (toolbar && pron) toolbar.querySelectorAll('.vs-tb-item:not(.vs-tb-pron), .vs-tb-upgrade').forEach(function (el) { el.hidden = !hd; });
      else if (toolbar) toolbar.hidden = !hd;
      form.querySelectorAll('[data-vs-hd-only]').forEach(function (el) { el.classList.toggle('vs-off', !hd); });
    }
    if (tier) tier.addEventListener('change', applyTier);
    applyTier();

    // ---------- Pickers: dialect, performance style and emotion ----------
    form.querySelectorAll('[data-vs-pick]').forEach(function (button) {
      var select = form.querySelector('select[name="' + button.dataset.vsPick + '"]');
      if (select) initPickButton(button, select, meta);
    });

    // ---------- Voice library ----------
    var library = panel.querySelector('[data-vs-library]');
    if (library) initLibrary(library, meta);

    // ---------- Sliders: the value badge follows the slider ----------
    panel.querySelectorAll('input[type="range"]').forEach(function (range) {
      var badge = range.id ? document.getElementById(range.id + 'Val') : null;
      var step = parseFloat(range.step || '1');
      var show = function () {
        var n = parseFloat(range.value);
        if (isNaN(n)) return;
        var text = step < 1 ? n.toFixed(1) : (n > 0 && parseFloat(range.min) < 0 ? '+' : '') + Math.round(n);
        if (badge && badge.textContent !== text) badge.textContent = text;
        range.setAttribute('aria-valuetext', text + (badge && badge.dataset.unit ? badge.dataset.unit : ''));
      };
      range.addEventListener('input', show);
      range.addEventListener('change', show);
      // Pages reset the sliders and badges from code (tier switch, reuse a generation).
      setInterval(show, 300);
      show();
    });

    // Every visible dropdown in the panel and on the text box (hidden form fields stay as they are).
    var selects = Array.prototype.slice.call(panel.querySelectorAll('select'))
      .concat(Array.prototype.slice.call(form.querySelectorAll('[data-vs-setbar] select')));
    selects.forEach(function (select) {
      if (select.classList.contains('vs-hidden-field') || select.getAttribute('aria-hidden') === 'true') return;
      enhanceSelect(select);
    });
  }

  function boot() {
    document.querySelectorAll('[data-vs-panel]').forEach(initPanel);
    // Any other dropdown that asks for the studio's own (data-vs-select): speech to text's language and translation.
    document.querySelectorAll('select[data-vs-select]').forEach(enhanceSelect);
  }
  window.ListenEnhanceSelect = enhanceSelect;
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
  else boot();
  // picker: the studio's choice card and its dialog on another page (the agents' dialect):
  // a [data-vs-pick] button, the select it fills, and the picker data (dialects, countries, regions, i18n).
  window.VoiceStudio = { init: boot, fold: fold, picker: initPickButton };
})();
