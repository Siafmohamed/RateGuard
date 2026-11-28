<?php

namespace Tests\Feature;

use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ContractRate;
use App\Models\Carrier;
use App\Models\Organization;
use Database\Seeders\ContractsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ContractsSeeder is what provisions a fresh production database (Railway /
 * Render) with the carriers and a contract per carrier, so an uploaded invoice
 * has a rate card to be audited against.
 */
class ContractsSeederTest extends TestCase
{
    use RefreshDatabase;

    private function organization(string $name = 'Railway Co'): Organization
    {
        return Organization::create(['name' => $name, 'slug' => strtolower(str_replace(' ', '-', $name))]);
    }

    public function test_it_creates_the_carriers_and_a_contract_with_a_rate_card_per_carrier(): void
    {
        $organization = $this->organization();

        // A production database that was never seeded has no carriers at all.
        $this->assertSame(0, Carrier::count());

        $this->seed(ContractsSeeder::class);

        $this->assertSame(3, Carrier::count());
        $this->assertSame(
            ['DHL', 'FEDEX', 'UPS'],
            Carrier::orderBy('code')->pluck('code')->all(),
        );

        // One contract per carrier, owned by the organization.
        $this->assertSame(3, Contract::withoutTenancy()->where('organization_id', $organization->id)->count());

        $contract = Contract::withoutTenancy()
            ->where('organization_id', $organization->id)
            ->where('carrier_id', Carrier::where('code', 'UPS')->value('id'))
            ->firstOrFail();

        // 4 weight bands + 2 allowed surcharges (fuel, residential).
        $this->assertSame(
            6,
            ContractRate::withoutTenancy()->where('contract_id', $contract->id)->count(),
        );

        $this->assertSame(1, ContractRate::withoutTenancy()
            ->where('contract_id', $contract->id)
            ->where('charge_type', null)
            ->where('min_weight_kg', 1.01)
            ->where('rate_cents', 1450)
            ->count());
    }

    public function test_running_it_twice_does_not_duplicate_anything(): void
    {
        $organization = $this->organization();

        $this->seed(ContractsSeeder::class);
        $this->seed(ContractsSeeder::class);

        $this->assertSame(3, Carrier::count());
        $this->assertSame(3, Contract::withoutTenancy()->where('organization_id', $organization->id)->count());

        $contract = Contract::withoutTenancy()
            ->where('organization_id', $organization->id)
            ->firstOrFail();

        $this->assertSame(6, ContractRate::withoutTenancy()->where('contract_id', $contract->id)->count());
    }

    public function test_it_provisions_every_organization(): void
    {
        $first = $this->organization('Acme Shipping');
        $second = $this->organization('Globex Freight');

        $this->seed(ContractsSeeder::class);

        foreach ([$first, $second] as $organization) {
            $this->assertSame(
                3,
                Contract::withoutTenancy()->where('organization_id', $organization->id)->count(),
                $organization->name,
            );
        }
    }

    public function test_the_provisioned_contract_matches_an_invoice_for_its_carrier(): void
    {
        $organization = $this->organization();

        $this->seed(ContractsSeeder::class);

        $carrierId = (int) Carrier::where('code', 'FEDEX')->value('id');

        // Resolution runs with the organization in context, like the audit job.
        app(\App\Support\Tenancy\CurrentOrganization::class)->set($organization);

        try {
            $contract = Contract::matchingFor($carrierId, '2026-11-27');
        } finally {
            app(\App\Support\Tenancy\CurrentOrganization::class)->forget();
        }

        $this->assertNotNull($contract);
        $this->assertSame($carrierId, (int) $contract->carrier_id);
    }
}
