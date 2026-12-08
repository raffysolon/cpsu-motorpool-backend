<?php

namespace Tests\Feature;

use App\Models\GpsLocation;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DriverOfflineTest extends TestCase
{
    use RefreshDatabase;

    private function assignment(int $minutesUntilDeparture = 10): array
    {
        $this->travelTo(Carbon::parse('2026-12-04 08:00:00', config('app.timezone')));
        $driver = User::factory()->create(['role' => 'driver']);
        $vehicle = Vehicle::create(['name' => 'Test van', 'plate_no' => 'OFFLINE-01', 'status' => 'active']);
        $trip = Trip::create([
            'driver_id' => $driver->id, 'vehicle_id' => $vehicle->id,
            'origin' => 'Office', 'destination' => 'City Hall', 'purpose' => 'Test',
            'scheduled_departure' => now()->addMinutes($minutesUntilDeparture),
            'return_scheduled_departure' => now()->addHour(), 'status' => 'approved',
        ]);
        Sanctum::actingAs($driver);
        $grant = $this->getJson('/api/my-trips/offline-snapshot')->assertOk()
            ->assertJsonPath('driver_id', $driver->id)->json('trips.0.offline_grant');

        return [$trip, [
            'action_id' => (string) Str::uuid(), 'vehicle_id' => $vehicle->id,
            'sequence' => 1, 'grant' => $grant, 'occurred_at' => now('UTC')->addMinutes($minutesUntilDeparture)->toISOString(),
        ]];
    }

    public function test_replays_all_actions_at_their_original_times_without_duplicate_side_effects(): void
    {
        [$trip, $payload] = $this->assignment();
        $admin = User::factory()->create(['role' => 'admin']);
        $url = "/api/my-trips/{$trip->id}/offline-actions";
        $last = null;
        $base = now('UTC')->addMinutes(10);
        $this->travel(1)->days();
        foreach ([1 => 0, 2 => 15, 3 => 55, 4 => 70] as $sequence => $minutes) {
            $last = [...$payload, 'sequence' => $sequence, 'action_id' => (string) Str::uuid(),
                'occurred_at' => $base->copy()->addMinutes($minutes)->toISOString()];
            $this->postJson($url, $last)->assertCreated()
                ->assertJsonPath('acknowledged_action_id', $last['action_id'])
                ->assertJsonPath('duplicate', false);
        }
        $count = \App\Models\Notification::count();
        $this->postJson($url, $last)->assertOk()->assertJsonPath('duplicate', true);
        $this->postJson($url, [...$last, 'latitude' => 10, 'longitude' => 123])->assertConflict();
        $this->assertSame($count, \App\Models\Notification::count());
        $this->assertDatabaseCount('driver_action_receipts', 4);
        $this->assertSame('completed', $trip->fresh()->status);
        $this->assertSame($base->timestamp, $trip->movements()->first()->actual_departure_at->timestamp);
        Sanctum::actingAs($admin);
        $this->getJson("/api/trips/{$trip->id}/activity")->assertOk()
            ->assertJsonCount(4, 'offline_action_receipts')
            ->assertJsonPath('offline_action_receipts.0.occurred_at', $base->toISOString());
    }

    public function test_online_and_offline_starts_share_the_window_at_the_original_occurrence(): void
    {
        [$trip, $payload] = $this->assignment(11);
        $offline = "/api/my-trips/{$trip->id}/offline-actions";
        $online = "/api/trips/{$trip->id}/start";
        $early = now('UTC');
        $allowed = $early->copy()->addMinute();

        $this->postJson($online)->assertUnprocessable();
        $this->postJson($offline, [...$payload, 'occurred_at' => $early->toISOString()])->assertUnprocessable();
        $this->assertDatabaseCount('driver_action_receipts', 0);

        $this->travel(1)->days();
        $this->postJson($online)->assertUnprocessable();
        $this->postJson($offline, [...$payload, 'occurred_at' => $allowed->toISOString()])
            ->assertCreated()->assertJsonPath('start_timing', 'early');
        $this->assertSame($allowed->timestamp, $trip->movements()->first()->actual_departure_at->timestamp);
    }

    public function test_rejects_out_of_order_future_and_changed_assignments(): void
    {
        [$trip, $payload] = $this->assignment();
        $url = "/api/my-trips/{$trip->id}/offline-actions";
        $this->postJson($url, $payload)->assertConflict();
        $this->travel(10)->minutes();
        $this->postJson($url, [...$payload, 'sequence' => 2])->assertConflict();
        $this->postJson($url, [...$payload, 'occurred_at' => '2026-12-04T08:10:00+08:00'])->assertUnprocessable();
        $this->postJson($url, [...$payload, 'grant' => 'tampered'])->assertUnprocessable();
        $trip->update(['driver_id' => User::factory()->create(['role' => 'driver'])->id]);
        $this->getJson('/api/my-trips/offline-snapshot')->assertOk()->assertJsonCount(0, 'trips');
        $this->postJson($url, $payload)->assertConflict();
        $this->assertDatabaseCount('driver_action_receipts', 0);
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $this->getJson('/api/my-trips/offline-snapshot')->assertForbidden();
        $this->postJson($url, $payload)->assertForbidden();
    }

    public function test_rejects_expired_capture_and_canceled_trip(): void
    {
        [$trip, $payload] = $this->assignment();
        $url = "/api/my-trips/{$trip->id}/offline-actions";
        $this->travel(24)->hours();
        $this->postJson($url, [...$payload, 'occurred_at' => now('UTC')->toISOString()])
            ->assertConflict()->assertJsonPath('message', 'Offline authorization or action time requires review.');
        $trip->update(['status' => 'denied']);
        $this->postJson($url, $payload)->assertConflict()
            ->assertJsonPath('message', 'Trip is no longer eligible.');
        $this->assertDatabaseCount('driver_action_receipts', 0);
    }

    public function test_route_uses_capture_time_when_gps_arrives_on_either_side_of_trip_action_sync(): void
    {
        [$trip, $payload] = $this->assignment();
        $admin = User::factory()->create(['role' => 'admin']);
        $driver = User::findOrFail($trip->driver_id);
        $capture = Carbon::parse($payload['occurred_at'])->addMinutes(2);
        $write = fn (Carbon $time) => GpsLocation::create([
            'vehicle_id' => $trip->vehicle_id, 'latitude' => 10.01, 'longitude' => 123.01,
            'device_id' => 'phase3-test', 'recorded_at' => $time->utc(),
        ]);
        $write($capture->copy()->subMinutes(5));
        $write($capture->copy());
        $this->travel(30)->minutes();
        $url = "/api/my-trips/{$trip->id}/offline-actions";
        Sanctum::actingAs($driver);
        $this->postJson($url, $payload)->assertCreated();
        $this->postJson($url, [...$payload, 'sequence' => 2, 'action_id' => (string) Str::uuid(),
            'occurred_at' => $capture->copy()->addMinutes(5)->toISOString()])->assertCreated();
        Sanctum::actingAs($admin);
        $route = "/api/trips/{$trip->id}/recorded-route";
        $this->getJson($route)->assertOk()->assertJsonCount(1, 'legs.0.points');
        $write($capture->copy()->addMinute());
        $this->getJson($route)->assertOk()->assertJsonCount(2, 'legs.0.points');
        $this->assertDatabaseCount('gps_locations', 3);
    }
}


