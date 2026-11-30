{{-- The Google button beside Apple's (sign-in and sign-up pages) takes the lettering of Apple's
     picture. Apple's own fonts are only on Apple's devices; everywhere else (Windows, Android, Linux)
     the button takes the closest free look-alikes, measured against Apple's pictures: Inter for the
     English at weight 525 and Noto Kufi Arabic for the Arabic at weight 550, each sized here to the
     width of the same words in Apple's picture. Both are under the SIL Open Font License
     (public/fonts/sign-in/OFL-*.txt) and are downloaded only on devices that use them. --}}
<script>
  (() => {
    const apple = /Mac|iPhone|iPad|iPod/.test(navigator.platform || '') || /Macintosh|iPhone|iPad|iPod/.test(navigator.userAgent || '');
    if (!apple) document.documentElement.classList.add('listen-no-apple-lettering');
  })();
</script>
<style>
  @font-face {
    font-family: "Listen Twin";
    src: url("{{ \App\Support\VersionedAsset::url('fonts/sign-in/latin.woff2') }}") format("woff2");
    font-weight: 100 900;
    font-display: block;
    size-adjust: 96.5%;
    unicode-range: U+0000-00FF, U+0131, U+0152-0153, U+02BB-02BC, U+02C6, U+02DA, U+02DC, U+0304, U+0308, U+0329, U+2000-206F, U+20AC, U+2122, U+2191, U+2193, U+2212, U+2215, U+FEFF, U+FFFD;
  }
  @font-face {
    font-family: "Listen Twin";
    src: url("{{ \App\Support\VersionedAsset::url('fonts/sign-in/arabic.woff2') }}") format("woff2");
    font-weight: 100 900;
    font-display: block;
    size-adjust: 90%;
    unicode-range: U+0600-06FF, U+0750-077F, U+0870-088E, U+0890-0891, U+0897-08E1, U+08E3-08FF, U+200C-200E, U+2010-2011, U+204F, U+2E41, U+FB50-FDFF, U+FE70-FE74, U+FE76-FEFC;
  }
  html.listen-no-apple-lettering body .google-btn.google-btn--beside-apple.google-btn--beside-apple {
    font-family: "Listen Twin", "Segoe UI", Roboto, sans-serif !important;
    font-synthesis: none;
  }
</style>
