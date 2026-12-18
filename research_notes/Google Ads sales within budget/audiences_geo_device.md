# Audience, location and device levers for a small Google Ads Search advertiser (2024-2026)

Notes read on 18 December 2026. How to read the labels:
- **[Google]** = Google's own help, policy or developer page, fetched and quoted.
- **[Practitioner]** = agency, consultant or trade-press opinion.
- **[snippet]** = the wording came from a search-result summary only; the page itself was not opened, so treat the wording as unverified.
- "Read from table" = the fact is a cell in a Google table, not a sentence Google wrote.

## 1. Remarketing lists for search ads (RLSA) / "your data" segments on Search: eligibility, Observation vs Targeting, bid adjustments under Smart Bidding, use on free sign-ups

### Takeaway
The Search minimum is now 100 active users in the last 30 days (not 1,000), so a "signed up, not paid" list qualifies easily. Under Smart Bidding, audience bid adjustments are not supported; a list in Observation is a bidding signal, and a list in Targeting restricts who sees the ads, which is how practitioners build a separate campaign for known users.

### Cited Findings
- [Google] Search size rule, verbatim: Google Search Network segments "must have a minimum of 100 active visitors or users within the last 30 days. Customer lists also have the same eligibility." The same 100 figure is given for Display and YouTube. — [About audience segment size / your data segments](https://support.google.com/google-ads/answer/2472738)
- [Google] Membership duration: 30-day default and 540-day maximum for both Display and Google Search (read from table). "If you set a duration longer than the maximum, the visitor or user will be removed from the data segment at the maximum duration." — [same page](https://support.google.com/google-ads/answer/2472738)
- [Practitioner, conflicting] PPC Land reports the threshold became 100 across Search, Display and YouTube for all segment types (Search was previously 1,000), spotted by practitioner Dario Zannoni on Google's help page; Google made no formal announcement. The article's header is dated 23 December 2025 but its body dates the change to December 2024, so the date is unresolved. It also notes (paraphrase) that smaller audiences give automated bidding less optimisation signal and that Google published no performance guidance for small lists. — [PPC Land](https://ppc.land/google-slashes-audience-targeting-thresholds-to-100-users-across-all-networks/)
- [Practitioner, contradicted by Google's page] Jyll Saskin Gales (Inside Google Ads, ep. 102, 8 January 2026) says a remarketing list needs 1,000 active matched records before it can show ads. — [Inside Google Ads ep. 102](https://iga.buzzsprout.com/2295853/episodes/18400231-google-ads-remarketing-in-2026-your-cookie-proof-strategy-for-customer-match-demand-gen-rlsa-and-more); contradicted by [Google's size page](https://support.google.com/google-ads/answer/2472738)
- [Google] Targeting vs Observation: "Targeting restricts the reach of your ad group." Observation "won't change who can see your ads or where they can show." For Search Network and Shopping campaigns the page lists "Recommended usage: "Observation"". — [About Targeting and Observation settings](https://support.google.com/google-ads/answer/7365594)
- [Google] Under Smart Bidding the list is a signal, not a bid modifier: "For campaigns that use Smart Bidding, first-party audience segments added under the "Observation" setting will be used as signals for Smart Bidding strategies." Also: "All Smart Bidding strategies use signals from audience segments to improve your performance." — [Combining automated bid strategies with audience segments for Search ads](https://support.google.com/google-ads/answer/4782789)
- [Google] Manual adjustments: "If you make a manual bid adjustment to your automated Smart Bidding strategy, it won't be supported." In the compatibility table, audience (remarketing list) adjustments are supported only for Maximize clicks; not for Target ROAS, Maximize conversions or Maximize conversion value (read from table). — [About bid adjustments](https://support.google.com/google-ads/answer/2732132)
- [Google] Smart Bidding signal list: "Google Ads can optimize Search, Display, and Hotel bids based on which remarketing list someone belongs to." — [About Smart Bidding](https://support.google.com/google-ads/answer/7065882)
- [Practitioner] Jyll Saskin Gales recommends applying the remarketing list in Targeting mode to a Search (or Shopping) campaign: "your ads are only eligible to show if the user searches for something that matches to your keywords or feed" and the user already knows the business, which should make conversion more likely and help hit CPA/ROAS goals. — [Inside Google Ads ep. 102](https://iga.buzzsprout.com/2295853/episodes/18400231-google-ads-remarketing-in-2026-your-cookie-proof-strategy-for-customer-match-demand-gen-rlsa-and-more)
- [Practitioner, snippet] DataFeedWatch: "for SaaS, maybe they signed up for a demo or free trial. You should then make a remarketing list of those visitors and bid higher." (The "bid higher" part assumes manual bidding; it does not apply under Smart Bidding, per Google's table above.) — [DataFeedWatch](https://www.datafeedwatch.com/blog/rlsa-google-ads)
- [Practitioner, snippet] A B2B SaaS vendor blog suggests building an RLSA list of "users who signed up for a free trial but haven't converted to a paid plan" and segmenting lists as pricing-page visitors, trial sign-ups, customers. — [Growthspree](https://www.growthspreeofficial.com/blogs/rlsa-b2b-saas-2026)
- [Google, snippet] GA4-built lists: maximum lifespan of a remarketing list for Search ads is 540 days; remarketing lists in mobile-app views are not eligible for RLSA. — [GA4: Remarketing lists for search ads](https://support.google.com/analytics/answer/9759219)

### Inferences
- With about 250 free sign-ups a day (15-40 a day from the Gulf), a tag-based or GA4 segment "signed up, has not purchased" passes 100 active users in 30 days within days, even if limited to Gulf users (roughly 450-1,200 in 30 days). List size is not the constraint.
- Under Maximize conversion value, the only two things a list can do on Search are (a) inform bidding when attached in Observation, and (b) restrict reach when attached in Targeting. "Bid +50% on sign-ups" is not available without leaving Smart Bidding.
- The practitioner pattern that fits this account is a second Search campaign (or ad group) in Targeting mode for non-paying sign-ups, with broader keywords and upgrade-focused ad text, and payers excluded. This is a synthesis of the sources above, not a quoted recommendation.
- Because 12 of 13 sign-ups do not pay, the non-payer list is large relative to the buyer pool; Targeting-mode clicks from it are from people who already use the product, which is the audience the brief wants to convert.

### Gaps
- No source found with measured results (conversion rate or ROAS uplift) from RLSA aimed at free sign-ups of a low-priced SaaS.
- The exact date the Search threshold fell from 1,000 to 100 is unresolved (PPC Land contradicts itself; the Search Engine Land article on it returned HTTP 403).
- Not checked: whether a segment built from the purchase upload (Data Manager) can be used directly as an exclusion list for payers.

## 2. Customer Match: eligibility, list size, use on Search, consent and privacy

### Takeaway
Any policy-compliant account with good payment history can upload sign-up emails and use the list in Observation and as an Exclusion; Targeting mode and manual bid adjustments need 90 days of history and more than USD 50,000 lifetime spend. The list minimum for Search is 100 active users, and Google's consent policy bites for EEA/UK/Swiss users; Saudi law on marketing consent still applies locally.

### Cited Findings
- [Google] Base requirements: the account or manager account must have "A good history of policy compliance" and "A good payment history". — [Customer Match policy](https://support.google.com/adspolicy/answer/6299717)
- [Google] Tier threshold, verbatim: "If you have 90 days of Google Ads history and more than USD $50,000 total lifetime spend". Feature table (read from table): Targeting setting — yes for that tier, no for all other policy-compliant accounts; Observation setting — yes for both; Manual bid adjustments — yes / no; Exclusions — yes for both. "All policy-compliant advertisers can use Customer Match" for Observation and Exclusions. — [Customer Match policy](https://support.google.com/adspolicy/answer/6299717)
- [Google] Non-USD accounts: spend is converted to USD "using the average monthly conversion rate for that currency." Google "may remove access to Customer Match for any advertiser, including those with only partial access." — [Customer Match policy](https://support.google.com/adspolicy/answer/6299717)
- [Google] List size: "The requirement of 100 active users for customer lists is valid only for lists uploaded or refreshed after February 1, 2024." "Any list uploaded before February 1, 2024 must still meet the previous requirement of minimum of 1,000 matched users." — [Audience segment size page](https://support.google.com/google-ads/answer/2472738)
- [Google] Freshness: "Customer Match lists have a maximum membership duration of 540 days." "To stay eligible, a list must have at least 100 members added or updated within the last 540 days." "We recommend regularly refreshing your Customer Match lists." (methods: "continuous syncing with third-party CRMs or manual uploads"; no fixed frequency given). — [Your guide to Customer Match](https://support.google.com/google-ads/answer/10550383)
- [Practitioner, snippet] The 540-day cap was enforced from 7 April 2025 and applies to existing lists. — [Search Engine Roundtable](https://www.seroundtable.com/google-ads-customer-match-lists-expire-38904.html)
- [Google, snippet] Upload files: "all files submitted must have a minimum of 100 user records" (a file rule, separate from the active-user threshold). — [Fix Customer Match issues](https://support.google.com/google-ads/answer/7474166)
- [Google] Data rules: advertisers "may only upload customer information that you collected in the first-party context"; "Only use Google's approved API or interface to upload customer data"; the privacy policy must disclose that customer data is shared with third parties to perform services on the advertiser's behalf; advertisers must "Obtain consent for such sharing where required by law" and under Google policies including the "EU User Consent Policy". — [Customer Match policy](https://support.google.com/adspolicy/answer/6299717)
- [Google] EU User Consent Policy scope: applies to "end users in the European Economic Area, the UK and Switzerland"; requires legally valid consent to "the use of cookies or other local storage where legally required" and "the collection, sharing, and use of personal data for personalization of ads". — [EU user consent policy](https://www.google.com/about/company/user-consent-policy/)
- [Practitioner] Jyll Saskin Gales (January 2026): eligibility is restricted for targeting, but even when the list cannot be targeted, uploading it still helps because it informs Smart Bidding and optimized targeting; where eligible, lists work across Search, Shopping, Demand Gen, Video, Performance Max audience signals and Display. (All paraphrase of the episode, not her exact words.) — [Inside Google Ads ep. 102](https://iga.buzzsprout.com/2295853/episodes/18400231-google-ads-remarketing-in-2026-your-cookie-proof-strategy-for-customer-match-demand-gen-rlsa-and-more)
- [Practitioner, older: 2023 workshop transcript] Jyll Saskin Gales: set up website remarketing and upload a customer list even as a small business; Customer Match (targeting) eligibility requires USD 50,000 lifetime spend. — [Inside Google Ads ep. 23](https://jyll.ca/insidegoogleads/23)
- [Legal commentary, snippet — Saudi Arabia] CMS: controllers must obtain opt-in consent before processing personal data for direct marketing. Al Tamimi: prior consent is generally needed before sending advertising or marketing communications, and marketing must stop when consent is withdrawn. Baker McKenzie lists behavioural advertising and ad personalisation as needing prior opt-in consent. — [CMS expert guide, Saudi Arabia](https://cms.law/en/int/expert-guides/cms-expert-guide-to-data-protection-and-cyber-security-laws/saudi-arabia); [Al Tamimi](https://turtl.tamimi.com/story/law-update-issue-367-saudi-arabia-and-competition/page/11); [Baker McKenzie](https://resourcehub.bakermckenzie.com/en/resources/global-data-and-cyber-handbook/emea/saudi-arabia/topics/cookies-online-tracking-and-direct-marketing)
- [Vendor blog, snippet] Hashed emails still count as personal data under the Saudi PDPL when tied to a person. — [FlexyConsent](https://flexyconsent.com/blog/saudi-arabia-pdpl-cookie-consent-guide/)
- [Legal commentary, snippet] SDAIA proposed amendments to the PDPL implementing regulations that would reframe the marketing provisions (adoption not confirmed). — [Akin Gump](https://www.akingump.com/en/insights/alerts/saudi-data-and-ai-authority-proposes-amendments-to-implementing-regulations-of-the-pdpl-10-key-proposed-changes)

### Inferences
- At about USD 8 a day actually spent (40% of USD 20), reaching USD 50,000 lifetime spend would take roughly 17 years, so unless the account has large past spend, Customer Match here means Observation + Exclusions + Smart Bidding signal only. Targeting mode on Search has to come from tag-based / GA4 "your data" segments (question 1), which have no spend threshold.
- Useful low-effort uses at this tier: upload all sign-up emails (hashed) as one list in Observation so Smart Bidding sees it, and upload payers as a second list to exclude from any "convert the sign-ups" campaign.
- The EU consent policy does not cover Gulf users by its own terms; the practical consent duty for Gulf users comes from local law (Saudi PDPL) and from Google's first-party and privacy-policy disclosure rules. The site's sign-up consent wording and privacy policy would need to cover sharing email addresses with an advertising platform. This is my reading, not a quoted legal opinion.
- Three different "100" rules exist and should not be mixed: 100 active users in 30 days to serve; 100 members refreshed within 540 days to stay eligible; 100 records per uploaded file.

### Gaps
- No dated Google announcement found for when Observation/Exclusion access opened to all policy-compliant accounts (the brief's "2023-2025 changes"); the policy page shows the current state only.
- Match rate for Gulf users' emails is unknown; no source found.
- No source found on privacy law for Kuwait, Oman, Bahrain, UAE or Qatar as it applies to uploading emails to an ad platform. The Saudi points are search-snippet level and not legal advice.
- No source found that addresses Customer Match specifically under Saudi law.

## 3. Does Smart Bidding use "your data" segments automatically even when they are not attached to the campaign?

### Takeaway
Documented only for Customer Match lists: Smart Bidding auto-includes every Customer Match list in the account unless the account opts out. For tag-based website segments Google's wording is narrower: segments "added under the Observation setting" are used as signals, so attaching them is the safe reading.

### Cited Findings
- [Google] Verbatim: "campaigns using Smart Bidding and optimized targeting will auto-include all the Customer Match lists in your account" (stated as starting Q2 2022). "Smart Bidding and optimized targeting will automatically learn which Customer Match lists are helpful". "This will not affect the targeting settings for your campaign." — [Your guide to Customer Match](https://support.google.com/google-ads/answer/10550383)
- [Google] "Customer Match lists won't be used if you're using manual bidding strategies." "Customer lists applied to campaigns will not be impacted." Opt-out is the account setting "Use all Customer Match lists in Smart Bidding or Optimized Targeting" (Admin > Account settings > Customer Match). — [Your guide to Customer Match](https://support.google.com/google-ads/answer/10550383)
- [Google, internally inconsistent] The same page says auto-inclusion "is available for YouTube, YouTube Video Action campaign, and will soon be available for in-feed ads and Search ads", while its timeline table lists Search ads as launched in Q3 2023 (also Demand Gen non-YouTube Q3 2023, Shopping Q1 2024, Gmail Q1 2024). — [Your guide to Customer Match](https://support.google.com/google-ads/answer/10550383)
- [Google] For first-party segments generally: "For campaigns that use Smart Bidding, first-party audience segments added under the "Observation" setting will be used as signals for Smart Bidding strategies." The article's setup step is to "Add data segments to your campaigns or ad groups to optimize performance of your bid strategy." It does not say unattached website segments are used. — [Combining automated bid strategies with audience segments for Search ads](https://support.google.com/google-ads/answer/4782789)
- [Google] Signal list: "Google Ads can optimize Search, Display, and Hotel bids based on which remarketing list someone belongs to." (Does not say whether the list must be attached.) — [About Smart Bidding](https://support.google.com/google-ads/answer/7065882)

### Inferences
- For Search, the table (Q3 2023) most likely reflects the current state and the "will soon" sentence is stale text, but Google's page does not resolve this; the report should say "documented, with an inconsistency".
- Practical consequence: uploading the sign-up list as Customer Match gives Smart Bidding the signal without any campaign change; adding the tag-based non-payer and payer segments in Observation costs nothing and removes the doubt for website segments.

### Gaps
- No Google statement found that tag-based "your data" segments not attached to a campaign are used by Smart Bidding.
- No source quantifies how much a list in Observation changes bids or results under Maximize conversion value.

## 4. Location under Smart Bidding: are location bid adjustments honoured, and how to steer spend between countries

### Takeaway
No: under Maximize conversion value / Target ROAS, location bid adjustments are not used. The documented levers are location targeting and exclusion, separate campaigns with their own budgets and targets, and conversion value rules by location. Sources warn that small markets starve Smart Bidding of data when split, and I found no source that supports acting on about 2 purchases per country.

### Cited Findings
- [Google] "If you make a manual bid adjustment to your automated Smart Bidding strategy, it won't be supported." "While Smart Bidding strategies don't use your manual bid adjustments (for example, +20% on Saturdays), they do respect your Ad Schedule settings." In the table, location adjustments are supported only for Maximize clicks (read from table). "In cases where -100% adjustments aren't possible, Smart Bidding strategies will still consider targeting" [and exclusions]. — [About bid adjustments](https://support.google.com/google-ads/answer/2732132)
- [Google] Target ROAS does not use existing bid adjustments: "There is one exception: You can still set device bid adjustments of -100%." — [About Target ROAS bidding](https://support.google.com/google-ads/answer/6268637)
- [Google] Location is already a bidding signal: "Google Ads can optimize bids based on the specific location (down to the city) someone is located in," and on "location intent in addition to their physical location." — [About Smart Bidding](https://support.google.com/google-ads/answer/7065882)
- [Google] Conversion value rules: "Conversion value rules let you adjust your conversion value reporting and Smart Bidding optimization." Conditions: audiences, geographic locations, device ("Adjust values for conversions from users in different locations"). Examples: "multiplying all conversions from California by 2", "increase value for users in New York by 20%". Used in real time to "optimize Target ROAS and Maximize conversion value." "Conversion value rules only apply to Search, Shopping, Display, Travel, and Performance Max campaigns." Adjusted values are "reported in the conversion value column of your account." The page also cautions that Smart Bidding already uses geography and device as signals. — [About conversion value rules](https://support.google.com/google-ads/answer/10518330)
- [Google] Target ROAS data needs: Search and Shopping "At least 15 conversions in the past 30 days at the conversion tracking level." Report values for "4 weeks or 1-2 conversion cycles (whichever is longer)" before setting a target; after a target change allow 1-2 conversion cycles. — [About Target ROAS bidding](https://support.google.com/google-ads/answer/6268637)
- [Google] Since 17 August 2026, Target CPA / Target ROAS campaigns that are limited by budget optimise "more consistently to your target"; "Target CPA and Target ROAS campaigns that aren't budget-constrained won't change their behavior." With demand-led budgets "you shouldn't expect those daily budgets to be spent in full." Google suggests you can "switch to Maximize conversions or Maximize conversion value to maximize your ROI within a set budget." — [FAQ: changes to target-based bid strategies](https://support.google.com/google-ads/answer/17125145)
- [Google, snippet — source PDF not opened] "Use portfolio bidding bidding strategy if campaigns have similar goals and/or low conversion volumes." — [Smart Bidding best practices PDF](https://services.google.com/fh/files/misc/smartbiddingbestpractices1s.pdf)
- [Practitioner] Benjamin Ackermann (SavvyRevenue, on Optmyzr's blog, 10 December 2025): individual small markets often lack enough conversion data for Smart Bidding; group low-volume campaigns in a shared strategy (his case is several country accounts put on one currency: "This lets Smart Bidding operate across accounts instead of being confined to each small market individually"; for a single account with one campaign it is an analogy, not a direct match); when one campaign is a clear outlier (example: 500% ROAS while others sit near 150%) "it's usually best to move that campaign into its own bidding strategy. This keeps the shared portfolio stable and ensures that one outlier doesn't influence the others." No conversion thresholds given. — [Optmyzr: Smart Bidding in low-volume markets](https://www.optmyzr.com/blog/smart-bidding-low-volume-markets/)
- [Practitioner] Optmyzr (29 September 2025) lists as common location mistakes "Not segmenting campaigns by geography" and "One budget covering too many time zones or countries" (headings only were readable; body not retrieved). — [Optmyzr: location targeting mistakes](https://www.optmyzr.com/blog/google-ads-location-targeting-mistakes/)
- [Practitioner, snippet] Store Growers: consolidate campaigns or stay on Maximize conversions until there are 30+ conversions a month. — [Store Growers: bid strategies](https://www.storegrowers.com/google-ads-bid-strategy/)

### Inferences
- The account's 30-day total is 48 purchases (26 + 8 + 5 + 4 + 2 + 2 + 1). Google's 15-in-30-days line is "at the conversion tracking level" (account-wide), so at 48 purchases every split campaign would still be technically eligible for Target ROAS. The caution against a per-country split rests on the practitioner sources (Store Growers' 30+ conversions a month per campaign; Optmyzr's point that small markets lack data on their own): only Saudi Arabia (26) comes near that, while Kuwait (8), Oman (5), Bahrain (4) and the rest would each be data-poor as single-country campaigns. A Saudi campaign plus an "other Gulf" campaign is the most a split could support on these numbers.
- The campaign spends only about 40% of its budget, so it is not budget-limited. Excluding UAE, Qatar or Iraq would therefore save their spend rather than move it to Kuwait; getting more from Kuwait/Oman/Bahrain needs higher bids there (value rule by location, or a separate campaign whose target allows it), not a budget shift.
- A location value rule is the only documented way to tilt a single Maximize-conversion-value campaign toward a country without splitting it. Its cost: it changes the conversion value shown in reports, so ROAS figures by country are no longer the true revenue ratio after the rule is applied.
- On 2 purchases each, UAE (0.95) and Qatar (0.70) ROAS are within noise: one more purchase would raise the figure by about half, and one USD 49 plan could take either above 1.0. Iraq (1 purchase) is the same. A longer window (90 days) is needed before excluding; this is arithmetic from the brief, not a sourced rule.
- Kuwait's ROAS 4.0 on 8 purchases is also a small sample; it is a reason to test a higher value there, not proof.

### Gaps
- No practitioner or Google source found that gives a rule for acting on about 2 conversions per country (minimum sample before excluding a location).
- No fetched source explains why a Maximize conversion value campaign spends only 40% of its budget (likely limited eligible search volume or auction ceilings, but unsourced).
- Google's linked article on how value rules interact with signals Smart Bidding already uses was not opened.
- The Optmyzr location article's body text on geography segmentation could not be retrieved (very long page; headings only).

## 5. Device under Smart Bidding, and mobile vs computer for SaaS purchases

### Takeaway
Only a -100% device adjustment (switching a device off) is honoured under Maximize conversion value / Target ROAS; anything else is ignored because device is already a bidding signal. Evidence on mobile vs desktop for SaaS is weak blog material, and the account's own data (equal cost per purchase) gives no reason to exclude a device.

### Cited Findings
- [Google] Device row of the compatibility table shows "-100% only" for Target Impression Share, Target ROAS, Maximize Conversions and Maximize Conversion Value (read from table). "Device bid adjustments for Target CPA allows you to modify the value of your CPA target, rather than the bids themselves." — [About bid adjustments](https://support.google.com/google-ads/answer/2732132)
- [Google] Target ROAS: existing bid adjustments are not used; "There is one exception: You can still set device bid adjustments of -100%." — [About Target ROAS bidding](https://support.google.com/google-ads/answer/6268637)
- [Google] Device is a signal: "Google Ads can optimize bids for Target CPA or Target ROAS strategies based on whether someone is on a mobile" [device, tablet or desktop]. — [About Smart Bidding](https://support.google.com/google-ads/answer/7065882)
- [Google] Value rules can use device as a condition: "Adjust values for users converting on different types of devices". — [About conversion value rules](https://support.google.com/google-ads/answer/10518330)
- [Practitioner, snippet, weak sources; the search summary did not say which result each line came from, so these URLs are the likeliest of the results, not confirmed] B2B blogs report desktop converting better than mobile (one audit: computers almost 50% higher conversion rate); one guide warns a rate based on 15 conversions is statistically weak and advises against -100% on mobile for B2B. — [Stackmatix](https://www.stackmatix.com/blog/google-ads-device-targeting-guide); [Dotidot](https://www.dotidot.io/post/device-bid-adjustments-google-ads-a-complete-guide); [B2B audit post](https://devslove-site-ai.pages.dev/post/b2b-google-ads-audit-desktop-vs-mobile)

### Inferences
- With mobile CPC about one-third of computer CPC and cost per purchase about equal, mobile clicks convert at roughly one-third the rate of computer clicks, and Smart Bidding is already pricing that in. Equal cost per purchase is what a working value-based strategy should produce, so there is no device saving to take.
- The only device lever left is a device value rule (if purchases on one device are worth more, for example higher plans bought on computers), which needs average order value by device from the account.

### Gaps
- No reliable 2024-2026 benchmark found for mobile vs desktop purchase rates for low-priced, consumer-leaning SaaS in Arabic markets; the B2B sources are blogs and may not apply.
- Purchase value by device for this account is not in the brief.

## 6. "Presence" vs "Presence or interest"

### Takeaway
Google's default and recommended setting is "Presence or interest", which can show ads to people outside the targeted countries who show interest in them. The practitioner sources found advise "Presence" for anyone who is not selling travel, property or education to outsiders. I found no Gulf-specific evidence.

### Cited Findings
- [Google] Presence or interest: "This default and recommended option lets you reach people who are likely to be in or regularly present" [in, or who have shown interest in, the targeted locations]. Presence: "This option lets you show your ads to people who are likely to be located, or regularly located" [in the targeted locations]. — [About advanced location options](https://support.google.com/google-ads/answer/1722038)
- [Google] Exclusions: "By default, you'll exclude people likely to be located in your excluded locations." The exclusion type can no longer be set to presence-or-interest for Search, Display, Performance Max and Shopping campaigns. — [About advanced location options](https://support.google.com/google-ads/answer/1722038)
- [Google, snippet; URL is the likeliest of the Google help pages returned, not confirmed] A Google tip reports travel, real estate and education advertisers who switched from Presence to Presence or Interest saw +5% more conversions on Search campaigns. — [Target ads to geographic locations](https://support.google.com/google-ads/answer/1722043)
- [Practitioner] Optmyzr (29 September 2025): the default reaches "anyone, anywhere in the world, who has shown interest in that location", so a local business can pay for clicks from overseas searchers unlikely to become customers. — [Optmyzr](https://www.optmyzr.com/blog/google-ads-location-targeting-mistakes/)
- [Practitioner, older: 15 February 2023] StatCounter (Jonathan Morton): "With the exception of tourism related businesses, most advertisers should change this setting to Presence only." No numbers cited. — [StatCounter blog](https://blog.statcounter.com/2023/02/presence-or-interest-the-1-mistake-we-see-people-make-in-google-ads/)

### Inferences
- The brief's buyers are defined by where they live and pay (Gulf cards, Gulf currencies), so "Presence" matches the intent: with "Presence or interest", Arabic searchers elsewhere who show interest in Saudi Arabia or the UAE could be served, and those are the countries the advertiser chose to leave out.
- The cheapest check is the account's own "Matched locations" / user location report for clicks whose physical location is outside the six targeted countries; if that share is near zero the setting changes little.
- A switch to "Presence" slightly narrows reach; because the campaign already spends only 40% of budget, the risk is a little less volume, not wasted money.

### Gaps
- No data found on how many clicks a Gulf-targeted Arabic campaign receives from outside the Gulf under the default setting.
- The Search Engine Land article on location targeting and automation was not opened.

## 7. Demand Gen, Performance Max, YouTube and Display remarketing on about USD 20 a day

### Takeaway
Google's own budget and volume guidance for Demand Gen (USD 100+ a day per ad group, 20x target CPA, 50 conversions) is far above USD 20 a day, and practitioners advise against Performance Max below roughly USD 1,000 a month or 30 conversions a month and against Display remarketing. A small remarketing-only Demand Gen test is technically possible (USD 5 a day floor, 100-user lists) but is below every recommended level.

### Cited Findings
- [Google] Demand Gen hard floor: "enforcing a minimum daily budget of 5 USD, or the equivalent in local currency, for all Demand Gen campaigns" "Starting on April 1st, 2026", so campaigns "have adequate budget to navigate the initial "cold start" phase". — [Google Ads Developer Blog, 27 February 2026](https://developers.google.com/ads/blog/posts/2026/02/minimum-budget-requirement-for-demand)
- [Google] Demand Gen recommended budgets: "A daily budget of at least $500 USD per ad group, per day will help drive effective and efficient performance"; "a minimum daily budget of at least $100 USD per day, per ad group will help avoid a cold start"; "we recommend setting a budget that's at least 20 times your average target CPA for conversion bidding" "or 20 times the expected average conversion value or target return on ad spend for value bidding"; "Ad groups with more than 50 conversions perform better". — [Fix Demand Gen campaigns not running or low traffic: Low budget](https://support.google.com/google-ads/answer/14718973)
- [Google] Demand Gen Target ROAS eligibility: 50 conversions in the past 35 days, or 100 across the account, with values above 0 (paraphrase of the fetched page). — [About Target ROAS bidding](https://support.google.com/google-ads/answer/6268637)
- [Trade press, snippet] PPC Land: Google's Demand Gen panel asks for daily budgets 10 times the target cost. — [PPC Land](https://ppc.land/googles-demand-gen-panel-asks-for-daily-budgets-10-times-the-target-cost/)
- [Google] Audience size is not the obstacle: Display and YouTube segments need "a minimum of 100 active visitors or users within the last 30 days." — [Audience segment size page](https://support.google.com/google-ads/answer/2472738)
- [Practitioner] Jyll Saskin Gales (January 2026): Demand Gen is an "excellent starting point" for in-platform remarketing (YouTube, Discover, Gmail, Maps, where Google can match signed-in users to lists); she does not recommend Display for remarketing, calling the inventory poor quality and full of spam and cookie-based remarketing less effective than before; under USD 50 a day she says there is probably not enough budget for Performance Max. (Paraphrase of the episode.) — [Inside Google Ads ep. 102](https://iga.buzzsprout.com/2295853/episodes/18400231-google-ads-remarketing-in-2026-your-cookie-proof-strategy-for-customer-match-demand-gen-rlsa-and-more)
- [Practitioner] Store Growers (Dennis Moons, updated 9 July 2026): "If you're just starting, or you're spending less than $1k/mo, stay away from Performance Max"; "Each pMax campaign needs roughly 20 to 30 conversions per month"; "Stick to Standard Shopping and Search campaigns"; small budgets need "more control over where your ads appear" (avoid Display and YouTube). Written for e-commerce. — [Store Growers: Performance Max](https://www.storegrowers.com/performance-max-campaigns/)
- [Practitioner, snippet] Search Engine Land: "Smaller budgets and limited monthly conversions (typically under 30) will probably never gather enough data to make Performance Max worthwhile"; its 2024 playbook says campaigns with fewer than 30 conversions in 30 days are likely to fail. — [SEL: Performance Max guide](https://searchengineland.com/google-performance-max-431821); [SEL: PMax playbook 2024](https://searchengineland.com/the-performance-max-playbook-best-practices-and-emerging-tactics-for-2024-439585)
- [Practitioner, snippet] Store Growers on Demand Gen: the remarketing pool is typically small and the channel's value is mainly reaching new people. A Lunio guide: Demand Gen can work on a small budget, put at roughly EUR 50 a day for one campaign, mainly when Search has hit its demand ceiling or strong creative already exists. Search Engine Land (SMX Next): aim for 50+ conversions a month and budget of 10-15x target CPA. — [Store Growers: Demand Gen](https://www.storegrowers.com/?p=90004); [Lunio](https://www.lunio.ai/blog/google-demand-gen-strategy-guide); [SEL](https://searchengineland.com/demand-gen-campaigns-are-failing-smx-next-465910)
- [Practitioner, older: 2023 workshop transcript] Jyll Saskin Gales: start with Search "9 times out of 10"; aim for at least 10 clicks a day (about USD 20 a day at a USD 2 CPC); Smart Bidding works better at high spend and small accounts have less data. — [Inside Google Ads ep. 23](https://jyll.ca/insidegoogleads/23)

### Inferences
- From the brief's numbers, actual spend is about USD 8 a day (about USD 240 in 30 days) for 48 purchases, so cost per purchase is about USD 5. Google's "20 times target CPA" then gives about USD 100 a day for Demand Gen, the same as its USD 100 per ad group cold-start figure and five times the whole daily budget.
- 48 purchases in 30 days (about 56 in 35 days) across the account is above the practitioner 20-30 a month line for one Performance Max campaign, but all of that volume belongs to Search; a new campaign type would start from zero on a few dollars a day. Whether Demand Gen's "50 conversions in 35 days" is counted per campaign or per account was not captured (see Gaps).
- The unspent 60% of budget (about USD 12 a day) is the only money available for a test without taking from Search. That is above Demand Gen's USD 5 floor but about one-eighth of Google's cold-start figure, so results would be slow and noisy.
- Ranking for this account, by fit with the sources: (1) Search RLSA in Targeting mode for non-paying sign-ups, which uses the existing campaign type and has intent; (2) a small remarketing-only Demand Gen ad group on the sign-up list as a test with a fixed end date; (3) Performance Max and Display remarketing not supported by the practitioner sources at this size. The ranking is my synthesis.
- Free, non-ad ways to reach the same sign-ups (email, in-product prompts) are outside this brief but compete for the same job at zero media cost.

### Gaps
- No Google minimum budget or conversion figure found for Performance Max; the 30-a-month line is practitioner opinion (and partly snippet-level).
- No source found with results from remarketing-only Demand Gen or YouTube remarketing at USD 5-20 a day.
- No stated minimum budget for Display remarketing found; the case against it rests on one practitioner's view of inventory quality.
- Demand Gen needs image or video creative in Arabic; creative cost was not researched.
- The scope of the Demand Gen Target ROAS requirement (50 conversions in 35 days per campaign, or the account-wide 100) was not captured precisely from Google's page.

## 8. Ad schedule: Gulf weekday/weekend patterns, and whether scheduling matters under Smart Bidding

### Takeaway
Under Smart Bidding, schedule bid adjustments are ignored but on/off ad schedules are respected, and time of day and day of week are already bidding signals. I found no reliable data on weekday or weekend buying patterns in Gulf markets; only Ramadan and seasonal evidence exists.

### Cited Findings
- [Google] "While Smart Bidding strategies don't use your manual bid adjustments (for example, +20% on Saturdays), they do respect your Ad Schedule settings." Ad scheduling adjustments are supported only for Maximize clicks (read from table). — [About bid adjustments](https://support.google.com/google-ads/answer/2732132)
- [Google] "Google Ads can optimize bids based on someone's local time of day and day of week in their time zone." — [About Smart Bidding](https://support.google.com/google-ads/answer/7065882)
- (For the next two lines the search summary did not say which Think with Google page each quote came from; the URLs are the likeliest of the results, not confirmed.)
- [Google marketing content, snippet] Ramadan: ads seen "just around and after iftar were the most viewed"; advice to focus exposure on moments such as suhoor, iftar preparation or iftar. — [Think with Google: Ramadan 2024 retail marketing tips](https://business.google.com/en-all/think/consumer-insights/ramadan-2024-retail-marketing-tips/)
- [Google marketing content, snippet] Saudi Arabia: "post-payday spending surges, intensifying during major seasonal events." — [Think with Google: MENA peak seasons](https://business.google.com/en-all/think/consumer-insights/mena-retail-marketing-strategy-for-peak-seasons/)
- [Practitioner, snippet] Search Engine Journal: peak hours differ by country ("lunchtime or evening hours may be prime time in one country" and irrelevant in another); use the account's own ad schedule reports per region. — [SEJ: ad scheduling across time zones](https://www.searchenginejournal.com/paid-ad-scheduling-across-time-zones-that-actually-works/560894/)

### Inferences
- With 48 purchases in 30 days spread over 7 days x 24 hours, the account's own hour and day data is too thin to justify switching hours off; Smart Bidding already bids by local time. Scheduling is a low-priority lever here.
- The one schedule-like pattern with a source is payday and season (Saudi salaries, Ramadan evenings); it argues for watching budget headroom in those periods, not for a weekly schedule. Since budget is under-spent, headroom already exists.

### Gaps
- Not sourced here: the six countries' time zones (believed to be UTC+3 and UTC+4, which would mean one account time zone distorts scheduling little).
- No source found with weekday vs weekend (Friday-Saturday) search or purchase patterns for Saudi Arabia or the other Gulf states, from Google or regional agencies.
- Weekend days differ within the Gulf (the UAE moved to a Saturday-Sunday weekend); I have no fetched source for this and did not verify it in this research.
- No evidence found on software or subscription buying by hour in the region.

## 9. Offline / enhanced conversion uploads: effect of daily upload delay on Smart Bidding

### Takeaway
Google's stated minimum is "Upload conversions at least daily", so a daily Data Manager upload meets the guidance; Google says up-to-date data lets Smart Bidding work best but gives no number for what a delay costs.

### Cited Findings
- [Google] "Upload conversions at least daily." "If unable to upload daily, upload on a consistent regular basis (for example, every 2 days, or every week)". "Consistently perform daily uploads for at least one but up to 2 conversion cycles" [before judging]. "Upload all conversions and assign values to use Target CPA, Target ROAS or Max conversion value bid types". — [Offline conversion imports FAQs](https://support.google.com/google-ads/answer/10029210)
- [Google] Do Smart Bidding strategies work with offline imports? "Yes, they do, however, there are two important details:" (the details are the daily-upload and upload-all-with-values points above). "automated uploads allow you to best utilize Smart Bidding by ensuring your conversion data is up to date". — [Offline conversion imports FAQs](https://support.google.com/google-ads/answer/10029210)
- [Google] Target ROAS with imports: "wait 6 weeks for your campaign to receive conversion values at a similar rate" (quoted fragment from the FAQ's Target ROAS guidance). — [Offline conversion imports FAQs](https://support.google.com/google-ads/answer/10029210)
- [Google] "It takes about 3 hours for your imported conversion statistics to show up in your Google Ads account." Conversions are reported by conversion date, because the "upload file records a conversion time". The longer the delay between clicks and conversions, "the longer you'll have to wait to view the most complete conversion metrics." "Google will automatically remove any duplicates in your data to avoid double-counting." — [Guidelines for importing offline conversions](https://support.google.com/google-ads/answer/15081888)
- [Google] Time limits: "Offline conversions that were uploaded more than 90 days after the associated last click won't be imported into Google Ads"; for enhanced conversions for leads the limit is 63 days. — [Guidelines for importing offline conversions](https://support.google.com/google-ads/answer/15081888)
- [Google, snippet] From 15 June 2026, offline conversion imports and enhanced conversions for leads uploads move to the Data Manager API and are blocked in the Google Ads API. — [Google Ads Developer Blog, March 2026](https://developers.google.com/ads/blog/posts/2026/03/upcoming-improvements-to-offline)

### Inferences
- A once-a-day upload adds up to about 24 hours plus about 3 hours processing before a purchase reaches bidding. For a product where sign-up and purchase can be days apart, that is small against the natural click-to-purchase lag; moving to hourly uploads would be a refinement, not a fix.
- More important than frequency, per Google's wording, is completeness and values: every purchase uploaded with its real value, consistently, since the campaign bids on value.
- If the website tag also records purchases, the upload mainly repairs missed or late conversions; if the upload is the only source of purchases, then Smart Bidding sees no purchase until the daily run, which strengthens the case for a second run each day. Which case applies is not in the brief.
- Recent days always look worse than they are (conversion lag plus upload delay), so country ROAS should be judged excluding the most recent days.

### Gaps
- No Google or practitioner source found that quantifies the effect of a one-day upload delay on Smart Bidding performance.
- Google's phrase "as frequently as possible" was not found verbatim; the fetched wording is "at least daily".
- The account's click-to-purchase delay (the "conversion cycle") is not in the brief, so "1-2 conversion cycles" cannot be turned into days here.
