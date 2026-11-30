<?php

namespace App\Domain\Audit\Data;

use App\Domain\Contracts\Models\Contract;

/**
 * The relevant slice of a contract for auditing: which carrier it belongs to,
 * its dimensional divisor, the full rate card, and the surcharge types it allows.
 */
final readonly class ContractData
{
    /**
     * @param  list<RateData>  $rates
     * @param  list<string>  $allowedChargeTypes
     * @param  array<string, int>  $surchargeCaps  Allowed charge type => the most (cents) that may be billed for it.
     */
    public function __construct(
        public int $id,
        public string $carrierCode,
        public int $dimDivisor,
        public array $rates,
        public array $allowedChargeTypes,
        public array $surchargeCaps = [],
    ) {}

    public static function fromModel(?Contract $contract, string $carrierCode): ?self
    {
        if ($contract === null) {
            return null;
        }

        $rates = $contract->rates
            ->map(fn ($rate) => RateData::fromModel($rate))
            ->values()
            ->all();

        // A contract "allows" every surcharge for which it carries a rate line.
        $allowed = $contract->rates
            ->pluck('charge_type')
            ->filter()
            ->unique()
            ->values()
            ->all();

        // For an accessorial the rate line's amount is a cap, not a flat price:
        // it is the most the carrier may bill for that surcharge.
        $caps = [];

        foreach ($contract->rates as $rate) {
            if ($rate->charge_type === null) {
                continue;
            }

            $caps[(string) $rate->charge_type] = (int) $rate->rate_cents;
        }

        return new self(
            id: (int) $contract->getKey(),
            carrierCode: $carrierCode,
            dimDivisor: (int) $contract->dim_divisor ?: (int) config('rateguard.dim_divisor_default', 5000),
            rates: $rates,
            allowedChargeTypes: $allowed,
            surchargeCaps: $caps,
        );
    }
}
