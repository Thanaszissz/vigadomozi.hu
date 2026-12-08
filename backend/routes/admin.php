<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Admin\AuditoriumController;
use App\Http\Controllers\Admin\MovieAdminController;
use App\Http\Controllers\Admin\ShowtimeAdminController;
use App\Http\Controllers\Admin\CatalogImportController;
use App\Http\Controllers\Admin\ReservationAdminController;
use App\Http\Controllers\Admin\ReportController;
use App\Http\Controllers\Admin\SalesStatsController;
use App\Http\Controllers\Admin\UserAdminController;
use App\Http\Controllers\Admin\TheaterShowAdminController;
use App\Http\Controllers\Admin\PosController;
use App\Http\Controllers\Admin\TicketAdminController;
use App\Http\Controllers\Admin\TicketVoidController;
use App\Http\Controllers\Admin\ActivityLogController;
use App\Http\Controllers\Admin\EmailTemplateController;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Admin\BackupController;
use App\Http\Controllers\Admin\SimplePaySettingsController;
use App\Http\Controllers\Admin\NavController;
use App\Http\Controllers\Admin\CustomerAdminController;
use App\Http\Controllers\Admin\SzamlazzSettingsController;
use App\Http\Controllers\Admin\InvoiceController;
use App\Http\Controllers\Admin\ExtraServiceController;
use App\Http\Controllers\Admin\TestModeController;
use App\Http\Controllers\Admin\MaintenanceController;
use App\Http\Controllers\Admin\AnalyticsSettingsController;
use App\Http\Controllers\Admin\CatalogResetController;
use App\Http\Controllers\Admin\NoShowController;
use App\Http\Controllers\Admin\ShowtimeOccupancyController;
use App\Http\Controllers\Admin\ReservationActivityController;

// A jogosultságokat a szerepkörök adják (App\Support\Roles); minden csoport a megfelelő jogot követeli meg.

// Felhasználók és szerepkörök (csak adminisztrátor)
Route::middleware('permission:users.manage')->group(function () {
    Route::get('roles', [UserAdminController::class, 'roles']);
    Route::apiResource('users', UserAdminController::class);
});

// Vásárlók (vezető, adminisztrátor)
Route::middleware('permission:customers.manage')->group(function () {
    Route::apiResource('customers', CustomerAdminController::class);
});

// Fekete lista: a lefoglalt jegyet át nem vevő nézők (vezető, adminisztrátor)
Route::middleware('permission:blacklist.manage')->group(function () {
    Route::get('blacklist', [NoShowController::class, 'index']);
    Route::post('blacklist/incidents/{incident}/dismiss', [NoShowController::class, 'dismiss'])->whereNumber('incident');
    Route::post('blacklist/remove', [NoShowController::class, 'remove']);
});

// Program: filmek, színházi előadások, előadások, termek (vezető, adminisztrátor)
Route::middleware('permission:catalog.manage')->group(function () {
    Route::apiResource('auditoria', AuditoriumController::class);
    Route::get('auditoria/{auditorium}/seats', [AuditoriumController::class, 'getSeats']);
    Route::put('auditoria/{auditorium}/seats', [AuditoriumController::class, 'updateSeats']);

    Route::apiResource('movies-admin', MovieAdminController::class)
        ->parameters(['movies-admin' => 'movie']);
    Route::post('movies-admin/{movie}/upload', [MovieAdminController::class, 'uploadPoster']);

    Route::apiResource('theater-shows-admin', TheaterShowAdminController::class)
        ->parameters(['theater-shows-admin' => 'theater_show']);
    Route::post('theater-shows-admin/{theater_show}/upload', [TheaterShowAdminController::class, 'uploadPoster']);

    Route::apiResource('showtimes-admin', ShowtimeAdminController::class)
        ->parameters(['showtimes-admin' => 'showtime']);

    // Filmek és előadások tömeges feltöltése JSON-ból
    Route::get('catalog-import/sample', [CatalogImportController::class, 'sample']);
    Route::post('catalog-import', [CatalogImportController::class, 'import']);
});

// Foglalások kezelése és kifizetése (pénztáros, vezető, adminisztrátor)
Route::middleware('permission:reservations.manage')->group(function () {
    Route::get('reservations', [ReservationAdminController::class, 'index']);
    Route::get('reservations/grouped', [ReservationAdminController::class, 'grouped']);
    Route::post('reservations/{reservation}/start-payment', [ReservationAdminController::class, 'startPayment']);
    Route::delete('reservations/{reservation}', [ReservationAdminController::class, 'destroy']);
    Route::get('showtimes/{showtime}/reservations', [ReservationAdminController::class, 'index']);
});

// Riportok és exportok (vezető, adminisztrátor)
Route::middleware('permission:reports.view')->group(function () {
    Route::get('showtimes/{showtime}/reservations/export', [ReservationAdminController::class, 'export']);
    Route::get('reports/daily', [ReportController::class, 'dailyReport']);
    Route::get('reports/sales', [SalesStatsController::class, 'sales']);
    Route::get('reports/showtimes', [ShowtimeOccupancyController::class, 'index']);
    Route::get('reports/reservation-activity', [ReservationActivityController::class, 'index']);
});

