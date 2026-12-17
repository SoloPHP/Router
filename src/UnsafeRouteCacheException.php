<?php

declare(strict_types=1);

namespace Solo\Router;

use RuntimeException;

/** The configured cache path points to a file that does not look like a route cache. */
final class UnsafeRouteCacheException extends RuntimeException
{
}
