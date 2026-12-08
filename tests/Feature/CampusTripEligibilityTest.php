<?php

namespace Tests\Feature;

use App\Models\CoordinatorAssignment;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CampusTripEligibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_campus_drivers_may_request_and_choose_among_their_vehicles(): void
    {
        $driver = User::factory()->create(['role' => 'driver']);
        $admin = User::factory()->create(['role' => 'admin']);
        $vehicle = Vehicle::create(['name' => 'Van', 'plate_no' => 'CPS-1', 'status' => 'active']);
        $other = Vehicle::create(['name' => 'Bus', 'plate_no' => 'CPS-2', 'status' => 'active']);
        $payload = ['origin' => 'Office', 'destination' => 'Campus', 'purpose' => 'Test',
            'scheduled_departure' => now()->addDay()->toDateTimeString()];
        $assignment = ['campus_name' => 'Campus', 'coordinator_name' => 'Coordinator', 'driver_id' => $driver->id];

        Sanctum::actingAs($driver);
        $this->postJson('/api/trips', $payload)->assertForbidden();
        CoordinatorAssignment::create($assignment + ['vehicle_id' => $vehicle->id]);
        $this->postJson('/api/trips', $payload + ['vehicle_id' => $other->id])->assertForbidden();
        CoordinatorAssignment::create($assignment + ['vehicle_id' => $other->id]);
        $this->getJson('/api/my-assignment')->assertOk()->assertJsonCount(2, 'authorized_vehicles');
        $this->postJson('/api/trips', $payload)->assertUnprocessable();
        $id = $this->postJson('/api/trips', $payload + ['vehicle_id' => $other->id])->assertCreated()
            ->assertJsonPath('trip.status', 'pending')->assertJsonPath('trip.vehicle_id', $other->id)->json('trip.id');
        $this->putJson("/api/trips/$id/approve")->assertForbidden();
        $this->getJson('/api/my-trips/offline-snapshot')->assertOk()->assertJsonCount(0, 'trips');
        Sanctum::actingAs($admin);
        $this->putJson("/api/trips/$id/approve")->assertOk()->assertJsonPath('trip.status', 'approved');
    }

    public function test_admin_direct_creation_excludes_campus_resources_until_assignment_removal(): void
    {
        $driver = User::factory()->create(['role' => 'driver']);
        $regular = User::factory()->create(['role' => 'driver']);
        $vehicle = Vehicle::create(['name' => 'Bus', 'plate_no' => 'CPS-3', 'status' => 'active']);
        $free = Vehicle::create(['name' => 'Van', 'plate_no' => 'CPS-4', 'status' => 'active']);
        $assignment = CoordinatorAssignment::create(['campus_name' => 'Campus', 'coordinator_name' => 'Coordinator',
            'driver_id' => $driver->id, 'vehicle_id' => $vehicle->id]);
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $direct = '/api/trips/admin-create';
        $this->getJson('/api/available-drivers')->assertOk()->assertJsonMissing(['id' => $driver->id]);
        $this->getJson('/api/available-vehicles')->assertOk()->assertJsonMissing(['id' => $vehicle->id]);
        $this->postJson($direct, ['driver_id' => $driver->id, 'vehicle_id' => $free->id])->assertUnprocessable();
        $this->postJson($direct, ['driver_id' => $regular->id, 'vehicle_id' => $vehicle->id])->assertUnprocessable();
        $assignment->delete();
        $this->postJson($direct, ['driver_id' => $driver->id, 'vehicle_id' => $vehicle->id])->assertCreated()
            ->assertJsonPath('trip.status', 'approved');
    }
}

