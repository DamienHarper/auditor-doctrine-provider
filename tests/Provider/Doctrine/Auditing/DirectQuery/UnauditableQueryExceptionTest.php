<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Auditing\DirectQuery;

use DH\Auditor\Provider\Doctrine\Auditing\DirectQuery\UnauditableQueryException;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class UnauditableQueryExceptionTest extends TestCase
{
    public function testTheMessageTellsTheTableTheEntitiesAndTheReason(): void
    {
        $exception = new UnauditableQueryException('post', [Post::class], 'it writes to several tables');

        $this->assertSame('post', $exception->table);
        $this->assertSame([Post::class], $exception->entities);
        $this->assertSame('it writes to several tables', $exception->reason);
        $this->assertSame(
            'The changes of a direct statement on "post" ('.Post::class.') cannot be audited: it writes to several tables. Run it with auditing disabled for these entities, or set "direct_queries_unsupported" to "log" to run such statements without audit.',
            $exception->getMessage(),
        );
    }
}
