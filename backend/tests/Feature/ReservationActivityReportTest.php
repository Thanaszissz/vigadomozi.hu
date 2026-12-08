<?php

namespace Tests\Feature;

use App\Models\Movie;
use App\Models\Reservation;
use App\Models\Showtime;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Foglalások és kifizetések riport: az adott napon foglalt és kifizetett jegyek, nap / hét / hónap / év szerint. */
class ReservationActivityReportTest extends TestCase
{
    use RefreshDatabase;

    private function showtime(): Showtime
    {
        $now = now();
        $auditoriumId = DB::table('auditoria')->insertGetId(['name' => 'Terem', 'rows' => 3, 'columns' => 5, 'created_at' => $now, 'updated_at' => $now]);
        $movie = Movie::create(['title' => 'Film']);

        return Showtime::create([
            'movie_id' => $movie->id,
            'auditorium_id' => $auditoriumId,
            'starts_at' => $now->copy()->addDays(2),
            'status' => 'active',
            'pricing_override_json' => ['rows' => ['A' => 2000]],
        ]);
    }

    private function manager(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => Roles::MANAGER]), ['admin:access']);
    }

    private function today(): string
    {
        return now()->setTimezone('Europe/Budapest')->toDateString();
    }

    private function publicHold(Showtime $showtime, array $seats): int
    {
        return (int) $this->postJson("/api/showtimes/{$showtime->id}/hold", [
            'email' => 'vevo@example.com', 'name' => 'Teszt Vevő', 'phone' => '+36301234567', 'seatKeys' => $seats,
        ])->assertOk()->json('reservation.id');
    }

    public function test_holds_are_counted_as_booked_and_paid_tickets_as_paid(): void
    {
        $this->manager();
        $showtime = $this->showtime();

        $heldId = $this->publicHold($showtime, ['A-01', 'A-02']);
        $this->postJson('/api/pos/hold', ['showtime_id' => $showtime->id, 'seatKeys' => ['A-03'], 'customer_name' => 'Kiss Pál', 'customer_phone' => '+36301234567'])->assertCreated();
        $this->postJson('/api/pos/sell', ['showtime_id' => $showtime->id, 'seatKeys' => ['A-04', 'A-05'], 'payment_method' => 'cash'])->assertCreated();

        $report = $this->getJson('/api/reports/reservation-activity?period=day&date=' . $this->today())->assertOk()
            ->assertJsonPath('summary.booked_reservations', 2)
            ->assertJsonPath('summary.booked_tickets', 3)
            ->assertJsonPath('summary.paid_total', 2)
            ->assertJsonPath('summary.paid_from_holds', 0);
        $this->assertCount(1, $report->json('rows'));

        // A foglalás kifizetése: a jegyek foglalásból fizetettnek számítanak
        $this->postJson("/api/pos/reservations/{$heldId}/pay", ['payment_method' => 'cash'])->assertSuccessful();

        $this->getJson('/api/reports/reservation-activity?period=day&date=' . $this->today())->assertOk()
            ->assertJsonPath('summary.booked_tickets', 3)
            ->assertJsonPath('summary.paid_total', 4)
            ->assertJsonPath('summary.paid_from_holds', 2);
    }

    public function test_partly_paid_hold_keeps_its_hold_flag_and_online_cart_is_not_a_hold(): void
    {
        $this->manager();
        $showtime = $this->showtime();

        $heldId = $this->publicHold($showtime, ['A-01', 'A-02', 'A-03']);
        $this->postJson("/api/pos/reservations/{$heldId}/pay", ['payment_method' => 'cash', 'seat_keys' => ['A-01']])->assertSuccessful();

        $this->postJson("/api/showtimes/{$showtime->id}/lock", [
            'email' => 'kosar@example.com', 'name' => 'Kosár', 'phone' => '+36301234567', 'seatKeys' => ['A-05'],
        ])->assertCreated();

        $this->assertSame(2, Reservation::where('is_hold', true)->count());
        $this->getJson('/api/reports/reservation-activity?period=day&date=' . $this->today())->assertOk()
            ->assertJsonPath('summary.paid_from_holds', 1)
            ->assertJsonPath('summary.booked_reservations', 2);
    }

    public function test_periods_group_by_day_or_month_and_filter_by_date(): void
    {
        $this->manager();
        $showtime = $this->showtime();
        $this->publicHold($showtime, ['A-01']);
        $yesterday = $this->publicHold($showtime, ['A-02']);
        Reservation::whereKey($yesterday)->update(['created_at' => now()->subDay()]);

        $today = $this->today();
        $this->getJson("/api/reports/reservation-activity?period=day&date={$today}")->assertOk()->assertJsonPath('summary.booked_tickets', 1);

        $week = $this->getJson("/api/reports/reservation-activity?period=week&date={$today}")->assertOk();
        $this->assertCount(7, $week->json('rows'));
        $this->assertSame('day', $week->json('group'));
        $this->assertLessThanOrEqual(2, $week->json('summary.booked_tickets'));

        $year = $this->getJson("/api/reports/reservation-activity?period=year&date={$today}")->assertOk();
        $this->assertSame('month', $year->json('group'));
        $this->assertCount(12, $year->json('rows'));
        $this->assertSame(2, $year->json('summary.booked_tickets'));

        $this->getJson('/api/reports/reservation-activity?period=month&date=' . now()->subYears(3)->toDateString())->assertOk()->assertJsonPath('summary.booked_tickets', 0);
    }

    public function test_validation_and_permission(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => Roles::CASHIER]), ['admin:access']);
        $this->getJson('/api/reports/reservation-activity?period=day&date=2026-01-01')->assertForbidden();

        $this->manager();
        $this->getJson('/api/reports/reservation-activity?period=decade&date=2026-01-01')->assertStatus(422);
    }
}
