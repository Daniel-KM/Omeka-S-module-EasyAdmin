<?php declare(strict_types=1);

namespace EasyAdminTest\Job;

use EasyAdmin\File\ManagedThumbnails;
use EasyAdmin\Job\FileDerivative;
use EasyAdmin\Job\FileDerivativeBulkUpload;
use EasyAdminTest\EasyAdminTestTrait;
use Omeka\Entity\Job;
use Omeka\Entity\Media;
use Omeka\Test\AbstractHttpControllerTestCase;

/**
 * Tests for the loop of the job FileDerivative.
 */
class FileDerivativeTest extends AbstractHttpControllerTestCase
{
    use EasyAdminTestTrait;

    /**
     * More than one batch of the job.
     */
    const TOTAL = FileDerivative::SQL_LIMIT + 5;

    /**
     * @var string[]
     */
    protected $files = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->loginAdmin();
    }

    public function tearDown(): void
    {
        $this->cleanupResources();
        foreach ($this->files as $file) {
            @unlink($file);
        }
        $this->logout();
        parent::tearDown();
    }

    /**
     * Each media is processed once and the job ends, even when the processed
     * media leave the filter (missing thumbnails) and the batches are full.
     *
     * Version 3.4.42 skipped media and looped forever: the count of a lazy
     * collection ignores the limit, so it never reaches zero.
     */
    public function testEachMediaIsProcessedOnceAndTheJobEnds(): void
    {
        $mediaIds = $this->createMediaWithoutThumbnails(self::TOTAL);

        $services = $this->getApplicationServiceLocator();
        $entityManager = $services->get('Omeka\EntityManager');

        $writer = new \Laminas\Log\Writer\Mock();
        $services->get('Omeka\Logger')->addWriter($writer);

        $job = new \Omeka\Entity\Job();
        $job->setClass(FileDerivative::class);
        $job->setArgs([
            'process' => 'files_derivative',
            'original_without_thumbnails' => true,
            'media_ids' => min($mediaIds) . '-' . max($mediaIds),
        ]);
        $job->setStatus(\Omeka\Entity\Job::STATUS_IN_PROGRESS);
        $entityManager->persist($job);
        $entityManager->flush();

        // A regression would loop forever: fail instead of hanging the suite.
        set_time_limit(120);
        try {
            $instance = new FileDerivative($job, $services);
            $instance->perform();
        } finally {
            set_time_limit(0);
            $filepath = (new \ReflectionProperty($instance, 'filepath'));
            $filepath->setAccessible(true);
            if ($filepath->getValue($instance)) {
                $this->files[] = $filepath->getValue($instance);
            }
            $entityManager = $services->get('Omeka\EntityManager');
            $entityManager->remove($entityManager->merge($job));
            $entityManager->flush();
        }

        $processed = [];
        $ended = false;
        foreach ($writer->events as $event) {
            $message = (string) $event['message'];
            if (strpos($message, 'creating derivative files.') !== false) {
                $processed[] = $event['extra']['media_id'];
            } elseif (strpos($message, 'End of the creation of derivative files') === 0) {
                $ended = true;
            }
        }

        $this->assertTrue($ended);
        sort($processed);
        $this->assertSame($mediaIds, $processed);
    }

    private function runDerivative(array $args, bool $stop = false): void
    {
        $manager = $this->getEntityManager();
        $job = new Job();
        $job->setClass(FileDerivative::class);
        $job->setStatus($stop ? Job::STATUS_STOPPING : Job::STATUS_IN_PROGRESS);
        $job->setArgs($args + ['ingesters_rebuild' => ['has_original']]);
        $manager->persist($job);
        $manager->flush();
        $instance = new class($job, $this->getApplicationServiceLocator()) extends FileDerivative {
            public function report(): ?string
            {
                return $this->filepath;
            }
        };
        try {
            $instance->perform();
        } finally {
            if ($instance->report()) {
                $this->files[] = $instance->report();
            }
            $manager->remove($manager->merge($job));
            $manager->flush();
            $manager->clear();
        }
    }

    private function mockThumbnails(): ManagedThumbnails
    {
        $thumbnails = $this->createMock(ManagedThumbnails::class);
        $services = $this->getApplicationServiceLocator();
        $override = $services->getAllowOverride();
        $services->setAllowOverride(true);
        $services->setService('EasyAdmin\ManagedThumbnails', $thumbnails);
        $services->setAllowOverride($override);
        return $thumbnails;
    }

    public function testLocalPngRebuildPreservesOriginalMetadataAndRepairsOneMissingJpeg(): void
    {
        [$id] = $this->createMediaWithoutThumbnails(1);
        $manager = $this->getEntityManager();
        $media = $manager->find(Media::class, $id);
        $storageId = $media->getStorageId();
        $media->setExtension('png');
        $media->setMediaType('image/png');
        $media->setSource('https://staging.invalid/old.jpg');
        $path = $this->getBasePath() . '/original/' . $media->getFilename();
        $this->files[] = $path;
        imagepng(imagecreatetruecolor(60, 30), $path);
        $hash = hash_file('sha256', $path);
        $media->setSha256($hash);
        $media->setSize(filesize($path));
        $manager->flush();

        $medium = $this->getBasePath() . '/medium/' . $storageId . '.jpg';
        $args = ['media_ids' => [$id], 'thumbnails_to_create' => 'missing'];
        $this->runDerivative($args);
        $this->assertTrue($manager->find(Media::class, $id)->hasThumbnails());
        $this->assertSame('image/jpeg', getimagesize($medium)['mime']);
        unlink($medium);
        $this->runDerivative($args);
        $this->assertSame('image/jpeg', getimagesize($medium)['mime']);
        file_put_contents($medium, 'old');
        $this->runDerivative($args);
        $this->assertSame('old', file_get_contents($medium));
        $this->runDerivative(['thumbnails_to_create' => 'all'] + $args);
        $this->assertSame('image/jpeg', getimagesize($medium)['mime']);
        $this->assertSame($hash, hash_file('sha256', $path));
        $media = $manager->find(Media::class, $id);
        $this->assertSame($storageId, $media->getStorageId());
        $this->assertSame('png', $media->getExtension());
        $this->assertSame('image/png', $media->getMediaType());
        $this->assertSame('https://staging.invalid/old.jpg', $media->getSource());
        $this->assertSame($hash, $media->getSha256());
        $this->assertSame(filesize($path), (int) $media->getSize());
    }

    public function testWatermarkOverrideAndFailurePreserveLocalFiles(): void
    {
        [$id] = $this->createMediaWithoutThumbnails(1);
        $manager = $this->getEntityManager();
        $media = $manager->find(Media::class, $id);
        $original = $this->getBasePath() . '/original/' . $media->getFilename();
        $image = imagecreatetruecolor(400, 200);
        imagefill($image, 0, 0, imagecolorallocate($image, 10, 20, 180));
        imagejpeg($image, $original);
        $thumbnail = $this->getBasePath() . '/medium/' . $media->getStorageId() . '.jpg';
        $asset = $this->createWatermarkAsset();
        $path = $this->getBasePath() . '/asset/' . $asset->getFilename();
        $this->files[] = $path;
        $hash = hash_file('sha256', $path);
        $args = [
            'media_ids' => [$id],
            'watermark' => 'custom',
            'watermark_asset' => $asset->getId(),
            'watermark_opacity' => 100,
            'thumbnails_to_create' => 'missing',
        ];
        try {
            $this->runDerivative($args);
            $this->assertGreenWatermark($thumbnail);
            $this->assertSame($hash, hash_file('sha256', $path));
            $this->assertNull($this->getService('EasyAdmin\ThumbnailOverrides')->getWatermark());
            $marked = hash_file('sha256', $thumbnail);

            $this->runDerivative(['watermark' => 'none'] + $args);
            $this->assertNotSame($marked, hash_file('sha256', $thumbnail));
            $this->runDerivative($args);
            $this->assertGreenWatermark($thumbnail);

            $writer = new \Laminas\Log\Writer\Mock();
            $this->getService('Omeka\Logger')->addWriter($writer);
            unlink($path);
            $this->runDerivative($args);
            $this->assertSame($marked, hash_file('sha256', $thumbnail));
            $this->assertTrue($manager->find(Media::class, $id)->hasThumbnails());
            $this->assertStringContainsString('Cannot load the watermark asset', implode("\n", array_column($writer->events, 'message')));
        } finally {
            $manager->remove($manager->find(\Omeka\Entity\Asset::class, $asset->getId()));
            $manager->flush();
        }
    }

    public function testMissingModeSkipsCompleteAndContinuesAfterUploadFailure(): void
    {
        $ids = $this->createMediaWithoutThumbnails(4);
        $manager = $this->getEntityManager();
        $storageIds = [];
        foreach ($ids as $i => $id) {
            $media = $manager->find(Media::class, $id);
            $media->setHasThumbnails($i !== 2);
            $media->setSource('https://staging.invalid/wrong-extension.png');
            $media->setSize(123);
            $media->setSha256(str_repeat('a', 64));
            $storageIds[] = $media->getStorageId();
        }
        $manager->flush();
        $thumbnails = $this->mockThumbnails();
        $thumbnails->expects($this->exactly(4))->method('hasAll')->willReturn(true, false, false, false);
        $attempts = [];
        $thumbnails->method('regenerateMedia')->willReturnCallback(function ($media) use (&$attempts) {
            $attempts[] = $media->getId();
            if (count($attempts) < 3) {
                throw new \RuntimeException('Storage failure');
            }
            return true;
        });
        $this->runDerivative(['media_ids' => $ids, 'thumbnails_to_create' => 'missing']);
        $this->assertSame(array_slice($ids, 1), $attempts);
        foreach ($ids as $i => $id) {
            $media = $manager->find(Media::class, $id);
            $this->assertSame($i !== 2, $media->hasThumbnails());
            $this->assertTrue($media->hasOriginal());
            $this->assertSame($storageIds[$i], $media->getStorageId());
            $this->assertSame('upload', $media->getIngester());
            $this->assertSame('file', $media->getRenderer());
            $this->assertSame('jpg', $media->getExtension());
            $this->assertSame('image/jpeg', $media->getMediaType());
            $this->assertSame(123, (int) $media->getSize());
            $this->assertSame(str_repeat('a', 64), $media->getSha256());
        }
    }

    public function testForcedModeFiltersAndCancellation(): void
    {
        $ids = $this->createMediaWithoutThumbnails(3);
        $manager = $this->getEntityManager();
        $manager->find(Media::class, $ids[0])->setHasThumbnails(true);
        $manager->flush();
        $thumbnails = $this->mockThumbnails();
        $thumbnails->expects($this->never())->method('hasAll');
        $attempts = [];
        $thumbnails->method('regenerateMedia')->willReturnCallback(function ($media) use (&$attempts) {
            $attempts[] = $media->getId();
            return true;
        });
        $args = ['media_ids' => [$ids[0], $ids[1]], 'thumbnails_to_create' => 'all'];
        $this->runDerivative($args, true);
        $this->assertSame([], $attempts);
        $this->runDerivative($args + ['original_without_thumbnails' => true]);
        $this->assertSame([$ids[1]], $attempts);
        $this->runDerivative($args);
        $this->assertSame([$ids[1], $ids[0], $ids[1]], $attempts);
    }

    public function testDeferredBulkUpload(): void
    {
        $ids = $this->createMediaWithoutThumbnails(2);
        $manager = $this->getEntityManager();
        foreach ($ids as $id) {
            $media = $manager->find(Media::class, $id);
            $media->setIngester('bulk_upload');
        }
        $manager->flush();
        $this->mockThumbnails()->expects($this->exactly(2))->method('regenerateMedia')->willReturn(false, true);
        $job = new Job();
        $job->setArgs(['item_id' => $media->getItem()->getId(), 'ingester' => 'bulk_upload', 'only_missing' => true]);
        (new FileDerivativeBulkUpload($job, $this->getApplicationServiceLocator()))->perform();
        $manager->clear();
        $flags = [];
        foreach ($ids as $id) {
            $media = $manager->find(Media::class, $id);
            $this->assertSame('bulk_uploaded', $media->getIngester());
            $flags[] = $media->hasThumbnails();
        }
        $this->assertEqualsCanonicalizing([false, true], $flags);
    }

    public function testWithoutOriginalKeepsIngesterSpecificDownload(): void
    {
        [$id] = $this->createMediaWithoutThumbnails(1);
        $manager = $this->getEntityManager();
        $media = $manager->find(Media::class, $id);
        $media->setHasOriginal(false);
        $media->setIngester('youtube');
        $media->setData(['id' => 'test']);
        $manager->flush();
        $temp = $this->getService('Omeka\File\TempFileFactory')->build();
        $path = $temp->getTempPath();
        $downloader = $this->createMock(\Omeka\File\Downloader::class);
        $downloader->expects($this->once())->method('download')
            ->with('https://img.youtube.com/vi/test/0.jpg')->willReturn($temp);
        $this->getApplicationServiceLocator()->setService('Omeka\File\Downloader', $downloader);
        $thumbnails = $this->mockThumbnails();
        $thumbnails->expects($this->never())->method('regenerateMedia');
        $thumbnails->expects($this->once())->method('storeThumbnails')
            ->with($temp, $media->getStorageId())->willReturn(true);
        $this->runDerivative(['media_ids' => [$id], 'ingesters_rebuild' => ['youtube']]);
        $this->assertFileDoesNotExist($path);
        $this->assertTrue($manager->find(Media::class, $id)->hasThumbnails());
    }

    /**
     * Create media with an original jpeg file and without thumbnails.
     *
     * @return int[]
     */
    protected function createMediaWithoutThumbnails(int $total): array
    {
        $entityManager = $this->getEntityManager();
        $basePath = $this->getBasePath();
        $item = $entityManager->find(\Omeka\Entity\Item::class, $this->createItem()->id());

        $image = imagecreatetruecolor(20, 20);
        ob_start();
        imagejpeg($image);
        $jpeg = ob_get_clean();
        imagedestroy($image);

        $medias = [];
        for ($i = 0; $i < $total; $i++) {
            $storageId = 'easyadmin_test_' . bin2hex(random_bytes(8));
            $file = $basePath . '/original/' . $storageId . '.jpg';
            file_put_contents($file, $jpeg);
            $this->files[] = $file;
            $media = new \Omeka\Entity\Media();
            $media->setItem($item);
            $media->setOwner($item->getOwner());
            $media->setIngester('upload');
            $media->setRenderer('file');
            $media->setStorageId($storageId);
            $media->setExtension('jpg');
            $media->setMediaType('image/jpeg');
            $media->setSource($storageId . '.jpg');
            $media->setHasOriginal(true);
            $media->setHasThumbnails(false);
            $media->setIsPublic(true);
            $media->setCreated(new \DateTime('now'));
            $entityManager->persist($media);
            $medias[] = $media;
        }
        $entityManager->flush();

        foreach (array_keys($this->getService('Config')['thumbnails']['types']) as $type) {
            foreach ($medias as $media) {
                $this->files[] = $basePath . '/' . $type . '/' . $media->getStorageId() . '.jpg';
            }
        }

        $ids = array_map(fn ($media) => $media->getId(), $medias);
        sort($ids);
        return $ids;
    }
}
