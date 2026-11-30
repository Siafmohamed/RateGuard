<?php

namespace Database\Seeders;

use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ContractRate;
use App\Models\Carrier;
use Illuminate\Database\Seeder;

/**
 * Idempotently creates the global carriers and one standard rate card per
 * carrier. The contracts are shared reference data, not tenant-owned rows.
 *
 * The tariffs below are DEMONSTRATION data for RateGuard testing. They are not
 * official UPS, FedEx or DHL tariffs and are deliberately distinct per carrier
 * so the audit engine has to select the right contract for each one.
 */
class ContractsSeeder extends Seeder
{
    /**
     * The carriers every deployment ships with: code => display name.
     *
     * @var array<string, string>
     */
    private const CARRIERS = [
        'UPS' => 'United Parcel Service',
        'FEDEX' => 'FedEx',
        'DHL' => 'DHL Express',
    ];

    /**
     * Base (transportation) rates per carrier: weight bands in kilograms mapped
     * to integer cents. Every band is priced GROUND / US.
     *
     * @var array<string, list<array{min: string, max: string, cents: int}>>
     */
    private const BASE_RATES = [
        'UPS' => [
            ['min' => '0.00', 'max' => '1.00', 'cents' => 1000],
            ['min' => '1.01', 'max' => '5.00', 'cents' => 1600],
            ['min' => '5.01', 'max' => '10.00', 'cents' => 2350],
            ['min' => '10.01', 'max' => '25.00', 'cents' => 3800],
        ],
        'FEDEX' => [
            ['min' => '0.00', 'max' => '1.00', 'cents' => 1100],
            ['min' => '1.01', 'max' => '5.00', 'cents' => 1750],
            ['min' => '5.01', 'max' => '10.00', 'cents' => 2600],
            ['min' => '10.01', 'max' => '25.00', 'cents' => 4200],
        ],
        'DHL' => [
            ['min' => '0.00', 'max' => '1.00', 'cents' => 1250],
            ['min' => '1.01', 'max' => '5.00', 'cents' => 1900],
            ['min' => '5.01', 'max' => '10.00', 'cents' => 2900],
            ['min' => '10.01', 'max' => '25.00', 'cents' => 4700],
        ],
    ];

    /**
     * The accessorials each carrier's contract allows, mapped to the cap (in
     * cents) a line may be billed up to. A charge type absent from a carrier's
     * list is not allowed by that contract at all - "demand", for example, is
     * allowed by FedEx and DHL but not by UPS.
     *
     * @var array<string, array<string, int>>
     */
    private const SURCHARGE_CAPS = [
        'UPS' => ['fuel' => 1400, 'residential' => 550],
        'FEDEX' => ['fuel' => 1600, 'residential' => 600, 'demand' => 2000],
        'DHL' => ['fuel' => 1800, 'residential' => 700, 'demand' => 2500],
    ];

    public function run(): void
    {
        $carriers = $this->carriers();

        if ($carriers->isEmpty()) {
            return;
        }

        foreach ($carriers as $carrier) {
            $bands = self::BASE_RATES[$carrier->code] ?? [];
            $surcharges = self::SURCHARGE_CAPS[$carrier->code] ?? [];

            $contract = Contract::updateOrCreate(
                ['carrier_id' => $carrier->id],
                [
                    'name' => "{$carrier->name} Default",
                    'effective_from' => '2026-01-01',
                    'effective_to' => null,
                    'dim_divisor' => 5000,
                ],
            );

            foreach ($bands as $band) {
                ContractRate::updateOrCreate(
                    [
                        'contract_id' => $contract->id,
                        'service_level' => 'GROUND',
                        'zone' => 'US',
                        'min_weight_kg' => $band['min'],
                    ],
                    [
                        'charge_type' => null,
                        'max_weight_kg' => $band['max'],
                        'rate_cents' => $band['cents'],
                    ],
                );
            }

            foreach ($surcharges as $chargeType => $cents) {
                ContractRate::updateOrCreate(
                    [
                        'contract_id' => $contract->id,
                        'service_level' => 'GROUND',
                        'charge_type' => $chargeType,
                    ],
                    [
                        'zone' => null,
                        'min_weight_kg' => 0,
                        'max_weight_kg' => 0,
                        'rate_cents' => $cents,
                    ],
                );
            }
        }
    }

    /**
     * Ensure the built-in carriers exist and return them.
     *
     * Carriers are global reference data (no organization_id), so a database
     * that was never seeded has an empty carriers table and no contract could be
     * created for it. Creating them here is what makes this seeder usable on a
     * fresh production database.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, Carrier>
     */
    private function carriers(): \Illuminate\Database\Eloquent\Collection
    {
        foreach (self::CARRIERS as $code => $name) {
            Carrier::updateOrCreate(['code' => $code], ['name' => $name]);
        }

        return Carrier::all();
    }
}
