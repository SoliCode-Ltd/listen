{{-- "Keep my words exactly" (App\Support\KeepWords): off unless the member switches it on, and
     shown only while the chosen dialect would change the wording (the page's script decides). --}}
@props(['checked' => false])
<label class="vs-keepwords" id="keepWordsRow" for="keepWordsToggle" hidden>
  <span class="vs-keepwords-ico" aria-hidden="true">
    <svg viewBox="0 0 24 24"><path d="M16 3a2 2 0 0 0-2 2v6a2 2 0 0 0 2 2 1 1 0 0 1 1 1v1a2 2 0 0 1-2 2 1 1 0 0 0-1 1v2a1 1 0 0 0 1 1 6 6 0 0 0 6-6V5a2 2 0 0 0-2-2z"/><path d="M5 3a2 2 0 0 0-2 2v6a2 2 0 0 0 2 2 1 1 0 0 1 1 1v1a2 2 0 0 1-2 2 1 1 0 0 0-1 1v2a1 1 0 0 0 1 1 6 6 0 0 0 6-6V5a2 2 0 0 0-2-2z"/></svg>
  </span>
  <span class="vs-keepwords-txt">
    <span class="vs-keepwords-title">{{ __('ui.dashboard.keep_words.title') }}</span>
    <span class="vs-keepwords-desc" id="keepWordsHint" aria-live="polite">{{ __('ui.dashboard.keep_words.off') }}</span>
  </span>
  <span class="toggle-switch">
    <input type="checkbox" role="switch" id="keepWordsToggle" aria-describedby="keepWordsHint" {{ $checked ? 'checked' : '' }}>
    <span class="toggle-slider"></span>
  </span>
</label>
<input type="hidden" name="keep_words" id="keepWordsInput" value="0">
