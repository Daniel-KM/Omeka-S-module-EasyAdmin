<?php declare(strict_types=1);

namespace EasyAdminTest\Integration;

use CommonTest\Bootstrap;
use EasyAdmin\Job\FileDerivative;
use EasyAdmin\Job\FileDerivativeBulkUpload;
use EasyAdminTest\EasyAdminTestTrait;
use Omeka\Api\Request;
use Omeka\Entity\Item;
use Omeka\Entity\Job;
use Omeka\Entity\Media;
use Omeka\Stdlib\ErrorStore;
use Omeka\Test\AbstractHttpControllerTestCase;

/**
 * Opt-in only. See tests/integration/README.md for the disposable Moto setup.
 */
class AnyCloudTest extends AbstractHttpControllerTestCase
{
    use EasyAdminTestTrait;

    public function testRegeneration(): void
    {
        $directory = getenv('EASYADMIN_MOTO_FIXTURES');
        if (!$directory) {
            $this->markTestSkipped('Requires a disposable Moto server and image fixtures.');
        }
        Bootstrap::installModules(['AnyCloud']);
        $services = Bootstrap::getApplication()->getServiceManager();
        $adapter = getenv('EASYADMIN_MOTO_ADAPTER') ?: 'aws';
        $this->assertContains($adapter, ['aws', 'wasabi', 'allas']);
        $this->assertArrayNotHasKey($adapter, $services->get('Config')['file_store']);
        $settings = $services->get('Omeka\Settings');
        $settings->set('anycloud_' . $adapter, [
            $adapter . '_endpoint' => 'http://127.0.0.1:5011',
            $adapter . '_key' => 'moto',
            $adapter . '_secret' => 'moto',
            $adapter . '_region' => 'us-east-1',
            $adapter . '_bucket' => 'easyadmin-test',
        ]);
        $settings->set('anycloud_adapter', ['adapter' => $adapter]);
        $this->loginAdmin();
        $store = $this->getService('Omeka\File\Store');
        $this->assertInstanceOf(\AnyCloud\File\Store\Flysystem::class, $store);
        $this->assertSame('http://127.0.0.1:5011/easyadmin-test/test', $store->getUri('test'));

        $before = glob(sys_get_temp_dir() . '/omeka*');
        $asset = $this->createWatermarkAsset();
        $this->assertFileDoesNotExist($this->getBasePath() . '/asset/' . $asset->getFilename());
        $this->settings()->set('easyadmin_thumbnail_watermark_asset', $asset->getId());
        $this->settings()->set('easyadmin_thumbnail_watermark_opacity', 100);
        $fixtures = glob($directory . '/image.*');
        $this->assertNotEmpty($fixtures);
        $em = $this->getEntityManager();
        $item = $em->find(Item::class, $this->createItem()->id());
        $originals = [];
        foreach ($fixtures as $fixture) {
            $media = new Media();
            $media->setItem($item);
            $media->setOwner($item->getOwner());
            $media->setRenderer('file');
            $media->setIngester('upload');
            $media->setSource(basename($fixture));
            $media->setCreated(new \DateTime());
            $media->setIsPublic(true);
            $temp = $this->getService('Omeka\File\TempFileFactory')->build();
            copy($fixture, $temp->getTempPath());
            $temp->setSourceName(basename($fixture));
            $errors = new ErrorStore();
            $temp->mediaIngestFile($media, new Request('create', 'media'), $errors);
            $this->assertFalse($errors->hasErrors());
            $this->assertTrue($media->hasThumbnails(), basename($fixture));
            $this->assertGreenWatermark($store->getUri('large/' . $media->getStorageId() . '.jpg'));
            $this->assertSame($before, glob(sys_get_temp_dir() . '/omeka*'));
            $em->persist($media);
            $em->flush();
            $originals[$media->getId()] = [$media->getStorageId(), hash_file('sha256', $fixture)];
        }

        $sizes = ['large' => [800, 400], 'medium' => [400, 200], 'square' => [200, 200]];
        foreach (['missing', 'all', 'deferred'] as $mode) {
            foreach ($originals as $id => [$storageId]) {
                $this->assertTrue($em->find(Media::class, $id)->hasThumbnails());
                $this->assertTrue($this->getService('EasyAdmin\ManagedThumbnails')->hasAll($storageId));
                if ($mode === 'missing') {
                    $store->delete("medium/$storageId.jpg");
                    $this->assertFalse($this->getService('EasyAdmin\ManagedThumbnails')->hasAll($storageId));
                } elseif ($mode === 'deferred') {
                    foreach (array_keys($sizes) as $type) {
                        $store->delete("$type/$storageId.jpg");
                    }
                    $entity = $em->find(Media::class, $id);
                    $entity->setHasThumbnails(false);
                    $entity->setIngester('bulk_upload');
                } else {
                    // An existing but wrong-size derivative must be overwritten.
                    $store->put($directory . '/image.jpg', "large/$storageId.jpg");
                }
            }
            $job = new Job();
            if ($mode === 'deferred') {
                $em->flush();
                $job->setArgs(['item_id' => $item->getId(), 'ingester' => 'bulk_upload', 'only_missing' => true]);
                (new FileDerivativeBulkUpload($job, $this->getApplicationServiceLocator()))->perform();
            } else {
                $job->setClass(FileDerivative::class);
                $job->setStatus(Job::STATUS_IN_PROGRESS);
                $job->setArgs([
                    'media_ids' => array_keys($originals),
                    'thumbnails_to_create' => $mode,
                    'ingesters_rebuild' => ['has_original'],
                ]);
                $em->persist($job);
                $em->flush();
                (new FileDerivative($job, $this->getApplicationServiceLocator()))->perform();
            }
            $em->clear();
            foreach ($originals as $id => [$storageId, $sha256]) {
                $media = $this->api()->read('media', $id)->getContent();
                $this->assertSame($storageId, $media->storageId());
                $this->assertTrue($media->hasThumbnails());
                $this->assertSame($mode === 'deferred' ? 'bulk_uploaded' : 'upload', $media->ingester());
                $this->assertFileDoesNotExist($this->getBasePath() . '/original/' . $media->filename());
                $this->assertSame($sha256, hash_file('sha256', $media->originalUrl()));
                foreach ($sizes as $type => $size) {
                    $this->assertGreenWatermark($media->thumbnailUrl($type));
                    $info = getimagesize($media->thumbnailUrl($type));
                    $this->assertSame('image/jpeg', $info['mime']);
                    $this->assertSame($size, [$info[0], $info[1]]);
                }
            }
            $this->assertSame($before, glob(sys_get_temp_dir() . '/omeka*'));
            $this->assertFileDoesNotExist($this->getBasePath() . '/asset/' . $asset->getFilename());
        }

        // An unavailable watermark must not replace good thumbnails with
        // unmarked images. A new job must not reuse the previous job's PNG.
        $store->delete('asset/' . $asset->getFilename());
        $writer = new \Laminas\Log\Writer\Mock();
        $this->getService('Omeka\Logger')->addWriter($writer);
        $job = new Job();
        $job->setClass(FileDerivative::class);
        $job->setStatus(Job::STATUS_IN_PROGRESS);
        $job->setArgs(['media_ids' => array_keys($originals), 'thumbnails_to_create' => 'all']);
        $em->persist($job);
        $em->flush();
        (new FileDerivative($job, $this->getApplicationServiceLocator()))->perform();
        $this->assertStringContainsString('Cannot load the watermark asset', implode("\n", array_column($writer->events, 'message')));
        foreach ($originals as $id => [$storageId]) {
            $this->assertGreenWatermark($store->getUri("medium/$storageId.jpg"));
            $this->assertTrue($em->find(Media::class, $id)->hasThumbnails());
        }
        $this->assertSame($before, glob(sys_get_temp_dir() . '/omeka*'));
    }
}
