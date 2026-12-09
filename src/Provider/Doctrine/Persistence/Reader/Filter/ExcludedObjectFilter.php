<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter;

use DH\Auditor\Provider\Doctrine\Persistence\Reader\Query;

/**
 * Leaves out the entries of one object.
 *
 * @internal used by Reader::createRootQuery(): the entries of the root itself, read by their own query, also indexed
 *           under the root (see the root_resolver option) are read once
 */
final readonly class ExcludedObjectFilter implements FilterInterface
{
    public function __construct(private string $objectId) {}

    public function getName(): string
    {
        return Query::OBJECT_ID;
    }

    public function getSQL(): array
    {
        return ['sql' => 'at.object_id <> :excluded_object_id', 'params' => ['excluded_object_id' => $this->objectId]];
    }
}
