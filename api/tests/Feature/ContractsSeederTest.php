<?php

namespace Tests\Feature;

use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ContractRate;
use App\Models\Carrier;
use Database\Seeders\ContractsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ContractsSeeder provisions the global carrier reference data and standard
 * contract rate cards shared by every organization.
 */
class ContractsSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_creates_the_carriers_and_a_contract_with_a_rate_card_per_carrier(): void
    {
        // A production database that was never seeded has no carriers at all.
        $this->assertSame(0, Carrier::count());

        $this->seed(ContractsSeeder::class);

        $this->assertSame(3, Carrier::count());
        $this->assertSame(
            ['DHL', 'FEDEX', 'UPS'],
            Carrier::orderBy('code')->pluck('code')->all(),
        );

        // One global contract per carrier.
        $this->assertSame(3, Contract::count());

        $contract = Contract::query()
            ->where('carrier_id', Carrier::where('code', 'UPS')->value('id'))
            ->firstOrFail();
        $this->assertNull($contract->organization_id);

        // 4 weight bands + 2 allowed surcharges (fuel, residential).
        $this->assertSame(6, ContractRate::where('contract_id', $contract->id)->count());

        $this->assertSame(1, ContractRate::query()
            ->where('contract_id', $contract->id)
            ->where('charge_type', null)
            ->where('min_weight_kg', 1.01)
            ->where('rate_cents', 1450)
            ->count());
        $this->assertSame(6, ContractRate::where('contract_id', $contract->id)
            ->whereNull('organization_id')
            ->count());
    }

    public function test_running_it_twice_does_not_duplicate_anything(): void
    {
        $this->seed(ContractsSeeder::class);
        $this->seed(ContractsSeeder::class);

        $this->assertSame(3, Carrier::count());
        $this->assertSame(3, Contract::count());

        $this->assertSame(18, ContractRate::count());
    }

    public function test_a_new_organization_resolves_the_shared_contract(): void
    {
        $organization = \App\Models\Organization::create([
            'name' => 'New Customer',
            'slug' => 'new-customer',
        ]);
        $this->seed(ContractsSeeder::class);

        $carrierId = (int) Carrier::where('code', 'FEDEX')->value('id');

        // The fresh organization owns no contract; lookup remains global while
        // a tenant context is active.
        app(\App\Support\Tenancy\CurrentOrganization::class)->set($organization);

        try {
            $contract = Contract::matchingFor($carrierId, '2026-11-27');
        } finally {
            app(\App\Support\Tenancy\CurrentOrganization::class)->forget();
        }

        $this->assertNotNull($contract);
        $this->assertSame($carrierId, (int) $contract->carrier_id);
        $this->assertNull($contract->organization_id);
    }

    public function test_matching_for_prefers_the_default_card_when_dates_tie(): void
    {
        $carrier = Carrier::create(['code' => 'UPS', 'name' => 'United Parcel Service']);
        $opsera = Contract::create([
            'carrier_id' => $carrier->id,
            'name' => 'Opsera / UPS 2026',
            'effective_from' => '2026-01-01',
            'effective_to' => null,
            'dim_divisor' => 5000,
        ]);
        $default = Contract::create([
            'carrier_id' => $carrier->id,
            'name' => 'United Parcel Service Default',
            'effective_from' => '2026-01-01',
            'effective_to' => null,
            'dim_divisor' => 5000,
        ]);

        $this->assertSame(
            $default->id,
            Contract::matchingFor((int) $carrier->id, '2026-11-27')?->id,
        );
        $this->assertNotSame($opsera->id, $default->id);
    }
}
