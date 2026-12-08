<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Fekete lista: minden át nem vett (az előadás kezdete után sem kifizetett) foglalás egy-egy bejegyzés. A vásárlót az
        // e-mail címe azonosítja; a visszavont bejegyzés megmarad (dismissed_at), hogy ne keletkezzen újra.
        Schema::create('no_show_incidents', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('reservation_id')->unique();
            $table->string('email', 255)->index();
            $table->string('name', 255)->nullable();
            $table->string('phone', 64)->nullable();
            $table->unsignedBigInteger('showtime_id')->nullable();
            $table->string('program_title', 255)->nullable();
            $table->dateTime('showtime_starts_at')->nullable();
            $table->unsignedSmallInteger('seat_count')->default(0);
            $table->unsignedInteger('amount')->default(0);
            $table->dateTime('dismissed_at')->nullable();
            $table->timestamps();
        });

        // A korábbi (a bevezetés előtti) foglalásokat nem vesszük figyelembe: csak az ettől kezdődő előadásokat
        DB::table('settings')->updateOrInsert(
            ['key' => 'no_show_tracking_since'],
            ['value' => now()->toDateTimeString(), 'created_at' => now(), 'updated_at' => now()]
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('no_show_incidents');
        DB::table('settings')->where('key', 'no_show_tracking_since')->delete();
    }
};
