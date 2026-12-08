<?php

use App\Services\EmailTemplateService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * A foglalás visszaigazolása kezelő gombot kap (online fizetés / lemondás). Csak a még nem szerkesztett
     * sablont cseréli; a kézzel módosítottakhoz nem nyúl (azokhoz a levélküldés a gombot a végére fűzi).
     */
    public function up(): void
    {
        if (!DB::getSchemaBuilder()->hasTable('email_templates')) {
            return;
        }

        $row = DB::table('email_templates')->where('key', 'reservation_received')->first();
        if (!$row) {
            return;
        }

        $normalize = fn(string $s) => preg_replace('/\s+/', ' ', trim(str_replace("\r", '', $s)));

        $new = EmailTemplateService::DEFAULTS['reservation_received']['body'];
        $oldBody = str_replace(
            [
                "\n{{foglalas_gomb}}",
                'A jegyeket az előadás előtt a mozi pénztárában is kifizetheti és átveheti, vagy online, bankkártyával az alábbi gombra kattintva (ekkor a jegyeket e-mailben elküldjük Önnek). Ha mégsem tud eljönni, ugyanitt le is mondhatja a foglalást, hogy a székeket mások is megvehessék. Kérjük, érkezzen legalább 15 perccel az előadás kezdete előtt.',
            ],
            [
                '',
                'A jegyeket az előadás előtt a mozi pénztárában tudja kifizetni és átvenni. Kérjük, érkezzen legalább 15 perccel az előadás kezdete előtt.',
            ],
            $new
        );

        if ($normalize((string) $row->body) === $normalize($oldBody)) {
            DB::table('email_templates')->where('key', 'reservation_received')->update(['body' => $new, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // Szándékosan üres: a sablonszövegek az admin felületen szerkeszthetők.
    }
};
