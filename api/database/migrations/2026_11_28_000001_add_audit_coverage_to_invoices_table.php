<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            // How much of the invoice the audit actually compared: the number of
            // lines at least one rule could judge, and the number of rules that
            // judged at least one line. Without these, "0 findings" is ambiguous
            // between "checked, all clean" and "nothing was compared" - the
            // worst possible failure for an audit tool.
            //
            // Nullable on purpose: rows audited before these columns existed are
            // "not measured", which must not be read as "0 lines compared".
            $table->unsignedInteger('lines_evaluated')->nullable()->after('audited_at');
            $table->unsignedInteger('rules_evaluated')->nullable()->after('lines_evaluated');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn(['lines_evaluated', 'rules_evaluated']);
        });
    }
};
