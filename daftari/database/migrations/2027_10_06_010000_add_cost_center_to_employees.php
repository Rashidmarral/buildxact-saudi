<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            // Optional: the cost centre (department, project or branch) this
            // person's payroll cost is booked to. Left empty, payroll posts
            // exactly as before.
            $table->foreignId('cost_center_id')->nullable()->after('department')
                ->constrained('cost_centers', 'id', 'employees_cost_center_fk')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dropForeign('employees_cost_center_fk');
            $table->dropColumn('cost_center_id');
        });
    }
};
