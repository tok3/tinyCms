<?php

namespace Tests\Feature;

use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\MolliePaymentController;
use App\Models\Company;
use App\Models\Contract;
use App\Models\Product;
use App\Models\User;
use App\Services\TrialCompanySlugService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Mockery;
use Mollie\Laravel\Facades\Mollie;

class TrialCompanySlugTest extends \Illuminate\Foundation\Testing\TestCase
{
    use \Tests\CreatesApplication { createApplication as private createBaseApplication; }

    private string $databaseFile;
    private array $previousEnvironment = [];

    public function createApplication(): \Illuminate\Foundation\Application
    {
        if (is_file(__DIR__.'/../../bootstrap/cache/config.php')) {
            throw new \RuntimeException('Uncached configuration is required for the isolated test database.');
        }
        if (! class_exists('App\\Filament\\Pages\\_Dashboard', false)) {
            class_alias(\Filament\Pages\Dashboard::class, 'App\\Filament\\Pages\\_Dashboard');
        }
        $this->databaseFile = tempnam(sys_get_temp_dir(), 'trial-slug-');
        foreach (['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $this->databaseFile, 'DATABASE_URL' => ''] as $key => $value) {
            $this->previousEnvironment[$key] = [getenv($key), $_ENV[$key] ?? null, $_SERVER[$key] ?? null];
            putenv($key.'='.$value);
            $_ENV[$key] = $_SERVER[$key] = $value;
        }

        return $this->createBaseApplication();
    }

    protected function setUp(): void
    {
        parent::setUp();
        DB::unprepared('CREATE TABLE companies (id INTEGER PRIMARY KEY, name TEXT, slug TEXT, source TEXT, converted_at TEXT, ulid TEXT, agency_company_id INTEGER, billing_via_agency INTEGER DEFAULT 0, agency_discount_percent REAL, is_agency INTEGER DEFAULT 0, email TEXT, deleted_at TEXT, created_at TEXT, updated_at TEXT);
            CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, email TEXT, deleted_at TEXT, updated_at TEXT);
            CREATE TABLE company_user (company_id INTEGER, user_id INTEGER);
            CREATE TABLE products (id INTEGER PRIMARY KEY, name TEXT, description TEXT, invoice_text TEXT, price INTEGER, currency TEXT, lz INTEGER, trial_period_days INTEGER, payment_type TEXT, deleted_at TEXT);
            CREATE TABLE product_prices (id INTEGER PRIMARY KEY, product_id INTEGER, interval TEXT, price INTEGER, sort INTEGER);
            CREATE TABLE features (id INTEGER PRIMARY KEY, slug TEXT);
            CREATE TABLE product_feature (product_id INTEGER, feature_id INTEGER, value TEXT, created_at TEXT, updated_at TEXT);
            CREATE TABLE company_feature (company_id INTEGER, feature_id INTEGER, contract_id INTEGER, value TEXT, created_at TEXT, updated_at TEXT);
            CREATE TABLE contracts (id INTEGER PRIMARY KEY, contractable_type TEXT, contractable_id INTEGER, product_id INTEGER, product_name TEXT, product_description TEXT, invoice_text TEXT, interval TEXT, price INTEGER, subscription_id TEXT, subscription_start_date TEXT, duration INTEGER, data TEXT, order_date TEXT, start_date TEXT, end_date TEXT, status TEXT, notice_period_months INTEGER, renewal_period_months INTEGER, cancellation_is_goodwill INTEGER, deleted_at TEXT, created_at TEXT, updated_at TEXT);
            CREATE TABLE mollie_customers (id INTEGER PRIMARY KEY, model_id INTEGER, model_type TEXT, mollie_customer_id TEXT, created_at TEXT, updated_at TEXT);
            CREATE TABLE temporary_user_data (id INTEGER PRIMARY KEY, mollie_customer_id TEXT, user_data TEXT, company_data TEXT, created_at TEXT, updated_at TEXT);
            CREATE TABLE mollie_payments (id INTEGER PRIMARY KEY, payment_id TEXT, mode TEXT, amount_value TEXT, amount_currency TEXT, settlement_amount_value TEXT, settlement_amount_currency TEXT, description TEXT, method TEXT, status TEXT, created_at TEXT, updated_at TEXT, paid_at TEXT, due_date TEXT, customer_id TEXT, metadata TEXT, details TEXT, subscription_id TEXT);
            CREATE TABLE mollie_subscriptions (id INTEGER PRIMARY KEY, subscription_id TEXT, customer_id TEXT, amount_value TEXT, amount_currency TEXT, interval TEXT, status TEXT, start_date TEXT, next_payment_date TEXT, description TEXT, metadata TEXT, created_at TEXT, updated_at TEXT);');
        DB::statement('ALTER TABLE contracts ADD COLUMN auto_renew INTEGER');
        DB::table('companies')->insert(['id' => 1, 'name' => 'Trial-603', 'slug' => 'trial-603', 'source' => 'wcag_tool', 'ulid' => 'UNCHANGED-ULID', 'email' => 'test@local.test']);
        DB::table('users')->insert(['id' => 603, 'name' => 'Local User', 'email' => 'test@local.test']);
        DB::table('company_user')->insert(['company_id' => 1, 'user_id' => 603]);
        DB::table('products')->insert(['id' => 1, 'name' => 'Test', 'description' => 'Test', 'invoice_text' => 'Test', 'price' => 1200, 'currency' => 'EUR', 'lz' => 24, 'trial_period_days' => 0, 'payment_type' => 'recurrent']);
        DB::table('product_prices')->insert(['id' => 1, 'product_id' => 1, 'interval' => 'monthly', 'price' => 1200, 'sort' => 1]);
        // Company boot disables model events during tests. Restore them to test real contract hooks.
        Company::findOrFail(1);
        Model::setEventDispatcher(new Dispatcher(app()));
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        @unlink($this->databaseFile);
        foreach ($this->previousEnvironment as $key => [$process, $env, $server]) {
            $process === false ? putenv($key) : putenv($key.'='.$process);
            if ($env === null) unset($_ENV[$key]); else $_ENV[$key] = $env;
            if ($server === null) unset($_SERVER[$key]); else $_SERVER[$key] = $server;
        }
    }

    private function request(array $overrides = []): Request
    {
        $user = User::findOrFail(603);
        $this->actingAs($user);
        $request = Request::create('/checkout', 'POST', array_replace_recursive([
            'company_id' => 1, 'firstContract' => 1, 'rename_trial_slug' => 1,
            'company' => ['name' => 'Neue Firma GmbH', 'email' => 'test@local.test'],
            'user' => ['vorname' => 'Local', 'name' => 'User', 'email' => 'test@local.test'],
            'product_selection' => '1:monthly', 'coupon_code' => '',
        ], $overrides));
        $request->setUserResolver(fn () => $user);

        return $request;
    }

    private function createContract(?array $consent): Contract
    {
        DB::table('companies')->where('id', 1)->update(['name' => 'Neue Firma GmbH']);
        return (new MolliePaymentController())->createContract(
            Company::findOrFail(1), Product::findOrFail(1), false, now(),
            $consent ? ['trial_slug_rename' => $consent] : [], 'monthly'
        );
    }

    public function test_consent_is_optional_and_does_not_rename_before_contract_creation(): void
    {
        $service = app(TrialCompanySlugService::class);
        self::assertNull($service->requestedChange($this->request(['rename_trial_slug' => 0])));
        self::assertSame(['company_id' => 1, 'old_slug' => 'trial-603'], $service->requestedChange($this->request()));
        self::assertSame('trial-603', Company::find(1)->slug);
        $this->createContract(null);
        self::assertSame('trial-603', Company::find(1)->slug);
    }

    public function test_first_contract_renames_once_with_audit_and_preserves_id_and_ulid(): void
    {
        $consent = app(TrialCompanySlugService::class)->requestedChange($this->request());
        $contract = $this->createContract($consent);
        self::assertSame('neue-firma-gmbh', Company::find(1)->slug);
        self::assertSame('UNCHANGED-ULID', Company::find(1)->ulid);
        self::assertSame('trial-603', $contract->data['trial_slug_rename']['old_slug']);
        self::assertSame('neue-firma-gmbh', $contract->data['trial_slug_rename']['new_slug']);
        DB::table('companies')->where('id', 1)->update(['name' => 'Another Name']);
        DB::transaction(fn () => app(TrialCompanySlugService::class)->apply($contract));
        $this->createContract($consent);
        self::assertSame('neue-firma-gmbh', Company::find(1)->slug);
    }

    public function test_existing_slug_collision_receives_a_unique_suffix(): void
    {
        DB::table('companies')->insert(['id' => 2, 'name' => 'Existing', 'slug' => 'neue-firma-gmbh']);
        $this->createContract(app(TrialCompanySlugService::class)->requestedChange($this->request()));
        self::assertSame('neue-firma-gmbh-2', Company::find(1)->slug);
    }

    public function test_manual_slug_changes_between_checkout_and_payment_are_respected(): void
    {
        $consent = app(TrialCompanySlugService::class)->requestedChange($this->request());
        DB::table('companies')->where('id', 1)->update(['slug' => 'manually-chosen']);
        $this->createContract($consent);
        self::assertSame('manually-chosen', Company::find(1)->slug);
    }

    public function test_a_prior_contract_prevents_late_rename_even_with_stale_consent(): void
    {
        $consent = app(TrialCompanySlugService::class)->requestedChange($this->request());
        $first = $this->createContract(null);
        DB::table('contracts')->where('id', $first->id)->update(['deleted_at' => now()]);
        $this->createContract($consent);
        self::assertSame('trial-603', Company::find(1)->slug);
    }

    public function test_other_companies_cannot_be_selected_for_rename(): void
    {
        DB::table('companies')->insert(['id' => 2, 'name' => 'Trial-604', 'slug' => 'trial-604', 'source' => 'wcag_tool']);
        $this->expectException(ValidationException::class);
        app(TrialCompanySlugService::class)->requestedChange($this->request(['company_id' => 2]));
    }

    public function test_company_name_must_not_remain_a_trial_placeholder(): void
    {
        $this->expectException(ValidationException::class);
        app(TrialCompanySlugService::class)->requestedChange($this->request(['company' => ['name' => 'Trial-603']]));
    }

    public function test_checkout_preselects_choice_and_preserves_opt_out_after_validation_errors(): void
    {
        $this->app['request']->setLaravelSession(session()->driver());
        $render = fn () => view('components.site-partials.checkout.summary-upgrade', ['company' => Company::find(1), 'product' => Product::find(1), 'interval' => 'monthly', 'price' => '12,00', 'errors' => new \Illuminate\Support\ViewErrorBag()])->render();
        $html = $render();
        self::assertStringContainsString('name="rename_trial_slug"', $html);
        self::assertMatchesRegularExpression('/id="rename-trial-slug"[^>]*\bchecked\b/', $html);
        self::assertStringContainsString('type="hidden" name="rename_trial_slug" value="0"', $html);
        self::assertStringContainsString('Links und QR-Codes', $html);
        session()->flashInput(['rename_trial_slug' => '0']);
        self::assertDoesNotMatchRegularExpression('/id="rename-trial-slug"[^>]*\bchecked\b/', $render());
        session()->flashInput(['rename_trial_slug' => '1']);
        self::assertMatchesRegularExpression('/id="rename-trial-slug"[^>]*\bchecked\b/', $render());
        DB::table('companies')->where('id', 1)->update(['slug' => 'already-custom']);
        self::assertStringNotContainsString('name="rename_trial_slug"', $render());
    }

    public function test_invoice_checkout_carries_consent_to_the_created_contract(): void
    {
        $api = Mockery::mock(\Mollie\Api\MollieApiClient::class);
        $api->customers = Mockery::mock();
        $api->customers->shouldReceive('create')->once()->andReturn((object) ['id' => 'cst_local']);
        Mollie::shouldReceive('api')->andReturn($api);
        $controller = Mockery::mock(CheckoutController::class)->makePartial();
        $controller->shouldReceive('prepareInvoicePurchaseByInvoice')->once();
        $request = $this->request(['pay_by_invoice' => 1]);
        (new \ReflectionMethod(CheckoutController::class, 'firstPayment'))->invoke($controller, $request);
        self::assertSame('neue-firma-gmbh', Company::find(1)->slug);
        self::assertSame('neue-firma-gmbh', Contract::first()->data['trial_slug_rename']['new_slug']);
    }

    public function test_online_checkout_defers_rename_and_transports_consent_in_payment_metadata(): void
    {
        $api = Mockery::mock(\Mollie\Api\MollieApiClient::class);
        $api->customers = Mockery::mock();
        $api->payments = Mockery::mock();
        $api->customers->shouldReceive('create')->once()->andReturn((object) ['id' => 'cst_local']);
        $payment = Mockery::mock();
        $payment->shouldReceive('getCheckoutUrl')->andReturn('https://payment.local.test');
        $api->payments->shouldReceive('create')->once()->withArgs(function ($data) {
            self::assertSame(['company_id' => 1, 'old_slug' => 'trial-603'], $data['metadata']['trial_slug_rename']);
            return true;
        })->andReturn($payment);
        Mollie::shouldReceive('api')->andReturn($api);
        $request = $this->request(['pay_by_invoice' => 0]);
        (new \ReflectionMethod(CheckoutController::class, 'firstPayment'))->invoke(new CheckoutController(), $request);
        self::assertSame('trial-603', Company::find(1)->slug);
        self::assertSame(0, Contract::count());
    }

    public function test_retry_with_existing_mollie_customer_uses_the_selected_trial_company(): void
    {
        DB::table('mollie_customers')->insert(['model_id' => 1, 'model_type' => Company::class, 'mollie_customer_id' => 'cst_existing']);
        $controller = Mockery::mock(CheckoutController::class)->makePartial();
        $controller->shouldReceive('prepareInvoicePurchaseByInvoice')->once();
        $request = $this->request(['pay_by_invoice' => 1]);
        (new \ReflectionMethod(CheckoutController::class, 'firstPayment'))->invoke($controller, $request);
        self::assertSame('Neue Firma GmbH', Company::find(1)->name);
        self::assertSame('neue-firma-gmbh', Company::find(1)->slug);
        self::assertSame(1, Contract::count());
    }

    public function test_unpaid_webhook_defers_conversion_and_paid_webhook_applies_it(): void
    {
        DB::table('companies')->where('id', 1)->update(['name' => 'Neue Firma GmbH']);
        $pending = (object) [
            'id' => 'tr_local', 'mode' => 'test', 'status' => 'open', 'sequenceType' => 'first',
            'metadata' => (object) ['company_id' => 1, 'product_id' => 1, 'interval' => 'monthly', 'trial_slug_rename' => (object) ['company_id' => 1, 'old_slug' => 'trial-603']],
            'customerId' => 'cst_local', 'amount' => (object) ['value' => '12.00', 'currency' => 'EUR'],
            'settlementAmount' => null, 'details' => (object) [],
            'description' => 'Local payment', 'method' => 'creditcard', 'createdAt' => now()->toIso8601String(),
        ];
        $paid = clone $pending;
        $paid->status = 'paid';
        $failed = clone $pending;
        $failed->status = 'failed';
        $canceled = clone $pending;
        $canceled->status = 'canceled';
        $api = Mockery::mock(\Mollie\Api\MollieApiClient::class);
        $api->payments = Mockery::mock();
        $api->payments->shouldReceive('get')->times(4)->andReturn($pending, $failed, $canceled, $paid);
        Mollie::shouldReceive('api')->andReturn($api);
        $controller = Mockery::mock(MolliePaymentController::class)->makePartial();
        $controller->shouldReceive('prepareInvoice')->times(4);
        $controller->shouldReceive('getMandates')->once()->andReturn(['_embedded' => ['mandates' => [['status' => 'valid']]]]);
        $controller->shouldReceive('createSubscription')->once()->andReturn((object) [
            'id' => 'sub_local', 'customerId' => 'cst_local', 'amount' => (object) ['value' => '12.00', 'currency' => 'EUR'],
            'interval' => '1 month', 'status' => 'active', 'startDate' => now()->addMonth()->toDateString(),
            'times' => null, 'timesRemaining' => null, 'description' => 'Local subscription', 'metadata' => [],
        ]);
        $request = Request::create('/mollie/webhook', 'POST', ['id' => 'tr_local']);
        foreach (['open', 'failed', 'canceled'] as $status) {
            self::assertSame(200, $controller->handlePaymentNotification($request)->getStatusCode());
            self::assertSame(0, Contract::count(), $status);
            self::assertSame('trial-603', Company::find(1)->slug, $status);
        }
        self::assertSame(200, $controller->handlePaymentNotification($request)->getStatusCode());
        self::assertSame(1, Contract::count());
        self::assertSame('neue-firma-gmbh', Company::find(1)->slug);
    }

    public function test_failed_slug_write_rolls_back_contract_creation(): void
    {
        $consent = app(TrialCompanySlugService::class)->requestedChange($this->request());
        DB::unprepared("CREATE TRIGGER deny_slug_update BEFORE UPDATE OF slug ON companies BEGIN SELECT RAISE(ABORT, 'simulated storage failure'); END;");
        try {
            $this->createContract($consent);
            self::fail('The simulated write failure must propagate.');
        } catch (\Illuminate\Database\QueryException $exception) {
            self::assertStringContainsString('simulated storage failure', $exception->getMessage());
        }
        self::assertSame(0, Contract::count());
        self::assertSame('trial-603', Company::find(1)->slug);
    }
}
