<?php

namespace Pterodactyl\Tests\Unit\Services\Servers;

use PHPUnit\Framework\TestCase;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Pterodactyl\Models\Server;
use Pterodactyl\Repositories\Wings\DaemonFileRepository;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Pterodactyl\Services\Servers\CrossServerFileCopyService;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

class CrossServerFileCopyServiceTest extends TestCase
{
    public function testRootAndNestedDirectories(): void
    {
        $this->assertSame([], CrossServerFileCopyService::directorySegments('/'));
        $this->assertSame(['plugins', 'Skript'], CrossServerFileCopyService::directorySegments('/plugins/Skript'));
        $this->assertSame('/test.jar', CrossServerFileCopyService::child('/', 'test.jar'));
        $this->assertSame('/plugins/한글.jar', CrossServerFileCopyService::child('/plugins', '한글.jar'));
    }

    public function testUnsafeNamesAreRejected(): void
    {
        foreach (['', '.', '..', '../secret', 'a/b', 'a\\b', "a\0b", "a\nb"] as $name) {
            $this->assertFalse(CrossServerFileCopyService::validName($name));
        }
    }

    public function testUnsafeDirectoryIsRejected(): void
    {
        $this->expectException(UnprocessableEntityHttpException::class);
        CrossServerFileCopyService::directorySegments('/plugins/../world');
    }

    public function testRelativeDirectoryIsRejected(): void
    {
        $this->expectException(UnprocessableEntityHttpException::class);
        CrossServerFileCopyService::directorySegments('plugins');
    }

    public function testUnsafeChildIsRejected(): void
    {
        $this->expectException(UnprocessableEntityHttpException::class);
        CrossServerFileCopyService::child('/', '../test');
    }

    private function fileEntry(string $name, string $bytes): array
    {
        return ['name' => $name, 'file' => true, 'symlink' => false, 'mode' => '-rw-r--r--', 'size' => strlen($bytes)];
    }

    private function server(int $id): Server
    {
        return (new Server())->forceFill(['id' => $id, 'uuid' => sprintf('00000000-0000-4000-8000-%012d', $id)]);
    }

    private function service(DaemonFileRepository $from, DaemonFileRepository $to): CrossServerFileCopyService
    {
        return new class($from, $to) extends CrossServerFileCopyService {
            public function __construct(private DaemonFileRepository $from, private DaemonFileRepository $to)
            {
            }

            protected function repository(Server $server): DaemonFileRepository
            {
                return $server->id === 1 ? $this->from : $this->to;
            }
        };
    }

    public function testCopiesAndVerifiesBinaryFileWithoutDeletingSource(): void
    {
        $bytes = "PK\x03\x04\0\xff";
        $from = $this->createMock(DaemonFileRepository::class);
        $to = $this->createMock(DaemonFileRepository::class);
        $from->expects($this->once())->method('getDirectory')->with('/')->willReturn([$this->fileEntry('test.jar', $bytes)]);
        $to->expects($this->exactly(2))->method('getDirectory')->with('/')->willReturn([]);
        $from->method('getHttpClient')->willReturn(new Client(['handler' => HandlerStack::create(new MockHandler([new Response(200, [], $bytes)]))]));
        $to->method('getHttpClient')->willReturn(new Client(['handler' => HandlerStack::create(new MockHandler([
            function ($request) use ($bytes) {
                $this->assertSame($bytes, (string) $request->getBody());
                return new Response(204);
            },
            new Response(200, [], $bytes),
            new Response(200, [], $bytes),
        ]))]));
        $to->expects($this->once())->method('renameFiles')->willReturn(new Response(204));
        $from->expects($this->never())->method('deleteFiles');
        $from->expects($this->never())->method('renameFiles');

        $result = $this->service($from, $to)->handle($this->server(1), $this->server(2), '/', '/', 'test.jar');
        $this->assertSame(hash('sha256', $bytes), $result['sha256']);
        $this->assertSame(strlen($bytes), $result['bytes']);
    }

    public function testRejectsDestinationConflictBeforeReadingSource(): void
    {
        $from = $this->createMock(DaemonFileRepository::class);
        $to = $this->createMock(DaemonFileRepository::class);
        $entry = $this->fileEntry('test.jar', 'data');
        $from->method('getDirectory')->willReturn([$entry]);
        $to->method('getDirectory')->willReturn([$entry]);
        $from->expects($this->never())->method('getHttpClient');
        $to->expects($this->never())->method('getHttpClient');
        $from->expects($this->never())->method('deleteFiles');

        $this->expectException(ConflictHttpException::class);
        $this->service($from, $to)->handle($this->server(1), $this->server(2), '/', '/', 'test.jar');
    }

    public function testRejectsCorruptedDestinationBeforeRename(): void
    {
        $from = $this->createMock(DaemonFileRepository::class);
        $to = $this->createMock(DaemonFileRepository::class);
        $from->method('getDirectory')->willReturn([$this->fileEntry('test.jar', 'data')]);
        $to->method('getDirectory')->willReturn([]);
        $from->method('getHttpClient')->willReturn(new Client(['handler' => HandlerStack::create(new MockHandler([new Response(200, [], 'data')]))]));
        $to->method('getHttpClient')->willReturn(new Client(['handler' => HandlerStack::create(new MockHandler([
            new Response(204),
            new Response(200, [], 'xxxx'),
        ]))]));
        $to->expects($this->never())->method('renameFiles');
        $from->expects($this->never())->method('deleteFiles');

        $this->expectException(ConflictHttpException::class);
        $this->service($from, $to)->handle($this->server(1), $this->server(2), '/', '/', 'test.jar');
    }
}
