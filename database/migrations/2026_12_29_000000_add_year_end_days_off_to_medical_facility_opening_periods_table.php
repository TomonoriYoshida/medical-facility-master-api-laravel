<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The facility's days off around the new year, a bit per date (bit 0 =
     * 12/25 .. bit 15 = 1/9, App\Services\MedicalInfoNet\YearEndDaysOff),
     * read by the list API's open_at. The index that covers the filter gets
     * the column too, so that it keeps covering it. 0 until the next
     * facilities:assign-opening-hours.
     */
    public function up(): void
    {
        Schema::table('medical_facility_opening_periods', function (Blueprint $table) {
            $table->unsignedSmallInteger('year_end_days_off')->default(0)->after('weeks');
        });

        Schema::table('medical_facility_opening_periods', function (Blueprint $table) {
            $table->index(['day', 'opens', 'closes', 'weeks', 'year_end_days_off', 'medical_facility_id'], 'medical_facility_opening_periods_open_at_index');
            $table->dropIndex('medical_facility_opening_periods_day_opens_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('medical_facility_opening_periods', function (Blueprint $table) {
            $table->index(['day', 'opens', 'closes', 'weeks', 'medical_facility_id'], 'medical_facility_opening_periods_day_opens_index');
            $table->dropIndex('medical_facility_opening_periods_open_at_index');
        });

        Schema::table('medical_facility_opening_periods', function (Blueprint $table) {
            $table->dropColumn('year_end_days_off');
        });
    }
};
