<?php

namespace Tests\Feature\InApp;

use App\Models\User;

/**
 * The iPhone app opens straight on the studio: the question it asked before a first voice, which
 * named the company behind the voices, was taken out at the owner's request (25 December 2026).
 * Nothing in the app names that company, and the question's old address leads to the studio.
 */
class IphoneAppNamesNoProviderTest extends InAppTestCase
{
    protected function appUserAgent(): string
    {
        return self::IPHONE_APP_UA;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPlansWithEverythingOpen();
    }

    private function memberNeverAsked(string $plan = 'studio_max'): User
    {
        $member = $this->memberOn($plan);
        $this->assertNull($member->fresh()->getAttribute('ai_consent_at'));

        return $member;
    }

    private function guestInApp(): static
    {
        app('auth')->logout();

        return $this->inApp();
    }

    public function test_every_tool_opens_at_once(): void
    {
        $member = $this->memberNeverAsked();

        foreach (['dashboard', 'dub.page', 'voice-agents.index', 'voice-agents.create'] as $route) {
            $this->inApp($member)->page($route)->assertOk();
        }
        // A request is judged on its own merits (an empty text here), never refused for want of an answer.
        foreach (['dashboard.generate', 'voice-cloning.store', 'voice-design.design'] as $route) {
            $response = $this->inApp($member)->postJson($this->localizedRoute($route), []);
            $this->assertNotSame(403, $response->getStatusCode(), $route);
            $this->assertArrayNotHasKey('consent_url', (array) $response->json(), $route);
        }
    }

    public function test_the_old_question_and_both_its_buttons_lead_to_the_studio(): void
    {
        $member = $this->memberNeverAsked();

        foreach (['ar', 'en'] as $locale) {
            foreach ([
                $this->inApp($member, $locale)->page('app.consent'),
                $this->inApp($member, $locale)->post($this->localizedRoute('app.consent')),
                $this->inApp($member, $locale)->post($this->localizedRoute('app.consent.withdraw')),
            ] as $response) {
                $response->assertRedirect();
                $this->assertSame('/'.$locale.'/dashboard', parse_url((string) $response->headers->get('Location'), PHP_URL_PATH));
            }
        }
        // In a browser too, and a visitor signs in first.
        $this->assertStringContainsString('/dashboard', (string) $this->as($member, 'en', self::BROWSER_UA)->page('app.consent')->assertRedirect()->headers->get('Location'));
        $this->assertStringContainsString('/login', (string) $this->guestInApp()->page('app.consent')->assertRedirect()->headers->get('Location'));
    }

    public function test_no_page_of_the_app_names_the_company_behind_the_voices(): void
    {
        $member = $this->memberNeverAsked();

        foreach (['dashboard', 'voice-agents.index', 'samples', 'contact', 'app.plan', 'legal.terms', 'legal.privacy'] as $route) {
            foreach (['en', 'ar'] as $locale) {
                $text = $this->visibleText($this->inApp($member, $locale)->page($route)->assertOk()->getContent());
                $this->assertStringNotContainsStringIgnoringCase('gemini', $text, "$route ($locale)");
                $this->assertStringNotContainsStringIgnoringCase('google cloud', $text, "$route ($locale)");
            }
        }
        // The account page has no way back to the question.
        $this->assertStringNotContainsString('app/consent', (string) $this->inApp($member)->page('app.plan')->getContent());
    }
}
