<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Sources;

use RuntimeException;

/**
 * A publication source could not be read: it answered with an error, could not
 * be reached, or returned a payload the add-on cannot interpret.
 */
final class SourceException extends RuntimeException {}
