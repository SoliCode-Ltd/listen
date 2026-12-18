# Google Ads Search bid strategy for a low-volume account on a small fixed budget (evidence 2024-2026)

Reading notes for the writer:
- Evidence labels used below: **[STUDY]** measured multi-account study, **[GOOGLE]** Google's own documentation, **[OPINION]** named practitioner guidance, **[CASE]** single-account story with no control, **[BLOG]** agency or vendor blog of lower authority, **[SNIPPET]** seen only in a search summary, the page itself was not opened.
- Research date: 18 December 2026. Reddit could not be searched or opened from this environment, so there are no r/PPC or r/googleads reports here; that is a gap, not a finding. One search of the Google Ads Community found no thread on the exact symptom. One Search Engine Land page (the news write-up of the Optmyzr 2024 study) refused the request, and one blog (freak.marketing) was rate-limited; neither is used.
- Trust note: the groas.com pages are a vendor's marketing and one of them carried text addressed to AI tools; treat anything cited to groas as low trust.
- The advertiser's case in numbers (from the brief): about $235 spent in 30 days (51 purchases x $4.60), which is about $7.80 a day against a $20 budget; 1,855 clicks; average first payment about $9.20 (ROAS 2.0 x $4.60); click-to-purchase rate 2.7%.
- Name changes to know: since June 2026 Google labels "Maximize conversion value with a target ROAS" as "Target ROAS" and "Maximize conversions with a target CPA" as "Target CPA"; Google says bidding behaviour is unchanged — [Google Ads Help: About Maximize conversion value bidding](https://support.google.com/google-ads/answer/7684216?hl=en)

## 1. When Maximize conversion value (no target) underspends: causes and fixes; is it a known phenomenon in low-data accounts?

### Takeaway
Google's documentation says no-target Maximize conversion value "tries to fully spend" the budget and gives no reason why it would not, so a campaign spending 40% is behaving outside the documented design; I found no measured study of this, only practitioner explanations (thin or disrupted conversion data, recent goal changes, too little eligible demand). The fixes practitioners name are: bid toward a more frequent conversion action, stop changing settings, and (from one named practitioner, for campaigns with low impression share lost to rank and good Quality Scores, a profile close to but not the same as this one) move to Maximize conversions.

### Cited Findings
- [GOOGLE] "Maximize conversion value tries to fully spend your average daily budget." The page gives no cause for underspending; it only warns that if you now spend well below budget the strategy "could significantly increase your spend." — [Google Ads Help](https://support.google.com/google-ads/answer/7684216?hl=en)
- [GOOGLE] API reference for the strategy: "If the target ROAS is not set, the bid strategy will aim to achieve the highest possible ROAS for the budget"; "If the target ROAS is high, the bid strategy may not be able to spend the full budget." Underspending is documented only for the with-target case. — [Google Ads API: MaximizeConversionValue](https://developers.google.com/google-ads/api/reference/rpc/v22/MaximizeConversionValue)
- [OPINION, Sept 2025] Jyll Saskin Gales (ex-Google, 500+ coaching calls): Maximize strategies aim to spend the budget first and then reach the goal; Target strategies aim to hit the target first and spend the budget only if the target can be hit consistently. — [Inside Google Ads, episode 86](https://jyll.ca/insidegoogleads/86)
- [OPINION, Sept 2025] Same episode, a diagnostic for low-volume campaigns: if search impression share is 15% or lower, check budget and rank; if it is lost to rank, check Quality Score first (aim for 6+); "if Quality Score is good, switch to Maximize Conversions." Her example was a lead-generation campaign with one to two form fills a week, and the page does not say which strategy the campaign is being switched from. — [Inside Google Ads, episode 86](https://jyll.ca/insidegoogleads/86)
- [ANECDOTE, Google Ads Community thread, date not checked, SNIPPET] In a thread about impressions and clicks falling after a move from Maximize clicks to Maximize conversions, a commenter says a drop in both is to be expected with that move, and that a target CPA set well below past performance can cause it. — [Google Ads Community](https://support.google.com/google-ads/thread/159871852/impressions-clicks-plummeted-after-moving-from-max-clicks-to-max-conversions?hl=en)
- [OPINION, Nov 2025] Andrew Lolk (SavvyRevenue), writing about e-commerce: no-target Maximize conversion value is built to spend the same every day; on low-demand days it "starts paying more for the same (or worse) clicks just to hit that arbitrary budget number." He treats a campaign that will not spend as the unusual case, and lists switching *to* Maximize conversion value as a temporary fix when a Target ROAS campaign will not spend. — [SavvyRevenue](https://savvyrevenue.com/blog/target-roas-vs-max-conversion-value/)
- [STUDY, Sept 2024, n=14,584 accounts] Optmyzr: "The threshold for any bidding strategy to be predictably successful is 50+ conversions" in 30 days; the step from under 25 to 25-50 conversions did not always improve results. Recommends micro-conversions and conversion values to add data when volume is low. — [Optmyzr](https://www.optmyzr.com/blog/impact-of-ppc-bidding-strategies/)
- [GOOGLE] After a change to conversion goals or other significant changes, "give the bid strategy 1-2 conversion cycles to converge to your goal"; recent performance can look weaker because of conversion delay. — [Google Ads Help: measuring Smart Bidding performance](https://support.google.com/google-ads/answer/6268633?hl=en)
- [BLOG, SNIPPET] One agency blog's explanation of stalls on low-volume value bidding: after a week or two with no conversions the system reads the campaign as failing and lowers bids and delivery; its fix is to "optimize to a more frequent conversion action." This was written about Target ROAS, not the no-target case. — [ads.expert](https://ads.expert/insights/target-roas-low-conversion-volume)

### Inferences
- The advertiser's pattern (underspend, impression share lost to rank jumping from 38% to 80% right after several goal and budget changes, Quality Scores 8-10) fits "bids fell after the changes" better than "no demand": with Quality Score high, rank is lost mainly through low bids, and the bids are set by the strategy.
- The account sits just at Optmyzr's 50-conversion line on the campaign's only goal, and those purchases carry small values ($5-$49), so the value signal is thin; this is consistent with cautious bidding but is not proven by any source.
- The documented behaviour and the observed behaviour conflict; the notes cannot say which hidden constraint Google's system is applying.

### Gaps
- No measured study or official statement on why a no-target Maximize conversion value Search campaign underspends. Reddit could not be reached; one search of the Google Ads Community returned no thread on this exact symptom (only the related thread above).
- The advertiser is at 24% impression share, above the 15% line in the episode 86 diagnostic, and is an online-purchase account with 51 conversions a month, not a 1-2 leads-a-week account; the diagnostic is an analogy, not a match.
- No source says how long after goal changes bids stay depressed in an account this small.

## 2. Maximize conversions (count) vs Maximize conversion value for subscription SaaS with small, similar order values and about 50 conversions a month

### Takeaway
The large-sample data favours Maximize conversion value on ROAS, while named practitioners recommend Maximize conversions for small budgets and for businesses whose order values do not vary much; no study isolates accounts as small as this one, so the choice rests on opinion plus the mechanics (count-based bidding needs less data and treats a $5 and a $49 plan alike).

### Cited Findings
- [STUDY, Sept 2024, n=14,584 accounts; accounts 90+ days old, with conversion tracking, spending $1,500 to $5M a month] Optmyzr: "Max Conversion Value is the most efficient Smart bidding strategy"; it has better ROAS, CPA and CPC than Maximize conversions, while Maximize conversions is slightly better on conversion rate and CTR. Exact per-strategy figures are in chart images and were not readable. — [Optmyzr](https://www.optmyzr.com/blog/impact-of-ppc-bidding-strategies/)
- [STUDY, Sept 2024] Same study: Maximize conversion value had a slight edge at all conversion-volume levels; "As long as you have the conversions, low spend shouldn't get in the way of Smart bidding"; for Maximize conversions, low-spend accounts had a median conversion rate of 10.68% vs 7.01% for high-spend, ROAS 175% vs 184%. — [Optmyzr](https://www.optmyzr.com/blog/impact-of-ppc-bidding-strategies/)
- [STUDY, Sept 2024] Same study, a result that cuts against defaulting to count-based bidding outside e-commerce: "Lead Gen Max Conversion Value outperforms Max Conversions by almost 300% on ROAS." (How ROAS was defined for lead-generation accounts, and the size of that sub-sample, were not readable.) — [Optmyzr](https://www.optmyzr.com/blog/impact-of-ppc-bidding-strategies/)
- [STUDY, older: Sept 2023, data from Q1 2023, n=1,334 accounts, 662 under $10K a month] Optmyzr: share of accounts where each strategy did better, under $10K a month: ROAS 57.4% Maximize conversion value vs 42.45% Maximize conversions; CPA 51.81% vs 46.83%. The author suggests "a minimum SQL or subscription price" as a starting conversion value. — [Optmyzr 2023](https://www.optmyzr.com/blog/optmyzr-study-broad-match-bidding)
- [OPINION, about Feb 2024, year not shown on page] Jyll Saskin Gales: Maximize conversions is the default for lower budgets; Maximize conversion value is for businesses where order values vary widely (her examples: $20, $200, $2,000). Google recommends about 30 conversions a month for Maximize conversions, Target CPA and Maximize conversion value; she recommends about 90 a month for Target ROAS. — [Inside Google Ads, episode 1](https://jyll.ca/insidegoogleads/1)
- [OPINION, updated July 2026] Dennis Moons (Store Growers, e-commerce focus) takes the opposite view of Maximize conversions: "it gives Google too much control to spend your budget as it sees fit." Under about 30 conversions a month he suggests Maximize conversions or Manual CPC to build baseline data. — [Store Growers](https://www.storegrowers.com/google-ads-bid-strategy/)
- [GOOGLE, reported by SEJ, Dec 2026] Google's Ads Liaison Ginny Marvin recommends staying on Maximize conversions or Target CPA with a qualified action until there is enough history to support conversion values; "Smart Bidding treats passed conversion values as ground truth." — [Search Engine Journal](https://www.searchenginejournal.com/marvin-smart-bidding-can-learn-from-just-10-closed-deals-a-month/600389/)

### Inferences
- Optmyzr's samples exclude accounts under $1,500 a month; this advertiser spends about $235 a month, so the "value beats count" result is not evidence for this account size.
- With plans of $5-$49 and an average first payment near $9, value bidding has little spread to work with; the practitioner logic for count-based bidding (similar values, small budget) applies here.
- Counter-consideration: a $49 plan is about ten times a $5 plan, so value bidding is not pointless; the question is whether 51 purchases a month are enough to learn that difference. No source answers this.

### Gaps
- No study compares the two strategies for subscription products or for accounts under $1,500 a month.
- First-payment value understates subscription lifetime value; no source found on bidding to predicted lifetime value at this scale.

## 3. Does a target ROAS below the achieved ROAS (or a target CPA above the achieved CPA) increase spend and volume?

### Takeaway
Sources agree that loosening an existing target raises volume, but none shows that *adding* a loose target to a no-target campaign makes it spend more; by Google's own description a target is a constraint, and the largest study found targets hurt more often than they helped. The one mechanical reason to add a target in this case is that Google's bid floors and ceilings on this strategy only work when a target ROAS is set (see question 5).

### Cited Findings
- [GOOGLE] With a target, the strategy maximizes revenue while averaging the target ROAS; with no target it aims for the highest possible ROAS for the budget. — [Google Ads API: MaximizeConversionValue](https://developers.google.com/google-ads/api/reference/rpc/v22/MaximizeConversionValue)
- [GOOGLE, SNIPPET] Google's target-adjustment guidance: gradually reducing a Target ROAS lets the strategy compete more aggressively and likely produce more conversion volume and value; a major change in targets can have a similarly sized effect on spend or volume. — [Google Ads Help: target adjustments](https://support.google.com/google-ads/answer/10433846?hl=en)
- [STUDY, Sept 2024, n=14,584] Optmyzr: "Setting targets for bidding strategies has a higher likelihood of hurting accounts than helping them." Maximize conversion value without a target did better on most metrics (ROAS roughly flat, slight dip); most Maximize conversions advertisers set no target and had better ROAS and CPA than those who did. Advice: keep targets within about 10% of historical performance. — [Optmyzr](https://www.optmyzr.com/blog/impact-of-ppc-bidding-strategies/)
- [OPINION, Jan 2025] Jyll Saskin Gales: set a first Target CPA at the actual 30-day CPA, or 10-15% looser (her example: $45 against a $40 CPA); raising a CPA target can increase volume. Needs "at least 30 conversions in the last 30 days"; then let it drive 15-30 more conversions before judging. — [Inside Google Ads, episode 50](https://jyll.ca/insidegoogleads/50)
- [OPINION, about Feb 2024] Same author: set a first Target ROAS at the current ROAS, run a week or two (longer on low budgets), adjust in 25% steps; she recommends about 90 conversions a month for Target ROAS. — [Inside Google Ads, episode 1](https://jyll.ca/insidegoogleads/1)
- [OPINION, Nov 2025] Andrew Lolk: lowering a ROAS target tells the system "Go explore. Find more volume"; under Target ROAS spend follows demand, not the budget. One account example: revenue doubled while ROAS moved from 545% to 667% (e-commerce, no control, no spend figures). — [SavvyRevenue](https://savvyrevenue.com/blog/target-roas-vs-max-conversion-value/)
- [GOOGLE] Smart Bidding Exploration: Search campaigns on Target ROAS can enable it, starting with a 10% ROAS tolerance, to explore "new segments of performance opportunity"; it "will not be effective if campaigns are limited by budget." The page states no conversion minimum and no measured uplift. — [Google Ads Help: Smart Bidding Exploration](https://support.google.com/google-ads/answer/16294686?hl=en)
- [GOOGLE] The API exposes a tolerance field: "The percent of ROAS degradation tolerance allowed to increase traffic diversity and conversion volume" (10,000 = 10%). — [Google Ads API: MaximizeConversionValue](https://developers.google.com/google-ads/api/reference/rpc/v22/MaximizeConversionValue)
- [GOOGLE, Aug 2026] Target CPA and Target ROAS changed for budget-limited campaigns (rolled out 17-27 August 2026); campaigns not limited by budget are unaffected. Google suggests Maximize conversions or Maximize conversion value when the budget is strictly fixed. No recommended target is calculated for campaigns with fewer than 7 conversions. — [Google Ads Help: changes to target-based bid strategies](https://support.google.com/google-ads/answer/17125145?hl=en)
- [CASE, Sept 2025, e-commerce, campaign types not stated, no control] An agency lowered a brand's ROAS target from 8.6x to 3.97x; monthly spend rose from about $21K to $68K+, revenue +134%, profit +580%, new customers +132%. — [Human Marketing](https://human.marketing/blog/case-study-profit-growth-by-lowering-roas)

### Inferences
- The evidence covers "loosen an existing target", not "add a loose target where none exists". For this advertiser (ROAS 2.0, no target), a target of, say, 150% is by Google's description an added constraint; whether it lifts bids is untested in any source found.
- A target ROAS plus Smart Bidding Exploration is the one documented Google feature aimed at exactly "find more volume at slightly lower ROAS", and this campaign is not budget-limited, which is the condition Google names for it to work. Whether a 51-conversion campaign is eligible or benefits is not documented.
- Risk in both directions: 51 conversions is below the roughly 90 a month one practitioner wants for Target ROAS, so a target may make delivery more erratic.

### Gaps
- No controlled test, in Search, of a target set below achieved ROAS on a previously no-target campaign.
- No published results for Smart Bidding Exploration on small accounts.

## 4. Maximize clicks with a max CPC cap, and Manual CPC: when recommended for low-volume accounts in 2024-2026, and results with broad match

### Takeaway
Practitioners treat click-based bidding as a narrow tool: Maximize clicks mainly to make an underspending budget spend or to gather data, and Manual CPC mainly for very small budgets (one named threshold: under $20 a day per campaign, from an early-2024 episode by an author whose 2025 episodes say she "will never advocate for Manual Bidding") or under about 30 conversions a month; Optmyzr's 2024 data found Maximize clicks "acceptable" and mostly used by low-budget accounts. Broad match paired with click-based bidding is advised against, and no results for that pairing were found.

### Cited Findings
- [GOOGLE, SNIPPET] Enhanced CPC stopped being available for Search and Display in the week of 31 March 2025; campaigns not migrated now effectively run Manual CPC. — [Google Ads Help: Enhanced CPC](https://support.google.com/google-ads/answer/2464964)
- [STUDY, Sept 2024, n=14,584] Optmyzr: "There is no clear winner between Smart, Auto, and Manual bidding"; "Maximize Clicks is the most efficient Auto bidding strategy", described as underutilized and mostly used by low-budget accounts; Manual CPC had the third-highest ROAS but weaker CPA, CTR and conversion rate, and was the only strategy whose performance consistently improved with spend. The author suggests keeping bid caps and floors within about 10% of the daily budget. — [Optmyzr](https://www.optmyzr.com/blog/impact-of-ppc-bidding-strategies/)
- [OPINION, about Feb 2024] Jyll Saskin Gales: low budget means "less than $20 per day per campaign"; under that, Manual CPC may be the better start. Maximize clicks can suit a brand-new account with no conversion history. — [Inside Google Ads, episode 1](https://jyll.ca/insidegoogleads/1)
- [OPINION, Sept 2025] Same author, later: the only benefit of Maximize clicks over Manual CPC is when the budget is not spending in full, because its first objective is to spend the budget; with click-based strategies conversions are "an accident"; she has recommended Manual bidding once in hundreds of account reviews. A guest reported Maximize clicks inflating already high CPCs (anecdote). — [Inside Google Ads, episode 86](https://jyll.ca/insidegoogleads/86)
- [OPINION, Jan 2025] Same author: "will never advocate for Manual Bidding." — [Inside Google Ads, episode 50](https://jyll.ca/insidegoogleads/50)
- [OPINION, updated July 2026] Dennis Moons: "Manual CPC is best used when you start out, and when you have no or limited access to data"; on Maximize clicks, "I stay away from it and advise my clients to do the same", with the one possible exception of the very start of an account; a maximum CPC bid limit can be set in its settings. — [Store Growers](https://www.storegrowers.com/google-ads-bid-strategy/)
- [OPINION, SNIPPET, page not opened] A Search Engine Land guide says Manual CPC can serve as a stepping stone for low-volume keywords and tight budgets before moving to Maximize conversions or Target CPA, and advises keeping broad match to a few highly relevant terms under manual bidding. — [Search Engine Land](https://searchengineland.com/google-ads-bid-strategy-campaign-success-437448)
- [OPINION, SNIPPET] Jyll Saskin Gales notes that under manual bidding a single keyword matches many close variants that all get the same bid. — [Inside Google Ads, episode 122](https://jyll.ca/insidegoogleads/122)
- [STUDY, older: Sept 2023, Q1 2023 data, n=2,637 accounts, 1,235 under $10K a month; Smart Bidding only, manual excluded] Optmyzr: exact match beat broad for most accounts; under $10K a month, exact was better on ROAS in 69.07% of accounts vs 30.36% for broad, and on CPA in 67.21% vs 30.04%. "Only test Broad if you go in with protections in place and have budgeted for data acquisition." — [Optmyzr 2023](https://www.optmyzr.com/blog/optmyzr-study-broad-match-bidding)

### Inferences
- This advertiser sits at the edge of the practitioners' Manual CPC exception: the budget is $20 a day but actual spend is about $8 a day, and conversions (51) are above the 30-a-month line where Smart Bidding is said to work.
- Maximize clicks with a cap is the only strategy whose stated purpose matches the symptom "budget not spending", and the cap bounds the cost: at the current click-to-purchase rate of about 2.75% (51 of 1,855), a click brings about $0.25 of first-payment revenue ($9.20 x 2.75%), so about $0.25 is the break-even CPC on the first payment; today's average CPC is about $0.13 (which is simply $4.60 x 2.75%). A cap at or near today's $0.13 cannot lift spend; a cap would have to sit between roughly $0.13 and $0.25, and Optmyzr's 10%-of-daily-budget suggestion would put it far higher (about $2 on a $20 budget), which is not a meaningful limit here. The risk named by every source is that extra clicks convert worse than today's, because the strategy does not look at conversions.
- Broad match with Maximize clicks or Manual CPC removes the conversion signal that broad match relies on; no source recommends it.

### Gaps
- No 2024-2026 measured results for Maximize clicks with a cap or Manual CPC in accounts under $1,500 a month, and none for either combined with broad match.
- Reddit practitioner reports on the retirement of Enhanced CPC could not be retrieved.

## 5. Portfolio bid strategies with maximum and minimum CPC bid limits: do minimum limits help an underspending campaign bid higher?

### Takeaway
A minimum bid limit exists on portfolio strategies, but Google's API reference says that for Search campaigns the limits are ignored unless a target is set (a target ROAS on Maximize conversion value, a target CPA on Maximize conversions), so a floor cannot be attached to the advertiser's current no-target strategy or to no-target Maximize conversions; practitioners mostly use portfolio limits as ceilings and advise leaving the minimum open. No reported result of a minimum bid limit curing underspend was found.

### Cited Findings
- [GOOGLE] `cpc_bid_floor_micros`: "Minimum bid limit that can be set by the bid strategy. The limit applies to all keywords managed by the strategy." "Mutable for portfolio bidding strategies only." "For Google Ads Search campaigns, the bidding system ignores this field unless `target_roas` is set." The same three statements apply to the ceiling, `cpc_bid_ceiling_micros`. — [Google Ads API: MaximizeConversionValue](https://developers.google.com/google-ads/api/reference/rpc/v22/MaximizeConversionValue)
- [GOOGLE] The same rule holds for Maximize conversions: its minimum and maximum bid limits are changeable for portfolio strategies only and, for Search campaigns, are ignored unless a target CPA is set. — [Google Ads API: MaximizeConversions](https://developers.google.com/google-ads/api/reference/rpc/v22/MaximizeConversions)
- [STUDY, Sept 2024, n=14,584] Optmyzr: bid caps had no consistent effect overall; ROAS-oriented strategies benefited most, CPA-oriented were mixed; "Bid caps are not inherently good or bad, however they do introduce the potential for human error." The author suggests keeping bid caps and floors within about 10% of the daily budget. — [Optmyzr](https://www.optmyzr.com/blog/impact-of-ppc-bidding-strategies/)
- [OPINION, older: Dec 2022] Miles McNair (PPC Mastery): a max CPC limit can be set on portfolio Target ROAS and Target CPA; suggested cap 3-5x the average CPC of the campaigns in the portfolio; "Leave the minimum bid limit open"; a cap set too low means "the algorithm can simply not bid enough to get new impressions/clicks." No before/after numbers. — [PPC Mastery, TPE #22](https://www.ppcmastery.com/newsletter/tpe-22-reduce-wasted-ad-spend-with-portfolio-bid-strategies)
- [OPINION, about Feb 2024] Jyll Saskin Gales on a portfolio strategy with a maximum CPC limit: "I don't generally recommend doing this." — [Inside Google Ads, episode 1](https://jyll.ca/insidegoogleads/1)
- [CASE, Jan 2025, one client] Same author: a client's CPA fell from $120 to $68 after moving to new campaigns with no bid limits, although CPCs rose from $2 to $10. — [Inside Google Ads, episode 50](https://jyll.ca/insidegoogleads/50)
- [OPINION, updated July 2026] Dennis Moons: limits "takes away some of the freedom Google might need"; "Loosen or remove the caps. Use them as training wheels, not as a permanent setting." — [Store Growers](https://www.storegrowers.com/google-ads-bid-strategy/)
- [GOOGLE, Aug 2026] Google advises against adding new bid limits because of the August 2026 change to target-based strategies, since that can cause performance fluctuations. — [Google Ads Help](https://support.google.com/google-ads/answer/17125145?hl=en)
- [BLOG, SNIPPET] Lower-authority blogs disagree on minimums: one says most accounts are better with no minimum and that falling impression share with unspent budget suggests limits that are too tight — [PPC Rebels](https://ppcrebels.com/en/portfolio-bid-strategies-shared-budgets-2026/); another argues a minimum can keep ads in auctions that matter — [GrowthSpree](https://www.growthspreeofficial.com/blogs/google-ads-portfolio-bid-strategies-b2b-saas-2026). A summary of Google's documentation says the system may still bid below a minimum limit — [PPC Land](https://ppc.land/portfolio-bid-strategy/)

### Inferences
- To use a bid floor at all, the advertiser would have to move to a portfolio strategy with a target: a target ROAS (labelled "Target ROAS" since June 2026) or a target CPA ("Target CPA"). That stacks two changes (target plus floor) on a 51-conversion campaign.
- A floor forces higher bids on every auction the strategy enters, including those it rated as weak; with clicks at $0.13 the money at risk per click is small, but the floor works against the value prediction and no source reports that it restored volume.
- Whether the floor is strictly enforced is uncertain (the "may bid below the minimum" claim is second-hand).

### Gaps
- Not verified on a Google Ads Help page which portfolio strategy types show a minimum bid limit in the interface today; the API reference is the only primary source opened.
- No published before/after result for a minimum bid limit on an underspending Search campaign.

## 6. Micro-conversions and value-based bidding with a proxy action (free sign-up valued at expected revenue): evidence, risks, how to set values, split by country

### Takeaway
Using a more frequent earlier action to feed Smart Bidding is widely recommended for low-volume accounts, including by Optmyzr's 2024 study and by Google's Ads Liaison, but the evidence is guidance, not measured tests, and Google's current advice is to bid on one funnel stage and not to make an early and a late action both primary under count-based bidding. Values should be derived from what a sign-up is worth or what it may cost; no source found addresses splitting by country.

### Cited Findings
- [STUDY-based recommendation, Sept 2024] Optmyzr recommends micro-conversions and conversion values to add data when conversion volume is low. — [Optmyzr](https://www.optmyzr.com/blog/impact-of-ppc-bidding-strategies/)
- [GOOGLE, reported by SEJ, Dec 2026] Google typically recommends at least 15 conversions across the account in the past 30 days for the action being bid toward, ideally arriving within about a week of the click. A campaign can bid toward an earlier step while later sales are tracked as secondary conversions that still inform bidding ("Search Journey Awareness", Search campaigns, no minimum volume). — [Search Engine Journal](https://www.searchenginejournal.com/marvin-smart-bidding-can-learn-from-just-10-closed-deals-a-month/600389/)
- [GOOGLE, reported by SEJ, Dec 2026] Caution from the same piece: do not make an early action and a later action both primary in one campaign under Maximize conversions or Target CPA, because they are counted equally and the campaign can hit its CPA on the cheap action. Stay with Maximize conversions or Target CPA until there is history to support values. SEJ notes that how much this data improves results is unresolved. — [Search Engine Journal](https://www.searchenginejournal.com/marvin-smart-bidding-can-learn-from-just-10-closed-deals-a-month/600389/)
- [OPINION, Dec 2026] Navah Hopkins: "Values should reflect the business importance of different outcomes, not merely which action is easiest to count." Method: start from what you can afford per qualified outcome and the share of early actions that qualify ("If you can afford $50 for a qualified lead and 10% of form fills qualify, each form fill can cost up to $5"); a $10 directional value with a $5 allowable cost gives a starting proxy target of 200%. Warnings: "the platform cannot distinguish a low-intent inquiry from a qualified opportunity"; "A return on a proxy value is still a return on a proxy value." Wait one to two conversion cycles, two to three after large changes. — [Search Engine Journal](https://www.searchenginejournal.com/ask-a-ppc-how-do-you-make-value-based-bidding-work-for-lead-gen/599397/)
- [GOOGLE] Before switching on value-based bidding, report values across all relevant campaigns for 4 weeks or 3 conversion cycles, whichever is longer. — [Google Ads Help](https://support.google.com/google-ads/answer/6268633?hl=en)
- [GOOGLE, SNIPPET] Value-based bidding best practices: choose a single funnel stage as the bid goal, with a short conversion delay and at least 15 monthly conversions; use proxy values when exact values are hard to determine. — [Google Ads Help: value-based bidding best practices](https://support.google.com/google-ads/answer/14792795?hl=en)
- [OPINION] Jyll Saskin Gales: on a low budget, micro-conversions are the only realistic way to reach the conversion counts Smart Bidding wants — [episode 1](https://jyll.ca/insidegoogleads/1); welcomes reaching "30 in 30" with add-to-carts — [episode 50](https://jyll.ca/insidegoogleads/50)
- [CASE, BLOG, SNIPPET, June 2026] One agency case: Smart Bidding had been optimizing toward page views and session duration; after bidding on real form fills, cost per qualified lead fell and pipeline rose while reported conversions fell. No figures seen. — [groas](https://groas.com/post/b2b-ga4-enhanced-conversions-fix-smart-bidding-google-ads-case-study)

### Inferences
- Worked value for this advertiser, following the brief's method: average first payment about $9.20 divided by 13 sign-ups per purchase gives roughly $0.70 per free sign-up (first payment only). Under value bidding, purchases would keep their real value and sign-ups would add about $0.70 each, so the system sees about 660 extra valued events a month (51 x 13) instead of 51.
- Double counting: a buyer also signs up, so adding sign-up value on top of full purchase value overstates total value by roughly the sign-up share; either subtract it from the purchase value or accept a ROAS figure that is no longer comparable with today's 2.0.
- The single-stage advice and the "both primary" warning apply to count-based bidding; with value-based bidding, differing values are the mechanism that keeps a cheap action from being treated as equal to a purchase. This is my reading, not a quoted statement.
- Country risk: one average value assumes every sign-up is equally likely to pay. If sign-ups from some countries pay far less often, the system will buy them at the average value. No source covered this; the standard options are a value per country (set where the conversion is sent) or one campaign per country group, and the second splits 51 purchases across campaigns, which works against the 50-conversion threshold.
- Sign-ups arrive within the session, purchases may lag; a faster signal is the stated reason Google prefers an earlier stage for low-volume accounts.

### Gaps
- No controlled test of micro-conversion value bidding in a low-volume Search account; all quality-risk evidence is lead-generation anecdote, none for freemium SaaS.
- No source on per-country conversion values or on low-quality sign-ups by country in the Gulf or wider Arabic market.
- The campaign targets Saudi Arabia and the Gulf only, which already limits the cheap-sign-up risk; how large the remaining spread between those countries is must come from the advertiser's own data.

## 7. How long should a test run, and how many conversions before judging a bid strategy change? What about frequent changes?

### Takeaway
Google says the "Learning" status lasts up to 7 days and performance should be judged over at least 2 full conversion cycles, about a month; practitioners add a conversion count (15-30 more conversions after a switch, 50+ in 30 days for predictability), which for this account means roughly two to four weeks per change. Changing goals, strategy or targets repeatedly restarts the adjustment each time.

### Cited Findings
- [GOOGLE] "A good first step is to set a time frame that includes at least 2 full conversion cycles"; assess "over longer periods of time, like a month"; after significant changes "give the bid strategy 1-2 conversion cycles to converge to your goal"; major structural changes such as a new bid strategy "may display a temporary 'Learning' status for up to 7 days." — [Google Ads Help](https://support.google.com/google-ads/answer/6268633?hl=en)
- [GOOGLE, Aug 2026] Wait 1-2 conversion cycles before judging after target changes. — [Google Ads Help](https://support.google.com/google-ads/answer/17125145?hl=en)
- [STUDY-based recommendation, Sept 2024] Optmyzr: allow two to three weeks for Smart Bidding to settle after large budget changes; "Testing bidding strategies is healthy but it's not mandatory for success." — [Optmyzr](https://www.optmyzr.com/blog/impact-of-ppc-bidding-strategies/)
- [OPINION, Jan 2025] Jyll Saskin Gales: after switching to a target, let it "drive 15 to 30 more conversions" before judging. — [Inside Google Ads, episode 50](https://jyll.ca/insidegoogleads/50)
- [OPINION, about Feb 2024] Same author: let a new target run "for a week or two," longer on lower budgets, until performance stabilizes. — [Inside Google Ads, episode 1](https://jyll.ca/insidegoogleads/1)
- [OPINION, updated July 2026] Dennis Moons: learning typically lasts about 7 days; "Adjusting the target mid-learning restarts the entire phase"; if Learning persists beyond two weeks, check conversion tracking; run Maximize conversion value without a target for 2-4 weeks to get a baseline; he cites Google's advice to evaluate two to four weeks after learning ends. — [Store Growers](https://www.storegrowers.com/google-ads-bid-strategy/)
- [OPINION, Dec 2026] Navah Hopkins: at least one to two conversion cycles; ideally two to three after large changes. — [Search Engine Journal](https://www.searchenginejournal.com/ask-a-ppc-how-do-you-make-value-based-bidding-work-for-lead-gen/599397/)
- [BLOG, SNIPPET] Secondary sources report that the older "50 conversions or three conversion cycles" wording is no longer on Google's current help page, and that budget and target edits do not show the Learning label although bidding still reacts to them. — [cascader.io](https://cascader.io/blog/google-ads-bid-strategy-learning-status-what-triggers-it/)

### Inferences
- At 51 purchases a month (about 12 a week), "15-30 more conversions" is 9-18 days and a month-long window gives about 50; a two-to-four-week hold per change is the shortest window the sources support, and one change at a time.
- The recent run of goal and budget changes means the last few days (lost-to-rank at 80%) are inside an adjustment period and should not be read as the campaign's settled state.
- A campaign experiment (50/50 split) would halve conversions per arm to about 25 a month, below every threshold cited; a before/after comparison is the realistic design for this budget.

### Gaps
- No source quantifies the cost of frequent changes (for example, lost impression share per change) in small accounts.
- Google's guidance on experiment length for bid strategy tests was not retrieved.

## 8. Benchmarks for search impression share lost to rank in small accounts, and what moved it

### Takeaway
No reliable benchmark for small accounts was found; the only figures are rules of thumb from low-authority blogs, and the one named-practitioner threshold treats 15% impression share or less as the point to check budget and rank. With Quality Scores of 8-10, the lever the sources leave is bids, which under Smart Bidding means the strategy, its goal and its data.

### Cited Findings
- [OPINION, Sept 2025] Jyll Saskin Gales' thresholds for low-volume campaigns: impression share of 40% or more with a good conversion rate indicates low demand; 15% or lower means check budget and rank; if lost to rank, check Quality Score (aim for 6+), and if Quality Score is good, switch to Maximize conversions. — [Inside Google Ads, episode 86](https://jyll.ca/insidegoogleads/86)
- [BLOG, SNIPPET, page attribution not verified] A search across marketing blogs returned only rules of thumb, which the search summary did not tie to specific pages: "good" impression share of 60-80% for competitive terms in one and 40-60% for competitive non-brand in another; rank loss above roughly 20% flagged as a problem; Quality Score below 6 or 7 named as the main sign of rank-driven loss; raising bids shows in days while raising Quality Score takes 3-6 weeks. None is specific to small accounts and none cites data. The pages returned included — [Adsformakers](https://adsformakers.com/blog/good-impression-share-google-ads)
- [GOOGLE, SNIPPET, exact page not verified] The search summary of Google's help pages says that under Maximize conversions and Maximize conversion value the campaign is treated as constrained by its budget by design, and that the "Lost IS (budget)" column should not be relied on with these strategies; Google points to the budget simulator and impression share metrics instead. — [Google Ads Help: About Maximize conversions bidding](https://support.google.com/google-ads/answer/7381968?hl=en)
- [BLOG, SNIPPET] One blog ties falling impression share with unspent budget to bid limits that are too tight. — [PPC Rebels](https://ppcrebels.com/en/portfolio-bid-strategies-shared-budgets-2026/)

### Inferences
- The advertiser's 24% impression share with 38% lost to rank (30 days) is above the 15% line in the episode 86 diagnostic, so that diagnostic's "switch to Maximize conversions" branch does not strictly apply (see question 1); the recent 80% lost to rank is the abnormal figure and coincides with the changes.
- The three shares should sum to 100%: 24% won + 38% lost to rank leaves about 38% lost to budget over 30 days, which sits oddly with a campaign spending 40% of its budget. Possible explanations are earlier periods at a lower budget or different settings inside the 30-day window, or Google's own caution (above, not verified on the page) that the lost-to-budget figure is unreliable under the Maximize strategies; worth checking in the account before drawing conclusions.
- Smart Bidding chooses which auctions to enter, so "lost to rank" under it partly reflects auctions the strategy judged not worth the bid; it is a symptom of bid level, not a separate problem to fix.

### Gaps
- No measured benchmark of lost-to-rank share by account size, and no study of what moved it in small accounts under Smart Bidding.

## 9. Cost per acquisition when scaling Search spend 2-3x (diminishing returns)

### Takeaway
No measured diminishing-returns curve for Search was found; sources agree qualitatively that added spend buys lower-intent or costlier impressions, and offer only illustrative examples and vendor rules of thumb (for example, stop if doubling spend raises CPA by more than 30%). The useful method is to judge the marginal cost of the extra purchases, not the blended average.

### Cited Findings
- [OPINION, year not shown] Sarah Stemen: "as your monthly budget goes up, your cost per inquiry or CPA starts creeping up right along with it"; "spending beyond a certain point almost always leads to diminishing returns." No account data; refers to five-figure monthly budgets. — [Sarah Stemen](https://www.thesarahstemen.com/blog/the-law-of-diminishing-returns-in-google-ads)
- [STUDY, Sept 2024, n=14,584] Optmyzr: Smart Bidding's best ROAS and CPA were in the $10K-$50K a month band; for Maximize conversions, CPA, CPC and CTR were better at lower spend while ROAS was slightly higher at high spend (184% vs 175%). This compares different accounts, not one account scaling. — [Optmyzr](https://www.optmyzr.com/blog/impact-of-ppc-bidding-strategies/)
- [BLOG, undated, no author, hypothetical example, not account data] Marginal CPA illustration: £20,000 for 800 orders (£25 each) rising to £30,000 for 1,050 orders gives a blended £28.57 but "Marginal CPA = £10,000 ÷ 250 = £40" for the added orders. The same page says "'Gradual' should not be treated as a universal fixed percentage." — [Clubbish](https://clubbish.co.uk/how-can-you-scale-google-ads-without-increasing-cpa-or-sacrificing-profit/)
- [BLOG, May 2026, vendor selling a bidding product, no account data] Rules of thumb: "Increase campaign budgets by 15-20% per week"; CPA should rise "no more than 10-15% during the first few weeks"; pause and investigate if "CPA jumps more than 25% and does not recover within two weeks"; doubling overnight restarts learning across campaigns. — [groas](https://groas.com/post/how-to-scale-google-ads-budget-without-losing-performance)
- [BLOG, SNIPPET] Another vendor rule of thumb: a campaign has passed its efficient point if doubling a budget-limited campaign's spend raises CPA by more than 30%. — [Prooflytics](https://prooflytics.io/blog/google-ads-impression-share-budget-vs-rank)
- [CASE, Sept 2025, e-commerce, no control] Spend more than tripled (about $21K to $68K+ a month) as the ROAS target was cut from 8.6x to 3.97x, with profit reported up 580%; shows average efficiency roughly halving while total profit rose. — [Human Marketing](https://human.marketing/blog/case-study-profit-growth-by-lowering-roas)
- [OPINION, Nov 2025] Andrew Lolk: forcing a fixed daily spend on low-demand days raises CPCs for the same or worse clicks, so ROAS falls. — [SavvyRevenue](https://savvyrevenue.com/blog/target-roas-vs-max-conversion-value/)

### Inferences
- Applying the marginal method to this case: going from about $8 to $20 a day is a 2.5x increase; if purchases rose from 51 to, say, 100 a month, blended cost per purchase would be about $6.00 and the marginal cost of the 49 added purchases about $7.45, against an average first payment of about $9.20. The numbers are illustrative; the point is that the test should record purchases and spend before and after and compute the marginal figure.
- This campaign wins only 24% of eligible impressions on its existing keywords with Quality Scores of 8-10, so part of any growth comes from the same searches at a higher bid, not from new lower-intent searches; that is the milder end of the diminishing-returns mechanism, but no source measures it.
- Break-even on first payment alone understates what a subscriber is worth; the acceptable marginal cost depends on retention, which is outside these sources.

### Gaps
- No published curve or dataset for CPA change when Search spend scales 2-3x, at any account size.
- No evidence specific to Arabic-language or Gulf search auctions.
