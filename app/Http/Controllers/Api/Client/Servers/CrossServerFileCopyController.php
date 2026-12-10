<?php

namespace Pterodactyl\Http\Controllers\Api\Client\Servers;

use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Permission;
use Pterodactyl\Facades\Activity;
use Illuminate\Support\Facades\Gate;
use Pterodactyl\Services\Servers\CrossServerFileCopyService;

class CrossServerFileCopyController
{
    public function __invoke(Request $request, Server $server, CrossServerFileCopyService $service): JsonResponse
    {
        $user = $request->user();

        Gate::forUser($user)->authorize(Permission::ACTION_FILE_READ, $server);
        Gate::forUser($user)->authorize(Permission::ACTION_FILE_READ_CONTENT, $server);

        $data = $request->validate([
            'target' => 'required|uuid',
            'source_directory' => 'required|string|max:4096',
            'destination_directory' => 'required|string|max:4096',
            'name' => 'required|string|max:255',
        ]);

        $target = Server::query()->where('uuid', $data['target'])->firstOrFail();
        if (!$user->root_admin && $target->owner_id !== $user->id
            && !$target->subusers()->where('user_id', $user->id)->exists()) {
            abort(404);
        }

        foreach ([Permission::ACTION_FILE_READ, Permission::ACTION_FILE_READ_CONTENT,
            Permission::ACTION_FILE_CREATE, Permission::ACTION_FILE_UPDATE] as $permission) {
            Gate::forUser($user)->authorize($permission, $target);
        }

        $server->validateCurrentState();
        $target->validateCurrentState();

        $result = $service->handle($server, $target, $data['source_directory'], $data['destination_directory'], $data['name']);

        Activity::event('server:file.copy')->property('file', $data['name'])
            ->property('destination_server', $target->uuid)->property('destination_directory', $data['destination_directory'])->log();

        return response()->json($result);
    }
}
