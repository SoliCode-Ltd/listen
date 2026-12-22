<?php

namespace App\Services\Newsletter;

use App\Models\Newsletter;

/**
 * The email inviting members who pay monthly by card (Stripe) to pay yearly, saved in
 * Admin → Newsletter as a draft that the owner sends when they want, like any newsletter.
 * Nothing in it is fixed when it is saved:
 * - it goes to "Members paying monthly by card" (App\Support\YearlyInvite), worked out
 *   when it is sent;
 * - {yearly_discount} is the yearly discount set in Billing when it is sent, or what a year
 *   really saves while plans are sold with a standing offer (Plan::yearlySavingPercent());
 * - each member reads their own plan ({plan}), and the button opens it, yearly.
 */
class YearlyInviteEmail
{
    public const NAME = 'Yearly billing invitation';

    /** @return array<string, mixed> */
    public function content(string $base): array
    {
        $base = rtrim($base, '/');

        return [
            'name' => self::NAME,
            'status' => Newsletter::STATUS_DRAFT,
            'audience' => Newsletter::AUDIENCE_MONTHLY_CARD,
            'plan_id' => null,
            'plan_ids' => [],
            'custom_emails' => null,
            'exclude_blocked' => true,
            'exclude_unsubscribed' => true,
            'exclude_already_sent' => true,
            'skip_phone_accounts' => true,
            'exclude_admins' => true,
            'language' => Newsletter::LANGUAGE_BOTH,
            'bilingual_order' => 'ar_en',
            'subject_en' => 'Pay yearly and save {yearly_saving}',
            'subject_ar' => 'ادفع سنوياً ووفّر {yearly_saving}',
            'preheader_en' => 'The same plan, paid once a year, for {yearly_discount} less.',
            'preheader_ar' => 'الباقة نفسها، بدفعة واحدة في السنة، وبسعر أقل بـ{yearly_discount}.',
            'eyebrow_en' => '',
            'eyebrow_ar' => '',
            'headline_en' => 'Save {yearly_saving} on {plan}',
            'headline_ar' => 'وفّر {yearly_saving} على باقة {plan}',
            'intro_en' => 'Thank you for staying with Listen. You pay for your {plan} plan every month, and you can now pay for it once a year instead.',
            'intro_ar' => 'شكراً لبقائك مع إسمع. أنت تدفع باقة {plan} كل شهر، ويمكنك الآن أن تدفعها مرة واحدة في السنة بدلاً من ذلك.',
            'body_en' => implode("\n\n", [
                "## What changes\n- **{yearly_discount} less:** {yearly_year_for}.\n- **One payment a year** instead of twelve.\n- **The same plan,** with the same voices and features.",
                "## What you pay today\nThe yearly price, less whatever you haven't used of this month's credits. The billing page shows the exact amount before you pay.",
                "If you have any questions, just reply to this email. We are happy to help.\n\nBest regards,\nThe Listen team",
            ]),
            'body_ar' => implode("\n\n", [
                "## ما الذي يتغيّر\n- **أقل بـ{yearly_discount}:** {yearly_year_for}.\n- **دفعة واحدة في السنة** بدل اثنتي عشرة.\n- **الباقة نفسها،** بالأصوات والمزايا نفسها.",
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
            'internal_notes' => 'To every member with a card subscription in Stripe on a monthly price (never manual payments or plans assigned by the team), worked out when you send. {yearly_discount}, {yearly_saving} and {yearly_year_for} follow the yearly discount set in Billing when you send; while plans are sold with a discount for as long as the member stays, they state what a year really saves such a member instead. Send it whenever you like.',
        ];
    }
}
