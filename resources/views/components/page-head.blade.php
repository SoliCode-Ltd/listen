@php
  $pageTitle = $pageTitle ?? null;
  $page = $page ?? null;
  $faqItems = $faqItems ?? [];
  $theme = $theme ?? \App\Support\SeoHelper::defaultTheme();
  $htmlLocale = \App\Support\SeoHelper::currentLocale();
@endphp
<!doctype html>
<html lang="{{ $htmlLocale }}" dir="{{ $htmlLocale === 'ar' ? 'rtl' : 'ltr' }}" data-theme="{{ $theme }}">
<head>
  <meta charset="utf-8" />
  {{-- In the iPhone app a page never zooms in when a text box, a search or a list is tapped: an
       iPhone zooms into any box whose lettering is under 16px, and the page then slides sideways
       (seen in the speech to text search). The app's pages are laid out for the phone already. --}}
  <meta name="viewport" content="width=device-width, initial-scale=1{{ \App\Support\InApp\InApp::onIphone() ? ', maximum-scale=1' : '' }}" />
  {{-- The language this visitor last read the site in: the plain address sends them back to it
       (App\Support\HomeRedirect). A cookie the page sets itself, so the public pages Cloudflare
       keeps (App\Support\PublicPageCache) need no session for it. --}}
  <script>try{var ll='{{ $htmlLocale === 'ar' ? 'ar' : 'en' }}';if((';'+document.cookie).indexOf('; listen_locale='+ll)<0&&document.cookie.indexOf('listen_locale='+ll)!==0){document.cookie='listen_locale='+ll+';path=/;max-age=31536000;samesite=lax'+(location.protocol==='https:'?';secure':'');}}catch(e){}</script>
  {{-- Only for visitors not signed in, and never inside the Listen app (it declares no trackers to its stores). --}}
  @unless(\App\Support\InApp\InApp::active() || auth()->check())
  @include('components.landed')
  @endunless
  {{-- Visit recordings: the public pages and the free demo only (App\Support\Clarity). --}}
  @php($clarityProject = \App\Support\Clarity::forPage(request()))
  @if($clarityProject !== null)
  @include('components.clarity', ['projectId' => $clarityProject])
  @endif
  @include('components.seo', ['pageTitle' => $pageTitle, 'page' => $page, 'faqItems' => $faqItems, 'shareSeo' => $shareSeo ?? null])
  @include('components.site-fonts')
  @include('components.styles')
  @include('components.in-app-head')
