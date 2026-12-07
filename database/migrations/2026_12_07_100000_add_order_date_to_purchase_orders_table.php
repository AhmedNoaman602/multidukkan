<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// The supplier invoice's own date, picked on the New purchase form. Existing rows get the shop
// day they were entered on, computed in PHP because Cairo has summer time.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->date('order_date')->nullable()->after('total');
        });

        $timezone = config('app.business_timezone');

        DB::table('purchase_orders')->select('id', 'created_at')->chunkById(500, function ($rows) use ($timezone) {
            foreach ($rows as $row) {
                DB::table('purchase_orders')->where('id', $row->id)->update([
                    'order_date' => Carbon::parse($row->created_at, 'UTC')->setTimezone($timezone)->toDateString(),
                ]);
            }
        });

        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->date('order_date')->nullable(false)->change();
            $table->index(['tenant_id', 'order_date'], 'purchase_orders_tenant_date_idx');
        });
    }

    public function down(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->dropIndex('purchase_orders_tenant_date_idx');
            $table->dropColumn('order_date');
        });
    }
};
