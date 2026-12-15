<?php declare(strict_types=1);

namespace EasyAdmin\File;

/**
 * Safe to log. Never include a store URI or an underlying exception message.
 */
class ManagedFileException extends \RuntimeException
{
}
