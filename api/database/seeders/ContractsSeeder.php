<?php

namespace Database\Seeders;

use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ContractRate;
use App\Models\Carrier;
use Illuminate\Database\Seeder;

/**
 * Idempotently creates the global carriers and one standard rate card per
 * carrier. The contracts are shared reference data, not tenant-owned rows.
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

    public function run(): void
    {
        $carriers = $this->carriers();

        if ($carriers->isEmpty()) {
            return;
        }

        // Weight bands (kilograms -> integer cents).
        $bands = [
            ['min' => 0.00, 'max' => 1.00, 'cents' => 950],
            ['min' => 1.01, 'max' => 5.00, 'cents' => 1450],
            ['min' => 5.01, 'max' => 10.00, 'cents' => 2150],
            ['min' => 10.01, 'max' => 25.00, 'cents' => 3400],
        ];

        // Allowed accessorials with their contracted cap.
        $surcharges = ['fuel' => 1200, 'residential' => 495];

        foreach ($carriers as $carrier) {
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
