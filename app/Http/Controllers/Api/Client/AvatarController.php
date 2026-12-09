<?php

namespace Pterodactyl\Http\Controllers\Api\Client;

use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Pterodactyl\Models\User;

class AvatarController extends ClientApiController
{
    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'avatar' => 'required|file|mimes:jpeg,jpg,png,webp|max:2048|dimensions:max_width=2048,max_height=2048',
        ]);

        if (!function_exists('imagecreatefromstring') || !function_exists('imagewebp')) {
            abort(503, 'Profile picture processing is unavailable.');
        }

        $file = $request->file('avatar');
        $image = @imagecreatefromstring($file->get());
        if (!$image) {
            throw ValidationException::withMessages(['avatar' => 'The image could not be decoded.']);
        }

        $size = min(imagesx($image), imagesy($image));
        $output = imagecreatetruecolor(256, 256);
        imagealphablending($output, false);
        imagesavealpha($output, true);
        imagecopyresampled($output, $image, 0, 0, (int) ((imagesx($image) - $size) / 2), (int) ((imagesy($image) - $size) / 2), 256, 256, $size, $size);

        ob_start();
        try {
            $success = imagewebp($output, null, 85);
            $bytes = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        if (!$success || !$bytes) {
            abort(500, 'Profile picture processing failed.');
        }

        $path = 'avatars/' . Str::uuid() . '.webp';
        $disk = Storage::disk('public');
        if (!$disk->put($path, $bytes)) {
            abort(500, 'Profile picture could not be saved.');
        }

        try {
            $old = $this->replace($request, $path);
        } catch (\Throwable $exception) {
            $disk->delete($path);
            throw $exception;
        }

        if ($old) {
            $disk->delete($old);
        }

        return response()->json(['avatar_url' => '/storage/' . $path]);
    }

    public function destroy(Request $request): JsonResponse
    {
        $old = $this->replace($request, null);
        if ($old) {
            Storage::disk('public')->delete($old);
        }

        return response()->json(['avatar_url' => null]);
    }

    private function replace(Request $request, ?string $path): ?string
    {
        $old = DB::transaction(function () use ($request, $path) {
            $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            $old = $user->avatar_path;
            $user->avatar_path = $path;
            $user->saveOrFail();

            return $old;
        });

        // The authentication guard can retain the same model across requests.
        $request->user()->refresh();

        return $old;
    }
}
