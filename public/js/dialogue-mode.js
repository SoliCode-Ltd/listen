/*
 * Dialogue mode panel (components/voice-studio/dialogue.blade.php), for the
 * dashboard's generator. The page passes how to read its own
 * language, premium voices and dialects:
 *
 *   ListenDialogue.init({
 *     textarea,              // the script field
 *     language: () => 'ar',  // current target language
 *     voices: (lang) => [],  // premium voices for that language, already sorted
 *     dialects: (lang) => [],// [{value, label}] for that language
 *     voiceLabel: (voice) => '',
 *     own: () => [],         // the member's own voices, first in both lists (optional):
 *                            // [{label, voices: [{key, name, avatar}]}], designed then cloned
 *     studioLabel: '',       // the studio voices' heading, shown when there are own voices
 *     allowed: () => true,   // false hides and disables the panel (e.g. standard voices)
 *   })
 *
 * ListenDialogue.words(script) is the script without its speakers' names while the mode is on.
 *
 * Returns { refresh(), isOn(), settle() }: refresh() when the language, the voice quality or
 * the member's own voices change; settle() after the page set the language itself and before
 * the form is sent (voices in the text's language, names matched to the script once more).
 */
(function () {
  'use strict';

  var wordsOf = null;

  function init(opts) {
    var root = document.querySelector('[data-dialogue]');
    var toggle = document.getElementById('dialogueToggle');
    var hidden = document.getElementById('dialogueSelect');
    if (!root || !toggle || !hidden) return { refresh: function () {}, isOn: function () { return false; }, settle: function () {} };

    var allowed = opts.allowed || function () { return true; };
    var text = {
      guide: root.dataset.guide || '',
      same: root.dataset.sameDialect || '',
      example: root.dataset.example || '',
      silent: root.dataset.silent || '',
      unknown: root.dataset.unknown || '',
    };
    var notice = document.getElementById('dialogueNotice');
    var nameInputs = root.querySelectorAll('[data-dialogue-name]');
    var voiceSelects = root.querySelectorAll('[data-dialogue-voice]');
    var dialectSelects = root.querySelectorAll('[data-dialogue-dialect]');

    function names() {
      return Array.prototype.map.call(nameInputs, function (input, i) {
        return String(input.value || '').replace(/[\s:\uFF1A\uFE55]+$/, '').trim() || (i === 0 ? 'A' : 'B');
      });
    }

    function updateGuide() {
      var guide = document.getElementById('dialogueGuide');
      if (guide) guide.textContent = text.guide.replace(':example', names()[0] + ': …');
    }

    // Each speaker can speak their own dialect or accent; empty keeps the main setting.
    function renderDialects(back) {
      var dialects = (opts.dialects(opts.language()) || []).filter(function (d) { return d.value; });
      dialectSelects.forEach(function (select, i) {
        var previous = back ? back.dialects[i] : String(select.value || select.dataset.initial || '').trim();
        select.innerHTML = '';
        var same = document.createElement('option');
        same.value = '';
        same.textContent = text.same;
        select.appendChild(same);
        dialects.forEach(function (d) {
          var option = document.createElement('option');
          option.value = d.value;
          option.textContent = d.label;
          select.appendChild(option);
        });
        select.value = dialects.some(function (d) { return d.value === previous; }) ? previous : '';
        select.dataset.initial = '';
      });
    }

    // Names compared as the server compares them (App\Support\DialogueScript): without spaces,
    // vowel marks and a colon at the end, with the letters and digits people write for one
    // another taken as one.
    function key(name) {
      return String(name || '').normalize('NFC').toLowerCase()
        .replace(/[\s:\uFF1A\uFE55]+$/, '')
        .replace(/[\p{Mn}\p{Cf}\u0640\s]+/gu, '')
        .replace(/[\u0623\u0625\u0622\u0671]/g, '\u0627').replace(/\u0649/g, '\u064A').replace(/\u0629/g, '\u0647')
        .replace(/[\u0660-\u0669\u06F0-\u06F9]/g, function (d) { return String(d.charCodeAt(0) & 15); });
    }

    // Before a name: a dash, bullet or number, bold text's stars, a sound or a mood
    // («3. <ضحكة> **سلطان**:», «منى (بصوت منخفض):»); after it, the same but the number.
    var BEFORE = /^[\s\p{Cf}*_\u2022\-\u2013\u2014]*(?:\p{Nd}{1,3}[.)\-][\s\p{Cf}*_]*)?(?:(?:<[^<>]{1,40}>|\[[^\[\]]{1,40}\]|\((?=[^()]*\p{L})[^()]{1,40}\))[\s\p{Cf}*_]*)*/u;
    var AFTER = /(?:[\s\p{Cf}*_]|<[^<>]{1,40}>|\[[^\[\]]{1,40}\]|\((?=[^()]*\p{L})[^()]{1,40}\))+$/u;
    var LAST_TAG = /(?:<[^<>]{1,40}>|\[[^\[\]]{1,40}\]|\((?=[^()]*\p{L})[^()]{1,40}\))$/u;
    var COLON = /[:\uFF1A\uFE55]/;

    function lines() {
      return String((opts.textarea && opts.textarea.value) || '').split(/\r\n|\n|\r/);
    }

    // The names lines of the script start with ("Name: …"), each once, in order: up to four
    // words with a letter in them, so a time or a link is not taken for one.
    function scriptLabels() {
      var labels = [];
      lines().forEach(function (line) {
        // A speaker's own name is taken whole, whatever it holds («Omar (work)»).
        var speaker = names().find(function (name) { return afterName(line, name) > 0; });
        if (speaker) {
          if (!uses(labels, speaker)) labels.push(speaker);
          return;
        }
        var at = line.search(COLON);
        if (at < 1 || /^\/\//.test(line.slice(at + 1))) return;
        var label = line.slice(0, at).replace(BEFORE, '').replace(AFTER, '');
        if (!/\p{L}/u.test(label) || label.length > 50 || label.split(/\s+/).length > 4) return;
        // A sentence before the colon is no name; a title is part of one («د. أحمد»).
        if (/[<>\[\],\u060C!?\u061F]|\p{L}{4,}\./u.test(label)) return;
        if (/\p{Nd}$/u.test(label) && /^\p{Nd}/u.test(line.slice(at + 1))) return; // «الساعة 10:30»
        if (!uses(labels, label)) labels.push(label);
      });
      return labels;
    }

    // Where a line that starts with this name and a colon goes on, whatever the name holds; 0 when it does not.
    function afterName(line, called) {
      var wanted = key(called);
      if (wanted === '') return 0;
      for (var at = 0; at < Math.min(line.length, 300); at++) { // a name and its tags sit at the start
        if (!COLON.test(line[at])) continue;
        var before = line.slice(0, at);
        if (key(before) === wanted) return at + 1;
        // What follows the name is taken off one by one: it may end in round brackets of its own («علي (الأب)»).
        var name = before.replace(BEFORE, '');
        for (var shorter = name; name; name = shorter) {
          name = name.replace(/[\s\p{Cf}*_]+$/u, '');
          if (key(name) === wanted) return at + 1;
          shorter = name.replace(LAST_TAG, '');
          if (shorter === name) break;
        }
      }
      return 0;
    }

    // Whether a line of the script starts with this name and a colon.
    function hasLine(name) {
      return lines().some(function (line) { return afterName(line, name) > 0; });
    }

    // The script without its speakers' names and its tags («سلطان: <ضحكة>»): they tell nothing of
    // its language. Two names of the script's own are about to be the speakers' (matchScript()).
    function words(script) {
      if (root.hidden || !toggle.checked) return script;
      var labels = scriptLabels();
      var known = labels.length === 2 ? names().concat(labels) : names();
      var said = String(script || '').split(/\r\n|\n|\r/).map(function (line) {
        return line.slice(Math.max.apply(null, known.map(function (name) { return afterName(line, name); })));
      }).join('\n').replace(/<[^<>]{1,40}>|\[[^\[\]]{1,40}\]/g, ' ');
      return /\p{L}/u.test(said) ? said : script;
    }

    function uses(labels, name) {
      return labels.some(function (label) { return key(label) === key(name); });
    }

    // A name field the user has not typed in follows its voice's name, unless the script
    // already calls that speaker by the name it has: its lines would lose their speaker.
    function syncNames() {
      nameInputs.forEach(function (input, i) {
        var option = voiceSelects[i] && voiceSelects[i].selectedOptions && voiceSelects[i].selectedOptions[0];
        var current = String(input.value || '').trim();
        if (!option || (current && (input.dataset.touched || hasLine(current)))) return;
        var name = String(option.dataset.name || option.textContent).replace(/[:\uFF1A\uFE55]/g, ' ').trim().slice(0, 46);
        // Two speakers never carry one name: their lines could not be told apart.
        var other = nameInputs[i === 0 ? 1 : 0];
        input.value = other && String(other.value || '').trim() && key(other.value) === key(name) ? name + ' ' + (i + 1) : name;
      });
      matchScript();
    }

    // A script written with two names of its own: they become the speakers' names, in the
    // order they come, except where the user typed a name themselves.
    function matchScript() {
      var labels = scriptLabels();
      if (labels.length === 2) {
        var free = labels.filter(function (label) {
          return !Array.prototype.some.call(nameInputs, function (input) { return key(input.value) === key(label); });
        });
        nameInputs.forEach(function (input) {
          if (free.length && !input.dataset.touched && !hasLine(input.value)) input.value = free.shift();
        });
      }
      updateGuide();
      updateNotice(labels);
    }

    // Said before it is made: a speaker with no line, or a name that is neither speaker's.
    function updateNotice(labels) {
      if (!notice) return;
      var said = '';
      if (toggle.checked && String((opts.textarea && opts.textarea.value) || '').trim()) {
        var silent = names().filter(function (name) { return !hasLine(name); });
        var unknown = labels.filter(function (label) { return !uses(names(), label); });
        if (silent.length) said = text.silent.split(':name').join(silent[0]);
        else if (unknown.length) said = text.unknown.split(':name').join(unknown[0]);
      }
      if (notice.textContent !== said) notice.textContent = said;
      notice.hidden = said === '';
    }

    // The speakers' voices and dialects in each language: they come back when the text's language does.
    var chosen = {};
    var shownLanguage = null;
    function valuesOf(selects) {
      return Array.prototype.map.call(selects, function (select) { return String(select.value || '').trim(); });
    }
    function renderVoices() {
      var back = null;
      if (shownLanguage && shownLanguage !== opts.language()) {
        chosen[shownLanguage] = { voices: valuesOf(voiceSelects), dialects: valuesOf(dialectSelects) };
        back = chosen[opts.language()] || null;
      }
      shownLanguage = opts.language();
      var voices = opts.voices(opts.language()) || [];
      var groups = ((opts.own ? opts.own() : []) || []).filter(function (group) { return group.voices.length; });
      var own = groups.reduce(function (all, group) { return all.concat(group.voices); }, []);
      voiceSelects.forEach(function (select, i) {
        var previous = String(select.value || select.dataset.initial || '').trim();
        // The member's own voice speaks every language and stays; a studio voice gives way to this language's.
        if (back && !own.some(function (v) { return v.key === previous; })) previous = back.voices[i];
        select.innerHTML = '';
        // The member's own voices first, as in the voice library.
        var studio = select;
        if (own.length) {
          groups.forEach(function (group) {
            var mine = document.createElement('optgroup');
            mine.label = group.label || '';
            group.voices.forEach(function (voice) {
              var option = document.createElement('option');
              option.value = voice.key;
              option.textContent = voice.name;
              option.dataset.avatar = voice.avatar || '';
              option.dataset.name = voice.name;
              mine.appendChild(option);
            });
            select.appendChild(mine);
          });
          studio = document.createElement('optgroup');
          studio.label = opts.studioLabel || '';
          select.appendChild(studio);
        }
        voices.forEach(function (voice) {
          var label = opts.voiceLabel(voice);
          var option = document.createElement('option');
          option.value = voice.key;
          option.textContent = label;
          option.dataset.avatar = voice.avatar || '';
          option.dataset.name = label.split(' ')[0];
          option.dataset.gender = voice.gender || '';
          studio.appendChild(option);
        });
        if (voices.concat(own).some(function (v) { return v.key === previous; })) {
          select.value = previous;
        } else {
          // Speaker 1 starts with a voice of one gender, speaker 2 with the other.
          // Never the other speaker's: two people would talk in one voice.
          var wanted = i === 0 ? 'male' : 'female';
          var other = voiceSelects[i === 0 ? 1 : 0];
          var free = voices.filter(function (v) { return !other || v.key !== String(other.value || other.dataset.initial || ''); });
          var pick = free.find(function (v) { return v.gender === wanted; }) || free[0] || voices[0];
          select.value = pick ? pick.key : '';
        }
        select.dataset.initial = '';
      });
      renderDialects(back);
      syncNames();
    }

    function refresh() {
      var usable = !!allowed();
      root.hidden = !usable;
      var on = usable && toggle.checked;
      hidden.value = on ? '1' : '0';
      var panel = document.getElementById('dialogueSpeakers');
      if (panel) panel.hidden = !on;
      [nameInputs, voiceSelects, dialectSelects].forEach(function (list) {
        list.forEach(function (el) { el.disabled = !on; });
      });
      if (on) renderVoices();
      else updateNotice([]);
    }

    toggle.addEventListener('change', refresh);
    nameInputs.forEach(function (input) {
      // A name the page came with (a reused dialogue) is the member's own: the text's lines use it.
      if (String(input.value || '').trim()) input.dataset.touched = '1';
      input.addEventListener('input', function () { input.dataset.touched = '1'; updateGuide(); updateNotice(scriptLabels()); });
    });
    voiceSelects.forEach(function (select) {
      select.addEventListener('change', syncNames);
    });
    if (opts.textarea) {
      // While typing only what is already wrong is cleared; the names are matched once the script is left.
      opts.textarea.addEventListener('input', function () { if (toggle.checked && notice && !notice.hidden) updateNotice(scriptLabels()); });
      opts.textarea.addEventListener('change', settle);
    }
    // The page also changes the language itself (it follows the text): the speakers' voices follow it.
    function settle() {
      if (root.hidden || !toggle.checked) return;
      if (shownLanguage !== opts.language()) renderVoices();
      else matchScript();
    }
    var exampleBtn = document.getElementById('dialogueExampleBtn');
    if (exampleBtn) {
      exampleBtn.addEventListener('click', function () {
        if (!opts.textarea) return;
        var n = names();
        opts.textarea.value = text.example.split(':a').join(n[0]).split(':b').join(n[1]);
        opts.textarea.dispatchEvent(new Event('input', { bubbles: true }));
        settle();
        opts.textarea.focus();
      });
    }

    wordsOf = words;
    refresh();
    return { refresh: refresh, settle: settle, isOn: function () { return !root.hidden && toggle.checked; } };
  }

  // What is said in a script, for the page to tell its language by; the script itself without a dialogue.
  window.ListenDialogue = { init: init, words: function (script) { return wordsOf ? wordsOf(script) : script; } };
})();
