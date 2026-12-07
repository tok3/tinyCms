<?php

namespace Tests\Feature;

use App\Filament\Resources\Admin\NewsletterSubscriberResource\Pages\ListNewsletterSubscribers;
use App\Mail\ConfirmSubscription;
use App\Models\Subscriber;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Illuminate\Foundation\Testing\TestCase;
use Tests\CreatesApplication;

class NewsletterSubscriptionTest extends TestCase
{
    use CreatesApplication;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');

        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug');
            $table->softDeletes();
        });
        Schema::create('codes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('type');
        });

        Schema::create('company_user', function (Blueprint $table) {
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('user_id');
        });

        DB::table('companies')->insert(['id' => 1, 'name' => 'AKB', 'slug' => 'camindu-gmbh']);

        (require database_path('migrations/2024_03_12_101827_create_navigation_items.php'))->up();

        $migration = require database_path('migrations/2026_12_06_000001_restore_newsletter_subscribers_table.php');
        $migration->up();
        (require database_path('migrations/2026_12_07_000001_add_salutation_to_subscribers_table.php'))->up();
    }

    public function test_signup_requires_deliberate_confirmation_and_deduplicates_addresses(): void
    {
        $this->withoutExceptionHandling();
        Mail::fake();
        $this->get('/subscribe/camindu-gmbh')->assertOk()
            ->assertSee('newsletter-website')
            ->assertSee('Anrede (optional)')
            ->assertSee('Ich möchte den Newsletter von Aktion Barrierefrei per E-Mail erhalten.')
            ->assertSee('<a href="'.url('/privacy').'">Datenschutzerklärung</a>', false)
            ->assertSee('name="privacy" value="1" required', false)
            ->assertDontSee(url('/datenschutzerklaerung'), false)
            ->assertSee('<nav class="navbar', false)
            ->assertSee('<footer id="footer"', false)
            ->assertDontSee('navigator.geolocation', false);
        $this->withExceptionHandling()->post('/store-geolocation')->assertStatus(405);

        $signup = ['email' => 'Newsletter@permanent-provider.de', 'privacy' => '1', 'salutation' => 'Neutral', 'company_id' => 999];
        $this->post('/subscribe/1', $signup)->assertSessionHas('info');
        $this->post('/subscribe/1', $signup)->assertSessionHas('info');

        $subscriber = Subscriber::sole();
        $this->assertSame(1, (int) $subscriber->company_id);
        $this->assertNull($subscriber->activated_at);
        $this->assertSame('Neutral', $subscriber->salutation);
        Mail::assertSent(ConfirmSubscription::class, 1);
        $mail = new ConfirmSubscription($subscriber);
        $mail->assertSeeInHtml('Anmeldung Bestätigen');

        $url = route('subscribe.confirm', [1, $subscriber->activation_code]);
        $this->get($url)->assertOk()->assertSee('Anmeldung bestätigen')
            ->assertSee('<nav class="navbar', false)
            ->assertDontSee('navigator.geolocation', false)
            ->assertDontSee('trackPageView', false)
            ->assertDontSee('googletagmanager.com', false);
        $this->assertNull($subscriber->fresh()->activated_at);

        $this->post($url)->assertSessionHas('success');
        $this->assertNotNull($subscriber->fresh()->activated_at);
        $this->assertNull($subscriber->fresh()->activation_code);
        $this->post($url)->assertSessionHas('error');
        $this->post('/subscribe/1', $signup)->assertSessionHas('info');
        Mail::assertSent(ConfirmSubscription::class, 1);
    }

    public function test_honeypot_disposable_email_and_missing_consent_cannot_register(): void
    {
        Mail::fake();
        $signup = ['email' => 'newsletter@10minutes.email', 'privacy' => '1'];

        $this->withoutExceptionHandling();
        $this->post('/subscribe/1', $signup + ['website' => 'bot'])->assertSessionHas('info');
        $this->withExceptionHandling();
        $this->from('/subscribe/1')->post('/subscribe/1', $signup)->assertSessionHasErrors('email');
        $this->from('/subscribe/1')->post('/subscribe/1', ['email' => 'newsletter@permanent-provider.de'])
            ->assertSessionHasErrors([
                'privacy' => 'Bitte bestätige, dass du den Newsletter von Aktion Barrierefrei per E-Mail erhalten möchtest.',
            ]);

        $this->assertDatabaseCount('subscribers', 0);
        Mail::assertNothingSent();
    }

    public function test_only_admins_can_open_the_list_and_export_confirmed_subscribers(): void
    {
        $url = '/admin/newsletter';
        $this->get($url)->assertRedirect();
        $this->actingAs($this->user(false))->get($url)->assertForbidden();

        $confirmed = Subscriber::create([
            'company_id' => 1,
            'email' => 'confirmed@permanent-provider.de',
            'first_name' => '=formula',
            'unsubscribe_token' => 'confirmed-token',
            'activated_at' => now(),
        ]);
        $pending = Subscriber::create(['company_id' => 1, 'email' => 'pending@permanent-provider.de', 'unsubscribe_token' => 'pending-token']);

        $this->actingAs($this->user(true))->get($url)->assertOk()
            ->assertSee($confirmed->email)->assertSee($pending->email);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(ListNewsletterSubscribers::class)
            ->call('exportCsv')
            ->assertFileDownloaded('newsletter-abonnenten.csv');

        ob_start();
        (new ListNewsletterSubscribers())->exportCsv()->sendContent();
        $csv = ob_get_clean();
        $this->assertStringContainsString($confirmed->email, $csv);
        $this->assertStringContainsString('unsubscribe_url', $csv);
        $this->assertStringContainsString(route('subscribe.delete', ['token' => $confirmed->unsubscribe_token]), $csv);
        $this->assertStringContainsString("'=formula", $csv);
        $this->assertStringNotContainsString($pending->email, $csv);

        Livewire::test(ListNewsletterSubscribers::class)
            ->callTableAction('delete', $confirmed);
        $this->assertModelMissing($confirmed);
    }

    public function test_unsubscribe_requires_an_explicit_post(): void
    {
        $subscriber = Subscriber::create([
            'company_id' => 1,
            'email' => 'unsubscribe@permanent-provider.de',
            'unsubscribe_token' => 'unsubscribe-test-token',
            'activated_at' => now(),
        ]);
        $url = route('subscribe.delete', ['token' => $subscriber->unsubscribe_token]);

        $this->get($url)->assertOk()->assertSee('Abmeldung bestätigen');
        $this->assertModelExists($subscriber);
        $this->post($url)->assertRedirect(route('subscribe.show', 1))
            ->assertSessionHas('unsubscribe_success', true);
        $this->assertModelMissing($subscriber);
    }

    private function user(bool $admin): User
    {
        return (new User())->forceFill([
            'id' => 1,
            'name' => 'Test',
            'email' => 'user@permanent-provider.de',
            'email_verified_at' => now(),
            'is_admin' => $admin,
        ]);
    }
}
