{{-- One of Listen's own films (App\Support\SiteVideos), where the picture in a newsletter leads.
     The film is Listen's own file, played by the browser: no outside player. A wide screen gets
     the wide cut; a phone held upright gets the tall one (the script below). --}}
@php
    $wide = $film['wide'];
    $tall = $film['tall'];
    $home = url('/'.$lang);
@endphp
<!DOCTYPE html>
<html lang="{{ $lang }}" dir="{{ $arabic ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $title }}</title>
    <meta name="description" content="{{ $intro }}">
    <meta property="og:title" content="{{ $title }}">
    <meta property="og:description" content="{{ $intro }}">
    <meta property="og:image" content="{{ asset($wide['poster']) }}">
    <link rel="icon" href="{{ asset('favicon.ico') }}">
    @include('components.site-fonts')
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0;
            min-height: 100vh;
            background: #F6F4FB;
            color: #16161D;
            font-family: var(--site-font, sans-serif);
        }
        .wrap {
            width: 100%;
            max-width: 1000px;
            margin: 0 auto;
            padding: 28px max(16px, env(safe-area-inset-right, 0px)) 48px max(16px, env(safe-area-inset-left, 0px));
            text-align: center;
        }
        .logo { display: inline-block; line-height: 0; }
        .logo img { height: 44px; width: auto; display: block; }
        /* The film's frame: as wide as the page, but never so tall that the words under it leave the screen. */
        .stage {
            position: relative;
            width: min(100%, calc(54vh * 16 / 9));
            margin: 26px auto 0;
        }
        /* The tall cut, sized by the part of a phone's screen its own bars leave free. */
        .stage.is-tall {
            width: min(100%, calc(74vh * 9 / 16));
            width: min(100%, calc(78svh * 9 / 16));
        }
        .film {
            display: block;
            width: 100%;
            height: auto;
            aspect-ratio: 16 / 9;
            background: #FDFCFC;
            border: 1px solid #E4E0F2;
            border-radius: 20px;
            box-shadow: 0 24px 60px rgba(22, 22, 29, 0.08);
        }
        .stage.is-tall .film { aspect-ratio: 9 / 16; }
        /* One large button over the film until it plays: the browser's own is small. */
        .play {
            position: absolute;
            inset-inline-start: 50%;
            top: 50%;
            width: 84px;
            height: 84px;
            margin: -42px 0 0;
            margin-inline-start: -42px;
            padding: 0;
            border: 0;
            border-radius: 50%;
            background: #7659FA;
            box-shadow: 0 14px 34px rgba(118, 89, 250, 0.35);
            cursor: pointer;
        }
        .play::before {
            content: "";
            position: absolute;
            left: 50%;
            top: 50%;
            margin: -15px 0 0 -9px;
            border-style: solid;
            border-width: 15px 0 15px 25px;
            border-color: transparent transparent transparent #FFFFFF;
        }
        .play:hover, .play:focus-visible { background: #6347E8; }
        .stage.is-playing .play { display: none; }
        h1 {
            margin: 30px auto 10px;
            max-width: 22em;
            font-size: 30px;
            line-height: 1.35;
            font-weight: 600;
            letter-spacing: -0.02em;
            text-wrap: balance;
        }
        p { margin: 0 auto; max-width: 34em; font-size: 17px; line-height: 1.7; color: #4A4A55; }
        .note { margin-top: 8px; font-size: 14px; color: #6E6A80; }
        .go {
            display: inline-block;
            margin-top: 24px;
            padding: 14px 30px;
            border-radius: 999px;
            background: #7659FA;
            color: #FFFFFF;
            font-size: 16px;
            line-height: 1.4;
            font-weight: 600;
            text-decoration: none;
        }
        .go:hover, .go:focus-visible { background: #6347E8; }
        @media (max-width: 640px) {
            .wrap { padding-top: 20px; padding-bottom: 36px; }
            .logo img { height: 38px; }
            .stage { margin-top: 18px; }
            .film { border-radius: 16px; }
            .play { width: 72px; height: 72px; margin-top: -36px; margin-inline-start: -36px; }
            h1 { margin-top: 22px; font-size: 24px; }
            p { font-size: 16px; }
        }
    </style>
</head>
<body>
    <main class="wrap">
        <a class="logo" href="{{ $home }}"><img src="{{ asset($arabic ? 'images/logo-ar-light.svg' : 'images/logo-light.svg') }}" alt="{{ $arabic ? 'منصة إسمع' : 'Listen' }}"></a>
        <div id="stage" class="stage">
        <video id="film" class="film" controls playsinline preload="none"
               width="{{ $wide['width'] }}" height="{{ $wide['height'] }}"
               poster="{{ \App\Support\SiteVideos::asset($wide['poster']) }}"
               data-tall="{{ \App\Support\SiteVideos::asset($tall['file']) }}"
               data-tall-poster="{{ \App\Support\SiteVideos::asset($tall['poster']) }}"
               data-tall-width="{{ $tall['width'] }}" data-tall-height="{{ $tall['height'] }}"
               aria-label="{{ $title }}">
            <source src="{{ \App\Support\SiteVideos::asset($wide['file']) }}" type="video/mp4">
            {{ __('ui.watch.no_video', [], $lang) }}
        </video>
        <button type="button" id="play" class="play" aria-label="{{ __('ui.watch.play', [], $lang) }}" hidden></button>
        </div>
        <h1>{{ $heading }}</h1>
        <p>{{ $intro }}</p>
        @if ($spokenNote !== '')
            <p class="note">{{ $spokenNote }}</p>
        @endif
        <a class="go" href="{{ $buttonUrl }}">{{ $button }}</a>
    </main>
    <script>
        (function () {
            var film = document.getElementById('film'), stage = document.getElementById('stage'), play = document.getElementById('play');
            if (!film || !stage) { return; }
            // A phone held upright gets the tall cut. Chosen before anything is fetched (preload is none).
            var source = film.querySelector('source');
            if (source && film.dataset.tall && window.matchMedia && window.matchMedia('(max-width: 640px) and (orientation: portrait)').matches) {
                film.poster = film.dataset.tallPoster;
                film.width = film.dataset.tallWidth;
                film.height = film.dataset.tallHeight;
                stage.classList.add('is-tall');
                source.src = film.dataset.tall;
                film.load();
            }
            // The large button starts the film and leaves; from then on the browser's own controls do the rest.
            if (!play) { return; }
            play.hidden = false;
            play.addEventListener('click', function () { var started = film.play(); if (started && started.catch) { started.catch(function () {}); } });
            film.addEventListener('play', function () { stage.classList.add('is-playing'); });
        })();
    </script>
</body>
</html>
