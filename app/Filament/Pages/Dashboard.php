<?php

namespace App\Filament\Pages;

use App\Services\Analytics\BusinessReportPdf;
use App\Services\Analytics\BusinessStatsExporter;
use App\Services\Analytics\BusinessStatsService;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class Dashboard extends BaseDashboard
{
    use HasFiltersForm;

    public function filtersForm(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()
                ->schema([
                    Select::make('months')
                        ->label('Period for trends and cohorts')
                        ->options(collect(BusinessStatsService::PERIODS)
                            ->mapWithKeys(fn (int $m) => [$m => "Last {$m} months"])
                            ->all())
                        ->default(BusinessStatsService::DEFAULT_MONTHS)
                        ->selectablePlaceholder(false),
                ])
                ->columns(3),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('downloadInvestorReport')
                ->label('Investor report (PDF)')
                ->icon('heroicon-o-document-chart-bar')
                ->action(fn () => $this->downloadInvestorReport()),
            Action::make('downloadReport')
                ->label('Raw data (Excel)')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->action(fn () => $this->downloadReport()),
            Action::make('refreshStats')
                ->label('Refresh numbers')
                ->icon('heroicon-o-arrow-path')
                ->color('gray')
                ->action(function () {
                    app(BusinessStatsService::class)->forget();
                    Notification::make()->title('Statistics refreshed')->success()->send();

                    return redirect(static::getUrl());
                }),
        ];
    }

    /**
     * A report is only made from figures that could all be worked out: one with a
     * part missing would show that part as nothing, which is a wrong number.
     */
    private function complete(array $snapshot): bool
    {
        $missing = array_keys($snapshot['errors'] ?? []);
        if ($missing === []) {
            return true;
        }
        Notification::make()
            ->title('The report was not made')
            ->body('These parts could not be worked out just now: '.implode(', ', array_map(fn (string $part): string => str_replace('_', ' ', $part), $missing)).'. A report with a part missing would be wrong. Try again in a minute.')
            ->danger()
            ->persistent()
            ->send();

        return false;
    }

    public function downloadInvestorReport(): ?StreamedResponse
    {
        $months = BusinessStatsService::normalizeMonths($this->filters['months'] ?? null);
        $snapshot = app(BusinessStatsService::class)->snapshot($months, fresh: true);
        if (! $this->complete($snapshot)) {
            return null;
        }
        $pdf = app(BusinessReportPdf::class)->render($snapshot);

        $filename = sprintf('listen-studio-business-report-%s.pdf', now()->format('Y-m-d'));

        return response()->streamDownload(fn () => print ($pdf), $filename, ['Content-Type' => 'application/pdf']);
    }

    public function downloadReport(): ?BinaryFileResponse
    {
        $months = BusinessStatsService::normalizeMonths($this->filters['months'] ?? null);
        $snapshot = app(BusinessStatsService::class)->snapshot($months, fresh: true);
        if (! $this->complete($snapshot)) {
            return null;
        }

        $path = tempnam(sys_get_temp_dir(), 'business-report-');
        app(BusinessStatsExporter::class)->toXlsx($snapshot, $path);

        $filename = sprintf('%s-business-report-%s.xlsx', str(config('app.name', 'listen'))->slug(), now()->format('Y-m-d-His'));

        return response()->download($path, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend();
    }
}
