<?php

namespace App\Filament\Pages;

use App\Models\NeverEmailEntry;
use App\Support\Mail\AutomaticNeverEmail;
use App\Support\Mail\NeverEmail;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

/**
 * The addresses the site never writes to (App\Support\Mail\NeverEmail): one on each line, or a
 * whole domain written "@example.com". The
 * owner adds an address when its owner reported one of the site's emails as spam (the mailbox
 * provider's warning names it in its report) or asked never to be written to again.
 *
 * Under it, the addresses the site stopped writing to by itself, from Amazon's notices
 * (App\Support\Mail\AutomaticNeverEmail): an email came back for good, or was reported as spam.
 * The owner can let one of those be emailed again.
 */
class NeverEmailList extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-hand-raised';

    protected static string|\UnitEnum|null $navigationGroup = 'Emails';

    protected static ?string $navigationLabel = 'Never email';

    protected static ?string $title = 'Never email';

    protected static ?string $slug = 'never-email';

    protected static ?int $navigationSort = 6;

    protected string $view = 'filament.pages.never-email';

    /** How many of the site's own entries the page lists, newest first. */
    public const SHOWN = 50;

    public string $addresses = '';

    public function mount(): void
    {
        $this->addresses = implode("\n", NeverEmail::all());
    }

    public function count(): int
    {
        return count(NeverEmail::all());
    }

    /** Whether the site keeps its own list yet (its migration has run). */
    public function automaticReady(): bool
    {
        return AutomaticNeverEmail::ready();
    }

    /**
     * The newest addresses the site stopped writing to by itself.
     *
     * @return list<NeverEmailEntry>
     */
    public function automatic(): array
    {
        return AutomaticNeverEmail::newest(self::SHOWN);
    }

    public function automaticCount(): int
    {
        return AutomaticNeverEmail::count();
    }

    public function automaticAllowed(): int
    {
        return AutomaticNeverEmail::allowedCount();
    }

    public function automaticReason(NeverEmailEntry $entry): string
    {
        return AutomaticNeverEmail::reason($entry);
    }

    /** Lets one address the site held by itself be emailed again. */
    public function allowAgain(int $id): void
    {
        if (! AutomaticNeverEmail::allowAgain($id)) {
            Notification::make()->title('Nothing changed')->body('That address is no longer held.')->warning()->send();

            return;
        }

        Notification::make()
            ->title('It can be emailed again')
            ->body('The site writes to this address again. Amazon keeps its own list too: if it took the address onto its suppression list, remove it there as well (Amazon SES → Suppression list), or the next email comes straight back and the address is held again.')
            ->success()
            ->persistent()
            ->send();
    }

    public function save(): void
    {
        $this->resetErrorBag();
        if (! NeverEmail::fits(NeverEmail::parse($this->addresses))) {
            // Nothing is saved: the list on the server stays as it was.
            $this->addError('addresses', 'The list holds '.NeverEmail::MOST.' lines at most. Nothing was saved.');

            return;
        }

        $typed = count(array_filter(preg_split('/[\s,;]+/', $this->addresses) ?: [], fn ($part) => trim((string) $part) !== ''));
        $kept = NeverEmail::save($this->addresses);
        $this->addresses = implode("\n", NeverEmail::all());

        Notification::make()
            ->title($kept === 1 ? 'Saved: 1 line on the list.' : "Saved: {$kept} lines on the list.")
            ->body($typed > $kept ? 'Some of what you typed was left out: not an email address or an @domain, or typed twice.' : null)
            ->success()
            ->send();
    }
}
