<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Fixtures\Integrity;

use DH\Auditor\Exception\TimestampException;
use DH\Auditor\Integrity\Timestamp\Timestamp;
use DH\Auditor\Integrity\Timestamp\TimestampAuthorityInterface;

/**
 * An authority that "timestamps" with the hash itself, or fails; the RFC 3161 tokens are tested in the core.
 */
final class FakeTimestampAuthority implements TimestampAuthorityInterface
{
    /**
     * @var list<string>
     */
    public array $hashes = [];

    /**
     * Run once, the next time the name is read: another process acting meanwhile.
     */
    public ?\Closure $whenNamed = null;

    public function __construct(private readonly string $name = 'fake', public bool $fails = false) {}

    public function getName(): string
    {
        if ($this->whenNamed instanceof \Closure) {
            $whenNamed = $this->whenNamed;
            $this->whenNamed = null;
            $whenNamed();
        }

        return $this->name;
    }

    public function timestamp(string $hash): Timestamp
    {
        if ($this->fails) {
            throw new TimestampException(\sprintf('The timestamp authority %s cannot be reached.', $this->name));
        }

        $this->hashes[] = $hash;

        return new Timestamp('fake', $this->name, base64_encode($hash));
    }
}
