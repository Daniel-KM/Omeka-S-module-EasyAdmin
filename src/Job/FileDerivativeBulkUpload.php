<?php declare(strict_types=1);

namespace EasyAdmin\Job;

use EasyAdmin\File\ManagedFileException;
use Omeka\Job\AbstractJob;

/**
 * Create thumbnails for media ingested via bulk_upload.
 *
 * Warning: This job may be instantiated as a "fake job" (not persisted to DB)
 * when called from a background process (see Module::handleAfterSaveItem).
 * In this case:
 * - $this->job->getId() returns null
 * - shouldStop() should NOT be used as there's no DB record to check
 *
 * @todo Merge with FileDerivative?
 * @see \EasyAdmin\Job\FileDerivative
 */
class FileDerivativeBulkUpload extends AbstractJob
{
    /**
     * Limit for the loop to avoid heavy sql requests.
     *
     * @var int
     */
    const SQL_LIMIT = 25;

    public function perform(): void
    {
        $services = $this->getServiceLocator();

        $services->get('EasyAdmin\ThumbnailOverrides')->runWithWatermark(null, function () {
            $this->rebuild();
        });
    }

    protected function rebuild(): void
    {
        $services = $this->getServiceLocator();

        // Log is a dependency of the module, so add some data.
        // Note: job->getId() may be null if this is a fake job (not persisted).
        $referenceIdProcessor = new \Laminas\Log\Processor\ReferenceId();
        $jobId = $this->job->getId() ?? ('fake_' . getmypid() . '_' . time());
        $referenceIdProcessor->setReferenceId('bulk/upload/job_' . $jobId);

        $logger = $services->get('Omeka\Logger');
        $logger->addProcessor($referenceIdProcessor);

        // The api cannot update value "has_thumbnails", so use entity manager.

        /**
         * @var \EasyAdmin\File\ManagedThumbnails $thumbnails
         * @var \Doctrine\ORM\EntityManager $entityManager
         * @var \Doctrine\ORM\EntityRepository $mediaRepository
         */
        $thumbnails = $services->get('EasyAdmin\ManagedThumbnails');
        $entityManager = $services->get('Omeka\EntityManager');
        $mediaRepository = $entityManager->getRepository(\Omeka\Entity\Media::class);

        $itemId = (int) $this->getArg('item_id');
        if (!$itemId) {
            return;
        }

        $criterias = [
            'item' => $itemId,
            'hasOriginal' => true,
            'renderer' => 'file',
        ];

        $ingester = $this->getArg('ingester');
        if ($ingester) {
            $criterias['ingester'] = $ingester;
        }

        if ($this->getArg('only_missing')) {
            $criterias['hasThumbnails'] = false;
        }

        // It is useless to set a loop/chunk process? Useless anyway: if the
        // module can load many medias with an item, it can process them all in
        // one loop.

        $medias = $mediaRepository->findBy($criterias);
        if (!count($medias)) {
            return;
        }

        /** @var \Omeka\Entity\Media $media */
        foreach ($medias as $key => $media) {
            if ($this->job->getId() && $this->shouldStop()) {
                $entityManager->flush();
                return;
            }

            // Avoid re-dispatching deferred uploads, even after a failure.
            $media->setIngester('bulk_uploaded');
            try {
                if ($thumbnails->regenerateMedia($media)) {
                    $media->setHasThumbnails(true);
                } else {
                    $logger->err(
                        'Media #{media_id}: an issue occurred during thumbnail creation or it is not thumbnailable.', // @translate
                        ['media_id' => $media->getId()]
                    );
                }
            } catch (\Throwable $e) {
                $logger->err(
                    'Media #{media_id}: derivative creation failed: {reason}', // @translate
                    ['media_id' => $media->getId(), 'reason' => $e instanceof ManagedFileException ? $e->getMessage() : get_class($e)]
                );
            }

            $entityManager->persist($media);
            unset($media);

            if (++$key % self::SQL_LIMIT === 0) {
                $entityManager->flush();
            }
        }

        // Remaining medias (none because there is a single loop).
        $entityManager->flush();

        // Run the process that are skipped (image size, image tiler).
        // No need to use the dispatcher, use the current job.

        $hasMediaDimension = class_exists(\IiifServer\Job\MediaDimensions::class);
        $hasBulkSizer = class_exists(\ImageServer\Job\BulkSizer::class);
        if (!$hasMediaDimension && !$hasBulkSizer) {
            return;
        }

        $settings = $services->get('Omeka\Settings');
        // Manage old version of ImageServer. Tiles are useless with an
        // external image server.
        $imageServerTileAuto = $hasBulkSizer
            && $settings->get('imageserver_tile_mode', $settings->get('imageserver_tile_manual') ? 'manual' : 'auto') === 'auto';
        // Don't run bulksizer if MediaDimension is done.
        if ($hasMediaDimension && !$imageServerTileAuto) {
            $subJobClasses = [
                \IiifServer\Job\MediaDimensions::class,
            ];
        } elseif ($hasMediaDimension) {
            $subJobClasses = [
                \IiifServer\Job\MediaDimensions::class,
                \ImageServer\Job\BulkTiler::class,
            ];
        } elseif (!$imageServerTileAuto) {
            $subJobClasses = [
                \ImageServer\Job\BulkSizer::class,
            ];
        } else {
            $subJobClasses = [
                \ImageServer\Job\BulkSizerAndTiler::class,
            ];
        }

        // All the jobs have the same arguments (query).
        $args = [
            'tasks' => ['size', 'tile'],
            'query' => ['id' => $itemId],
            'filter' => 'unsized',
            'remove_destination' => 'skip',
            'update_renderer' => false,
        ];
        $this->job->setArgs($args);
        foreach ($subJobClasses as $subJobClass) {
            $subJob = new $subJobClass($this->job, $services);
            $subJob->perform();
        }
    }
}
