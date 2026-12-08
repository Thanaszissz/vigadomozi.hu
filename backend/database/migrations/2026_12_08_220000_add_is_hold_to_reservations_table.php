<?php

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Fizetés nélküli foglalás (később fizethető ki): a riportokban a közvetlen vásárlástól külön számít
        Schema::table('reservations', function (Blueprint $table) {
            $table->boolean('is_hold')->default(false)->index();
        });

        // A korábbi foglalások becsült besorolása: a lejárat nélküli függő és a lemondott (nem online fizetésű) foglalás fizetés nélküli
        DB::table('reservations')->where('status', 'PENDING')->whereNull('expires_at')->update(['is_hold' => true]);
        DB::table('reservations')->where('status', 'CANCELLED')->whereNull('payment_provider')->update(['is_hold' => true]);

        // A kifizetett foglalás akkor volt fizetés nélküli, ha az első jegye jóval (2 óránál később) a létrehozása után készült
        DB::table('reservations')->where('status', 'PAID')->orderBy('id')->chunkById(500, function ($rows) {
            foreach ($rows as $row) {
                $firstSold = DB::table('tickets')->where('reservation_id', $row->id)->min('sold_at');
                if ($firstSold && Carbon::parse($firstSold)->gt(Carbon::parse($row->created_at)->addHours(2))) {
                    DB::table('reservations')->where('id', $row->id)->update(['is_hold' => true]);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            $table->dropIndex(['is_hold']);
            $table->dropColumn('is_hold');
        });
    }
};
