<?php

namespace App\Domain\Audit\Rules;

use App\Domain\Audit\Data\AuditContext;
use App\Domain\Audit\Data\FindingData;

/**
 * Judges a surcharge line against the contract's accessorial terms.
 *
 * A surcharge line is any line whose charge_type is one of the known
 * accessorials. When the contract carries no rate line for that charge type the
 * surcharge is not allowed at all, so the whole amount is recoverable. When the
 * contract does allow it, the rate line's amount acts as a cap rather than a
 * flat expected price: anything billed above that cap is recoverable too. A line
 * billed within its cap is left alone. When there is no contract at all the
 * rule stays silent: there is nothing to compare against.
 */
class UnauthorizedSurchargeRule implements AuditRule
{
    /**
     * The accessorial charge types this rule knows about.
     *
     * @var list<string>
     */
    private const SURCHARGES = ['fuel', 'residential', 'demand'];

    public function name(): string
    {
        return 'unauthorized_surcharge';
    }

    public function appliesTo(string $carrierCode): bool
    {
        return true;
    }

    /**
     * @return list<FindingData>
     */
    public function evaluate(AuditContext $context): array
    {
        $contract = $context->contract;

        if ($contract === null) {
            return [];
        }

        $findings = [];

        foreach ($context->lines as $line) {
            if (! in_array($line->chargeType, self::SURCHARGES, true)) {
                continue;
            }

            if (! in_array($line->chargeType, $contract->allowedChargeTypes, true)) {
                $findings[] = FindingData::make(
                    rule: $this->name(),
                    invoiceLineId: $line->id,
                    expectedCents: 0,
                    billedCents: $line->amountCents,
                    recoverableCents: $line->amountCents,
                    details: [
                        'tracking_number' => $line->trackingNumber,
                        'charge_type' => $line->chargeType,
                        'reason' => 'surcharge not allowed by the contract',
                        'allowed_charge_types' => $contract->allowedChargeTypes,
                    ],
                );

                continue;
            }

            // Allowed, but the contracted amount is a cap rather than a flat
            // price: only what was billed above it is recoverable. Without a
            // recorded cap there is nothing to compare the line against.
            $cap = $contract->surchargeCaps[$line->chargeType] ?? null;

            if ($cap === null || $line->amountCents <= $cap) {
                continue;
            }

            $findings[] = FindingData::make(
                rule: $this->name(),
                invoiceLineId: $line->id,
                expectedCents: $cap,
                billedCents: $line->amountCents,
                recoverableCents: $line->amountCents - $cap,
                details: [
                    'tracking_number' => $line->trackingNumber,
                    'charge_type' => $line->chargeType,
                    'reason' => 'surcharge billed above the contract cap',
                    'cap_cents' => $cap,
                ],
            );
        }

        return $findings;
    }

    /**
     * Every surcharge line is judged once a contract exists: the contract's rate
     * card is what decides whether the charge was allowed.
     *
     * @return list<int>
     */
    public function considered(AuditContext $context): array
    {
        if ($context->contract === null) {
            return [];
        }

        $ids = [];

        foreach ($context->lines as $line) {
            if (in_array($line->chargeType, self::SURCHARGES, true)) {
                $ids[] = $line->id;
            }
        }

        return $ids;
    }
}
