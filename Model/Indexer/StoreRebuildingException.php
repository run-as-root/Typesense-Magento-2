<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Model\Indexer;

/**
 * An update could not get a store view because its full rebuild is still running. Waiting longer is the
 * remedy, so this is not a failed attempt.
 */
class StoreRebuildingException extends \RuntimeException
{
}
