<?php

namespace Pterodactyl\Services\Servers;

use GuzzleHttp\Psr7\Utils;
use Pterodactyl\Models\Server;
use Pterodactyl\Repositories\Wings\DaemonFileRepository as WingsFiles;
use Pterodactyl\Repositories\Elytra\DaemonFileRepository as ElytraFiles;
use Pterodactyl\Repositories\Calagopus\DaemonFileRepository as CalagopusFiles;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * A bounded, binary-safe copy primitive. Never deletes the source.
 * Temporary destination files are intentionally left available for inspection
 * if the daemon returns an ambiguous error.
 */
class CrossServerFileCopyService
{
    public const MAX_BYTES = 64 * 1024 * 1024;

    public static function validName(string $name): bool
    {
        return $name !== '' && $name !== '.' && $name !== '..'
            && !str_contains($name, '/') && !str_contains($name, '\\')
            && !preg_match('/[\x00-\x1f\x7f]/', $name);
    }

    public static function directorySegments(string $path): array
    {
        if (!str_starts_with($path, '/')) {
            throw new UnprocessableEntityHttpException('An absolute server-relative directory is required.');
        }

        if ($path === '/') {
            return [];
        }

        $segments = explode('/', substr($path, 1));
        foreach ($segments as $segment) {
            if (!self::validName($segment)) {
                throw new UnprocessableEntityHttpException('Invalid directory path.');
            }
        }

        if (count($segments) > 32) {
            throw new UnprocessableEntityHttpException('Directory depth exceeds the transfer limit.');
        }

        return $segments;
    }

    public static function child(string $directory, string $name): string
    {
        if (!self::validName($name)) {
            throw new UnprocessableEntityHttpException('Invalid file name.');
        }

        return rtrim($directory, '/') . '/' . $name;
    }

    protected function repository(Server $server): WingsFiles|ElytraFiles|CalagopusFiles
    {
        $class = match ($server->node->daemonType) {
            'wings' => WingsFiles::class,
            'elytra' => ElytraFiles::class,
            'calagopus' => CalagopusFiles::class,
            default => throw new UnprocessableEntityHttpException('Unsupported daemon type.'),
        };

        // Repositories have mutable server/node context; keep separate instances.
        return (new $class(app()))->setServer($server);
    }

    private function entry(array $entries, string $name): ?array
    {
        foreach ($entries as $entry) {
            if (($entry['name'] ?? null) === $name) {
                return $entry;
            }
        }

        return null;
    }

    private function listing(WingsFiles|ElytraFiles|CalagopusFiles $repo, string $directory): array
    {
        $path = '/';
        foreach (self::directorySegments($directory) as $segment) {
            $entry = $this->entry($repo->getDirectory($path), $segment);
            if (!$entry || ($entry['file'] ?? true) !== false || ($entry['symlink'] ?? true) !== false) {
                throw new UnprocessableEntityHttpException('Destination/source path must contain real directories.');
            }
            $path = self::child($path, $segment);
        }

        return $repo->getDirectory($path);
    }

    private function readHash(WingsFiles|ElytraFiles|CalagopusFiles $repo, Server $server, string $path, int $expected, mixed $sink = null): string
    {
        $response = $repo->getHttpClient()->get("/api/servers/{$server->uuid}/files/contents", [
            'query' => ['file' => $path],
            'stream' => true,
            'allow_redirects' => false,
            'headers' => ['Accept-Encoding' => 'identity'],
        ]);
        $body = $response->getBody();
        $hash = hash_init('sha256');
        $size = 0;

        try {
            if ($response->getStatusCode() !== 200) {
                throw new ConflictHttpException('File read failed.');
            }

            while (!$body->eof()) {
                $chunk = $body->read(65536);
                if ($chunk === '') {
                    if ($body->eof()) {
                        break;
                    }
                    throw new ConflictHttpException('File read stalled.');
                }
                $size += strlen($chunk);
                if ($size > $expected || $size > self::MAX_BYTES) {
                    throw new ConflictHttpException('File grew during transfer.');
                }
                hash_update($hash, $chunk);
                if ($sink !== null && fwrite($sink, $chunk) !== strlen($chunk)) {
                    throw new \RuntimeException('Could not spool transfer data.');
                }
            }

            if ($size !== $expected) {
                throw new ConflictHttpException('File length changed during transfer.');
            }

            return hash_final($hash);
        } finally {
            $body->close();
        }
    }

    public function handle(Server $source, Server $target, string $sourceDirectory, string $destinationDirectory, string $name): array
    {
        if ($source->id === $target->id) {
            throw new UnprocessableEntityHttpException('Choose a different server.');
        }

        $from = $this->repository($source);
        $to = $this->repository($target);
        $sourcePath = self::child($sourceDirectory, $name);
        $destinationPath = self::child($destinationDirectory, $name);
        $entry = $this->entry($this->listing($from, $sourceDirectory), $name);
        if (!$entry || ($entry['file'] ?? false) !== true || ($entry['symlink'] ?? true) !== false
            || !str_starts_with((string) ($entry['mode'] ?? ''), '-')) {
            throw new UnprocessableEntityHttpException('Only regular files are supported by this transfer.');
        }

        $size = $entry['size'] ?? null;
        if (!is_int($size) || $size < 0 || $size > self::MAX_BYTES) {
            throw new UnprocessableEntityHttpException('File exceeds the 64 MiB transfer limit.');
        }

        if ($this->entry($this->listing($to, $destinationDirectory), $name)) {
            throw new ConflictHttpException('A destination entry already exists.');
        }

        $temporaryName = '.lb-transfer-' . bin2hex(random_bytes(16)) . '.part';
        $temporaryPath = self::child($destinationDirectory, $temporaryName);
        $spool = tmpfile();
        if ($spool === false) {
            throw new \RuntimeException('Could not allocate transfer storage.');
        }

        try {
            $hash = $this->readHash($from, $source, $sourcePath, $size, $spool);
            rewind($spool);
            $response = $to->getHttpClient()->post("/api/servers/{$target->uuid}/files/write", [
                'query' => ['file' => $temporaryPath],
                'body' => Utils::streamFor($spool),
                'headers' => ['Content-Type' => 'application/octet-stream', 'Content-Length' => (string) $size],
                'allow_redirects' => false,
            ]);

            if ($response->getStatusCode() !== 204 || $hash !== $this->readHash($to, $target, $temporaryPath, $size)) {
                throw new ConflictHttpException('Destination verification failed. The source was not changed.');
            }

            if ($this->entry($this->listing($to, $destinationDirectory), $name)) {
                throw new ConflictHttpException('A destination entry appeared during transfer.');
            }

            $to->renameFiles($destinationDirectory, [['from' => $temporaryName, 'to' => $name]]);

            // Wings may return success for a missing rename source. Verify final bytes.
            if ($hash !== $this->readHash($to, $target, $destinationPath, $size)) {
                throw new ConflictHttpException('Final verification failed. The source was not changed.');
            }

            return ['name' => $name, 'bytes' => $size, 'sha256' => $hash];
        } finally {
            if (is_resource($spool)) {
                fclose($spool);
            }
        }
    }
}
