<?php

namespace App\Filament\Pages;

use App\Support\Mail\NeverEmail;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

/**
 * The addresses the site never writes to (App\Support\Mail\NeverEmail): one on each line, or a
 * whole domain written "@example.com". The
 * owner adds an address when its owner reported one of the site's emails as spam (the mailbox
 * provider's warning names it in its report) or asked never to be written to again.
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

    public string $addresses = '';

    public function mount(): void
    {
        $this->addresses = implode("\n", NeverEmail::all());
    }

    public function count(): int
    {
        return count(NeverEmail::all());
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
