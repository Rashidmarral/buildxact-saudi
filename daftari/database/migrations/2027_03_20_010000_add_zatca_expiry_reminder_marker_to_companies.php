<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            // "<certificate expiry date>:<stage>" of the last expiry warning sent,
            // so each stage is announced once per certificate.
            $table->string('zatca_expiry_reminded_for', 40)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('zatca_expiry_reminded_for');
        });
    }
};
