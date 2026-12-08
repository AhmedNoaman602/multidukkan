<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supplier_payments', function (Blueprint $table) {
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        DB::table('supplier_payments')->whereNotNull('deleted_at')->delete();

        Schema::table('supplier_payments', function (Blueprint $table) {
            $table->dropSoftDeletes();
        });
    }
};
