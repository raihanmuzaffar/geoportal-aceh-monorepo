<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminMlSectorReadAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_ml_can_read_non_pii_sector_master_data(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin_ml']));

        $this->getJson('/api/pendidikan/jenjang')->assertOk();
        $this->getJson('/api/kesehatan/services')->assertOk();
    }

    public function test_guest_cannot_read_sector_master_data(): void
    {
        $this->getJson('/api/pendidikan/jenjang')->assertUnauthorized();
        $this->getJson('/api/kesehatan/services')->assertUnauthorized();
    }
}
