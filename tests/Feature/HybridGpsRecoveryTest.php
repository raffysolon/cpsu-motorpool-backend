<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\RecordedGpsRoute;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class HybridGpsRecoveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_recovery_counts_only_scoped_unique_server_receipts_and_keeps_original_evidence(): void
    {
        config(['services.gateway.api_key' => 'test-only']);
        $vehicle = Vehicle::create(['name' => 'Test Bus', 'plate_no' => 'TEST-01', 'status' => 'active']);
        $trackerKey = str_repeat('a', 64);
        $device = Device::create(['device_id' => 'T1', 'vehicle_id' => $vehicle->id, 'vehicle_plate' => 'TEST-01']);
        $device->forceFill(['tracker_key_hash' => hash('sha256', $trackerKey)])->save();
        $id = (string) Str::uuid();
        $manifest = ['device_id' => 'T1', 'session_id' => $id, 'sequences' => [2, 5]];
        $tracker = ['X-Tracker-Key' => $trackerKey];
        $gateway = ['X-Gateway-Key' => 'test-only'];
        $path = '/api/gps/sync-sessions';

        $this->postJson($path, $manifest, $tracker)->assertCreated()->assertJsonPath('pending', 2);
        $this->postJson($path, $manifest, $gateway)->assertOk();
        $this->postJson($path, [...$manifest, 'sequences' => [2, 3, 5]], $tracker)->assertConflict();
        $event = ['device_id' => 'T1', 'event_id' => (string) Str::uuid(), 'type' => 'completed',
            'occurred_at' => now('UTC')->toISOString()];
        $this->postJson("$path/$id/events", $event, $gateway)->assertCreated()->assertJsonPath('status', 'pending');
        $this->postJson("$path/$id/events", $event, $gateway)->assertOk();
        $other = Device::create(['device_id' => 'T2', 'vehicle_id' => $vehicle->id, 'vehicle_plate' => 'TEST-01']);
        $other->forceFill(['tracker_key_hash' => hash('sha256', str_repeat('b', 64))])->save();
        $wrongDevice = ['X-Tracker-Key' => str_repeat('b', 64)];
        $this->postJson($path, $manifest, $wrongDevice)->assertUnauthorized();
        $this->postJson($path, [...$manifest, 'device_id' => 'T2'], $wrongDevice)->assertNotFound();
        $this->postJson("$path/$id/events", [...$event, 'device_id' => 'T2'], $gateway)->assertNotFound();
        $gps = [
            'device_id' => 'T1', 'session_id' => $id, 'record_id' => 'T1-2',
            'device_sequence' => 2, 'captured_at' => '2025-01-01T00:00:00Z',
            'latitude' => 10.5, 'longitude' => 122.8, 'satellites' => 8,
            'upload_source' => 'recovered_lte', 'original_delivery' => 'deferred',
            'original_cellular_connectivity' => 'connected',
        ];
        $this->postJson('/api/gps/location', $gps, $tracker)->assertCreated()->assertJsonPath('acknowledged_record_id', 'T1-2');
        $this->postJson('/api/gps/location', [...$gps, 'upload_source' => 'recovered_lora'], $gateway)
            ->assertOk()->assertJsonPath('duplicate', true)->assertJsonPath('location.upload_source', 'recovered_lte');
        $this->postJson('/api/gps/location', [...$gps, 'record_id' => 'T1-3', 'device_sequence' => 3], $tracker)
            ->assertUnprocessable();
        $this->postJson('/api/gps/location', [...$gps, 'record_id' => 'T1-5', 'device_sequence' => 5,
            'upload_source' => 'recovered_lora'], $gateway)->assertCreated();

        $this->getJson($path)->assertUnauthorized();
        Sanctum::actingAs(User::factory()->create(['role' => 'driver']));
        $this->getJson("$path/$id/events")->assertForbidden();
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $this->getJson("$path?search=TEST-01&status=completed&method=hybrid")->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("$path/$id")->assertOk()->assertJsonPath('acknowledged', 2)
            ->assertJsonPath('pending', 0)->assertJsonPath('duplicates', 1)->assertJsonPath('status', 'completed');
        $this->getJson("$path/$id/records")->assertOk()->assertJsonPath('data.0.original_cellular_connectivity', 'connected');
        $this->getJson("$path/$id/events")->assertOk()->assertJsonCount(4, 'data')->assertJsonPath('data.0.server_verified', true);
    }

    public function test_active_and_completed_trip_routes_and_historical_movement_use_capture_time(): void
    {
        $vehicle = Vehicle::create(['name' => 'Test Bus', 'plate_no' => 'TEST-02', 'status' => 'active']);
        $driver = User::factory()->create(['role' => 'driver']);
        $trip = \App\Models\Trip::create([
            'driver_id' => $driver->id, 'vehicle_id' => $vehicle->id, 'origin' => 'Campus',
            'destination' => 'Town', 'purpose' => 'Test', 'status' => 'active',
            'scheduled_departure' => '2025-01-01 08:00:00',
        ]);
        $leg = $trip->movements()->create([
            'movement_no' => 1, 'origin' => 'Campus', 'destination' => 'Town',
            'scheduled_departure' => '2025-01-01 08:00:00',
            'actual_departure_at' => '2025-01-01 08:00:00', 'status' => 'active',
        ]);
        $point = function (string $time, float $latitude) use ($vehicle) {
            return \App\Models\GpsLocation::create([
                'vehicle_id' => $vehicle->id, 'recorded_at' => $time, 'latitude' => $latitude,
                'longitude' => 122.8, 'satellites' => 8, 'upload_source' => 'recovered_lte',
            ]);
        };
        $recent = $point('2025-01-01 00:01:00', 10.5);
        Sanctum::actingAs($driver);
        $this->getJson("/api/my-trips/{$trip->id}/tracking")->assertOk()->assertJsonPath('vehicle_id', $vehicle->id);
        Sanctum::actingAs(User::factory()->create(['role' => 'driver']));
        $this->getJson("/api/my-trips/{$trip->id}/tracking")->assertForbidden();

        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $route = "/api/trips/{$trip->id}/recorded-route";
        $this->getJson($route)->assertOk()->assertJsonPath('legs.0.segments.0.color', '#C0C0C0');
        $leg->update(['status' => 'completed', 'actual_arrival_at' => '2025-01-01 08:02:00']);
        $trip->update(['status' => 'completed']);
        $older = $point('2025-01-01 00:00:15', 10.499);
        $this->getJson($route)->assertOk()->assertJsonPath('legs.0.points.0.id', $older->id);
        $this->getJson("/api/gps/vehicles/{$vehicle->id}/latest")->assertOk()->assertJsonPath('id', $recent->id);

        $point('2025-01-01 01:00:00', 10.50);
        $point('2025-01-01 01:00:15', 10.501);
        $point('2025-01-01 01:00:30', 10.502);
        $point('2025-01-01 01:03:00', 10.502);
        $point('2025-01-01 01:03:30', 10.502);
        $this->getJson("/api/gps/vehicles/{$vehicle->id}/unknown-travels?date=2025-01-01")
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.driver_name', 'Unassigned')
            ->assertJsonPath('data.0.route.segments.0.color', '#C0C0C0');
    }

    public function test_late_older_points_keep_travel_identity_and_sync_details_reference_it(): void
    {
        config(['services.gateway.api_key' => 'test-only']);
        $vehicle = Vehicle::create(['name' => 'Bus', 'plate_no' => 'TEST-LATE', 'status' => 'active']);
        $device = Device::create(['device_id' => 'T3', 'vehicle_id' => $vehicle->id, 'vehicle_plate' => 'TEST-LATE']);
        $scope = (string) Str::uuid();
        $header = ['X-Gateway-Key' => 'test-only'];
        $this->postJson('/api/gps/sync-sessions', ['device_id' => $device->device_id,
            'session_id' => $scope, 'sequences' => [1, 2, 3, 4]], $header)->assertCreated();

        $upload = function (int $sequence) use ($device, $scope, $header) {
            $time = Carbon::parse('2025-01-02T00:00:00Z')->addSeconds($sequence * 15);
            return $this->postJson('/api/gps/location', [
                'device_id' => $device->device_id, 'session_id' => $scope, 'device_sequence' => $sequence,
                'record_id' => "T3-$sequence", 'captured_at' => $time->toISOString(),
                'latitude' => 10 + $sequence / 1000, 'longitude' => 122.8, 'satellites' => 8,
                'upload_source' => 'recovered_lora',
            ], $header);
        };
        foreach ([2, 3, 4] as $sequence) {
            $upload($sequence)->assertCreated();
        }
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $url = "/api/gps/vehicles/{$vehicle->id}/unknown-travels?date=2025-01-02";
        $id = $this->getJson($url)->assertOk()->json('data.0.id');
        $this->assertNotNull($id);
        $upload(1)->assertCreated();
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.id', $id);
        $this->getJson("/api/gps/sync-sessions/$scope/records")->assertOk()
            ->assertJsonPath('data.0.unknown_travel.id', $id);
    }

    public function test_heartbeat_outage_and_restoration_are_each_notified_once(): void
    {
        $vehicle = Vehicle::create(['name' => 'Bus', 'plate_no' => 'TEST-HB', 'status' => 'active']);
        $device = Device::create(['device_id' => 'HB', 'vehicle_id' => $vehicle->id, 'vehicle_plate' => 'TEST-HB']);
        $key = str_repeat('a', 64);
        $device->forceFill(['tracker_key_hash' => hash('sha256', $key)])->save();
        $admin = User::factory()->create(['role' => 'admin']);
        $heartbeat = fn () => $this->postJson('/api/devices/heartbeat', [
            'device_id' => 'HB', 'sent_at' => now('UTC')->format('Y-m-d\TH:i:s\Z'),
        ], ['X-Tracker-Key' => $key]);
        $heartbeat()->assertOk();
        $this->assertSame(0, \App\Models\Notification::where('user_id', $admin->id)->count());
        $this->travel(121)->seconds();
        $monitor = app(\App\Services\TrackerHeartbeatMonitor::class);
        $monitor->check();
        $monitor->check();
        $this->assertSame(1, \App\Models\Notification::where('user_id', $admin->id)->count());
        $heartbeat()->assertOk()->assertJsonPath('availability_status', 'online');
        $heartbeat()->assertOk()->assertJsonPath('ignored', true);
        $this->assertSame(2, \App\Models\Notification::where('user_id', $admin->id)->count());
        $this->travelBack();
    }

    public function test_conflict_review_is_audited_and_does_not_acknowledge_pending_record(): void
    {
        config(['services.gateway.api_key' => 'test-only']);
        $vehicle = Vehicle::create(['name' => 'Bus', 'plate_no' => 'TEST-CONFLICT', 'status' => 'active']);
        $device = Device::create(['device_id' => 'C1', 'vehicle_id' => $vehicle->id, 'vehicle_plate' => 'TEST-CONFLICT']);
        $header = ['X-Gateway-Key' => 'test-only'];
        $gps = [
            'device_id' => $device->device_id, 'device_sequence' => 7, 'record_id' => 'C1-7',
            'captured_at' => '2025-01-02T00:00:00Z', 'latitude' => 10.25, 'longitude' => 122.8,
            'satellites' => 8, 'upload_source' => 'recovered_lora',
        ];
        $this->postJson('/api/gps/location', $gps, $header)->assertCreated();
        $scope = (string) Str::uuid();
        $this->postJson('/api/gps/sync-sessions', ['device_id' => 'C1',
            'session_id' => $scope, 'sequences' => [7]], $header)->assertCreated();
        $this->postJson('/api/gps/location', [...$gps, 'latitude' => 10.5, 'session_id' => $scope], $header)->assertConflict();
        $event = \Illuminate\Support\Facades\DB::table('gps_sync_events')->where('session_id', $scope)->first();
        $url = "/api/gps/sync-sessions/$scope/events/{$event->id}/reviews";
        $review = ['review_id' => (string) Str::uuid(), 'decision' => 'retry_original', 'notes' => 'Check tracker storage.'];
        Sanctum::actingAs(User::factory()->create(['role' => 'driver']));
        $this->postJson($url, $review)->assertForbidden();
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $this->postJson($url, $review)->assertCreated()->assertJsonPath('decision', 'retry_original');
        $this->postJson($url, $review)->assertOk();
        $this->postJson($url, [...$review, 'decision' => 'escalate'])->assertConflict();
        $this->getJson("/api/gps/sync-sessions/$scope")->assertOk()->assertJsonPath('status', 'needs_review')
            ->assertJsonPath('acknowledged', 0)->assertJsonPath('pending', 1);
        $this->getJson("/api/gps/sync-sessions/$scope/events")->assertOk()->assertJsonCount(1, 'data.0.reviews')
            ->assertJsonPath('data.0.details.packet_representation', 'canonical_from_validated_gps');
        $this->assertEquals(10.25, \App\Models\GpsLocation::where('record_id', 'C1-7')->firstOrFail()->latitude);
    }

    public function test_more_than_500_pending_records_complete_across_independent_scopes(): void
    {
        config(['services.gateway.api_key' => 'test-only']);
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $vehicle = Vehicle::create(['name' => 'Bus', 'plate_no' => 'TEST-BULK', 'status' => 'active']);
        Device::create(['device_id' => 'BULK', 'vehicle_id' => $vehicle->id, 'vehicle_plate' => 'TEST-BULK']);
        $headers = ['X-Gateway-Key' => 'test-only'];
        $ids = [(string) Str::uuid(), (string) Str::uuid()];
        $path = '/api/gps/sync-sessions';
        $manifest = ['device_id' => 'BULK', 'session_id' => $ids[0], 'sequences' => range(1, 501)];
        $this->postJson($path, $manifest, $headers)->assertUnprocessable();
        foreach ([range(1, 500), [501]] as $batch => $sequences) {
            $this->postJson($path, [...$manifest, 'session_id' => $ids[$batch], 'sequences' => $sequences], $headers)
                ->assertCreated()->assertJsonPath('total', count($sequences));
            foreach ($sequences as $sequence) {
                $this->postJson('/api/gps/location', [
                    'device_id' => 'BULK', 'session_id' => $ids[$batch], 'record_id' => "BULK-$sequence",
                    'device_sequence' => $sequence, 'captured_at' => '2025-01-01T00:00:00Z',
                    'latitude' => 10.25, 'longitude' => 122.8, 'upload_source' => 'recovered_lora',
                ], $headers)->assertCreated()->assertJsonPath('acknowledged_record_id', "BULK-$sequence");
            }
        }
        $this->assertDatabaseCount('gps_locations', 501);
        $this->assertDatabaseHas('gps_sync_sessions', ['id' => $ids[0], 'acknowledged' => 500, 'status' => 'completed']);
        $this->assertDatabaseHas('gps_sync_sessions', ['id' => $ids[1], 'acknowledged' => 1, 'status' => 'completed']);
        $event = ['device_id' => 'BULK', 'event_id' => (string) Str::uuid(), 'type' => 'interrupted',
            'occurred_at' => '2025-01-01T00:00:00Z', 'pending_count' => 500];
        $this->postJson("$path/{$ids[0]}/events", [...$event, 'payload' => str_repeat('x', 4096)], $headers)->assertStatus(413);
        $this->postJson("$path/{$ids[0]}/events", $event, $headers)
            ->assertCreated()->assertJsonPath('status', 'completed')->assertJsonPath('pending', 0);
    }

    public function test_driver_is_notified_only_after_capture_evidence_and_catches_up_on_interruption(): void
    {
        config(['services.gateway.api_key' => 'test-only']);
        $vehicle = Vehicle::create(['name' => 'Bus', 'plate_no' => 'TEST-DRV', 'status' => 'active']);
        Device::create(['device_id' => 'DRV', 'vehicle_id' => $vehicle->id, 'vehicle_plate' => 'TEST-DRV']);
        $driver = User::factory()->create(['role' => 'driver']);
        $unrelated = User::factory()->create(['role' => 'driver']);
        $admin = User::factory()->create(['role' => 'admin']);
        $trip = \App\Models\Trip::create([
            'driver_id' => $driver->id, 'vehicle_id' => $vehicle->id, 'origin' => 'Campus',
            'destination' => 'Town', 'purpose' => 'Test', 'status' => 'completed',
            'scheduled_departure' => '2025-01-01 08:00:00',
        ]);
        $trip->movements()->create([
            'movement_no' => 1, 'origin' => 'Campus', 'destination' => 'Town',
            'scheduled_departure' => '2025-01-01 08:00:00',
            'actual_departure_at' => '2025-01-01 08:00:00', 'actual_arrival_at' => '2025-01-01 08:10:00',
            'status' => 'completed',
        ]);
        $id = (string) Str::uuid();
        $headers = ['X-Gateway-Key' => 'test-only'];
        $this->postJson('/api/gps/sync-sessions', ['device_id' => 'DRV', 'session_id' => $id, 'sequences' => [1]], $headers)
            ->assertCreated();
        $event = ['device_id' => 'DRV', 'event_id' => (string) Str::uuid(), 'type' => 'interrupted',
            'occurred_at' => now('UTC')->toISOString(), 'pending_count' => 1];
        $this->postJson("/api/gps/sync-sessions/$id/events", $event, $headers)
            ->assertCreated()->assertJsonPath('status', 'pending');
        $this->postJson("/api/gps/sync-sessions/$id/events", $event, $headers)->assertOk();
        $this->assertSame(1, \App\Models\Notification::where('user_id', $admin->id)->count());
        $this->assertSame(0, \App\Models\Notification::where('user_id', $driver->id)->count());
        $this->postJson('/api/gps/location', [
            'device_id' => 'DRV', 'session_id' => $id, 'record_id' => 'DRV-1', 'device_sequence' => 1,
            'captured_at' => '2025-01-01T00:05:00Z', 'latitude' => 10.25, 'longitude' => 122.8,
            'upload_source' => 'recovered_lora',
        ], $headers)->assertCreated();
        $this->assertSame(3, \App\Models\Notification::where('user_id', $driver->id)->where('trip_id', $trip->id)->count());
        $this->assertSame(0, \App\Models\Notification::where('user_id', $unrelated->id)->count());
    }

    public function test_pre_trip_classification_requires_approval_before_capture(): void
    {
        $vehicle = Vehicle::create(['name' => 'Bus', 'plate_no' => 'TEST-PRE', 'status' => 'active']);
        $driver = User::factory()->create(['role' => 'driver']);
        $admin = User::factory()->create(['role' => 'admin']);
        foreach (['08:00:00' => '07:30:00', '09:00:00' => '08:58:00'] as $scheduled => $approved) {
            $trip = \App\Models\Trip::create([
                'driver_id' => $driver->id, 'vehicle_id' => $vehicle->id, 'origin' => 'Campus',
                'destination' => 'Town', 'purpose' => 'Test', 'status' => 'approved',
                'scheduled_departure' => "2025-01-01 $scheduled",
            ]);
            \App\Models\TripActivity::record($trip, $admin, 'approved', Carbon::parse("2025-01-01 $approved", 'Asia/Manila'));
        }
        foreach (['2024-12-31T23:55:00Z', '2025-01-01T00:55:00Z'] as $start) {
            foreach ([0, 15, 30] as $seconds) {
                \App\Models\GpsLocation::create([
                    'vehicle_id' => $vehicle->id, 'recorded_at' => Carbon::parse($start)->addSeconds($seconds),
                    'latitude' => 10.5 + $seconds / 10000, 'longitude' => 122.8,
                    'satellites' => 8, 'upload_source' => 'recovered_lte',
                ]);
            }
        }
        Sanctum::actingAs($admin);
        $this->getJson("/api/gps/vehicles/{$vehicle->id}/unknown-travels?date=2025-01-01")
            ->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.classification', 'approved_pre_trip')
            ->assertJsonPath('data.0.driver_name', 'Unassigned')
            ->assertJsonPath('data.1.classification', 'unauthorized_travel')->assertJsonPath('data.1.pre_trip_id', null);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_route_colors_follow_delivery_evidence_and_gaps_break_segments(): void
    {
        $samples = [];
        foreach ([0 => 'live_lte', 15 => 'recovered_lte', 30 => 'recovered_lora', 45 => 'live_lte', 200 => 'live_lte', 215 => null, 230 => 'live_lte'] as $second => $source) {
            $samples[] = (object) [
                'id' => $second + 1, 'recorded_at' => Carbon::parse('2025-01-01T00:00:00Z')->addSeconds($second),
                'received_at' => null, 'latitude' => 10.5, 'longitude' => 122.8,
                'original_delivery' => null, 'original_cellular_connectivity' => null, 'upload_source' => $source,
            ];
        }
        $route = (new RecordedGpsRoute)->build($samples, 1, 2, 'trip:7');
        $this->assertSame(['#16A34A', '#C0C0C0', '#16A34A', '#16A34A', '#16A34A'], array_column($route['segments'], 'color'));
        $this->assertSame('unknown', $route['points'][5]['original_cellular_connectivity']);
        $this->assertNull($route['points'][5]['color']);
        $this->assertTrue($route['points'][4]['gap_before']);
        $this->assertSame(2, $route['interruptions'][0]['recovered_records']);
        $this->assertTrue($route['interruptions'][0]['delivery_restoration_observed']);
    }
}
