<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('collection_summary', function (Blueprint $table) {
            $table->unsignedBigInteger('branch_id')->nullable()->after('collection_sum_id');
            $table->dropUnique('collection_summary_current_date_unique');
            $table->unique(['branch_id', 'current_date'], 'collection_summary_branch_current_date_unique');
        });
    }

    public function down(): void
    {
        Schema::table('collection_summary', function (Blueprint $table) {
            $table->dropUnique('collection_summary_branch_current_date_unique');
            $table->unique('current_date', 'collection_summary_current_date_unique');
            $table->dropColumn('branch_id');
        });
    }
};
