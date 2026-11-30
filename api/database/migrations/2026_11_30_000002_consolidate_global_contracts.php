<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            $carriers = DB::table('carriers')
                ->join('contracts', 'contracts.carrier_id', '=', 'carriers.id')
                ->select('carriers.id', 'carriers.code')
                ->distinct()
                ->orderBy('carriers.id')
                ->get();

            foreach ($carriers as $carrier) {
                $contracts = DB::table('contracts')
                    ->where('carrier_id', $carrier->id)
                    ->orderByRaw("CASE WHEN name LIKE '% Default' THEN 0 WHEN name LIKE '%Opsera%' THEN 1 ELSE 2 END")
                    ->orderBy('id')
                    ->get();

                if ($contracts->isEmpty()) {
                    continue;
                }

                $keeper = $contracts->first();
                $loserIds = $contracts->skip(1)->pluck('id')->all();
                $invoiceCount = $loserIds === []
                    ? 0
                    : DB::table('invoices')->whereIn('contract_id', $loserIds)->count();
                $shipmentCount = $loserIds === []
                    ? 0
                    : DB::table('shipments')->whereIn('contract_id', $loserIds)->count();
                $deleteContracts = $contracts->skip(1)
                    ->map(fn ($contract) => ['id' => $contract->id, 'name' => $contract->name])
                    ->values()
                    ->all();

                Log::notice('Consolidating global carrier contracts', [
                    'carrier_id' => $carrier->id,
                    'carrier_code' => $carrier->code,
                    'keeper_contract_id' => $keeper->id,
                    'keeper_contract_name' => $keeper->name,
                    'delete_contracts' => $deleteContracts,
                    'invoices_to_repoint' => $invoiceCount,
                    'shipments_to_repoint' => $shipmentCount,
                ]);

                if ($loserIds !== []) {
                    DB::table('invoices')
                        ->whereIn('contract_id', $loserIds)
                        ->update(['contract_id' => $keeper->id]);

                    DB::table('shipments')
                        ->whereIn('contract_id', $loserIds)
                        ->update(['contract_id' => $keeper->id]);

                    DB::table('contracts')->whereIn('id', $loserIds)->delete();
                }

                DB::table('contracts')
                    ->where('id', $keeper->id)
                    ->update(['organization_id' => null]);

                DB::table('contract_rates')
                    ->where('contract_id', $keeper->id)
                    ->update(['organization_id' => null]);
            }
        });
    }

    public function down(): void
    {
        throw new RuntimeException(
            'Contract consolidation deletes duplicate rate cards and cannot be reversed from SQL alone. Restore the pre-migration database backup.',
        );
    }
};
