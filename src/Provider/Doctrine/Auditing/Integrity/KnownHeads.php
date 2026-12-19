<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Auditing\Integrity;

use Doctrine\DBAL\Connection;

/**
 * Chain heads known to exist, by connection: ChainHeads checks that a head exists before it locks it once per
 * provider, not once per transaction.
 *
 * @internal
 */
final class KnownHeads
{
    /**
     * @var \WeakMap<Connection, array<string, true>>
     */
    private \WeakMap $heads;

    public function __construct()
    {
        $this->heads = new \WeakMap();
    }

    public function has(Connection $connection, string $auditTable): bool
    {
        return isset($this->heads[$connection][mb_strtolower($auditTable)]);
    }

    /**
     * @param iterable<string> $auditTables
     */
    public function add(Connection $connection, iterable $auditTables): void
    {
        $heads = $this->heads[$connection] ?? [];
        foreach ($auditTables as $auditTable) {
            $heads[mb_strtolower($auditTable)] = true;
        }

        $this->heads[$connection] = $heads;
    }

    /**
     * @param iterable<string> $auditTables
     */
    public function forget(Connection $connection, iterable $auditTables): void
    {
        $heads = $this->heads[$connection] ?? [];
        foreach ($auditTables as $auditTable) {
            unset($heads[mb_strtolower($auditTable)]);
        }

        $this->heads[$connection] = $heads;
    }

    public function clear(): void
    {
        $this->heads = new \WeakMap();
    }
}
