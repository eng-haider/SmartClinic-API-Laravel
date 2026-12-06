<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Name fragments of the implant categories clinics already have. The chart
     * recognized implants by these names before the flag existed.
     */
    private const IMPLANT_NAMES = ['%implant%', '%زرع%', '%زراع%', '%چاندن%ددان%'];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Already there (database copied from another clinic): its flags came with it,
        // and flagging again could undo a category the clinic unflagged by hand
        if (Schema::hasColumn('case_categories', 'is_implant')) {
            return;
        }

        Schema::table('case_categories', function (Blueprint $table) {
            $table->boolean('is_implant')->default(0)->after('is_orthodontic');
        });

        // Flag the dental categories named like implants, so the teeth chart
        // keeps showing the implants it showed before. A beauty category such
        // as "زراعة شعر" (hair transplant) is not a dental implant.
        DB::table('case_categories')
            ->where(fn (Builder $query) => $query->where('category_type', 'dental')->orWhereNull('category_type'))
            ->where(function (Builder $query) {
                foreach (['name', 'name_ar', 'name_en'] as $column) {
                    if (! Schema::hasColumn('case_categories', $column)) {
                        continue;
                    }
                    foreach (self::IMPLANT_NAMES as $pattern) {
                        $query->orWhereRaw("LOWER({$column}) LIKE ?", [$pattern]);
                    }
                }
            })
            ->update(['is_implant' => 1]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('case_categories', function (Blueprint $table) {
            $table->dropColumn('is_implant');
        });
    }
};
