<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contracts', function (Blueprint $table): void {
            $table->foreignId('organization_id')->nullable()->change();
        });

        Schema::table('contract_rates', function (Blueprint $table): void {
            $table->foreignId('organization_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (
            DB::table('contracts')->whereNull('organization_id')->exists()
            || DB::table('contract_rates')->whereNull('organization_id')->exists()
        ) {
            throw new RuntimeException(
                'Global contracts cannot be reverted safely. Restore the pre-migration database backup first.',
            );
        }

        Schema::table('contract_rates', function (Blueprint $table): void {
            $table->foreignId('organization_id')->nullable(false)->change();
        });

        Schema::table('contracts', function (Blueprint $table): void {
            $table->foreignId('organization_id')->nullable(false)->change();
        });
    }
};
