@use('App\Support\SeoHelper')
{{-- SEO Meta Tags - Include in <head> of every public page --}}
{{-- Usage: @include('components.seo', ['pageTitle' => 'Pricing', 'page' => 'pricing']) --}}
@if(is_array($shareSeo ?? null))
{{-- A shared voice's page (VoiceShareController::show): its own words and picture for chat apps,
     never in search results, no other languages' addresses and no structured data. --}}
@php
    $shareTitle = (string) $shareSeo['title'];
    $shareDescription = (string) $shareSeo['description'];
    $shareImage = (string) $shareSeo['image'];
    $shareUrl = (string) $shareSeo['url'];
    $shareSite = \App\Support\SeoHelper::searchSiteName();
    $shareLocale = \App\Support\SeoHelper::currentLocale();
@endphp
<title>{{ $shareTitle }}</title>
<meta name="description" content="{{ $shareDescription }}">
<meta name="robots" content="noindex,nofollow">
<link rel="canonical" href="{{ $shareUrl }}">
{!! \App\Support\SeoHelper::faviconMetaTags() !!}
<meta property="og:type" content="website">
<meta property="og:site_name" content="{{ $shareSite }}">
<meta property="og:locale" content="{{ $shareLocale === 'ar' ? 'ar_AR' : 'en_US' }}">
<meta property="og:title" content="{{ $shareTitle }}">
<meta property="og:description" content="{{ $shareDescription }}">
<meta property="og:url" content="{{ $shareUrl }}">
@if($shareImage !== '')
<meta property="og:image" content="{{ $shareImage }}">
<meta property="og:image:secure_url" content="{{ $shareImage }}">
<meta property="og:image:alt" content="{{ $shareTitle }}">
@if(is_array($shareSeo['image_size'] ?? null))
<meta property="og:image:type" content="image/jpeg">
<meta property="og:image:width" content="{{ $shareSeo['image_size'][0] }}">
<meta property="og:image:height" content="{{ $shareSeo['image_size'][1] }}">
@endif
@endif
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="{{ $shareTitle }}">
<meta name="twitter:description" content="{{ $shareDescription }}">
@if($shareImage !== '')
<meta name="twitter:image" content="{{ $shareImage }}">
@endif
{!! \App\Support\SeoHelper::verificationTags() !!}
@unless(\App\Support\InApp\InApp::active())
{!! \App\Support\SeoHelper::analyticsScript() !!}
{!! \App\Support\SeoHelper::facebookPixelScript() !!}
{!! \App\Support\SeoHelper::customHeadCode() !!}
@endunless
@if(\App\Support\SeoHelper::customCss())
<style>{!! \App\Support\SeoHelper::customCss() !!}</style>
@endif
@else
@php
    $pageKey = $page ?? '';
    $resolvedPageTitle = isset($pageTitle) ? (string) $pageTitle : '';
    $seoTitle = SeoHelper::title($resolvedPageTitle, $pageKey);
    $seoDescription = SeoHelper::description($pageKey);
    $seoKeywords = SeoHelper::keywords($pageKey);
    $seoRobots = SeoHelper::robots($pageKey);
    $seoAuthor = SeoHelper::author();
    $canonicalUrl = SeoHelper::currentCanonicalUrl();
    $faqItems = is_array($faqItems ?? null) ? $faqItems : [];
@endphp

<title>{{ $seoTitle }}</title>
<meta name="description" content="{{ $seoDescription }}">
@if($seoKeywords !== '')
<meta name="keywords" content="{{ $seoKeywords }}">
@endif
@if($seoAuthor !== '')
<meta name="author" content="{{ $seoAuthor }}">
@endif
@if($seoRobots !== '')
<meta name="robots" content="{{ $seoRobots }}">
@endif
<link rel="canonical" href="{{ $canonicalUrl }}">
{!! SeoHelper::hreflangTags($pageKey) !!}
{!! SeoHelper::faviconMetaTags() !!}

{!! SeoHelper::ogTags($resolvedPageTitle, $pageKey) !!}
{!! SeoHelper::twitterCard($resolvedPageTitle, $pageKey) !!}
{!! SeoHelper::verificationTags() !!}
{{-- Not inside the Listen app (App\Support\InApp\InApp): the structured data lists the plans'
     prices, and the app declares no analytics or advertising trackers to its store. --}}
@unless(\App\Support\InApp\InApp::active())
{!! SeoHelper::structuredData($faqItems, $resolvedPageTitle, $pageKey) !!}
{!! SeoHelper::analyticsScript() !!}
{!! SeoHelper::facebookPixelScript() !!}
{{-- A member who has just joined: told to the pixel above, once (App\Support\PixelSignUp). --}}
{!! rescue(fn (): string => \App\Support\PixelSignUp::script(), '', false) !!}
{!! SeoHelper::customHeadCode() !!}
@endunless
{!! SeoHelper::llmsDiscoveryTag() !!}

@if(SeoHelper::customCss())
<style>{!! SeoHelper::customCss() !!}</style>
@endif
@endif
