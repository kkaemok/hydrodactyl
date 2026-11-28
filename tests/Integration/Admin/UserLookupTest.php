<?php

namespace Pterodactyl\Tests\Integration\Admin;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Pterodactyl\Models\User;
use Pterodactyl\Tests\Integration\IntegrationTestCase;

class UserLookupTest extends IntegrationTestCase
{
    use DatabaseTransactions;

    public function testOwnerLookupSupportsEmailUsernameAndDisplayName(): void
    {
        $admin = User::factory()->admin()->create();
        $user = User::factory()->create([
            'username' => 'hydro_lookup',
            'email' => 'hydro_lookup@example.com',
            'name_first' => 'Display',
            'name_last' => 'Person',
        ]);
        $this->actingAs($admin);

        foreach (['hydro_lookup@example.com', 'hydro_lookup', 'Display Person', 'Person'] as $term) {
            $this->getJson('/admin/users/accounts.json?' . http_build_query(['filter' => ['search' => $term]]))
                ->assertOk()->assertJsonFragment(['id' => $user->id, 'username' => $user->username]);
        }
    }
}
