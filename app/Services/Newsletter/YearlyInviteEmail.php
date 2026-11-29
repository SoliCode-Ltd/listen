<?php

namespace App\Services\Newsletter;

use App\Models\Newsletter;

/**
 * The email inviting members who pay monthly (by card or manual payment) to pay yearly, saved in
 * Admin → Newsletter as a draft that the owner sends when they want, like any newsletter.
 * Nothing in it is fixed when it is saved:
 * - it goes to "Members on a monthly plan" (App\Support\YearlyInvite), worked out
 *   when it is sent;
 * - {yearly_discount} is the yearly discount set in Billing when it is sent;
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
            'subject_en' => 'Pay yearly and save {yearly_discount}',
            'subject_ar' => 'ادفع سنوياً ووفّر {yearly_discount}',
            'preheader_en' => 'The same plan, paid once a year, for {yearly_discount} less.',
            'preheader_ar' => 'الباقة نفسها، بدفعة واحدة في السنة، وبسعر أقل بـ{yearly_discount}.',
            'eyebrow_en' => '',
            'eyebrow_ar' => '',
            'headline_en' => 'Save {yearly_discount} on {plan}',
            'headline_ar' => 'وفّر {yearly_discount} على باقة {plan}',
            'intro_en' => 'Thank you for being a Listen member. You pay for your {plan} plan every month, and you can now pay for it once a year instead.',
            'intro_ar' => 'شكراً لأنك من أعضاء إسمع. أنت تدفع باقة {plan} كل شهر، ويمكنك الآن أن تدفعها مرة واحدة في السنة بدلاً من ذلك.',
            'body_en' => implode("\n\n", [
                "## What changes\n- **{yearly_discount} less** than paying every month.\n- **One payment a year** instead of twelve.\n- **The same plan,** with the same voices and features.",
                "## How it works\n- **Paying by card:** you pay the yearly price today, less whatever you haven't used of this month's credits, and your year starts now with its full credits.\n- **Paying by manual payment:** you pay the yearly price, and your year starts when the month you have already paid for ends, so you lose no day.\n\nThe billing page shows the exact amount before you pay.",
                "If you have any questions, just reply to this email. We are happy to help.\n\nBest regards,\nThe Listen team",
            ]),
            'body_ar' => implode("\n\n", [
                "## ما الذي يتغيّر\n- **أقل بـ{yearly_discount}** من الدفع الشهري.\n- **دفعة واحدة في السنة** بدل اثنتي عشرة.\n- **الباقة نفسها،** بالأصوات والمزايا نفسها.",
                "## كيف يتم ذلك\n- **بالبطاقة:** تدفع السعر السنوي اليوم بعد خصم ما لم تستخدمه من رصيد هذا الشهر، وتبدأ سنتك الآن برصيدها الكامل.\n- **بالدفع اليدوي:** تدفع السعر السنوي، وتبدأ سنتك عند انتهاء الشهر الذي دفعته بالفعل، فلا تخسر أي يوم.\n\nتعرض لك صفحة الدفع المبلغ بالضبط قبل أن تدفع.",
                "إن كان لديك أي سؤال، يكفي أن ترد على هذه الرسالة، ويسعدنا مساعدتك.\n\nمع أطيب التحيات،\nفريق منصة إسمع",
            ]),
            'highlights_en' => [],
            'highlights_ar' => [],
            'cta_label_en' => 'Switch to yearly',
            'cta_label_ar' => 'التحويل إلى سنوي',
            // No plan named: the billing page opens the member's own plan, yearly.
            'cta_url_en' => $base.'/en/billing?billing_cycle=yearly',
            'cta_url_ar' => $base.'/ar/billing?billing_cycle=yearly',
            'footer_en' => 'You are receiving this because you have an active Listen plan.',
            'footer_ar' => 'وصلتك هذه الرسالة لأن لديك باقة فعّالة في منصة إسمع.',
            'from_name' => 'Listen',
            'from_address' => 'help@listenai.studio',
            'reply_to' => null,
            'internal_notes' => 'To every member on a paid plan they pay monthly, by card or manual payment, worked out when you send. {yearly_discount} is the yearly discount set in Billing when you send. Send it whenever you like.',
        ];
    }
}
