# Start here: getting Listen onto the App Store

This is your list, in order. Each step says what to click and what to type. You need no
Mac and no iPhone for any of it, except step 6, where someone with an iPhone tries the app.

- What Apple's rules ask and how each is handled: `APPLE-RULES.md`.
- What to type in every box of the listing: `APP-STORE-LISTING.md`.
- What the person with the iPhone checks: `TESTFLIGHT-CHECKLIST.md`.
- Every known reason for a rejection and where it stands: `PRE-SUBMISSION-AUDIT.md`.

Two things to know before you start:

1. **Secrets never go in chat, email or the code.** The two key files Apple gives you
   (they end in `.p8`) go only where the steps below say: one into GitHub's secrets, one
   onto the server. Keep a copy of each in your password manager; Apple lets you download
   each one only once.
2. **Nobody can promise that Apple approves the first time.** Everything that is known to
   cause a rejection has been closed or is named in `PRE-SUBMISSION-AUDIT.md`. The two
   that cannot be brought to zero are "this is a website in an app" (4.2) and "paid
   features without Apple's payment" (3.1.1). Section 9 says what to answer if either comes.
3. **The largest risk left, and what you decided about it (29 November 2026).** Today a
   new free member gets one short free try and then nothing more each month. In the
   iPhone app that member is told, truthfully, that the try is used, and is offered
   nothing, because Apple forbids pointing to the website's plans. A reviewer who makes
   their own account can see that and ask for Apple's in-app purchase. You chose to
   submit as it is (choice A in table 4 of `PRE-SUBMISSION-AUDIT.md`). If Apple objects,
   the other two choices are still open then.
4. **Send it before April 2027.** From that month Apple accepts only apps made with its
   next build tool and asks for one more set of pictures. Before then, everything here is
   as Apple wants it. Later, tell me first (step 9).

---

## 1. The Apple developer account (you are doing this now)

Enrol **SoliCode Ltd** as an organisation at https://developer.apple.com/programs/enroll/
(99 US dollars a year; Apple checks the company through its D-U-N-S number, which can take
a few days). When Apple's email says the membership is active, go on.

Then, once: https://developer.apple.com/account → **Membership details**. Copy the
**Team ID** (ten letters and digits). You will type it in steps 3 and 4.

## 2. Tell Apple about the app (developer.apple.com, 10 minutes)

https://developer.apple.com/account/resources → **Identifiers** → **+**

1. Choose **App IDs** → Continue → **App** → Continue.
2. Description: `Listen`. Bundle ID: **Explicit**, `studio.listenai.app`.
3. In the list of capabilities tick these three, nothing else:
   - **Associated Domains** (links to the site open in the app)
   - **Push Notifications**
   - **Sign in with Apple** (leave it as "Enable as a primary App ID")
4. Continue → **Register**.

Then the key the **server** uses: same page → **Keys** → **+**

1. Key name: `Listen server`.
2. Tick **Apple Push Notifications service (APNs)**. If it asks: environment
   **Sandbox & Production**, key restriction **Team Scoped (All Topics)**.
3. Tick **Sign in with Apple** → Configure → primary App ID: `studio.listenai.app` → Save.
4. Continue → **Register** → **Download**. The file is `AuthKey_XXXXXXXXXX.p8`; the ten
   characters are the **Key ID**. Save the file in your password manager now: it cannot be
   downloaded again.

Last, so that members who hide their email with "Sign in with Apple" still get Listen's
emails (verification, password reset): same site → **Services** in the side list →
**Sign in with Apple for Email Communication** → **Configure** → under "Email Sources"
press **+** → add the domain `listenai.studio` and the address Listen's emails come from
(`help@listenai.studio`, unless the server's settings say another; it is the "from"
address on any email the site sent you). Apple accepts the domain only
if its emails are signed in the usual way (SPF or DKIM), which a working mail service
already does; the row shows a green tick when it passes. Without this, emails to those
members are dropped by Apple.

## 3. App Store Connect (15 minutes)

https://appstoreconnect.apple.com

**The key GitHub uses to build and upload.** Users and Access → **Integrations** →
**Team Keys** → **Generate API Key** (or **+** if a key exists already)

1. Name: `GitHub build`. Access: **Admin** (Apple needs this role to make the signing
   certificate by itself, so no certificate is ever stored anywhere).
2. Generate → **Download** the `.p8` file (once only; password manager). Note the
   **Key ID** on its row and the **Issuer ID** at the top of the page.

**The app's record.** Apps → **+** → New App: the values are in `APP-STORE-LISTING.md`,
section 1.

## 4. Six secrets in GitHub (5 minutes)

GitHub → the `listen` repository → Settings → Secrets and variables → Actions →
**New repository secret**, six times:

