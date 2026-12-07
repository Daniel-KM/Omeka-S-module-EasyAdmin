<?php declare(strict_types=1);

namespace EasyAdmin\Stdlib;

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
}
