<?php

namespace Tests\Feature;

use App\Models\EmailTemplate;
use App\Models\Movie;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\Showtime;
use App\Models\Ticket;
use App\Services\EmailTemplateService;
use App\Services\OnlinePaymentService;
use App\Services\ReservationMailer;
use App\Services\SimplePayService;
use App\Services\TicketAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** A nyilvános foglalás kezelése a visszaigazoló e-mailben kapott hivatkozással: kifizetés vagy lemondás. */
class ReservationManageLinkTest extends TestCase
{
    use RefreshDatabase;

    private function heldReservation(array $seats = ['A-01']): Reservation
    {
        $now = now();
        $auditoriumId = DB::table('auditoria')->insertGetId(['name' => 'Terem', 'rows' => 3, 'columns' => 5, 'created_at' => $now, 'updated_at' => $now]);
        $movie = Movie::create(['title' => 'Film']);
        $showtime = Showtime::create([
            'movie_id' => $movie->id,
            'auditorium_id' => $auditoriumId,
            'starts_at' => $now->copy()->addDay(),
            'status' => 'active',
            'pricing_override_json' => ['rows' => ['A' => 2000]],
        ]);

        $id = $this->postJson("/api/showtimes/{$showtime->id}/hold", [
            'email' => 'vevo@example.com', 'name' => 'Teszt Vevő', 'phone' => '+36301234567', 'seatKeys' => $seats,
        ])->assertOk()->json('reservation.id');

        return Reservation::findOrFail($id);
    }

    public function test_only_the_link_key_unlocks_managing_a_pending_reservation(): void
    {
        $r = $this->heldReservation();

        $this->getJson("/api/reservations/{$r->id}")->assertOk()->assertJsonPath('can_manage', false);
        $this->getJson("/api/reservations/{$r->id}?k=rossz")->assertOk()->assertJsonPath('can_manage', false);
        $this->getJson("/api/reservations/{$r->id}?k=" . TicketAccess::manageKey($r->id))->assertOk()->assertJsonPath('can_manage', true);
    }

    public function test_customer_can_cancel_and_the_seats_are_released(): void
    {
        $r = $this->heldReservation();

        $this->postJson("/api/reservations/{$r->id}/cancel")->assertForbidden();
        $this->postJson("/api/reservations/{$r->id}/cancel?k=rossz")->assertForbidden();
        $this->assertSame('PENDING', $r->fresh()->status);

        $this->postJson("/api/reservations/{$r->id}/cancel?k=" . TicketAccess::manageKey($r->id))->assertOk()->assertJsonPath('status', 'cancelled');

        $this->assertSame('CANCELLED', $r->fresh()->status);
        $this->assertSame(0, DB::table('seat_locks')->where('reservation_id', $r->id)->count());
        $this->postJson("/api/reservations/{$r->id}/cancel?k=" . TicketAccess::manageKey($r->id))->assertStatus(409);

        // A felszabadult szék újra foglalható
        $this->postJson("/api/showtimes/{$r->showtime_id}/hold", [
            'email' => 'masik@example.com', 'name' => 'Másik Vevő', 'phone' => '+36301234567', 'seatKeys' => ['A-01'],
        ])->assertOk();
    }

    public function test_paid_reservation_and_running_online_payment_cannot_be_cancelled(): void
    {
        $paid = $this->heldReservation(['A-01']);
        $paid->update(['status' => 'PAID']);
        $this->postJson("/api/reservations/{$paid->id}/cancel?k=" . TicketAccess::manageKey($paid->id))->assertStatus(409);

        $paying = $this->heldReservation(['A-02']);
        Payment::create(['reservation_id' => $paying->id, 'provider' => SimplePayService::PROVIDER, 'order_ref' => 'VIG-TEST', 'status' => 'INIT', 'amount' => 2000, 'currency' => 'HUF']);
        $this->postJson("/api/reservations/{$paying->id}/cancel?k=" . TicketAccess::manageKey($paying->id))->assertStatus(409);
        $this->assertSame('PENDING', $paying->fresh()->status);
    }

    public function test_paying_a_held_reservation_issues_the_tickets_like_a_direct_purchase(): void
    {
        $r = $this->heldReservation(['A-01', 'A-02']);
        $payment = Payment::create(['reservation_id' => $r->id, 'provider' => SimplePayService::PROVIDER, 'order_ref' => 'VIG-TEST', 'status' => 'INIT', 'amount' => 4000, 'currency' => 'HUF']);

        $this->assertSame(OnlinePaymentService::STATUS_PAID, app(OnlinePaymentService::class)->markPaid($payment, '501234567'));

        $this->assertSame('PAID', $r->fresh()->status);
        $this->assertSame(2, Ticket::where('reservation_id', $r->id)->count());
    }

    public function test_confirmation_email_contains_the_manage_link(): void
    {
        $r = $this->heldReservation();
        $url = app(EmailTemplateService::class)->manageUrl($r->id);
        $this->assertStringContainsString("/checkout/{$r->id}?k=" . TicketAccess::manageKey($r->id), $url);

        $template = EmailTemplate::forKey('reservation_received');
        [, $html, $text] = app(EmailTemplateService::class)->compose($template->subject, $template->body, app(EmailTemplateService::class)->variablesFor($r));
        $this->assertStringContainsString(e($url), $html);
        $this->assertStringContainsString($url, $text);
    }

    public function test_link_is_appended_to_customized_templates_that_lack_it(): void
    {
        $mailer = app(ReservationMailer::class);
        $method = new \ReflectionMethod($mailer, 'bodyWithManageLink');

        $this->assertStringContainsString('{{foglalas_gomb}}', $method->invoke($mailer, 'reservation_received', '<p>Saját szöveg</p>'));
        $this->assertSame('<p>{{foglalas_link}}</p>', $method->invoke($mailer, 'reservation_received', '<p>{{foglalas_link}}</p>'));
        $this->assertSame('<p>x</p>', $method->invoke($mailer, 'tickets_paid', '<p>x</p>'));
    }
}
