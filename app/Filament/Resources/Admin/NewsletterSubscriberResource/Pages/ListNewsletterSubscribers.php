<?php

namespace App\Filament\Resources\Admin\NewsletterSubscriberResource\Pages;

use App\Filament\Resources\Admin\NewsletterSubscriberResource;
use App\Models\Subscriber;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ListNewsletterSubscribers extends ListRecords
{
    protected static string $resource = NewsletterSubscriberResource::class;

    protected function authorizeAccess(): void
    {
        abort_unless(NewsletterSubscriberResource::canViewAny(), 403);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('exportCsv')
                ->label('Bestätigte als CSV exportieren')
                ->action(fn (): StreamedResponse => $this->exportCsv()),
        ];
    }

    public function exportCsv(): StreamedResponse
    {
        abort_unless(NewsletterSubscriberResource::canViewAny(), 403);

        return response()->streamDownload(function (): void {
            $output = fopen('php://output', 'w');
            fputcsv($output, ['email', 'salutation', 'first_name', 'last_name', 'company', 'subscribed_at', 'confirmed_at', 'unsubscribe_url'], ',', '"', '');

            $subscribers = Subscriber::query()
                ->whereNotNull('activated_at')
                ->with('company:id,name')
                ->lazyById();

            foreach ($subscribers as $subscriber) {
                fputcsv($output, array_map($this->csvCell(...), [
                    $subscriber->email,
                    $subscriber->salutation,
                    $subscriber->first_name,
                    $subscriber->last_name,
                    $subscriber->company?->name,
                    $subscriber->created_at?->toIso8601String(),
                    $subscriber->activated_at->toIso8601String(),
                    route('subscribe.delete', ['token' => $subscriber->unsubscribe_token]),
                ]), ',', '"', '');
            }

            fclose($output);
        }, 'newsletter-abonnenten.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    private function csvCell(?string $value): string
    {
        $value ??= '';

        return preg_match('/^(?:[\t\r\n]|\s*[=+@-])/u', $value) ? "'".$value : $value;
    }
}
