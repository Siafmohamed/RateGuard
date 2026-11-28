<?php

namespace App\Domain\Audit\Rules;

use App\Domain\Audit\Data\AuditContext;
use App\Domain\Audit\Data\ContractData;
use App\Domain\Audit\Data\FindingData;
use App\Domain\Audit\Data\InvoiceLineData;
use App\Domain\Audit\Data\RateData;

/**
 * Flags a base (transportation) line whose billed amount exceeds the contract's
 * rate for the weight the carrier billed.
 *
 * This is the rule that works for a plain CSV upload: the CSV carries a billed
 * weight and an amount but no shipment dimensions, so DimensionalWeightRule -
 * which needs a shipment to work out the dimensionally-justified weight - cannot
 * judge the line. Here the comparison is amount vs. rate card at the billed
 * weight, which needs nothing but the line itself.
 *
 * To stop the two rules double-reporting the same line, this rule defers to
 * DimensionalWeightRule whenever the line is linked to a shipment: there the
 * expected weight is known from the shipment's dimensions and is the better
 * basis for comparison.
 *
 * Weight arithmetic uses bcmath on decimal strings; money is integer cents.
 */
class RateOverchargeRule implements AuditRule
{
    /**
     * The only charge type this rule prices: the base transportation charge.
     * Surcharges are judged by UnauthorizedSurchargeRule, and dimensional-weight
     * adjustments by DimensionalWeightRule.
     */
    private const BASE_CHARGE_TYPE = 'base';

    public function name(): string
    {
        return 'rate_overcharge';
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
        $findings = [];

        foreach ($context->lines as $line) {
            $rate = $this->candidateRate($context, $line);

            if ($rate === null) {
                continue;
            }

            $billed = $line->amountCents;

            // Only an amount above the contracted rate is recoverable.
            if ($billed <= $rate->rateCents) {
                continue;
            }

            $findings[] = FindingData::make(
                rule: $this->name(),
                invoiceLineId: $line->id,
                expectedCents: $rate->rateCents,
                billedCents: $billed,
                recoverableCents: $billed - $rate->rateCents,
                details: [
                    'tracking_number' => $line->trackingNumber,
                    'billed_weight_kg' => $line->billedWeightKg,
                    'contract_rate_cents' => $rate->rateCents,
                    'band_min_kg' => $rate->minWeightKg,
                    'band_max_kg' => $rate->maxWeightKg,
                ],
            );
        }

        return $findings;
    }

    /**
     * @return list<int>
     */
    public function considered(AuditContext $context): array
    {
        $ids = [];

        foreach ($context->lines as $line) {
            if ($this->candidateRate($context, $line) !== null) {
                $ids[] = $line->id;
            }
        }

        return $ids;
    }

    /**
     * The contract rate this line can be judged against, or null when the rule
     * has no basis for a verdict on it.
     */
    private function candidateRate(AuditContext $context, InvoiceLineData $line): ?RateData
    {
        $contract = $context->contract;

        if ($contract === null) {
            return null;
        }

        if ($line->chargeType !== self::BASE_CHARGE_TYPE) {
            return null;
        }

        // Without a billed weight there is no band to price the charge in.
        if ($line->billedWeightKg === null) {
            return null;
        }

        // A linked shipment means DimensionalWeightRule already judges this
        // line against the dimensionally-justified weight: defer to it.
        if ($line->shipmentId !== null) {
            return null;
        }

        return $this->rateFor($contract, $line->billedWeightKg);
    }

    /**
     * The base (charge_type null) rate whose weight band contains the billed
     * weight.
     *
     * The CSV carries no service level or zone, so those dimensions do not
     * narrow the match: the weight band alone identifies the rate.
     */
    private function rateFor(ContractData $contract, string $weight): ?RateData
    {
        foreach ($contract->rates as $rate) {
            if ($rate->chargeType !== null) {
                continue;
            }

            if ($rate->minWeightKg !== null && bccomp($weight, $rate->minWeightKg, 6) < 0) {
                continue;
            }

            if ($rate->maxWeightKg !== null && bccomp($weight, $rate->maxWeightKg, 6) > 0) {
                continue;
            }

            return $rate;
        }

        return null;
    }
}