// Helyszíni jegyeladás (pénztáros, vezető, adminisztrátor)
Route::middleware('permission:pos.sell')->group(function () {
    Route::post('pos/sell', [PosController::class, 'sell']);
    Route::post('pos/sell-multi', [PosController::class, 'sellMulti']);
    Route::post('pos/hold', [PosController::class, 'hold']);
    Route::get('pos/customers', [PosController::class, 'searchCustomers']);
    Route::get('pos/reservations/search', [PosController::class, 'searchReservations']);

    // Egyéb szolgáltatások (Sárkányvár, Néprajzi gyűjtemények, élménykártya stb.) értékesítése nyugtával
    Route::get('pos/services', [PosController::class, 'services']);
    Route::post('pos/services/sell', [PosController::class, 'sellServices'])->middleware('throttle:60,1');
    Route::get('pos/services/tickets', [PosController::class, 'serviceTickets']);

    // ÁFÁS számla kiállítása a kifizetett helyszíni foglaláshoz (Számlázz.hu)
    Route::get('pos/invoicing', [InvoiceController::class, 'status']);
    Route::get('pos/reservations/{reservation}/invoice', [InvoiceController::class, 'show'])->whereNumber('reservation');
    Route::post('pos/reservations/{reservation}/invoice', [InvoiceController::class, 'issue'])->whereNumber('reservation')->middleware('throttle:30,1,invoice-issue');
    Route::get('pos/invoices/{invoice}/pdf', [InvoiceController::class, 'pdf'])->whereNumber('invoice');
    Route::post('pos/reservations/{reservation}/pay', [PosController::class, 'payReservation']);
    Route::put('pos/reservations/{reservation}', [PosController::class, 'updateReservation']);
    Route::delete('pos/reservations/{reservation}', [ReservationAdminController::class, 'destroy']);
    Route::get('pos/showtimes/{showtime}/tickets', [TicketVoidController::class, 'index']);
    Route::post('pos/tickets/{ticket}/move', [TicketVoidController::class, 'move'])->whereNumber('ticket');
    Route::get('pos/reservations/{reservation}/tickets', [PosController::class, 'reservationTickets']);
});

// Eladott jegy sztornózása (pénztáros, vezető, adminisztrátor)
Route::middleware('permission:tickets.void')->group(function () {
    Route::post('pos/tickets/{ticket}/void', [TicketVoidController::class, 'void'])->whereNumber('ticket');
});

