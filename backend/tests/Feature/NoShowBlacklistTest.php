<?php

namespace Tests\Feature;

use App\Models\NoShowIncident;
use App\Models\Movie;
use App\Models\Reservation;
use App\Models\Setting;
use App\Models\Showtime;
use App\Models\User;
use App\Services\NoShowService;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Fekete lista: a lefoglalt, de át nem vett jegyek gyűjtése és a notórius jegy át nem vevők jelzése. */
class NoShowBlacklistTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::updateOrCreate(['key' => 'no_show_tracking_since'], ['value' => now()->subYear()->toDateTimeString()]);
    }

    private function showtime(array $attributes = []): Showtime
    {
        $now = now();
        $auditoriumId = DB::table('auditoria')->insertGetId(['name' => 'Terem', 'rows' => 3, 'columns' => 5, 'created_at' => $now, 'updated_at' => $now]);
        $movie = Movie::create(['title' => 'Film']);

        return Showtime::create($attributes + [
            'movie_id' => $movie->id,
            'auditorium_id' => $auditoriumId,
            'starts_at' => $now->copy()->addDay(),
            'status' => 'active',
            'pricing_override_json' => ['rows' => ['A' => 2000]],
        ]);
    }

    private function hold(Showtime $showtime, string $seat, string $email = 'vevo@example.com'): Reservation
    {
        $id = $this->postJson("/api/showtimes/{$showtime->id}/hold", [
            'email' => $email, 'name' => 'Teszt Vevő', 'phone' => '+36301234567', 'seatKeys' => [$seat],
        ])->assertOk()->json('reservation.id');

        return Reservation::findOrFail($id);
    }

    private function startedHoursAgo(Showtime $showtime, int $hours = 2): void
    {
        $showtime->update(['starts_at' => now()->subHours($hours)]);
    }

    public function test_unpaid_reservation_is_recorded_once_after_the_showtime(): void
    {
        $showtime = $this->showtime();
        $reservation = $this->hold($showtime, 'A-01', 'Vevo@Example.com');

        // Az előadás előtt még nem számít
        $this->assertSame(0, app(NoShowService::class)->sync(true));

        $this->startedHoursAgo($showtime);
        $this->assertSame(1, app(NoShowService::class)->sync(true));
        $this->assertSame(0, app(NoShowService::class)->sync(true));

        $incident = NoShowIncident::firstOrFail();
        $this->assertSame($reservation->id, $incident->reservation_id);
        $this->assertSame('vevo@example.com', $incident->email);
        $this->assertSame('Teszt Vevő', $incident->name);
        $this->assertSame('+36301234567', $incident->phone);
        $this->assertSame(1, $incident->seat_count);
        $this->assertSame(2000, $incident->amount);
    }

    public function test_paid_cancelled_recent_walk_in_old_and_inactive_reservations_are_not_counted(): void
    {
        $abandoned = $this->showtime();
        $this->postJson("/api/showtimes/{$abandoned->id}/lock", [
            'email' => 'kosar@example.com', 'name' => 'Kosár Elhagyó', 'phone' => '+36301234567', 'seatKeys' => ['A-05'],
        ])->assertCreated();
        $this->startedHoursAgo($abandoned);

        $showtime = $this->showtime();
        $this->hold($showtime, 'A-01')->update(['status' => 'PAID']);
        $this->hold($showtime, 'A-02')->update(['status' => 'CANCELLED']);
        $this->hold($showtime, 'A-03', 'helyszini@vigadojegy.hu');
        $this->startedHoursAgo($showtime);

        $recent = $this->showtime();
        $this->hold($recent, 'A-01');
        $recent->update(['starts_at' => now()->subMinutes(10)]);

        $before = $this->showtime();
        $this->hold($before, 'A-01');
        $before->update(['starts_at' => now()->subYears(2)]);

        $inactive = $this->showtime();
        $this->hold($inactive, 'A-01');
        $inactive->update(['starts_at' => now()->subHours(3), 'status' => 'cancelled']);

        $this->assertSame(0, app(NoShowService::class)->sync(true));
        $this->assertSame(0, NoShowIncident::count());
    }

    public function test_customer_is_notorious_only_above_three_missed_reservations(): void
    {
        $showtime = $this->showtime();
        foreach (['A-01', 'A-02', 'A-03'] as $seat) {
            $this->hold($showtime, $seat);
        }
        $this->startedHoursAgo($showtime);
        app(NoShowService::class)->sync(true);

        $customer = app(NoShowService::class)->customers()->first();
        $this->assertSame(3, $customer['count']);
        $this->assertFalse($customer['notorious']);

        $other = $this->showtime();
        $this->hold($other, 'A-01');
        $other->update(['starts_at' => now()->subHours(3)]);
        app(NoShowService::class)->sync(true);

        $customer = app(NoShowService::class)->customers()->first();
        $this->assertSame(4, $customer['count']);
        $this->assertTrue($customer['notorious']);
    }

    public function test_blacklist_page_needs_permission_and_lists_the_customers(): void
    {
        $showtime = $this->showtime();
        $this->hold($showtime, 'A-01');
        $this->startedHoursAgo($showtime);

        Sanctum::actingAs(User::factory()->create(['role' => Roles::CASHIER]), ['admin:access']);
        $this->getJson('/api/blacklist')->assertForbidden();

        Sanctum::actingAs(User::factory()->create(['role' => Roles::MANAGER]), ['admin:access']);
        $this->getJson('/api/blacklist')->assertOk()
            ->assertJsonPath('notorious_after', 3)
            ->assertJsonPath('customers.0.email', 'vevo@example.com')
            ->assertJsonPath('customers.0.name', 'Teszt Vevő')
            ->assertJsonPath('customers.0.phone', '+36301234567')
            ->assertJsonPath('customers.0.count', 1)
            ->assertJsonPath('customers.0.notorious', false);
    }

    public function test_dismissed_incident_is_not_counted_or_recreated_and_customer_can_be_removed(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => Roles::MANAGER]), ['admin:access']);
        $showtime = $this->showtime();
        $this->hold($showtime, 'A-01');
        $this->hold($showtime, 'A-02');
        $this->startedHoursAgo($showtime);
        $this->getJson('/api/blacklist')->assertOk()->assertJsonPath('customers.0.count', 2);

        $id = NoShowIncident::orderBy('id')->value('id');
        $this->postJson("/api/blacklist/incidents/{$id}/dismiss")->assertOk();
        app(NoShowService::class)->sync(true);
        $this->getJson('/api/blacklist')->assertOk()->assertJsonPath('customers.0.count', 1);

        $this->postJson('/api/blacklist/remove', ['email' => 'VEVO@example.com'])->assertOk()->assertJsonPath('dismissed', 1);
        app(NoShowService::class)->sync(true);
        $this->getJson('/api/blacklist')->assertOk()->assertJsonCount(0, 'customers');
    }

    public function test_cashier_sees_the_missed_count_on_the_reservation_list(): void
    {
        $past = $this->showtime();
        foreach (['A-01', 'A-02', 'A-03', 'A-04'] as $seat) {
            $this->hold($past, $seat);
        }
        $this->startedHoursAgo($past);
        app(NoShowService::class)->sync(true);

        $upcoming = $this->showtime();
        $this->hold($upcoming, 'B-01');
        $this->hold($upcoming, 'B-02', 'tiszta@example.com');

        Sanctum::actingAs(User::factory()->create(['role' => Roles::CASHIER]), ['admin:access']);
        $rows = collect($this->getJson("/api/showtimes/{$upcoming->id}/reservations")->assertOk()->json())->keyBy('customer_email');

        $this->assertSame(4, $rows['vevo@example.com']['no_show_count']);
        $this->assertTrue($rows['vevo@example.com']['no_show_notorious']);
        $this->assertSame(0, $rows['tiszta@example.com']['no_show_count']);
        $this->assertFalse($rows['tiszta@example.com']['no_show_notorious']);
    }
}
