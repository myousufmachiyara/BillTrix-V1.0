<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlanTest extends TestCase
{
    use RefreshDatabase;

    private function onPlan(string $plan): void
    {
        $b = $this->owner->business;
        $b->update(['plan' => $plan]);
        Tenant::set($b->fresh());
    }

    public function test_standard_is_the_default_and_includes_everything(): void
    {
        $this->setUpBusiness('wholesale');
        $b = Tenant::business();
        $this->assertSame('standard', $b->plan());
        $this->assertTrue($b->feature('pdc'));
        $this->get('/cheques')->assertOk();
    }

    public function test_basic_plan_switches_off_standard_features_even_if_saved_on(): void
    {
        $this->setUpBusiness('wholesale');
        $this->onPlan('basic');
        $b = Tenant::business();
        $this->assertTrue((bool) $b->setting('pdc'), 'the preset still says on');
        $this->assertFalse($b->feature('pdc'));
        $this->assertFalse($b->feature('multi_warehouse'));
        $this->assertTrue($b->feature('quotations'), 'quotations are on every plan');

        $this->get('/cheques')->assertForbidden()->assertSee('Standard');
        $this->get('/settings/business')->assertOk()->assertSee('Basic')->assertSee('Contact BillTrix to upgrade');
    }

    public function test_saving_settings_on_basic_cannot_turn_on_a_standard_feature(): void
    {
        $this->setUpBusiness('retail');
        $this->onPlan('basic');
        $this->put('/settings/business', ['name' => 'Test Traders', 'category' => 'retail', 'invoice_layout' => 'a4', 'thermal_width' => 80, 'invoice_footer' => '',
            'features' => ['variants' => 1, 'quotations' => 1]])->assertRedirect()->assertSessionHasNoErrors();
        $b = Tenant::business()->fresh();
        $this->assertFalse($b->feature('variants'));
        $this->assertTrue($b->feature('quotations'));
        $this->assertArrayNotHasKey('variants', $b->settings, 'a locked switch is left as it was');
    }

    public function test_basic_plan_has_one_branch(): void
    {
        $this->setUpBusiness('retail');
        $this->onPlan('basic');
        $this->post('/settings/branches', ['name' => 'Second', 'code' => 'B2'])->assertSessionHasErrors('name');
        $this->assertSame(1, Branch::count());

        $this->onPlan('standard');
        $this->post('/settings/branches', ['name' => 'Second', 'code' => 'B2'])->assertSessionHasNoErrors();
        $this->assertSame(2, Branch::count());
    }

    public function test_basic_plan_hides_profit_and_loss_comparison(): void
    {
        $this->setUpBusiness('retail');
        $this->onPlan('basic');
        $r = $this->get('/reports/profit-loss?compare=previous')->assertOk()->assertDontSee('Compare with');
        $this->assertNull($r->viewData('compare'));
    }

    public function test_install_default_plan_and_plan_command(): void
    {
        $this->setUpBusiness('retail');
        config(['billtrix.default_plan' => 'basic']);
        $this->assertSame('basic', Tenant::business()->fresh()->plan());

        $id = $this->owner->business_id;
        $this->artisan('billtrix:plan', ['business' => $id, 'plan' => 'standard'])->assertSuccessful();
        $this->assertSame('standard', Tenant::business()->fresh()->plan());
        $this->artisan('billtrix:plan', ['business' => $id, 'plan' => 'gold'])->assertFailed();
        $this->artisan('billtrix:plan', ['business' => $id, 'plan' => 'default'])->assertSuccessful();
        $this->assertSame('basic', Tenant::business()->fresh()->plan());
    }
}
