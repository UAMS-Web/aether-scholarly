<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Import;

use UAMSWeb\Aether\Scholarly\Publications\WorkRecord;

/**
 * What a parser read from a file.
 */
final readonly class ImportResult
{
    /**
     * @param  list<WorkRecord>  $works  The works that could be read, in file order.
     * @param  list<string>  $problems  A description of each entry or row that could not be read, each naming its line.
     */
    public function __construct(public array $works, public array $problems) {}
}
