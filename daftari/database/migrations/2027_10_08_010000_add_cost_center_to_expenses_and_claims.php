<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Short explicit FK names: MySQL caps identifiers at 64 characters.
        Schema::table('expenses', function (Blueprint $table) {
            $table->foreignId('cost_center_id')->nullable()->after('project_id');
            $table->foreign('cost_center_id', 'exp_cost_center_fk')->references('id')->on('cost_centers')->nullOnDelete();
        });

        Schema::table('expense_claims', function (Blueprint $table) {
            $table->foreignId('cost_center_id')->nullable()->after('title');
            $table->foreign('cost_center_id', 'expcl_cost_center_fk')->references('id')->on('cost_centers')->nullOnDelete();
        });

        Schema::table('recurring_expenses', function (Blueprint $table) {
            $table->foreignId('cost_center_id')->nullable()->after('project_id');
            $table->foreign('cost_center_id', 'recexp_cost_center_fk')->references('id')->on('cost_centers')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->dropForeign('exp_cost_center_fk');
            $table->dropColumn('cost_center_id');
        });

        Schema::table('expense_claims', function (Blueprint $table) {
            $table->dropForeign('expcl_cost_center_fk');
            $table->dropColumn('cost_center_id');
        });

        Schema::table('recurring_expenses', function (Blueprint $table) {
            $table->dropForeign('recexp_cost_center_fk');
            $table->dropColumn('cost_center_id');
        });
    }
};
