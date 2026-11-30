<?php

namespace Tests\Feature;

use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ContractRate;
use App\Models\Carrier;
use App\Models\Organization;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\ContractsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ContractsSeeder provisions the global carrier reference data and one distinct
 * standard rate card per carrier. The tariffs are distinct on purpose: the
 * audit engine has to pick the right card for the invoice's carrier.
 */
class ContractsSeederTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Demonstration base rates, in cents, keyed by carrier code. Order matches
     * the weight bands (0-1, 1.01-5, 5.01-10, 10.01-25 kg).
     *
     * @var array<string, list<int>>
     */
    private const EXPECTED_BANDS = [
        'UPS' => [1000, 1600, 2350, 3800],
        'FEDEX' => [1100, 1750, 2600, 4200],
        'DHL' => [1250, 1900, 2900, 4700],
    ];

    /**
     * Demonstration accessorial caps, in cents, keyed by carrier code.
     *
     * @var array<string, array<string, int>>
     */
    private const EXPECTED_CAPS = [
        'UPS' => ['fuel' => 1400, 'residential' => 550],
        'FEDEX' => ['fuel' => 1600, 'residential' => 600, 'demand' => 2000],
        'DHL' => ['fuel' => 1800, 'residential' => 700, 'demand' => 2500],
    ];

    private function contractFor(string $code): Contract
    {
        return Contract::query()
            ->where('carrier_id', Carrier::where('code', $code)->value('id'))
            ->firstOrFail();
    }

    /**
     * @return list<int>
     */
    private function bandRates(Contract $contract): array
    {
        return ContractRate::query()
            ->where('contract_id', $contract->id)
            ->whereNull('charge_type')
            ->orderBy('min_weight_kg')
            ->pluck('rate_cents')
            ->all();
    }

    /**
     * @return array<string, int>
     */
    private function surchargeCaps(Contract $contract): array
    {
        $caps = ContractRate::query()
            ->where('contract_id', $contract->id)
            ->whereNotNull('charge_type')
            ->pluck('rate_cents', 'charge_type')
            ->all();

        ksort($caps);

        return $caps;
    }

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
        $this->assertSame(0, Contract::whereNotNull('organization_id')->count());

        // 4 weight bands + the carrier's allowed surcharges.
        $ups = $this->contractFor('UPS');
        $this->assertSame(6, ContractRate::where('contract_id', $ups->id)->count());
    }

    public function test_each_carrier_gets_its_own_distinct_base_rates(): void
    {
        $this->seed(ContractsSeeder::class);

        foreach (self::EXPECTED_BANDS as $code => $expected) {
            $contract = $this->contractFor($code);

            $this->assertSame(
                $expected,
                $this->bandRates($contract),
                "base rates for {$code}",
            );

            // The four bands are priced GROUND / US, as the audit rules expect.
            $this->assertSame(
                ['GROUND'],
                ContractRate::where('contract_id', $contract->id)
                    ->whereNull('charge_type')
                    ->distinct()
                    ->pluck('service_level')
                    ->all(),
            );
        }

        // No two carriers share a rate card.
        $this->assertNotSame($this->bandRates($this->contractFor('UPS')), $this->bandRates($this->contractFor('FEDEX')));
        $this->assertNotSame($this->bandRates($this->contractFor('FEDEX')), $this->bandRates($this->contractFor('DHL')));
        $this->assertNotSame($this->bandRates($this->contractFor('DHL')), $this->bandRates($this->contractFor('UPS')));
    }

    public function test_each_carrier_gets_its_own_surcharge_caps(): void
    {
        $this->seed(ContractsSeeder::class);

        foreach (self::EXPECTED_CAPS as $code => $expected) {
            $caps = $this->surchargeCaps($this->contractFor($code));

            $this->assertSame($expected, $caps, "surcharge caps for {$code}");
        }
    }

    public function test_demand_is_only_allowed_where_the_contract_defines_it(): void
    {
        $this->seed(ContractsSeeder::class);

        $this->assertArrayNotHasKey('demand', $this->surchargeCaps($this->contractFor('UPS')));
        $this->assertSame(2000, $this->surchargeCaps($this->contractFor('FEDEX'))['demand']);
        $this->assertSame(2500, $this->surchargeCaps($this->contractFor('DHL'))['demand']);
    }

    public function test_the_contracts_stay_global_with_the_standard_window_and_divisor(): void
    {
        $this->seed(ContractsSeeder::class);

        foreach (['UPS', 'FEDEX', 'DHL'] as $code) {
            $contract = $this->contractFor($code);

            $this->assertNull($contract->organization_id);
            $this->assertSame('2026-01-01', $contract->effective_from->toDateString());
            $this->assertNull($contract->effective_to);
            $this->assertSame(5000, $contract->dim_divisor);

            // The rate rows are global too.
            $this->assertSame(
                0,
                ContractRate::where('contract_id', $contract->id)
                    ->whereNotNull('organization_id')
                    ->count(),
            );
        }
    }

    public function test_running_it_twice_does_not_duplicate_anything(): void
    {
        $this->seed(ContractsSeeder::class);
        $this->seed(ContractsSeeder::class);

        $this->assertSame(3, Carrier::count());
        $this->assertSame(3, Contract::count());

        // 4 bands + 2 caps (UPS) + 4 + 3 (FedEx) + 4 + 3 (DHL) = 20.
        $this->assertSame(20, ContractRate::count());
    }

    public function test_a_new_organization_resolves_the_shared_contract(): void
    {
        $organization = Organization::create([
            'name' => 'New Customer',
            'slug' => 'new-customer',
        ]);
        $this->seed(ContractsSeeder::class);

        $carrierId = (int) Carrier::where('code', 'FEDEX')->value('id');

        // The fresh organization owns no contract; lookup remains global while
        // a tenant context is active.
        app(CurrentOrganization::class)->set($organization);

        try {
            $contract = Contract::matchingFor($carrierId, '2026-11-27');
        } finally {
            app(CurrentOrganization::class)->forget();
        }

        $this->assertNotNull($contract);
        $this->assertSame($carrierId, (int) $contract->carrier_id);
        $this->assertNull($contract->organization_id);
    }

    public function test_lookup_never_returns_another_carriers_contract(): void
    {
        $this->seed(ContractsSeeder::class);

        $resolved = [];

        foreach (['UPS', 'FEDEX', 'DHL'] as $code) {
            $carrier = Carrier::where('code', $code)->firstOrFail();
            $contract = Contract::matchingFor((int) $carrier->id, '2026-02-28');

            $this->assertNotNull($contract);
            $this->assertSame((int) $carrier->id, (int) $contract->carrier_id);
            $this->assertSame(self::EXPECTED_BANDS[$code], $this->bandRates($contract));

            $resolved[$code] = $contract->id;
        }

        // Three distinct contracts, not the same one three times.
        $this->assertSame(3, count(array_unique($resolved)));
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
