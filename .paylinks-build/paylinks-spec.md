# Pay links: build spec

Branch `solicode/whatsapp-pay-links`, at origin/main `8f02c658`. Laravel 13, PHP 8.4, Cashier 16.10, stripe-php API `2026-08-26.dahlia`.

This spec turns `paylinks-decisions.md` (binding) and `paylinks-map.json` into exact work. Every file:line was read at `8f02c658`. A line number is a guide: an implementer finds the code by the quoted name first. Vendor lines are in `/home/user/listen/vendor` (the worktree has no `vendor/`).

Every new class follows the repo's style:
- A docblock in plain English that says what the class is for and why.
- Comments that say why, not what.
- `final class` for `App\Support\*`, plain `class` for `App\Services\*`, as their neighbours are.
- Log lines carry ids only. They never carry a token, URL, email or card detail.

## 0. Decisions this spec adds

The owner's decisions in `paylinks-decisions.md` stand. These are the engineering choices on top of them. Report them with the PR.

| # | Decision | Why |
|---|---|---|
| E1 | **The webhook and the sweep are a backstop, not a racer.** The webhook branch checks the payment with Stripe and marks the link `paid` at once. It makes the account only when the paying browser has been quiet for `GRACE_MINUTES = 5` (`touched_at`). The minute sweep does the same. Both find a link by its own Stripe customer (one per link, made by us), never by one stored subscription id, so a paid subscription is found even after the row's id was cleared or replaced (E15). | After 3-D Secure, `invoice.paid` usually lands before the browser's finish POST. The browser's own request is the better place to make the account: it signs the payer in on the spot. Its source, IP and device all come from the visitor. |
| E2 | **One finish path, fed only from the link row.** Everything the account needs is captured on the Pay POST and stored on the row: IP, device id, visits, referral code, locale, gclid, the ChatGPT context and the user agent. `finish()` reads only the row, whoever calls it (browser, webhook or sweep). | The webhook and console have no visitor request. Without this, `ReferralService` would match Stripe's IP, `VisitSources` would record Stripe as the source, and the mail would go out in the wrong language. |
| E3 | **Every pay URL is built from `config('app.url')`**: `{app.url}/{locale}/pay/{token}`, with `{locale}` `ar` or `en`. | `PurchaseFollowUps::checkoutUrl` (app/Services/Billing/PurchaseFollowUps.php:1306-1315) builds its links this way. The tool runs in the agent API, in Meta's webhook and in the console, all outside the localized route group, so `route()` cannot be trusted there. |
| E4 | **No plaintext token is stored anywhere except the encrypted column.** A transcript `links` turn keeps `{network:'pay', pay_link:<id>, label}` with `url:''`. A WhatsApp row keeps `pay_link_id`. Both get the URL back from `pay_links.token_encrypted` when it is needed. | `AgentChats.php:444` writes the URLs into the turn's `text`, `agents/show.blade.php:490` prints that text, and WhatsApp `earlier()` feeds message bodies back to the model. |
| E5 | **The WhatsApp button lives in a new guarded column `whatsapp_messages.pay_link_id`**, not in the `media` JSON. | `media` means "the customer's file" (`WhatsAppMessage.php:68-71`, `said()`). A column of its own is typed, indexed and guarded the same way. |
| E6 | **The saved-card guard also covers `billing.subscribe` without a card**, and the checkout page hides the saved card for these accounts. | An upgrade or a new plan with no `payment_method` charges the saved card (`BillingController.php:1230-1233`, `726-735`). That is the same risk as extra credits. Report this to the owner as an extension of the decision. |
| E7 | **The account's name** is the wallet's name when the wallet gives one, else the part of the email before the `@` (at most 120 characters). | `ui.backend.auth_social_default_name` is literally "Google User". A WhatsApp profile name may belong to whoever forwarded the link. |
| E8 | **The pay page fires no browser conversion** (no gtag and no `purchase_event_code`): it loads no third-party script. Google Ads and ChatGPT Ads are recorded on the server, by `AdsPurchases::recordPaidInvoice` and `ChatGptAdsConversions::recordPaidInvoice`, from the gclid and context captured on the row. | Decision: no third-party scripts except Stripe.js. |
| E9 | **Price shown = price charged, checked twice.** (1) On the Pay POST, the page's quote fingerprint is compared with the server's fresh one (price id, coupon, `base_usd_cents`, charge currency). (2) Before the PaymentIntent is confirmed, the new invoice's `amount_due` is compared with `base_usd_cents` (USD charge only, 1 cent of tolerance). On either mismatch the incomplete subscription is retired (its invoice voided, then cancelled: §3.5 `retire()`) and nothing is charged. | The checkout never compares the two (`subscribe()` takes no amount). A link lives for days. |
| E10 | **The pay page has its own minimal shell.** No `components.page-head`, `components.seo`, `components.header`, `components.footer` or `components.scripts`. | `page-head` adds the landed beacon, Clarity, analytics, the pixel and custom head code (page-head.blade.php:19-28, seo.blade.php:42-46). `scripts` adds the WhatsApp contact widget (scripts.blade.php:1324-1332), which names WhatsApp. The footer carries the store badges. |
| E11 | **Idempotency is keyed on the visitor**, which is `agent_conversations.visitor_hash`, and also on the conversation. On WhatsApp that hash is `sha256('whatsapp:'.thread_id)` (WhatsAppReplies.php:624). **Caps** are per conversation, per visitor, per network address on the website channels (the visitor string is the browser's own choice), and site-wide per day (E18). | WhatsApp conversations close after 15 idle minutes (AgentChats::idleMinutes), so a per-conversation key alone resets. On the website, `visitor_hash` is the sha256 of the address joined to a `visitor` string the browser sends (AgentCallController.php:529-530), so a cap on it alone resets whenever a script changes that string. |
| E12 | **A read-only command `pay-links:check-prices`** compares each sellable plan's Stripe price and coupon with the DB amounts. Run it once on live, by hand, before switching the feature on. | With E9's check, any drift between Stripe and the DB would refuse every pay link for that plan. Better to find drift before launch. |
| E13 | **A kill switch:** `config('listen.pay_links.enabled')`, from `LISTEN_PAY_LINKS`, default **`false`**. When it is off, the tool is not declared and the pay page shows "unavailable". Links already paid still finish. It is switched on on live by hand, with the owner's yes, once the switch-on conditions in §10 Part D are met. | Lets the team stop new links without a deploy. Off by default so that running the migrations by hand never switches the feature on by itself before the checks it needs (prices, Radar rules, the address check). |
| E14 | **Live only, apart from the kill switch.** `PayLinks::enabled()` also needs `LiveServer::allowsCustomerActions()`. `PayLinkCheckout::fromWebhook()`, `sweep()` and `PayLinks::afterClaim()` return at once (with `LiveServer::skipped`) where it is false. The kill switch never stops a paid link from finishing on live; this gate stops everything on staging. Idempotency keys start with a short hash of the app's host. | Staging runs the live Stripe keys on a copy of live's rows (CLAUDE.md, LiveServer.php:7-11). Without this, staging's house agent would hand out links that take real money into an account only staging holds, and a copied row plus a live event would mail and message real customers from staging. `StripeWebhookController` has no LiveServer gate of its own; `StripeWebhookEmailService` gates its emails the same way (:627). |
| E15 | **Every outcome is decided on the PaymentIntent, and nothing paid is ever cancelled.** `succeeded` is paid, `processing` is pending, `requires_action` asks the bank again, only `requires_payment_method` or `canceled` is a decline. `retire()` re-reads the subscription, voids its open invoice first, and cancels only an `incomplete` subscription whose intent is not `succeeded` or `processing`; a void that fails because the invoice is paid means money was taken. A paid link subscription that ends up cancelled, or that the row no longer names, becomes `paid_unclaimed` for the admin's refund list. | Cashier counts `succeeded` and `processing` as success (Payment.php:163-172, HandlesPaymentFailures.php:62-72). A cancel after a status read can still race a 3-D Secure success; voiding first makes Stripe refuse in that case, and the admin list catches what is left. |
| E16 | **The paying browser signs in once, soon, and only into the account as `finish()` made it.** The session nonce signs in only within `SIGN_IN_MINUTES = 60` of the claim, once (`signed_in_at`), while the email is unconfirmed, no Google or Apple sign-in is joined, and the password is still the one `finish()` set (`password_check`). Otherwise the page answers `used`. | A password reset ends only sessions that carry a `user_id` (PasswordResetController.php:105-110); the payer's guest session carries none. Without the limits, the nonce would sign a payer who typed someone else's email into that person's account after they took it over. |
| E17 | **The saved-card guard also holds while the card that would be charged is the pay link's own card**, on top of the decision's "email not yet confirmed". | The confirmation link goes to the typed mailbox and works without signing in (EmailVerificationController.php:28-46), and a Google join sets `email_verified_at` (AuthController.php:364). So the decision's condition alone is lifted by the very person it guards against. Report to the owner: an addition to the decision, not a reversal. |
| E18 | **Card-testing guards that a browser cannot reset.** Every pay-link limiter and counter is keyed on `$request->ip()`, as the `register` limiter is (RateLimitServiceProvider.php:34-37), never on `LocalizedPricingService::clientIp()`, which trusts `CF-Connecting-IP`, `True-Client-IP`, `X-Real-IP` and `X-Forwarded-For` from the request (:975-1006). A site-wide breaker: `SITE_DECLINES_HOUR = 10` pay-link declines in an hour pause pay links for an hour (`unavailable`, the tool not offered) with a `Log::error`. Mint caps per network address and per day site-wide. | This is the site's first card charge that needs no account, and card testing puts the shared Stripe account at risk. Per-link and per-IP limits alone do nothing against rotating addresses. |
| E19 | **Cards never stay with a customer that is not theirs.** One customer per link, as before, but: a declined or abandoned attempt's card is detached when its subscription is retired; when another browser takes over the link, every card on the customer is detached before the new one is attached; after the claim, every card but the paid one is detached; an expired or locked link with no money has its cards detached. | `CashierStripePackGateway::savedCard` falls back to any card on the customer when the default is not a card (:78-81), and nothing in app/ detaches cards. A new customer per takeover was the alternative; it was not taken because the backstop finds a link by its one customer id (E1). |
| E20 | **The first Google or Apple sign-in joined to a pay-link account ends its other sessions.** At the four places that join an existing account by its email (AuthController's Google callback :359-366, `appleAuthenticate` :517-522, `appleWebFinish` :693-698, and `PhoneAuthBridgeService::syncGoogleFirebaseIdentity` :206-230 for the Firebase Google button): when the account was made by a pay link (`PayLinks::madeByPayLink`) and had no Google, Apple or Firebase identity before this join (`google_id`, `apple_id` and `firebase_uid` all blank), rotate `remember_token` and delete its saved sessions (`MemberSessions::endAll`, moved from `PasswordResetController::endSessionsOf`), before signing the joiner in. Its password is not changed. Whether the email was confirmed does not matter. | The payer was signed in with remember-me on an email that may be someone else's. When the mailbox's owner joins with Google, the payer must not share their account. The trigger is not "email unconfirmed": the mailbox's owner can confirm through the link first, with no sign-in (EmailVerificationController.php:28-46), and then join. Only pay-link accounts: the general fix for every account changes sign-in for all members, so it stays an owner point (§11). The password is left alone because only the mailbox owner can have set one: the site has no password change for a signed-in member, only the reset to the mailbox (routes/web.php:541-553, PasswordResetController.php:76). |
| E21 | **A row is claimed only once the plan is really on.** `BillingSyncService::syncUser` catches every Stripe error and returns (:207-237), so the sync never throws. After it, if the active plan is not the link's, the row stays `paid` and `finish()` answers `pending`; after `PLAN_WAIT_MINUTES = 30` from `paid_at` it is claimed with a `Log::error`, and the 15-minute `listen:billing-sync` (routes/console.php:50) takes over. | The checkout answers `billing_plan_not_active_yet` (409) in the same case (BillingController.php:810-818). Claiming early would tell the payer "your plan is active" while they are on Free, and would not sign them in (`PaidMember::is` false). |
| E22 | **The Egypt line ships neutral.** It reads `pay_link.egypt_plain` ("Other ways to pay in Egypt" / «طرق دفع أخرى في مصر») and names no method. It keeps decision 17's link and its preselected method. Naming InstaPay and Vodafone Cash on this page waits for the owner's yes, and then comes as a follow-up change (§7, §11.9). | Decision 17 is Claude's own, not the owner's (paylinks-decisions.md:14-17), and CLAUDE.md's rule ("never mention other companies or products in the site's text or UI") is the owner's. The branch, its screenshots and the PR preview must not show the names before the owner answers. Only the wording of decision 17 is reversed. The line, where it leads and the method it preselects are kept. |

---

## 1. Overview and user flows

### 1.1 What is built

Raed and Sara (house agents only: `$agent->setting('house')`, owned by an admin) get a written-chat tool, `pay_link(plan, cycle, language?)`. It mints a one-time pay link: a 48-character token in the path, valid 7 days.

- **Website chat** (`chat`, `chat_link`): the widget draws it as a filled "Pay now" button.
- **WhatsApp:** it goes out as one interactive `cta_url` message, the agent's words with a "Pay now" button.

The link opens `/{ar|en}/pay/{token}`, Listen's own page:
- the plan, the local price and the current offer, as the checkout computes them;
- an email field, or Apple Pay / Google Pay, which give the email;
- the card boxes and Pay.

Nothing is created when the page opens. Pressing Pay makes one Stripe customer for the link and a `default_incomplete` subscription. The PaymentIntent is confirmed on the server, as Cashier does. Only when Stripe says the subscription is active is the account made:
- through the shared sign-up path, with a random password and `email_verified_at` null;
- the confirmation email goes out;
- `stripe_id` is set, the plan is synced on, and the ledger, ads, saved card and demo history follow;
- the payer is signed in on the spot.

The page then shows "Your account: x@y" with Change (paying session only) and a button into the studio.

### 1.2 Flows

**F1. Website chat, new email, card, no 3-D Secure.**
1. On `/pricing` the visitor writes "I want Pro monthly". The house widget's chat (agent-api) calls `AgentChats::reply`. The model calls `pay_link{plan:'pro', cycle:'monthly', language:'en'}`.
2. `AgentChats::runTool` calls `PayLinks::forAgent`. That mints a row (status `open`), quotes the conversation's country (`agent_conversations.country`, from CF-IPCountry) and returns:
   - `{result:'sent', plan, billing, price, offer?, say, links:[{network:'pay', url, label:'Pay now', pay_link:id}]}`
3. The `links` key is taken off the result before the model reads it. The model says the price and that the button is sent with its reply, never where it sits: the widget draws links above the agent's words (agent-widget.js:1385, :1637), WhatsApp puts the button under them.
4. `reply()` stores a `links` turn without the URL (E4) and returns `links` with the URL. The widget draws the filled button.
5. The tap opens a new tab: GET `/en/pay/{token}`. Nobody is signed in, so the page renders (`state=pay`, no DB write) and sets the device cookie.
6. The visitor types an email and taps Continue: POST `email` returns `{state:'new'}`, and the card boxes open. They type a card and tap "Pay $X".
7. POST `pay` with `{email, payment_method, quote, amount}`:
   - The session nonce binds the link to this browser.
   - The request is captured onto the row.
   - The Stripe customer and subscription are created; the amount is checked (E9).
   - The PaymentIntent is confirmed and is `succeeded` (E15).
   - `finish('browser')` makes the account (with `stripe_id` in the same insert), syncs the plan on and checks it is on (E21), records the ledger and ads, the saved card and the demo history, and marks the row `claimed`.
   - The controller signs the payer in (once, E16) and answers `{ok:true, state:'success', account:{email}, can_change:true, studio_url}`.
8. The page shows the success state.

**F2. WhatsApp, new email.** As F1, except:
- The tool runs in Meta's webhook after-response or the sweep (channel `whatsapp`).
- `WhatsAppReplies::answerOnce` sees a `pay` link and creates one OUT row: `type 'interactive'`, `body` = the words cut to 1024 characters, `pay_link_id` set.
- `send()` calls `WhatsAppCloud::sendCtaUrl`, with the button "Pay now" or "ادفع الآن" in the link's language.
- The tap opens the phone's browser or WhatsApp's in-app browser. The app's deep links do not claim `/pay` (AppShellController.php:423-442).
- After payment, if the thread's 24-hour window is open, the thread gets one short `sent_by='listen'` text: "Your payment went through and your Listen plan is active." It carries no email and no price.

**F3. Email that already has an account.**
1. POST `email` returns `{state:'existing'}`. The lookup is `PayLinkCheckout::accountFor($email)`: case-insensitive on any database (§3.5 "Has an account").
2. The page shows "This email already has a Listen account" and a "Sign in to continue" form button.
3. POST `sign-in` sets `session('url.intended') = route('billing.page', ['plan'=>slug, 'billing_cycle'=>cycle])`. It then redirects to `route('login')` with the email prefilled (`->withInput(['email'=>…])`, the PasswordResetController pattern). It also stamps `handed_over_at`.
4. After a password, Google or Apple sign-in, `landingAfterSignIn` (AuthController.php:82-95) pulls `url.intended`. The normal checkout runs unchanged:
   - a member with a plan gets the normal plan change (pay the difference);
   - a lower plan is scheduled;
   - the same plan is refused;
   - never a second subscription.

The Pay POST runs the same check again, under the email lock. A race, or a wallet email that belongs to an account, gets the same `existing` answer. The wallet's PaymentMethod is never attached.

**F4. Signed-in visitor opens a link.**
- GET with `auth()->check()` redirects 302 to `billing.page?plan=&billing_cycle=`.
- One exception: the link is `claimed` and this session is the payer's. The success state is shown instead (F1 step 8 on a reload).
- No second account is ever made while someone is signed in.

**F5. Egypt.**
- When `countryContext.country_code === 'EG'` and `LocalizedPricingService::enabledManualMethods('EG')` is not empty, the page shows one line below the card: `pay_link.egypt_plain` ("Other ways to pay in Egypt" / «طرق دفع أخرى في مصر»). It names no method (E22).
- The line links to `route('register', ['plan'=>slug, 'billing_cycle'=>cycle, 'payment_method'=>first enabled method])`.
- `AuthController::rememberChosenPlan` is extended to carry `payment_method` (`instapay|vodafone_cash` only) into `url.intended`. `billing.blade.php:1082` already preselects it.
- Signed-in visitors never see the page (F4).

**F6. Declined card.**
- A decline is an intent in `requires_payment_method` or `canceled`, nothing else (E15).
- `pay` returns 422 `{ok:false, decline:kind, message}`, with the kind from `CardDecline::ofIntent` and the message from `ui.billing.decline_{kind}`.
- The incomplete subscription is retired at once (`retire()`: its invoice voided, then it is cancelled, then the declined card is detached, E19). The row stays `paying`, `declines` goes up by one, and `touched_at` is set.
- The page keeps the email and offers "Use another card".
- At `declines >= 3` the row becomes `locked` (reason `declines`) and the page shows the locked state.
- An address (`$request->ip()`) with 5 declines in 24 hours across all links gets 429 on `pay` (card-testing guard).
- 10 pay-link declines site-wide in an hour pause every pay link for an hour (E18).

**F7. 3-D Secure.**
1. `pay` returns 402 `{requires_action:true, client_secret}`.
2. The page runs `stripe.confirmCardPayment(client_secret, {payment_method})`. It then always POSTs `finish`, whatever the outcome: the server decides.
3. `finish` decides on the PaymentIntent (E15) and answers one of:
   - `success`;
   - `declined` (the intent went back to `requires_payment_method` or was `canceled`: the subscription is retired and the decline counted, inside `finish()`'s lock);
   - `requires_action` (402, with the `client_secret`): the bank check was not completed (the window was closed, or `confirmCardPayment` failed on the network). Nothing was charged. The page says so and offers "Confirm with your bank" again, which re-runs `confirmCardPayment` and then `finish`;
   - `pending` (202): the intent `succeeded` or is `processing`, and the plan is not on yet.
4. On `pending` the page polls `finish` every 2 seconds, up to 5 times, then every 5 seconds up to 2 minutes. While it does, it shows "Your payment went through. We are finishing your account…". It shows those words only on `pending`, which now means the money was taken or is on its way.
5. If `invoice.paid` arrived first, the webhook only marked the row `paid` (E1). The browser's `finish` makes the account and signs in.

**F8. Tab closed after paying.**
1. The webhook marks the row `paid`. Once `touched_at` is more than 5 minutes old, the webhook (on a later event) or the minute sweep calls `finish('sweep'|'webhook')`.
2. The account is made from the row's capture (E2):
   - `MemberSource` is written at once from the captured visits;
   - the referral is bound with the captured code, IP and device;
   - the mail goes out in the captured locale.
3. Nobody is signed in.
4. If the payer reopens the link in the same browser (the session nonce matches) **within 60 minutes of the claim**, and the account is still as `finish()` made it (E16), the page shows the success state, signs them in once (only while nobody is signed in) and offers Change.
5. After that window, after that one sign-in, or once the account was taken over (a password reset, a Google or Apple join, a confirmed email), the payer's browser sees `used` too, with the sign-in button. No email is shown.
6. Any other browser sees `used`: "This link was already used. Sign in." No email is shown.

**F9. Link expired, used or forwarded.**
- **Expired** (more than 7 days, not paid): the `expired` state links to `/pricing`. Paying is refused (410). A row that is already `paying` or `paid` still finishes.
- **Used** (`claimed` or `paid_unclaimed`) and not the payer's session: the `used` state, with no email.
- **Forwarded while unpaid:** the person who received it can pay. That is allowed: the account takes the email they type. While another browser holds the link (status `paying` and its last pay or finish, `touched_at`, less than 30 minutes ago), `pay` answers 409 `busy`. The window is measured from `touched_at`, which every pay and finish of the holding browser refreshes, so a payer still retrying or polling is never taken over. After 30 minutes of quiet the new browser takes over, **before anything is written to the row**:
  - the stale incomplete subscription is retired (`retire()`: void first, so a 3-D Secure that completed meanwhile makes Stripe refuse);
  - every card on the link's customer is detached (E19);
  - then a new nonce, and the customer's email and name are updated.

  If the stale subscription turns out to be paid (live, or its void refused because the invoice is paid), nothing of the row is touched: the link finishes for the first payer and the new browser gets `used`.
- **Opening is harmless:** GET writes nothing to the DB and creates nothing at Stripe (at most a read of a plan's Stripe price, cached 12 hours by the checkout's own code), so WhatsApp and Meta link previews and the browser's prefetch create nothing.

**F10. Offer or price changed.**
- The page always shows today's price, from `CheckoutPlans` (the same code as the checkout).
- If the offer changed between page load and Pay, the fingerprint check fails: 409 `{state:'price_changed', quote:{…new…}, message}`. The page updates the plan box, the Pay button and the wallet amount. Nothing was charged.
- If Stripe's invoice disagrees with the DB (E9 check 2): the subscription is retired, the answer is 409 `{state:'price_unconfirmed'}` and an error is logged (`pay_link_id`, `plan`, `amount_due`, `expected`).
- If the plan stops being sold (inactive, no price id) or the kill switch is off: the `unavailable` state.

**F11. Paid but no account can be made.** Examples: someone registered the same address between Pay and finish; a link subscription was paid but then cancelled; the paid subscription is for another plan; creating the account failed on 3 backstop tries over at least 30 minutes. A row whose account already exists never lands here because of a failure (§3.5 finish step 6).
- The row becomes `paid_unclaimed` (reason `email_taken` | `create_failed` | `paid_after_cancel` | `mismatch`) and `Log::error('Pay link paid but no account could be made.', ['pay_link'=>id, 'reason'=>…])` is written.
- Its subscription stays live in Stripe until the team acts, so it would renew: a renewal on such a row is logged (`Log::error`) and counted (`renewals`), and the admin list shows the subscription's Stripe status and next renewal (§10 Part A). Whether to set `cancel_at_period_end` by itself is an owner point (§11): the decision says nothing automatic.
- The payment is never attached to an existing account.
- The payer's session sees `unclaimed`: "Your payment went through, but we could not add the plan to an account for this email. Our team will refund you within a few days."
- Admin → Billing → Pay links lists the row under "Needs the team" for a manual refund and cancel in Stripe.

**F12. Inside the apps.**
- The routes are named `billing.pay-link.*`.
- In the apps, `InApp::sellsRoute` and `paysRoute` (InApp.php:185-188, 243-253) send a GET to the plan page (iPhone) or to the phone's browser (Android `buysOnWeb`), and refuse a POST with 403.
- The tool is never declared when `$inApp` or `reservation['app']` is set (AgentChats.php:417).

---

## 2. Data

### 2.1 Migration `database/migrations/2026_12_28_090000_create_pay_links_table.php` (new)

The docblock says: "A pay link Listen's own agent sends (App\Services\Billing\PayLinks): one plan, paid for without an account, the account made once the payment succeeds."

The migration starts with `if (Schema::hasTable('pay_links')) return;` and `down()` drops the table.

```php
Schema::create('pay_links', function (Blueprint $table): void {
    $table->id();
    // The token is in the link's path; only its hash finds the row.
    $table->char('token_hash', 64)->unique();
    // The same token, encrypted (Crypt::encryptString): a reply sent again, or a WhatsApp
    // button sent again, gets the same address back. Never written anywhere in clear.
    $table->text('token_encrypted');
    $table->foreignId('plan_id')->nullable()->constrained('plans')->nullOnDelete();
    $table->string('plan_slug', 60);
    $table->string('billing_cycle', 10);          // monthly | yearly
    $table->string('locale', 5)->default('ar');   // the link's language (ar | en)
    $table->string('channel', 16);                // chat | chat_link | whatsapp
    $table->unsignedBigInteger('agent_id')->nullable();
    $table->unsignedBigInteger('agent_conversation_id')->nullable();
    $table->unsignedBigInteger('whatsapp_thread_id')->nullable();
    $table->char('visitor_hash', 64)->nullable(); // agent_conversations.visitor_hash
    $table->string('country', 2)->nullable();     // the conversation's, for the agent's quote
    $table->json('quoted')->nullable();           // what the agent was told: amount_formatted, currency, base_usd_cents, coupon, at
    // open | paying | paid | claimed | paid_unclaimed | expired | locked
    $table->string('status', 20)->default('open');
    // why: expired | declines | attempts | email_taken | create_failed | paid_after_cancel | mismatch | two_subscriptions
    $table->string('reason', 40)->nullable();
    $table->string('email', 255)->nullable();     // typed or from the wallet, set on Pay
    $table->string('name', 120)->nullable();      // the wallet's name, if any
    $table->char('session_hash', 64)->nullable(); // sha256 of the paying session's nonce
    $table->timestamp('bound_at')->nullable();    // when this session took the link (shown in the admin; the busy window uses touched_at)
    $table->string('stripe_customer_id', 80)->nullable();
    $table->string('stripe_subscription_id', 80)->nullable();
    $table->string('stripe_payment_method_id', 80)->nullable();
    $table->unsignedInteger('amount_cents')->nullable(); // base_usd_cents shown and charged
    $table->string('currency', 3)->nullable();           // charge currency (USD)
    $table->unsignedSmallInteger('attempts')->default(0);
    $table->unsignedSmallInteger('declines')->default(0);
    $table->unsignedSmallInteger('email_checks')->default(0);
    $table->unsignedTinyInteger('email_changes')->default(0);
    // ip, device, referral, visits, gclid(+at), chatgpt, user_agent: what the account needs (E2).
    $table->text('capture')->nullable();          // cast encrypted:array
    $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
    $table->boolean('created_account')->default(false);
    // sha256 of users.password as finish() set it (E16): the payer's one sign-in is refused once it changed.
    $table->char('password_check', 64)->nullable();
    $table->string('claimed_via', 10)->nullable(); // browser | webhook | sweep
    $table->timestamp('touched_at')->nullable();   // the paying browser's last pay/finish
    $table->timestamp('paid_at')->nullable();
    $table->timestamp('claimed_at')->nullable();
    $table->timestamp('signed_in_at')->nullable(); // the payer's one sign-in by the session nonce (E16)
    $table->timestamp('handed_over_at')->nullable();
    $table->unsignedSmallInteger('renewals')->default(0); // renewals Stripe charged while paid_unclaimed
    $table->timestamp('expires_at');
    $table->timestamps();

    $table->index(['status', 'expires_at']);
    $table->index(['status', 'touched_at']);
    $table->index('stripe_customer_id');
    $table->index('stripe_subscription_id');
    $table->index(['visitor_hash', 'plan_slug', 'billing_cycle']);
    $table->index('agent_conversation_id');
    $table->index('user_id');
    $table->index('created_at');
});
```

### 2.2 Migration `database/migrations/2026_12_28_090100_add_pay_link_to_whatsapp_messages.php` (new)

- Guard: `if (! Schema::hasTable('whatsapp_messages') || Schema::hasColumn('whatsapp_messages', 'pay_link_id')) return;`
- Adds `$table->unsignedBigInteger('pay_link_id')->nullable()->index();`, with no `after()`. `media` is added by its own hand-run migration (2026_12_27_090000_add_media_to_whatsapp_messages.php:20-22), so `->after('media')` would fail on a server where that one was not run, and SQLite in the tests ignores `after()`, so the suite could not catch it. There is no foreign key: a link deleted later only loses the button, and SQLite alters stay simple.
- `down()` drops the column if it exists.

### 2.3 Model `app/Models/PayLink.php` (new)

```php
class PayLink extends Model
{
    public const OPEN = 'open';
    public const PAYING = 'paying';
    public const PAID = 'paid';
    public const CLAIMED = 'claimed';
    public const UNCLAIMED = 'paid_unclaimed';
    public const EXPIRED = 'expired';
    public const LOCKED = 'locked';

    /** Statuses in which Pay may still be pressed (and not expired). */
    public const PAYABLE = [self::OPEN, self::PAYING];

    /** Statuses in which money has been taken. */
    public const MONEY_TAKEN = [self::PAID, self::CLAIMED, self::UNCLAIMED];

    protected $guarded = ['id'];   // rows are written only by PayLinks / PayLinkCheckout

    protected $hidden = ['token_hash', 'token_encrypted', 'capture', 'session_hash', 'password_check'];

    protected $casts = [
        'quoted' => 'array',
        'capture' => 'encrypted:array',
        'created_account' => 'boolean',
        'bound_at' => 'datetime', 'touched_at' => 'datetime', 'paid_at' => 'datetime',
        'claimed_at' => 'datetime', 'signed_in_at' => 'datetime', 'handed_over_at' => 'datetime', 'expires_at' => 'datetime',
    ];

    /** The table is there (its migration was run): until then no link is made and the tool is not offered. */
    public static function ready(): bool
    {
        return once(fn (): bool => (bool) rescue(fn () => Schema::hasTable('pay_links'), false, false));
    }

    public static function findByToken(string $token): ?self;   // where token_hash = hash('sha256', $token); '' and malformed tokens return null
    public function token(): ?string;                         // rescue(Crypt::decryptString(token_encrypted)) or null
    /** {app.url}/{ar|en}/pay/{token} (E3); null when the token cannot be read. */
    public function url(?string $locale = null): ?string;
    public function payable(): bool;                          // in PAYABLE && expires_at->isFuture()
    public function plan(): BelongsTo; public function user(): BelongsTo;
    public function conversation(): BelongsTo;                // AgentConversation, agent_conversation_id
}
```

`WhatsAppMessage` (app/Models/WhatsAppMessage.php) gets:
- `pay_link_id` in `$fillable`;
- `public static function keepsPayLink(): bool`, which is `once(rescue(Schema::hasColumn('whatsapp_messages','pay_link_id')))`, the same as `keepsMedia()` at :140-143.

### 2.4 Tokens

- `Str::random(48)` is alphanumeric. The route constraint is `[A-Za-z0-9]{48}`.
- `token_hash = hash('sha256', $token)`, unique. The lookup is by hash only.
- `token_encrypted = Crypt::encryptString($token)` (APP_KEY), read only by `PayLink::url()`.
- The plaintext token appears only in:
  - the HTTP response of the tool's turn (widget JSON), which the widget keeps in its script's memory and in the visitor's own `sessionStorage`, **never in the page's DOM**: the website's "Pay now" is a button with no address (§6.6), because the chat pages are recorded by Clarity and run analytics, the pixel and custom head code;
  - the Graph API request body to Meta;
  - the pay page's own URL.

  It never appears in logs, transcripts (E4), `whatsapp_messages.body`, `member_sources` (no landed beacon) or the admin.
- The URL is built with the link's `locale`. When the agent asks again for the same plan and cycle in another language, `mint()` reuses the row and writes the new `locale` on it while it is still payable, so the website button, the WhatsApp button and the page all follow the customer's latest language. The token does not depend on the language.

### 2.5 Statuses and transitions

```
open ──Pay pressed──▶ paying ──a live link subscription──▶ paid ──account made, plan on──▶ claimed
  │                     │  ▲ decline: intent requires_payment_method | canceled      │
  │                     │  │ (retire: void, cancel, detach card; declines++)          ├─ email taken / no account could be created (3 backstop failures over 30 min) ─▶ paid_unclaimed
  │                     │  └──────────────────────────────┘                          └─ (plan not on after 30 min: claimed anyway, Log::error)
  │                     ├─ declines ≥ 3 or attempts ≥ 6 ─▶ locked
  │                     └─ a link subscription paid then cancelled, or for another plan ─▶ paid_unclaimed
  ├─ expires_at passed, no money, quiet 30 min ─▶ expired   (sweep; a paying row's incomplete sub is retired first)
```

- `paid` is short-lived inside `finish()`. It lasts longer only when the backstop is waiting out its grace, when a step of the finish threw (the page's poll or the sweep tries again), or while the plan is not on yet (E21). Once the account exists, a failure never makes the row `paid_unclaimed`: after `PLAN_WAIT_MINUTES` from `paid_at` it is claimed with a `Log::error` (§3.5 finish step 6).
- `claimed` and `paid_unclaimed` are final. A `claimed` row may still get reason `two_subscriptions` (a second live link subscription was found, §3.5) or `mismatch` (its account's live subscription is for another plan, §3.5 finish step 3): it stays claimed and shows in the admin's "Needs the team" filter. `expired` and `locked` are final unless Stripe later reports money on that link; `finish()` still runs then.
- Nothing paid is ever cancelled by the site (E15): `retire()` refuses an intent that `succeeded` or is `processing`, and voids before it cancels.

### 2.6 Who writes each column

| Column(s) | Written by |
|---|---|
| token_*, plan_*, billing_cycle, locale, channel, agent_id, agent_conversation_id, whatsapp_thread_id, visitor_hash, country, quoted, expires_at, status=open; locale again on a reuse | `PayLinks::mint` |
| email_checks | `PayLinkCheckout::checkEmail` |
| handed_over_at | `PayLinkCheckout::handOver` |
| email, name, session_hash, bound_at, stripe_customer_id, stripe_subscription_id, stripe_payment_method_id, amount_cents, currency, attempts, declines, capture, touched_at, status=paying/locked, reason | `PayLinkCheckout::pay` |
| touched_at | `PayLinkCheckout::finishFromBrowser` |
| paid_at, status=paid/claimed/paid_unclaimed/locked, user_id, created_account, password_check, claimed_via, claimed_at, reason, declines, stripe_subscription_id (set to the live one, or compare-and-cleared on a decline), `capture.create_failures` and `capture.create_failed_at` (a backstop's failed create, finish step 6) | `PayLinkCheckout::finish` |
| signed_in_at | `PayLinkController::answer` (through `PayLinkCheckout::markSignedIn`) |
| status=paid (no account yet); renewals and reason on an unclaimed or claimed row | `PayLinkCheckout::fromWebhook` (through `finish` for the first) |
| status=expired, reason=expired; stripe_subscription_id cleared after a retire | `PayLinkCheckout::sweep` |
| email, email_changes, password_check | `PayLinkCheckout::changeEmail` |

### 2.7 Config (`config/listen.php`, edit)

```php
'pay_links' => [
    // Listen's own agents send "Pay now" links (App\Services\Billing\PayLinks). Off: the tool is
    // not offered and open links show "unavailable"; a link already paid still finishes. Off until
    // it is switched on by hand on live (E13); never on a server that may not act on customers (E14).
    'enabled' => (bool) env('LISTEN_PAY_LINKS', false),
],
```

The tests switch it on in `setUp` (`config(['listen.pay_links.enabled' => true])`); `LiveServer::allowsCustomerActions()` is already true in unit tests (LiveServer.php:22-24).

The limits are constants on `PayLinks` and `PayLinkCheckout`, as on `AgentChats` and `AgentCalls`.

---

## 3. Services and classes

### 3.1 `App\Services\Billing\CheckoutPlans` (new, extracted from BillingController)

This is a move, not a rewrite. The method bodies move unchanged out of `BillingController`, so the pay page and the checkout show the same price, offer and terms.

```php
class CheckoutPlans
{
    public function __construct(private readonly LocalizedPricingService $pricing) {}

    /** Stripe keys set (BillingController::isStripeReady, :2603). */
    public static function stripeReady(): bool;

    /** Was BillingController::resolveStripePriceId (:2864-2883), unchanged. */
    public function priceId(string $planSlug, string $cycle): string;

    /** Was resolveCheckoutCouponId (:2378-2387), unchanged: the offer coupon, monthly only. */
    public function couponId(Plan $plan, string $billingCycle): ?string;

    /** Was resolveCheckoutPlans (:2183-2290), with resolvePriceMeta (:2298-2343),
     *  checkoutDiscountTerms (:2356-2372) and fetchStripePrice + $priceMeta (:2389-2440) moved as private methods. */
    public function plans(bool $stripeReady, array $countryContext, array $withoutOffer = []): array;

    /** One entry of plans() by slug, or null when it is not sold (inactive, free, no price id). */
    public function plan(string $slug, array $countryContext): ?array;
}
```

`BillingController` (edit):
- Inject `CheckoutPlans $checkoutPlans` in the constructor.
- Keep the private methods `resolveStripePriceId`, `resolveCheckoutCouponId` and `resolveCheckoutPlans` as one-line delegations. Reason: `tests/Feature/DiscountTermsTest.php:151` reflects on `resolveCheckoutCouponId`, and `:1764` and `:1795` call them.
- Delete the moved `resolvePriceMeta`, `checkoutDiscountTerms`, `fetchStripePrice` and `$priceMeta`. No other caller uses them (grep at 8f02c658).

### 3.2 `LocalizedPricingService::contextForCountry(?string $countryCode): array` (edit, app/Services/LocalizedPricingService.php)

Public. This is the agent's quote for a conversation's country, without a request:
- `pricing_forced_country_code` first, as `resolveCountryContext` does at :175-178;
- otherwise `buildContext(normalizeCountryCode($code) ?? fallback, 'conversation', $code === null)`.

It reuses the private `buildContext` (:619-631) and `normalizeCountryCode` (:667).

### 3.3 Auth extraction: one sign-up path and one sign-in tail

**`App\Support\Auth\DeviceCookie`** (new, final). Moved from `AuthController`.

```php
final class DeviceCookie
{
    public const NAME = 'listen_demo_device';                       // was AuthController::DEVICE_COOKIE (:31)
    public static function idFrom(Request $request): ?string;        // was deviceIdFromRequest (:834-843)
    public static function attach(Request $request, $response);      // was attachDeviceCookie (:850-873), same cookie options
}
```

**`App\Support\Auth\SignUpContext`** (new, final readonly). This is what a new account is made from. It is either the visitor's own request (`register`, or the pay page's finish), or what the pay link captured on that visitor's request (the webhook and the sweep, E2).

```php
final readonly class SignUpContext
{
    public function __construct(
        public ?string $ip, public ?string $deviceId, public ?string $referralCode,
        public string $locale, public ?array $visits, public bool $fromVisitor, public ?Request $request = null,
    ) {}
    public static function fromRequest(Request $request, string $locale): self;   // ip(), DeviceCookie::idFrom, cookie(CaptureReferralVisit::COOKIE_NAME), visits=null (the User::created hook reads them), fromVisitor=true
    public static function fromCapture(array $capture, string $locale, bool $fromVisitor = false): self;   // visits=capture['visits']; fromVisitor true only when the paying browser's own request runs it (the referral cookie is then let go)
    /** For ReferralService, which reads ip(), the device cookie and the session: the real request, or one built from the capture
     *  (Request::create('/', 'POST', [], [DeviceCookie::NAME => device, CaptureReferralVisit::COOKIE_NAME => code], [], ['REMOTE_ADDR' => ip])): no session, so its fallback matches by device then IP, the visitor's (ReferralService.php:309-345). */
    public function request(): Request;
}
```

**`App\Services\Auth\MemberSignUp`** (new). This is what every new email account gets. It was `AuthController::register` lines 226-239 plus `bindReferralFromRequest` (:52-75).

```php
class MemberSignUp
{
    public function __construct(PlanAccessService, ReferralService, EmailVerificationMailer) {}

    /**
     * Makes the account (User::create, so User::created's hooks run: the free plan,
     * VisitSources::recordSignUp, VoiceShares), gives it the free plan (attachFreePlanIfMissing),
     * binds its referral, and, when $context->visits is set (a pay link), saves its
     * MemberSource at once: the deferred one from this request then sees it and is skipped
     * (VisitSources.php:103-106), so Stripe's request or the console is never kept as the source.
     *
     * @param  array{name: string, email: string, password: string}  $attributes  password already hashed
     * @param  ?string  $stripeId  a pay link's own Stripe customer, written in the same INSERT (not fillable: forceFill)
     * @param  ?\Closure(User): void  $then  run in the same transaction as the INSERT (the pay link writes its user_id there)
     */
    public function create(array $attributes, SignUpContext $context, ?string $stripeId = null, ?\Closure $then = null): User;

    /** The confirmation link, in the page's language: after the response on a request, at once in the console. */
    public function sendConfirmation(User $user, string $locale, bool $now = false): void;  // sendAfterResponse() or send()
}
```

Rules inside `create`:
- **Order.** `DB::transaction` holds only the INSERT and `$then`: `$user = new User($attrs)`, `forceFill(['stripe_id' => $stripeId])` when given, `save()` (User::created's hooks run here), then `$then($user)`. The referral, the free plan check and the MemberSource come after the transaction, so a failure there can never leave a user that the pay link does not know (§3.5 finish step 6). `register()` passes neither argument and behaves as before.
- **Payload.** `registration_ip`, `registration_device_id` and `last_seen_device_id` come from the context, as `register` did (:226-234).
- **Referral.** This is the same try/catch as `bindReferralFromRequest`. The code comes from `$context->referralCode`, and the request passed is `$context->request()`. `Cookie::queue(Cookie::forget(...))` runs only when `$context->fromVisitor`.
- **MemberSource.** Saved only when `$context->visits !== null || ! $context->fromVisitor`, and `MemberSource::ready()` holds and no row exists:

  ```php
  MemberSource::fromVisits($user->id, $context->visits, null)->save();
  ```

  The pay link always takes this branch (see `PayLinks::capture`).

**`App\Services\Auth\MemberSignIn`** (new). The sign-in tail of `register()` (:241-258), in the same order, so `register()` behaves exactly as before.

```php
class MemberSignIn
{
    /** Auth::login($user, true); stampLoginIp; session regenerate; refresh; MultiAccountEnforcementService::enforceAfterAuth;
     *  when blocked: logout, invalidate, regenerateToken, false. True when signed in. */
    public function complete(Request $request, User $user): bool;

    /** Was AuthController::stampLoginIp (:799-832), moved unchanged (uses DeviceCookie::idFrom). */
    public function stampLoginIp(User $user, Request $request): void;
}
```

`AuthController` (edit):
- `register()` becomes: validate (unchanged), `MemberSignUp::create(['name','email','password'=>Hash::make], SignUpContext::fromRequest($request, app()->getLocale()))`, `MemberSignIn::complete()`. When that returns false, redirect to login with `blocked_notice`, as today (:248-257). Then `sendConfirmation(..., app()->getLocale())`, `landingAfterSignIn`, `DeviceCookie::attach`.
- `stampLoginIp` callers in `login`, `google` and `apple` call `MemberSignIn::stampLoginIp`.
- `deviceIdFromRequest` and `attachDeviceCookie` callers call `DeviceCookie`.
- The private copies are removed.

These existing tests must stay green unchanged. They prove the extraction kept behaviour:
- `tests/Feature/SignupKeepsChosenPlanTest.php`
- `EmailVerificationLinkTest.php`
- `ReferralProgramTest.php`
- `MemberSourcesTest.php`
- `MultiAccountEnforcementTest.php`
- `BlockEvasionTest.php`
- `DisposableEmailSignupTest.php`
- `SignInLandingTest.php`
- `SessionPersistenceTest.php`
- `LinkedAccountCorrectnessAuditTest.php`
- `IpLinkedDemoAbusePreventionTest.php`

`AuthController::rememberChosenPlan` (:191-210, edit): when `payment_method` is `instapay` or `vodafone_cash`, add it to the `billing.page` parameters (F5).

### 3.4 `App\Services\Billing\PayLinks` (new): links, quotes, the agent's tool and guards

```php
class PayLinks
{
    public const DAYS = 7;                 // a link's life
    public const PER_CONVERSATION = 3;     // distinct links one conversation may mint
    public const PER_VISITOR_DAY = 6;      // distinct links one visitor (website visitor or WhatsApp thread) may mint a day
    public const PER_NETWORK_DAY = 12;     // distinct links one network address may mint a day (website channels, E18)
    public const PER_SITE_DAY = 300;       // links minted a day site-wide; above it the tool answers unavailable (E18)
    public const NETWORK = 'pay';          // the links item's network: the widget draws it as a button

    public function __construct(CheckoutPlans $plans, LocalizedPricingService $pricing) {}

    /**
     * The kill switch, a server that may act on customers (E14), not paused by the site-wide
     * decline breaker (E18), the table and Stripe's keys.
     */
    public function enabled(): bool;
    // config('listen.pay_links.enabled') && LiveServer::allowsCustomerActions()
    //   && ! Cache::has(PayLinkCheckout::PAUSED_KEY) && PayLink::ready() && CheckoutPlans::stripeReady()

    /**
     * Whether this written chat is given the pay_link tool: Listen's own agent owned by an
     * admin, a written channel, never inside the apps (this message's flag or the
     * conversation's), and on WhatsApp only once whatsapp_messages.pay_link_id exists.
     */
    public function offeredIn(Agent $agent, AgentConversation $conversation, bool $inApp): bool;
    // = enabled() && $agent->setting('house') && (bool) $agent->user?->is_admin
    //   && in_array($conversation->channel, AgentChats::CHANNELS, true)
    //   && ! $inApp && empty($conversation->reservation['app'])
    //   && ($conversation->channel !== AgentChats::WHATSAPP || WhatsAppMessage::keepsPayLink())
    //   && $this->sellable() !== []

    /** Plans sold here: slug => ['plan' => Plan, 'cycles' => ['monthly'?, 'yearly'?]] (a cycle only with its price id). */
    public function sellable(): array;

    /** The tool's declaration (Gemini functionDeclarations form, as LiveSession::tools), or null when nothing is sold. */
    public function declaration(): ?array;

    /**
     * The tool, run from AgentChats only (§6). Returns what the model hears, with `links` for the chat.
     * $network is sha256 of the visitor's $request->ip() on the website channels (passed from
     * AgentCallController::chatMessage through AgentChats::reply's context), '' on WhatsApp.
     */
    public function forAgent(AgentConversation $conversation, array $args, string $network = ''): array;

    /**
     * The price a plan is paid at here, as the checkout works it out (CheckoutPlans::plan), with a
     * fingerprint the Pay POST must send back unchanged (E9). Null when the plan or cycle is not sold.
     *
     * @return array{plan_slug, plan_name, cycle, price_id, coupon_id: ?string, base_usd_cents: int,
     *   amount_formatted, currency, charge_currency, is_converted: bool, base_usd_formatted,
     *   offer: ?string, fingerprint: string}|null
     */
    public function quote(string $slug, string $cycle, array $countryContext, string $locale): ?array;
    // Runs CheckoutPlans under $locale and puts the app's locale back after:
    //   $prev = app()->getLocale(); app()->setLocale($locale); try { ... } finally { app()->setLocale($prev); }
    // CheckoutPlans::plans() reads app()->getLocale() (was BillingController.php:2185) and its offer
    // sentence calls __() with no locale (:2366). The tool runs in agent-api (no localize middleware),
    // in Meta's webhook and in the console, where the locale is the default 'en'.
    // fingerprint = sha1(json_encode([price_id, coupon_id, base_usd_cents, charge_currency])) (no locale in it)
    // offer = (monthly && has_discount) ? discount_terms['monthly'] : null

    /** The links item for a chat: ['network' => 'pay', 'url' => ..., 'label' => __('pay_link.button', [], $locale), 'pay_link' => id]. */
    public function item(PayLink $link, string $locale): ?array;

    /** For the transcript: pay items keep id, label and network, with url '' (E4); other links unchanged. */
    public static function forTranscript(array $links): array;

    /** A reply given again (AgentChats::reply's `again`): each pay item gets its address back, or is left out when its link can no longer be paid. */
    public static function withUrls(array $links): array;

    /** The transcript's line for a links turn: the URLs of other links, "Pay now · {plan}, {cycle}" for a pay item. */
    public static function transcriptText(array $links): string;

    /** Stripe metadata on the link's customer and subscription. */
    public static function metadata(PayLink $link): array;
    // ['listen_purpose' => 'pay_link', 'listen_pay_link_id' => (string) id, 'listen_plan_slug' => slug, 'listen_billing_cycle' => cycle]

    /** What the account will need, read from the paying visitor's request (E2). */
    public function capture(Request $request, PayLink $link): array;
    // ip => $request->ip()   (as register's registration_ip, AuthController.php:231, and every limiter; E18)
    // device => DeviceCookie::idFrom($request), referral => cookie(CaptureReferralVisit::COOKIE_NAME),
    // user_agent => mb_substr(UA, 0, 512),
    // visits => CaptureAdClickId::mayTrack($request) ? self::visitsWithLink(VisitSources::read($request), $link) : null,
    // gclid => CaptureAdClickId::fromRequest($request), gclid_at => now (when gclid),
    // chatgpt => ChatGptAdsConversions::context($request, ['plan_id' => slug.'_'.cycle, 'event_id' => null,
    //     'source_url' => url('/'.$link->locale.'/pay')])
    //   The $extra source_url overrides the Referer-based one (array_merge, ChatGptAdsConversions.php:108-115):
    //   the Pay POST's Referer is the page itself, and if the page's Referrer-Policy ever falls back to the
    //   site default (strict-origin-when-cross-origin, SecurityHeaders.php:29) it would carry the token into
    //   users.chatgpt_ads_context and the ads API.

    /** This account was made by a pay link: the PM id of that link's card, or null (once() per user id). */
    public static function payLinkCard(?User $user): ?string;
    // $user && PayLink::ready() ? PayLink::where('user_id', $user->id)->where('created_account', true)->value('stripe_payment_method_id') : null

    public static function madeByPayLink(?User $user): bool;   // payLinkCard() !== null, or a created_account row exists

    /**
     * Whether this member must enter a card again before a saved-card charge (E6, E17). Only for an
     * account a pay link made, and then while either holds:
     * - its email is not yet confirmed (the decision); or
     * - the card that would be charged ($cardId) is still the pay link's own card (E17): the mailbox's
     *   owner can confirm the email, or join with Google, without the payer. It lifts once the member
     *   makes another card the default (billing's card update, a checkout or extra credits with a new
     *   card saved). An unknown $cardId (null) counts as the link's card.
     */
    public static function needsCardAgain(?User $user, ?string $cardId): bool;
    // madeByPayLink($user) && (! EmailVerification::isVerified($user) || $cardId === null || $cardId === payLinkCard($user))

    /** After a link's account is made: Part C sends the WhatsApp confirmation here (§6.8). */
    public function afterClaim(PayLink $link): void;

    /** The button's words in a language: __('pay_link.button', [], $locale), at most 20 characters (§6.7). */
    public static function buttonLabel(string $locale): string;
}
```

`visitsWithLink`: for a WhatsApp link, the WhatsApp tap is the latest touch:
- `l` = `Touch::fromPage(['p' => '/'.$locale.'/pay', 'q' => ['utm_source' => 'whatsapp', 'utm_medium' => 'agent', 'utm_campaign' => 'pay_link']], [])->toArray()`.
- `f` = the cookie's first visit, or that same touch.

`Channels::sort` then reads it as Social → WhatsApp with campaign `pay_link` (Channels.php:218-234, `SOURCE_NAMES['whatsapp']`). A website link keeps the cookie's visits as they are.

**`mint` (private, called by `forAgent`):**
1. Under `Cache::lock('pay-link-mint:'.$conversation->id, 10)`:
2. **Reuse.** If a link exists for the same `visitor_hash` (or the same `agent_conversation_id` when the hash is null), `plan_slug` and `billing_cycle`, still `payable()` → return it (`again => true`). When the requested locale differs from the row's, write the new `locale` on it first (§2.4).
3. **Caps.** Any of these → `['result' => 'enough']`:
   - `PayLink::where('agent_conversation_id', id)->count() >= PER_CONVERSATION`;
   - today's links for the `visitor_hash` `>= PER_VISITOR_DAY`;
   - on the website channels, `$network !== ''` and `Cache::get('pay-link-mint-net:'.$network) >= PER_NETWORK_DAY` (the counter is made with `Cache::add(…, 0, now()->addDay())` and incremented on each create).

   Site-wide: `PayLink::where('created_at', '>=', today())->count() >= PER_SITE_DAY` → `['result' => 'unavailable']`, with one `Log::warning('Pay links: the day\'s limit was reached.')` a day (`Cache::add`).
4. **Create.** `token = Str::random(48)`, `token_hash`, `token_encrypted`, `plan_id`, `plan_slug`, `billing_cycle`, `locale`, `channel`, `agent_id`, `agent_conversation_id`, `whatsapp_thread_id = reservation['whatsapp_thread']`, `visitor_hash`, `country`, `quoted` (the quote's amount_formatted, currency, base_usd_cents, coupon_id and at), `status=open`, `expires_at = now()->addDays(DAYS)`.

**`forAgent($conversation, $args)`** returns exactly one of the following. No key ever holds the URL except `links`, which AgentChats takes off before the model reads the result. No string names a company.

| result | when | `say` |
|---|---|---|
| `sent` | minted or reused | "A \"Pay now\" button for the {Plan} plan, paid {monthly/yearly}, is sent with your reply. In one or two short sentences, in the customer's language: say the price is {price} (on the payment page it shows in their currency, exactly, before they pay), {offer sentence if any}, that the page asks for their email and takes a card or the phone's wallet, and that their Listen account is made once they pay. If they already have a Listen account, the page asks them to sign in first. Never write a link or a web address, and never say where the button sits." |
| `sent` (a signed-in member) | as above, and the conversation carries a signed member identity (`$conversation->caller`, set only for the website chat, AgentCallController.php:556, AgentChats.php:257) | "A \"Pay now\" button for the {Plan} plan, paid {monthly/yearly}, is sent with your reply. In one or two short sentences, in the customer's language: say the price is {price}{, offer}, and that the button opens their own account's checkout for that plan, where a member who changes plan pays only the difference. Never write a link or a web address, and never say where the button sits." (F4: a signed-in visitor who opens the link goes straight to `billing.page`; no account is made.) |
| `unknown_plan` | the slug is not sold, or the cycle has no price | "That plan or billing is not one that can be paid here. Tell them which plans can (from your facts) and ask which they want." |
| `enough` | caps | "The payment buttons are already in this chat above. Tell them to use the one for the plan they want, or ask the team for help, without sending another." |
| `unavailable` | `! enabled()`, no quote, or the site-wide day's limit | "Paying from the chat is not available right now. Send the pricing page with show_links (page pricing) if you can, or tell them to choose the plan on the pricing page." |

`sent` also carries `plan` (the localized name), `billing`, `price` (`amount_formatted`, with "about" before it when `is_converted`), `offer` (`?string`) and `links` (one item).

- **Language.** The link's locale is `args.language` when it is `ar` or `en`; otherwise the agent's own (`$agent->language === 'en' ? 'en' : 'ar'`).
- **Quote.** `quote($slug, $cycle, $pricing->contextForCountry($conversation->country), $locale)`.

### 3.5 `App\Services\Billing\PayLinkCheckout` (new): the payment and the account

```php
class PayLinkCheckout
{
    public const GRACE_MINUTES = 5;        // E1: the paying browser's time to finish before the backstop does
    public const BINDING_MINUTES = 30;     // another browser may take over an unpaid link after this much quiet (touched_at)
    public const SIGN_IN_MINUTES = 60;     // E16: the paying browser's one sign-in, counted from claimed_at
    public const PLAN_WAIT_MINUTES = 30;   // E21: claimed anyway, with Log::error, this long after paid_at
    public const MAX_DECLINES = 3;         // then the link is locked
    public const MAX_ATTEMPTS = 6;         // Pay presses that reach Stripe, then locked
    public const IP_DECLINES_DAY = 5;      // card-testing guard, all links, by $request->ip()
    public const SITE_DECLINES_HOUR = 10;  // E18: the site-wide breaker
    public const PAUSED_KEY = 'pay-links-paused';
    public const MAX_EMAIL_CHECKS = 20;    // per link
    public const MAX_EMAIL_CHANGES = 3;
    public const WEBHOOK_EVENTS = ['invoice.paid', 'invoice.payment_succeeded', 'customer.subscription.created', 'customer.subscription.updated'];

    public function __construct(PayLinks, CheckoutPlans, LocalizedPricingService, MemberSignUp, BillingSyncService,
        PlanAccessService, PaymentLedger, AdsPurchases, ChatGptAdsConversions, SavedPaymentMethodRecorder,
        DemoHistoryImporter) {}

    public function accountFor(string $email): ?User;                         // "Has an account", below
    public function checkEmail(PayLink $link, string $email): array;          // ['status' => new|existing|invalid|too_many|expired|locked|used|unavailable, 'message'?]
    public function handOver(PayLink $link, Request $request, string $email): bool;   // sets url.intended, stamps handed_over_at; false when no such account
    public function pay(PayLink $link, Request $request, array $input, string $sessionHash): array;
    public function finishFromBrowser(PayLink $link, string $sessionHash, ?string $ip): array;
    public function finish(PayLink $link, string $via, ?string $ip = null): array;   // via: browser | webhook | sweep
    public function payerMaySignIn(PayLink $link, User $user): bool;          // E16
    public function markSignedIn(PayLink $link): void;                        // signed_in_at = now()
    public function fromWebhook(object $event): void;
    public function sweep(int $limit = 50): array;                            // ['finished' => n, 'expired' => n, 'retired' => n]
    public function changeEmail(PayLink $link, User $user, string $email, Request $request): array;
}
```

**Email validity** (shared, private `emailProblem(string): ?string`). The email is trimmed. A problem is any of:
- `filter_var(FILTER_VALIDATE_EMAIL)` fails;
- longer than 255;
- `NotDisposableEmail::isDisposable` → `ui.backend.auth_disposable_email`;
- `! EmailVerificationMailer::canReceive`.

**Has an account** (`accountFor`), never `email_key`:

```php
$email = trim($email);
$lower = mb_strtolower($email);
return User::query()->where('email', $email)->first()
    ?? ($lower !== $email ? User::query()->where('email', $lower)->first() : null)
    ?? User::query()->whereRaw('LOWER(email) = ?', [$lower])->first();
```

- `PasswordResetMailer::account` (PasswordResetMailer.php:146-155) is not used. It retries in lowercase only when the typed address has capitals, so a stored `Ali@Example.com` typed as `ali@example.com` is missed wherever `=` is case-sensitive, as on the test suite's SQLite (phpunit.xml:33).
- Live's `utf8mb4_unicode_ci` (config/database.php:56) already ignores case. There the last query runs only for an address with no account; it scans `users`, behind the email limiters. Accepted.
- Used by `checkEmail`, `handOver`, `pay` step 8, `finish` step 6 and `changeEmail` step 3. Locks and comparisons use the lowercased email.

**Idempotency keys.** Every Stripe call that creates something carries `"listen-{$h}-pay-link-{$id}-…"`, with `$h = substr(sha1((string) parse_url(config('app.url'), PHP_URL_HOST)), 0, 8)` (E14). Ids copied from live to staging never send live's keys.

**`linkSubscriptions(PayLink $link): array`** (private). What Stripe holds for this link, read from its own customer (E1, E15). Used by `pay()` step 10, `finish()` step 3 and the sweep.
1. No `stripe_customer_id` → `['state' => 'none']`.
2. Call `subscriptions->all(['customer' => cus, 'status' => 'all', 'limit' => 20, 'expand' => ['data.latest_invoice.payments']])`, as `CashierStripeTrialGateway.php:91-92` lists. Keep only those whose `customer === cus` and whose `metadata.listen_pay_link_id === (string) $link->id`.
3. A subscription's intent is `end(latest_invoice.payments.data)->payment->payment_intent` (Subscription::latestPayment, vendor Subscription.php:1450-1467), retrieved when it is only an id.
4. The answer; the first that matches wins:
   - **`live`**: any in `active`, `trialing`, `past_due` or `unpaid`. `sub` is the oldest of them and `count` how many.
   - **`paid_cancelled`**: any `canceled` or `incomplete_expired` whose latest invoice is `paid`. Once `retire()` is safe this should never happen; it stays so that a race, or a cancel by hand in Stripe, reaches the admin.
   - **`incomplete`**: the newest `incomplete` one, with `pi`, its intent.
   - **`none`**.

**`retire(string $subId): string`** (private). Lets an unpaid attempt go, never a paid one (E15). It returns `retired`, `gone`, `paid`, `pending` (the intent is `processing`) or `failed` (the clean-up could not be done now; nothing was paid).
1. `subscriptions->retrieve($subId, ['expand' => ['latest_invoice.payments']])`, then its intent.
2. `canceled` or `incomplete_expired` → `paid` when its latest invoice is `paid`, else `gone`.
3. Any status but `incomplete` → `paid`. A live subscription is never cancelled here.
4. Intent `succeeded` → `paid`. Intent `processing` → `pending`.
5. Intent `requires_payment_method`, `requires_confirmation`, `requires_action` or `canceled` → go on. Every caller retires only an attempt that was given up:
   - a decline;
   - the same browser pressing Pay again;
   - a takeover after 30 minutes of quiet;
   - a 3-D Secure abandoned for 24 hours;
   - an expired link.

   So `requires_action` is let go too. The void in step 6 closes the race with a bank check that completes now.
6. **Void first.** Call `invoices->voidInvoice` on each `open` invoice of the subscription, as `BillingController::voidOpenInvoices` does (:2129-2144).
   - When a void throws, `invoices->retrieve` that invoice. `paid` → return `paid`: money was taken a moment ago, so nothing is cancelled.
   - Any other failure → `Log::warning` (ids) and return `failed`. Nothing was paid; the sweep's abandoned step tries again, and Stripe expires an `incomplete` subscription by itself after 23 hours.
7. `CancellationLog::siteEnds($subId)`, as :2102 does, once the void went through, so Billing → Cancellations never counts it and the "Subscription canceled" guard knows the site ended it. (Not before the void: a subscription that turned out paid must never be marked as ended by the site.)
8. **Then cancel, only if still needed.** Voiding the first invoice of an `incomplete` subscription moves it to `incomplete_expired` by itself (Stripe, "Subscription invoices: void the first invoice of a subscription"). So re-read the status: still `incomplete` → `subscriptions->cancel($subId)`; `incomplete_expired` or `canceled` → nothing more. A cancel refused because it already ended is fine.
9. Detach the attempt's card: `paymentMethods->detach` on the intent's `payment_method`, `rescue`d (E19).
10. → `retired`.

The two Stripe rules `retire()` leans on are Stripe's documented behaviour, checked with Stripe's documentation on 11 December 2026: an invoice can be voided only while `open` or `uncollectible`, so a paid invoice's void is refused ("How invoicing works: void invoices"); and voiding an `incomplete` subscription's first invoice makes it `incomplete_expired`. The Part D sandbox run sees both happen once.

**Late events from an earlier attempt** can arrive after the account exists:
- `customer.subscription.deleted` for a retired subscription. `CancellationLog::fromStripeEvent` skips it: the site ended it, and its last invoice was never paid (CancellationLog.php:169-176). `StripeWebhookEmailService::handleSubscriptionDeleted` (:447-497) would send the member "Subscription canceled". Add one guard there (Part A):
  ```php
  if (CancellationLog::siteEnded($subscriptionId) && ($subscription->metadata->listen_purpose ?? '') === 'pay_link') { return; }
  ```
- `invoice.payment_failed`: `BillingLifecycleService::handlePaymentFailed` ignores `subscription_create` (:165). `PurchaseFollowUps::paymentFailed` (:879-941) may open a case. `notePurchases` marks it paid and drops its email once the member has a paid plan (:1040-1052). E21 makes sure the plan is on before the row is claimed.
- `payment_intent.payment_failed` / `charge.failed`: `declineReason` only caches a reason for 15 minutes (:948-979).

**`pay()`.** `$input` = `email`, `payment_method` (`pm_…`), `quote` (fingerprint), `amount` (int), `name` (?string), `wallet` (bool). `$ip = $request->ip()`. Steps, in this order:

1. **Can it be paid?**
   - `! $this->links->enabled()` → `unavailable`. This covers the kill switch, the live gate and the site-wide breaker.
   - `$link->status` in `MONEY_TAKEN` → `used`.
   - `LOCKED` → `locked`.
   - `! $link->payable()` → `expired`.
2. **Card-testing guard.** `Cache::get('pay-link-declines-ip:'.hash('sha256', $ip)) >= IP_DECLINES_DAY` → `too_many`. The address is `$request->ip()` (E18).
3. **Email.** `emailProblem()` → `invalid` with its message.
4. **Link lock.** `Cache::lock('pay-link:'.$link->id, 90)->get()`, else `busy`. Then `$link->refresh()` and step 1 again.
5. **Binding.** If `session_hash` is set, `!== $sessionHash`, the status is `PAYING` and `touched_at > now()->subMinutes(BINDING_MINUTES)` → `busy`.
   - The window is measured from `touched_at`, which each pay and finish of the holding browser refreshes, never from `bound_at`.
   - Otherwise `$takeover = filled(session_hash) && session_hash !== $sessionHash`.
6. **Quote (E9 check 1).**
   - `$quote = $this->links->quote(slug, cycle, $this->pricing->resolveCountryContext($request), $link->locale)`. Null → `unavailable`.
   - `$input['quote'] !== $quote['fingerprint'] || (int) $input['amount'] !== $quote['base_usd_cents']` → `price_changed` + `quote`.
7. **Attempts.** `attempts >= MAX_ATTEMPTS` → status `LOCKED`, reason `attempts`, the customer's cards detached → `locked`.
8. **Email lock.** `Cache::lock('pay-link-email:'.sha1(lowercased email), 120)->get()`, else `busy_email`. Inside it:
   - `accountFor($email)` finds an account → `existing`. No Stripe call is made.
   - Another link with the same lowercased email is `PAYING` with `touched_at > now - BINDING_MINUTES`, or is `PAID` → `busy_email`.
9. **Payment method.** `paymentMethods->retrieve(pm)`. A `type` other than `card` → `invalid_card` (`ui.backend.billing_only_cards_supported`). Wallet payment methods are `card`, as in `BillingController::assertCardPaymentMethod` (:2156-2177). Nothing has been written yet.
10. **Earlier attempts, before the row is touched.** When `stripe_customer_id` is set, call `linkSubscriptions($link)`:
    - **`live` or `paid_cancelled`** → the outcome is `paid` (step 17). The row is left **exactly as it is**: no email, session, capture or attempt is written. `finishFromBrowser` then finishes it for the session that paid, and answers `used` to any other.
    - **Each `incomplete` link subscription in the list** → `retire()`:
      - `paid` → the outcome is `paid`, as above;
      - `pending` (an intent `processing`) → `busy`;
      - `failed` → on a takeover `busy` (the first browser's bank check could still complete); for the same browser, go on (it gave that attempt up itself; the sweep cleans it up);
      - `retired` or `gone` → go on.
    - **On a takeover** → detach every card on the customer: `paymentMethods->all(['customer' => cus, 'type' => 'card'])`, then `detach` each (E19).

    Without this step, a takeover or a retry with another email would put the first payer's money on the second browser's email, and sign that browser in (F9). Retiring before step 11 also means a 3-D Secure that completes during a takeover can never leave the second browser's email on the first payer's money.
11. **Bind and capture.** Save on the row:
    - `email`, `name` (wallet name, `Str::limit(strip_tags(…), 120, '')`);
    - `session_hash = $sessionHash` and `bound_at = now()` when newly bound or taken over;
    - `attempts + 1`, `touched_at = now()`, `capture = $this->links->capture($request, $link)`;
    - `status = PAYING`, `stripe_payment_method_id`.
12. **Customer** (one per link, E19):
    - **No `stripe_customer_id`:** call
      ```php
      customers->create([
          'email' => …,
          'name' => name ?: null,
          'payment_method' => pm,
          'invoice_settings' => ['default_payment_method' => pm],
          'metadata' => PayLinks::metadata($link),
      ], ['idempotency_key' => "listen-{$h}-pay-link-{$id}-customer-{$attempts}"])
      ```
      Save `stripe_customer_id` at once, before any other call.
    - **Otherwise:** `customers->update(cus, ['email', 'name'?, 'metadata'])`, then `paymentMethods->attach(pm, ['customer' => cus])` unless it is already on that customer, then `customers->update(cus, ['invoice_settings' => ['default_payment_method' => pm]])`.

    This is the customer setup `SubscriptionBuilder::getStripeCustomer` makes for members (vendor/laravel/cashier/src/SubscriptionBuilder.php:424-433). A `CardException` here is a decline (step 16), with no subscription to retire.
13. **Create the subscription**, with Cashier's member payload (SubscriptionBuilder.php:440-480, `billing_mode` at :528-534, the same as `PlanChanges::scheduleCardStart` :283-285):
    ```php
    subscriptions->create([
        'customer' => cus,
        'items' => [['price' => $quote['price_id']]],
        'billing_mode' => ['type' => 'classic'],
        'payment_behavior' => 'default_incomplete',
        'proration_behavior' => 'create_prorations',
        'off_session' => true,
        'expand' => ['latest_invoice.payments'],
        'metadata' => PayLinks::metadata($link),
    ] + ($quote['coupon_id'] ? ['discounts' => [['coupon' => $quote['coupon_id']]]] : []),
      ['idempotency_key' => "listen-{$h}-pay-link-{$id}-sub-{$attempts}"])
    ```
    Save `stripe_subscription_id`, `amount_cents = base_usd_cents` and `currency = charge_currency`. Keep `$madeSub` (this attempt's subscription id).
14. **E9 check 2.**
    - When `charge_currency === 'USD'` and `abs(latest_invoice.amount_due - base_usd_cents) > 1`:
      - `retire($madeSub)`: its intent was never confirmed, so it is let go;
      - clear `stripe_subscription_id` if it still equals `$madeSub`;
      - log `Pay link price did not match Stripe's invoice.` (ids, amounts);
      - → `price_unconfirmed`.
    - When the subscription is already `active` (nothing due) → the outcome is `paid` (step 17).
15. **Confirm on the server**, as Cashier does (HandlesPaymentFailures.php:38-79):
    - Find the PaymentIntent id: `end(latest_invoice.payments.data)->payment->payment_intent`. Then `paymentIntents->retrieve`.
    - Status `requires_confirmation` or `requires_payment_method`: set `$confirmSent = true`, then `paymentIntents->confirm(pi, ['payment_method' => pm])`. On `CardException`, retrieve the intent again.
16. **Decide on the intent (E15), never on the subscription's status.** Stripe can switch the subscription to `active` a moment after the intent succeeds, and Cashier counts `succeeded` and `processing` as success (Payment.php:163-172).
    - `succeeded` → the outcome is `paid` (step 17). `finish()` answers `pending` until the subscription is `active`.
    - `processing` → the outcome is `pending`: the page polls `finish`.
    - `requires_action` (`new \Laravel\Cashier\Payment($pi)->requiresAction()`) → `['status' => 'requires_action', 'client_secret' => $pi->client_secret]`.
    - `requires_payment_method` or `canceled` → the **decline steps**. `finish()` runs the same steps for the browser:
      1. `kind = CardDecline::ofIntent($pi)`. When `last_payment_error` is empty, retrieve the intent again with `['expand' => ['latest_charge']]`, as `BillingController::declineKind` does (:1573-1585).
      2. `retire($subId)`. Only money overrides the decline: `paid` → the outcome is `paid`; `pending` (the intent is now `processing`) → the outcome is `pending`. In both cases stop here: the bank's last word came after the read.
      3. `retired` or `gone` → clear `stripe_subscription_id` if it still equals `$subId` (compare and clear). `failed` → keep it, so the sweep tries the clean-up again; the decline is counted all the same. A clean-up that fails never turns a declined card into "your payment went through", and never spares a card tester the counters.
      4. `declines + 1`.
      5. The address counter: `Cache::add('pay-link-declines-ip:'.hash('sha256', $ip), 0, now()->addDay())`, then `increment`.
      6. The site counter (E18): `Cache::add('pay-link-declines-site', 0, now()->addHour())`, then `increment`. At `SITE_DECLINES_HOUR`:
         - `Cache::put(PAUSED_KEY, true, now()->addHour())`;
         - once (`Cache::add`), `Log::error('Pay links paused for an hour: too many declined cards.', ['declines' => n])`.
      7. `declines >= MAX_DECLINES` → `LOCKED`, reason `declines`, and the customer's cards are detached.
      8. → `['status' => 'declined', 'decline' => kind]`.
    - Anything else, such as `requires_confirmation` after a confirm → `error`. Nothing is retired: the next Pay press, or the sweep, lets it go.
17. **The outcome.** The locked block ends with it. After both locks are released (`finally`):
    - `paid` → `return $this->finishFromBrowser($link, $sessionHash, $ip)`;
    - `pending` → `['status' => 'pending']`.

    Cache locks are not re-entrant, and `finish()` takes the same link lock and email lock. So it must never run while `pay()` holds them.
18. **Errors.** Any other `ApiErrorException`/`Throwable`:
    - Log `Log::warning('Pay link payment failed.', ['pay_link' => id, 'error' => class_basename($e), 'confirm_sent' => $confirmSent])`.
    - **Once the confirm was sent**, nothing is retired. A timeout or a 5xx on the confirm, or on a read after it, may come after Stripe charged. The row stays `PAYING` with its subscription id → `pending`. `finish()` decides from Stripe, through the page's poll, the webhook or the sweep.
    - **Before the confirm**, `retire($madeSub)` when this attempt made one. If it answers `paid` (Stripe took money anyway) → `pending`; otherwise → `error`.

    Always release both locks (`finally`).

**`finishFromBrowser($link, $sessionHash, $ip)`:**
- `$sessionHash === ''` or `session_hash !== $sessionHash` → `used`.
- Unless the row is `CLAIMED` or `UNCLAIMED`, set `touched_at = now()`.
- `return $this->finish($link, 'browser', $ip)`.

**`finish($link, $via, $ip)`.** The one finish path.

**The link's account** (`accountOf(PayLink $link): ?User`, private). It is one test, used by steps 3 and 6:
- the row has `user_id` → `User::find(user_id)`;
- otherwise, `stripe_customer_id` is set → `User::query()->where('stripe_id', $link->stripe_customer_id)->first()`. `users.stripe_id` is indexed (2026_02_21_230300_add_billing_columns_to_users_table.php:11). The customer is one per link and made by us, so only this link's own account can carry it.

Steps, in this order:

1. **Lock.** `Cache::lock('pay-link:'.$id, 90)`: `->block(8)` for the browser, `->get()` for the backstop (busy → return `pending`). Then `refresh()`.
2. **Final rows.** No Stripe call:
   - `CLAIMED` → `['status' => 'claimed', 'user' => $link->user, 'created' => $link->created_account]`;
   - `UNCLAIMED` → `unclaimed`.
3. **What Stripe holds**: `$s = $this->linkSubscriptions($link)` (E1, E15). The link's own customer is read, never only the stored subscription id, which a decline clears and a new attempt replaces.
   - **`none`** → `not_paid`.
   - **`paid_cancelled`** → `UNCLAIMED`, reason `paid_after_cancel`, `Log::error('Pay link paid but no account could be made.', ['pay_link' => id, 'reason' => …])` → `unclaimed`. This holds even when the link's account exists: nothing is live, so the refund is owed. The account is left as it is, and its id goes in the log line.
   - **`incomplete`**, by its intent:
     - `succeeded` or `processing` → `pending`. The money is taken or on its way, and the subscription turns active by itself.
     - `requires_action`:
       - for the browser → `['status' => 'requires_action', 'client_secret' => $pi->client_secret]`. The page offers the bank check again; it never tells a payer whose bank check is still open that the payment went through;
       - for the backstop → `pending`.
     - `requires_payment_method` or `canceled`:
       - for the browser, when the subscription is the row's `stripe_subscription_id` → the decline steps of `pay()` step 16, **inside this lock**, on that exact subscription id, with `$ip` → `declined`;
       - for the browser, when it is not (an older attempt) → `not_paid`, nothing counted;
       - for the backstop → `not_paid`. The sweep lets it go after 24 hours.
     - `requires_confirmation` → `not_paid`. Nothing was charged and nothing is counted; the page shows the card again.
   - **`live`**:
     - Its price must be the link's: `StripePricePlans::planFor($sub->items->data[0]->price)` gives `plan.slug === plan_slug` and `cycle === billing_cycle`. Otherwise:
       - **no account for the link yet** (`accountOf` is null) → `UNCLAIMED`, reason `mismatch`, `Log::error` → `unclaimed`. Money was taken on this link, so it goes to the refund list, and no account is made;
       - **the link's account exists** → it holds a live subscription, which the refund list must never ask the team to cancel. The plan may have been changed in the normal checkout after a password reset while the row waited on E21. Go on. Step 9 decides when the row is claimed, and the admin's "Needs the team" filter shows it (§10 Part A). Only when the reason is not `mismatch` yet, write reason `mismatch` and `Log::error('Pay link subscription is for another plan.', ids)`. So the polls and sweeps of the next 30 minutes log it once.
     - `count > 1` → `Log::error('Pay link has two paid subscriptions.', ids)` and reason `two_subscriptions`. The row goes on with the oldest; the team refunds the other.
     - Write `stripe_subscription_id = $sub->id` when it differs.
4. **Mark paid.** `status = PAID`, `paid_at ??= now()`.
5. **E1 grace.** `$via !== 'browser' && touched_at > now()->subMinutes(GRACE_MINUTES)` → `pending` (the browser has priority).
6. **Make the account, or pick up the one already made.**

   `finish()` must resume after a partial failure: the referral, the MemberSource, the sync and the mail can all throw after the user exists. The next call (the page's poll, the webhook or the sweep) must carry on, and never call the paying member's own account "taken". So, in this order:
   - **The link's account exists** (`accountOf($link)`) → `$user` is that account. When the row has no `user_id` yet, only the row's write was lost: write `user_id` and `created_account = true`. Skip creation and go on from step 7. No email lock is taken.
   - **Otherwise, take the email lock**: `Cache::lock('pay-link-email:'.sha1(lower email), 120)`, with `->block(8)` for the browser and `->get()` for the backstop, as for the link lock in step 1. Not got (`false`, or a `LockTimeoutException`) → `pending`. That is never counted as a failure (below). Inside the lock:
     - **That email has any account** (`accountFor(email)`) → `UNCLAIMED`, reason `email_taken`, `Log::error('Pay link paid but no account could be made.', ['pay_link' => id, 'reason' => 'email_taken'])` → `unclaimed`. It cannot be this link's own: `accountOf` found none.
     - **Otherwise, create it.** `stripe_id` goes in the same INSERT, and the row's `user_id` is written in the same transaction (§3.3):
       ```php
       $user = MemberSignUp::create([
           'name' => $this->nameFor($link),
           'email' => $link->email,
           'password' => Hash::make(Str::password(32)),
       ], SignUpContext::fromCapture($link->capture ?? [], $link->locale, fromVisitor: $via === 'browser'),
          stripeId: $link->stripe_customer_id,
          then: fn (User $u) => $link->forceFill([
              'user_id' => $u->id, 'created_account' => true,
              'password_check' => hash('sha256', (string) $u->password),
          ])->save());
       ```
       The random password is as for Google accounts (AuthController.php:348). `email_verified_at` stays null. A failure after the transaction (the referral, the MemberSource), or a killed process, always resumes through the first branch: `accountOf` finds the account by `user_id`, or by `stripe_id`.
     - A `UniqueConstraintViolationException` on create → `UNCLAIMED` `email_taken`.

   **Failures.** They are judged by one question: does the link's account exist yet? It is asked when the failure is caught (`$link->refresh()`, then `accountOf`), not before the create. A create whose transaction went through and that threw after it (the referral, the MemberSource) is therefore a failure once the account exists.
   - **Before the account exists.** This means the row has no `user_id` and no account has `stripe_id === stripe_customer_id`. Any other `Throwable` from the create is logged by id, without its message: `Log::warning('Pay link account could not be made yet.', ['pay_link' => id, 'via' => $via, 'error' => class_basename($e)])`. The row stays `PAID` → `pending`.
     - It counts as one failed create (`capture.create_failures + 1`, `capture.create_failed_at = now()`) only for the backstop (`$via !== 'browser'`), and only when `capture.create_failed_at` is null or at least 5 minutes old. The page's 2-second polls never count.
     - A lock not got (`LockTimeoutException`) is never counted.
     - On a backstop failure, counted this time or not: once `create_failures >= 3` and `paid_at` is at least `PLAN_WAIT_MINUTES` old → `UNCLAIMED` `create_failed`, `Log::error('Pay link paid but no account could be made.', ['pay_link' => id, 'reason' => 'create_failed'])` → `unclaimed`. A browser's failure never makes the row `UNCLAIMED`.
   - **Once the account exists, no failure makes the row `UNCLAIMED`.**
     - Steps 8, 10, 11, 12 and 13 are each `rescue`d on their own, with reporting off: `rescue(fn () => …, fn (Throwable $e) => $this->stepFailed($link, $step, $e), false)`. `stepFailed` writes `Log::warning('Pay link finish step failed.', ['pay_link' => id, 'user_id' => …, 'step' => n, 'error' => class_basename($e)])` and never the exception's message, which can hold the email (a query's bindings).
     - Steps 7, 9 and 14 are not rescued: they decide the claim.
     - A `Throwable` that still escapes steps 7-14 is caught around them and logged the same way (step `'claim'`). While `paid_at > now()->subMinutes(PLAN_WAIT_MINUTES)`, the row stays `PAID` → `pending`, and the page's poll, the webhook or the sweep tries again.
     - After that, `Log::error('Pay link claimed although its finish did not complete.', ['pay_link' => id, 'user_id' => …])`, then straight to step 14 (claim), 15 and 16. `listen:billing-sync` takes over the plan, as in E21. If step 14's own write throws, the row stays `PAID` and the next call tries again.
     - Only step 3 can still make such a row `UNCLAIMED`: a link subscription paid and then cancelled (`paid_cancelled`), where nothing is live and the refund is owed.

   Steps 7-13 are safe to repeat:
   - `forceFill` writes the same values;
   - the sync reads Stripe again;
   - the ledger, ads and ChatGPT records are keyed on `charge:`/`invoice:`;
   - the saved card is matched on its card;
   - the demo import tags what is untagged;
   - a card already detached is skipped;
   - step 13 sends only when `! EmailVerificationMailer::linkSentRecently($user)`.
7. **Link the customer.** When `stripe_id !== cus` (an account picked up through `user_id` before it was set): `$user->forceFill(['stripe_id' => cus])->save()`. `stripe_id` is not fillable (User.php:92-112).
8. **Ads context.** `rescue`d through `stepFailed` (step 6, "Failures").
   - `capture.gclid` (and its `gclid_at`) is younger than `AdsPurchases::CLICK_DAYS` → `forceFill(['ads_click_id' => gclid, 'ads_click_at' => gclid_at])`.
   - `capture.chatgpt` is set → `forceFill(['chatgpt_ads_context' => chatgpt])`.

   These are the same columns as `AdsPurchases::rememberClick` (:33-41) and `ChatGptAdsConversions::rememberCheckout` (:119-130).
9. **Switch the plan on, and check it (E21).** Call `BillingSyncService::syncIfStale($user, true)`. It never throws: `syncUser` catches and logs every Stripe error (BillingSyncService.php:207-237). Then compare `PlanAccessService::resolveActivePlanForUserId($user->id)?->slug` with `plan_slug`:
   - Equal → go on.
   - Different, while `paid_at > now()->subMinutes(PLAN_WAIT_MINUTES)` → `Log::warning` (ids). The row stays `PAID` → `pending`. The page keeps polling; the webhook and the sweep try again after the grace.
   - Different after that → `Log::error('Pay link paid but the plan is not on; claimed for the billing sync.', ids)` and go on. `listen:billing-sync` (every 15 minutes, routes/console.php:50) takes over.

   This is the checkout's own rule: it answers `billing_plan_not_active_yet` (409) in the same case (BillingController.php:810-818).
10. **Repeat what the webhooks dropped.** Each call is `rescue`d through `stepFailed` and idempotent (StripeWebhookController.php:111-115):
    - `PaymentLedger::syncStripeCustomer(cus)`;
    - `AdsPurchases::recordPaidInvoice($sub->latest_invoice)`;
    - `ChatGptAdsConversions::recordPaidInvoice($sub->latest_invoice)`.
11. **The rest of `subscribe()`'s tail** (BillingController.php:806-821). Each call is `rescue`d on its own through `stepFailed`. The checkout calls the importer unguarded (:820), but here a throw would hold a paid row:
    - `SavedPaymentMethodRecorder::rememberQuietly($user, stripe_payment_method_id, 'subscription')`;
    - `DemoHistoryImporter::syncStorageForPlan($user->id, $activePlan, 200)`, when the plan is on.
12. **Cards (E19).** Detach every card on the customer except `stripe_payment_method_id`, `rescue`d through `stepFailed`.
13. **Confirmation email.** Unless `EmailVerificationMailer::linkSentRecently($user)`: `MemberSignUp::sendConfirmation($user, $link->locale, now: $via === 'sweep')`, `rescue`d through `stepFailed`.
14. **Claim the row.** `status = CLAIMED`, `claimed_via = $via`, `claimed_at = now()`. `user_id`, `created_account` and `password_check` were written in step 6.
15. **Hook.** `rescue(fn () => $this->links->afterClaim($link))`. On an HTTP request (the browser or the webhook) it runs after the response: `dispatch(fn () => …)->afterResponse()`, the `WhatsAppReplies::afterResponse` pattern (:106-118). In the console it runs inline. Meta's call (a 15-second timeout plus retries, WhatsAppCloud.php:186-213) never delays the payer's answer or Stripe's 2xx.
16. Return `['status' => 'claimed', 'user' => $user, 'created' => $link->created_account]`.

`nameFor`: `name` (from the wallet) when filled; otherwise `Str::limit(Str::before($email, '@'), 120, '')` (E7).

**`payerMaySignIn($link, $user)`** (E16). The paying browser's session nonce may sign in only when all of these hold:
- the status is `CLAIMED`, `created_account` is true and `user_id === $user->id`;
- `signed_in_at` is null (it has never signed in);
- `claimed_at > now()->subMinutes(SIGN_IN_MINUTES)`;
- `$user->email_verified_at` is null, and `google_id` and `apple_id` are blank;
- `hash_equals((string) $link->password_check, hash('sha256', (string) $user->password))`. A password reset, or a Change, changed it;
- `PaidMember::is($user)`.

`markSignedIn($link)` writes `signed_in_at = now()`, once `MemberSignIn::complete()` returned true.

**`fromWebhook($event)`.** It is called from `StripeWebhookController` before the `match` at :78:

```php
// A pay link's payment (App\Services\Billing\PayLinkCheckout): its account is made first, so the
// handlers below find the member by the Stripe customer, as for any other purchase.
if (in_array($type, PayLinkCheckout::WEBHOOK_EVENTS, true)) {
    rescue(fn () => app(PayLinkCheckout::class)->fromWebhook($event), null, true);
}
```

Body:
1. `! LiveServer::allowsCustomerActions()` → `LiveServer::skipped('pay link webhook', ['type' => …])` and return (E14). Then `PayLink::ready()`.
2. Find the row by the indexed `stripe_customer_id` (`$event->data->object->customer`). The customer is one per link and made by us, so no subscription id has to match: `finish()` reads the customer's link subscriptions itself.
3. By the row's status:
   - **`PAYING`, `PAID`, `EXPIRED` or `LOCKED`** → `$this->finish($link, 'webhook')`. It marks the row paid, and it makes the account only after the grace.
   - **`UNCLAIMED`**: an `invoice.paid` whose `billing_reason` is `subscription_cycle` → `renewals + 1` and `Log::error('Pay link renewed while no account holds it.', ['pay_link' => id])`. Nothing else: the refund stays manual (decision).
   - **`CLAIMED`**: the event's subscription (`StripeInvoice::subscriptionId($object)` for `invoice.*`, `$object->id` for `customer.subscription.*`) is not the stored one, carries this link's `metadata.listen_pay_link_id`, and is live → reason `two_subscriptions` and `Log::error`. A subscription without that metadata is the member's own later checkout on the same customer: it is ignored here.

The event is still marked handled (StripeWebhookController.php:137-139). The browser or the sweep finishes the rest.

**`sweep($limit)`.** Run by `pay-links:sweep` every minute. `! LiveServer::allowsCustomerActions()` → `LiveServer::skipped('pay-links:sweep')` and nothing else (E14).
1. **Finish, money first.**
   - First, every `PAID` row whose `touched_at` is null or older than `GRACE_MINUTES` (these have money and no account yet), oldest first.
   - Then `PAYING`, `EXPIRED` and `LOCKED` rows that have a `stripe_customer_id`, with `touched_at < now - GRACE_MINUTES` and `touched_at > now - 2 days`. Each is looked at no more than once every 10 minutes: skip it unless `Cache::add('pay-link-swept:'.$id, 1, now()->addMinutes(10))`. Abandoned 3-D Secure rows then never crowd out paid ones.
   - Up to `$limit` rows in all → `finish($link, 'sweep')`. Each is `rescue`d and logged by id.

   The 2-day window loses nothing paid. The site never cancels a paid subscription (E15), and after the window the webhook still finds the row by its customer.
2. **Abandoned 3-D Secure.** For a `PAYING` row with `touched_at < now - 24h` whose `linkSubscriptions` is `incomplete`, call `retire()`:
   - `retired` or `gone` → compare and clear `stripe_subscription_id`;
   - `paid` → `finish($link, 'sweep')`;
   - `pending` or `failed` → next run.
3. **Expire.** This covers `OPEN` or `PAYING` rows past `expires_at`, where `touched_at` is null or older than `BINDING_MINUTES`, so a payer in the middle of paying is never expired. For a `PAYING` row with a customer, call `linkSubscriptions`:
   - `live` or `paid_cancelled` → `finish()` instead;
   - `incomplete` → `retire()`: `paid` → `finish()` instead; `pending` or `failed` → next run.

   Otherwise → `EXPIRED`, reason `expired`, and the customer's cards are detached (E19).

**`changeEmail($link, $user, $email, $request)`.**
1. **Allowed only when** `status === CLAIMED`, `created_account`, `user_id === $user->id`, `$user->email_verified_at === null`, `blank($user->google_id)`, `blank($user->apple_id)` and `email_changes < MAX_EMAIL_CHANGES`. Otherwise → `closed`.
2. `emailProblem()` → `invalid`. The same address (lowercased) → `changed`, with nothing done.
3. Under the email lock, `accountFor($email)` finds an account → `taken`.
4. `rescue(Password::broker()->deleteToken($user))`: drop any reset link to the old address (as PasswordResetMailer.php:77).
5. `$user->forceFill(['email' => $email])->save()`. The saving hook recomputes `email_key` (User.php:40-50).
6. **End every other way in.** Nobody else may hold a session when the address moves. This is the reset's own defence (PasswordResetController.php:76 and :90) and the `SessionGuard::logoutOtherDevices` pattern:
   - `$plain = Str::password(32)`;
   - `$user->forceFill(['password' => Hash::make($plain), 'remember_token' => Str::random(60)])->save()`;
   - `Auth::guard('web')->logoutOtherDevices($plain)`: it re-queues this browser's remember cookie with the new hash;
   - `MemberSessions::endAll($user, except: $request->session()->getId())`: the saved sessions of this user but this one, with the same `Schema::hasTable` guard as `endSessionsOf` (PasswordResetController.php:105-110).

   This browser stays signed in: `AuthenticateSession` stores the new hash in this session after the response (vendor AuthenticateSession.php:70-74). Write `password_check = hash('sha256', $user->fresh()->password)` on the row. The payer has already signed in once (Change needs `Auth::id() === user_id`), so this ends no sign-in they still need.
7. `rescue(Cashier::stripe()->customers->update($user->stripe_id, ['email' => $email]))`.
8. `MemberSignUp::sendConfirmation($user, $link->locale)`. The old link dies: its hash is `sha1(old email)` (EmailVerificationMailer.php:104-115).
9. Update the row's `email`, `email_changes + 1` → `['status' => 'changed', 'email' => $email]`.

The paid welcome email may already have gone to the old address (PaidWelcomeEmail runs after the response, on live only). That is accepted: it holds no secret.

### 3.6 Commands and schedule

**`app/Console/Commands/SweepPayLinksCommand.php`** (`pay-links:sweep`). Its docblock follows `AnswerWhatsAppCommand`.
- It returns at once when `! PayLink::ready()`.
- When `! LiveServer::allowsCustomerActions()` it calls `LiveServer::skipped('pay-links:sweep')` and returns. `sweep()` checks this again itself (E14). Staging holds a copy of live's rows and live Stripe keys, so it must never retire or finish them.
- It prints the counts.

A local Stripe sandbox run sets `LISTEN_LIVE_ACTIONS=true` (config `listen.live_actions`, LiveServer.php:17-20) in the local `.env` with the `sk_test_` keys. Otherwise `enabled()`, the webhook branch and the sweep are all off on a local server (§10 Part D).

`routes/console.php`:

```php
// Pay links (App\Services\Billing\PayLinkCheckout): payments whose page was closed get their account,
// abandoned ones are let go, expired links close.
Schedule::command('pay-links:sweep')->everyMinute()->withoutOverlapping(5)->runInBackground();
```

**`app/Console/Commands/CheckPayLinkPricesCommand.php`** (`pay-links:check-prices`, read-only, E12):
- For each sellable plan and cycle: `prices->retrieve(priceId)->unit_amount`.
- For monthly with an offer: `coupons->retrieve(coupon)->percent_off`.
- It computes Stripe's first-invoice amount and prints a row per plan and cycle: ok, or the DB's `base_usd_cents` against Stripe's.
- It writes nothing.

### 3.7 Saved-card guard (E6, E17), with `PayLinks::needsCardAgain($user, $cardId)`

The guard holds only for an account a pay link made (`PayLinks::madeByPayLink`, one indexed query, `once()` per user). It holds while its email is unconfirmed, which is the decision. It also holds while the card that would be charged is still the pay link's own card (E17). Every point below knows that card's id, or reads it only for such an account.

- **`CharPackCardPayment::chargeExtraCredits`** (app/Services/Billing/CharPackCardPayment.php:82-97). When `$paymentMethodId === null`, after `savedCard()` gave `$card`, and `PayLinks::needsCardAgain($user, $card)`:

  ```php
  $this->extraCredits->markFailed($purchase, 'Card needed: pay-link account.');
  return ['status' => 'failed', 'purchase' => $purchase->fresh(), 'message' => __('pay_link.card_again')];
  ```

  A card typed in the dialog (`$paymentMethodId` given) is never stopped. With "save card" it becomes the default (CharPackCardPayment.php:300), which lifts the card half of the guard.
- **`ExtraCreditsController::savedCard`** (:330-345). The cached gateway answer holds the card's `id`. Return `null` when `needsCardAgain($user, $card['id'])`, so the dialog asks for a card.
- **`BillingController::index`** (:74). `'defaultPaymentMethod' => PayLinks::needsCardAgain($user, $defaultPaymentMethod?->id) ? null : $defaultPaymentMethod`. Only for an account a pay link made; others keep `$defaultPaymentMethod` with no extra call.
- **`BillingController::subscribeWhileLocked`** (:615). When `$paymentMethod === ''` and `PayLinks::madeByPayLink($user)`:
  - read `$user->defaultPaymentMethod()?->id`. This is one Stripe call, only for these accounts. The checkout's plan change (`changePlanAndCharge`) and `createNewSubscription` (:1230-1233) charge that card;
  - `needsCardAgain` → 422 `{ok:false, message: __('pay_link.card_again')}`. This runs before `ensureStripeCustomer`.

Renewals of the plan the payer bought are not touched (decision). If the typed email was someone else's, renewals on the payer's card go on until the plan is cancelled. Change, the confirmation mail and the team's refund are the remedies. This is noted for the owner (§11).

---

## 4. HTTP

### 4.1 Routes (`routes/web.php`, edit)

The routes go inside the localized group (`Route::group(['prefix' => LaravelLocalization::setLocale(), …])`, :437-440). Put them after `share.show` (:487), **outside** `Route::middleware('guest')` (:494) and outside every `auth` group.

```php
// A pay link from Listen's own agent (App\Services\Billing\PayLinks): a plan paid for before there
// is an account. Named billing.* so the apps never serve it (InApp::sellsRoute). Neither guest nor
// auth: a signed-in member who opens one is sent to the checkout, and a visitor pays here.
Route::prefix('pay/{token}')->name('billing.pay-link.')->group(function (): void {
    Route::get('/', [PayLinkController::class, 'show'])->middleware('throttle:30,1,pay-link-view')->name('show');
    Route::post('/email', [PayLinkController::class, 'email'])->middleware('throttle:pay-link-email')->name('email');
    Route::post('/sign-in', [PayLinkController::class, 'signIn'])->middleware('throttle:pay-link-email')->name('sign-in');
    Route::post('/pay', [PayLinkController::class, 'pay'])->middleware('throttle:pay-link-pay')->name('pay');
    Route::post('/finish', [PayLinkController::class, 'finish'])->middleware('throttle:pay-link-finish')->name('finish');
    Route::post('/email/change', [PayLinkController::class, 'changeEmail'])->middleware('throttle:pay-link-email')->name('change-email');
});
```

- Every route gets `->where('token', '[A-Za-z0-9]{48}')`.
- The paths are `/{ar|en}/pay/{token}…`. None is claimed by the apps' deep links (AppShellController.php:423-442).
- No name matches `PublicPageCache::PAGES` (PublicPageCache.php:41) or `Clarity::PUBLIC_PAGES` (Clarity.php:42-46).

### 4.2 Rate limiters (`app/Providers/RateLimitServiceProvider.php`, edit)

The JSON answers come from `formResponse()` (:151-165).

```php
// Pay links (PayLinkController): no account is needed, so each step is limited by network address,
// and the steps that try an email or a card also by link (card testing, address guessing).
RateLimiter::for('pay-link-email', fn (Request $request) => [
    Limit::perMinute(5)->by('pay-link-email-ip:'.$request->ip())->response($this->formResponse()),
    Limit::perHour(30)->by('pay-link-email-ip-hour:'.$request->ip())->response($this->formResponse()),
    Limit::perHour(20)->by('pay-link-email-link:'.sha1((string) $request->route('token')))->response($this->formResponse()),
]);
RateLimiter::for('pay-link-pay', fn (Request $request) => [
    Limit::perMinute(5)->by('pay-link-pay-ip:'.$request->ip())->response($this->formResponse()),
    Limit::perHour(20)->by('pay-link-pay-ip-hour:'.$request->ip())->response($this->formResponse()),
    Limit::perHour(10)->by('pay-link-pay-link:'.sha1((string) $request->route('token')))->response($this->formResponse()),
]);
RateLimiter::for('pay-link-finish', fn (Request $request) => [
    Limit::perMinute(40)->by('pay-link-finish-ip:'.$request->ip())->response($this->formResponse()),
]);
```

The email step's limits match `register`'s (:34-37) plus a per-link cap. Inside the service there are more guards: `MAX_EMAIL_CHECKS` per link, `MAX_ATTEMPTS`, `MAX_DECLINES`, `IP_DECLINES_DAY` and the site-wide `SITE_DECLINES_HOUR` breaker (§3.5).

Every limiter and counter here is keyed on `$request->ip()`, as `register`'s is, never on `LocalizedPricingService::clientIp()`, which believes the forwarding headers of any request (E18). Before switch-on, a read-only check on live confirms that `ip()` is the visitor's address and not a CDN edge (§10 Part D).

### 4.3 `App\Http\Controllers\PayLinkController` (new)

```php
class PayLinkController extends Controller
{
    /** The paying browser's one-time value, kept in its session: pay_links.{id} => nonce. Its sha256 is on the row (session_hash). */
    private const SESSION = 'pay_links.';

    public function __construct(PayLinks $links, PayLinkCheckout $checkout, MemberSignIn $signIn, LocalizedPricingService $pricing) {}

    public function show(Request $request, string $token): Response|RedirectResponse;
    public function email(Request $request, string $token): JsonResponse;
    public function signIn(Request $request, string $token): RedirectResponse;
    public function pay(Request $request, string $token): JsonResponse;
    public function finish(Request $request, string $token): JsonResponse;
    public function changeEmail(Request $request, string $token): JsonResponse;
}
```

**Common rules:**
- The link is `PayLink::ready() ? PayLink::findByToken($token) : null`. None → `show` renders the `missing` state with 404. JSON calls answer 404 `{ok:false, state:'missing'}`.
- Private session helpers:
  - `nonce(Request, PayLink)` makes `Str::random(40)` under `SESSION.$id` when it is missing. **Only POSTs call it.**
  - `sessionHash()` is `hash('sha256', nonce)`.
  - `isPayer(Request, PayLink)` is `filled($link->session_hash) && $request->session()->has(SESSION.$id) && hash_equals($link->session_hash, hash('sha256', session value))`.
- JSON answers send `Cache-Control: no-store, private`.

**`show`.** It writes nothing to the DB, makes no session nonce and creates nothing at Stripe. The quote may read a plan's Stripe price once: `CheckoutPlans` keeps the checkout's `fetchStripePrice`, cached 12 hours under `stripe_price_meta:{id}` (BillingController.php:2405-2438).
1. Headers:
   - `Cache-Control: no-store, private`;
   - `X-Robots-Tag: noindex, nofollow, noarchive`;
   - `Referrer-Policy: strict-origin`.

   `strict-origin` never sends the path, even to the site itself, so the token stays private either way. It is chosen over `no-referrer` as a precaution: Stripe's frames still get the site's origin. Whether the wallets need it is **not verified**; confirm it in the device tests (§11). SecurityHeaders keeps a header a controller set (SecurityHeaders.php:23-38).
2. The payer's session (`isPayer`):
   - `CLAIMED` and `Auth::id() === $link->user_id` → `success`, with `account.email` (the user's current email) and `can_change`. The payer is signed in as that account, so showing its email is no leak (decision 3).
   - `CLAIMED`, nobody signed in, and `$checkout->payerMaySignIn($link, $link->user)` (E16) → `success` with `needs_sign_in = true`. The page JS posts `finish` once, which signs in. GET never signs anyone in.
   - `CLAIMED` otherwise (the hour has passed, the one sign-in was used, or the account was taken over) → `used`, with no email.
   - `UNCLAIMED` → `unclaimed`.
   - `PAID` → `pending` (the JS polls `finish`).
3. `Auth::check()` → `redirect()->route('billing.page', ['plan' => slug, 'billing_cycle' => cycle])` (F4).
4. The link's own status:
   - `CLAIMED`, `UNCLAIMED` or `PAID` → `used`;
   - `LOCKED` → `locked`;
   - `! payable()` → `expired`;
   - `! $links->enabled()` → `unavailable`.
5. The quote: `$links->quote(slug, cycle, $pricing->resolveCountryContext($request), app()->getLocale())`. Null → `unavailable`.
6. Otherwise → `pay`, with:
   - the quote;
   - `stripeKey = config('services.stripe.key')`;
   - `walletCents = quote.charge_currency === 'USD' ? quote.base_usd_cents : 0` (as `billing.blade.php` `walletCharge`);
   - `egypt`: when `country_code === 'EG'` and `enabledManualMethods('EG')` is not empty, the register URL (F5). Its words are always `pay_link.egypt_plain` (E22). No method label is passed to the view;
   - `prefill` = the row's `email` when `isPayer` (the payer came back).
7. The response is `DeviceCookie::attach($request, response()->view('pay-link.show', …))`, as `showRegister` (AuthController.php:175-185). It sets a cookie and writes no row.

**`email`.** Validate `email` (required string, max 255). Then `$checkout->checkEmail($link, $email)`. A signed-in visitor gets 409 `{state:'signed_in', redirect}`.

**`signIn`** (HTML form):
- A signed-in visitor is sent to `billing.page`.
- Validate `email`. `$checkout->handOver($link, $request, $email)` true → `redirect()->route('login')->withInput(['email' => $email])` (the PasswordResetController.php:99-101 pattern; the login view reads `old('email')`).
- False → back to `show`.

**`pay`.**
- Signed in → 409 `{state:'signed_in', redirect: billing.page url}`.
- Validate:
  - `email`: required, string, max 255;
  - `payment_method`: required, string, `starts_with:pm_`, max 255;
  - `quote`: required, string, size 40;
  - `amount`: required, integer, min 1;
  - `name`: nullable, string, max 120;
  - `wallet`: boolean.
- `$r = $checkout->pay($link, $request, $validated, $this->sessionHash($request, $link))`, then `answer()`.

**`finish`.** `$checkout->finishFromBrowser($link, isPayer ? sessionHash : '', $request->ip())`, then `answer()`.

**`changeEmail`.**
- Allowed only when `isPayer && Auth::id() === $link->user_id`. Otherwise 403 `{state:'closed'}`.
- Validate `email`, then `$checkout->changeEmail($link, $request->user(), $email, $request)`.

**`answer(Request, PayLink, array $r)`.** One mapping for `pay` and `finish`. For `claimed`:
- **Signed in as that account already** (`Auth::id() === $r['user']->id`, the payer) → `success`.
- **Nobody signed in, `isPayer` and `$checkout->payerMaySignIn($link, $user)`** (E16) → `MemberSignIn::complete($request, $user)`. The session keeps the nonce across `regenerate()`.
  - It returned true → `$checkout->markSignedIn($link)` → `success`, `signed_in: true`.
  - It returned false (the multi-account rules blocked the account) → `success`, `signed_in: false`, as `register()` does today.
- **Otherwise** → 403 `used`, with the sign-in button and no email. This covers another browser, a payer whose hour has passed or whose one sign-in was used, and an account taken over by a password reset, a Google or Apple join, or a confirmed email.

It then attaches `DeviceCookie`.

| service status | HTTP | JSON |
|---|---|---|
| `claimed` (as above) | 200 | `{ok:true, state:'success', account:{email}, plan:{name, cycle}, can_change:bool, signed_in:bool, studio_url: route('dashboard')}` |
| `requires_action` (from `pay`, or from `finish` when the bank check was not completed) | 402 | `{ok:false, requires_action:true, client_secret, message?: pay_link.bank_not_done (from finish)}` |
| `pending` (the intent `succeeded` or is `processing`, or the plan is not on yet) | 202 | `{ok:false, state:'pending', message: pay_link.pending}` |
| `declined` | 422 | `{ok:false, state:'declined', decline:kind, message: ui.billing.decline_{kind}, locked:bool}` |
| `price_changed` | 409 | `{ok:false, state:'price_changed', message, quote:{fingerprint, base_usd_cents, amount_formatted, offer, wallet_cents}}` |
| `price_unconfirmed` | 409 | `{ok:false, state:'price_unconfirmed', message}` |
| `existing` | 409 | `{ok:false, state:'existing'}` |
| `busy` / `busy_email` | 409 | `{ok:false, state, message}` |
| `signed_in` | 409 | `{ok:false, state:'signed_in', redirect}` |
| `invalid` | 422 | `{ok:false, field:'email', message}` |
| `invalid_card` | 422 | `{ok:false, message}` |
| `unclaimed` | 200 | `{ok:false, state:'unclaimed', message: pay_link.unclaimed_body}` |
| `used` | 403 | `{ok:false, state:'used'}` |
| `expired` / `locked` / `unavailable` | 410 | `{ok:false, state, message}` |
| `too_many` | 429 | `{ok:false, message: ui.backend.auth_too_many_attempts}` |
| `not_paid` (finish, no intent) | 409 | `{ok:false, state:'not_paid'}` (the page shows the card again) |
| `error` | 422 | `{ok:false, message: pay_link.errors.generic}` |

The other endpoints answer as follows.

`email`:
- `new` → 200 `{ok:true, state:'new'}`
- `existing` → 200 `{ok:true, state:'existing'}`
- `invalid` → 422 `{ok:false, field:'email', message}`
- `too_many` → 429
- link states → 410

`changeEmail`:
- `changed` → 200 `{ok:true, account:{email}, message: pay_link.change_done}`
- `invalid` → 422
- `taken` → 422 `{ok:false, field:'email', message: pay_link.change_taken}`
- `closed` → 403

### 4.4 Page states

`missing` · `pay` · `success` · `pending` · `unclaimed` · `used` · `expired` · `locked` · `unavailable`. These are rendered by the server.

JS moves inside `pay` through `email`, `existing`, `card`, `paying`, `bank`, `declined` and `price_changed`, and on to `success`, `pending`, `unclaimed` or `locked` from the JSON.

---

## 5. The pay page (Blade)

### 5.1 Files

- `resources/views/pay-link/show.blade.php` (new): the page and every state.
- `resources/views/pay-link/script.blade.php` (new): the page's inline script, included only in the `pay`, `success` and `pending` states.
- `resources/views/components/wallet-button.blade.php` (edit, additive, §5.4).
- `lang/en/pay_link.php`, `lang/ar/pay_link.php` (new, §5.6).

### 5.2 Shell (E10)

The page is written out in full. It does not use `components.page-head`.

```blade
@php($locale = app()->getLocale() === 'ar' ? 'ar' : 'en')
<!doctype html>
<html lang="{{ $locale }}" dir="{{ $locale === 'ar' ? 'rtl' : 'ltr' }}" data-theme="{{ \App\Support\SeoHelper::defaultTheme() }}">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>{{ $title }}</title>                       {{-- pay_link.title, the plan's localized name --}}
  <meta name="robots" content="noindex,nofollow,noarchive,nosnippet">
  <meta name="referrer" content="strict-origin">
  <meta name="csrf-token" content="{{ csrf_token() }}">
  {!! \App\Support\SeoHelper::faviconMetaTags() !!}
  <script>/* the visitor's theme before paint: localStorage listen_theme, else the server's (as scripts.blade.php:27-48);
            and, on DOMContentLoaded, the topbar's [data-theme-toggle] wiring (as scripts.blade.php:205-215):
            here, so it works in every state, the final ones included */</script>
  @include('components.site-fonts')
  @include('components.styles')
  @php($authCssFile = public_path('css/auth.css'))
  <link rel="stylesheet" href="{{ asset('css/auth.css') }}?v={{ is_file($authCssFile) ? filemtime($authCssFile) : '1' }}">
  @if($state === 'pay')<script src="https://js.stripe.com/v3/"></script>@endif
  <style>/* the page's own rules, §5.3 */</style>
</head>
<body class="pay-body">
  @include('components.auth.topbar')               {{-- logo, the other language (same token), theme --}}
  <main class="pay-main" data-state="{{ $state }}"> … </main>
  @if(in_array($state, ['pay', 'success', 'pending'], true)) @include('pay-link.script') @endif
</body>
</html>
```

The page leaves out, on purpose:
- `components.landed` (it would post the token's path, landed.blade.php:9);
- `components.clarity`;
- `components.seo` (analytics, pixel, custom head code);
- `components.header`, `components.footer` (the store badges);
- `components.scripts` (the WhatsApp contact widget, the house agent and prefetch);
- `components.in-app-*` (the route is never served in the apps).

The only script from outside the site is `https://js.stripe.com/v3/`, as `billing.blade.php:2` loads it.

The theme toggle in `components.auth.topbar` is wired by the small inline script in `<head>`, which every state has: it flips `data-theme` and stores `listen_theme`, the same keys as scripts.blade.php:205. It is not in `pay-link/script`, which only the `pay`, `success` and `pending` states include, so the toggle would be dead in `missing`, `expired`, `used`, `locked`, `unavailable` and `unclaimed`. That file holds only the payment logic.

### 5.3 Layout (phone first, WhatsApp in-app browser)

- **Layout.**
  - One column, `width: min(440px, 100%)`, 16px side gutter, no horizontal scroll.
  - Every button is at least 48px tall and full width.
  - Inputs have 16px lettering (no iPhone zoom).
- **Colours.** The site's tokens (`--surface`, `--line`, `--text`, `--muted`, `--a`, `--a-ink`, `--danger`, `--radius`), so light and dark follow `data-theme`.
- **Card fields.** They restyle on a theme change through a `MutationObserver` on `data-theme` calling `card.update({style: resolveCardStyle()})`, copied from `billing.blade.php:2480-2491` together with its `resolveCardStyle`.
- **Arabic (RTL).**
  - `dir` comes from the locale.
  - The email input and every amount are `dir="ltr"`, and amounts are wrapped in U+2066…U+2069 (as `checkoutDiscountTerms` :2369).
  - The plan name comes from `Plan::getLocalizedName`.
  - Stripe's frames are LTR by themselves.
  - The wallet's words follow `document.lang` (wallet-button.blade.php:63).
- **Order in the `pay` state:**
  1. **Plan box:**
     - `pay_link.plan_monthly|plan_yearly` ("Pro · monthly");
     - the price, big (`amount_formatted` + `price_month|price_year`);
     - `pay_link.charged_as` (`base_usd_formatted`) when `is_converted`;
     - the offer sentence (`quote.offer`) when present;
     - `pay_link.renews_monthly|renews_yearly`.
  2. **Wallet:** `<x-wallet-button id="wallet" />` when `walletCents > 0`. Its own "or pay by card" divider (`ui.billing.wallet_or_card`) follows it.
  3. **Email step:**
     - label `pay_link.email_label`;
     - `<input type="email" inputmode="email" autocomplete="email" dir="ltr" maxlength="255">` holding `prefill`;
     - hint `pay_link.email_hint`;
     - button `pay_link.continue`.

     After `new`, the step becomes one line: the email, then a `pay_link.change` button that opens the step again.
  4. **Existing panel** (hidden):
     - `pay_link.existing_title`, `existing_body`;
     - a `<form method="POST" action="{{ route('billing.pay-link.sign-in', $token) }}">` with `@csrf`, a hidden `email` and the button `pay_link.existing_button`;
     - a text button `pay_link.other_email`.
  5. **Card section** (hidden until the email is `new`):
     - `<x-card-fields id="card" />`;
     - `#card-error` (`role="alert"`);
     - Pay button `pay_link.pay` (`:amount` = `amount_formatted`);
     - `pay_link.secure_note` in small text.
  6. **Message line** `#pay-message` (`role="alert" aria-live="polite"`).
  7. **Egypt line** (F5, E22): `pay_link.egypt_plain`, a plain link to the register URL, with no `:methods`. The methods are named only by a later change, after the owner's yes (§7, §11.9).
  8. **Terms:** `@include('components.auth.legal')`, the same "By continuing, you agree…" line as sign-up (lang/en/design.php:10).
- **`success`:**
  - a check icon, `pay_link.success_title`, `pay_link.success_body` (`:plan`);
  - an account box: `pay_link.your_account`, the email (`<bdi dir="ltr">`) and, when `can_change`, a Change button that opens a small form (email input, `pay_link.change_save`, `pay_link.cancel`, a message);
  - `pay_link.confirm_sent` (`:email`) and `pay_link.next_sign_in`;
  - the primary button `pay_link.open_studio` → `route('dashboard')`.

  The success JSON fills the same markup, by element ids, when it arrives without a reload.
- **`pending`:** a spinner and `pay_link.pending`. After 2 minutes, `pay_link.pending_long`.
- **Final states** (`missing`, `expired`, `used`, `locked`, `unavailable`, `unclaimed`): a title, one sentence and one button:
  - `expired`, `unavailable`, `locked`, `missing` → `pay_link.see_plans` → `route('pricing')`;
  - `used` → `pay_link.sign_in` → `route('login')`;
  - `unclaimed` → `route('contact')` with `pay_link.contact`.

  The page never shows an email in these states.
- **Names.** The page's own text names no company: not WhatsApp, not the payment processor, not Google or Apple, and not InstaPay or Vodafone Cash (E22). The wallet buttons are drawn by Stripe and carry their own marks.

### 5.4 `<x-wallet-button>` (edit, additive and backward compatible)

`resources/views/components/wallet-button.blade.php`:

- **New option `emailRequired: true`.** The `click` handler is registered when `options.onOpen` or `options.emailRequired` is set (today only `onOpen`, :168):

  ```js
  button.on('click', function (event) {
    if (typeof options.onOpen === 'function') options.onOpen();
    event.resolve(options.emailRequired ? { emailRequired: true } : {});
  });
  ```

- **`billingDetails` may be a function.** In `confirm` (:171-186):

  ```js
  var wallet = event.billingDetails || {};
  var details = typeof options.billingDetails === 'function' ? options.billingDetails(wallet) : (options.billingDetails || {});
  // ... createPaymentMethod({ elements, params: { billing_details: details } })
  // ... options.onConfirm(id, null, { email: String(wallet.email || ''), name: String(wallet.name || '') })
  ```

- The doc comment at :1-10 lists the two new options.
- The checkout and the extra-credits dialog pass neither, so they behave exactly as before.

On the pay page:

```js
ListenWalletButton(stripe, 'wallet', {
  mode: 'subscription', amount: cfg.walletCents, emailRequired: true,
  // The email typed and checked first wins; otherwise the wallet's own.
  billingDetails: function (w) { return { email: lockedEmail || w.email || undefined, name: w.name || undefined }; },
  onConfirm: function (pm, error, details) { /* error → message; else payWith(pm, lockedEmail || details.email, details.name, true) */ },
}).show(true);
```

`price_changed` calls `wallet.setAmount(quote.wallet_cents)` (:203-214).

### 5.5 Page script (`pay-link/script.blade.php`)

The script is vanilla and inline, and runs after `DOMContentLoaded`. Its config is `const cfg = @json([...])`:

- the routes: `email`, `pay`, `finish`, `change`;
- `stripeKey`;
- `quote` (`fingerprint`, `base_usd_cents`, `amount_formatted`, `offer`);
- `walletCents`, `state`, `account`, `needsSignIn`;
- `i18n` (the strings the JS shows);
- `declineCodes` = `CardDecline::CODES` (the checkout reads that list the same way: "The page reads this list too", CardDecline.php:23).

Functions:

- **`post(url, body)`.** `fetch(url, {method:'POST', credentials:'same-origin', headers:{'Content-Type':'application/json', Accept:'application/json', 'X-CSRF-TOKEN': meta}, body: JSON.stringify(body)})` → `{status, data}`.
- **Email step.**
  - `new` → lock the email, show the card section, focus the card number.
  - `existing` → show the existing panel, with the hidden input filled.
  - 422 → field error. 429 → message. 410 → `location.reload()`.
- **Card.**
  1. If the email is not locked yet, run the email step first.
  2. `stripe.createPaymentMethod({type:'card', card: cardForm.card, billing_details: {email}})`, as `collectCardPaymentMethod` (billing.blade.php:2496-2511). A Stripe error goes to `#card-error`.
  3. `payWith(pm, email, null, false)`.
- **`payWith(pm, email, name, wallet)`.**
  1. Busy (`pay_link.paying`, button disabled), then `post(pay, {email, payment_method: pm, quote: cfg.quote.fingerprint, amount: cfg.quote.base_usd_cents, name, wallet})`.
  2. By the answer:
     - 200 `success` → `showSuccess(data)`.
     - 402 → busy `pay_link.bank_check`; `await stripe.confirmCardPayment(secret, {payment_method: pm})` (whatever its result) → `finishLoop()`.
     - 202 → `finishLoop()` (the intent is `processing`).
     - 409 `existing` → the existing panel. 409 `price_changed` → update the plan box, the Pay label, `cfg.quote` and the wallet amount, then show the message. 409 other → the message. 409 `signed_in` → `location.href = redirect`.
     - 422 `declined` → the message, "Use another card" (clear the card fields). `locked` → `location.reload()`.
     - 410 or 403 → `location.reload()`. 429 or other → the message.
- **`finishLoop()`.** `post(finish, {})` 5 times 2 seconds apart, then every 5 seconds until 2 minutes have passed. The page shows `pay_link.pending` ("Your payment went through…") only on a 202. Until then it shows `pay_link.bank_check`. By the answer:
  - 200 `success` → `showSuccess`;
  - 202 → show `pay_link.pending`, go on;
  - 402 `requires_action` → stop polling. Show `pay_link.bank_not_done` ("Your bank has not confirmed the payment yet. Nothing was charged.") and a `pay_link.confirm_bank` button. The button re-runs `stripe.confirmCardPayment(secret, {payment_method: pm})` and then `finishLoop()`. It is a button, not a loop, so a closed bank window is never reopened without a tap;
  - 422 `declined` → as above;
  - 409 `not_paid` → show the card again;
  - 403/410 → reload;
  - after 2 minutes → `pay_link.pending_long`. It is shown only when the last answer was a 202.
- **On load.** `state === 'pending'` → `finishLoop()`. `state === 'success'` with `needsSignIn` → `post(finish)` once (it signs in, and the page stays).
- **Change.** `post(change, {email})` → update the shown email and the `confirm_sent` line, then show `pay_link.change_done`. Errors go under the field.
- **No conversion tracking.** No `gtag`, no `purchase_event_code`, no `newAdsEventId` (E8). The server records the ads.

### 5.6 Strings: `lang/en/pay_link.php` and `lang/ar/pay_link.php` (new, the same keys)

| key | en | ar |
|---|---|---|
| `title` | Pay for :plan · Listen | ادفع اشتراك :plan · إسمع |
| `button` | Pay now | ادفع الآن |
| `plan_monthly` | :plan · monthly | :plan · شهري |
| `plan_yearly` | :plan · yearly | :plan · سنوي |
| `price_month` | a month | في الشهر |
| `price_year` | a year | في السنة |
| `charged_as` | Charged as :usd | يُخصم :usd |
| `renews_monthly` | Renews every month until you cancel. You can cancel anytime from your account. | يتجدد كل شهر حتى تلغيه، ويمكنك الإلغاء في أي وقت من حسابك. |
| `renews_yearly` | Renews every year until you cancel. You can cancel anytime from your account. | يتجدد كل سنة حتى تلغيه، ويمكنك الإلغاء في أي وقت من حسابك. |
| `email_label` | Your email | بريدك الإلكتروني |
| `email_hint` | Your Listen account is made with this email once you pay. | يُنشأ حسابك في إسمع بهذا البريد بعد الدفع. |
| `continue` | Continue | متابعة |
| `change` | Change | تغيير |
| `cancel` | Cancel | إلغاء |
| `pay` | Pay :amount | ادفع :amount |
| `paying` | Paying… | جارٍ الدفع… |
| `bank_check` | Confirm the payment with your bank… | أكّد الدفع مع البنك… |
| `bank_not_done` | Your bank has not confirmed the payment yet. Nothing was charged. | لم يؤكد البنك الدفع بعد، ولم يُخصم أي مبلغ. |
| `confirm_bank` | Confirm with your bank | التأكيد مع البنك |
| `secure_note` | Your card details go straight to our payment provider and never reach Listen. | تذهب بيانات بطاقتك مباشرة إلى مزوّد الدفع ولا تصل إلى إسمع. |
| `existing_title` | This email already has a Listen account | لهذا البريد حساب في إسمع بالفعل |
| `existing_body` | Sign in to continue. The plan you chose waits on the next page. | سجّل الدخول للمتابعة، وستجد الباقة التي اخترتها في الصفحة التالية. |
| `existing_button` | Sign in to continue | سجّل الدخول للمتابعة |
| `other_email` | Use another email | استخدم بريدًا آخر |
| `price_changed` | The price changed since this link was sent. It is now :amount. Nothing was charged. | تغيّر السعر منذ إرسال هذا الرابط، وأصبح :amount. لم يُخصم أي مبلغ. |
| `price_unconfirmed` | We could not confirm the price, so nothing was charged. Please try again in a few minutes. | تعذّر علينا تأكيد السعر، فلم يُخصم أي مبلغ. حاول مرة أخرى بعد دقائق. |
| `busy` | This link is being used to pay in another browser. Try again in a few minutes. | يُستخدم هذا الرابط للدفع في متصفح آخر. حاول مرة أخرى بعد دقائق. |
| `busy_email` | A payment for this email is already going through. Wait a few minutes. | هناك دفعة لهذا البريد قيد التنفيذ. انتظر بضع دقائق. |
| `another_card` | Use another card | استخدم بطاقة أخرى |
| `pending` | Your payment went through. We are finishing your account… | تمّ الدفع. نُكمل إنشاء حسابك… |
| `pending_long` | This takes a little longer. You can close this page: your account is ready in a few minutes, and a link to confirm your email is on its way. | يستغرق هذا وقتًا أطول قليلًا. يمكنك إغلاق الصفحة: سيكون حسابك جاهزًا خلال دقائق، وسيصلك رابط لتأكيد بريدك. |
| `success_title` | You're all set | كل شيء جاهز |
| `success_body` | Your :plan plan is active. | باقة :plan مفعّلة الآن. |
| `your_account` | Your account | حسابك |
| `confirm_sent` | We sent a link to :email to confirm your email. | أرسلنا رابطًا إلى :email لتأكيد بريدك. |
| `next_sign_in` | Next time, sign in with this email. To set a password, choose "Forgot your password?" on the sign-in page. | في المرة القادمة سجّل الدخول بهذا البريد. ولتعيين كلمة مرور اختر «نسيت كلمة المرور؟» في صفحة تسجيل الدخول. |
| `open_studio` | Open the studio | افتح الاستوديو |
| `change_save` | Save | حفظ |
| `change_done` | Done. We sent a new confirmation link to :email. | تم. أرسلنا رابط تأكيد جديدًا إلى :email. |
| `change_taken` | This email already has a Listen account. | لهذا البريد حساب في إسمع بالفعل. |
| `change_closed` | The email can no longer be changed here. | لم يعد ممكنًا تغيير البريد من هنا. |
| `unclaimed_title` | Your payment went through | تمّ الدفع |
| `unclaimed_body` | But we could not add the plan to an account for this email. Our team will refund you within a few days; you do not need to do anything. | لكن تعذّر إضافة الباقة إلى حساب بهذا البريد. سيعيد فريقنا المبلغ إليك خلال أيام قليلة، ولا تحتاج إلى فعل أي شيء. |
| `contact` | Contact us | تواصل معنا |
| `used_title` | This link was already used | استُخدم هذا الرابط من قبل |
| `used_body` | The plan it was for is paid. Sign in to use it. | الباقة التي كان لها مدفوعة. سجّل الدخول لاستخدامها. |
| `expired_title` | This link has expired | انتهت صلاحية هذا الرابط |
| `expired_body` | Links to pay last 7 days. You can still choose your plan on the plans page. | تبقى روابط الدفع صالحة 7 أيام. ويمكنك اختيار باقتك من صفحة الباقات. |
| `locked_title` | This link was stopped | أُوقف هذا الرابط |
| `locked_body` | After several declined payments this link stopped working. Nothing more was charged. | بعد عدة محاولات دفع مرفوضة توقف هذا الرابط عن العمل، ولم يُخصم أي مبلغ آخر. |
| `unavailable_title` | This plan can't be bought from this link now | لا يمكن شراء هذه الباقة من هذا الرابط الآن |
| `unavailable_body` | See today's plans and prices on the plans page. | اطّلع على الباقات والأسعار الحالية في صفحة الباقات. |
| `missing_title` | This link doesn't work | هذا الرابط لا يعمل |
| `see_plans` | See plans | عرض الباقات |
| `sign_in` | Sign in | تسجيل الدخول |
| `egypt_plain` | Other ways to pay in Egypt | طرق دفع أخرى في مصر |
| `card_again` | For your safety, enter your card to pay this time. | لأمانك، أدخل بطاقتك لإتمام هذا الدفع. |
| `whatsapp_paid` | Your payment went through and your Listen plan is active. Thank you! | تمّ الدفع وباقتك في إسمع مفعّلة الآن. شكرًا لك! |
| `transcript` | Pay now · :plan, :cycle | زر الدفع · :plan، :cycle |
| `errors.generic` | Something went wrong, so nothing was charged. Please try again. | حدث خطأ، فلم يُخصم أي مبلغ. حاول مرة أخرى. |
| `errors.email` | Enter a valid email address. | أدخل بريدًا إلكترونيًا صحيحًا. |

The decline messages reuse `ui.billing.decline_*` (lang/en/ui.php:707-710), the disposable-address message reuses `ui.backend.auth_disposable_email`, and the throttle message reuses `ui.backend.auth_too_many_attempts`.

`button` is at most 20 characters in both languages: Meta's `display_text` limit (§6.7).

---

## 6. The agent side

### 6.1 Where the tool lives

- **Declared** only in `AgentChats::answer` (app/Services/Agents/AgentChats.php:691-783), right after the `end_call` filter (:711). The condition is `PayLinks::offeredIn($agent, $conversation, $inApp)`:
  - a house agent whose owner is an admin;
  - a written channel (`chat`, `chat_link`, `whatsapp`);
  - not `$inApp` and no `reservation['app']`;
  - on WhatsApp, the `pay_link_id` column exists;
  - the kill switch is on, the server may act on customers (E14), the decline breaker is not tripped (E18), and something is sold.
- **Never** in `LiveSession::tools` (LiveSession.php:61-122). That list is shared with voice calls and Gemini Live's setup (:50).
- **Run** only in `AgentChats`, by a new `runTool()`. It is never in `AgentCalls::tool`: the live-call endpoint `agent-api.tool` runs whatever name a call's browser sends (AgentCallController.php:394-403). A `pay_link` sent there falls through to `['result' => 'unknown_tool']` (AgentCalls.php:743).

### 6.2 Declaration (`PayLinks::declaration()`)

```php
[
    'name' => 'pay_link',
    'description' => 'Send the customer a "Pay now" button for a Listen plan, once they have chosen the plan and whether to pay monthly or yearly and want to pay or subscribe. The button opens Listen\'s own payment page: they enter their email and pay there, and their account is made once they pay. One plan at a time. Never write a link yourself: the button is sent with your reply by itself.',
    'parameters' => [
        'type' => 'OBJECT',
        'properties' => [
            'plan' => ['type' => 'STRING', 'enum' => $slugs, 'description' => 'The plan they chose, by its code (the codes are in your instructions under "# Paying for a plan").'],
            'cycle' => ['type' => 'STRING', 'enum' => ['monthly', 'yearly'], 'description' => 'How they chose to pay: monthly or yearly.'],
            'language' => ['type' => 'STRING', 'enum' => ['ar', 'en'], 'description' => 'The language the customer writes in: the payment page opens in it.'],
        ],
        'required' => ['plan', 'cycle'],
    ],
]
```

- `$slugs` are the `sellable()` plans, ordered by `price_cents`, so the declaration's words are the same from one reply to the next. Claude reads tools before the system prompt, and the cache needs them stable.
- `ClaudeChat::toolsFrom` (ClaudeChat.php:332-339) converts it unchanged: it keeps `enum` and `required` and lowercases the types.

### 6.3 `AgentChats` edits (app/Services/Agents/AgentChats.php)

1. **In `answer()`.** Before the `$system = AgentInstructions::build(…)` line (:694), decide once:

   ```php
   // Listen's own agent in a written chat, never in the apps, may send a "Pay now" button
   // (App\Services\Billing\PayLinks); the rule for it is part of its instructions only then.
   $payLinks = app(PayLinks::class);
   $payDeclaration = $payLinks->offeredIn($agent, $conversation, $inApp) ? $payLinks->declaration() : null;
   $system = AgentInstructions::build($agent, true, $whatsapp ? AgentInstructions::WHATSAPP : AgentInstructions::SITE, $payDeclaration !== null);
   ```

   After the tool list (:711): `if ($payDeclaration !== null) { $tools[] = $payDeclaration; }`. The `$declared` list (:715) then holds `pay_link` only when it is declared.
2. **Both call sites** (:766 Gemini, :856 Claude): replace `$this->calls->tool($conversation, $call['name'], $call['args'])` with `$this->runTool($conversation, $call['name'], $call['args'])`. Keep `rescue` and the `$declared` guard as they are.

   ```php
   /** A chat's tool: pay_link is a chat's own (PayLinks), any other is run as in a call (AgentCalls::tool). */
   private function runTool(AgentConversation $conversation, string $name, array $args, string $network = ''): array
   {
       return $name === 'pay_link'
           ? app(PayLinks::class)->forAgent($conversation, $args, $network)
           : $this->calls->tool($conversation, $name, $args);
   }
   ```

   **The visitor's network address** (E18): `AgentCallController::chatMessage` (:620) adds `'network' => hash('sha256', (string) $request->ip())` to `reply()`'s context, next to `'app'`. `reply()` passes it to `answer()` (a new last parameter, `string $network = ''`), and `answer()` passes it to `claudeAnswer()` and both `runTool()` calls. WhatsApp's `reply()` call (WhatsAppReplies.php:247) passes none: the thread is the visitor there.

3. **Links, kept apart and merged** (:769-773 and :859-863). Keep the `show_links` branch exactly as it is (it replaces `$links`). Add a second one:

   ```php
   } elseif ($call['name'] === 'pay_link' && ! empty($heard['links'])) {
       // One "Pay now" button a reply (the latest asked); the model never hears its address.
       $pay = array_values((array) $heard['links']);
       unset($heard['links']);
   }
   ```

   - Set `$pay = []` next to `$links = []` (:714 and :806).
   - The two word-returns (:751 and :843) return `'links' => array_merge($links, $pay)`.
   - In `claudeAnswer`, `$ran[...] = $heard` (:858) still runs **before** the links are taken off. So a fallback to today's model that repeats the call reuses Claude's result, links included, through `toolKey`, and mints nothing new.
4. **`toolKey`** (:880-899). Add a branch so that Claude's call and today's model's match whatever language each wrote:

   ```php
   } elseif ($name === 'pay_link') {
       $args = ['plan' => mb_strtolower(trim((string) ($args['plan'] ?? ''))), 'cycle' => mb_strtolower(trim((string) ($args['cycle'] ?? '')))];
   }
   ```

   `mint()` is also idempotent per visitor, plan and cycle, so even a different key never makes a second token.
5. **The transcript** (:443-445). The links turn becomes

   ```php
   ['role' => 'agent', 'kind' => 'links', 'text' => PayLinks::transcriptText($answer['links']), 'links' => PayLinks::forTranscript($answer['links']), 'at' => $at]
   ```

   For a reply without a pay item, `transcriptText` returns `implode("\n", urls)`, exactly as today.
6. **A reply given again** (:359-361): `$links = PayLinks::withUrls($links);`. The same URL comes back, rebuilt from `token_encrypted`. A link that can no longer be paid is left out.
7. **The model never sees links turns** (`history()`, :927). It knows the button went out from its own words ("I've sent you the Pay now button") and from the cap and idempotency.

### 6.4 Instructions

**`AgentInstructions::build`** (app/Support/Agents/AgentInstructions.php:51) gains `bool $payLinks = false` as its 4th parameter. Every existing caller keeps the default:
- AgentCost.php:104 and :254;
- LiveSession.php:30;
- the tests.

In the house block, right after `# Names` (:205-208), still before `# Today` (:309-314), add:

```php
// Listen's own agent sells a plan itself in a written chat (App\Services\Billing\PayLinks). Fixed
// words, before "# Today": the start of the instructions stays the same from one reply to the next
// (ClaudeChat::systemFrom caches it). Only when the tool is given: never in a call or in the apps.
if ($payLinks && $agent->setting('house')) {
    $lines[] = '';
    array_push($lines, ...HouseAgent::payLinkRules());
}
```

The switch comes from `answer()`, never from `InApp::active()`. The WhatsApp reply runs in Meta's request or the console, where `InApp` cannot see the customer (map:agents risk "AgentInstructions::build cannot see $inApp").

**`HouseAgent::payLinkRules(): array`** (new, app/Support/Agents/HouseAgent.php). It returns fixed English lines, like the other house sections. The plan codes are read from `PayLinks::sellable()` and named with `$plan->name` and `self::arabicPlan($plan)` (:226, public).

```
# Paying for a plan (the pay_link tool)
- When someone has chosen a Listen plan and whether to pay monthly or yearly, and wants to pay or subscribe, call the pay_link tool with that plan, that billing and the language they write in. It sends a "Pay now" button with your reply by itself: never write a link or a web address yourself, and never say where the button sits (above or below).
- If they have not said which plan or which billing yet, ask (one question at a time); when they are unsure, help them choose from the facts first. Send the button once they have chosen.
- After the tool, say in one or two short sentences what its answer tells you to: the price exactly as it writes it (in their currency; the payment page shows the exact amount before they pay), and nothing about the price beyond it.
- Asked again for the same plan and billing, call the tool again with the same choice: the same button comes back. One plan at a time.
- The payment page asks for their email and takes a card or the phone's wallet. If that email already has a Listen account, the page asks them to sign in, and the usual checkout continues there; a member who changes plan pays only the difference.
- In Egypt, the payment page also offers InstaPay or Vodafone Cash, after making an account.
- Buying a plan is not a problem with a payment: send the button yourself. A problem with a payment already made (a charge, a refund, a card refused on their account) goes to the team, as your steps say.
- Never ask for card details in the chat: the payment page takes them.
Plan codes for the tool:
- Starter (ستارتر): starter
- Pro (برو): pro (monthly only)          ← "(monthly only)" when the plan has no yearly price
```

These are fixed words, not `HouseAgent::texts()`: an agent whose words the owner edited would never get new `texts()` (HouseAgentCommand.php:93, 109-111).

The ways to pay named here (card, the phone's wallet, InstaPay, Vodafone Cash) are what the house facts already name (CLAUDE.md, twelfth exception). No other company is named.

**`AgentInstructions::chatSafety(Agent $agent, bool $payLinks = false)`** (:367-386). `build()` passes `$payLinks` through (:304). With `$payLinks` the money line (:379-380) reads:

```
- Never ask a customer to send money, transfer to an account, buy gift cards or vouchers, or install an app. The one way to pay you ever offer is Listen's own "Pay now" button (the pay_link tool), once a customer has chosen a plan; never any other link, account or way.
```

It is followed by:
- with links: ` The only links you give are {business}'s own (show_links), when they ask for them, and that button.`
- without: ` Never write a link: that button is added by itself.`

Without `$payLinks` the line is unchanged, character for character, so existing tests and cached prompts stay the same.

**The links section** (:276-282): when `$payLinks`, add to the end of the chosen sentence: ` The "Pay now" button is not one of these links: it comes only from the pay_link tool.`

**The cache.** Everything added sits before `# Today`, and the flag is fixed per agent and channel. The cached start changes only when the plans change. The price the tool gives arrives in the tool result, never in the system prompt (map:agents risk on the cache).

### 6.5 What the model hears (`PayLinks::forAgent`)

See §3.4 for the table. An English `sent` example, as JSON in the tool result, after `links` was taken off:

```json
{"result":"sent","plan":"Pro","billing":"monthly","price":"about EGP 450 a month","offer":"30% off your first month, then EGP 640/month.","say":"A \"Pay now\" button for the Pro plan, paid monthly, is sent with your reply. In one or two short sentences, in the customer's language: say the price is about EGP 450 a month (the payment page shows the exact amount in their currency before they pay), that 30% off your first month, then EGP 640/month, that the page asks for their email and takes a card or the phone's wallet, and that their Listen account is made once they pay. If they already have a Listen account, the page asks them to sign in first. Never write a link or a web address, and never say where the button sits."}
```

Every string is built from `quote()` and plain words. No URL, token, email or company name is ever in it. `quote()` runs under the link's locale (§3.4), so an Arabic `language` gives the price, the offer and the plan name in Arabic, formatted exactly as the `/ar/pay` page shows them, even though the tool runs in agent-api, Meta's webhook or the console, where the app's locale is `en`.

A test checks that `json_encode($result)` without `links` has no `http`, `/pay/`, `whatsapp` or `stripe` (case-insensitive).

### 6.6 Website widget (`public/js/agent-widget.js`, shared with every member's site)

These are additive branches only. Members' links render byte for byte as before.

- **CSS**, after `.lva-link svg` (:146). Listen's own "Pay now" is a `<button>`, so it also drops the browser's button look:

  ```js
  /* Listen's own "Pay now" button (pay_link): filled, in the page's language; members' links stay outlined. */
  '.lva-link.is-pay{width:100%;font-family:inherit;cursor:pointer;-webkit-appearance:none;appearance:none;justify-content:center;min-height:44px;background:var(--a);border-color:var(--a);color:var(--a-ink) !important;direction:inherit;text-align:center;font-size:14.5px;font-weight:800}',
  '.lva-link.is-pay:hover{background:var(--a-2);border-color:var(--a-2)}',
  '.lva-link.is-pay svg{stroke:currentColor}',
  ```

- **`ICONS`** (:290): add `card: '<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 10h18"/></svg>'`.
- **Listen's own pay item is a button, and its address is never written into the page.** The house widget runs on home, pricing, samples, agents-landing, contact and `seo.*` (scripts.blade.php:1334-1340). All of these are in `Clarity::PUBLIC_PAGES` (Clarity.php:43), which records them for visitors not signed in, open shadow roots included (the widget's is open, agent-widget.js:475). The same pages run the analytics, the pixel and custom head code (seo.blade.php:43-47). A recorder or tag keeps a link's `href` and the address of a clicked link. The token in that address pays the plan (whoever holds it can pay first, so the payer gets `busy` or `used`) and shows whether it was paid. So the pay item carries no `href`, no `data-*` and no `title`, and its words are its label, never the address. The address lives only in a closure.
- **`linksLine(t)`** (:1359-1389), inside the loop, just before `var a = el('a', 'lva-link');`. The member branch after it is unchanged, byte for byte. Members' links never carry `network: 'pay'`: their networks are `AgentLinks::NAMES` plus `page` (AgentLinks.php:26-29, :165):

  ```js
  // Listen's own "Pay now" (pay_link): a button whose address is never in the page (payItem). An item
  // marked 'pay' that is not Listen's own pay page is not drawn at all, never as a link with its address.
  if (l.network === 'pay') { var p = isPayItem(l) ? payItem(l) : null; if (p) n.appendChild(p); return; }
  ```

- **Two new functions**, next to `linksLine`:

  ```js
  // Only Listen's own pay page gets the "Pay now" button: sessionStorage can be written by any
  // script on a member's page (:1428-1429), so an item merely marked 'pay' proves nothing.
  function isPayItem(l) {
    var url = String(l.url || '');
    return l.network === 'pay' && !!ctx.origin && url.indexOf(ctx.origin + '/') === 0
      && /^\/(ar|en)\/pay\/[A-Za-z0-9]{48}$/.test(url.slice(ctx.origin.length));
  }
  // Listen's own "Pay now". A button, never a link: the pages the house agent answers on are
  // recorded and run tags that keep a link's address, and this address pays the plan. It lives
  // only in this closure; the button carries no href, data-* or title, and its words are the
  // label, never the address (an item without a label is not drawn).
  function payItem(l) {
    var label = typeof l.label === 'string' ? l.label.trim() : '';
    if (!label) return null;
    var url = String(l.url), b = el('button', 'lva-link is-pay');
    b.type = 'button';
    b.dir = 'auto';
    b.setAttribute('data-clarity-mask', 'True');
    b.innerHTML = ICONS.card;
    b.appendChild(el('span', '', label));
    b.addEventListener('click', function () {
      // Not window.open's "noopener": with it the call always answers null, so a blocked tab could
      // not be told apart and the chat page would be sent away too. The tab is Listen's own page;
      // its tie back to this one is cut by hand.
      var w = null;
      try { w = window.open(url, '_blank'); } catch (e) {}
      if (w) { try { w.opener = null; } catch (e) {} } else { location.assign(url); }
    });
    return b;
  }
  ```

  - `data-clarity-mask` is the repo's own way to hide an element from the recordings (header.blade.php:179). The button's words hold no secret, so this is only a second guard.
  - **The Referer.** Without `noreferrer`, the pay page's request carries the chat page's address (for example `/en/pricing`), which holds no token. Nothing on the pay page's GET stores it: no middleware reads the Referer (app/Http/Middleware), and `capture` passes its own `source_url` (§3.4).
  - Keyboard and screen readers get a button named by its label. A middle click or "open in new tab" does nothing on a button. That is accepted.
- **After a reload.** `loadChat` (:1436-1442) already keeps `url`, `label` and `network`, so the button comes back through the same `isPayItem`/`payItem`. `answered()` (:1630-1652) needs no change: the item has an `https` URL, and it goes to `linksLine`.
- **Origin.** `ctx.origin` is Listen's own address, the one the widget calls the agent API on (:1433, :1580). The pay URL is built from `config('app.url')` (E3). The two are the same on live. If they ever differ (www or not), the item fails `isPayItem` and is not drawn. It is never drawn as a link with the address in its `href`. The visitor then gets no button, which is safe but loses the sale, so a read-only check on live that the two match is a switch-on condition (§10 Part D step 7). A test asserts that the button needs both the origin and the path.

**What this covers, and what it does not.** A recorder, or a tag that reads the page's elements and clicks, can no longer see the address. The pay URL still sits in the visitor's own `sessionStorage` for up to an hour (:1421-1424) and in the widget's JSON answer. A recorder of the page does not read either. A script on the page that reads `sessionStorage` on purpose could. The scripts on these pages are the owner's own choices (the analytics, the pixel, custom head code), and none is known to read storage. Accepted, and named here so it is not forgotten.

### 6.7 WhatsApp

**`WhatsAppCloud`** (app/Services/WhatsApp/WhatsAppCloud.php):
- `public const MAX_BUTTON_BODY = 1024;` and `public const MAX_BUTTON_LABEL = 20;`.
- Pull the recipient lines (:59-63) into `private function recipient(WhatsAppThread $thread): ?array` (`['to' => '+'.digits]` or `['recipient' => bsuid]`). `sendText` uses it, unchanged in behaviour.
- New:

  ```php
  /**
   * Words with one button that opens a web page (Meta's cta_url message): Listen's own "Pay now". A
   * free-form message, so only inside the 24-hour window, like a text. The body is cut to Meta's 1024
   * characters and the button's words to 20; the address is never in the words, so no preview fetches it.
   *
   * @return array{ok: bool, id?: string, error?: string, final?: bool}
   */
  public function sendCtaUrl(WhatsAppNumber $number, WhatsAppThread $thread, string $body, string $label, string $url): array
  ```

  - An empty body → `['ok' => false, 'error' => 'empty', 'final' => true]`.
  - A URL not `^https://` → `'bad_url'` (final).
  - The body is cut as `sendText` cuts (`mb_substr(0, 1023).'…'`). The label is `mb_substr(trim, 0, MAX_BUTTON_LABEL)`.
  - The payload:

    ```php
    ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual'] + $to + [
        'type' => 'interactive',
        'interactive' => ['type' => 'cta_url', 'body' => ['text' => $body],
            'action' => ['name' => 'cta_url', 'parameters' => ['display_text' => $label, 'url' => $url]]],
    ]
    ```

  - The same `post()` (:186-213), and the same `messages.0.id` handling as `sendText`.

**`WhatsAppReplies`** (app/Services/WhatsApp/WhatsAppReplies.php):
- `public const LISTEN = 'listen';`, a message from Listen itself after a payment. It is a `sent_by` of at most 8 characters (migration :86).
- **`answerOnce`**, the OUT row (:302-311). One row for each reply, so the ceilings and `newerReply` (:360-364) see one agent reply, as now:

  ```php
  [$pay, $others] = self::splitPay((array) ($result['links'] ?? []));   // the first item with network 'pay' and a pay_link id
  $button = $pay !== null && WhatsAppMessage::keepsPayLink();
  // ...create([
  //   'type' => $button ? 'interactive' : 'text',
  //   'body' => $button ? self::buttonText($reply, $others) : self::replyText($reply, $others),
  // ] + ($button ? ['pay_link_id' => (int) $pay['pay_link']] : []) + [...as today])
  ```

- **`replyText`** (:785-800) skips items whose `network` is `pay`. A pay URL can never reach a text body, where preview would fetch it (:853).
- **`buttonText(string $reply, array $others): string`** (new, private static). Never cut inside an address. Meta links the URLs in a `cta_url` body, and a reply can be up to 2000 characters (AgentChats.php:1254):
  1. `$urls` = the other links' URLs, as `replyText` collects them (:785-800).
  2. `$room = MAX_BUTTON_BODY - mb_strlen("\n\n".implode("\n", $urls))`. When `$room < 200`, drop URLs from the end until it is not.
  3. The words: `trim($reply)`. When longer than `$room`, cut at the last whitespace before `$room - 1` (if that is within the last 80 characters, else at `$room - 1`) and add `…`.
  4. The words, then the whole URLs, one a line.
- **`send()`** (:853):

  ```php
  $sent = $out->type === 'interactive' && WhatsAppMessage::keepsPayLink() && $out->pay_link_id
      ? $this->sendPayButton($number, $thread, $out)
      : $this->cloud->sendText($number, $thread, (string) $out->body, preg_match('#https?://#i', (string) $out->body) === 1);
  ```

  `sendPayButton()` (new, private):
  - `$link = PayLink::ready() ? PayLink::find($out->pay_link_id) : null`, and `$url = $link?->url()`.
  - No URL, or the link can no longer be paid (`! $link->payable()`: claimed, expired or locked by the time the row goes out) → `sendText($number, $thread, (string) $out->body, false)`. The words still go out, with no button, as the website's `withUrls` leaves such links out.
  - Otherwise `$sent = sendCtaUrl($number, $thread, (string) $out->body, PayLinks::buttonLabel($link->locale), $url)`.
  - **Meta refused the button's form.** `$sent` is final with error `100`, `131008`, `131009`, `131051` or `135000` (the message-format refusals in WhatsAppCloud.php:28-34). The number's tier may not allow `cta_url`. Then send the same row once more, as text: `sendText($number, $thread, $out->body."\n\n".$url, false)`, with the link preview off, so nothing fetches it.
    - `whatsapp_messages.body` keeps the words without the URL (E4). It is still one row and one wamid.
    - Log it by id: `WhatsAppLog`/`Log::warning('WhatsApp: the Pay now button was refused; sent as text.', ['message' => $out->id, 'error' => …])`.
    - It is never done for `131047` (the window closed: text fails too), `no_recipient`, `no_token`, `timeout` or `unreachable`.

  Everything else in `send()` stays: claim, access, window, retries, `notCharged`. The minute sweep re-sends a queued agent row through `send()` (:1107-1131), so the same button goes out.
- **`earlier()`** (:670-671): an OUT row with `pay_link_id` reads `body.' (sent with a "Pay now" button)'`. The model in a later conversation knows a button went out, never its address.

**`WhatsAppMessage::preview()`** (app/Models/WhatsAppMessage.php:118-128): `type === 'interactive' && pay_link_id` → `'[Pay now button] '.words`. This is admin only. The owner's page (`AgentWhatsApp::line`) shows `body`, which holds no URL.

**Language.** One number answers as Raed or Sara (one agent per number). The link and its button follow the tool's `language` argument, the customer's language, and fall back to the agent's. A link reused for the same plan and cycle in another language takes the new `locale` (§2.4, §3.4 `mint`), so `$link->url()` and `buttonLabel($link->locale)` follow it.

**The 24-hour window.** The button is part of the reply, so it is sent inside the window, as every reply is. Meta answers 131047 outside it, which is already final (WhatsAppCloud.php:34).

### 6.8 Post-payment confirmation on WhatsApp (`PayLinks::afterClaim`, Part C)

```php
public function afterClaim(PayLink $link): void
{
    // Never from a server that may not act on customers (E14), and never once the admin pressed
    // "Stop all WhatsApp replies now" or stopped the agents: send() checks those only for agent rows (:834).
    if ($link->channel !== AgentChats::WHATSAPP || ! $link->whatsapp_thread_id || ! WhatsAppAccess::ready()
        || ! LiveServer::allowsCustomerActions() || WhatsAppAccess::stopped() || AgentAccess::callsStopped()) {
        return;
    }
    $thread = WhatsAppThread::query()->find($link->whatsapp_thread_id);
    $number = $thread?->number;
    // Only while WhatsApp allows a free-form message (24 hours from the customer's last), and only
    // where the business may write: a short line, with no email, price or account detail.
    if (! $thread || ! $number || ! $thread->windowOpen() || ! $number->isOn() || ! WhatsAppAccess::allows($number->user)) {
        return;
    }
    $out = WhatsAppMessage::query()->create([
        'whatsapp_thread_id' => $thread->id, 'direction' => WhatsAppMessage::OUT, 'type' => 'text',
        'body' => (string) __('pay_link.whatsapp_paid', [], $link->locale),
        'sent_by' => WhatsAppReplies::LISTEN, 'status' => WhatsAppMessage::QUEUED,
    ]);
    $replies = app(WhatsAppReplies::class);
    if ($replies->send($out)) {
        $replies->businessWrote($thread, $out);   // kept in the agent's open conversation, if one is open
    }
}
```

- **When it runs.** After the response on an HTTP request (the payer's `pay`/`finish`, or Stripe's webhook), inline in the console sweep (§3.5 finish step 15). Meta's call never delays the payer's answer or Stripe's 2xx.
- **Neutral sender.** `sent_by = 'listen'` pauses nothing (unlike `ownerReply`, :986).
- **No supersede.** `newerReply` counts only `agent` rows (:363), so it never supersedes the agent's queued reply. It does not count against the customer's ceilings (:480-486).
- **Sent once.** A non-agent row is never retried (:866-867). The sweep fails it as `interrupted` if its sender died (:1099-1101). This is a best-effort notice, on purpose.
- **Website chat:** nothing is sent (decision).
- **Labels.** Every place that names a sender learns `listen`, so the row is never shown as the owner's own words:
  - `WhatsAppThreadResource::who()` (:397-402): `WhatsAppReplies::LISTEN => 'Listen, after a payment'`.
  - `turns.blade.php` shows a note turn whose `by` is `listen` with the tag "after a payment" instead of "from the admin" (:50).
  - The owner's pages: `AgentWhatsApp::line()` (app/Support/WhatsApp/AgentWhatsApp.php:237) and `resources/views/agents/show.blade.php:495` map every non-agent, non-phone row to `agents.whatsapp.by.owner` ("You", lang/en/agents.php:857). Both map `WhatsAppReplies::LISTEN` to a new `agents.whatsapp.by.listen`: en "Listen, after a payment", ar «إسمع، بعد الدفع». No company is named.

### 6.9 Admin labels (`resources/views/filament/agents/partials/turns.blade.php`)

- `$toolNames` (:8) gets `'pay_link' => 'sent a Pay now button'`.
- A links turn whose `links` hold a `pay` item is tagged `pay button sent` instead of `links shown` (:53). Its text is `PayLinks::transcriptText`: "Pay now · Pro, monthly". It never holds the URL.
- The owner's page `agents/show.blade.php:490` prints the same text, with no change.

---

## 7. CLAUDE.md line to add

Append it to "## Site content", after the twelfth exception. It records only what the owner approved: the decisions file says the owner approved "card, Apple Pay or Google Pay" on this page (paylinks-decisions.md:25). Naming InstaPay and Vodafone Cash on the Egypt line came from one of Claude's own decisions (paylinks-decisions.md:17). CLAUDE.md is the owner's rule, and a decision of Claude's cannot grant itself an exception. So the line ships neutral (E22), and nothing about it is written as approved.

```
  A thirteenth exception the owner approved (11 December 2026): the Apple Pay and
  Google Pay buttons on the page where a visitor pays the plan Listen's own agents
  (Raed and Sara) sent them a "Pay now" link for (`/pay/{token}`,
  `resources/views/pay-link/show.blade.php`): the same wallet button as the checkout
  (`<x-wallet-button>`, drawn by Stripe), with the email asked for by the wallet.
  The buttons only: no sentence naming them. The page names no other company in
  its text (not WhatsApp, not the payment processor, not the sign-in providers,
  not the ways to pay in Egypt), loads no script but Stripe's, and is never
  served inside the apps (`billing.pay-link.*`).
```

**The Egypt line ships neutral** (`pay_link.egypt_plain`, E22). This branch, its screenshots and the PR preview never show InstaPay or Vodafone Cash on the pay page. The PR body asks the owner (§11.9) among the owner's questions, which come first (§10 Part D step 5).
- **Yes:** a follow-up change, after the yes, switches the line to `pay_link.egypt`. It adds `egypt` ("Pay by :methods instead" / «أو ادفع عبر :methods», with `:methods` = the enabled methods' `ui.billing.payment_method_*` labels) and `or` ("or" / «أو») to both `pay_link.php` files. It also adds this sentence to the exception above in CLAUDE.md, dated with the yes:
  ```
  At the owner's request ({date}): for visitors in Egypt, the checkout's own words for
  InstaPay and Vodafone Cash (`ui.billing.payment_method_*`) on the page's one line
  that leads to sign-up (`pay_link.egypt`), and nowhere else on the page.
  ```
- **No:** nothing changes. The line stays `pay_link.egypt_plain`, and nothing more goes into CLAUDE.md.

---

## 8. Security checklist

Each risk named in the map (gaps, plus the risks of the other five readers), and the part of this design that handles it.

| Risk (map) | Handled by |
|---|---|
| The success page is addressed by token, so whoever holds the link could read the email, press Change and own the account (gaps) | The `success`, `unclaimed` and `pending` states and Change are shown only to `isPayer`: the session nonce, whose sha256 is `pay_links.session_hash`, is set by the first Pay POST. Any other browser gets `used` with no email (§4.3). Change also needs `Auth::id() === user_id` (§3.5). |
| The payer's nonce as a lasting key: a payer who typed someone else's email signs into that person's account after they took it over (review) | E16: one sign-in, within 60 minutes of the claim, only while the email is unconfirmed, no Google or Apple is joined and the password is the one `finish()` set. Otherwise `used`, with no email. Change rotates the password and `remember_token` and ends the other sessions (§3.5 `changeEmail`). |
| A paid subscription cancelled by the site: a retire after a timeout, a `processing` intent counted as a decline, a takeover racing 3-D Secure (review) | E15: outcomes from the intent; `retire()` re-reads, voids first, never cancels `succeeded`/`processing`; nothing is retired once a confirm was sent; decline steps inside `finish()`'s lock with compare-and-clear; binding measured on `touched_at`; a paid link subscription that is cancelled or not on the row becomes `paid_unclaimed` for the refund list (§3.5). |
| A forwarded link puts the forwarder's WhatsApp identity on the payer's account (gaps) | No thread or number is ever stored on the user (decision). `pay_links.whatsapp_thread_id` is used only for the one confirmation line inside the window, with no account details (§6.8). There is no WhatsApp sign-in link. |
| Card testing on a page with no account (gaps, review) | Limits per address and per link (§4.2), `MAX_ATTEMPTS = 6` and `MAX_DECLINES = 3` per link, then `locked`, `IP_DECLINES_DAY = 5` across links, and the site-wide breaker: 10 declines in an hour pause pay links for an hour (E18, §3.5). Every limiter and counter uses `$request->ip()`, never the forwarding headers. Minting is capped per conversation, per visitor, per network address and per day site-wide (§3.4). Stripe Radar rules are a condition of switching on (§10 Part D). |
| Pre-hijack: Google or Apple joins an unconfirmed account without rotating its password (gaps, review) | For pay-link accounts, in this PR (E20): the first Google, Apple or Firebase identity joined, confirmed email or not, rotates `remember_token` and ends the account's other sessions, so the payer of a mistyped email does not share the mailbox owner's account. For every other account, the general fix is an owner point (§11): rotating the password would lock out a member who registered with a password, never confirmed, then used Google. The pay flow itself never joins an existing account: an existing email always goes to sign-in (F3). |
| The mailbox owner (a typo, or a stranger's address) resets the password and charges the payer's saved card (gaps, review) | `email_verified_at` stays null and the confirmation link is sent. `needsCardAgain` refuses saved-card charges in extra credits and in `billing.subscribe` while the email is unconfirmed (the decision) **and** while the card that would be charged is still the pay link's own (E17): the mailbox owner can confirm the email or join with Google without the payer. Change is possible only in the paying session, before confirmation and before Google or Apple is linked. |
| No refund path; a paid guest is attached to an existing account (gaps) | Never attached. `paid_unclaimed` plus `Log::error` plus Admin → Billing → Pay links, "Needs the team" filter, for a manual refund. The email is checked (format, disposable, can receive, existing) before any charge, under an email lock (§3.5 steps 3 and 8). |
| A raw create without `billing_mode` classic (gaps) | The payload copies Cashier's (`billing_mode`, `default_incomplete`, `off_session`, `create_prorations`, discounts) (§3.5 step 13). A test asserts every field. |
| The offer drifts after the link was sent (gaps, checkout) | The fingerprint check, then Stripe's `amount_due` checked before confirming (E9). `price_changed` and `price_unconfirmed` charge nothing. |
| The token leaks to third parties and `member_sources` (gaps) | The minimal shell: no landed beacon, analytics, pixel, custom head code or Clarity; only Stripe.js (E10). `Referrer-Policy: strict-origin`, `no-store`, noindex. The token is hashed and encrypted, never in logs, transcripts or message bodies (E4, §2.4). |
| CLAUDE.md: names on the page (gaps, re-attack) | The page names no company. The wallet buttons are recorded in CLAUDE.md as the owner approved them (§7). The Egypt line ships neutral, `pay_link.egypt_plain`, and names neither InstaPay nor Vodafone Cash. Naming them waits for the owner's yes and a follow-up change (E22, §7, §11.9). Sign-in buttons are never embedded: "Sign in to continue" goes to the normal sign-in page. |
| `billing.page` preselects the free trial for an eligible existing member (gaps) | Unchanged (open point). The guest path never offers a trial (decision). Trials are off on live. |
| `InApp::active` treats the app's sign-in tab as the app for 15 minutes (gaps) | Accepted: the link is refused there and shows the plan page. It works in the phone's browser. Noted for the device tests. |
| Webhooks drop guest events and cache them as handled for 14 days (checkout, webhooks) | `finish()` repeats the sync, ledger, ads and ChatGPT records itself (§3.5 finish steps 9-11). The webhook branch runs before the `match` (§3.5 `fromWebhook`). The sweep catches what is left. |
| The tab is closed after 3-D Secure (checkout) | E1: the webhook marks `paid`, and the sweep or a later webhook makes the account after the grace from the row's capture (E2). Reopening in the same browser within 60 minutes signs the payer in, once (E16). |
| Cashier needs a User; no account before payment (checkout, webhooks) | Raw `Cashier::stripe()` calls with metadata. The account is made only once Stripe reports a live link subscription (§3.5). |
| Never look up a customer by email; Stripe is shared with other sites (checkout, webhooks) | One customer per link, made by us, tagged `listen_purpose`/`listen_pay_link_id`. The webhook finds the row by our stored `stripe_customer_id`. `finish()` reads only that customer's subscriptions whose `metadata.listen_pay_link_id` is the row's, and checks the price (§3.5 `linkSubscriptions`). |
| Two subscriptions from a double click, two tabs or two links (checkout, gaps) | Link lock plus email lock, Stripe idempotency keys with the attempt number, the live-subscription guard per customer, stale incomplete subscriptions retired, and `busy_email` across links (§3.5 pay steps 4, 8, 10). |
| A finish that fails halfway (a Stripe error in the sync, the mail) would call the payer's own new account "taken" on the next try (review) | `stripe_id` is in the same INSERT and `user_id` is written in the same transaction (§3.3). A later `finish()` picks the account up, or recognises it by `stripe_id === stripe_customer_id`, and goes on. Steps 7-13 are safe to repeat (§3.5 finish step 6). |
| A takeover or a retry with another email after the first payer's money went through (review) | `pay()` step 10 checks Stripe for a live subscription, and retires stale ones, **before** the row is touched. The paid row finishes for the session that paid; any other gets `used` (§3.5). |
| Late events from a declined attempt reach the new member: "Subscription canceled" email, a declined-payment follow-up (review) | `retire()` calls `CancellationLog::siteEnds`. `handleSubscriptionDeleted` skips pay-link subscriptions the site ended. `notePurchases` drops the follow-up for a member who now pays, and E21 makes sure the plan is on first (§3.5 "Late events"). |
| The checkout's success test is "the active plan equals the requested plan" (checkout, review) | E21: `finish()` claims the row only once the active plan's slug is the link's; until then `pending`, and after 30 minutes it is claimed with a `Log::error` for the billing sync (§3.5 finish step 9). |
| A user made, but the row's `user_id` write lost (review) | `stripe_id` is in the same INSERT and `user_id` in the same transaction (§3.3, §3.5 finish step 6), so a retry always recognises the payer's own account (`accountOf`: `user_id`, else `stripe_id === stripe_customer_id`). |
| A finish that keeps failing after the account exists (the demo import, the mail, a held email lock) turns a working account into a refund-list row, and the payer is told "we will refund you" (re-attack) | Once the account exists, no failure makes the row `UNCLAIMED`. Steps 8 and 10-13 are each `rescue`d. A failure that still escapes leaves the row `paid` → `pending`, and it is claimed with a `Log::error` after `PLAN_WAIT_MINUTES`. `create_failed` counts only failures before the account exists, only from the backstop, at most once every 5 minutes and never a lock not got, and it needs 30 minutes since `paid_at`. A `mismatch` on a row with an account is noted, not unclaimed (§3.5 finish steps 3 and 6). |
| A paid link subscription that the row no longer names (review) | The backstop and `finish()` read the link's own customer's subscriptions by metadata (E1, `linkSubscriptions`). |
| Cards left on a customer that changed hands (review) | E19: detached on a decline, on a takeover, after the claim, and on expiry or lock with no money. |
| A paid but unclaimed subscription renews every month (review) | Renewals logged and counted, the Stripe status shown in the admin list; the refund stays manual (decision); `cancel_at_period_end` is an owner point (§11). |
| `syncIfStale` while incomplete assigns Free (webhooks) | Sync runs only once `linkSubscriptions` finds the subscription live (§3.5 finish steps 3 and 9). |
| Source tracking: an account made in the webhook keeps Stripe's request as the source (signup, webhooks) | Captured visits plus `MemberSource` saved at once, before the deferred write, which is then skipped (E2, §3.3). |
| An account made while someone is signed in loses its source (signup) | The pay page sends signed-in visitors to the checkout. `MemberSource` is written explicitly from the capture whatever the session (§3.3). |
| Enforcement before the plan exists blocks a paying visitor (signup) | Sign-in runs only after sync, and only when `PaidMember::is($user)`. Enforcement spares paid members (§4.3 `answer`). |
| No device cookie, so multi-account checks do nothing (signup) | `show` attaches `listen_demo_device`. The device id is captured on Pay (§3.4 `capture`). |
| The WhatsApp number in `users.phone_number` (signup, whatsapp, webhooks) | Never stored (decision, §8 row 2). |
| A one-time WhatsApp sign-in link burned by previews (signup, whatsapp) | Not built (decision). The pay link's GET writes nothing (§4.3 `show`). |
| A typed email proves nothing (signup) | Unconfirmed account, confirmation email, saved-card guard, Change only in the paying session (rows above). |
| A pay route outside `billing.*`, or under `guest` (signup, checkout) | `billing.pay-link.*`, inside the localized group, neither guest nor auth (§4.1). |
| `url.intended` left behind by an abandoned page (signup) | Set only by the `sign-in` POST (§4.3). |
| The Change flow: unique, `email_key`, old link, reset tokens, Stripe email (signup) | §3.5 `changeEmail`: uniqueness under the email lock, the saving hook recomputes `email_key`, the reset token is deleted, the Stripe customer is updated, a new link is sent (the old one dies by hash), at most 3 changes. |
| The random password (signup) | `Str::password(32)`, as for Google accounts. The page says how to sign in next time (`next_sign_in`). |
| Case-sensitive "has an account" (signup, review) | `PayLinkCheckout::accountFor`: exact, then lowercase, then `LOWER(email) = ?`, so it holds on any database. Locks and comparisons use the lowercased email. |
| Mail sent in the wrong language from the webhook or console (signup) | `link.locale` is passed explicitly (§3.5 finish step 13). The agent's quote runs under the link's locale too (§3.4 `quote`). |
| A call reaching the tool through `AgentCallController::tool` (agents) | The tool runs only in `AgentChats::runTool`. `AgentCalls::tool` answers `unknown_tool` (§6.1). |
| The tool declared in `LiveSession::tools` (agents) | Never: declared only in `answer()` (§6.1). |
| The apps (agents, gaps) | `offeredIn` refuses `$inApp` and `reservation['app']`. The instructions flag is passed from `answer()`. The routes are blocked by `InApp` (§6.1, §6.4, F12). |
| The safety rules forbid the tool (agents) | `chatSafety($agent, $payLinks)` and the links line are amended only when the tool is declared (§6.4). |
| Price numbers not in the facts (agents) | The rule says to quote the tool's price exactly. The price comes from the same code as the checkout (§3.4, §6.4). |
| Cache churn from per-conversation text (agents) | Fixed rules before `# Today`. The price is in the tool result. The enum is ordered and changes only with the plans (§6.2, §6.4). |
| `show_links` and `pay_link` overwrite each other's links (agents) | `$links` and `$pay` are kept apart and merged (§6.3). |
| Fallback duplicates (agents) | `toolKey` for `pay_link`, `$ran` reuse, and idempotent `mint` (§6.3, §3.4). |
| The model cannot see that it sent a link (agents) | Idempotent per visitor, plan and cycle, plus caps (§3.4). |
| Widget restore drops fields; the label shows the token (agents) | `network:'pay'` survives `loadChat`. Its own label, "Pay now" (§6.6). |
| No button sender on WhatsApp; the reply length (agents, whatsapp) | `sendCtaUrl` and one interactive row with a 1024 cut and a 20-character label (§6.7). |
| A link preview fetching the URL (whatsapp, gaps) | The URL is never in a text body (`replyText` skips pay items). `cta_url`. GET is read-only (§6.7, §4.3). |
| Two agent rows for one reply (whatsapp) | One row for each reply (§6.7). |
| No neutral sender; outside 24 hours (whatsapp) | `sent_by='listen'`, sent only while `windowOpen()`, no pause, sent once (§6.8). |
| `wa_id` missing (agents, whatsapp) | The recipient falls back to the bsuid, as `sendText` does (§6.7). Nothing is stored on the account. |
| The token in transcripts and bodies (agents, whatsapp) | E4: an id plus label in the transcript, `pay_link_id` on the row, the URL rebuilt from the encrypted column. |
| Retry idempotency on WhatsApp (whatsapp) | `reply()` replays the stored links turn through `withUrls`. The sweep re-sends the same row (§6.3, §6.7). |
| The persona's payment hand-off (agents) | The rule tells buying a plan apart from payment problems (§6.4). |
| `NEVER_NAME` (agents) | The tool text names no company (tested). The rules name only the ways to pay the facts name (§6.4, §6.5). |
| Staging runs the live keys on a copy of live rows (webhooks, CLAUDE.md, review) | E14: `enabled()` (the tool, the page, Pay), `fromWebhook()`, `sweep()` and `afterClaim()` all need `LiveServer::allowsCustomerActions()`. Idempotency keys carry a hash of the app's host. The kill switch is off by default (E13). Never pay on staging. Tests use fakes only (§9). |
| Deploy order: migrations run by hand (webhooks) | `PayLink::ready()` and `WhatsAppMessage::keepsPayLink()` guard every path. The tool is not offered, the page shows `missing`, and the admin list is hidden until the tables exist (§2). |
| Egypt's manual methods need an account (checkout, webhooks) | The card and wallets only, plus the sign-up line (F5, decision). |
| Wallet amount and currency (checkout) | The wallet shows only when the charge currency is USD, with `base_usd_cents`. E9 check 2 guards any Stripe/DB drift. |
| The token in `users.chatgpt_ads_context` through the Referer (review) | `capture` passes its own `source_url` (`/{locale}/pay`), which overrides the Referer (§3.4). Tested. |
| A forged filled "Pay now" on a member's site through sessionStorage (review) | The button needs Listen's origin and the `/ar/pay/…` or `/en/pay/…` path with a 48-character token. Any other item marked `pay` is not drawn at all (§6.6). |
| The token in visit recordings and tags on the chat pages (re-attack) | The house widget's pages are all in `Clarity::PUBLIC_PAGES` and run the analytics, the pixel and custom head code. The pay item is a `<button>` with no `href`, `data-*` or `title`. Its address lives only in the widget's script, so no recording, attribute or click data can carry it. A `pay` item that fails the origin and path check is never drawn as a link (§6.6, §2.4). Left: the visitor's own `sessionStorage`, which a recorder does not read (§6.6). |
| Meta refuses `cta_url` on the number's tier (review) | One text fallback with the URL, preview off, the stored body unchanged (§6.7). |
| Clarity, PublicPageCache, prefetch (checkout, signup) | The route names are in neither list. GET writes nothing (§4.1, §4.3). |

---

## 9. Test plan

### 9.1 Ground rules

- **No real Stripe, no Meta, no AI.**
  - Stripe: `Stripe\ApiRequestor::setHttpClient(new FakeStripeHttpClient)` in `setUp`, and `setHttpClient(null)` in `tearDown`. Set the config keys exactly as `tests/Feature/RenewalWindowTest.php:33-41`.
  - The model: `Http::fake` on `*:generateContent`, as `AgentChatTest`, and the Claude fakes as `ClaudeChatTest:116-117`.
  - Meta: `graph.facebook.com` faked as `WhatsAppAgentTest`'s `fake()` (:1851) does.
  - Those helpers are `private` methods of their test classes (WhatsAppAgentTest.php:1788-1892, AgentChatTest.php:47-89), and those classes stay unchanged. So the new tests use two new traits holding copies of them, listed in Part C's Creates:
    - `tests/Support/WhatsAppFakes.php`: `owner`, `number`, `deliver`, `fake`, `graphRequests`, `says`, `calls`;
    - `tests/Support/AgentChatFakes.php`: `owner`, `says`, `calls`.
  - `Http::preventStrayRequests()` is already on (TestCase).
- **The plan must really switch on.**
  - Do **not** mock `BillingSyncService`, as `BillingEdgeCasesTest:69` does.
  - Answer `GET /v1/customers/{cus}` and `GET /v1/subscriptions` with a subscription whose item carries `price.id` and `current_period_start/end`, as `RenewalWindowTest:124-140`.
  - Assert that `PlanAccessService::resolveActivePlanForUserId($user->id)->slug === 'pro'`.

  An unanswered customer read silently leaves Free (map:webhooks risk), so the slug is asserted every time.
- **`tests/Support/FakeStripeHttpClient.php` (edit, additive).** It answers by `method path` only (:25-30, :47-57). The additions:

  ```php
  /** An answer used once, before answer()'s fixed one: for a path that must answer differently later in the same test. */
  public function queue(string $method, string $path, array $body, int $status = 200): self;
  /** The next $times requests to this path throw ApiConnectionException (a timeout after Stripe may have acted). */
  public function failNext(string $method, string $path, int $times = 1): self;
  /** Every request also keeps its headers (the idempotency key): ['method','path','params','headers']. */
  /** The params of the last request to this path, or null. */
  public function last(string $method, string $path): ?array;
  ```

  `request()` takes `failNext`, then the queue, then the fixed answer. Existing tests are unaffected.
- **The price read.** `CheckoutPlans` keeps the checkout's `fetchStripePrice`, which reads `GET /v1/prices/{id}` on a cold cache (BillingController.php:2411-2417). `setUp` warms `Cache::put('stripe_price_meta:price_pro_m', […])` and `…price_pro_y`. "Creates nothing at Stripe" is asserted as: no `POST` at all, and no request to `/v1/customers`, `/v1/subscriptions` or `/v1/payment_methods`.
- **One list answers both readers.** `GET /v1/subscriptions` is read by `linkSubscriptions` (filtered by this link's metadata) and by the sync (by customer). So the fixtures answer it with subscriptions that carry the link's `metadata.listen_pay_link_id`, the plan's `price.id`, `current_period_start/end` and an expanded `latest_invoice` with `payments`. A test that needs the list to change between two calls queues the earlier answer.
- **Routes in tests** are registered without the locale prefix (TestCase.php:30-76). Use:
  - `$this->localizedRoute('billing.pay-link.show', ['token' => $t])`, `getLocalizedRoute`, `postJsonLocalizedRoute` (CSRF off);
  - for the token inside a minted URL (`{app.url}/en/pay/…`), `preg_match('#/pay/([A-Za-z0-9]{48})#', $url, $m)`, then call the route by name. Never GET the minted URL directly: it 404s in tests.
- **Webhooks.** `postJson('/api/stripe/webhook', ['id' => 'evt_x', 'type' => …, 'data' => ['object' => …]])` with `Cache::flush()` and `config(['services.stripe.webhook_secret' => ''])` (StripeWebhookRetryTest.php:46-53).
- **Time.** `$this->travel(6)->minutes()` for the grace, `travel(25)->hours()` for an abandoned payment, `travel(8)->days()` for expiry.
- **Style.** A plain-words class docblock, `test_sentence_names`, `RefreshDatabase`.
- **Fixtures.** Plans `free` and `pro`:
  - `price_cents` 1000;
  - `stripe_price_monthly` `price_pro_m`, `stripe_price_yearly` `price_pro_y`;
  - `discount_percentage` 30, `discount_duration` forever, `stripe_coupon_id` `listen_pro_discount_30_forever`.

  The shared helper `tests/Support/PayLinkFixtures.php` (trait, new) has:
  - `payLink(array $attrs = []): array{0: PayLink, 1: string}`, a row with a known token;
  - builders for Stripe's objects: `stripeSub($id, $status, $piStatus, $linkId, $price = 'price_pro_m', $invoiceStatus = 'open'|'paid')`, `stripeIntent($id, $status, $declineCode = null)`, `stripeList(array $data)`;
  - scenario helpers, each answering exactly the calls §3.5 makes in that scenario, in the order the steps make them:
    - `stripeFirstPayPaid($cus, $sub, $pi)`, a first attempt (no customer yet, so step 10 makes no call):
      - `GET /v1/payment_methods/pm_card_x` (type card);
      - `POST /v1/customers`;
      - `POST /v1/subscriptions` (incomplete, `latest_invoice.payments` → `pi`, `amount_due` = `base_usd_cents`);
      - `GET /v1/payment_intents/pi` (`requires_confirmation`);
      - `POST /v1/payment_intents/pi/confirm` (`succeeded`);
      - then `finish()`: `GET /v1/subscriptions` (the active link subscription, read by `linkSubscriptions` and by the sync), `GET /v1/customers/cus`, `GET /v1/charges` (a list, for the ledger), `GET /v1/payment_methods` (the customer's cards: only `pm_card_x`);
    - `stripeRetryPaid(...)`, a second attempt on a link with a customer. Step 10 reads `GET /v1/subscriptions`, so the earlier attempt's `incomplete` subscription is **queued** first. The active one stays the fixed answer that `finish()` and the sync read. `retire()` adds `GET /v1/subscriptions/{old}`, `GET /v1/invoices` (its open ones), `POST /v1/invoices/{in}/void`, `DELETE /v1/subscriptions/{old}` and the card's `POST /v1/payment_methods/{pm}/detach`;
    - `stripeDeclined(...)` and `stripeNeedsAction(...)`, which are derived the same way.

### 9.2 Part A: `tests/Feature/PayLinks/PayLinkCheckoutTest.php` (service, Stripe and account)

1. `test_paying_makes_the_account_only_once_stripe_says_active` (`stripeFirstPayPaid`). No user before. After it:
   - one user with that email, `email_verified_at` null, `stripe_id = cus`, and the row's `password_check` is the sha256 of its password;
   - plan `pro` active (real sync);
   - the row is `claimed`, `created_account`, `claimed_via = browser`;
   - `EmailVerificationMailer::linkSentRecently($user)`.
2. `test_the_subscription_is_made_as_the_checkout_makes_it`.
   - `last('post', '/v1/subscriptions')` has:
     - `customer`, `items[0][price] = price_pro_m`;
     - `billing_mode[type] = classic`, `payment_behavior = default_incomplete`, `proration_behavior = create_prorations`, `off_session = true`;
     - `expand[0] = latest_invoice.payments`;
     - `discounts[0][coupon] = listen_pro_discount_30_forever`;
     - `metadata[listen_purpose] = pay_link`, `metadata[listen_pay_link_id]`.
   - A yearly link has no `discounts`.
   - The headers hold `Idempotency-Key: listen-{h}-pay-link-{id}-sub-1`, with `{h}` the hash of the app's host (E14).
   - `POST /v1/customers` has `payment_method`, `invoice_settings[default_payment_method]` and the metadata.
3. `test_one_customer_per_link_across_attempts` (`stripeRetryPaid`). The second attempt sends `POST /v1/customers/cus` (update) and `POST /v1/payment_methods/pm2/attach`, never a second `POST /v1/customers`. The first attempt's subscription was voided (then deleted if still `incomplete`), and its card detached, before the row's email changed.
4. `test_a_declined_card_charges_nothing_and_three_declines_lock_the_link`.
   - The intent is `requires_payment_method` with `decline_code = insufficient_funds` → `declined`, `no_funds`.
   - `POST /v1/invoices/in/void` was sent before any `DELETE /v1/subscriptions/sub` (the fake answers the re-read `incomplete`, so the delete follows), and `POST /v1/payment_methods/pm_card_x/detach`. `declines = 1`, no user.
   - With the void answering 500: still `declined`, `declines = 1` and the address counter counted, `stripe_subscription_id` kept for the sweep.
   - After three declines → `locked`.
   - A 6th decline from the same address across links → `too_many`.
5. `test_three_d_secure_hands_the_browser_the_secret_then_finishes`. `requires_action` with `client_secret` and no user. Then `finishFromBrowser` with the subscription active → `claimed`. With the intent back at `requires_payment_method` → `declined`, the subscription retired inside `finish()`.
6. `test_the_price_shown_is_the_price_charged`.
   - A stale fingerprint → `price_changed`: no `POST`, and no request to `/v1/customers`, `/v1/subscriptions` or `/v1/payment_methods` (the price cache is warm, §9.1).
   - `amount_due` 50 cents off → `price_unconfirmed`, the subscription retired (void first), `Log::error` asserted, no user.
7. `test_an_email_that_has_an_account_is_never_charged`. A user `Ali@Example.com`, typed as `ali@example.com` → `existing`, on the suite's SQLite (`accountFor`'s `LOWER(email)` step). The fake has no requests (the price cache is warm).
8. `test_another_browser_cannot_pay_while_one_is_paying`.
   - Session A ends at `requires_action`. Session B → `busy`.
   - A polls `finish` at minute 29 (`touched_at` refreshed). At minute 31, B is still `busy`: the window counts from A's last request, not from `bound_at`.
   - After 31 minutes of quiet, B takes over: the stale subscription is voided (then deleted if still `incomplete`), every card on the customer is detached (`GET /v1/payment_methods`, then `POST …/detach` each), then `POST /v1/customers/cus` carries B's email, and `session_hash` is B's.
9. `test_a_payment_whose_email_was_taken_meanwhile_is_left_for_the_team`. The user is created between pay and finish → `paid_unclaimed`, still one user, `Log::error`.
10. `test_finish_repeats_what_the_webhooks_drop`.
    - With the charges list answered: a `payments` row.
    - With a captured gclid: an `ads_purchases` row (reference `invoice:in_1`).
    - With ChatGPT Ads enabled and a captured context: a `chatgpt_ads_events` row.
    - A saved-card row.
    - `DemoHistoryImporter` ran (its storage tag).
11. `test_finish_never_trusts_a_subscription_that_is_not_the_links`.
    - A live subscription with a wrong `metadata.listen_pay_link_id`, or of another customer → ignored → `not_paid`, no user.
    - A live link subscription with a price of another plan → `paid_unclaimed`, reason `mismatch`, `Log::error`, no user.
    - The same after the link's account was made (the row `paid` with `user_id`, waiting on E21) → reason `mismatch` and a `Log::error`, never `paid_unclaimed`. The row is claimed once step 9 lets it.
12. `test_the_row_is_claimed_only_once_the_plan_is_on` (E21).
    - The sync cannot read Stripe: `GET /v1/customers/cus` answers 500 once (queued). The sync catches it and the plan stays Free.
    - The row stays `paid` with `user_id` set, the answer is `pending`, and there is one user, not signed in.
    - The next `finish()` claims it: the plan is on, still one user, no `paid_unclaimed`, one confirmation link.
    - With the sync failing for good: after `travel(31)->minutes()` from `paid_at`, the row is claimed with a `Log::error`.
12b. `test_an_account_whose_row_write_was_lost_is_picked_up`. `MemberSource`'s save throws once (after the INSERT's transaction). The next `finish()` claims the same user, through `user_id` (and through `stripe_id === cus` when `user_id` is cleared by hand), and never writes `paid_unclaimed`.
12c. `test_a_finish_that_fails_after_the_account_exists_never_leaves_it_for_the_refund_list` (re-attack). It plays the attack: a step after the account keeps throwing while the page polls every 2 seconds.
    - `DemoHistoryImporter` is bound to a double whose `syncStorageForPlan` throws on every call. The browser's first `finish` → `claimed`, the plan on, one `Log::warning` with `step` 11 whose context holds no email; 10 more browser `finish` calls → still `claimed`. Never `paid_unclaimed`.
    - A failure that escapes: `PlanAccessService` is bound to a partial mock whose `resolveActivePlanForUserId` throws `RuntimeException`, and `PayLinkCheckout` is resolved again after each re-binding. The throw lands in step 9, which is not rescued: the sync reads it (BillingSyncService.php:103) and step 9 compares with it. Sign-up never calls it, so the account is made first. 10 browser `finish` calls → each `pending`, the row `paid` with `user_id`, no `capture.create_failures`. Then `travel(6)->minutes()` and three `pay-links:sweep` runs 5 minutes apart → still `paid`, never `paid_unclaimed`. Then `travel` past `PLAN_WAIT_MINUTES` from `paid_at`, still throwing → `claimed`, with one `Log::error('Pay link claimed although its finish did not complete.')`.
    - The same with the real binding back before the 30 minutes → `claimed` without that error.
12d. `test_a_create_that_keeps_failing_is_counted_only_by_the_backstop_and_slowly` (re-attack). `MemberSignUp::create` throws on every call (a partial mock).
    - 10 browser `finish` calls → each `pending`, no user, no `capture.create_failures`.
    - `travel(6)->minutes()`, then `pay-links:sweep` every minute up to minute 16. `create_failures` is 1 at minute 6, 2 at minute 11 and 3 at minute 16, and the row is still `paid`, because 30 minutes have not passed since `paid_at`.
    - The sweep at minute 31 → `paid_unclaimed`, reason `create_failed`, one `Log::error`, no user.
12e. `test_an_email_lock_held_elsewhere_is_never_a_failed_create` (re-attack). The test holds `Cache::lock('pay-link-email:'.sha1('ali@example.com'), 120)->get()`.
    - After the grace, the sweep's `finish` → `pending` at once (the backstop does not wait), no user, no `capture.create_failures`.
    - One browser `finish` → `pending` after its 8-second wait, nothing counted. It is the only call that waits.
    - Released → the next `finish` → `claimed`.
13. `test_a_second_browser_never_gets_the_first_payers_money`.
    - Session A's subscription is active at Stripe, but its finish has not run.
    - After `travel(31)->minutes()`, session B presses Pay with another email: the answer is `used`, the row's `email`, `session_hash` and `capture` are still A's, and the account is made with A's email.
13b. `test_a_takeover_that_races_a_bank_check_cancels_nothing_paid`. A's subscription is `incomplete` with `requires_action` at the first read. Then `POST /v1/invoices/in/void` answers 400 and the invoice reads `paid`. B gets `used`; no `DELETE /v1/subscriptions`; the row is untouched and finishes for A.
13c. `test_an_intent_that_succeeded_before_the_subscription_turned_active_is_paid`. The confirm answers `succeeded`, while the subscription still reads `incomplete`. The answer is `pending`, not `declined`: no `DELETE`, `declines = 0`. A later `finish()` with the subscription `active` → `claimed`.
13d. `test_a_confirm_that_times_out_leaves_the_subscription_alone`. `failNext('post', '/v1/payment_intents/pi/confirm')`. The answer is `pending`, the row stays `paying` with its subscription id, no `DELETE` and no void. Then `finish()` with the subscription active → `claimed`.
13e. `test_a_paid_subscription_the_row_no_longer_names_is_found`. The row's `stripe_subscription_id` is null (cleared), and the customer's list holds a live link subscription. The webhook (`invoice.paid`), after the grace → `claimed`. When that subscription is `canceled` with a `paid` invoice → `paid_unclaimed`, reason `paid_after_cancel`, `Log::error`.
13f. `test_retire_never_cancels_a_paid_subscription`. `retire()` on an `active` subscription, and on an `incomplete` one whose intent `succeeded` or is `processing` → no void, no `DELETE`.
13g. `test_finish_while_the_bank_check_is_open_asks_again`. The intent is `requires_action`. The browser's `finish` → `requires_action` with the `client_secret`, never `pending`. The webhook's `finish` → `pending`.
14. `test_the_account_takes_its_source_referral_and_device_from_the_paying_visit`.
    - The capture holds `listen_src`, `listen_ref_code`, `listen_demo_device` and the IP. Finish with `via = sweep`.
    - `MemberSource` comes from the visits. A WhatsApp link without visits gives channel `social`, detail `WhatsApp`, campaign `pay_link`.
    - The referral is bound, `registration_device_id` and `registration_ip` are the captured ones, and the mail goes out in the link's language.
15. `test_the_capture_never_holds_the_token`. The Pay POST carries `Referer: {app.url}/en/pay/{token}`, with ChatGPT Ads on and a click: `json_encode($link->capture)` and `users.chatgpt_ads_context` never contain the token, and `source_url` is `{app.url}/en/pay`. `capture.ip` is `$request->ip()`, even with a `CF-Connecting-IP` header.

### 9.3 Part A: `tests/Feature/PayLinks/PayLinkBackstopTest.php` (webhook and sweep)

1. `test_the_webhook_marks_the_link_paid_and_leaves_the_account_to_the_browser`. An `invoice.paid` for the link's customer and subscription → `paid`, no user.
2. `test_after_the_grace_the_sweep_makes_the_account_and_signs_nobody_in`. `travel(6)->minutes()`, then `artisan('pay-links:sweep')` → `claimed_via = sweep`, the plan is on, `assertGuest()`.
3. `test_a_webhook_after_the_grace_finishes_it_and_the_later_handlers_find_the_member`. After `travel(6)`, `invoice.paid` → claimed in the same request, and an `ads_purchases` row (the handler at StripeWebhookController.php:111 found the user).
4. `test_the_webhook_leaves_customers_and_subscriptions_no_link_holds_alone`.
5. `test_the_sweep_lets_abandoned_payments_go_and_closes_expired_links`. A `paying` row with an incomplete subscription 25 hours old → `POST /v1/invoices/…/void`, then the status read (`incomplete_expired` after the void: no `DELETE`; still `incomplete`: `DELETE /v1/subscriptions/…`), and the card detached. A void that fails (500) → nothing counted as retired, the id kept, tried again on the next run. An `open` row 8 days old → `expired`. A `paying` row past `expires_at` but touched 10 minutes ago → left alone.
6. `test_late_events_of_an_earlier_attempt_send_the_member_nothing`.
   - After a decline, then a paid retry (the account exists), deliver `customer.subscription.deleted` for the retired subscription (`cancellation_details.reason = cancellation_requested`, `metadata.listen_purpose = pay_link`): no "Subscription canceled" mail and no `subscription_cancellations` row.
   - Deliver `invoice.payment_failed` (`billing_reason = subscription_create`) for its invoice, then run `PurchaseFollowUps::run()`: the case is marked paid, and no email is sent.
7. `test_the_sweep_takes_paid_rows_before_abandoned_ones`. With 60 abandoned `paying` rows and 1 `paid` row, one run with limit 50 finishes the paid row.
8. `test_the_sweep_does_nothing_off_the_live_server`. With `config(['listen.live_actions' => false])`: no Stripe request and no change.
9. `test_staging_never_offers_takes_or_finishes_a_pay_link` (E14). With `listen.live_actions => false` and the kill switch on:
   - `PayLinks::enabled()` is false;
   - the house chat's tools hold no `pay_link`;
   - the page shows `unavailable`, and `pay` answers 410;
   - an `invoice.paid` for a `paying` row's customer changes nothing and sends no Stripe request;
   - `afterClaim` sends no Graph request.
10. `test_a_run_of_declines_pauses_every_pay_link` (E18). 10 declines site-wide in an hour, across links and addresses: the next `pay` → `unavailable`, `offeredIn` is false, and one `Log::error`. After `travel(61)->minutes()` → open again.
11. `test_an_unclaimed_payment_that_renews_is_logged`. An `invoice.paid` with `billing_reason = subscription_cycle` on a `paid_unclaimed` row: `renewals = 1`, a `Log::error`, no account.
12. `test_a_second_paid_link_subscription_on_a_claimed_row_is_flagged`. `customer.subscription.created` for a live subscription with this link's metadata and another id → reason `two_subscriptions`, `Log::error`. One without the metadata (a later checkout) → nothing.

### 9.4 Part A: `tests/Feature/PayLinks/PayLinkGuardTest.php` (saved card, E6)

1. `test_extra_credits_never_charge_the_saved_card_of_an_unconfirmed_pay_link_account`. The extra-credits pay without `payment_method` → failed with `pay_link.card_again`, no `POST /v1/payment_intents`. The dialog's data has `card: null`.
2. `test_the_checkout_asks_such_an_account_for_a_card`. `billing.page` shows no saved card. `billing.subscribe` without `payment_method` → 422 `card_again`.
3. `test_a_confirmed_email_does_not_free_the_pay_links_own_card` (E17). The email is confirmed (by the link, or by a Google join that sets `email_verified_at`). Extra credits without a card → still `card_again`, since the default card is the link's `stripe_payment_method_id`. After the member saves another card as the default → the normal path.
4. `test_other_members_keep_their_saved_card`. No extra Stripe call is made for them in `billing.subscribe`.
5. `test_the_first_google_join_of_a_pay_link_account_ends_its_other_sessions` (E20). A saved session row for the user and a remember token. A Google join (the `google` callback, faked as the existing join tests do) → the other session rows are gone and `remember_token` changed; the password is unchanged. The same when the email was confirmed first through the link, then Google joined. A second join (Apple after Google) does nothing more. A non-pay-link account joined the same way keeps its sessions (unchanged behaviour).

### 9.5 Part A: `tests/Feature/PayLinks/PayLinkAdminTest.php`

- `test_the_pay_links_list_opens_and_shows_payments_without_an_account`. Livewire `ListPayLinks` as an admin. The "Needs the team" filter (`paid_unclaimed`, or reason `two_subscriptions` or `mismatch`) shows the row with its reason, its renewals and its subscription's Stripe status. `assertDontSee` the token, the capture and the password check.

`AdminTabsTest` opens the index by itself.

### 9.6 Part B: `tests/Feature/PayLinks/PayLinkPageTest.php` (GET and the page)

1. `test_opening_a_link_creates_nothing`.
   - A GET with `User-Agent: WhatsApp/2.24` → 200.
   - The row's `updated_at` is unchanged. No `pay_links.*` key in the session. Nothing created at Stripe: no `POST`, and no request to `/v1/customers`, `/v1/subscriptions` or `/v1/payment_methods` (with a cold price cache, one `GET /v1/prices/…` is allowed).
   - `Cache-Control` contains `no-store`, `X-Robots-Tag` contains `noindex`, the robots meta is present, and `Referrer-Policy: strict-origin`.
2. `test_the_page_loads_no_script_but_stripes`.
   - It has `https://js.stripe.com/v3/`.
   - It has none of `googletagmanager`, `gtag(`, `fbq(`, `clarity`, `/landed`, `listen-agent.js`, `wa.me`, `whatsappWidget`.
   - Its visible text (scripts removed) has neither `WhatsApp`/`واتساب` nor `Stripe`, in both languages.
3. `test_the_page_shows_the_checkouts_own_price_and_offer`. With `CF-IPCountry: EG`, the amount equals `CheckoutPlans::plan('pro', ctx)['monthly']['amount_formatted']`, and the offer line is there. With the manual methods on:
   - the Egypt line links to `register?plan=pro&billing_cycle=monthly&payment_method=instapay`;
   - in `en` and in `ar`, the line's words are `__('pay_link.egypt_plain')` in that language (E22);
   - the page names no method. The HTML, case-sensitive, has neither `InstaPay`, `Vodafone`, «إنستاباي» nor «فودافون». The visible text (scripts, styles and tags removed) has neither `instapay` nor `vodafone` in any case. The link's own `payment_method=instapay` is a code in an address, not words, so the case-insensitive check runs on the visible text only.
4. `test_a_signed_in_member_is_sent_to_the_checkout`. `actingAs` → 302 to `billing.page?plan=pro&billing_cycle=monthly`. No row change.
5. `test_each_state_says_what_to_do_and_shows_no_email`: `missing` (404), `expired`, `used`, `locked`, `unavailable` (kill switch off). The email never appears. Each state has the topbar's `data-theme-toggle` and its wiring in the inline head script.
6. `test_the_apps_never_serve_a_pay_link`. iPhone `ListenApp/1.0` UA: GET → redirect to the plan page; POST `pay` → 403. Same as `InAppModeTest`'s pattern.
7. `test_the_page_reads_right_in_arabic`. `/ar`: `dir="rtl"`, the Arabic strings, the email input `dir="ltr"`, amounts isolated.
8. `test_every_pay_link_string_exists_in_both_languages_and_names_no_company`. The same keys in `lang/en/pay_link.php` and `lang/ar/pay_link.php`. No value matches `/stripe|whatsapp|واتساب|apple|google|visa|mastercard|instapay|vodafone|إنستاباي|فودافون/iu`. There is no `egypt` or `or` key (E22). Add it in `NoOtherCompanyNamesTest` or here.

### 9.7 Part B: `tests/Feature/PayLinks/PayLinkFlowTest.php` (HTTP, end to end, fake Stripe)

1. `test_a_new_email_pays_and_is_signed_in`.
   - `email` → `new`. `pay` → 200 `success`, `account.email`, `signed_in: true`, `assertAuthenticatedAs`.
   - The response sets `listen_demo_device`.
   - A GET of the page afterwards shows `success` with Change (the payer is signed in as the account).
2. `test_an_email_with_an_account_signs_in_and_finds_the_plan_waiting`. `email` → `existing`. `sign-in` → redirect to login with `old('email')` and `session('url.intended') === route('billing.page', ['plan' => 'pro', 'billing_cycle' => 'monthly'])`. `handed_over_at` is set.
3. `test_three_d_secure_then_finish_signs_in`. 402 with `client_secret`, then `finish` → 200 `success`.
3b. `test_a_bank_check_left_open_is_offered_again_not_called_paid`. 402, then `finish` while the intent is still `requires_action` → 402 with the `client_secret` and `pay_link.bank_not_done`, never 202.
4. `test_finish_from_another_browser_is_refused`: a fresh session → 403 `used`.
5. `test_the_email_can_be_changed_only_by_the_payer_before_it_is_confirmed`.
   - A change works: the user's email is updated, `POST /v1/customers/cus` carries the email, a new link is sent.
   - A second saved session row for the user is deleted, `remember_token` changed, this browser stays signed in (the next GET is still authenticated), and the row's `password_check` matches the new password.
   - To an email with an account → 422.
   - After `email_verified_at` → 403. From another browser → 403. The 4th change → 403.
6. `test_a_changed_price_charges_nothing_and_shows_the_new_one`: 409 `price_changed` with the new `quote`.
7. `test_the_steps_are_limited`: the 6th `email` in a minute → 429, and the 6th `pay` in a minute → 429.
8. `test_an_account_made_by_the_backstop_signs_in_the_payer_who_comes_back`. Webhook after the grace → claimed. The payer's session posts `finish` → `success`, `signed_in: true`, and `signed_in_at` is set.
8b. `test_the_payers_session_signs_in_once_and_only_soon` (E16). Each case starts with an account made by the sweep, the payer's browser not signed in:
   - a password reset of the account, then the payer's session posts `finish` → 403 `used`, not signed in, and a GET shows `used` with no email;
   - a Google join (`google_id` set) → `used`;
   - the confirmation link used → `used`;
   - `travel(61)->minutes()` → `used`;
   - a sign-in, a sign-out, then `finish` again → `used` (one sign-in only).
9. `test_the_egypt_line_keeps_the_payment_method_through_sign_up`. GET `register?plan=pro&billing_cycle=monthly&payment_method=instapay` → `url.intended` holds `payment_method=instapay`.

### 9.8 Part C: `tests/Feature/PayLinks/PayLinkAgentToolTest.php`

1. `test_only_listen_own_agents_get_the_tool_in_written_chats`. The Gemini request body's tools hold `pay_link` for a house chat and not for:
   - a member's agent;
   - a house chat with the `ListenApp/1.0` UA;
   - `reservation.app`.

   `LiveSession::tools($house)` never holds it.
2. `test_the_tool_sends_a_button_the_model_never_hears`.
   - The Gemini sequence is `calls('pay_link', ['plan' => 'pro', 'cycle' => 'monthly', 'language' => 'en'])`, then `says(…)`.
   - The JSON `links[0]` has `network: 'pay'`, `label: 'Pay now'`, and a URL matching `#/en/pay/[A-Za-z0-9]{48}$#`.
   - The second Gemini request's `functionResponse` has neither `links` nor `http`.
   - The transcript's links turn has `url: ''`, and the transcript JSON has no token.
3. `test_the_same_choice_gets_the_same_link_and_a_conversation_gets_three`. The same plan twice → the same token. A 4th distinct link → `enough`. A 7th link from the same visitor in a day → `enough`. A 13th link from one network address in a day, across visitor strings → `enough`. Over `PER_SITE_DAY` → `unavailable`.
3b. `test_the_quote_is_in_the_customers_language` (§3.4). `language: 'ar'` from agent-api (app locale `en`): the tool result's `price` and `offer` are Arabic-formatted and equal what `/ar/pay/{token}` shows; the app's locale is `en` again afterwards.
3c. `test_a_signed_in_member_hears_that_the_button_opens_their_checkout`. A house chat whose conversation has a `caller` → the `say` speaks of their own account's checkout, never of making an account.
4. `test_a_message_sent_again_gets_the_same_button` (the same message id, `again`).
5. `test_claude_then_fallback_makes_one_link`. Claude `tool_use pay_link`, then an error, then Gemini calls `pay_link` the same → one `PayLink` row (`toolKey` and `$ran`).
6. `test_a_call_can_never_mint_a_link`. POST `agent-api.tool` with `name: 'pay_link'` → `unknown_tool`, no row.
7. `test_the_pay_rule_is_in_the_instructions_only_with_the_tool`.
   - `build($house, true, SITE, true)` has `# Paying for a plan` before `# Today`, and the plan codes.
   - `chatSafety` with the flag has the "Pay now" line.
   - `build($house, true)` without the flag has the old money line, character for character.
8. `test_what_the_model_hears_names_no_company_and_no_address` (regex, §6.5).
9. `test_the_widget_draws_a_pay_button_with_no_address_and_keeps_it` (re-attack). Source asserts, as `AgentChatTest:351-361`. The repo has no JS test runner (package.json has only the build scripts), so the drawn page is checked in Part D step 3.
   - `linksLine` has `if (l.network === 'pay') { var p = isPayItem(l) ? payItem(l) : null; if (p) n.appendChild(p); return; }`, followed by the member lines unchanged: `var a = el('a', 'lva-link');`, `a.href = l.url;`, `a.rel = 'noopener noreferrer nofollow';`, `a.dir = 'ltr';`, `a.appendChild(el('span', '', l.label || l.url));`.
   - `isPayItem` needs `l.network === 'pay'`, `ctx.origin` and the `/(ar|en)/pay/[A-Za-z0-9]{48}` path.
   - The body of `payItem`, cut from `function payItem(l) {` to the first `return b;` after it, with its `//` comment lines removed (they name `href` and `noopener` on purpose). The cut does not stop at the click handler's own `function () {`:
     - has `el('button', 'lva-link is-pay')`, `b.type = 'button'`, `window.open(url, '_blank')`, `w.opener = null` and `location.assign(url)`;
     - has none of `href`, `dataset`, `title`, `noopener` or `l.url` other than in `String(l.url)`, and no `setAttribute(` other than `setAttribute('data-clarity-mask', 'True')`. So no attribute of the drawn button can hold `/pay/`;
     - returns `null` for an empty label.
   - `'.lva-link.is-pay{'` is there, and the `loadChat` `network` line is unchanged.
9b. `test_what_the_model_hears_never_says_where_the_button_sits`. The `say`, the declaration and the house rule hold "sent with your reply" and never "under", "below" or "above".
10. `test_the_admin_sees_a_pay_button_turn_without_its_address` (the turns partial).

### 9.9 Part C: `tests/Feature/PayLinks/PayLinkWhatsAppTest.php` (the `WhatsAppFakes` trait)

1. `test_a_pay_link_goes_out_as_one_button_message`. The Graph payload equals exactly:
   - `messaging_product`, `recipient_type`, `to: '+966501234567'`, `type: 'interactive'`;
   - `interactive: {type: 'cta_url', body: {text}, action: {name: 'cta_url', parameters: {display_text, url}}}`.

   One OUT row, `type interactive`, `pay_link_id`. The body has no `http`.
2. `test_a_long_reply_is_cut_to_the_buttons_limit`. A 2000-character reply with a `show_links` URL: the body is ≤ 1024 characters, the words end with `…`, and the URL is whole on its own last line.
3. `test_a_customer_known_only_by_bsuid_gets_the_button` (`recipient`).
4. `test_a_button_meta_could_not_take_is_sent_again_the_same`. Graph 500, then 200 on the sweep → the same payload.
5. `test_after_payment_the_thread_gets_one_line_inside_the_window`.
   - finish → a Graph text with `pay_link.whatsapp_paid`, `sent_by = listen`, the thread not paused.
   - With `last_in_at` 25 hours ago → no request.
6. `test_the_link_and_button_follow_the_customers_language` (`language: 'ar'` → `/ar/pay/`, `ادفع الآن`). The same plan asked again in English → the same token, `/en/pay/` and `Pay now`.
7. `test_a_refused_button_goes_out_as_text_once`. Graph answers `131009` to the interactive message → one text request with the words and the URL on its own line, `preview_url` false. Still one row and one wamid. The row's `body` has no URL. With `131047` → no second request.
8. `test_a_link_that_can_no_longer_be_paid_sends_the_words_only`. The row is queued, then the link becomes `claimed` → a text with the words, no button, no URL.
9. `test_the_line_after_payment_respects_the_stop_switches`. With "Stop all WhatsApp replies now" on, or the agents stopped → no Graph request. Off the live server → none.
10. `test_the_owner_sees_listens_line_as_listens`. `AgentWhatsApp::line()` and the agent page label a `sent_by = listen` row "Listen, after a payment", never "You".

### 9.10 Commands

```bash
# the feature
php artisan test tests/Feature/PayLinks
# what it touches
php artisan test tests/Feature/Agents/AgentChatTest.php tests/Feature/Agents/ClaudeChatTest.php \
  tests/Feature/Agents/HouseNamesTest.php tests/Feature/WhatsApp/WhatsAppAgentTest.php \
  tests/Feature/BillingEdgeCasesTest.php tests/Feature/DiscountTermsTest.php tests/Feature/CheckoutFirstPurchaseTest.php \
  tests/Feature/SignupKeepsChosenPlanTest.php tests/Feature/EmailVerificationLinkTest.php tests/Feature/ReferralProgramTest.php \
  tests/Feature/MemberSourcesTest.php tests/Feature/MultiAccountEnforcementTest.php tests/Feature/BlockEvasionTest.php \
  tests/Feature/DisposableEmailSignupTest.php tests/Feature/SignInLandingTest.php tests/Feature/InApp/InAppModeTest.php \
  tests/Feature/AdminTabsTest.php tests/Feature/NoOtherCompanyNamesTest.php tests/Feature/StripeWebhookRetryTest.php
# before the PR: the whole suite, as CI runs it (.github/workflows/tests.yml)
php artisan test
```

---

## 10. Build plan

There is one branch, `solicode/whatsapp-pay-links`, and one PR at the end. The parts go one after the other, each green on its own tests before the next starts. Each lists exactly the files it creates or edits. When a later part edits a file an earlier one made, it says so.

### Part A: data, services, Stripe, account, backstop, guards

**Creates**
- `database/migrations/2026_12_28_090000_create_pay_links_table.php`
- `database/migrations/2026_12_28_090100_add_pay_link_to_whatsapp_messages.php`
- `app/Models/PayLink.php`
- `app/Services/Billing/CheckoutPlans.php`
- `app/Services/Billing/PayLinks.php` (all of §3.4; `afterClaim()` holds only its docblock and `return;`, for Part C)
- `app/Services/Billing/PayLinkCheckout.php`
- `app/Services/Auth/MemberSignUp.php`, `app/Services/Auth/MemberSignIn.php`
- `app/Support/Auth/DeviceCookie.php`, `app/Support/Auth/SignUpContext.php`, `app/Support/Auth/MemberSessions.php` (`endAll(User $user, ?string $except = null)`, moved from `PasswordResetController::endSessionsOf` with its `Schema::hasTable` guard; E20 and `changeEmail`)
- `app/Console/Commands/SweepPayLinksCommand.php`, `app/Console/Commands/CheckPayLinkPricesCommand.php`
- `app/Filament/Resources/PayLinkResource.php`, `app/Filament/Resources/PayLinkResource/Pages/ListPayLinks.php`. These are read-only, in the Billing group:
  - `navigationSort = 12`, icon `heroicon-o-link`, slug `pay-links`;
  - `shouldRegisterNavigation`/`canAccess` gated by `PayLink::ready()` (PurchaseFollowUpResource.php:50-58);
  - create, edit and delete denied (CancelOfferResource.php:37-50);
  - columns: created, plan and cycle, channel (Website chat / Link page / WhatsApp), status badge, email (copyable), member (link to `UserResource` view), amount (USD), attempts, declines, paid at, made by (`claimed_via`), reason, renewals, Stripe ids (toggleable, copyable);
  - for rows that need the team only (`paid_unclaimed`, or reason `two_subscriptions` or `mismatch`): the subscription's Stripe status and next renewal date, read with `subscriptions->retrieve` and cached 10 minutes (`rescue` → "—"). These rows are few; no other row calls Stripe;
  - filters: status, plus the "Needs the team" quick filter with the heading "Refund the payment and cancel the subscription in Stripe by hand: no account was made, or a second subscription was paid. A claimed row marked 'mismatch' has an account on another plan: check it before you refund anything";
  - never the token, the capture, the session hash or the password check.
- `lang/en/pay_link.php`, `lang/ar/pay_link.php`, with **all** the keys in §5.6, so Parts B and C only read them.
- `tests/Support/PayLinkFixtures.php`
- `tests/Feature/PayLinks/PayLinkCheckoutTest.php`, `PayLinkBackstopTest.php`, `PayLinkGuardTest.php`, `PayLinkAdminTest.php`

**Edits**
- `app/Models/WhatsAppMessage.php`: `pay_link_id` fillable, `keepsPayLink()`.
- `app/Http/Controllers/BillingController.php`: inject `CheckoutPlans`, delegate the three private methods, remove the moved ones, and add the E6/E17 guard in `index` (:74) and `subscribeWhileLocked` (:615).
- `app/Http/Controllers/AuthController.php`: `register()` through `MemberSignUp`/`MemberSignIn`, `DeviceCookie`, `stampLoginIp` callers, `rememberChosenPlan` with `payment_method`, and the E20 step at the Google callback (:359-366), `appleAuthenticate` (:517-522) and `appleWebFinish` (:693-698).
- `app/Services/Auth/PhoneAuthBridgeService.php`: the E20 step in `syncGoogleFirebaseIdentity` (:206-230).
- `app/Http/Controllers/PasswordResetController.php`: `endSessionsOf` calls `MemberSessions::endAll` (unchanged behaviour).
- `app/Http/Controllers/StripeWebhookController.php`: the branch before `match` (:78).
- `app/Services/StripeWebhookEmailService.php`: the one-line guard in `handleSubscriptionDeleted` (:447) for pay-link subscriptions the site retired (§3.5 "Late events").
- `app/Http/Controllers/ExtraCreditsController.php`: `savedCard()` guard (:330).
- `app/Services/Billing/CharPackCardPayment.php`: the `chargeExtraCredits` guard (:82-97).
- `app/Services/LocalizedPricingService.php`: `contextForCountry()`.
- `config/listen.php`: `pay_links.enabled`.
- `routes/console.php`: the `pay-links:sweep` schedule.
- `tests/Support/FakeStripeHttpClient.php`: `queue()`, `failNext()`, headers, `last()`.
- `app/Http/Controllers/AgentCallController.php`: `chatMessage` passes `network` in `reply()`'s context (§6.3). This one line is in Part A, so `forAgent`'s network cap can be tested; Part C threads it through `AgentChats`.

**Interface to B:**
- `PayLink`;
- `PayLinks::enabled()`, `quote()`;
- `PayLinkCheckout::checkEmail()`, `handOver()`, `pay()`, `finishFromBrowser()`, `payerMaySignIn()`, `markSignedIn()`, `changeEmail()`, with the result statuses of §3.5 and §4.3;
- `MemberSignIn::complete()`;
- `DeviceCookie::attach()`;
- the `pay_link.*` strings.

**Interface to C:**
- `PayLinks::offeredIn()`, `declaration()`, `forAgent($conversation, $args, $network)`, `forTranscript()`, `withUrls()`, `transcriptText()`, `buttonLabel()`, `afterClaim()`;
- `PayLink::url()`;
- `WhatsAppMessage::keepsPayLink()`.

**Done when:** the §9.2-9.5 tests and the existing suites named in §3.3 and §9.10 are green.

### Part B: pay page, routes, controller, view, JS, wallet option, limits, CLAUDE.md

**Creates**
- `app/Http/Controllers/PayLinkController.php`
- `resources/views/pay-link/show.blade.php`, `resources/views/pay-link/script.blade.php`
- `tests/Feature/PayLinks/PayLinkPageTest.php`, `tests/Feature/PayLinks/PayLinkFlowTest.php`

**Edits**
- `routes/web.php` (§4.1).
- `app/Providers/RateLimitServiceProvider.php` (§4.2).
- `resources/views/components/wallet-button.blade.php` (§5.4, additive).
- `CLAUDE.md` (§7).

**Interface:** it uses only Part A's public methods. It adds no service logic.

**Done when:** §9.6-9.7 are green. Local screenshots exist of every state:
- en and ar, light and dark;
- 390px and desktop;
- with fake rows, no Stripe calls.

### Part C: the agent's tool, instructions, widget, WhatsApp

**Creates**
- `tests/Feature/PayLinks/PayLinkAgentToolTest.php`, `tests/Feature/PayLinks/PayLinkWhatsAppTest.php`
- `tests/Support/WhatsAppFakes.php`, `tests/Support/AgentChatFakes.php` (copies of the private helpers, §9.1)

**Edits**
- `app/Services/Agents/AgentChats.php` (§6.3)
- `app/Support/Agents/AgentInstructions.php` (§6.4: `build` flag, house section, `chatSafety`, links line)
- `app/Support/Agents/HouseAgent.php` (`payLinkRules()`)
- `public/js/agent-widget.js` (§6.6)
- `app/Services/WhatsApp/WhatsAppCloud.php` (§6.7: `recipient()`, `sendCtaUrl()`, constants)
- `app/Services/WhatsApp/WhatsAppReplies.php` (§6.7: `LISTEN`, `answerOnce` row, `replyText` skips pay, `buttonText`, the `send` branch, `sendPayButton`, `earlier`)
- `app/Models/WhatsAppMessage.php` (`preview()` label; Part A added the column guard)
- `app/Services/Billing/PayLinks.php` (fill in `afterClaim()`, §6.8; Part A made the class)
- `app/Filament/Resources/WhatsAppThreadResource.php` (`who()` label)
- `resources/views/filament/agents/partials/turns.blade.php` (§6.9)
- `app/Support/WhatsApp/AgentWhatsApp.php` (:237) and `resources/views/agents/show.blade.php` (:495): the `listen` sender's label (§6.8)
- `lang/en/agents.php`, `lang/ar/agents.php`: `whatsapp.by.listen`

**Done when:** §9.8-9.9 are green, and `AgentChatTest`, `ClaudeChatTest`, `HouseNamesTest` and `WhatsAppAgentTest` are unchanged and green.

### Part D: whole checks, sandbox run, review, PR

1. `php artisan test`: the whole suite.
2. **A Stripe sandbox run** on a local server with `sk_test_…` keys, `LISTEN_PAY_LINKS=true` and `LISTEN_LIVE_ACTIONS=true` in the local `.env`. Without the last one, `LiveServer::allowsCustomerActions()` is false on a local host (LiveServer.php:17-31), so the tool, Pay, the webhook branch and the sweep would all be off. This is never staging: staging runs the live keys. Check:
   - `4242 4242 4242 4242`: success, signed in once, plan on;
   - `4000 0027 6000 3184`: 3-D Secure, completed; then again with the bank window closed: `finish` answers 402 and "Confirm with your bank" works;
   - `4000 0000 0000 9995`: insufficient funds, ×3 → locked; the declined cards are detached from the customer;
   - a wallet in test mode where the device allows it;
   - the tab closed after 3-D Secure, then `stripe listen --forward-to localhost/api/stripe/webhook` and `php artisan pay-links:sweep` after 5 minutes;
   - **what `retire()` leans on** (§3.5, not in the repo): voiding a `paid` invoice is refused; voiding the open first invoice of an `incomplete` subscription, then cancelling it, works and leaves it `canceled` or `incomplete_expired`;
   - each time, compare Stripe's subscription with a checkout-made one: `billing_mode`, discounts, metadata.
3. Screenshots and a short screen recording of F1, F3, F6 and F7 in en and ar, light and dark, on phone width. The Egypt state is shot with `pay_link.egypt_plain`, which names no method (E22). On the same local server, the house widget's drawn "Pay now" (§6.6) is also checked in the browser, because the repo has no JS test runner:
   - after a `pay_link` reply, and again after a reload (the `loadChat` path), the widget's shadow root has no attribute whose value contains `/pay/`. In the console: `[...host.shadowRoot.querySelectorAll('*')].flatMap(e => [...e.attributes]).filter(a => a.value.includes('/pay/'))` is empty, and `host.shadowRoot.innerHTML` has no `/pay/`;
   - a click opens the pay page in a new tab and leaves the chat page where it was; with pop-ups blocked, the same tab goes to the pay page;
   - a forged item in `sessionStorage` (`network: 'pay'`, another origin or path) draws nothing;
4. `/code-review` at high effort on the diff, then fix.
5. **PR.** Title: "Agents: Raed and Sara send a Pay now link that pays and makes the account". The body lists:
   - decisions E1-E22, with E17 (the saved-card guard's added condition), E20 (the join step for pay-link accounts) and E22 (the Egypt line ships neutral) called out as changes the owner should know about;
   - the owner's questions first (§11): the Egypt line's names, `cancel_at_period_end` for unclaimed payments, and the general pre-hijack fix;
   - the hand-run migrations: the 2 files, `pay_links` first;
   - `LISTEN_PAY_LINKS` (off by default) and the switch-on conditions below;
   - the open points.

   Never merge until the owner says "yes merge it".
6. **Deploy notes.**
   - Upload the files with "Server deploy" (`inspect` then `deploy`, staging then live) and run the 2 migrations by hand.
   - Nothing changes until the switch is on. Before the migrations, `/pay` shows `missing`. After them, `unavailable`, and the tool is not offered (E13).
   - Staging stays off while `LISTEN_LIVE_ACTIONS` is unset there, as it must be for everything else (E14). Set `LISTEN_PAY_LINKS=false` there too.
   - No `composer install` is needed: no new package.
7. **Switch-on conditions on live.** Each step needs the owner's yes. Then `LISTEN_PAY_LINKS=true` goes in live's `.env`:
   - `pay-links:check-prices`, run read-only, shows every plan and cycle `ok` (E12);
   - Stripe Radar rules against card testing are set in the dashboard, for example: block when the CVC check fails, and review or block many cards from one IP or device. These are the Stripe account's own settings;
   - a read-only check that `$request->ip()` on live is the visitor's own address, not a CDN edge (E18). The recent `users.registration_ip` values must be many and varied, and none in Cloudflare's ranges. If it fails, the limiters and the decline counter would block whole regions, so trusted proxies must be set up first (a separate change);
   - a read-only check on live that the house widget's origin (`ctx.origin`, the address it calls the agent API on) equals `config('app.url')`. If not, the website chat's "Pay now" is not drawn at all (§6.6 "Origin"), so `APP_URL` must be fixed first;
   - the Egypt line is the neutral `pay_link.egypt_plain` (E22). The owner's answer on naming InstaPay and Vodafone Cash does not hold up switching on: a yes comes as its own follow-up change (§7).

---

## 11. Open points (not settled by code; for the owner or the device tests)

1. **Trial preselected for existing free members.** An eligible free member sent to `billing.page` by "Sign in to continue" lands on the checkout's free-trial choice, which is checked by default (billing.blade.php:1358-1385). Trials are off on live today. If they come back on, decide whether a pay link should preselect "pay now". That would need a new query parameter, not in this PR.
2. **The general Google/Apple pre-hijack fix: for the owner.** This PR covers pay-link accounts only (E20): their first Google, Apple or Firebase join ends the account's other sessions and rotates `remember_token`. Doing the same for every account, and rotating the password as the usual defence does, would change sign-in for all members. A member who registered with a password, never confirmed it, then used "Continue with Google" would find their password no longer works. They would have to use Forgot password. The owner decides whether that is wanted, as its own PR. The four join points are AuthController.php:359-366, :517-522 and :693-698, and PhoneAuthBridgeService.php:206-230.
3. **The saved-card guard is wider than the decision: for the owner.**
   - E6: `billing.subscribe` without a card is guarded too.
   - E17: the guard also holds while the card that would be charged is still the pay link's own card. Without it, the decision's own condition ("until the email is confirmed") is lifted by the mailbox's owner, through the confirmation link or a Google join, so it does not protect the payer as intended.
   - The cost: the payer, too, types their card once for extra credits or a plan change until they save another card.
   - Renewals of the plan bought are not touched (decision). If the typed email was someone else's, the plan renews on the payer's card until it is cancelled. Change, the team's refund and the payer's own bank are the remedies.
4. **Device tests** (code cannot answer):
   - a link tapped in WhatsApp on iPhone and on Android: in-app browser or default browser;
   - do Apple Pay and Google Pay show there;
   - does the session survive, and does `Referrer-Policy: strict-origin` keep the wallets working;
   - the app's sign-in tab counting as the app for 15 minutes;
   - **signing in inside WhatsApp's in-app browser**, on iPhone and Android, from a WhatsApp-opened link. Try the existing-email hand-over ("Sign in to continue"), then password, Google and Apple sign-in, then Forgot password on a new pay-link account. The site's Google button uses Firebase `signInWithPopup` (login.blade.php:1109, :1163; register.blade.php:1055, :1109), which often fails in in-app browsers, and Google refuses sign-in in embedded web views. If it fails there, add one short line to the existing-account panel: open the link in the phone's browser to sign in with Google. It must not name the app.
5. **Live WhatsApp state** (not queried):
   - is Raed or Sara attached to a real number, and which;
   - is it Meta's test number;
   - coexistence echoes that pause the agent for 12 hours.

   Also Meta's allowance of `cta_url` on the number's tier. The design assumes `cta_url` is a free-form message, allowed inside 24 hours. If Meta refuses its form, the words go out as text with the link, once (§6.7).
6. **Stripe Radar rules** for card testing are set in Stripe's dashboard, not in code. They are a switch-on condition (§10 Part D step 7), not only a recommendation.
7. **No browser conversion on the pay page** (E8). Google Ads and ChatGPT Ads still get the sale from the server, from the captured click. Confirm that the owner does not need the browser `gtag` conversion for these sales.
8. **The paid welcome email after Change.** It may already have gone to the first address: accepted, it holds no secret.
9. **The Egypt line's names: for the owner** (§7, E22). The line ships neutral: "Other ways to pay in Egypt" / «طرق دفع أخرى في مصر». It leads to sign-up and then the checkout with InstaPay preselected, and names no method. Should it name them ("Pay by InstaPay or Vodafone Cash instead"), as Claude's decision 17 first had it? If yes, a follow-up change switches it to `pay_link.egypt` and adds the sentence in §7 to CLAUDE.md, dated with the owner's yes. If no, nothing changes.
10. **Unclaimed payments that renew: for the owner.** A `paid_unclaimed` subscription stays live in Stripe until the team acts, so the payer would be charged again next period. The decision says the refund is manual and "nothing automatic". So this PR only logs and counts renewals and shows the Stripe status in the admin list. Should the site set `cancel_at_period_end` on the subscription by itself when a row becomes `paid_unclaimed`? That refunds nothing; it only stops future charges.
11. **The paying browser's one sign-in** (E16). It works for 60 minutes after the account is made, once, and only while the account is as it was made. A payer who comes back later signs in with Google, Apple or Forgot password (decision 6), as the success page already says.
12. **The site-wide breaker is easy to trip: an accepted trade-off.** Ten declines in an hour, which two addresses on four links can reach, pause every pay link for an hour (E18). A tester can stop sales from pay links for an hour, but cannot test cards in bulk on the shared Stripe account, and the team gets a `Log::error`. The owner may want a different number (`SITE_DECLINES_HOUR`).

---

## Review notes (three adversarial reviews, 11 December 2026)

Each finding was checked against the code at `8f02c658`. All 40 (security 10, money 13, platform 17) were right about the code. Findings that two or three reviewers raised are counted once below. Where a fix was not taken as proposed, the reason is given. The decisions file stays binding. Where a finding went against a decision, the decision is kept and the point goes to the owner (§11).

**Fixed as proposed, or with the same effect**
- The payer's nonce as a lasting sign-in key (security, blocker) → E16, §3.5 `payerMaySignIn`, §4.3 `show`/`answer`, F8; tests 9.7 #8b.
- `retire()` cancelling a paid subscription; outcomes read from the subscription's status (security and money, blockers) → E15, §3.5 `retire()`, `pay()` steps 10, 16 and 18, `finish()` step 3; tests 9.2 #13b-13g.
- Claimed before the plan is on (money) → E21, `finish()` step 9; test 9.2 #12 rewritten, since the sync never throws.
- The user made but the row's `user_id` write lost (money) → §3.3 (`stripe_id` in the INSERT, `user_id` in the same transaction), `finish()` step 6; test 9.2 #12b.
- Paid subscriptions the row no longer names (money) → E1, `linkSubscriptions`, `fromWebhook` by customer, the decline steps inside `finish()`'s lock with compare-and-clear; test 9.2 #13e.
- `requires_action` shown as "went through" (money) → `finish()` answers 402 to the browser, §5.5 `finishLoop`, new strings; tests 9.2 #13g, 9.7 #3b.
- Staging (security, money, platform) → E13 (off by default), E14 (`enabled()`, `fromWebhook`, `sweep`, `afterClaim` need `LiveServer`), the host hash in idempotency keys; test 9.3 #9.
- Card testing (security) → E18: the site-wide breaker, mint caps per network address and per day, every limiter on `$request->ip()`, and Radar rules as a switch-on condition; tests 9.3 #10, 9.8 #3.
- `changeEmail` leaving other sessions (security) → §3.5 `changeEmail` step 6. It also writes the new `password_check`, so E16 and Change do not collide.
- The ChatGPT context and the Referer (security) → §3.4 `capture`; test 9.2 #15.
- A case-sensitive "has an account" (security, money) → `accountFor`. It keeps the indexed exact match first and adds `LOWER(email)` last, so live's case-insensitive collation still answers from the index for existing accounts.
- `paid_unclaimed` renewals (money) → logged and counted (`renewals`), with the Stripe status in the admin list; test 9.3 #11.
- Fixture order (money) → §9.1 re-derived per scenario. The fix as written (queue the empty list only for retries) was not enough on its own: `finish()` now lists subscriptions too.
- Pages "calling nothing at Stripe" (money, platform) → reworded to "creates nothing at Stripe" (one cached price read). The tests warm `stripe_price_meta:*` and assert no POST and no customer, subscription or card request.
- The quote's locale (platform) → §3.4 `quote()`; test 9.8 #3b.
- The CLAUDE.md wording (platform) → §7 records only the owner-approved wallets; the Egypt line is an owner point, and since the re-attack it ships neutral (E22).
- `cta_url` refused (platform) → §6.7, one text fallback; test 9.9 #7.
- `after('media')` (platform) → §2.2, no `after()`.
- `afterClaim` ignoring the stop switches and blocking the response (platform) → §6.8, §3.5 `finish()` step 15; test 9.9 #9.
- The `listen` sender labelled "You" (platform) → §6.8 labels; test 9.9 #10.
- The button drawn above the words on the website (platform) → the wording is now channel-neutral ("sent with your reply", never where), not a redraw. That keeps the widget, which every member's site shares, additive only; test 9.8 #9b.
- The language of a reused link, and a button for a dead link (platform) → §2.4, §3.4 `mint`, §6.7 `sendPayButton`; tests 9.9 #6 and #8.
- A forged filled button on members' sites (platform) → §6.6, which checks the origin and the path.
- The theme toggle dead in final states (platform) → §5.2, wired in the head script.
- The 1024 cut slicing a URL (platform) → §6.7 `buttonText`; test 9.9 #2.
- The wrong `say` for a signed-in member (platform) → §3.4, a variant of `sent`; test 9.8 #3c.
- Private test helpers (platform) → new traits, §9.1 and Part C. The existing tests stay unchanged.
- The local sandbox sweep (platform) → §3.6 and Part D: `LISTEN_LIVE_ACTIONS=true` locally.
- Sign-in inside WhatsApp's browser (platform) → §11.4.

**Fixed differently (the reviewer's proposed fix was not taken)**
- **IP source** (money, minor): proposed "count declines on `clientIp($request) ?? $request->ip()`". Rejected. `clientIp()` takes `CF-Connecting-IP`, `True-Client-IP`, `X-Real-IP` and `X-Forwarded-For` from any request (LocalizedPricingService.php:975-1006), and no trusted proxies are set (bootstrap/app.php). A card tester would send a new header with each request and never be counted. Every guard uses `$request->ip()`, as the `register` limiter does, and the capture's `ip` does too, as `registration_ip` does (AuthController.php:231). The reviewer's worry stays: a CDN edge in `ip()` would block a whole region. So a read-only check on live is a switch-on condition (§10 Part D step 7).
- **Staging escape hatch** (security): proposed `|| str_starts_with(config('cashier.secret'), 'sk_test_')` in `enabled()`. Not taken. The repo has no `config/cashier.php` and reads `services.stripe.secret` (config/services.php:197). One gate is clearer: a local sandbox run sets `LISTEN_LIVE_ACTIONS=true`, which also lets the sweep and the webhook branch run there.
- **A fresh Stripe customer per takeover** (security): not taken. The backstop finds a link by its one customer (E1); with fresh customers the lookup and the index would have to cover every earlier id. Detaching instead (E19, the money reviewer's own fix) closes the same hole: a declined card on a decline, every card on a takeover, every card but the paid one after the claim, and every card on expiry or lock.
- **The Google/Apple pre-hijack fix as a switch-on condition** (security): narrowed. In this PR, pay-link accounts get it (E20): their first Google, Apple or Firebase join ends their other sessions and rotates `remember_token`, whether or not the email was confirmed first (the mailbox owner can confirm through the link before joining). Their password is left alone, because only the mailbox owner can have set one: there is no password change for a signed-in member, only the reset to the mailbox. The general fix changes sign-in for every member: a member who registered with a password and never confirmed would lose that password on their first Google sign-in. That is the owner's call (§11.2). Since pay-link accounts are covered, it does not block switch-on.

**Changes no reviewer asked for, made while fixing**
- E13's default is now **off** (`LISTEN_PAY_LINKS=false`). Running the migrations by hand no longer switches the feature on before the switch-on conditions (§10 Part D step 7).
- E20 covers a fourth join point the reviews did not list: `PhoneAuthBridgeService::syncGoogleFirebaseIdentity`, the Firebase Google button. It also triggers on the first social identity rather than on "email unconfirmed", because the confirmation link alone would lift the latter.
- `retire()` writes `CancellationLog::siteEnds` only after the void went through, so a subscription that turned out paid is never marked as ended by the site.
- The decline is counted even when the clean-up fails (`retire()` → `failed`). Only money (`paid`, or an intent now `processing`) overrides a decline.

**Decisions kept, points for the owner (§11)**
- The saved-card guard: the decision's "until the email is confirmed" is kept. E17 adds "while the card is the pay link's own", because the confirmation link and a Google join are in the mailbox owner's hands. This is an addition, not a reversal (§11.3).
- Unclaimed renewals: the refund stays manual, as the decision says ("nothing automatic"). Setting `cancel_at_period_end` by itself is asked, not done (§11.10).
- The Egypt line: CLAUDE.md is the owner's rule, so the line ships neutral (E22, since the re-attack). Naming the methods is asked in the PR, and a yes comes as a follow-up change (§7, §11.9).
- Residual risk, accepted under the decision "renewals are not touched": if the typed email was someone else's, the plan renews on the payer's card until it is cancelled (§11.3).

---

## Re-attack notes (11 December 2026)

An independent attacker checked the revised §3.5 and §4.3. Each item was checked against this spec and the code at `8f02c658`. All three were right, and all three are closed here.

1. **Egypt line names InstaPay and Vodafone Cash by default (platform, major; finding 24 not closed).** Right: F5, §5.3 item 7, §5.3 "Names" and §5.6 still drew `pay_link.egypt` with the method labels, and the neutral words were only a fallback. Done as proposed:
   - E22 (new in §0). F5, §4.3 `show`, §5.3 items 7 and "Names", and §5.6 now use `pay_link.egypt_plain` alone. The `egypt` and `or` keys are gone from §5.6, and §7 keeps their wording for a follow-up change after the owner's yes.
   - §7, §8, §10 Part D steps 3, 5 and 7, §11.9 and the review notes match.
   - Tests: 9.6 #3 checks the line in `en` and `ar`, with no method name in the HTML (case-sensitive) or in the visible text (any case). 9.6 #8's regex now also refuses the four names.
   - Decision 17 is Claude's own, so only its wording is reversed, for the reason in E22. Its link and its preselected method stay. Not changed: the house agent's rule in §6.4 ("In Egypt, the payment page also offers InstaPay or Vodafone Cash, after making an account"). Those are the agent's words in chat, which the twelfth exception in CLAUDE.md allows. They are still true: the line leads to sign-up and then the checkout, which offers both.
2. **`finish()` turns a row whose account works into `paid_unclaimed` after 3 quick failures (money, major, new).** Right. The old rule counted any `Throwable` in steps 6-12, so steps 7-12 counted too, and they run after the account exists. `DemoHistoryImporter::syncStorageForPlan` was not rescued (the checkout calls it unguarded too, BillingController.php:820), and the page polls every 2 seconds. Done, with these changes to the proposed fix:
   - **One test for "the account exists"**: `accountOf` (`user_id`, else `stripe_id === stripe_customer_id`, an indexed column). Steps 3 and 6 both use it.
   - **Step 6 "Failures"** (§3.5):
     - Before the account exists, a failure counts only for the backstop, at most once every 5 minutes, never for a lock not got, and makes the row `UNCLAIMED` only after 3 counted failures and 30 minutes since `paid_at`.
     - Once the account exists, steps 8 and 10-13 are each rescued (`stepFailed`, ids only, never the exception's message), and a failure that escapes steps 7-14 gives `pending`.
     - The proposed fix said step 9's E21 rule claims such a row. That rule only runs when step 9 is reached, so the claim after `PLAN_WAIT_MINUTES` now sits in the catch around steps 7-14 itself.
     - The email lock is taken only before the account exists, with `->get()` for the backstop, as the link lock is.
   - **Step 3, not in the proposed fix.**
     - A `mismatch` on a row whose account exists is noted (reason and `Log::error`, written once, shown in "Needs the team") and no longer unclaimed. The account holds a live subscription, and the refund list must never ask the team to cancel it.
     - `paid_cancelled` stays `UNCLAIMED` even with an account: nothing is live, the refund is owed, and claiming it would send "your plan is active" on WhatsApp.
     - So the rule reads "no failure, and no live subscription, makes a row with an account `UNCLAIMED`", not "nothing can".
   - §2.5 (the diagram and the `paid` line), §2.6, F11, §8 (a new row) and §10 Part A (the filter) match.
   - **Tests.** The proposed 12c ("10 browser polls leave the row `paid`, then `claimed` once the plan is on") cannot pass once step 11 is rescued: the first poll claims. So it is split up:
     - 9.2 #12c: the importer always throws, and the row is claimed on the first poll. A step that escapes keeps the row `pending` through 10 polls and 3 sweeps, then it is claimed after 30 minutes, never unclaimed.
     - 9.2 #12d: the create always throws, and it is counted only by the backstop, once every 5 minutes, and unclaimed only after 30 minutes.
     - 9.2 #12e: a held email lock is never counted.
     - 9.2 #11: a `mismatch` with an account.
3. **The website's "Pay now" puts the token in the DOM of pages Clarity records (security, major, new).** Right. The house widget runs on home, pricing, samples, agents-landing, contact and `seo.*` (scripts.blade.php:1334-1340), all of them in `Clarity::PUBLIC_PAGES` (Clarity.php:43). The widget's shadow root is open (agent-widget.js:475), and it has no `data-clarity-mask`. The same pages also run the analytics, the pixel and custom head code (seo.blade.php:43-47), whose click data keeps a link's address. Whether Clarity keeps `href` no longer matters: the design does not depend on it. Done, with these changes to the proposed fix:
   - **The proposed click handler was wrong.** It called `window.open(url, "_blank", "noopener,noreferrer")`, which by the HTML standard always returns `null` when `noopener` (or `noreferrer`) is given. Its `if (!w) location.assign(url)` would then send the chat page away on every click, as well as opening the tab. §6.6 calls `window.open(url, '_blank')`, cuts `w.opener` by hand in a `try`, and uses `location.assign` only when the tab was blocked. The pay page now receives the chat page's address as Referer, which holds no token and is stored nowhere (§6.6).
   - **The pay branch is its own `isPayItem`/`payItem`.** The member branch stays byte for byte as it was. An item without a label is not drawn, so the old `l.label || l.url` fallback can never write the address as text.
   - **An item marked `pay` that fails the origin and path check is not drawn at all.** Before, it was drawn as an ordinary link with the address in its `href`, which would bring the leak back if `app.url` and the widget's origin ever differed. Members' links never carry `pay`. A read-only check on live that the two match is now a switch-on condition (§10 Part D step 7), since a mismatch means no button.
   - The CSS gets a button reset.
   - §2.4's list of where the token appears, and §8, now say the token is in the widget's memory and the visitor's own `sessionStorage`, never in the DOM.
   - **What is left, said plainly** (§6.6): a script on the page that reads `sessionStorage` on purpose. Recorders do not.
   - **Tests.** The repo has no JS test runner. 9.8 #9 asserts on the source of `payItem`: no `href`, `dataset`, `title` or `noopener`, and no `setAttribute` but the mask. Part D step 3 checks the drawn shadow root in a browser for any attribute holding `/pay/`, after a reply and after a reload.

No owner decision is touched. Decision 17's wording is Claude's own, and it is reversed with the reason given in E22. The Egypt question stays with the owner (§11.9).
