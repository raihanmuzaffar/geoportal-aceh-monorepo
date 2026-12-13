<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AccountControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_user_can_update_profile(): void
    {
        $user = User::factory()->create(['role' => 'operator']);
        Sanctum::actingAs($user);

        $this->patchJson('/api/v1/account/profile', [
            'name' => 'Nama Baru',
            'email' => 'baru@example.test',
        ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Nama Baru')
            ->assertJsonPath('data.email', 'baru@example.test');

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'name' => 'Nama Baru',
            'email' => 'baru@example.test',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $user->id,
            'action' => 'account.profile_update',
        ]);
    }

    public function test_profile_update_rejects_email_owned_by_another_user(): void
    {
        User::factory()->create(['email' => 'taken@example.test']);
        Sanctum::actingAs(User::factory()->create());

        $this->patchJson('/api/v1/account/profile', [
            'name' => 'Nama',
            'email' => 'taken@example.test',
        ])->assertUnprocessable();
    }

    public function test_password_update_rejects_wrong_current_password(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->putJson('/api/v1/account/password', [
            'current_password' => 'wrong-password',
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'INVALID_CURRENT_PASSWORD');
    }

    public function test_password_update_stores_hashed_new_password(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->putJson('/api/v1/account/password', [
            'current_password' => 'password',
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertOk();

        $this->assertTrue(Hash::check('new-password-123', $user->refresh()->password));
        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $user->id,
            'action' => 'account.password_update',
        ]);
    }

    public function test_activity_only_returns_current_user_logs_without_sensitive_changes(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();

        AuditLog::query()->create([
            'actor_id' => $user->id,
            'action' => 'account.profile_update',
            'auditable_type' => User::class,
            'auditable_id' => $user->id,
            'changes' => [
                'email' => 'secret@example.test',
                'password' => 'secret',
                'ip_address' => '10.0.0.1',
                'fields' => ['name'],
            ],
        ]);
        AuditLog::query()->create([
            'actor_id' => $other->id,
            'action' => 'account.password_update',
            'auditable_type' => User::class,
            'auditable_id' => $other->id,
        ]);

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/account/activity')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.action', 'account.profile_update');

        $changes = $response->json('data.0.changes');
        $this->assertSame(['fields' => ['name']], $changes);
    }

    public function test_guest_cannot_access_account_endpoints(): void
    {
        $this->patchJson('/api/v1/account/profile', [])->assertUnauthorized();
        $this->putJson('/api/v1/account/password', [])->assertUnauthorized();
        $this->getJson('/api/v1/account/activity')->assertUnauthorized();
    }
}
