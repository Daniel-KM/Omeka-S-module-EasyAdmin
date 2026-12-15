<?php declare(strict_types=1);

namespace EasyAdmin\File;

use Omeka\Entity\Asset;
use Omeka\Entity\Media;
use Omeka\File\Store\Local;
use Omeka\File\Store\StoreInterface;
use Omeka\File\TempFile;
use Omeka\File\TempFileFactory;

/**
 * Regenerate through the active store without ingesting the original again.
 */
class ManagedThumbnails
{
    protected StoreInterface $store;
    protected TempFileFactory $factory;
    protected array $types;
    protected ManagedFileHttp $http;

    public function __construct(StoreInterface $store, TempFileFactory $factory, array $types, ManagedFileHttp $http)
    {
        $this->store = $store;
        $this->factory = $factory;
        $this->types = $types;
        $this->http = $http;
    }

    public function isLocal(): bool
    {
        return $this->store instanceof Local;
    }

    /**
     * Borrow a local asset or transfer ownership of a verified download to
     * the caller. Never fall back to a local copy for a non-local store.
     */
    public function watermarkPath(Asset $asset): string
    {
        $key = 'asset/' . $asset->getFilename();
        if ($this->isLocal()) {
            $path = $this->store->getLocalPath($key);
            if (!is_file($path) || !is_readable($path)) {
                throw new ManagedFileException('Watermark asset is not readable.');
            }
            return $path;
        }

        $tempFile = $this->factory->build();
        $path = $tempFile->getTempPath();
        if (!$path) {
            throw new ManagedFileException('Cannot allocate a temporary watermark file.');
        }
        try {
            $this->http->download($this->store->getUri($key), $path, null, null);
            if (strpos($tempFile->getMediaType(), 'image/') !== 0) {
                throw new ManagedFileException('Watermark download is not an image.');
            }
            return $path;
        } catch (\Throwable $e) {
            @unlink($path);
            throw $e;
        }
    }

    /**
     * False means confirmed missing. An inconclusive probe throws instead.
     */
    public function hasAll(string $storageId): bool
    {
        foreach ($this->types as $type) {
            $key = $type . '/' . $storageId . '.jpg';
            $exists = $this->isLocal()
                ? is_file($this->store->getLocalPath($key))
                : $this->http->exists($this->store->getUri($key));
            if (!$exists) {
                return false;
            }
        }
        return true;
    }

    public function regenerateMedia(Media $media): bool
    {
        $size = $media->getSize();
        return $this->regenerate(
            $media->getStorageId(),
            $media->getFilename(),
            $size === null ? null : (int) $size,
            $media->getSha256()
        );
    }

    public function regenerate(string $storageId, string $filename, ?int $size = null, ?string $sha256 = null): bool
    {
        if ($storageId === '' || $filename === '') {
            throw new ManagedFileException('Missing managed filename.');
        }
        $key = 'original/' . $filename;
        $tempFile = $this->factory->build();
        // Keep ownership of the factory allocation, never of a borrowed path.
        $owned = $tempFile->getTempPath();
        if (!$owned) {
            throw new ManagedFileException('Cannot allocate a temporary file.');
        }
        try {
            if ($this->isLocal()) {
                $path = $this->store->getLocalPath($key);
                if (!is_file($path)) {
                    throw new ManagedFileException('Original file not found.', 404);
                }
                if (!is_readable($path)) {
                    throw new ManagedFileException('Original file is not readable.', 403);
                }
                $tempFile->setTempPath($path);
            } else {
                $this->http->download($this->store->getUri($key), $owned, $size, $sha256);
                if ($tempFile->getMediaType() === 'text/html') {
                    throw new ManagedFileException('Unexpected HTML instead of the original.');
                }
            }
            $tempFile->setSourceName($filename);
            return $this->storeThumbnails($tempFile, $storageId);
        } finally {
            @unlink($owned);
        }
    }

    /**
     * Core removes generated files after each successful put, but a thrown
     * put leaves that and subsequent derivatives behind. Track only paths
     * returned for this source, even with a shared event manager.
     */
    public function storeThumbnails(TempFile $source, string $storageId): bool
    {
        if ($this->isLocal()) {
            foreach ($this->types as $type) {
                $path = $this->store->getLocalPath($type . '/' . $storageId . '.jpg');
                if (file_exists($path) && !is_writable($path)) {
                    throw new ManagedFileException('Derivative is not writable.');
                }
            }
        }
        $source->setStorageId($storageId);
        $paths = [];
        $events = $source->getEventManager();
        $listener = $events->attach('easyadmin.thumbnail.created', static function ($event) use ($source, &$paths) {
            if ($event->getTarget() === $source) {
                $paths[] = $event->getParam('path');
            }
        });
        try {
            return $source->storeThumbnails();
        } catch (\Throwable $e) {
            // Core generates every type before starting the first put.
            if ($paths && count($paths) === count($this->types)) {
                throw new ManagedFileException('Possible partial thumbnail write. Retry all types. (' . get_class($e) . ')');
            }
            throw $e;
        } finally {
            $events->detach($listener, 'easyadmin.thumbnail.created');
            foreach ($paths as $path) {
                if ($path !== $source->getTempPath() && is_file($path)) {
                    @unlink($path);
                }
            }
        }
    }
}
