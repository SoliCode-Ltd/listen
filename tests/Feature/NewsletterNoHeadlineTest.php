<?php

namespace Tests\Feature;

use App\Filament\Resources\NewsletterResource\Pages\EditNewsletter;
use App\Models\Newsletter;
use App\Models\User;
use App\Services\Newsletter\NewsletterRenderer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A newsletter's headline is optional: the admin can empty it, and the email then opens on its
 * greeting with no large line above it. The subject stays required.
 */
class NewsletterNoHeadlineTest extends TestCase
{
    use RefreshDatabase;

    private function newsletter(array $attributes = []): Newsletter
    {
        return Newsletter::query()->create(array_merge(Newsletter::defaultAttributes(), [
            'language' => Newsletter::LANGUAGE_BOTH,
            'headline_en' => 'A headline',
            'headline_ar' => 'عنوان',
            'body_en' => 'The body.',
            'body_ar' => 'النص.',
        ], $attributes));
    }

    public function test_the_headline_can_be_emptied_in_the_admin_in_both_languages(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $newsletter = $this->newsletter();

        Livewire::actingAs($admin)
            ->test(EditNewsletter::class, ['record' => $newsletter->getKey()])
            ->fillForm(['headline_en' => '', 'headline_ar' => ''])
            ->call('save')
            ->assertHasNoFormErrors();

        $newsletter->refresh();
        $this->assertSame('', (string) $newsletter->headline_en);
        $this->assertSame('', (string) $newsletter->headline_ar);
    }

    public function test_one_language_can_keep_its_headline_while_the_other_has_none(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $newsletter = $this->newsletter();

        Livewire::actingAs($admin)
            ->test(EditNewsletter::class, ['record' => $newsletter->getKey()])
            ->fillForm(['headline_en' => ''])
            ->call('save')
            ->assertHasNoFormErrors();

        $newsletter->refresh();
        $this->assertSame('', (string) $newsletter->headline_en);
        $this->assertSame('عنوان', (string) $newsletter->headline_ar);
    }

    public function test_the_subject_is_still_required(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $newsletter = $this->newsletter();

        Livewire::actingAs($admin)
            ->test(EditNewsletter::class, ['record' => $newsletter->getKey()])
            ->fillForm(['subject_en' => ''])
            ->call('save')
            ->assertHasFormErrors(['subject_en' => 'required']);
    }

    public function test_an_email_with_no_headline_opens_on_its_greeting(): void
    {
        $renderer = app(NewsletterRenderer::class);
        $with = $this->newsletter(['language' => 'en']);
        $without = $this->newsletter(['language' => 'en', 'headline_en' => null]);

        $html = $renderer->html($with, 'en', ['preview' => true, 'name_en' => 'Sara'], true);
        $this->assertSame(1, substr_count($html, '<h1 '));
        $this->assertStringContainsString('A headline', $html);

        $html = $renderer->html($without, 'en', ['preview' => true, 'name_en' => 'Sara'], true);
        $this->assertSame(0, substr_count($html, '<h1'));
        $this->assertStringContainsString('Hi Sara,', $html);
        $this->assertStringContainsString('The body.', $html);

        $text = $renderer->text($without, 'en', ['preview' => true, 'name_en' => 'Sara'], true);
        $this->assertStringStartsWith('Hi Sara,', $text);
    }
}