| Name | Value |
|---|---|
| `APPLE_TEAM_ID` | the Team ID from step 1 |
| `APPSTORE_API_KEY_ID` | the Key ID of the `GitHub build` key (step 3) |
| `APPSTORE_API_ISSUER_ID` | the Issuer ID (step 3) |
| `APPSTORE_API_KEY_P8_BASE64` | the `GitHub build` key file as it is: open it in Notepad, select all, copy, paste |
| `APPLE_SERVER_KEY_ID` | the Key ID of the `Listen server` key (step 2) |
| `APPLE_SERVER_KEY_P8` | the `Listen server` key file as it is: open it in Notepad, select all, copy, paste |

The last two are how the website gets its key (step 5): you never touch the server.

To open a key file in Notepad: right-click the `AuthKey_....p8` file → **Open with** →
**Notepad**. It is five short lines starting with `-----BEGIN PRIVATE KEY-----`: select all
(Ctrl+A), copy (Ctrl+C), paste into the secret's value box, **Add secret**. Then close
Notepad without saving anything. Mind which file is which: the Key ID is in each file's
name (`AuthKey_` followed by the Key ID).

## 5. The site: done on 18 November 2026; the server settings wait for the key

**Already done, nothing for you to do here.** All nine pull requests were merged on 18
November (#356 to #364), deployed with the **Server deploy** workflow (`inspect`, then
`deploy`, staging first, then live), and the two migrations were run on both servers.
They added three columns to the members table (`ai_consent_at`, `apple_id`,
`apple_refresh_token`) and nothing else.

What that changed for people today:

- **Website:** members can delete their own account (Account → Delete my account). The
  yearly offer bar is unchanged on the website.
- **Android app:** the offer bar no longer shows inside it, even to a visitor; the empty
  band above the studio's tabs is gone; "Delete my account" works inside the app.
- **iPhone app:** everything it needs from the site is live and waits for it: the Apple
  sign-in button, the question before a first voice, links into the app, notifications.

Checked after the deploy: live answers normally in both languages; the offer bar is on
the website and in neither app; the Apple button shows in the iPhone app only; the link
file answers (with empty `details` until the Team ID is set, below).

What is left on the servers is only this, once you have the key from step 2.

**Server settings: I do this, from the two secrets of step 4.** Tell me they are in
GitHub. I run **Server deploy** with the mode `apple-keys`, on staging and then on live.
It checks the key is a real Apple key before changing anything, writes `APNS_TEAM_ID`,
`APNS_KEY_ID`, `APNS_PRIVATE_KEY` (the key as one line) and
`IOS_APP_BUNDLE_ID=studio.listenai.app` into each server's `.env` (the old `.env` is
kept), removes `APNS_SANDBOX` if it is there (TestFlight and App Store builds use Apple's
real notification service), and rebuilds the settings. The key is never printed, and
never passes through chat or email. The same key serves notifications and Sign in with
Apple.

The job then checks, and I read its answers:

- The site reads the key: notifications to iPhones and Sign in with Apple are ready.
- The links file (`/.well-known/apple-app-site-association`) names the Team ID followed
  by `.studio.listenai.app`, so links to the site open in the app. The public copy can
  take up to an hour to change: it is cached.
- The server reaches Apple's notification service over HTTP/2, which notifications to
  iPhones need.
- Then I check that the Android app still looks and works as before.

Account deletion needs one more thing on **live only**, which is already there:
`LISTEN_STRIPE_TRIAL_ACTIONS=true`. With it, deleting an account cancels a running card
subscription on the spot, as you chose. On staging it stays off, so nothing there can
touch a real customer's subscription: staging refuses to delete an account that is paying.

## 6. The first build, onto a real iPhone (TestFlight)

GitHub → **Actions** → **iOS build** → **Run workflow** → branch `main` → tick **Sign the
build and send it to TestFlight** → Run. (There is no app file for you to download or
upload: GitHub's Mac builds the app, signs it and hands it to Apple by itself, with the
four secrets of step 4.)

- It takes about 50 minutes and costs about 3 US dollars of GitHub's Mac time (two Mac
  jobs: the checks, then the signing and upload). A run without the tick is about half an
  hour and 2 dollars.
- **This is the one part that could not be tried before your Apple account existed.** The
  checks half is proven; the signing and upload half runs for the first time here. If it
  goes red, send me the run's link: it is a fix on my side, not something you did wrong.
  No iPhone has to be registered in the Apple account for it, and no certificate is stored
  anywhere: Apple makes and keeps the signing certificate itself.
- When it is green, the build shows in App Store Connect → the app → **TestFlight** after
  10 to 30 minutes ("Processing", then ready).
- Send me the link of that first green run too. I read in its record that Apple signed
  the app with notifications, Sign in with Apple and links to the site all switched on;
  that can only be read there, on the first real upload.
