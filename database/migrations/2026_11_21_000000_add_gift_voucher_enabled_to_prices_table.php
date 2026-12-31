<?php

use App\Models\Price;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prices', function (Blueprint $table) {
            $table->boolean('gift_voucher_enabled')->default(false);
        });

        Price::select('id', 'description', 'category')
            ->where('price', '>', 0)
            ->chunkById(200, function ($prices) {
                // Preserve the packages that were already offered for voucher purchase.
                $ids = $prices->filter(fn (Price $price) => ! $price->isTestPackage()
                    && $price->isCartBookableLessonPackage())->modelKeys();

                DB::table('prices')->whereIn('id', $ids)->update(['gift_voucher_enabled' => true]);
            });
    }

    public function down(): void
    {
        Schema::table('prices', function (Blueprint $table) {
            $table->dropColumn('gift_voucher_enabled');
        });
    }
};