// Beállítások: jegyszámozás (csak adminisztrátor; a módosítás jelszóval és kétlépcsős megerősítéssel védett)
Route::middleware('permission:settings.manage')->group(function () {
    // Teszt üzem jelzés a nyilvános oldal tetején
    Route::get('settings/test-mode', [TestModeController::class, 'show']);
    Route::put('settings/test-mode', [TestModeController::class, 'update']);

    // Karbantartás mód: a nyilvános oldal elérhetetlenné tétele rendszerfrissítéskor
    Route::get('settings/maintenance', [MaintenanceController::class, 'show']);
    Route::put('settings/maintenance', [MaintenanceController::class, 'update']);

    // Webes mérés (Google Tag Manager, GA4, Meta): a dataLayer események paraméterei
    Route::get('settings/analytics', [AnalyticsSettingsController::class, 'show']);
    Route::put('settings/analytics', [AnalyticsSettingsController::class, 'update'])->middleware('throttle:20,1');

    Route::get('settings/ticket-numbering', [SettingsController::class, 'ticketNumbering']);
    Route::post('settings/ticket-numbering/prepare', [SettingsController::class, 'prepareTicketNumbering'])->middleware('throttle:10,1');
    Route::post('settings/ticket-numbering/apply', [SettingsController::class, 'applyTicketNumbering'])->middleware('throttle:10,1');
    Route::post('settings/catalog-reset/prepare', [CatalogResetController::class, 'prepare'])->middleware('throttle:5,1');
    Route::post('settings/catalog-reset/apply', [CatalogResetController::class, 'apply'])->middleware('throttle:10,1');

    // NAV nyugtaadat-szolgáltatás (KOBAK): kapcsolati adatok, napi automatikus és kézi beküldés
    Route::get('settings/nav', [NavController::class, 'show']);
    Route::put('settings/nav', [NavController::class, 'update'])->middleware('throttle:20,1,nav-save');
    Route::put('settings/nav/schedule', [NavController::class, 'updateSchedule']);
    Route::post('settings/nav/test', [NavController::class, 'test'])->middleware('throttle:20,1,nav-test');
    Route::post('settings/nav/software', [NavController::class, 'registerSoftware'])->middleware('throttle:10,1,nav-software');
    Route::get('settings/nav/preview', [NavController::class, 'preview']);
    Route::post('settings/nav/send/prepare', [NavController::class, 'prepareSend'])->middleware('throttle:15,1,nav-prepare');
    Route::post('settings/nav/send/apply', [NavController::class, 'applySend'])->middleware('throttle:15,1,nav-apply');

    // OTP SimplePay online fizetés: kapcsolati adatok, kapcsolat-ellenőrzés
    Route::get('settings/simplepay', [SimplePaySettingsController::class, 'show']);
    Route::put('settings/simplepay', [SimplePaySettingsController::class, 'update'])->middleware('throttle:20,1');
    Route::post('settings/simplepay/test', [SimplePaySettingsController::class, 'test'])->middleware('throttle:10,1');

    // Egyéb szolgáltatások (Sárkányvár, Néprajzi gyűjtemények, élménykártya stb.) árai
    Route::apiResource('settings/extra-services', ExtraServiceController::class)
        ->only(['index', 'store', 'update', 'destroy'])
        ->parameters(['extra-services' => 'extra_service']);

    // Számlázz.hu számlázás: Számla Agent kulcs, ÁFA kulcs, kapcsolat-ellenőrzés
    Route::get('settings/szamlazz', [SzamlazzSettingsController::class, 'show']);
    Route::put('settings/szamlazz', [SzamlazzSettingsController::class, 'update'])->middleware('throttle:20,1,szamlazz-save');
    Route::post('settings/szamlazz/test', [SzamlazzSettingsController::class, 'test'])->middleware('throttle:10,1,szamlazz-test');

    // Biztonsági mentés: teljes adatbázis-mentés, letöltés, feltöltés, ütemezés, többszörösen védett visszatöltés
    Route::get('settings/backups', [BackupController::class, 'index']);
    Route::post('settings/backups', [BackupController::class, 'store'])->middleware('throttle:10,1');
    Route::post('settings/backups/upload', [BackupController::class, 'upload'])->middleware('throttle:10,1');
    Route::put('settings/backups/schedule', [BackupController::class, 'updateSchedule']);
    Route::get('settings/backups/{id}/download', [BackupController::class, 'download'])->where('id', '[A-Za-z0-9_\-]+');
    Route::delete('settings/backups/{id}', [BackupController::class, 'destroy'])->where('id', '[A-Za-z0-9_\-]+');
    Route::post('settings/backups/{id}/restore/prepare', [BackupController::class, 'prepareRestore'])->where('id', '[A-Za-z0-9_\-]+')->middleware('throttle:10,1');
    Route::post('settings/backups/{id}/restore/apply', [BackupController::class, 'applyRestore'])->where('id', '[A-Za-z0-9_\-]+')->middleware('throttle:10,1');
});

// E-mail sablonok (vezető, adminisztrátor)
Route::middleware('permission:email.manage')->group(function () {
    Route::get('email-templates', [EmailTemplateController::class, 'index']);
    Route::put('email-templates/{key}', [EmailTemplateController::class, 'update']);
    Route::post('email-templates/{key}/reset', [EmailTemplateController::class, 'reset']);
    Route::post('email-templates/{key}/preview', [EmailTemplateController::class, 'preview']);
    Route::post('email-templates/{key}/test', [EmailTemplateController::class, 'test']);
});

// Tevékenységnapló (csak adminisztrátor; csak olvasható, törlés/módosítás nincs)
Route::middleware('permission:activity.view')->group(function () {
    Route::get('activity-logs/meta', [ActivityLogController::class, 'meta']);
    Route::get('activity-logs', [ActivityLogController::class, 'index']);
});
// A böngészőből bejelentett események (nyomtatás) bármely bejelentkezett felhasználótól jöhetnek
Route::post('activity-logs/event', [ActivityLogController::class, 'clientEvent']);

// Napi zárás és eladási napló: a pénztáros csak a saját eladásait látja, a vezető mindenkiét
Route::middleware('permission:daily_close.view')->group(function () {
    Route::get('tickets/daily-close', [TicketAdminController::class, 'dailyClose']);
    Route::get('tickets/sales-log', [TicketAdminController::class, 'salesLog']);
});

// Egy nap előadásainak teljes jegyeladása és CSV exportja (vezető, adminisztrátor)
Route::middleware('permission:daily_close.all')->group(function () {
    Route::get('tickets/showtime-day', [TicketAdminController::class, 'showtimeDay']);
    Route::get('tickets/showtime-day/export', [TicketAdminController::class, 'showtimeDayExport']);
});

// Eladott jegyek évenkénti archívuma (vezető, adminisztrátor)
Route::middleware('permission:tickets.archive')->group(function () {
    Route::get('tickets/years', [TicketAdminController::class, 'years']);
    Route::get('tickets/export', [TicketAdminController::class, 'export']);
    Route::get('tickets/export-pdf', [TicketAdminController::class, 'exportPdf']);
    Route::get('tickets', [TicketAdminController::class, 'index']);
    Route::get('tickets/{ticket}', [TicketAdminController::class, 'show'])->whereNumber('ticket');
});