- If the download of the app's parts from GitHub fails, the run now tries it four times by
  itself. A red run that says "could not be downloaded" is a network fault on GitHub's
  side: press **Re-run jobs**.

Who tries it: the person needs an iPhone with iOS 16.4 or later (an iPhone 8 or newer) and
the free **TestFlight** app.

- App Store Connect → Users and Access → **+** → their email, role **Developer**, access
  to this app only. They accept the invitation by email.
- TestFlight tab → **Internal Testing** → **+** → a group named `Team` → add them → add
  the build. They get an email with the link to install.

Give them `TESTFLIGHT-CHECKLIST.md`. It is the only check of the things that need a real
iPhone: sound with the screen locked, a notification arriving, the microphone, saving a
file, signing in. **These were not checked by me and cannot be without an iPhone.**

## 7. The reviewer's account

Apple's reviewer needs to sign in and see everything. Make a new member for Apple (not the
one Google's reviewers use, so each stays clean):

1. On the live site, register a member with your Gmail address with `+apple-review` before
   the `@`, and a strong password you keep.
2. In the admin panel, give that member the plan that opens every feature, as you did for
   Google's reviewer, and create one voice agent in it (the reviewer is told to open it).
3. Do not open the studio with it in the iPhone app: it should still be asked the question
   before a first voice when the reviewer signs in.

Its email and password go in App Review Information (`APP-STORE-LISTING.md`, section 7).

## 8. Fill in the listing

**Most of it I fill from GitHub**, with the "GitHub build" key: Actions → **App Store
page** → Run workflow, first with `check` (it lists what it would change and changes
nothing), then with `fill`. It types every value of `APP-STORE-LISTING.md`, exactly:

- the name, subtitle, description, keywords, promotional text and links, in English and
  in Arabic
- pictures 1 to 7 in the large size Apple requires, in both languages
- the version number (`1.0.0`), copyright and manual release
- the categories, content rights and age rating
- the notes for Apple's reviewer
- a free price, and every country except China mainland

Then it reads everything back from Apple and checks it matches. It never submits.

**What Apple does not let a key do, so it stays on the website** (Claude in Chrome can
do the clicking; the file it reads says which parts):

- **App Privacy**: the answers of section 5 of `APP-STORE-LISTING.md`, then **Publish**
  (you read them and press it).
- **Pricing and Availability**: untick **Make this app available** for Apple Silicon Mac
  and for Apple Vision Pro.
- **App Review Information** on the version page: the reviewer's user name and password
  (step 7), and your name, phone and email for Apple to reach you.

## 9. Send it to Apple

On the version page: choose the build from TestFlight → **Add for Review** → **Submit**.
Reviews usually take one to three days. Apple writes to the account's email and in App
Store Connect → the app → **App Review**.

Before you press Submit, `PRE-SUBMISSION-AUDIT.md` must have no open line, the tester's
checklist must be done, and the site's side must be live (step 5).

**If Apple rejects it**, send me the message as it is before answering. The likely ones:

- **4.2 "Minimum functionality" (it is a website).** The answer lists what the app adds
  (the review notes already do) and offers a short video from the tester's phone: sound
  on the lock screen, a notification, saving a file.
- **3.1.1 "In-app purchase" (paid features bought elsewhere).** The app sells nothing and
  shows no price or link, and the notes say plainly that the plans are sold on the website
  only (Apple's rule 3.1.3(f) allows a free companion app to a paid web service). If Apple
  still insists, the choice is yours: give free members a monthly allowance in the app,
  sell the plans through Apple's payment inside the iPhone app (a large piece of work, and
  Apple keeps 15%), or both. Table 4 of `PRE-SUBMISSION-AUDIT.md` has the detail.
- **5.1.2 "Who receives the data".** The page before a first voice names the provider and
  asks for a yes; the notes say where it is.
- **2.1 "We could not sign in" or "something did not load".** Usually the reviewer's
  account or a server problem at that moment: check the account works, answer, resubmit.

After approval the app is not public until you press **Release this version** (the
listing is set to manual release).

**If you submit in April 2027 or later**, tell me before you run the build. From then
Apple accepts only apps built with its next tool (Xcode 27) and asks for pictures in one
more size, for a new iPhone model it calls "iPhone Duo". Both are changes on my side
(the build recipe, a new set of pictures, and a look at the app on that screen); nothing
in this guide changes for you.

---

## Later versions

Changes to the site show in the app at once and need no new version. A new version is
needed only when the app itself changes (`mobile/ios/`). Then: Actions → iOS build → Run
workflow with **upload** ticked and the new version name (for example `1.0.1`); the build
number goes up by itself.

Never change what the app shows about plans, prices or payment through the site after
approval. Apple treats behaviour that changes after review as grounds for removing the
app and closing the developer account (2.3.1, 2.5.19). On iPhone that switch does not
exist, on purpose.
