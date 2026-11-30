<?php

namespace Tests\Feature;

use App\Console\Commands\SendNewsletterBatchCommand;
use App\Filament\Pages\NewsletterMailbox;
use App\Filament\Resources\NewsletterResource;
use App\Filament\Resources\NewsletterResource\Pages\EditNewsletter;
use App\Filament\Resources\NewsletterResource\RelationManagers\DeliveriesRelationManager;
use App\Mail\NewsletterMail;
use App\Models\Newsletter;
use App\Models\NewsletterDelivery;
use App\Models\NewsletterSuppression;
use App\Models\Plan;
use App\Models\User;
use App\Services\BlockedUserService;
use App\Services\Newsletter\NewsletterAudience;
use App\Services\Newsletter\NewsletterPace;
use App\Services\Newsletter\NewsletterRenderer;
use App\Services\Newsletter\NewsletterSender;
use App\Services\PlanAccessService;
use App\Support\TitanMailbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

class NewsletterTest extends TestCase
{
    use RefreshDatabase;

    private Plan $freePlan;

    private Plan $paidPlan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->paidPlan = Plan::factory()->paid()->create([
            'slug' => 'starter',
            'name' => 'Starter',
            'price_cents' => 900,
        ]);
        $this->freePlan = Plan::factory()->free()->create([
            'slug' => 'free',
            'name' => 'Free',
            'price_cents' => 0,
        ]);
    }

    public function test_saving_a_newsletter_does_not_email_anyone(): void
    {
        Mail::fake();

        $newsletter = Newsletter::query()->create(Newsletter::defaultAttributes());

        Mail::assertNothingSent();
        $this->assertSame(Newsletter::STATUS_DRAFT, $newsletter->status);
        $this->assertSame(0, $newsletter->deliveries()->count());
    }

    public function test_audience_is_free_registered_users_only(): void
    {
        $free = User::factory()->create(['name' => 'Free User', 'email' => 'free@example.com']);
        $paid = User::factory()->create(['name' => 'Paid User', 'email' => 'paid@example.com']);
        $blocked = User::factory()->create([
            'name' => 'Blocked User',
            'email' => 'blocked@example.com',
            'is_blocked' => true,
        ]);
        $phone = User::factory()->create([
            'name' => 'Phone User',
            'email' => 'phone+abc@users.listen.local',
        ]);
        $unsubscribed = User::factory()->create(['name' => 'Opt Out', 'email' => 'optout@example.com']);
        $already = User::factory()->create(['name' => 'Already Sent', 'email' => 'already@example.com']);

        app(PlanAccessService::class)->assignPlan($paid, $this->paidPlan);
        NewsletterSuppression::query()->create([
            'email' => 'optout@example.com',
            'unsubscribed_at' => now(),
        ]);

        $newsletter = Newsletter::query()->create(Newsletter::defaultAttributes());
        NewsletterDelivery::query()->create([
            'newsletter_id' => $newsletter->id,
            'user_id' => $already->id,
            'email' => 'already@example.com',
            'locale' => 'both',
            'is_test' => false,
            'status' => NewsletterDelivery::STATUS_SENT,
            'sent_at' => now(),
        ]);

        $emails = $this->audienceEmails($newsletter);

        $this->assertContains('free@example.com', $emails);
        $this->assertNotContains('paid@example.com', $emails);
        $this->assertNotContains('blocked@example.com', $emails);
        $this->assertNotContains('phone+abc@users.listen.local', $emails);
        $this->assertNotContains('optout@example.com', $emails);
        $this->assertNotContains('already@example.com', $emails);
        $this->assertNotContains($paid->email, $emails);
        $this->assertNotContains($blocked->email, $emails);
        $this->assertNotContains($phone->email, $emails);
        $this->assertNotContains($unsubscribed->email, $emails);
        $this->assertContains($free->email, $emails);
    }

    public function test_paid_plan_and_custom_audiences(): void
    {
        $free = User::factory()->create(['email' => 'free-two@example.com']);
        $paid = User::factory()->create(['email' => 'paid-two@example.com']);
        app(PlanAccessService::class)->assignPlan($paid, $this->paidPlan);

        $paidNewsletter = Newsletter::query()->create(array_merge(Newsletter::defaultAttributes(), [
            'audience' => Newsletter::AUDIENCE_PAID,
        ]));
        $this->assertSame(['paid-two@example.com'], $this->audienceEmails($paidNewsletter));

        $planNewsletter = Newsletter::query()->create(array_merge(Newsletter::defaultAttributes(), [
            'name' => 'Plan audience',
            'audience' => Newsletter::AUDIENCE_PLAN,
            'plan_id' => $this->paidPlan->id,
        ]));
        $this->assertSame(['paid-two@example.com'], $this->audienceEmails($planNewsletter));

        $custom = Newsletter::query()->create(array_merge(Newsletter::defaultAttributes(), [
            'name' => 'Custom audience',
            'audience' => Newsletter::AUDIENCE_CUSTOM,
            'custom_emails' => "guest@example.com\n{$free->email}, {$paid->email}",
        ]));
        $customEmails = $this->audienceEmails($custom);
        sort($customEmails);
        $this->assertSame([
            'free-two@example.com',
            'guest@example.com',
            'paid-two@example.com',
        ], $customEmails);
    }

    public function test_chosen_plans_reach_everyone_on_any_of_them_and_no_one_else(): void
    {
        $pro = Plan::factory()->paid()->create(['slug' => 'nl-pro', 'name' => 'Pro', 'price_cents' => 2900]);
        $basic = Plan::factory()->paid()->create(['slug' => 'nl-basic', 'name' => 'Basic', 'price_cents' => 500]);
        foreach (['on-starter@example.com' => $this->paidPlan, 'on-pro@example.com' => $pro, 'on-basic@example.com' => $basic] as $email => $plan) {
            app(PlanAccessService::class)->assignPlan(User::factory()->create(['email' => $email]), $plan);
        }
        User::factory()->create(['email' => 'on-nothing@example.com']);

        $two = Newsletter::query()->create(array_merge(Newsletter::defaultAttributes(), [
            'audience' => Newsletter::AUDIENCE_PLAN,
            'plan_ids' => [$this->paidPlan->id, $pro->id],
        ]));
        $this->assertSame(['on-pro@example.com', 'on-starter@example.com'], $this->audienceEmails($two));

        // A newsletter written for one plan, before several could be chosen, keeps reaching it.
        $old = Newsletter::query()->create(array_merge(Newsletter::defaultAttributes(), [
            'audience' => Newsletter::AUDIENCE_PLAN,
            'plan_id' => $basic->id,
        ]));
        $this->assertSame(['on-basic@example.com'], $this->audienceEmails($old));

        // The admin saves the plans picked, and the first of them as the newsletter's plan.
        $saved = NewsletterResource::cleanAttributes(['audience' => Newsletter::AUDIENCE_PLAN, 'plan_ids' => [(string) $pro->id, (string) $basic->id, '']]);
        $this->assertSame([$pro->id, $basic->id], $saved['plan_ids']);
        $this->assertSame($pro->id, $saved['plan_id']);
    }

    public function test_each_person_is_greeted_by_name_and_told_their_own_plan(): void
    {
        $this->paidPlan->forceFill(['transcription_enabled' => true, 'transcription_minutes_month' => 250])->save();
        $member = User::factory()->create(['name' => 'Lina Nasser', 'email' => 'lina-plan@example.com']);
        app(PlanAccessService::class)->assignPlan($member, $this->paidPlan);
        $newsletter = new Newsletter(array_merge(Newsletter::defaultAttributes(), [
            'language' => Newsletter::LANGUAGE_EN,
            'intro_en' => 'Your {plan} plan includes {stt_minutes} minutes a month.',
            'body_en' => "## What you can do\n- **Upload** a file\n- **Record** in your browser\n\nThanks, {name}.",
            'highlights_en' => [],
        ]));

        $html = app(NewsletterRenderer::class)->html($newsletter, Newsletter::LANGUAGE_EN, ['name' => 'Lina Nasser', 'email' => 'lina-plan@example.com', 'user_id' => $member->id]);
        $this->assertStringContainsString('Hi Lina,', $html);
        $this->assertStringContainsString('Your Starter plan includes 250 minutes a month.', $html);
        $this->assertMatchesRegularExpression('#<h2[^>]*>What you can do</h2>#', $html);
        $this->assertStringContainsString('font-weight:600;color:#16161D;">Upload</strong> a file', $html);
        $this->assertStringNotContainsString('##', $html);

        $text = app(NewsletterRenderer::class)->text($newsletter, Newsletter::LANGUAGE_EN, ['name' => 'Lina Nasser', 'email' => 'lina-plan@example.com', 'user_id' => $member->id], true);
        $this->assertStringContainsString("What you can do\n\n- Upload a file\n- Record in your browser\n\nThanks, Lina.", $text);

        // Without a name, the greeting still reads.
        $this->assertStringContainsString('Hi there,', app(NewsletterRenderer::class)->html($newsletter, Newsletter::LANGUAGE_EN, ['email' => 'x@example.com']));
    }

    public function test_words_in_square_brackets_link_to_a_web_address_and_nothing_else(): void
    {
        $newsletter = new Newsletter(array_merge(Newsletter::defaultAttributes(), [
            'language' => Newsletter::LANGUAGE_EN,
            'intro_en' => 'Hear [a **Najdi** ad](https://listenai.studio/storage/samples/najdi.mp3?v=1&x=2) first.',
            'body_en' => implode("\n", [
                '- [Hejazi](https://listenai.studio/ar/arabic-dialects/saudi#hejazi): a welcome message',
                '- [Run this](javascript:alert(1)) and [this](ftp://example.com/a) and [this](/relative) stay text',
                '- [Quoted"onmouseover="x](https://example.com/a)',
            ]),
            'highlights_en' => [],
        ]));

        $html = app(NewsletterRenderer::class)->html($newsletter, Newsletter::LANGUAGE_EN, ['email' => 'x@example.com']);
        $this->assertStringContainsString('<a href="https://listenai.studio/storage/samples/najdi.mp3?v=1&amp;x=2" style="color:#5B3FE0;font-weight:600;text-decoration:underline;">a <strong style="font-weight:600;color:#16161D;">Najdi</strong> ad</a> first.', $html);
        $this->assertStringContainsString('<a href="https://listenai.studio/ar/arabic-dialects/saudi#hejazi"', $html);
        $this->assertStringNotContainsString('href="javascript', $html);
        $this->assertStringNotContainsString('href="ftp', $html);
        $this->assertStringNotContainsString('href="/relative', $html);
        $this->assertStringContainsString('[Run this](javascript:alert(1))', html_entity_decode($html));
        // Words cannot break out of the link: they stay escaped inside it.
        $this->assertStringContainsString('>Quoted&quot;onmouseover=&quot;x</a>', $html);
        $this->assertStringNotContainsString('" onmouseover', $html);

        $text = app(NewsletterRenderer::class)->text($newsletter, Newsletter::LANGUAGE_EN, ['email' => 'x@example.com'], true);
        $this->assertStringContainsString('Hear a Najdi ad (https://listenai.studio/storage/samples/najdi.mp3?v=1&x=2) first.', $text);
        $this->assertStringContainsString('- Hejazi (https://listenai.studio/ar/arabic-dialects/saudi#hejazi): a welcome message', $text);
        $this->assertStringContainsString('[Run this](javascript:alert(1))', $text);
    }

    public function test_example_send_goes_only_to_the_typed_address(): void
    {
        Mail::fake();

        $free = User::factory()->create(['name' => 'Free User', 'email' => 'free@example.com']);
        $newsletter = Newsletter::query()->create(Newsletter::defaultAttributes());

        app(NewsletterSender::class)->sendExample($newsletter, 'Me@Example.com', Newsletter::LANGUAGE_BOTH);

        Mail::assertSent(NewsletterMail::class, function (NewsletterMail $mail): bool {
            return $mail->hasTo('me@example.com')
                && str_contains($mail->htmlBody, 'Clone your voice')
                && str_contains($mail->htmlBody, 'استنسخ صوتك')
                && str_contains($mail->htmlBody, 'dir="rtl"')
                && str_contains($mail->htmlBody, '/en/billing')
                && str_contains($mail->htmlBody, '/ar/billing')
                && str_contains($mail->subjectLine, 'Your voice can now be cloned')
                && str_contains($mail->subjectLine, 'صار بإمكانك استنساخ صوتك');
        });
        Mail::assertNotSent(NewsletterMail::class, fn (NewsletterMail $mail): bool => $mail->hasTo($free->email));

        $newsletter->refresh();
        $this->assertSame(Newsletter::STATUS_DRAFT, $newsletter->status);
        $this->assertSame('me@example.com', $newsletter->last_test_email);
        $this->assertDatabaseHas('newsletter_deliveries', [
            'newsletter_id' => $newsletter->id,
            'email' => 'me@example.com',
            'is_test' => true,
            'status' => NewsletterDelivery::STATUS_SENT,
        ]);
    }

    public function test_audience_send_requires_confirmation_and_reaches_free_users_only(): void
    {
        Mail::fake();

        $free = User::factory()->create(['name' => 'Lina Nasser', 'email' => 'lina@example.com']);
        $paid = User::factory()->create(['email' => 'paid-send@example.com']);
        app(PlanAccessService::class)->assignPlan($paid, $this->paidPlan);
        $newsletter = Newsletter::query()->create(Newsletter::defaultAttributes());

        try {
            app(NewsletterSender::class)->sendToAudience($newsletter, false);
            $this->fail('Unconfirmed audience send should be refused.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('confirmed', $exception->getMessage());
        }
        Mail::assertNothingSent();

        $result = app(NewsletterSender::class)->sendToAudience($newsletter->fresh(), true);

        $this->assertSame(1, $result['sent']);
        $this->assertSame(0, $result['failed']);
        Mail::assertSent(NewsletterMail::class, function (NewsletterMail $mail): bool {
            return $mail->hasTo('lina@example.com')
                && str_contains($mail->htmlBody, 'Hi Lina,')
                && str_contains($mail->htmlBody, 'newsletter/unsubscribe');
        });
        // The paid member only gets their own welcome email, not this newsletter.
        Mail::assertNotSent(NewsletterMail::class, fn (NewsletterMail $mail): bool => ! $mail instanceof \App\Mail\PaidWelcomeMail && $mail->hasTo($paid->email));

        $newsletter->refresh();
        $this->assertSame(Newsletter::STATUS_SENT, $newsletter->status);
        $this->assertSame(1, $newsletter->sent_count);

        Mail::fake();
        $second = app(NewsletterSender::class)->sendToAudience($newsletter->fresh(), true);
        $this->assertSame(0, $second['sent']);
        Mail::assertNothingSent();
        $this->assertSame($free->email, 'lina@example.com');
    }

    public function test_off_the_live_site_members_are_never_emailed_but_an_example_is(): void
    {
        Mail::fake();
        config(['listen.live_actions' => false]);
        $member = User::factory()->create(['email' => 'copy@example.com']);
        $newsletter = Newsletter::query()->create(Newsletter::defaultAttributes());
        $sender = app(NewsletterSender::class);

        foreach ([
            fn () => $sender->sendToAudience($newsletter, true),
            fn () => $sender->queueNextBatch($newsletter, 10, true),
        ] as $send) {
            try {
                $send();
                $this->fail('Members must not be emailed from a server that is not the live site.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('not the live site', $exception->getMessage());
            }
        }
        $this->assertSame(0, $newsletter->deliveries()->count());

        // Mail the live site had queued when its members were copied here stays queued.
        NewsletterDelivery::query()->create([
            'newsletter_id' => $newsletter->id, 'user_id' => $member->id, 'email' => 'copy@example.com',
            'locale' => Newsletter::LANGUAGE_BOTH, 'is_test' => false, 'status' => NewsletterDelivery::STATUS_QUEUED,
        ]);
        $this->assertSame(0, $sender->drain(10));
        try {
            $sender->sendNow($newsletter->fresh(), 10, true);
            $this->fail('Queued mail must not go out from a server that is not the live site.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('not the live site', $exception->getMessage());
        }
        Mail::assertNothingSent();
        $this->assertSame(1, $newsletter->queuedDeliveries()->count());

        // An example to your own address still goes out.
        $sender->sendExample($newsletter, 'owner@example.com', Newsletter::LANGUAGE_EN);
        Mail::assertSent(NewsletterMail::class, 1);
        Mail::assertSent(NewsletterMail::class, fn (NewsletterMail $mail): bool => $mail->hasTo('owner@example.com'));
    }

    public function test_unsubscribe_link_suppresses_the_address(): void
    {
        $user = User::factory()->create(['email' => 'reader@example.com']);
        $newsletter = Newsletter::query()->create(Newsletter::defaultAttributes());
        $english = app(NewsletterRenderer::class)->unsubscribeUrl($user->email, Newsletter::LANGUAGE_EN);
        $arabic = app(NewsletterRenderer::class)->unsubscribeUrl($user->email, Newsletter::LANGUAGE_AR);

        $this->get($english)
            ->assertOk()
            ->assertSee('You are unsubscribed')
            ->assertSee('logo-light.svg')
            ->assertSee('family=Alexandria:', false)
            ->assertSee('font-family: var(--site-font, sans-serif)', false)
            ->assertDontSee('تم إلغاء الاشتراك')
            ->assertDontSee('logo-ar-light.svg');

        $this->get($arabic)
            ->assertOk()
            ->assertSee('تم إلغاء الاشتراك')
            ->assertSee('منصة إسمع')
            ->assertSee('logo-ar-light.svg')
            ->assertSee('family=Alexandria:', false)
            ->assertDontSee('You are unsubscribed')
            ->assertDontSee('logo-light.svg');

        $this->assertDatabaseHas('newsletter_suppressions', [
            'email' => 'reader@example.com',
        ]);
        $this->assertNotContains('reader@example.com', $this->audienceEmails($newsletter));

        $this->get(route('newsletter.unsubscribe', ['email' => $user->email]))
            ->assertForbidden();
    }

    public function test_titan_mailbox_replaces_a_broken_resend_mailer(): void
    {
        $this->assertFalse(class_exists(\Resend::class));

        config(['mail.default' => 'resend']);
        TitanMailbox::preferOverBrokenResend();

        $this->assertSame('titan', config('mail.default'));
        $this->assertSame('smtp.titan.email', config('mail.mailers.titan.host'));
        $this->assertSame(465, config('mail.mailers.titan.port'));
        $this->assertSame('help@listenai.studio', config('mail.mailers.titan.username'));
    }

    public function test_missing_titan_password_tells_the_admin_where_to_add_it(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('help@listenai.studio');
        TitanMailbox::requirePassword();
    }

    public function test_titan_auth_failure_explains_the_third_party_lock(): void
    {
        $raw = 'Failed to authenticate on SMTP server with username "help@listenai.studio" using the following authenticators: "LOGIN", "PLAIN". Authenticator "LOGIN" returned "Expected response code "235" but got code "535", with message "535 5.7.8 Error: authentication failed: UGFzc3dvcmQ6".".';

        $explained = TitanMailbox::explainFailure($raw);

        $this->assertStringContainsString('Enable Titan on other apps', $explained);
        $this->assertStringContainsString('https://app.titan.email/mail/', $explained);
        $this->assertStringContainsString('two-factor', strtolower($explained));
        $this->assertStringContainsString('UGFzc3dvcmQ6', $explained);
        $this->assertStringNotContainsString('Expected response code', $explained);
        $this->assertSame('Some other mail error.', TitanMailbox::explainFailure('Some other mail error.'));
    }

    public function test_saved_mailbox_password_is_used_for_titan(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        Livewire::actingAs($admin)
            ->test(NewsletterMailbox::class)
            ->fillForm([
                'host' => 'smtp.titan.email',
                'port' => 465,
                'username' => 'help@listenai.studio',
                'from_name' => 'Listen',
                'password' => 'titan-secret',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('titan-secret', TitanMailbox::password());
        $this->assertSame('help@listenai.studio', TitanMailbox::username());

        $this->actingAs($admin)
            ->get(NewsletterMailbox::getUrl())
            ->assertOk()
            ->assertSee('help@listenai.studio')
            ->assertSee('Enable Titan on other apps')
            ->assertDontSee('titan-secret');
    }

    public function test_renderer_can_show_one_language_and_escapes_html(): void
    {
        $newsletter = new Newsletter(array_merge(Newsletter::defaultAttributes(), [
            'body_en' => '<script>alert(1)</script>',
            'eyebrow_en' => 'Voice cloning',
        ]));
        $html = app(NewsletterRenderer::class)->html($newsletter, Newsletter::LANGUAGE_EN, [
            'name' => 'Sam',
            'email' => 'sam@example.com',
        ]);

        $this->assertStringNotContainsString('Voice cloning', $html);
        // The website's font, at the site's sizes; Arial where a mail app loads no web fonts.
        $this->assertStringContainsString('family=Alexandria:', $html);
        $this->assertStringNotContainsString('IBM+Plex', $html);
        $this->assertStringContainsString(e("'Alexandria', Arial, sans-serif"), $html);
        $this->assertStringContainsString('font-size-adjust:'.\App\Support\SiteFont::sizeAdjust('en'), $html);
        $this->assertStringContainsString('<!--[if mso]>', $html);
        $this->assertStringNotContainsString('Segoe UI', $html);
        $this->assertStringNotContainsString('Tahoma', $html);
        $this->assertStringContainsString('Hi Sam,', $html);
        $this->assertStringContainsString('email-logo-en.png', $html);
        $this->assertStringContainsString('text-align:center', $html);
        $this->assertDoesNotMatchRegularExpression('/<table[^>]*\salign="/', $html);
        $this->assertStringContainsString('lang=en', $html);
        $this->assertStringContainsString('lang=ar', $html);
        $this->assertStringNotContainsString('>L</td>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringNotContainsString('استنسخ صوتك', $html);

        $arabicHtml = app(NewsletterRenderer::class)->html($newsletter, Newsletter::LANGUAGE_AR, [
            'name' => 'سام',
            'email' => 'sam@example.com',
        ]);
        $this->assertStringContainsString('email-logo-ar.png', $arabicHtml);
        $this->assertStringNotContainsString('email-logo-en.png', $arabicHtml);
        $this->assertStringContainsString(e(NewsletterRenderer::fontStack()), $arabicHtml);
        $this->assertStringContainsString('font-size-adjust:'.\App\Support\SiteFont::sizeAdjust('ar'), $arabicHtml);
    }

    public function test_emails_follow_the_font_chosen_for_the_website(): void
    {
        \App\Models\SiteSetting::set('site_font', 'Cairo');
        $html = app(NewsletterRenderer::class)->html(new Newsletter(Newsletter::defaultAttributes()), Newsletter::LANGUAGE_BOTH, ['name' => 'Sam']);

        $this->assertStringContainsString('family=Cairo:', $html);
        $this->assertStringContainsString(e("'Cairo', Arial, sans-serif"), $html);
        $this->assertStringContainsString('font-size-adjust:'.\App\Support\SiteFont::sizeAdjust('ar', 'Cairo'), $html);
        $this->assertStringNotContainsString('Alexandria', $html);
    }

    public function test_admin_can_open_newsletter_and_send_an_example_without_emailing_the_audience(): void
    {
        Mail::fake();

        $admin = User::factory()->create(['is_admin' => true, 'email' => 'admin@example.com']);
        $free = User::factory()->create(['email' => 'audience@example.com']);
        $newsletter = Newsletter::query()->create(Newsletter::defaultAttributes());

        $this->actingAs($admin)
            ->get(NewsletterResource::getUrl('index'))
            ->assertOk()
            ->assertSee('Newsletter')
            ->assertSee('Voice cloning');

        $this->actingAs($free)
            ->get(NewsletterResource::getUrl('index'))
            ->assertForbidden();

        $this->actingAs($admin)
            ->get(NewsletterResource::getUrl('edit', ['record' => $newsletter]))
            ->assertOk()
            ->assertSee('Send example to my email')
            ->assertSee('Send next batch')
            ->assertSee('Clone your voice. Use it on every script.');

        Livewire::actingAs($admin)
            ->test(EditNewsletter::class, ['record' => $newsletter->getKey()])
            ->callAction('sendExample', data: [
                'email' => 'only-me@example.com',
                'language' => Newsletter::LANGUAGE_EN,
            ])
            ->assertNotified();

        Mail::assertSent(NewsletterMail::class, fn (NewsletterMail $mail): bool => $mail->hasTo('only-me@example.com'));
        Mail::assertNotSent(NewsletterMail::class, fn (NewsletterMail $mail): bool => $mail->hasTo($free->email));
        Mail::assertSentCount(1);
    }

    public function test_admin_send_action_emails_free_users_only_after_confirmation(): void
    {
        Mail::fake();

        $admin = User::factory()->create(['is_admin' => true]);
        $free = User::factory()->create(['email' => 'free-action@example.com']);
        $paid = User::factory()->create(['email' => 'paid-action@example.com']);
        app(PlanAccessService::class)->assignPlan($paid, $this->paidPlan);
        $newsletter = Newsletter::query()->create(Newsletter::defaultAttributes());

        Livewire::actingAs($admin)
            ->test(EditNewsletter::class, ['record' => $newsletter->getKey()])
            ->callAction('countAudience')
            ->assertNotified()
            ->callAction('sendToAudience', data: [
                'confirm' => true,
                'batch_size' => 90,
            ])
            ->assertNotified();

        Mail::assertSent(NewsletterMail::class, fn (NewsletterMail $mail): bool => $mail->hasTo($free->email));
        // The paid member only gets their own welcome email, not this newsletter.
        Mail::assertNotSent(NewsletterMail::class, fn (NewsletterMail $mail): bool => ! $mail instanceof \App\Mail\PaidWelcomeMail && $mail->hasTo($paid->email));
        Mail::assertNotSent(NewsletterMail::class, fn (NewsletterMail $mail): bool => $mail->hasTo($admin->email));
        $this->assertSame(Newsletter::STATUS_SENT, $newsletter->fresh()->status);
    }

    public function test_admin_can_remove_send_log_rows(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $newsletter = Newsletter::query()->create(Newsletter::defaultAttributes());
        $keep = NewsletterDelivery::query()->create([
            'newsletter_id' => $newsletter->id,
            'email' => 'keep@example.com',
            'locale' => 'en',
            'is_test' => true,
            'status' => NewsletterDelivery::STATUS_FAILED,
            'error' => 'mailbox',
            'sent_at' => now(),
        ]);
        $remove = NewsletterDelivery::query()->create([
            'newsletter_id' => $newsletter->id,
            'email' => 'remove@example.com',
            'locale' => 'en',
            'is_test' => true,
            'status' => NewsletterDelivery::STATUS_SENT,
            'sent_at' => now(),
        ]);

        Livewire::actingAs($admin)
            ->test(DeliveriesRelationManager::class, [
                'ownerRecord' => $newsletter,
                'pageClass' => EditNewsletter::class,
            ])
            ->assertSee('Clear log')
            ->assertSee('remove@example.com')
            ->callTableAction('delete', $remove);

        $this->assertDatabaseMissing('newsletter_deliveries', ['id' => $remove->id]);
        $this->assertDatabaseHas('newsletter_deliveries', ['id' => $keep->id]);

        Livewire::actingAs($admin)
            ->test(DeliveriesRelationManager::class, [
                'ownerRecord' => $newsletter->fresh(),
                'pageClass' => EditNewsletter::class,
            ])
            ->callTableAction('clearLog');

        $this->assertDatabaseMissing('newsletter_deliveries', ['id' => $keep->id]);
        $this->assertSame(0, $newsletter->deliveries()->count());
    }

    public function test_next_batch_queues_a_slice_and_the_following_batch_continues(): void
    {
        Mail::fake();
        Config::set('newsletter.daily_limit', 10);

        $users = User::factory()->count(4)->create();
        $newsletter = Newsletter::query()->create(Newsletter::defaultAttributes());
        $sender = app(NewsletterSender::class);

        $first = $sender->queueNextBatch($newsletter, 2, true);

        $this->assertSame(2, $first['queued']);
        $this->assertSame(2, $first['waiting']);
        Mail::assertNothingSent();
        $this->assertSame(Newsletter::STATUS_SENDING, $newsletter->fresh()->status);

        $firstEmails = $users->sortBy('id')->take(2)->pluck('email')->map(fn ($email) => strtolower((string) $email))->all();
        $this->assertEquals($firstEmails, NewsletterDelivery::query()
            ->where('status', NewsletterDelivery::STATUS_QUEUED)
            ->orderBy('id')
            ->pluck('email')
            ->all());

        try {
            $sender->queueNextBatch($newsletter->fresh(), 2, true);
            $this->fail('A second batch should wait until the first one finishes.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('already going out', $exception->getMessage());
        }

        $this->assertSame(2, $sender->drain(10, false));
        Mail::assertSentCount(2);
        $this->assertSame(Newsletter::STATUS_SENT, $newsletter->fresh()->status);
        $this->assertSame(2, $newsletter->fresh()->sent_count);

        Mail::fake();
        $second = $sender->queueNextBatch($newsletter->fresh(), 2, true);
        $this->assertSame(2, $second['queued']);
        $this->assertSame(0, $second['waiting']);
        $secondEmails = $users->sortBy('id')->slice(2)->pluck('email')->map(fn ($email) => strtolower((string) $email))->values()->all();
        $this->assertEquals($secondEmails, NewsletterDelivery::query()
            ->where('status', NewsletterDelivery::STATUS_QUEUED)
            ->orderBy('id')
            ->pluck('email')
            ->all());
    }

    public function test_daily_mailbox_cap_is_shared_by_every_newsletter(): void
    {
        Mail::fake();
        Config::set('newsletter.daily_limit', 2);

        $earlier = Newsletter::query()->create(Newsletter::defaultAttributes());
        foreach (['one@example.com', 'two@example.com'] as $email) {
            NewsletterDelivery::query()->create([
                'newsletter_id' => $earlier->id,
                'email' => $email,
                'locale' => 'en',
                'is_test' => false,
                'status' => NewsletterDelivery::STATUS_SENT,
                'sent_at' => now(),
            ]);
        }

        User::factory()->create(['email' => 'still-waiting@example.com']);
        $newsletter = Newsletter::query()->create(Newsletter::defaultAttributes());

        try {
            app(NewsletterSender::class)->queueNextBatch($newsletter, 500, true);
            $this->fail('The shared daily cap should refuse another batch.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('tomorrow', $exception->getMessage());
        }

        Mail::assertNothingSent();
        $this->assertSame(0, $newsletter->deliveries()->count());
    }

    public function test_hourly_cap_leaves_queued_mail_for_the_next_run(): void
    {
        Mail::fake();
        Config::set('newsletter.hourly_limit', 1);

        $newsletter = Newsletter::query()->create(Newsletter::defaultAttributes());
        NewsletterDelivery::query()->create([
            'newsletter_id' => $newsletter->id,
            'email' => 'already-this-hour@example.com',
            'locale' => 'en',
            'is_test' => false,
            'status' => NewsletterDelivery::STATUS_SENT,
            'sent_at' => now(),
        ]);
        $queued = NewsletterDelivery::query()->create([
            'newsletter_id' => $newsletter->id,
            'email' => 'next@example.com',
            'locale' => 'en',
            'is_test' => false,
            'status' => NewsletterDelivery::STATUS_QUEUED,
        ]);

        $this->assertSame(0, app(NewsletterSender::class)->drain(3, true));
        Mail::assertNothingSent();
        $this->assertSame(NewsletterDelivery::STATUS_QUEUED, $queued->fresh()->status);
    }

    public function test_titan_rate_limit_pauses_the_batch_and_keeps_the_rest_queued(): void
    {
        Config::set('newsletter.hourly_limit', 10);
        $newsletter = Newsletter::query()->create(Newsletter::defaultAttributes());
        foreach (['first@example.com', 'second@example.com'] as $email) {
            NewsletterDelivery::query()->create([
                'newsletter_id' => $newsletter->id,
                // A members' audience is queued with each member's account (a row
                // without one is an account deleted since, and is not emailed).
                'user_id' => User::factory()->create(['email' => $email])->id,
                'email' => $email,
                'locale' => 'en',
                'is_test' => false,
                'status' => NewsletterDelivery::STATUS_QUEUED,
            ]);
        }

        Event::listen(MessageSending::class, function (): void {
            throw new RuntimeException('421 4.7.1 rate limit exceeded');
        });

        $this->assertSame(0, app(NewsletterSender::class)->drain(3, true));
        $this->assertSame(2, NewsletterDelivery::query()->where('status', NewsletterDelivery::STATUS_QUEUED)->count());
        $this->assertStringContainsString('rate limit', (string) app(NewsletterPace::class)->holdReason());

        $this->assertSame(0, app(NewsletterSender::class)->drain(3, true));
        $this->assertSame(2, NewsletterDelivery::query()->where('status', NewsletterDelivery::STATUS_QUEUED)->count());
    }

    public function test_send_now_delivers_queued_messages_without_the_scheduler(): void
    {
        Mail::fake();
        Config::set('newsletter.hourly_limit', 2);

        $users = User::factory()->count(4)->create();
        $newsletter = Newsletter::query()->create(Newsletter::defaultAttributes());
        app(NewsletterSender::class)->queueNextBatch($newsletter, 4, true, false);
        Mail::assertNothingSent();

        $result = app(NewsletterSender::class)->sendNow($newsletter->fresh(), 90, true);

        $this->assertSame(2, $result['sent']);
        $this->assertSame(2, $result['queued']);
        Mail::assertSentCount(2);
        $sentEmails = $users->sortBy('id')->take(2)->pluck('email')->map(fn ($email) => strtolower((string) $email))->all();
        foreach ($sentEmails as $email) {
            Mail::assertSent(NewsletterMail::class, fn (NewsletterMail $mail): bool => $mail->hasTo($email));
        }
        $this->assertSame(2, $newsletter->fresh()->sent_count);
    }

    public function test_one_click_sends_past_the_old_ten_cap_up_to_titan_room(): void
    {
        Mail::fake();
        Config::set('newsletter.hourly_limit', 200);
        Config::set('newsletter.daily_limit', 500);

        User::factory()->count(12)->create();
        $newsletter = Newsletter::query()->create(Newsletter::defaultAttributes());

        $this->assertSame(200, app(NewsletterPace::class)->availableNow());

        $result = app(NewsletterSender::class)->sendNow($newsletter->fresh(), 90, true);

        $this->assertSame(12, $result['sent']);
        $this->assertSame(0, $result['queued']);
        Mail::assertSentCount(12);
        $this->assertSame(188, app(NewsletterPace::class)->availableNow());
        $this->assertSame(188, app(NewsletterPace::class)->hourlyRemaining());
    }

    public function test_worker_sends_a_queued_batch_without_waiting_for_another_click(): void
    {
        Mail::fake();

        User::factory()->count(2)->create();
        $newsletter = Newsletter::query()->create(Newsletter::defaultAttributes());
        app(NewsletterSender::class)->queueNextBatch($newsletter, 2, true);
        Mail::assertNothingSent();
        $this->assertFalse(app(NewsletterSender::class)->ensureRunning());

        $command = app(SendNewsletterBatchCommand::class);
        $command->setLaravel($this->app);
        $exit = $command->run(new ArrayInput(['--once' => true]), new BufferedOutput);
        $this->assertSame(0, $exit);

        Mail::assertSentCount(2);
        $this->assertSame(0, $newsletter->queuedDeliveries()->count());
        $this->assertSame(2, $newsletter->fresh()->sent_count);
        $this->assertFalse(app(NewsletterSender::class)->runnerIsAlive());
    }

    public function test_stopping_a_batch_returns_queued_people_to_the_audience(): void
    {
        Mail::fake();

        $users = User::factory()->count(2)->create();
        $newsletter = Newsletter::query()->create(Newsletter::defaultAttributes());
        app(NewsletterSender::class)->queueNextBatch($newsletter, 2, true);

        $this->assertSame(2, app(NewsletterSender::class)->cancelQueued($newsletter->fresh()));
        $this->assertSame(0, $newsletter->queuedDeliveries()->count());
        $this->assertSame(Newsletter::STATUS_DRAFT, $newsletter->fresh()->status);
        $this->assertSame(2, app(NewsletterAudience::class)->waitingCount($newsletter->fresh()));
        $this->assertNotNull($users->first());
        Mail::assertNothingSent();
    }

    public function test_stopping_while_a_batch_is_sending_stops_before_the_next_email(): void
    {
        Config::set('newsletter.hourly_limit', 10);
        $users = User::factory()->count(3)->create();
        $newsletter = Newsletter::query()->create(Newsletter::defaultAttributes());
        app(NewsletterSender::class)->queueNextBatch($newsletter, 3, true, false);

        // The admin presses "Stop this batch" while the first email is going out.
        $sentTo = [];
        Event::listen(MessageSending::class, function (MessageSending $event) use (&$sentTo, $newsletter): void {
            $sentTo[] = $event->message->getTo()[0]->getAddress();
            if (count($sentTo) === 1) {
                app(NewsletterSender::class)->cancelQueued($newsletter->fresh());
            }
        });

        $this->assertSame(1, app(NewsletterSender::class)->drain(10, true));

        $first = strtolower((string) $users->sortBy('id')->first()->email);
        $this->assertSame([$first], $sentTo, 'only the email already going out was sent');
        // That one is recorded, so the next batch does not mail them again.
        $this->assertDatabaseHas('newsletter_deliveries', ['email' => $first, 'status' => NewsletterDelivery::STATUS_SENT]);
        $this->assertSame(0, $newsletter->queuedDeliveries()->count());
        $this->assertSame(2, app(NewsletterAudience::class)->waitingCount($newsletter->fresh()));

        // A batch started after the stop goes out as usual, to the other two only.
        app(NewsletterSender::class)->queueNextBatch($newsletter->fresh(), 10, true, false);
        $this->assertSame(2, app(NewsletterSender::class)->drain(10, true));
        $this->assertCount(3, $sentTo);
        $this->assertCount(3, array_unique($sentTo));
    }

    public function test_a_second_sender_finds_the_queue_taken_and_no_email_goes_out_twice(): void
    {
        Config::set('newsletter.hourly_limit', 10);
        User::factory()->count(3)->create();
        $newsletter = Newsletter::query()->create(Newsletter::defaultAttributes());
        app(NewsletterSender::class)->queueNextBatch($newsletter, 3, true, false);

        // While the admin's send is on its first email, the background sender runs too.
        $sentTo = [];
        $started = false;
        $second = null;
        Event::listen(MessageSending::class, function (MessageSending $event) use (&$sentTo, &$started, &$second): void {
            $sentTo[] = $event->message->getTo()[0]->getAddress();
            if (! $started) {
                $started = true;
                $second = app(NewsletterSender::class)->drain(10, true);
            }
        });

        $this->assertSame(3, app(NewsletterSender::class)->drain(10, true));
        $this->assertSame(0, $second);
        $this->assertCount(3, $sentTo);
        $this->assertCount(3, array_unique($sentTo));
        $this->assertSame(3, $newsletter->fresh()->sent_count);
    }

    public function test_an_email_another_sender_has_claimed_is_left_to_it(): void
    {
        Mail::fake();
        $member = User::factory()->create(['email' => 'claimed@example.com']);
        $newsletter = Newsletter::query()->create(Newsletter::defaultAttributes());
        NewsletterDelivery::query()->create([
            'newsletter_id' => $newsletter->id,
            'user_id' => $member->id,
            'email' => 'claimed@example.com',
            'locale' => 'en',
            'is_test' => false,
            'status' => NewsletterDelivery::STATUS_SENDING,
        ]);

        $this->assertSame(0, app(NewsletterSender::class)->drain(10, false));
        Mail::assertNothingSent();
        $this->assertNotContains('claimed@example.com', array_column(app(NewsletterAudience::class)->pending($newsletter, 10), 'email'));
    }

    public function test_sending_a_newsletter_leaves_another_newsletters_queue_alone(): void
    {
        Mail::fake();
        $earlier = Newsletter::query()->create(Newsletter::defaultAttributes());
        $member = User::factory()->create(['email' => 'left-over@example.com']);
        $leftOver = NewsletterDelivery::query()->create([
            'newsletter_id' => $earlier->id,
            'user_id' => $member->id,
            'email' => 'left-over@example.com',
            'locale' => 'en',
            'is_test' => false,
            'status' => NewsletterDelivery::STATUS_QUEUED,
        ]);
        User::factory()->create(['email' => 'reader@example.com']);
        $newsletter = Newsletter::query()->create(array_merge(Newsletter::defaultAttributes(), ['name' => 'Second']));

        $result = app(NewsletterSender::class)->sendNow($newsletter, 10, true);

        $this->assertSame(2, $result['sent']);
        $this->assertSame(NewsletterDelivery::STATUS_QUEUED, $leftOver->fresh()->status);
        $this->assertSame(2, $newsletter->deliveries()->where('status', NewsletterDelivery::STATUS_SENT)->count());
        $this->assertSame(0, $earlier->deliveries()->where('status', NewsletterDelivery::STATUS_SENT)->count());
    }

    public function test_with_skipping_turned_off_each_batch_moves_on_to_new_people(): void
    {
        $users = User::factory()->count(4)->create();
        $emails = $users->sortBy('id')->pluck('email')->map(fn ($email) => strtolower((string) $email))->values()->all();
        $newsletter = Newsletter::query()->create(Newsletter::defaultAttributes());
        $sender = app(NewsletterSender::class);

        Mail::fake();
        $sender->sendNow($newsletter->fresh(), 10, true);
        Mail::assertSentCount(4);

        // Sent again to everyone, in batches of two: nobody gets it twice in this round.
        $this->travel(5)->minutes();
        $newsletter->update(['exclude_already_sent' => false]);
        $batches = [];
        foreach ([1, 2, 3] as $batch) {
            $this->travel(1)->minutes();
            Mail::fake();
            $sender->sendNow($newsletter->fresh(), 2, true);
            $batches[] = Mail::sent(NewsletterMail::class)->map(fn (NewsletterMail $mail): string => $mail->to[0]['address'])->values()->all();
        }

        $this->assertSame([array_slice($emails, 0, 2), array_slice($emails, 2, 2), []], $batches);
        $this->assertSame(0, app(NewsletterAudience::class)->waitingCount($newsletter->fresh()));
    }

    public function test_accounts_blocked_or_deleted_after_queueing_are_not_emailed(): void
    {
        Mail::fake();
        User::factory()->create(['email' => 'keep@example.com']);
        $blocked = User::factory()->create(['email' => 'blocked-later@example.com']);
        $deleted = User::factory()->create(['email' => 'deleted-later@example.com']);
        $newsletter = Newsletter::query()->create(Newsletter::defaultAttributes());
        app(NewsletterSender::class)->queueNextBatch($newsletter, 10, true, false);

        app(BlockedUserService::class)->block($blocked, 'Abuse');
        $deleted->delete();

        $this->assertSame(1, app(NewsletterSender::class)->drain(10, true));
        Mail::assertSent(NewsletterMail::class, fn (NewsletterMail $mail): bool => $mail->hasTo('keep@example.com'));
        Mail::assertSentCount(1);
        $this->assertDatabaseHas('newsletter_deliveries', [
            'email' => 'blocked-later@example.com',
            'status' => NewsletterDelivery::STATUS_FAILED,
            'error' => 'This account was blocked before the message was sent.',
        ]);
        $this->assertDatabaseHas('newsletter_deliveries', [
            'email' => 'deleted-later@example.com',
            'status' => NewsletterDelivery::STATUS_FAILED,
            'error' => 'This account was deleted before the message was sent.',
        ]);
    }

    public function test_people_left_out_by_hand_never_receive_it_whatever_the_audience(): void
    {
        Mail::fake();
        User::factory()->create(['email' => 'stays@example.com']);
        User::factory()->create(['email' => 'Left.Out@Example.com']);
        $everyone = Newsletter::query()->create(array_merge(Newsletter::defaultAttributes(), [
            'audience' => Newsletter::AUDIENCE_ALL,
            'excluded_emails' => "left.out@example.com\nnobody@example.com",
        ]));
        $this->assertNotContains('left.out@example.com', $this->audienceEmails($everyone), 'Matched whatever the capitals.');
        $this->assertContains('stays@example.com', $this->audienceEmails($everyone));
        $this->assertSame(count($this->audienceEmails($everyone)), app(NewsletterAudience::class)->count($everyone));

        $custom = Newsletter::query()->create(array_merge(Newsletter::defaultAttributes(), [
            'name' => 'Typed list',
            'audience' => Newsletter::AUDIENCE_CUSTOM,
            'custom_emails' => "stays@example.com\nleft.out@example.com",
            'excluded_emails' => 'left.out@example.com',
        ]));
        $this->assertSame(['stays@example.com'], $this->audienceEmails($custom), 'Even when typed in the list itself.');

        // Left out after the batch was queued: not sent either.
        $later = Newsletter::query()->create(array_merge(Newsletter::defaultAttributes(), [
            'name' => 'Left out later',
            'audience' => Newsletter::AUDIENCE_ALL,
        ]));
        app(NewsletterSender::class)->queueNextBatch($later, 10, true, false);
        $later->forceFill(['excluded_emails' => 'left.out@example.com'])->save();
        app(NewsletterSender::class)->drain(10, true);
        Mail::assertNotSent(NewsletterMail::class, fn (NewsletterMail $mail): bool => $mail->hasTo('left.out@example.com'));
        $this->assertDatabaseHas('newsletter_deliveries', [
            'newsletter_id' => $later->id,
            'email' => 'left.out@example.com',
            'status' => NewsletterDelivery::STATUS_FAILED,
            'error' => 'Left out of this newsletter by hand.',
        ]);
    }

    public function test_phone_sign_in_addresses_are_never_emailed(): void
    {
        Mail::fake();
        $phone = User::factory()->create(['email' => 'phone+abc@users.listen.local']);
        User::factory()->create(['email' => 'real@example.com']);
        $newsletter = Newsletter::query()->create(array_merge(Newsletter::defaultAttributes(), [
            'skip_phone_accounts' => false,
        ]));

        $this->assertSame(['real@example.com'], $this->audienceEmails($newsletter));

        // One queued earlier is not sent either.
        NewsletterDelivery::query()->create([
            'newsletter_id' => $newsletter->id,
            'user_id' => $phone->id,
            'email' => 'phone+abc@users.listen.local',
            'locale' => 'en',
            'is_test' => false,
            'status' => NewsletterDelivery::STATUS_QUEUED,
        ]);
        $this->assertSame(0, app(NewsletterSender::class)->drain(10, false));
        Mail::assertNothingSent();
        $this->assertDatabaseHas('newsletter_deliveries', [
            'email' => 'phone+abc@users.listen.local',
            'status' => NewsletterDelivery::STATUS_FAILED,
        ]);
    }

    /**
     * @return list<string>
     */
    private function audienceEmails(Newsletter $newsletter): array
    {
        $emails = [];
        app(NewsletterAudience::class)->each($newsletter, function (array $recipient) use (&$emails): void {
            $emails[] = $recipient['email'];
        });
        sort($emails);

        return $emails;
    }
}
