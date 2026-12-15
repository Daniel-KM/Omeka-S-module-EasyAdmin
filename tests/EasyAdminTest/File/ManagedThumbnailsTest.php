<?php declare(strict_types=1);

namespace EasyAdminTest\File;

use EasyAdmin\File\ManagedFileException;
use EasyAdmin\File\ManagedFileHttp;
use EasyAdmin\File\ManagedThumbnails;
use EasyAdmin\File\Thumbnailer\Configured;
use EasyAdmin\Stdlib\ThumbnailOverrides;
use EasyAdmin\Stdlib\ThumbnailWatermark;
use Laminas\Log\Logger;
use Omeka\Entity\Asset;
use Omeka\File\Exception\CannotCreateThumbnailException;
use Omeka\File\Store\Local;
use Omeka\File\Store\StoreInterface;
use Omeka\File\TempFile;
use Omeka\File\TempFileFactory;
use Omeka\File\Thumbnailer\ThumbnailerInterface;
use Omeka\File\ThumbnailManager;
use Omeka\File\Validator;
use PHPUnit\Framework\TestCase;

class ManagedThumbnailsTest extends TestCase
{
    private string $dir;
    private ManagedFileHttp $http;
    private ThumbnailerInterface $thumbnailer;

    public function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/easyadmin-' . bin2hex(random_bytes(8));
        mkdir($this->dir, 0700);
        $this->http = $this->getMockBuilder(ManagedFileHttp::class)
            ->onlyMethods(['request'])->getMock();
        $this->thumbnailer = $this->createMock(ThumbnailerInterface::class);
    }

    public function tearDown(): void
    {
        $leftovers = glob($this->dir . '/omeka*');
        foreach (glob($this->dir . '/*') as $path) {
            if (is_dir($path)) {
                foreach (glob($path . '/*') as $file) {
                    unlink($file);
                }
                rmdir($path);
            } else {
                unlink($path);
            }
        }
        rmdir($this->dir);
        $this->assertSame([], $leftovers, 'Temporary originals or derivatives were abandoned.');
    }

    private function service(StoreInterface $store): ManagedThumbnails
    {
        $config = array_fill_keys(['large', 'custom'], ['strategy' => 'default', 'constraint' => 80, 'options' => []]);
        $manager = $this->createMock(ThumbnailManager::class);
        $manager->method('getTypeConfig')->willReturn($config);
        $manager->method('getThumbnailerOptions')->willReturn([]);
        $manager->method('buildThumbnailer')->willReturn(new Configured($this->thumbnailer, []));
        $factory = $this->createMock(TempFileFactory::class);
        $factory->method('build')->willReturnCallback(fn () => new TempFile($this->dir, [], $store, $manager, new Validator()));
        return new ManagedThumbnails($store, $factory, array_keys($config), $this->http);
    }

    private function derivative(): string
    {
        $path = tempnam($this->dir, 'omeka');
        file_put_contents($path, 'new');
        return $path;
    }

    public function testLocalCustomRootAndJpegKeys(): void
    {
        $this->http->expects($this->never())->method('request');
        $service = $this->service(new Local($this->dir, 'https://unused.invalid', new Logger()));
        mkdir($this->dir . '/original');
        $path = $this->dir . '/original/id.png';
        file_put_contents($path, 'original');
        $this->thumbnailer->expects($this->exactly(4))->method('create')
            ->willReturnCallback(fn () => $this->derivative());
        $this->assertFalse($service->hasAll('id'));
        $this->assertTrue($service->regenerate('id', 'id.png'));
        $this->assertTrue($service->hasAll('id'));
        file_put_contents($this->dir . '/custom/id.jpg', 'old');
        $this->assertTrue($service->regenerate('id', 'id.png'));
        $this->assertSame('new', file_get_contents($this->dir . '/custom/id.jpg'));
        $this->assertSame('original', file_get_contents($path));
    }

    public function testMissingLocal(): void
    {
        $this->expectException(ManagedFileException::class);
        $this->expectExceptionCode(404);
        $this->service(new Local($this->dir, '', new Logger()))->regenerate('id', 'id.png');
    }

    public function testUnreadableLocal(): void
    {
        mkdir($this->dir . '/original');
        $path = $this->dir . '/original/id.png';
        touch($path);
        chmod($path, 0000);
        if (is_readable($path)) {
            $this->markTestSkipped('Privileged process can read mode 0000.');
        }
        $this->expectException(ManagedFileException::class);
        $this->expectExceptionCode(403);
        $this->service(new Local($this->dir, '', new Logger()))->regenerate('id', 'id.png');
    }

    private function remote(): StoreInterface
    {
        $store = $this->createMock(StoreInterface::class);
        $store->method('getUri')->willReturnCallback(fn ($key) => 'https://store.test/' . $key . '?signature=a%2Bb');
        $store->expects($this->never())->method('delete');
        return $store;
    }

    public function testRemoteWatermarkReusedAndReleasedWhenJobThrows(): void
    {
        $asset = new Asset();
        $asset->setStorageId('mark');
        $asset->setExtension('png');
        $service = $this->service($this->remote());
        $this->http->expects($this->once())->method('request')
            ->willReturnCallback(function ($uri, $method, $write) {
                $this->assertSame('https://store.test/asset/mark.png?signature=a%2Bb', $uri);
                $this->assertSame('GET', $method);
                ob_start();
                imagepng(imagecreatetruecolor(20, 20));
                $write(null, ob_get_clean());
                return 200;
            });
        $overrides = new ThumbnailOverrides();
        $overrides->setWatermark(false);
        $path = null;
        $build = function () use ($service, $asset, &$path) {
            $path = $service->watermarkPath($asset);
            return new ThumbnailWatermark($path, 25, 80, null, '', true);
        };
        try {
            $overrides->runWithWatermark(null, function () use ($overrides, $build, &$path) {
                $first = $overrides->resolveWatermark($build);
                $this->assertSame($first, $overrides->resolveWatermark($build));
                $this->assertFileExists($path);
                throw new \RuntimeException('Interrupted');
            });
            $this->fail('The exception should propagate.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Interrupted', $e->getMessage());
        }
        $this->assertFileDoesNotExist($path);
        $this->assertFalse($overrides->getWatermark());
    }

    /** @dataProvider invalidWatermarks */
    public function testRemoteWatermarkFailureCleansTemporaryFile(int $status): void
    {
        $asset = new Asset();
        $asset->setStorageId('mark');
        $asset->setExtension('png');
        $this->http->method('request')->willReturnCallback(function ($uri, $method, $write) use ($status) {
            $write(null, '<html>Access denied</html>');
            return $status;
        });
        $this->expectException(ManagedFileException::class);
        $this->service($this->remote())->watermarkPath($asset);
    }

    public function invalidWatermarks(): array
    {
        return [[200], [403], [404]];
    }

    public function testFailedOverlayDiscardsUnmarkedThumbnail(): void
    {
        $types = ['custom' => ['strategy' => 'default', 'constraint' => 80]];
        $mark = $this->createMock(ThumbnailWatermark::class);
        $mark->expects($this->once())->method('apply')->willReturn(false);
        $this->thumbnailer->method('create')->willReturnCallback(fn () => $this->derivative());
        $configured = new Configured($this->thumbnailer, [], $mark, $types);
        $source = new TempFile($this->dir, [], $this->remote(), $this->createMock(ThumbnailManager::class), new Validator());
        $configured->setSource($source);
        $this->expectException(CannotCreateThumbnailException::class);
        try {
            $configured->create('default', 80);
        } finally {
            $source->delete();
        }
    }

    public function testMissingCustomDerivativeAndRangeFallback(): void
    {
        $requests = [];
        $this->http->method('request')->willReturnCallback(function ($uri, $method) use (&$requests) {
            $requests[] = [$uri, $method];
            return [200, 405, 404][count($requests) - 1];
        });
        $this->assertFalse($this->service($this->remote())->hasAll('id'));
        $this->assertSame([
            ['https://store.test/large/id.jpg?signature=a%2Bb', 'HEAD'],
            ['https://store.test/custom/id.jpg?signature=a%2Bb', 'HEAD'],
            ['https://store.test/custom/id.jpg?signature=a%2Bb', 'RANGE'],
        ], $requests);
    }

    public function testRejectsNonHttpStoreUri(): void
    {
        if (!extension_loaded('curl')) {
            $this->markTestSkipped('Remote requests require PHP cURL.');
        }
        $this->expectException(ManagedFileException::class);
        $this->expectExceptionMessage('Invalid managed file URI.');
        (new ManagedFileHttp())->exists('file:///etc/hosts');
    }

    /** @dataProvider ambiguousStatuses */
    public function testAmbiguousDerivativeIsNotMissing(int $status): void
    {
        $this->http->method('request')->willReturn($status);
        $this->expectException(ManagedFileException::class);
        $this->service($this->remote())->hasAll('id');
    }

    public function ambiguousStatuses(): array
    {
        return [[301], [401], [403], [429], [500], [503]];
    }

    /** @dataProvider failedDownloads */
    public function testDownloadFailure(int $status, string $body): void
    {
        $this->http->method('request')->willReturnCallback(function ($uri, $method, $write) use ($status, $body) {
            if (!$status) {
                throw new ManagedFileException('Transfer timed out.');
            }
            $write(null, $body);
            return $status;
        });
        $this->thumbnailer->expects($this->never())->method('create');
        $this->expectException(ManagedFileException::class);
        $this->service($this->remote())->regenerate('id', 'id.png', 4, hash('sha256', 'data'));
    }

    public function failedDownloads(): array
    {
        return [[404, ''], [403, ''], [0, ''], [200, ''], [200, 'da'], [200, 'fake'], [206, 'data']];
    }

    public function testHtmlDisguisedAsOriginal(): void
    {
        $this->http->method('request')->willReturnCallback(function ($uri, $method, $write) {
            $write(null, '<html><body>Access denied</body></html>');
            return 200;
        });
        $this->expectException(ManagedFileException::class);
        $this->service($this->remote())->regenerate('id', 'id.png');
    }

    /** @dataProvider generationCases */
    public function testRemoteGeneration(string $failure): void
    {
        $this->http->expects($this->once())->method('request')
            ->willReturnCallback(function ($uri, $method, $write) {
                $this->assertSame('https://store.test/original/id.tif?signature=a%2Bb', $uri);
                $this->assertSame('GET', $method);
                $write(null, 'da');
                $write(null, 'ta');
                return 200;
            });
        $store = $this->remote();
        $keys = [];
        $store->method('put')->willReturnCallback(function ($path, $key) use (&$keys, $failure) {
            if ($failure === 'upload' && $keys) {
                throw new \RuntimeException('Upload interrupted');
            }
            $keys[] = $key;
        });
        $this->thumbnailer->method('create')->willReturnCallback(function () use ($failure) {
            if ($failure === 'generation') {
                throw new CannotCreateThumbnailException();
            }
            return $this->derivative();
        });
        if ($failure === 'upload') {
            $this->expectExceptionMessage('Possible partial thumbnail write');
        }
        try {
            $result = $this->service($store)->regenerate('id', 'id.tif', 4, hash('sha256', 'data'));
            $this->assertSame($failure === '', $result);
        } finally {
            $this->assertSame([
                '' => ['large/id.jpg', 'custom/id.jpg'],
                'upload' => ['large/id.jpg'],
                'generation' => [],
            ][$failure], $keys);
        }
    }

    public function generationCases(): array
    {
        return [[''], ['generation'], ['upload']];
    }
}
