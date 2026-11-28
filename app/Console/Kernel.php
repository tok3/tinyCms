<?php

namespace App\Console;

use App\Filament\Pages\ImportBankPayments;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Storage;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {

        $schedule->command('email-blocklist:update')
            ->dailyAt('03:15')
            ->timezone('Europe/Berlin')
            ->withoutOverlapping();

        $schedule->command('contracts:process-lifecycle')
            ->dailyAt('07:30')
            ->timezone('Europe/Berlin')
            ->withoutOverlapping();

        $schedule->command('app:generate-recurring-invoices')
            ->twiceDaily(8, 20)
            ->timezone('Europe/Berlin')
            ->withoutOverlapping();

        $schedule->command('sepa:mail-due')->dailyAt('06:00')->timezone('Europe/Berlin');

        $schedule->call(function (): void {
            $disk = Storage::disk('local');
            $cutoff = now()->subDay()->timestamp;
            foreach ($disk->files(ImportBankPayments::REMAINDER_DIRECTORY) as $file) {
                if ($disk->lastModified($file) < $cutoff) {
                    $disk->delete($file);
                }
            }
        })->name('bank-payment-remainders:cleanup')->daily();

        $schedule->command('determine:scan')->hourly();
        $schedule->command('backup:clean')->dailyAt('02:00')->timezone('Europe/Berlin');
        $schedule->command('backup:run')->dailyAt('02:30')->timezone('Europe/Berlin');
        $schedule->command('app:cleanup')
            ->dailyAt('09:30')
            ->timezone('Europe/Berlin')
            ->withoutOverlapping();
        $schedule->command('app:image-description')->everyThreeMinutes();
        // Keep the lock outside the cache: it is released even after a forced exit.
        // Bound wall-clock time as well as CPU time, including stuck native image code.
        $schedule->exec('/usr/bin/flock --nonblock --conflict-exit-code 0 '
            .escapeshellarg(storage_path('framework/process-images.lock'))
            .' /usr/bin/timeout --signal=TERM --kill-after=10s 300s '
            .escapeshellarg(PHP_BINARY).' '.escapeshellarg(base_path('artisan'))
            .' app:processImages')
            ->name('app:processImages')
            ->everyThreeMinutes();
        $schedule->command('crawl:process')->everyThreeMinutes();

        // Verify Reminder (Aktivierung)
        $schedule->command('followup:verify')
            ->weekdays() // Mo–Fr
            ->when(fn () => in_array(now()->dayOfWeek, [2, 3, 4])) // Di–Do
            ->dailyAt('09:30')
            ->timezone('Europe/Berlin')
            ->withoutOverlapping()
            ->sendOutputTo(storage_path('logs/followup.log'));

        // Followup Mail (Conversion)
        $schedule->command('followup:wcag')
            ->weekdays()
            ->when(fn () => in_array(now()->dayOfWeek, [2, 3, 4])) // Di–Do
            ->dailyAt('10:30')
            ->timezone('Europe/Berlin')
            ->withoutOverlapping()
            ->sendOutputTo(storage_path('logs/followup.log'));

    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
