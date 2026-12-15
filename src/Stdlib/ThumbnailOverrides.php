<?php declare(strict_types=1);

namespace EasyAdmin\Stdlib;

use EasyAdmin\File\ManagedFileException;

/**
 * Options of the thumbnails set for the current process, for example by the
 * task to rebuild them, that override the main settings.
 */
class ThumbnailOverrides
{
    /**
     * @var array|false|null Null for the main settings, false for no watermark,
     * else the keys "asset", "opacity" and "size".
     */
    protected $watermark = null;

    /**
     * Omeka builds a new thumbnailer per source. Reuse the resolved watermark
     * only within a job, including across Doctrine clear() calls.
     *
     * @var array|null Null outside a job, empty until first use.
     */
    private ?array $cache = null;

    /**
     * @return array|false|null
     */
    public function getWatermark()
    {
        return $this->watermark;
    }

    /**
     * @param array|false|null $watermark
     */
    public function setWatermark($watermark): self
    {
        $this->watermark = $watermark;
        return $this;
    }

    public function resolveWatermark(callable $build): ?ThumbnailWatermark
    {
        if ($this->cache === null) {
            return $build();
        }
        if (!$this->cache) {
            // Do not repeatedly request a missing or inaccessible asset.
            try {
                $this->cache['watermark'] = $build();
            } catch (\Throwable $e) {
                $this->cache['failed'] = true;
                throw $e;
            }
        }
        if (isset($this->cache['failed'])) {
            throw new ManagedFileException('Watermark unavailable for this job.');
        }
        return $this->cache['watermark'];
    }

    /**
     * @param array|false|null $watermark
     */
    public function runWithWatermark($watermark, callable $process): void
    {
        $previous = [$this->watermark, $this->cache];
        $this->watermark = $watermark;
        $this->cache = [];
        try {
            $process();
        } finally {
            if (isset($this->cache['watermark'])) {
                $this->cache['watermark']->release();
            }
            [$this->watermark, $this->cache] = $previous;
        }
    }
}
