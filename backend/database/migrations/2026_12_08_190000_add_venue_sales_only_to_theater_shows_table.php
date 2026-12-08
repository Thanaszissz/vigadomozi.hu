<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // „Jegyértékesítés csak a Vigadóban!”: az időpont látszik, de online és a helyi pénztárban nem értékesíthető
        Schema::table('theater_shows', function (Blueprint $table) {
            $table->boolean('venue_sales_only')->default(false)->after('is_private');
        });
    }

    public function down(): void
    {
        Schema::table('theater_shows', function (Blueprint $table) {
            $table->dropColumn('venue_sales_only');
        });
    }
};
