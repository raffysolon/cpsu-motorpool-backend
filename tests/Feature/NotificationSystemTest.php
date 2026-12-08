<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NotificationSystemTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_user_can_request_password_change_email(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        config(['auth.password_reset_testing.enabled' => false]);
        $user = User::factory()->create(['password' => 'CurrentPass123', 'role' => 'driver']);
        Sanctum::actingAs($user, ['*']);

        $this->putJson('/api/change-password', [
            'current_password' => 'CurrentPass123',
            'new_password' => 'NewPass123!',
        ])
            ->assertOk()
            ->assertJsonPath('message', 'Check your registered email to finish changing your password.');

$this->assertTrue(password_verify('CurrentPass123', $user->fresh()->password));
    }

    public function test_password_change_rejects_an_incorrect_current_password(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        config(['auth.password_reset_testing.enabled' => false]);
        $user = User::factory()->create(['password' => 'CurrentPass123', 'role' => 'driver']);
        Sanctum::actingAs($user, ['*']);

        $this->putJson('/api/change-password', [
            'current_password' => 'WrongPass123',
            'new_password' => 'NewPass123!',
        ])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'The current password is incorrect.');
    }

    public function test_driver_trip_submission_creates_admin_notifications_and_admin_can_manage_them(): void
    {
        $admin = User::factory()->create(['name' => 'Admin One', 'role' => 'admin']);
        $driver = User::factory()->create(['name' => 'Driver One', 'role' => 'driver']);
        $vehicle = \App\Models\Vehicle::create(['name' => 'Campus van', 'plate_no' => 'CAMPUS-01', 'status' => 'active']);
        \App\Models\CoordinatorAssignment::create([
            'campus_name' => 'Campus', 'coordinator_name' => 'Coordinator', 'driver_id' => $driver->id,
            'vehicle_id' => $vehicle->id,
        ]);

        Sanctum::actingAs($driver, ['*']);

        $response = $this->postJson('/api/trips', [
            'origin' => 'Office',
            'destination' => 'City Hall',
            'purpose' => 'Official Business',
            'scheduled_departure' => now()->addDay()->toDateString(),
            'passengers' => [
                ['name' => 'Jane Doe', 'designation' => 'Staff'],
            ],
        ]);

        $response->assertCreated();

        $trip = Trip::latest()->first();

        $this->assertDatabaseHas('notifications', [
            'user_id' => $admin->id,
            'trip_id' => $trip->id,
            'message' => 'New trip request from Driver One to City Hall',
            'is_read' => false,
        ]);

        Sanctum::actingAs($admin, ['*']);

        $this->getJson('/api/notifications')
            ->assertOk()
            ->assertJsonFragment(['message' => 'New trip request from Driver One to City Hall']);

        $this->getJson('/api/notifications/unread-count')
            ->assertOk()
            ->assertJsonPath('count', 1);

        $notification = Notification::query()->where('user_id', $admin->id)->first();

        $this->putJson('/api/notifications/' . $notification->id . '/read')
            ->assertOk()
            ->assertJsonPath('message', 'Notification marked as read');

        $this->assertDatabaseHas('notifications', [
            'id' => $notification->id,
            'is_read' => true,
        ]);
    }

    public function test_denied_trip_creates_a_notification_for_its_driver(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $driver = User::factory()->create(['name' => 'Driver One', 'role' => 'driver']);
        $trip = Trip::create([
            'driver_id' => $driver->id,
            'vehicle_id' => null,
            'origin' => 'Office',
            'destination' => 'City Hall',
            'purpose' => 'Official Business',
            'scheduled_departure' => now()->addDay(),
            'status' => 'pending',
        ]);

        Sanctum::actingAs($admin, ['*']);

        $this->putJson('/api/trips/' . $trip->id . '/deny')
            ->assertOk()
            ->assertJsonPath('trip.status', 'denied');

        $this->assertDatabaseHas('notifications', [
            'user_id' => $driver->id,
            'trip_id' => $trip->id,
            'message' => 'Your trip request to City Hall has been denied',
            'is_read' => false,
        ]);

        Sanctum::actingAs($driver, ['*']);

        $this->getJson('/api/notifications')
            ->assertOk()
            ->assertJsonFragment(['message' => 'Your trip request to City Hall has been denied']);

        $this->getJson('/api/notifications/unread-count')
            ->assertOk()
            ->assertJsonPath('count', 1);

        $this->getJson('/api/my-trips?status=denied')
            ->assertOk()
            ->assertJsonPath('0.status', 'denied');
    }

    public function test_admin_assigned_trip_is_visible_and_notifies_the_driver(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $driver = User::factory()->create(['name' => 'Driver One', 'role' => 'driver']);
        $vehicle = Vehicle::create([
            'name' => 'Van 1',
            'plate_no' => 'ABC-1234',
            'status' => 'active',
        ]);

        Sanctum::actingAs($admin, ['*']);

        $response = $this->postJson('/api/trips/admin-create', [
            'driver_id' => $driver->id,
            'vehicle_id' => $vehicle->id,
            'origin' => 'Office',
            'destination' => 'City Hall',
            'purpose' => 'Official Business',
            'scheduled_departure' => now()->addDay()->toDateTimeString(),
        ]);

        $response->assertCreated()
            ->assertJsonPath('trip.driver_id', $driver->id)
            ->assertJsonPath('trip.status', 'approved');

        Sanctum::actingAs($driver, ['*']);

        $this->getJson('/api/my-trips')
            ->assertOk()
            ->assertJsonPath('0.destination', 'City Hall')
            ->assertJsonPath('0.status', 'approved');

        $this->getJson('/api/notifications')
            ->assertOk()
            ->assertJsonFragment([
                'message' => 'A new trip to City Hall has been created and assigned to you',
            ]);

        $this->getJson('/api/notifications/unread-count')
            ->assertOk()
            ->assertJsonPath('count', 1);
    }
    public function test_driver_inbox_creates_due_departure_reminders_once_and_only_for_that_driver(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-12-05 09:00:00', config('app.timezone')));
        $driver = User::factory()->create(['role' => 'driver']);
        $otherDriver = User::factory()->create(['role' => 'driver']);
        $admin = User::factory()->create(['role' => 'admin']);
        foreach ([$driver, $otherDriver] as $user) {
            Trip::create([
                'driver_id' => $user->id, 'origin' => 'Office', 'destination' => 'City Hall',
                'purpose' => 'Notification test', 'scheduled_departure' => now()->addMinutes(4),
                'status' => 'approved',
            ]);
        }

        Sanctum::actingAs($driver);
        $this->getJson('/api/notifications')->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.user_id', $driver->id);
        $this->getJson('/api/notifications/unread-count')->assertOk()->assertJsonPath('count', 1);
        $this->travel(10)->minutes();
        $this->getJson('/api/notifications')->assertOk()->assertJsonCount(2);
        $this->getJson('/api/notifications')->assertOk()->assertJsonCount(2);
        $this->assertDatabaseMissing('notifications', ['user_id' => $otherDriver->id]);
        $this->assertDatabaseMissing('notifications', ['user_id' => $admin->id]);
    }

    public function test_approval_and_tracker_transitions_reach_only_the_assigned_driver_inbox(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-12-05 09:00:00', config('app.timezone')));
        $admin = User::factory()->create(['role' => 'admin']);
        $driver = User::factory()->create(['role' => 'driver']);
        $other = User::factory()->create(['role' => 'driver']);
        $vehicle = Vehicle::create(['name' => 'Van', 'plate_no' => 'NOTICE-2', 'status' => 'active']);
        $trip = Trip::create([
            'driver_id' => $driver->id, 'vehicle_id' => $vehicle->id, 'origin' => 'Office',
            'destination' => 'City Hall', 'purpose' => 'Test', 'scheduled_departure' => now()->addMinutes(7),
            'status' => 'pending',
        ]);
        Sanctum::actingAs($admin);
        $this->putJson("/api/trips/{$trip->id}/approve")->assertOk();
        $tracker = \App\Models\Device::create([
            'device_id' => 'TEST-OUTAGE', 'vehicle_id' => $vehicle->id, 'vehicle_plate' => 'NOTICE-2',
        ]);
        $tracker->forceFill([
            'last_heartbeat_at' => now('UTC')->subMinutes(3)->toDateTimeString(),
            'last_heartbeat_received_at' => now('UTC')->subMinutes(3)->toDateTimeString(),
        ])->save();
        $monitor = app(\App\Services\TrackerHeartbeatTransitions::class);
        $monitor->observe($tracker);
        $monitor->observe($tracker);
        $tracker->forceFill([
            'last_heartbeat_at' => now('UTC')->toDateTimeString(),
            'last_heartbeat_received_at' => now('UTC')->toDateTimeString(),
        ])->save();
        $monitor->observe($tracker);
        $monitor->observe($tracker);

        Sanctum::actingAs($driver);
        $this->getJson('/api/notifications')->assertOk()
            ->assertJsonFragment(['message' => 'Your trip request to City Hall has been approved'])
            ->assertJsonFragment(['message' => 'Tracker TEST-OUTAGE is unreachable. No recent heartbeat was received.'])
            ->assertJsonFragment(['message' => 'Tracker TEST-OUTAGE is online again. A fresh heartbeat was accepted.']);
        $this->assertSame(2, Notification::where('user_id', $driver->id)
            ->where('event_key', 'like', 'heartbeat:%')->count());
        Sanctum::actingAs($other);
        $this->getJson('/api/notifications')->assertOk()->assertJsonCount(0);
    }

}
