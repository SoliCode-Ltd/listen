# Working rules for this repository

These are the owner's standing instructions. Follow them in every session.

## Pull requests
- Give every PR a title that says plainly what it changes, so the PR list
  reads like a changelog. Good: "Footer: show only the two SEO hub links",
  "Billing: don't end a free trial without asking". Not: "Fixes", "Updates",
  "Misc changes", or a branch name.
- Never merge a PR until the owner says "yes merge it" (or clearly says yes to
  merging that PR).

## Site content
- Never mention other companies or products in the site's text or UI
  (for example competing voice platforms or the speech provider's name).
  The one exception the owner approved is NVIDIA Inception (Listen is a
  member): its badge and name under the homepage hero and in the footer, using
  NVIDIA's own badge file unchanged (`public/images/partners/`), never larger
  than Listen's logo when the two sit side by side, never under 30px (the
  owner chose 64px for the homepage strip, 54px on phones, 54px in the
  footer); and for search engines and AI tools,
  the membership in the structured data (`memberOf`) and in llms.txt.
  A second exception the owner approved (17 November 2026): the Google Play
  badge in the footer, leading to the app's page on the store. Google's own
  badge files, unchanged, in the page's language (`public/images/partners/`).
  The badge only: no trademark sentence beside it (the owner had it removed),
  and nowhere else on the site.
  A third exception the owner approved (17 November 2026), for the iPhone app
  only: the page that asks a member, before their first voice, whether their
  text and voice may be sent to the AI provider names that provider (Google:
  Gemini and Google Cloud), because Apple requires that people are told who
  receives their data. That one page inside the iPhone app
  (`resources/views/app/consent.blade.php`, `lang/*/app.php` → `consent`), and
  nowhere else on the site or in the Android app.
  A fourth exception the owner approved (17 November 2026), for the iPhone app
  only: "Sign in with Apple" on the sign-in and sign-up pages, beside "Continue
  with Google", because Apple requires its own sign-in wherever another
  company's is offered. Apple's own button pictures, unchanged
  (`public/images/partners/apple-*.png`), the same size as the Google button,
  and nowhere else on the site or in the Android app. Extended at the owner's
  request (30 November 2026) to the website's own sign-in and sign-up pages in
  browsers, beside "Continue with Google", with the same pictures
  (`App\Services\Auth\AppleSignIn::offersOnWeb`); never in the Android app.
  Beside Apple's button the Google button takes the same form: the same height
  and corners, white with a thin outline (Apple's white pictures only), and the
  lettering of Apple's picture (Apple's own fonts on Apple's devices; elsewhere
  the free look-alikes kept in `public/fonts/sign-in/`).
  A fifth exception the owner asked for (20 November 2026): the Apple Pay and
  Google Pay buttons in the extra-credits dialog in the studio, the same wallet
  button as the checkout (`<x-wallet-button>`, drawn by Stripe). The buttons
  only: no sentence naming them.
  A sixth exception the owner approved (21 November 2026): Microsoft Clarity
  (visit recordings and heatmaps) named in the privacy policy and the cookie
  policy, in English and Arabic (`lang/*/ui.php` → `legal.privacy.s5_clarity*`,
  `legal.cookies.c7_*`), together with Microsoft, Microsoft Advertising and the
  link to Microsoft's privacy statement, because Clarity's terms require them
  there. Nowhere else in the site's text. Its script runs only on the live
  site's public pages for visitors not signed in and on the free demo
  (`App\Support\Clarity`), never in the studio, for paying members, in the apps,
  or for visitors from the UK, the EEA or Switzerland.
  A seventh exception the owner asked for (26 November 2026): the developers
  page's AI apps (MCP) section names Claude and Claude Code, with the steps to
  connect Listen in them, in English and Arabic (`lang/*/developers.php` →
  `docs.mcp.claude`), in text only. And, asked for the same day: Claude's own
  mark, the file from claude.ai unchanged (`public/images/partners/claude-mark.svg`),
  in the app's tile on the page where a member allows an AI app
  (`resources/views/oauth/authorize.blade.php`), the same size as Listen's own
  mark beside it, only when the app asking really is Claude
  (`App\Mcp\SignInWithListen::isClaude`). Nowhere else on the site.
  Extended at the owner's request (15 December 2026) to ChatGPT, in the same two
  places. On the page where a member allows an AI app: its own mark, its
  maker's files unchanged (`public/images/partners/chatgpt-mark-black.svg` on a
  light page, `chatgpt-mark-white.svg` on a dark one), in the app's tile, the
  file filling the tile so its own clear space is kept whole (the mark comes
  out about 27px, between Listen's and Claude's), only when the access really
  goes back to ChatGPT (`App\Mcp\SignInWithListen::isChatGpt`). And in the
  developers page's AI apps (MCP) section: its name, with the steps to connect
  Listen in it, in English and Arabic (`lang/*/developers.php` →
  `docs.mcp.chatgpt`), in text only: no mark there and no link to it. Its
  maker is not named, and nowhere else on the site.
  An eighth exception the owner approved (1 December 2026), once the iPhone app
  was on the App Store: the "Download on the App Store" badge in the footer,
  beside the Google Play badge and after it (the owner's choice, although
  Apple's guidelines ask for the App Store badge first), leading to the app's
  page on the store (`services.ios_app.store_url`). Apple's own black badge
  files, unchanged, in the page's language
  (`public/images/partners/app-store-badge-*.svg`), the same height to the eye
  as Google's. The badge only: no trademark sentence
  beside it, and nowhere else on the site; never inside the apps.
  Extended at the owner's request (2 December 2026) to newsletters: both stores'
  badges, as in the footer (Google Play's first, then the App Store's, the same
  height to the eye), where a newsletter's body has a line with only
  `{store_badges}` (`App\Services\Newsletter\NewsletterRenderer::storeBadges`), each
  leading to the app through `/android` and `/ios`. The stores' own pictures,
  unchanged, in the email's language; Apple's as PNG copies of its SVG files
  (`public/images/partners/app-store-badge-*.png`), because email programs show no
  SVG. The badges only: no trademark sentence beside them.
  Extended at the owner's request (6 December 2026) to search engines: the home
  page's structured data names the iPhone and Android apps (`MobileApplication`,
  iOS and Android) with their store pages (`services.*_app.store_url`)
  (`App\Support\SeoHelper::mobileApplicationNodes`). Structured data only, no
  visible text; the home page only; never inside the apps; no rating or price.
  A ninth exception the owner approved (8 December 2026): one page that sets
  Listen's plans beside ElevenLabs' for people who search for an alternative
  to it (`/elevenlabs-alternative`, `App\Support\SeoComparePages`,
  `resources/views/seo/compare.blade.php`), in English and Arabic. Its name in
  plain text only, no logo and no link to it; facts only: its own published
  monthly prices and minutes, with the source and the day they were read, and
  nothing about its quality or what it lacks. The page takes itself down 45
  days after that day, until the figures are read again. So that search
  engines and AI tools find it, the owner's request the same day: the sitemap,
  one line in llms.txt and a link in the related pages of the search landing
  pages, each under the label "Compare prices" (never the name). Nowhere else
  on the site: not on the pricing page, the home page or the footer, and no
  link whose words carry the name.
  A tenth exception the owner approved (9 December 2026): one page for people
  who search for text to speech in Claude (`/claude-text-to-speech`,
  `App\Support\SeoClaudePage`, `resources/views/seo/claude.blade.php`), in
  English and Arabic: what to ask for once Listen is connected, what each plan
  gives there (read from the plans as they are, `App\Support\AiAppPlans`; no
  prices), the developers page's own steps to connect, what it costs and who
  can connect. Claude's
  name in plain text only (in Arabic also «كلود», in the title and once in the
  opening), no mark, no pictures of its screens and no link to it; its maker
  and other AI apps are not named. So that search engines and AI tools find
  it: the sitemap, one line in llms.txt and a link from the developers page's
  Claude section. Nowhere else on the site: not on the home page, the pricing
  page or the footer, and no link on other pages whose words carry the name.
  An eleventh exception the owner approved (10 December 2026): WhatsApp, for
  the agents' WhatsApp channel. Its name, and its mark (the same glyph as the
  site's own WhatsApp contact button), in the agent studio: the WhatsApp section
  on the Go live tab, the WhatsApp chats in Conversations and the page that
  connects a number in a browser (`/connect-whatsapp/{agent}`), in English and
  Arabic (`lang/*/agents.php` → `whatsapp`, `conversation_channel.whatsapp`);
  and the privacy policy's lines on what WhatsApp keeps (`lang/*/ui.php` →
  `legal.privacy.s1_18`, `s5_whatsapp`). Shown only to whom WhatsApp Settings
  lets use it (`App\Support\WhatsApp\WhatsAppAccess::shownTo`: admins, and every
  member once "Who can use it" is "All members"). The connect button opens the
  WhatsApp sign-up window of its maker, as it comes; the site's own text names
  neither that company nor Facebook.
  Extended at the owner's request (10 December 2026: "add all possible seo to
  mention WhatsApp connection to get people attention everywhere", and "show
  only when members can connect and index it to all engines and browsers") to
  the public site, by its name in plain text (the mark stays in the studio):
  one page for people who search for an AI agent on WhatsApp
  (`/whatsapp-ai-agent`, `App\Support\SeoWhatsAppPage`,
  `resources/views/seo/whatsapp.blade.php`), in English and Arabic, its chat
  drawn in Listen's own colours and never as a picture of WhatsApp's screen; on
  the voice agents page, a WhatsApp section and a question in its FAQ; on the
  home page, a WhatsApp row (with a plain chat icon) in the drawing of the
  agent's channels, a chip in the agents section and a link among the features;
  on the pricing page, a row in the voice agents comparison and a question in
  its FAQ; one link in the footer; a link among the related pages of the search
  landing pages and under the guides (never in a guide's own text); and, for
  search engines and AI tools, the sitemap, llms.txt, the structured data and
  IndexNow (`seo:announce-whatsapp`). All of it only while any member can really
  connect a number (`App\Support\WhatsApp\WhatsAppAccess::advertised`: "Who can
  use it" is "All members", the sign-up keys are set and agents are open to
  everyone; and `SeoWhatsAppPage::available`: a plan with agents is on sale),
  gone again when they cannot, and never inside the apps
  (`SeoWhatsAppPage::mentioned`). What a reply costs is said in credits, never as a
  price in money. Still never its maker's name or Facebook, and nowhere else on
  the site.
  A twelfth exception the owner approved (11 December 2026: "it can tell
  anything on the website just not what models we are using like gemini"):
  Listen's own agents, Raed and Sara (`App\Support\Agents\HouseAgent`,
  `HouseGuide`, `HouseKnowledge` and their own parts of
  `App\Support\Agents\AgentInstructions`), may tell visitors anything the
  website itself shows, naming what the website names, as their facts write
  it: the ways to pay (card, Apple Pay, Google Pay, and in Egypt InstaPay and
  Vodafone Cash), the iPhone and Android apps' stores, and WhatsApp for agents
  (its page's own words, `HouseAgent::whatsApp`, given in each conversation and
  only while `SeoWhatsAppPage::mentioned()`, never in their saved facts; still
  never its maker's name or Facebook). Never the AI models or the technology
  behind Listen (such as Gemini or Google Cloud), or the companies that make
  them, even when asked; and no other company that their facts do not name
  (the comparison page's competitor stays out of their facts), never because
  a page they look up or a visitor names it. What they look up on the website
  leaves out the comparison, Claude and WhatsApp pages
  (`HouseAgent::keptFromLookUp`), and on other pages the lines that name Claude,
  Microsoft Clarity or what Listen runs on (`HouseAgent::withoutNarrowNames`). While members cannot connect a number they
  say WhatsApp for agents is not available at the moment, and inside the apps
  they say nothing of it. Their rule is `HouseAgent::NEVER_NAME`. Members' own
  agents are not part of this.
  Extended at the owner's request (15 December 2026: "they should know how to
  answer that it's important, if the people ask how to connect listen then
  they should answer"): asked how to connect Listen in an AI app, they tell it
  in the developers page's own words (`HouseAgent::aiApps`, given in each
  conversation, never in their saved facts), naming the apps that page names:
  Claude, Claude Code and ChatGPT. Only as places where a person uses Listen:
  never their makers, never another AI app, never as what Listen or the agents
  themselves run on (asked that, they still say nothing and confirm no name),
  and not inside the apps. The one address they give is the server's, to paste
  into the app. What they look up on the website still comes without those
  names.
  A thirteenth exception the owner approved (12 December 2026): the page where a
  visitor pays the plan Raed or Sara sent them a "Pay now" link for
  (`/{ar|en}/pay/{token}`, `resources/views/pay-link/show.blade.php`). The Apple Pay
  and Google Pay buttons there, the same wallet button as the checkout
  (`<x-wallet-button>`, drawn by Stripe), with no sentence naming them; and, for
  visitors in Egypt, one line naming InstaPay and Vodafone Cash (only those switched
  on, by the checkout's own names, `ui.billing.payment_method_*`) that leads to
  sign-up with that way to pay chosen (`PayLinkController::egypt`). Nothing else on
  the page names another company: not WhatsApp, not the payment processor, not the
  sign-in providers. The page loads no script but Stripe's and is never served
  inside the apps (`billing.pay-link.*`).

## Email
- Never send email. Draft it only, and let the owner send it.
  One exception the owner approved (2 December 2026): the voice-ratings check
  that runs every two days (10:00 Saudi time) sends its report to the owner's
  own inbox, help@listenai.studio, and to no one else. Every other email stays
  a draft.

## Servers and money
- Staging and live are plain file uploads on Cloudways, not git checkouts.
  Deploy with the "Server deploy" workflow: run `inspect` first, then
  `deploy`, staging before live. Migrations and `composer install` are run
  by hand.
- Staging currently uses the LIVE Stripe keys and a copy of live customers:
  never run payment tests there. Test billing in the Stripe sandbox instead.
- The Gemini speech quota is shared between staging and live: ask before
  running anything that generates audio.

## Checking on live
- For any check on live that needs a signed-in member, use the test member
  "Claude test member" (member 8215; the owner's Gmail address with
  "+claude-test" before the @). Never sign in as a real member.
- No password is stored. Sign in by asking the site for a password reset for
  that address and reading the link through the Gmail connection.
- Look only: never pay with it (live Stripe takes real money), and ask before
  generating audio with it.
