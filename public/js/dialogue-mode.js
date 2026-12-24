/*
 * Dialogue mode panel (components/voice-studio/dialogue.blade.php), shared by the
 * dashboard generator and the demo page. Each page passes how to read its own
 * language, premium voices and dialects:
 *
 *   ListenDialogue.init({
 *     textarea,              // the script field
 *     language: () => 'ar',  // current target language
 *     voices: (lang) => [],  // premium voices for that language, already sorted
 *     dialects: (lang) => [],// [{value, label}] for that language
 *     voiceLabel: (voice) => '',
 *     own: () => [],         // the member's designed voices [{key, name, avatar}], first in both lists (optional)
 *     groups: {own, studio}, // the two groups' headings, shown when there are own voices
 *     allowed: () => true,   // false hides and disables the panel (e.g. standard voices)
 *   })
 *
 * Returns { refresh(), isOn(), settle() }: refresh() when the language, the voice quality or
 * the member's own voices change; settle() before the form is sent (the names are matched
 * to the script once more).
 */
(function () {
  'use strict';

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
        return String(input.value || '').trim() || (i === 0 ? 'A' : 'B');
      });
    }

    function updateGuide() {
      var guide = document.getElementById('dialogueGuide');
      if (guide) guide.textContent = text.guide.replace(':example', names()[0] + ': …');
    }

    // Each speaker can speak their own dialect or accent; empty keeps the main setting.
    function renderDialects() {
      var dialects = (opts.dialects(opts.language()) || []).filter(function (d) { return d.value; });
      dialectSelects.forEach(function (select) {
        var previous = String(select.value || select.dataset.initial || '').trim();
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

    // Names compared as the server compares them (App\Support\DialogueScript): without vowel
    // marks, with the letters people write for one another taken as one.
    function key(name) {
      return String(name || '').normalize('NFC').toLowerCase()
        .replace(/[\p{Mn}\p{Cf}\u0640\s]+/gu, '')
        .replace(/[\u0623\u0625\u0622\u0671]/g, '\u0627').replace(/\u0649/g, '\u064A').replace(/\u0629/g, '\u0647');
    }

    // The names lines of the script start with ("Name: …"), each once, in order: up to four
    // words with a letter in them, so a time or a link is not taken for one.
    function scriptLabels() {
      var labels = [];
      String((opts.textarea && opts.textarea.value) || '').split(/\r\n|\n|\r/).forEach(function (line) {
        var m = line.match(/^[\s\p{Cf}*_\u2022\-\u2013\u2014]*([^:\uFF1A\uFE55]{1,50}?)[\s\p{Cf}*_]*[:\uFF1A\uFE55](?!\/\/)/u);
        if (!m || !/\p{L}/u.test(m[1]) || /[<>\[\].,\u060C!?\u061F]/.test(m[1]) || m[1].trim().split(/\s+/).length > 4) return;
        if (/\d$/.test(m[1]) && /^\d/.test(line.slice(m[0].length))) return; // «الساعة 10:30»
        var label = m[1].trim();
        if (!labels.some(function (l) { return key(l) === key(label); })) labels.push(label);
      });
      return labels;
    }

    // Whether a line of the script starts with this name and a colon, whatever the name holds («د. أحمد»).
    function hasLine(name) {
      var wanted = key(name);
      return wanted !== '' && String((opts.textarea && opts.textarea.value) || '').split(/\r\n|\n|\r/).some(function (line) {
        for (var at = line.search(/[:\uFF1A\uFE55]/), from = at; from !== -1 && at !== -1; from = line.slice(at + 1).search(/[:\uFF1A\uFE55]/), at = from === -1 ? -1 : at + 1 + from) {
          if (key(line.slice(0, at).replace(/^[\s\p{Cf}*_\u2022\-\u2013\u2014]+|[\s\p{Cf}*_]+$/gu, '')) === wanted) return true;
        }
        return false;
      });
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

    function renderVoices() {
      var voices = opts.voices(opts.language()) || [];
      var own = (opts.own ? opts.own() : []) || [];
      voiceSelects.forEach(function (select, i) {
        var previous = String(select.value || select.dataset.initial || '').trim();
        select.innerHTML = '';
        // The member's designed voices first, as in the voice library.
        var studio = select;
        if (own.length) {
          var mine = document.createElement('optgroup');
          mine.label = (opts.groups && opts.groups.own) || '';
          own.forEach(function (voice) {
            var option = document.createElement('option');
            option.value = voice.key;
            option.textContent = voice.name;
            option.dataset.avatar = voice.avatar || '';
            option.dataset.name = voice.name;
            mine.appendChild(option);
          });
          select.appendChild(mine);
          studio = document.createElement('optgroup');
          studio.label = (opts.groups && opts.groups.studio) || '';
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
          var wanted = i === 0 ? 'male' : 'female';
          var pick = voices.find(function (v) { return v.gender === wanted; }) || voices[i] || voices[0];
          select.value = pick ? pick.key : '';
        }
        select.dataset.initial = '';
      });
      renderDialects();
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
    function settle() { if (!root.hidden && toggle.checked) matchScript(); }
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

    refresh();
    return { refresh: refresh, settle: settle, isOn: function () { return !root.hidden && toggle.checked; } };
  }

  window.ListenDialogue = { init: init };
})();
