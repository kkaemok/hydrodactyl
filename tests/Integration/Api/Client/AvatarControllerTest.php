<?php

namespace Pterodactyl\Tests\Integration\Api\Client;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Pterodactyl\Models\User;

class AvatarControllerTest extends ClientApiIntegrationTestCase
{
    public function testUploadReplaceAndRemoveAvatar(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        $other = User::factory()->create();
        $this->actingAs($user);

        $response = $this->post('/api/client/account/avatar', [
            'avatar' => UploadedFile::fake()->image('avatar.png', 512, 300),
        ], ['Accept' => 'application/json'])->assertOk();
        $path = $user->fresh()->avatar_path;
        $this->assertNotNull($path);
        Storage::disk('public')->assertExists($path);
        $response->assertJsonPath('avatar_url', '/storage/' . $path);
        $this->assertNull($other->fresh()->avatar_path);

        $image = getimagesizefromstring(Storage::disk('public')->get($path));
        $this->assertSame(256, $image[0]);
        $this->assertSame(256, $image[1]);
        $this->assertSame('image/webp', $image['mime']);

        $this->getJson('/api/client/account')->assertOk()->assertJsonPath('attributes.avatar_url', '/storage/' . $path);

        $this->post('/api/client/account/avatar', [
            'avatar' => UploadedFile::fake()->image('second.jpg', 128, 128),
        ], ['Accept' => 'application/json'])->assertOk();

        $new = $user->fresh()->avatar_path;
        $this->assertNotSame($path, $new);
        Storage::disk('public')->assertMissing($path);
        Storage::disk('public')->assertExists($new);

        $this->deleteJson('/api/client/account/avatar')->assertOk()->assertJsonPath('avatar_url', null);
        Storage::disk('public')->assertMissing($new);
        $this->assertNull($user->fresh()->avatar_path);
    }

    public function testSvgAndOversizedImagesAreRejected(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->post('/api/client/account/avatar', [
            'avatar' => UploadedFile::fake()->createWithContent('avatar.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="50" height="50"/>'),
        ], ['Accept' => 'application/json'])->assertUnprocessable();

        $this->post('/api/client/account/avatar', [
            'avatar' => UploadedFile::fake()->image('large.png', 2049, 32),
        ], ['Accept' => 'application/json'])->assertUnprocessable();

        $this->assertNull($user->fresh()->avatar_path);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }
}
