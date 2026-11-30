<?php

namespace Tests\Feature;

use App\Models\Carrier;
use App\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class GlobalContractConsolidationTest extends TestCase
{
    use RefreshDatabase;

    public function test_preview_is_read_only_and_consolidation_repoints_before_deleting(): void
    {
        $carrier = Carrier::create([
            'code' => 'UPS',
            'name' => 'United Parcel Service',
        ]);
        $firstOrganization = $this->organization('First Customer');
        $secondOrganization = $this->organization('Second Customer');
        $timestamps = ['created_at' => now(), 'updated_at' => now()];

        $opseraId = DB::table('contracts')->insertGetId([
            'organization_id' => $firstOrganization->id,
            'carrier_id' => $carrier->id,
            'name' => 'Opsera / UPS 2026',
            'effective_from' => '2026-01-01',
            'effective_to' => '2026-12-31',
            'dim_divisor' => 5000,
            ...$timestamps,
        ]);
        $defaultId = DB::table('contracts')->insertGetId([
            'organization_id' => $secondOrganization->id,
            'carrier_id' => $carrier->id,
            'name' => 'United Parcel Service Default',
            'effective_from' => '2026-01-01',
            'effective_to' => null,
            'dim_divisor' => 5000,
            ...$timestamps,
        ]);

        foreach ([[$opseraId, $firstOrganization->id, 7000], [$defaultId, $secondOrganization->id, 950]] as [$contractId, $organizationId, $rateCents]) {
            DB::table('contract_rates')->insert([
                'organization_id' => $organizationId,
                'contract_id' => $contractId,
                'service_level' => 'GROUND',
                'zone' => 'US',
                'min_weight_kg' => '0.00',
                'max_weight_kg' => '1.00',
                'rate_cents' => $rateCents,
                'charge_type' => null,
                ...$timestamps,
            ]);
        }

        $invoiceIds = [];
        $shipmentIds = [];

        foreach ([$firstOrganization, $secondOrganization] as $index => $organization) {
            $invoiceIds[] = DB::table('invoices')->insertGetId([
                'organization_id' => $organization->id,
                'carrier_id' => $carrier->id,
                'contract_id' => $opseraId,
                'invoice_number' => 'INV-'.$index,
                'invoice_date' => '2026-02-01',
                'currency' => 'USD',
                'total_cents' => 10000,
                'status' => 'audited',
                'source_file' => null,
                ...$timestamps,
            ]);
            $shipmentIds[] = DB::table('shipments')->insertGetId([
                'organization_id' => $organization->id,
                'carrier_id' => $carrier->id,
                'contract_id' => $opseraId,
                'tracking_number' => 'TRACK-'.$index,
                'service_level' => 'GROUND',
                'ship_date' => '2026-01-31',
                'origin_zip' => '90001',
                'destination_zip' => '10001',
                'actual_weight_kg' => '0.80',
                'length_cm' => '20.00',
                'width_cm' => '15.00',
                'height_cm' => '15.00',
                ...$timestamps,
            ]);
        }

        $this->artisan('contracts:consolidation-preview')
            ->expectsOutputToContain('Delete Count')
            ->expectsOutputToContain('Invoices to Repoint')
            ->expectsOutputToContain('Shipments to Repoint')
            ->expectsOutputToContain('Opsera / UPS 2026')
            ->assertExitCode(0);

        $this->assertSame(2, DB::table('contracts')->where('carrier_id', $carrier->id)->count());
        $this->assertSame(2, DB::table('invoices')->whereIn('id', $invoiceIds)->where('contract_id', $opseraId)->count());
        $this->assertSame(2, DB::table('shipments')->whereIn('id', $shipmentIds)->where('contract_id', $opseraId)->count());

        $migration = require database_path('migrations/2026_11_30_000002_consolidate_global_contracts.php');
        $migration->up();

        $this->assertSame(1, DB::table('contracts')->where('carrier_id', $carrier->id)->count());
        $this->assertDatabaseHas('contracts', [
            'id' => $defaultId,
            'organization_id' => null,
            'name' => 'United Parcel Service Default',
        ]);
        $this->assertDatabaseMissing('contracts', ['id' => $opseraId]);
        $this->assertDatabaseHas('contract_rates', [
            'contract_id' => $defaultId,
            'organization_id' => null,
            'rate_cents' => 950,
        ]);
        $this->assertDatabaseMissing('contract_rates', [
            'contract_id' => $opseraId,
            'rate_cents' => 7000,
        ]);

        foreach ($invoiceIds as $invoiceId) {
            $this->assertDatabaseHas('invoices', ['id' => $invoiceId, 'contract_id' => $defaultId]);
        }

        foreach ($shipmentIds as $shipmentId) {
            $this->assertDatabaseHas('shipments', ['id' => $shipmentId, 'contract_id' => $defaultId]);
        }
    }

    private function organization(string $name): Organization
    {
        return Organization::create([
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(6)),
        ]);
    }
}
