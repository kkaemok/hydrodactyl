<?php

namespace Pterodactyl\Tests\Unit\Services\Servers;

use PHPUnit\Framework\TestCase;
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
}
