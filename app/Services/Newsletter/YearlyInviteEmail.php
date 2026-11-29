<?php

namespace App\Services\Newsletter;

use App\Models\BillingSubscription;
use App\Models\Newsletter;
use App\Models\SiteSetting;
use App\Models\User;
use App\Support\YearlyInvite;
use Illuminate\Support\Collection;

/**
 * The one-time email inviting members who pay monthly by card to pay yearly instead: the
 * same members the studio invites (App\Support\YearlyInvite), saved in Admin → Newsletter
 * as a draft to the chosen addresses. It never sends anything: the owner sends it there.
 * Each member reads their own plan ({plan}); the button opens their own plan, yearly.
 */
class YearlyInviteEmail
{
    public const NAME = 'Yearly billing invitation';

    /** @return Collection<int, User> */
    public function recipients(): Collection
    {
        $ids = BillingSubscription::query()->where('type', 'default')->where('stripe_status', 'active')
            ->distinct()->pluck('user_id');

        return User::query()->whereIn('id', $ids)->orderBy('id')->get()
            ->filter(fn (User $user): bool => YearlyInvite::offer($user) !== null)
            ->values();
    }

    /**
     * The draft's fields, to the given members.
     *
     * @param  Collection<int, User>  $recipients
     * @return array<string, mixed>
     */
    public function content(Collection $recipients, string $base): array
    {
        $percent = SiteSetting::yearlyDiscountPercent();
        $months = (int) round(12 * $percent / 100);
        $byMonths = $months >= 3 && $months <= 10;
        $base = rtrim($base, '/');

        return [
            'name' => self::NAME,
            'status' => Newsletter::STATUS_DRAFT,
            'audience' => Newsletter::AUDIENCE_CUSTOM,
            'plan_id' => null,
            'plan_ids' => [],
            'custom_emails' => $recipients->pluck('email')->map(fn ($email): string => strtolower(trim((string) $email)))->filter()->unique()->implode("\n"),
            'exclude_blocked' => true,
            'exclude_unsubscribed' => true,
            'exclude_already_sent' => true,
            'skip_phone_accounts' => true,
            'exclude_admins' => true,
            'language' => Newsletter::LANGUAGE_BOTH,
            'bilingual_order' => 'ar_en',
            // The subject and preheader are the same for everyone: no {plan} or {name} there.
            'subject_en' => $byMonths ? "Pay yearly and save {$months} months" : "Pay yearly and save {$percent}%",
            'subject_ar' => $byMonths ? "ادفع سنوياً ووفّر {$months} أشهر" : "ادفع سنوياً ووفّر {$percent}%",
            'preheader_en' => "The same plan, paid once a year, at {$percent}% less.",
            'preheader_ar' => "الباقة نفسها، بدفعة واحدة في السنة، وبسعر أقل بـ{$percent}%.",
            'eyebrow_en' => '',
            'eyebrow_ar' => '',
            'headline_en' => $byMonths ? "Save {$months} months on {plan}" : "Save {$percent}% on {plan}",
            'headline_ar' => $byMonths ? "وفّر {$months} أشهر على باقة {plan}" : "وفّر {$percent}% على باقة {plan}",
            'intro_en' => 'Thank you for staying with Listen. You pay for your {plan} plan every month, and you can now pay for it once a year instead.',
            'intro_ar' => 'شكراً لبقائك مع إسمع. أنت تدفع باقة {plan} كل شهر، ويمكنك الآن أن تدفعها مرة واحدة في السنة بدلاً من ذلك.',
            'body_en' => implode("\n\n", [
                "## What changes\n- **{$percent}% less:** ".($byMonths ? 'a full year for the price of '.(12 - $months).' months.' : "the year costs {$percent}% less than twelve monthly payments.")
                    ."\n- **One payment a year** instead of twelve.\n- **The same plan,** with the same voices and features.",
                "## What you pay today\nThe yearly price, less whatever you haven't used of this month's credits. The billing page shows the exact amount before you pay.",
                "If you have any questions, just reply to this email. We are happy to help.\n\nBest regards,\nThe Listen team",
            ]),
            'body_ar' => implode("\n\n", [
                "## ما الذي يتغيّر\n- **أقل بـ{$percent}%:** ".($byMonths ? 'سنة كاملة بسعر '.(12 - $months).' أشهر.' : "تكلفة السنة أقل بـ{$percent}% من اثنتي عشرة دفعة شهرية.")
                    ."\n- **دفعة واحدة في السنة** بدل اثنتي عشرة.\n- **الباقة نفسها،** بالأصوات والمزايا نفسها.",
                "## ما الذي تدفعه اليوم\nالسعر السنوي، بعد خصم ما لم تستخدمه من رصيد هذا الشهر. تعرض لك صفحة الدفع المبلغ بالضبط قبل أن تدفع.",
                "إن كان لديك أي سؤال، يكفي أن ترد على هذه الرسالة، ويسعدنا مساعدتك.\n\nمع أطيب التحيات،\nفريق منصة إسمع",
            ]),
            'highlights_en' => [],
            'highlights_ar' => [],
            'cta_label_en' => 'Switch to yearly',
            'cta_label_ar' => 'التحويل إلى سنوي',
            // No plan named: the billing page opens the member's own plan, yearly.
            'cta_url_en' => $base.'/en/billing?billing_cycle=yearly',
            'cta_url_ar' => $base.'/ar/billing?billing_cycle=yearly',
            'footer_en' => 'You are receiving this because you have an active Listen subscription.',
            'footer_ar' => 'وصلتك هذه الرسالة لأن لديك اشتراكاً فعّالاً في منصة إسمع.',
            'from_name' => 'Listen',
            'from_address' => 'help@listenai.studio',
            'reply_to' => null,
            'internal_notes' => 'To members who pay monthly by card and have paid at least twice ('.$recipients->count().' when prepared on '.now()->toDateString().'). Nothing has been sent.',
        ];
    }
}
