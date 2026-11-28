<?php

namespace Tests\Feature\Accounting;

use App\Filament\Pages\ImportBankPayments;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BankPaymentRemainderPrivacyTest extends TestCase
{
    public function test_confirmation_requires_an_admin(): void
    {
        $this->postJson(route('filament.admin.pages.import-bank-payments.confirm'))->assertUnauthorized();
        $this->actingAs($this->user(1, false))
            ->postJson(route('filament.admin.pages.import-bank-payments.confirm'))->assertForbidden();
    }

    public function test_remainder_preserves_original_csv_and_is_private_to_the_exporting_admin(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Schema::create('companies', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->softDeletes();
        });
        $input = <<<'CSV'
Buchungstag;Auftraggeber;Betrag;Verwendungszweck
28.11.2026;"Müller; Test";"17,50 EUR";"SYNTHETISCH"
27.11.2026;Entfernen;"8,00 EUR";"SYNTHETISCH"
26.11.2026;Belastung;"-15,00 EUR";"SYNTHETISCH"
CSV;
        $disk = Storage::disk('local');
        $disk->put('temp/synthetic.csv', $input);
        $parsed = (new ReflectionMethod(ImportBankPayments::class, 'processCsv'))
            ->invoke(new ImportBankPayments, $disk->path('temp/synthetic.csv'));
        $this->assertCount(2, $parsed['matches']);
        $this->assertSame(17.5, $parsed['matches'][0]['betrag_float']);

        $owner = $this->user(11, true);
        $this->actingAs($owner)->withSession([
            'uploaded_csv_path' => 'temp/synthetic.csv',
            'payment_matches' => $parsed['matches'],
            'original_csv_records' => $parsed['original_records'],
        ])->post(route('filament.admin.pages.import-bank-payments.confirm'), ['remove' => ['2']])
            ->assertRedirect(route('filament.admin.pages.import-bank-payments'))
            ->assertSessionMissing('original_csv_records');

        $privateFiles = Storage::disk('local')->files('bank-payment-remainders');
        $this->assertCount(1, $privateFiles);
        $this->assertSame([], Storage::disk('local')->allFiles('public'));
        $this->assertSame([], Storage::disk('public')->allFiles());
        Storage::disk('local')->assertMissing('temp/synthetic.csv');
        $csv = Storage::disk('local')->get($privateFiles[0]);
        $this->assertSame("Buchungstag;Auftraggeber;Betrag;Verwendungszweck\n28.11.2026;\"Müller; Test\";\"17,50 EUR\";SYNTHETISCH\n", $csv);
        $token = pathinfo($privateFiles[0], PATHINFO_FILENAME);
        $url = route('filament.admin.pages.import-bank-payments.download', ['token' => $token]);
        $this->actingAs($this->user(12, true))->getJson($url)->assertNotFound();
        $this->actingAs($this->user(13, false))->getJson($url)->assertForbidden();
        $this->app['auth']->guard()->forgetUser();
        $this->getJson($url)->assertUnauthorized();
        $this->actingAs($owner)->call('HEAD', $url)->assertStatus(405);
        $response = $this->get($url)->assertOk();
        $this->assertStringContainsString('attachment;', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame($csv, $response->baseResponse->getFile()->getContent());
        $this->getJson($url)->assertNotFound();
        ob_start();
        try {
            $response->baseResponse->sendContent();
        } finally {
            $sent = ob_get_clean();
        }
        $this->assertSame($csv, $sent);
        $disk->assertMissing($privateFiles[0]);
    }

    private function user(int $id, bool $admin): User
    {
        return (new User)->forceFill(['id' => $id, 'is_admin' => $admin]);
    }
}
