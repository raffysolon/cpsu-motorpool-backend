<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\GpsLocation;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class Cp4GatewayIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.gateway.api_key' => 'cp4-test-gateway',
            'tracking.legacy_auth_enabled' => false,
            'logging.default' => 'null',
        ]);

        $this->travelTo(CarbonImmutable::parse('2026-12-09T04:00:00Z'));
    }

    private function register(string $identifier): Device
    {
        $vehicle = Vehicle::create([
            'name' => $identifier, 'plate_no' => $identifier, 'status' => 'active',
        ]);

        return Device::create([
            'device_id' => $identifier, 'vehicle_id' => $vehicle->id, 'vehicle_plate' => $vehicle->plate_no,
        ]);
    }

    private function payload(string $device = 'VEHICLE-01', int $sequence = 123): array
    {
        // Public synthetic vector from the firmware/gateway protocol contract.
        return [
            'device_id' => $device,
            'record_id' => "$device-$sequence",
            'device_sequence' => $sequence,
            'captured_at' => '2026-12-08T02:10:15Z',
            'latitude' => 10.589868,
            'longitude' => 123.476176,
            'satellites' => 7,
            'upload_source' => 'recovered_lora',
        ];
    }

    private function gateway(array $payload): TestResponse
    {
        return $this->postJson('/api/gps/location', $payload, ['X-Gateway-Key' => 'cp4-test-gateway']);
    }

    private function assertGatewayConfirmation(TestResponse $response, Device $device, int $status): void
    {
        $response->assertStatus($status)
            ->assertJsonPath('acknowledged_record_id', 'VEHICLE-01-123')
            ->assertJsonPath('duplicate', $status === 200)
            ->assertJsonPath('location.record_id', 'VEHICLE-01-123')
            ->assertJsonPath('location.device_registry_id', $device->id)
            ->assertJsonPath('location.vehicle_id', $device->vehicle_id)
            ->assertJsonPath('location.device_sequence', 123)
            ->assertJsonPath('location.latitude', 10.589868)
            ->assertJsonPath('location.longitude', 123.476176)
            ->assertJsonPath('location.satellites', 7)
            ->assertJsonPath('location.recorded_at', '2026-12-08T02:10:15.000000Z')
            ->assertJsonPath('location.received_at', '2026-12-09T04:00:00.000000Z');

        $this->assertIsInt($response->json('location.id'));
        $this->assertGreaterThan(0, $response->json('location.id'));
    }

    public function test_gateway_response_contains_the_committed_cp4_payload(): void
    {
        $device = $this->register('VEHICLE-01');
        $other = $this->register('VEHICLE-02');

        $this->gateway($this->payload('UNREGISTERED'))->assertNotFound();
        // Vehicle and recorded_at are derived values, even if a caller submits extras.
        $created = $this->gateway($this->payload() + [
            'vehicle_id' => $other->vehicle_id,
            'recorded_at' => '2026-12-09T04:00:00Z',
        ]);
        $this->assertGatewayConfirmation($created, $device, 201);
        $this->assertSame('recovered_lora', $created->json('location.upload_source'));
        $this->assertDatabaseCount('gps_locations', 1);

        $this->travel(10)->minutes();
        $duplicate = $this->gateway($this->payload());
        $this->assertGatewayConfirmation($duplicate, $device, 200);
        $this->assertSame($created->json('location.id'), $duplicate->json('location.id'));
    }

    public function test_lora_upload_remains_visible_after_a_newer_lte_upload_without_a_session(): void
    {
        $device = $this->register('VEHICLE-01');
        $trackerKey = str_repeat('b', 64);
        $device->forceFill(['tracker_key_hash' => hash('sha256', $trackerKey)])->save();
        $this->gateway($this->payload())->assertCreated();
        $this->travel(2)->minutes();
        $this->postJson('/api/gps/location', array_replace($this->payload(sequence: 124), [
            'upload_source' => 'recovered_lte',
        ]), ['X-Tracker-Key' => $trackerKey])->assertCreated();

        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $this->getJson('/api/gps/sync-sessions')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/gps/sync-logs?summary=1')->assertOk()
            ->assertJsonPath('data.0.upload_source', 'recovered_lte');
        $this->getJson('/api/gps/sync-logs?summary=1&upload_source=recovered_lora')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.record_id', 'VEHICLE-01-123');
    }

    public function test_gateway_verifies_a_matching_record_uploaded_with_an_individual_lte_key(): void
    {
        $device = $this->register('VEHICLE-01');
        $trackerKey = str_repeat('a', 64);
        $device->forceFill(['tracker_key_hash' => hash('sha256', $trackerKey)])->save();

        $lte = $this->postJson('/api/gps/location', array_replace($this->payload(), [
            'upload_source' => 'recovered_lte',
        ]), ['X-Tracker-Key' => $trackerKey])->assertCreated();

        $this->travel(10)->minutes();
        $duplicate = $this->gateway($this->payload());
        $this->assertGatewayConfirmation($duplicate, $device, 200);
        $this->assertSame('recovered_lte', $duplicate->json('location.upload_source'));
        $this->assertSame($lte->json('location'), $duplicate->json('location'));

        $this->gateway(array_replace($this->payload(), ['longitude' => 123.47]))
            ->assertConflict()->assertJsonMissingPath('acknowledged_record_id');
        $this->assertDatabaseCount('gps_locations', 1);
    }

    public function test_ambiguous_recovery_is_reviewable_without_storing_or_reassigning_gps(): void
    {
        $device = $this->register('VEHICLE-01');
        $originalVehicleId = $device->vehicle_id;
        $this->assertGatewayConfirmation($this->gateway($this->payload()), $device, 201);
        $replacement = Vehicle::create(['name' => 'new', 'plate_no' => 'NEW', 'status' => 'active']);
        // Reproduce history from before application-level reassignment was blocked.
        $device->update(['vehicle_id' => $replacement->id]);

        $payload = $this->payload(sequence: 124);
        $this->gateway($payload)->assertConflict()->assertJsonMissingPath('acknowledged_record_id');
        $session = '550e8400-e29b-41d4-a716-446655440000';
        $this->postJson('/api/gps/sync-sessions', [
            'device_id' => $device->device_id, 'session_id' => $session, 'sequences' => [124],
        ], ['X-Gateway-Key' => 'cp4-test-gateway'])->assertCreated();
        $this->gateway($payload + ['session_id' => $session])->assertConflict()
            ->assertJsonMissingPath('acknowledged_record_id');

        $this->assertDatabaseMissing('gps_locations', ['record_id' => $payload['record_id']]);
        $this->assertDatabaseHas('gps_sync_sessions', [
            'id' => $session, 'status' => 'needs_review', 'acknowledged' => 0,
        ]);
        $event = DB::table('gps_sync_events')->where('session_id', $session)->where('type', 'conflict')->first();
        $this->assertSame('vehicle_attribution', json_decode($event->details, true)['conflict_reason']);
        $this->gateway($this->payload())->assertOk()->assertJsonPath('duplicate', true)
            ->assertJsonPath('location.vehicle_id', $originalVehicleId);
    }

    public function test_storage_failure_cannot_acknowledge_the_record(): void
    {
        $this->register('VEHICLE-01');

        DB::unprepared(<<<'SQL'
            CREATE TEMP TRIGGER cp4_reject_insert BEFORE INSERT ON gps_locations
                BEGIN SELECT RAISE(ABORT, 'simulated failure'); END
            SQL);

        try {
            $this->gateway($this->payload())->assertStatus(500)
                ->assertJsonMissingPath('acknowledged_record_id');
            $this->assertDatabaseCount('gps_locations', 0);
        } finally {
            DB::unprepared('DROP TRIGGER cp4_reject_insert');
        }

        $this->gateway($this->payload())->assertCreated();
    }

    public function test_late_points_join_trip_history_after_trip_creation_without_replacing_latest_gps(): void
    {
        $device = $this->register('VEHICLE-01');
        $this->register('VEHICLE-02');
        $newer = array_replace($this->payload(sequence: 126), [
            'captured_at' => '2026-12-08T04:30:00Z',
            'latitude' => 12.0,
        ]);
        $this->gateway($newer)->assertCreated();
        $this->gateway(array_replace($this->payload(sequence: 124), [
            'latitude' => 11.0,
        ]))->assertCreated();
        $this->gateway($this->payload())->assertCreated();
        $this->gateway(array_replace($this->payload('VEHICLE-02'), ['latitude' => 13.0]))
            ->assertCreated();

        $this->assertDatabaseCount('trips', 0);

        $driver = User::factory()->create(['role' => 'driver']);
        $trip = Trip::create([
            'driver_id' => $driver->id, 'vehicle_id' => $device->vehicle_id,
            'origin' => 'Campus A', 'destination' => 'Campus B', 'purpose' => 'Test route',
            'status' => 'completed', 'scheduled_departure' => '2026-12-08 10:00:00',
        ]);
        $trip->movements()->create([
            'movement_no' => 1, 'origin' => 'Campus A', 'destination' => 'Campus B',
            'actual_departure_at' => '2026-12-08 10:00:00',
            'actual_arrival_at' => '2026-12-08 11:00:00', 'status' => 'completed',
        ]);

        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $this->getJson("/api/gps/vehicles/{$device->vehicle_id}/latest")
            ->assertOk()->assertJsonPath('record_id', 'VEHICLE-01-126');
        $this->getJson("/api/gps/vehicles/{$device->vehicle_id}/history")
            ->assertOk()->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.record_id', 'VEHICLE-01-126')
            ->assertJsonPath('data.1.record_id', 'VEHICLE-01-123')
            ->assertJsonPath('data.2.record_id', 'VEHICLE-01-124');
        $this->getJson("/api/trips/{$trip->id}/recorded-route")
            ->assertOk()->assertJsonCount(2, 'legs.0.points')
            ->assertJsonPath('legs.0.points.0.latitude', 11)
            ->assertJsonPath('legs.0.points.1.latitude', 10.589868);

        $this->assertSame(4, GpsLocation::count());
    }
}
