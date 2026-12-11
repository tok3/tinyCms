<?php

namespace Tests\Feature;

use App\Http\Controllers\CheckoutController;
use App\Models\Company;
use App\Models\Contract;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Mollie\Laravel\Facades\Mollie;
use Tests\CreatesApplication;

class TenantCheckoutTest extends TestCase
{
    use CreatesApplication;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');

        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->nullable();
            $table->boolean('billing_via_agency')->default(false);
            $table->unsignedBigInteger('agency_company_id')->nullable();
            $table->softDeletes();
        });
        Schema::create('company_user', function (Blueprint $table) {
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('user_id');
        });
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('trial_period_days')->default(0);
            $table->softDeletes();
        });
        Schema::create('product_prices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->string('interval');
            $table->unsignedInteger('price');
            $table->unsignedInteger('sort')->default(0);
        });

        DB::table('companies')->insert(['id' => 442, 'name' => 'Gemeinde', 'email' => 'rechnung@gemeinde-gmund.de']);
        foreach ([663 => 'Kinderhaus', 664 => 'Zwergenburg', 665 => 'Fremder Mandant'] as $id => $name) {
            DB::table('companies')->insert([
                'id' => $id,
                'name' => $name,
                'billing_via_agency' => true,
                'agency_company_id' => 442,
            ]);
        }
        DB::table('company_user')->insert([
            ['company_id' => 442, 'user_id' => 1],
            ['company_id' => 663, 'user_id' => 1],
            ['company_id' => 664, 'user_id' => 1],
        ]);
        DB::table('products')->insert(['id' => 2]);
        DB::table('product_prices')->insert(['product_id' => 2, 'interval' => 'annual', 'price' => 69000]);

        $this->actingAs((new User())->forceFill(['id' => 1, 'email' => 'kontakt@gemeinde-gmund.de']));
    }

    public function test_both_purchases_use_the_company_from_their_form_even_after_switching_tabs(): void
    {
        Mollie::shouldReceive('api')->never();
        $controller = Mockery::mock(CheckoutController::class)->makePartial();
        $this->app->instance(CheckoutController::class, $controller);

        $contract = new Contract();
        foreach ([663, 664] as $id) {
            $tenant = Mockery::on(fn (Company $company) => $company->id === $id && $company->agency->id === 442);
            $controller->shouldReceive('createContract')->once()->with(
                $tenant, Mockery::type(Product::class), false, Mockery::any(), [], 'annual'
            )->andReturn($contract);
            $controller->shouldReceive('prepareInvoicePurchaseByInvoice')->once()->with(
                Mockery::type(Product::class), $tenant, $contract, null, 'annual'
            );
        }

        $this->withSession(['current_company_id' => 664, 'cached_user' => ['tenant' => Company::find(664)]]);
        $this->post(route('checkout.plan'), $this->order(663))
            ->assertStatus(303)->assertRedirect(url('dashboard/663/upgrade-page'));

        $this->withSession(['current_company_id' => 663, 'cached_user' => ['tenant' => Company::find(663)]]);
        $this->post(route('checkout.plan'), $this->order(664))
            ->assertStatus(303)->assertRedirect(url('dashboard/664/upgrade-page'));
    }

    public function test_upgrade_form_uses_the_explicit_company_and_rejects_an_unassigned_company(): void
    {
        $this->withSession(['current_company_id' => 663]);
        $request = Request::create('/upgrade/2', 'GET', ['interval' => 'annual', 'company_id' => 664]);
        $request->setUserResolver(fn () => auth()->user());

        $view = app(CheckoutController::class)->checkoutUpgrade(Product::findOrFail(2), $request);

        $this->assertSame(664, $view->getData()['company']->id);
        $this->assertSame(664, $view->getData()['cachedUser']['company']['id']);
        $this->get(route('view.upgrade', ['product' => 2, 'interval' => 'annual', 'company_id' => 665]))->assertForbidden();
        $this->post(route('checkout.plan'), $this->order(665))->assertForbidden();
    }

    private function order(int $companyId): array
    {
        return [
            'company_id' => $companyId,
            'product_selection' => '2:annual',
            'user' => ['email' => 'kontakt@gemeinde-gmund.de'],
            'company' => ['name' => 'Projekt'],
        ];
    }
}
