<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Persistence\Revert;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Exception\RevertException;
use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Doctrine\Auditing\Transaction\TransactionHydrator;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Model\Transaction;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Reader;
use DH\Auditor\Provider\Doctrine\Persistence\Revert\Reverter;
use DH\Auditor\Provider\Doctrine\Service\AuditingService;
use DH\Auditor\Provider\Doctrine\Service\StorageService;
use DH\Auditor\Revert\ConflictStrategy;
use DH\Auditor\Revert\Obstacle;
use DH\Auditor\Revert\ObstacleKind;
use DH\Auditor\Revert\RevertOperation;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Attribute\DummyCategoryResolver;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Inheritance\Joined\Animal;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Inheritance\Joined\Cat;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Inheritance\SingleTable\Car;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Inheritance\SingleTable\Vehicle;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Revert\Box;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Revert\BoxItem;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Revert\Card;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Revert\Cart;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Revert\CartLine;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Revert\Claim;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Revert\Member;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Revert\NonceType;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Revert\Product;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Revert\ProductStatus;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Revert\Sheet;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Revert\UuidBinaryType;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Revert\Warranty;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\DefaultSchemaSetupTrait;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\LoadClassMetadataEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;
use Gedmo\Blameable\BlameableListener;
use Gedmo\Timestampable\TimestampableListener;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Every kind of field, of identifier and of inheritance goes back to the database as it was.
 *
 * @internal
 */
#[Small]
final class ReverterMappingTest extends TestCase
{
    use DefaultSchemaSetupTrait;

    #[TestWith([true])]
    #[TestWith([false])]
    public function testADeletedEntityHasItsValuesAgain(bool $snapshot): void
    {
        $this->assertSame($snapshot, $this->provider->getConfiguration()->isFullSnapshotOnRemoveEnabled());
        $product = $this->product();
        $id = $product->id;
        $before = $this->row($id);
        $transaction = $this->flush(fn () => $this->entityManager()->remove($product), Product::class);

        $plan = new Reverter($this->provider)->plan($transaction);
        $this->assertSame([ObstacleKind::MaskedValue], array_column($plan->obstacles, 'kind'));

        $plan = new Reverter($this->provider)->revert($transaction, ConflictStrategy::Skip);

        $this->assertSame(array_replace($before, ['secret' => null, 'note' => null, 'version' => 1]), $this->row($id));
        $this->assertSame($snapshot ? ['secret', 'note'] : ['secret', 'token', 'pin', 'note'], array_column($plan->notices, 'field'));
        $product = $this->entityManager()->find(Product::class, $id);
        $this->assertSame(ProductStatus::Published, $product->status);
        $this->assertSame(['color' => 'red', 'sizes' => [1, 2]], $product->options);
        $this->assertSame(30, $product->size->width);
    }

    /**
     * The entry of a creation leaves out the fields that are null.
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testAnEmptyFieldDoesNotTakeTheDefaultValueOfItsClass(bool $snapshot): void
    {
        $product = $this->product(static function (Product $product): void {
            $product->origin = null;
            $product->codes = [];
        });
        $id = $product->id;
        $before = $this->row($id);
        $transaction = $this->flush(fn () => $this->entityManager()->remove($product), Product::class);

        $plan = new Reverter($this->provider)->revert($transaction, ConflictStrategy::Skip);

        $this->assertNull($before['origin']);
        $this->assertSame(array_replace($before, ['secret' => null, 'note' => null, 'version' => 1]), $this->row($id));
        $notices = \array_map(static fn (Obstacle $notice): array => [$notice->kind, $notice->field], $plan->notices);
        $this->assertSame(!$snapshot, \in_array([ObstacleKind::UnknownState, 'origin'], $notices, true));
        $this->assertNotContains('codes', array_column($plan->notices, 'field'));
    }

    /**
     * Nothing tells that such a field was empty: it is left to its class.
     */
    #[TestWith(['origin', 'FR'])]
    #[TestWith(['pin', '0000'])]
    public function testAFieldThatTheEntriesDoNotTellHasTheDefaultValueOfItsClass(string $field, string $default): void
    {
        if ('origin' === $field) {
            $this->provider->getConfiguration()->setEntities([Product::class => ['enabled' => true, 'ignored_columns' => [$field]]]);
        }

        $product = $this->product(static fn (Product $product): string => $product->pin = '1234');
        $id = $product->id;
        $transaction = $this->flush(fn () => $this->entityManager()->remove($product), Product::class);

        $plan = new Reverter($this->provider)->revert($transaction, ConflictStrategy::Skip);

        $this->entityManager()->clear();
        $this->assertSame($default, $this->entityManager()->find(Product::class, $id)?->{$field});
        $kinds = array_column(array_filter($plan->notices, static fn (Obstacle $notice): bool => $notice->field === $field), 'kind');
        $this->assertCount(1, $kinds);
        $this->assertNotContains(ObstacleKind::UnknownState, $kinds);
    }

    public function testAnUpdateOfEveryField(): void
    {
        $product = $this->product();
        $before = $this->row($product->id);
        $transaction = $this->flush(static function () use ($product): void {
            $product->status = ProductStatus::Draft;
            $product->price = '10.00';
            $product->weight = 3.0;
            $product->available = false;
            $product->views = null;
            $product->releasedOn = null;
            $product->options = ['color' => 'blue', 'new' => ['a' => 1]];
            $product->codes = ['z'];
            $product->size->width = null;
        }, Product::class);

        $plan = new Reverter($this->provider)->revert($transaction);

        $this->assertCount(9, $plan->operations[0]->values);
        $this->assertSame(array_replace($before, ['version' => 3]), $this->row($product->id));
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testTheDateOfTheLastUpdateIsNoConflict(bool $gedmo): void
    {
        $listener = new TimestampableListener();
        if ($gedmo) {
            $this->entityManager()->getEventManager()->addEventSubscriber($listener);
        }

        $product = $this->product();
        $this->flush(static fn (): \DateTimeImmutable => $product->updatedAt = new \DateTimeImmutable('2020-01-01'), Product::class);
        $transaction = $this->flush(static function () use ($product, $gedmo): void {
            $product->sku = 'B';
            if (!$gedmo) {
                $product->updatedAt = new \DateTimeImmutable('-2 seconds');
            }
        }, Product::class);
        $this->flush(static function () use ($product): void {
            $product->weight = 9.0;
            $product->updatedAt = new \DateTimeImmutable('+1 hour');
        }, Product::class);

        $plan = new Reverter($this->provider)->revert($transaction);

        $this->assertSame([['sku' => null]], array_column($plan->operations, 'values'));
        $this->assertTrue(new Reverter($this->provider)->plan($transaction)->isEmpty());
    }

    public function testAValueTakenSinceIsRefusedByTheDatabase(): void
    {
        $product = $this->product();
        $this->flush(static fn (): string => $product->sku = 'A', Product::class);
        $transaction = $this->flush(static fn (): string => $product->sku = 'B', Product::class);
        $this->flush(function (): void {
            $other = new Product();
            $other->sku = 'A';
            $this->entityManager()->persist($other);
        }, Product::class);

        try {
            new Reverter($this->provider)->revert($transaction);
            $this->fail('The SKU is taken.');
        } catch (RevertException $exception) {
            $this->assertSame([ObstacleKind::Rejected], array_column($exception->plan->obstacles, 'kind'));
            $this->assertNull($exception->plan->obstacles[0]->object, 'Doctrine does not tell which entity was refused.');
            $this->assertInstanceOf(UniqueConstraintViolationException::class, $exception->getPrevious());
        }

        $this->assertSame('B', $this->row($product->id)['sku']);
    }

    public function testABinaryValueIsNotReadFromTheEntries(): void
    {
        $product = $this->product();
        $transaction = $this->flush(static function () use ($product): void {
            $product->hash = 'abc';
        }, Product::class);

        $this->assertSame([ObstacleKind::UnreadableValue], array_column(new Reverter($this->provider)->plan($transaction)->obstacles, 'kind'));
    }

    public function testTheAuthorOfTheLastUpdateIsNoConflict(): void
    {
        $listener = new BlameableListener();
        $listener->setUserValue('ann');
        $this->entityManager()->getEventManager()->addEventSubscriber($listener);
        $product = $this->product();
        $listener->setUserValue('bob');
        $transaction = $this->flush(static fn (): string => $product->sku = 'B', Product::class);
        $listener->setUserValue('carl');
        $this->flush(static fn (): float => $product->weight = 9.0, Product::class);
        $this->assertSame('carl', $this->row($product->id)['updated_by'] ?? $this->row($product->id)['updatedby'] ?? $this->row($product->id)['updatedBy']);

        $this->assertSame([['sku' => null]], array_column(new Reverter($this->provider)->plan($transaction)->operations, 'values'));
    }

    /**
     * Compared with what the entry holds, such a value would always seem changed since.
     */
    public function testAValueThatItsTypeNeverWritesTwiceInTheSameWay(): void
    {
        $product = $this->product();
        $transaction = $this->flush(static function () use ($product): void {
            $product->token = 'secret';
            $product->sku = 'B';
        }, Product::class);

        $this->assertSame([ObstacleKind::UnreadableValue], array_column(new Reverter($this->provider)->plan($transaction)->obstacles, 'kind'));
        $plan = new Reverter($this->provider)->revert($transaction, ConflictStrategy::Skip);
        $this->assertSame([['sku' => null]], array_column($plan->operations, 'values'));
        $this->entityManager()->clear();
        $this->assertSame('secret', $this->entityManager()->find(Product::class, $product->id)?->token);
    }

    /**
     * @param array<string, mixed> $options
     */
    #[TestWith([['ignored_columns' => ['sku']]])]
    #[TestWith([['audited_columns' => ['price']]])]
    #[TestWith([[], true])]
    public function testAFieldThatIsNotAuditedAnyMore(array $options, bool $resolver = false): void
    {
        $product = $this->product();
        $transaction = $this->flush(static function () use ($product): void {
            $product->sku = 'B';
            $product->price = '10.00';
        }, Product::class);
        $configuration = $this->provider->getConfiguration();
        $configuration->setEntities([Product::class => ['enabled' => true] + $options]);
        if ($resolver) {
            $configuration->setIgnoredColumnsResolver(static fn (): array => ['sku']);
        }

        $obstacles = new Reverter($this->provider)->plan($transaction)->obstacles;
        $this->assertSame([[ObstacleKind::UnreadableValue, 'sku']], \array_map(static fn (Obstacle $obstacle): array => [$obstacle->kind, $obstacle->field], $obstacles));
        new Reverter($this->provider)->revert($transaction, ConflictStrategy::Skip);
        $this->assertSame(['B', '12.50'], [$this->row($product->id)['sku'], number_format((float) $this->row($product->id)['price'], 2)]);
    }

    /**
     * @param array<string, mixed> $options
     */
    #[TestWith([true, ['ignored_columns' => ['sku']]])]
    #[TestWith([true, ['audited_columns' => ['price']]])]
    public function testAFieldOfADeletedEntityThatIsNotAuditedAnyMore(bool $snapshot, array $options): void
    {
        $this->assertSame($snapshot, $this->provider->getConfiguration()->isFullSnapshotOnRemoveEnabled());
        $product = $this->product();
        $this->flush(static fn (): string => $product->sku = 'B', Product::class);
        $transaction = $this->flush(fn () => $this->entityManager()->remove($product), Product::class);
        $this->provider->getConfiguration()->setEntities([Product::class => ['enabled' => true] + $options]);

        $obstacles = new Reverter($this->provider)->plan($transaction)->obstacles;
        $this->assertContains([ObstacleKind::UnreadableValue, 'sku'], \array_map(static fn (Obstacle $obstacle): array => [$obstacle->kind, $obstacle->field], $obstacles));
    }

    public function testADocumentReplacedByNull(): void
    {
        $product = $this->product();
        $transaction = $this->flush(static fn (): null => $product->options = null, Product::class);

        $plan = new Reverter($this->provider)->revert($transaction);
        $this->assertSame([], $plan->notices);
        $this->entityManager()->clear();
        $this->assertSame(['color' => 'red', 'sizes' => [1, 2]], $this->entityManager()->find(Product::class, $product->id)?->options);
    }

    /**
     * Two flushes of one transaction: the entries of its insertions are written before the ones of its removals.
     */
    public function testAnEntityReplacedByAnotherWithTheSameIdentifier(): void
    {
        [$uuid, $first, $second] = ['5f0c2c9e-8a63-4f0e-9d8b-0d2c1b5a7e11', $this->product(), $this->product()];
        $sheet = new Sheet($uuid, $first);
        $this->flush(fn () => $this->entityManager()->persist($sheet), Sheet::class);
        $transaction = $this->flush(fn () => $this->entityManager()->wrapInTransaction(static function (EntityManagerInterface $entityManager) use ($sheet, $uuid, $second): void {
            $entityManager->remove($sheet);
            $entityManager->flush();
            $entityManager->persist(new Sheet($uuid, $second));
        }), Sheet::class);

        $plan = new Reverter($this->provider)->revert($transaction);

        $this->assertSame(['update'], \array_map(static fn (RevertOperation $operation): string => $operation->kind->value, $plan->operations));
        $this->entityManager()->clear();
        $this->assertSame($first->id, $this->entityManager()->find(Sheet::class, $uuid)?->product->id);
    }

    public function testAnEntityDeletedByALaterFlushOfTheTransactionIsReferredToAgain(): void
    {
        [$first, $second] = [$this->product(), $this->product()];
        $id = $first->id;
        $sheet = new Sheet('5f0c2c9e-8a63-4f0e-9d8b-0d2c1b5a7e11', $first);
        $this->flush(fn () => $this->entityManager()->persist($sheet), Sheet::class);
        $transaction = $this->flush(fn () => $this->entityManager()->wrapInTransaction(static function (EntityManagerInterface $entityManager) use ($sheet, $first, $second): void {
            $sheet->product = $second;
            $entityManager->flush();
            $entityManager->remove($first);
        }), Sheet::class);

        new Reverter($this->provider)->revert($transaction, ConflictStrategy::Skip);
        $this->entityManager()->clear();
        $this->assertSame($id, $this->entityManager()->find(Sheet::class, $sheet->uuid)?->product->id);
    }

    /**
     * The "ignored_columns_resolver" decides for each entity: the other ones are reverted.
     */
    public function testAFieldThatIsNotAuditedForOneEntity(): void
    {
        [$first, $second] = [$this->product(), $this->product()];
        $transaction = $this->flush(static function () use ($first, $second): void {
            $first->price = '15.00';
            $second->price = '15.00';
        }, Product::class);
        $this->provider->getConfiguration()->setIgnoredColumnsResolver(static fn (object $entity): array => $entity instanceof Product && $entity->id === $first->id ? ['price'] : []);

        $plan = new Reverter($this->provider)->plan($transaction);
        $this->assertSame([[ObstacleKind::UnreadableValue, (string) $first->id]], \array_map(static fn (Obstacle $obstacle): array => [$obstacle->kind, $obstacle->object->id], $plan->obstacles));
        new Reverter($this->provider)->revert($transaction, ConflictStrategy::Skip);
        $this->assertEqualsWithDelta(15.0, (float) $this->row($first->id)['price'], 0.001);
        $this->assertEqualsWithDelta(12.5, (float) $this->row($second->id)['price'], 0.001);
    }

    /**
     * Its entries are read with the ones of the other entities of its table.
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testAnEntityThatIsNotAuditedAnyMoreIsAnObstacle(bool $snapshot): void
    {
        $this->assertSame($snapshot, $this->provider->getConfiguration()->isFullSnapshotOnRemoveEnabled());
        [$vehicle, $car] = [new Vehicle(), new Car()];
        foreach ([$vehicle, $car] as $entity) {
            $this->entityManager()->persist($entity->setLabel('A')->setWheels(4));
        }

        $this->entityManager()->flush();
        $car = $this->entityManager()->find(Car::class, $id = $car->getId());
        $transaction = $this->flush(function () use ($vehicle, $car): void {
            $this->entityManager()->remove($vehicle);
            $this->entityManager()->remove($car);
        }, Vehicle::class);
        $this->provider->getConfiguration()->setEntities([Vehicle::class => ['enabled' => true]]);

        $plan = new Reverter($this->provider)->plan($transaction, ConflictStrategy::Skip);

        $this->assertSame([[ObstacleKind::Unsupported, Car::class.'#'.$id]], \array_map(static fn (Obstacle $obstacle): array => [$obstacle->kind, (string) $obstacle->object], $plan->obstacles));
    }

    /**
     * The revert would leave no entry.
     */
    #[TestWith(['entity'])]
    #[TestWith(['auditor'])]
    public function testAnEntityWhoseAuditIsDisabledIsAnObstacle(string $disabled): void
    {
        $product = $this->product();
        $transaction = $this->flush(static fn (): string => $product->sku = 'A', Product::class);
        match ($disabled) {
            'entity' => $this->provider->getConfiguration()->disableAuditFor(Product::class),
            'auditor' => $this->provider->getAuditor()->getConfiguration()->disable(),
        };

        $plan = new Reverter($this->provider)->plan($transaction, ConflictStrategy::Skip);

        $this->assertSame([ObstacleKind::Unsupported], array_column($plan->obstacles, 'kind'));
    }

    /**
     * Every database but SQLite rounds it: the entry holds the value that the application gave.
     */
    public function testADecimalThatTheDatabaseRounds(): void
    {
        $product = $this->product();
        $price = $product->price;
        $transaction = $this->flush(static function () use ($product): void {
            $product->price = '33.336';
            $product->weight = 100 / 3;
        }, Product::class);

        new Reverter($this->provider)->revert($transaction);

        $this->assertSame((float) $price, (float) $this->row($product->id)['price']);
    }

    /**
     * Doctrine only writes the changes of an entity given to persist().
     */
    public function testAnEntityWhoseChangesAreTrackedExplicitly(): void
    {
        $card = new Card('A');
        $this->entityManager()->persist($card);
        $this->entityManager()->flush();
        $transaction = $this->flush(function () use ($card): void {
            $card->number = 'B';
            $this->entityManager()->persist($card);
        }, Card::class);

        $this->assertCount(1, new Reverter($this->provider)->revert($transaction)->operations);

        $this->entityManager()->clear();
        $this->assertSame('A', $this->entityManager()->find(Card::class, $card->id)?->number);
    }

    /**
     * persist() cascades from the member to its card, whose "prePersist" listener runs before its own turn.
     */
    public function testAListenerCalledByACascadeDoesNotReplaceTheValuesOfThePlan(): void
    {
        $member = new Member(Uuid::v7(), new Card('A'));
        $this->entityManager()->persist($member);
        $this->entityManager()->flush();
        $transaction = $this->flush(fn () => $this->entityManager()->remove($member), Member::class);
        $this->entityManager()->getEventManager()->addEventListener(Events::prePersist, new class {
            public function prePersist(PrePersistEventArgs $event): void
            {
                if ($event->getObject() instanceof Card) {
                    $event->getObject()->number = 'new';
                }
            }
        });

        $plan = new Reverter($this->provider)->revert($transaction);

        $this->assertSame([Member::class, Card::class], \array_map(static fn (RevertOperation $operation): string => $operation->object->class, $plan->operations));
        $this->entityManager()->clear();
        $this->assertSame('A', $this->entityManager()->find(Member::class, $member->id)?->card?->number);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testEntitiesThatReferToEachOther(bool $snapshot): void
    {
        [$first, $second] = [new Member(Uuid::v7()), new Member(Uuid::v7())];
        [$first->sponsor, $second->sponsor] = [$second, $first];
        $transaction = $this->flush(function () use ($first, $second): void {
            $this->entityManager()->persist($first);
            $this->entityManager()->persist($second);
        }, Member::class);
        $this->entityManager()->getEventManager()->addEventListener([Events::postFlush], new class {
            private bool $isFlushing = false;

            public function postFlush(PostFlushEventArgs $args): void
            {
                if (!$this->isFlushing) {
                    $this->isFlushing = true;
                    $args->getObjectManager()->flush();
                    $this->isFlushing = false;
                }
            }
        });

        $plan = new Reverter($this->provider)->plan($transaction);
        $this->assertSame(['update', 'delete', 'delete'], \array_map(static fn (RevertOperation $operation): string => $operation->kind->value, $plan->operations));
        $this->assertSame(2, $this->entityManager()->getRepository(Member::class)->count(), 'A plan writes nothing.');
        $this->assertSame($plan->fingerprint(), new Reverter($this->provider)->revert($transaction, fingerprint: $plan->fingerprint())->fingerprint());

        $this->entityManager()->clear();
        $this->assertSame(0, $this->entityManager()->getRepository(Member::class)->count());

        $revert = new Reader($this->provider)->createQuery(Member::class, ['page' => 1, 'page_size' => 1])->resetOrderBy()->addOrderBy('id')->execute()[0];
        $this->assertSame(BlameContext::REVERT, $revert->via['type'] ?? null);
        $types = \array_map(static fn (Entry $entry): string => $entry->type, new Reader($this->provider)->createQuery(Member::class, ['transaction_id' => $revert->transactionId])->execute());
        sort($types);
        $this->assertSame(['remove', 'remove'], $types);
        new Reverter($this->provider)->revert((string) $revert->transactionId);
        $member = $this->entityManager()->find(Member::class, $first->id);
        $this->assertTrue($second->id->equals($member?->sponsor?->id));
        $this->assertTrue($first->id->equals($member?->sponsor?->sponsor?->id));
    }

    /**
     * The database empties the first reference by itself, the property of the line is read-only.
     *
     * @param list<string> $operations
     */
    #[TestWith(['main', ['delete', 'delete']])]
    #[TestWith(['last', ['update', 'delete', 'delete']])]
    public function testACartAndItsLine(string $field, array $operations): void
    {
        // the entry of the line has the highest id: it is the first one of the plan
        $other = new Cart();
        foreach ([$other, new CartLine($other), new CartLine($other)] as $entity) {
            $this->entityManager()->persist($entity);
        }

        $this->entityManager()->flush();
        $cart = new Cart();
        $cart->{$field} = new CartLine($cart);
        $transaction = $this->flush(function () use ($cart, $field): void {
            $this->entityManager()->persist($cart);
            $this->entityManager()->persist($cart->{$field});
        }, Cart::class);

        $plan = new Reverter($this->provider)->revert($transaction);

        $this->assertSame($operations, \array_map(static fn (RevertOperation $operation): string => $operation->kind->value, $plan->operations));
        $this->assertSame([1, 2], [$this->entityManager()->getRepository(Cart::class)->count(), $this->entityManager()->getRepository(CartLine::class)->count()]);
    }

    /**
     * None of the references can be emptied, or only the one that the property refuses to empty.
     *
     * @param list<string> $obstacles
     */
    #[TestWith([true, ['item']])]
    #[TestWith([false, []])]
    public function testABoxThatNeedsItsItem(bool $isReadOnly, array $obstacles): void
    {
        $box = new Box();
        $box->item = new BoxItem($isReadOnly ? $box : null);
        if (!$isReadOnly) {
            $box->item->holder = $box;
        }

        $transaction = $this->flush(function () use ($box): void {
            $this->entityManager()->persist($box->item);
            $this->entityManager()->persist($box);
        }, Box::class);

        $plan = new Reverter($this->provider)->plan($transaction);

        $this->assertSame($obstacles, array_column($plan->obstacles, 'field'));
        if ([] === $obstacles) {
            new Reverter($this->provider)->revert($transaction);
            $this->assertSame(0, $this->entityManager()->getRepository(Box::class)->count());
        }
    }

    public function testEntitiesThatTheDatabaseDeletesTogether(): void
    {
        $box = new Box();
        $box->item = new BoxItem($box);
        $transaction = $this->flush(function () use ($box): void {
            $this->entityManager()->persist($box->item);
            $this->entityManager()->persist($box);
        }, Box::class);
        // read again by the entity manager of the revert
        $this->entityManager()->getConfiguration()->getMetadataCache()?->clear();
        $this->entityManager()->getEventManager()->addEventListener(Events::loadClassMetadata, new class {
            public function loadClassMetadata(LoadClassMetadataEventArgs $event): void
            {
                foreach ($event->getClassMetadata()->associationMappings as $name => $mapping) {
                    if (\in_array($name, ['item', 'box'], true) && $mapping->isToOneOwningSide()) {
                        $mapping->joinColumns[0]->onDelete = 'CASCADE';
                    }
                }
            }
        });

        $this->assertSame([], new Reverter($this->provider)->plan($transaction)->obstacles);
    }

    /**
     * The property of the line that refuses null would be left without value.
     */
    public function testTheReferenceThatMayBeEmptyIsPreferred(): void
    {
        $other = new Cart();
        foreach ([$other, new CartLine($other), new CartLine($other)] as $entity) {
            $this->entityManager()->persist($entity);
        }

        $this->entityManager()->flush();
        $cart = new Cart();
        $cart->last = new CartLine();
        $cart->last->owner = $cart;
        $transaction = $this->flush(function () use ($cart): void {
            $this->entityManager()->persist($cart);
            $this->entityManager()->persist($cart->last);
        }, Cart::class);

        $this->assertSame(['last' => null], new Reverter($this->provider)->plan($transaction)->operations[0]->values);
    }

    public function testTheListenersOfADeletionThatNeedsAnEmptyReference(): void
    {
        $cart = new Cart();
        $cart->last = new CartLine($cart);
        $transaction = $this->flush(function () use ($cart): void {
            $this->entityManager()->persist($cart);
            $this->entityManager()->persist($cart->last);
        }, Cart::class);
        $events = [];
        $this->entityManager()->getEventManager()->addEventListener([Events::preRemove, Events::postFlush], new class($events) {
            /**
             * @param list<string> $events
             */
            public function __construct(public array &$events) {}

            public function preRemove(): void
            {
                $this->events[] = 'remove';
            }

            public function postFlush(): void
            {
                $this->events[] = 'flush';
            }
        });

        try {
            new Reverter($this->provider)->revert($transaction, fingerprint: 'another one');
            $this->fail('This is not the plan that was confirmed.');
        } catch (RevertException) {
            $this->assertSame(['remove', 'remove'], $events);
        }

        $events = [];

        new Reverter($this->provider)->revert($transaction);
        $this->assertSame(['remove', 'remove', 'flush'], $events);
    }

    /**
     * The member that leaves its card deletes it, before the deletions.
     */
    public function testAnEntityThatRefersToItsOwner(): void
    {
        $member = new Member(Uuid::v7(), new Card('A'));
        $member->card->holder = $member;
        $transaction = $this->flush(fn () => $this->entityManager()->persist($member), Member::class);

        $plan = new Reverter($this->provider)->revert($transaction);

        $this->assertSame(['card'], array_keys($plan->operations[0]->values));
        $this->assertSame([0, 0], [$this->entityManager()->getRepository(Member::class)->count(), $this->entityManager()->getRepository(Card::class)->count()]);
    }

    /**
     * The text of a UUID is not what its column holds.
     */
    public function testAMemberThatAnotherOneIsLinkedToIsNotDeleted(): void
    {
        $member = new Member(Uuid::v7());
        $transaction = $this->flush(fn () => $this->entityManager()->persist($member), Member::class);
        $friend = new Member(Uuid::v7());
        $friend->friends->add($member);
        $this->entityManager()->persist($friend);
        $this->entityManager()->flush();

        $plan = new Reverter($this->provider)->plan($transaction);

        $this->assertSame([[ObstacleKind::Referenced, 'friends']], \array_map(static fn (Obstacle $obstacle): array => [$obstacle->kind, $obstacle->field], $plan->obstacles));
    }

    /**
     * The database holds null, the property an empty array.
     */
    public function testAListThatWasEmpty(): void
    {
        $product = $this->product(static fn (Product $product): array => $product->codes = []);
        $transaction = $this->flush(static fn (): array => $product->codes = ['a'], Product::class);
        $codes = null;
        $this->entityManager()->getEventManager()->addEventListener(Events::preUpdate, new class($codes) {
            public function __construct(public mixed &$codes) {}

            public function preUpdate(PreUpdateEventArgs $event): void
            {
                $this->codes = $event->getObject()->codes;
            }
        });

        new Reverter($this->provider)->revert($transaction);

        $this->assertSame([], $codes);
        $this->assertNull($this->row($product->id)['codes']);
    }

    /**
     * PostgreSQL gives it back with the offset of the session.
     */
    public function testAnInstantGivenWithAnOffset(): void
    {
        $isPostgreSQL = $this->entityManager()->getConnection()->getDatabasePlatform() instanceof PostgreSQLPlatform;
        if ($isPostgreSQL) {
            $this->entityManager()->getConnection()->executeStatement("SET TIME ZONE 'Asia/Tokyo'");
        }

        $product = $this->product(static fn (Product $product): \DateTimeImmutable => $product->soldAt = new \DateTimeImmutable('2026-01-01 10:00:00+05:00'));
        $id = $product->id;
        $transaction = $this->flush(static fn (): \DateTimeImmutable => $product->soldAt = new \DateTimeImmutable('2026-01-01 11:00:00+05:00'), Product::class);

        $plan = new Reverter($this->provider)->revert($transaction);

        $this->assertCount(1, $plan->operations);
        $this->entityManager()->clear();
        $soldAt = $this->entityManager()->find(Product::class, $id)?->soldAt;
        // the other databases keep the time, without the offset
        $this->assertSame(new \DateTimeImmutable('2026-01-01 10:00:00'.($isPostgreSQL ? '+05:00' : ''))->getTimestamp(), $soldAt?->getTimestamp());
        $this->assertTrue(new Reverter($this->provider)->plan($transaction)->isEmpty());
    }

    /**
     * Its entry mixes the document and its label.
     */
    public function testALabelledDocumentIsNotReadable(): void
    {
        $this->provider->getConfiguration()->setEntities([Product::class => ['enabled' => true, 'diff_label_resolvers' => ['options' => DummyCategoryResolver::class]]]);
        $product = $this->product();
        $transaction = $this->flush(static fn (): array => $product->options = ['color' => 'blue'], Product::class);

        $plan = new Reverter($this->provider)->plan($transaction);

        $this->assertSame([[ObstacleKind::UnreadableValue, 'options']], \array_map(static fn (Obstacle $obstacle): array => [$obstacle->kind, $obstacle->field], $plan->obstacles));
    }

    public function testTheKeyOfAnEntityThatIsNotAuditedIsNoError(): void
    {
        $entityManager = $this->entityManager();
        $product = $this->product();
        $warranty = new Warranty($product, 2);
        $entityManager->persist($warranty);
        $entityManager->flush();
        $claim = new Claim($warranty);
        $entityManager->persist($claim);
        $entityManager->flush();

        $entityManager->remove($claim);
        $transaction = new Transaction($entityManager);
        new TransactionHydrator($this->provider)->hydrate($transaction);
        $this->assertSame((string) $product->id, $transaction->getRemovedId($claim));

        $entityManager->flush();
        $this->assertSame(0, (int) $entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM revert_claim'));
    }

    public function testAValueThatIsNotAuditedIsAnObstacleWhenItIsNeeded(): void
    {
        $sheet = new Sheet('5f0c2c9e-8a63-4f0e-9d8b-0d2c1b5a7e11', $this->product());
        $this->flush(fn () => $this->entityManager()->persist($sheet), Sheet::class);
        $transaction = $this->flush(fn () => $this->entityManager()->remove($sheet), Sheet::class);

        $plan = new Reverter($this->provider)->plan($transaction, ConflictStrategy::Skip);

        $this->assertSame([ObstacleKind::MissingValue], array_column($plan->obstacles, 'kind'));
        $this->assertSame('lang', $plan->obstacles[0]->field);
    }

    public function testAnIdentifierThatIsAnAssociation(): void
    {
        $product = $this->product();
        $warranty = new Warranty($product, 5);
        $created = $this->flush(fn () => $this->entityManager()->persist($warranty), Warranty::class);
        $deleted = $this->flush(fn () => $this->entityManager()->remove($warranty), Warranty::class);
        $id = $product->id;
        $this->entityManager()->clear();

        new Reverter($this->provider)->revert($deleted);
        $this->assertSame(5, $this->entityManager()->find(Warranty::class, $id)->years);

        $this->entityManager()->clear();
        new Reverter($this->provider)->revert($created);
        $this->assertNull($this->entityManager()->find(Warranty::class, $id));
    }

    /**
     * @param class-string<Animal|Vehicle> $class
     */
    #[TestWith([Cat::class])]
    #[TestWith([Car::class])]
    public function testAnInheritedEntity(string $class): void
    {
        $connection = $this->entityManager()->getConnection();
        if ($connection->getDatabasePlatform() instanceof SQLitePlatform) {
            // Doctrine relies on the foreign keys to delete the rows of the subclasses
            $connection->executeStatement('PRAGMA foreign_keys = ON');
        }

        $entity = new $class();
        $entity->setLabel('Before');
        if ($entity instanceof Vehicle) {
            $entity->setWheels(4);
        }

        $this->flush(fn () => $this->entityManager()->persist($entity), $class);
        $id = $entity->getId();
        $updated = $this->flush(static fn () => $entity->setLabel('After'), $class);
        $deleted = $this->flush(fn () => $this->entityManager()->remove($entity), $class);

        new Reverter($this->provider)->revert([$updated, $deleted]);

        if ($connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $connection->executeStatement('PRAGMA foreign_keys = OFF');
        }

        $this->entityManager()->clear();
        $entity = $this->entityManager()->find($class, $id);
        $this->assertInstanceOf($class, $entity);
        $this->assertSame('Before', $entity->getLabel());
    }

    /**
     * The card that a member leaves is deleted by the flush: one that the action did not create is not lost for it.
     */
    public function testAnOrphanThatTheActionDidNotCreateIsNotDeleted(): void
    {
        $entityManager = $this->entityManager();
        $member = new Member(Uuid::v7(), new Card('old'));
        $other = new Card('other');
        $this->flush(static function () use ($entityManager, $member, $other): void {
            $entityManager->persist($member);
            $entityManager->persist($other);
        }, Member::class);
        $transaction = $this->flush(static fn (): Card => $member->card = $other, Member::class);

        $plan = new Reverter($this->provider)->plan($transaction, ConflictStrategy::Overwrite);
        $this->assertSame([[ObstacleKind::Referenced, Card::class.'#'.$other->id]], \array_map(static fn (Obstacle $obstacle): array => [$obstacle->kind, (string) $obstacle->object], $plan->obstacles));

        // the card that the action itself created goes with it
        $transaction = $this->flush(static fn (): Card => $member->card = new Card('new'), Member::class);
        new Reverter($this->provider)->revert($transaction);
        $entityManager->clear();
        $this->assertSame('other', $entityManager->find(Member::class, $member->id)?->card?->number);
        $this->assertCount(1, $entityManager->getRepository(Card::class)->findAll());
    }

    /**
     * The link is in the entries of the member: those of the card do not tell it.
     */
    public function testAnEntityLinkedSinceIsNotDeleted(): void
    {
        $entityManager = $this->entityManager();
        $member = new Member(Uuid::v7());
        $this->flush(static fn () => $entityManager->persist($member), Member::class);
        $card = new Card('spare');
        $created = $this->flush(static fn () => $entityManager->persist($card), Card::class);
        $linked = $this->flush(static fn () => $member->spares->add($card), Member::class);

        $plan = new Reverter($this->provider)->plan($created, ConflictStrategy::Overwrite);
        $this->assertSame([ObstacleKind::Referenced], array_column($plan->obstacles, 'kind'));
        $this->assertSame([Member::class.'#'.$member->id, 'spares'], [(string) $plan->obstacles[0]->object, $plan->obstacles[0]->field]);

        $this->assertTrue(new Reverter($this->provider)->revert([$created, $linked])->isExecutable(), 'Unless the link is reverted too.');
    }

    /**
     * The entries hold the text of these identifiers, not their bytes.
     */
    public function testABinaryUuid(): void
    {
        $entityManager = $this->entityManager();
        $member = new Member(Uuid::v7());
        $member->badge = Uuid::v4();
        $badge = $member->badge;
        $created = $this->flush(static fn () => $entityManager->persist($member), Member::class);
        $updated = $this->flush(static fn (): Uuid => $member->badge = Uuid::v4(), Member::class);

        new Reverter($this->provider)->revert($updated);
        $entityManager->clear();
        $this->assertSame((string) $badge, (string) $entityManager->find(Member::class, $member->id)?->badge);

        new Reverter($this->provider)->revert($created);
        $entityManager->clear();
        $this->assertNull($entityManager->find(Member::class, $member->id));
    }

    public function testTheMetadataOfTheApplicationIsLeftAsItWas(): void
    {
        $meta = $this->entityManager()->getClassMetadata(Product::class);
        $before = [$meta->idGenerator, $meta->generatorType];
        $product = $this->product();
        $transaction = $this->flush(fn () => $this->entityManager()->remove($product), Product::class);

        new Reverter($this->provider)->plan($transaction, ConflictStrategy::Skip);
        new Reverter($this->provider)->revert($transaction, ConflictStrategy::Skip);

        $this->assertSame($before, [$meta->idGenerator, $meta->generatorType]);
    }

    /**
     * @param null|\Closure(Product): mixed $change
     */
    private function product(?\Closure $change = null): Product
    {
        $product = new Product();
        $product->status = ProductStatus::Published;
        $product->price = '12.50';
        $product->weight = 60.0;
        $product->available = true;
        $product->views = 9_000_000_000;
        $product->releasedOn = new \DateTimeImmutable('2026-02-03');
        $product->options = ['color' => 'red', 'sizes' => [1, 2]];
        $product->codes = ['a', 'b'];
        $product->size->width = 30;
        $product->secret = 'secret';
        $product->note = 'note';
        $product->pin = null;
        $product->token = null;
        $change?->__invoke($product);
        $this->entityManager()->persist($product);
        $this->entityManager()->flush();

        return $product;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(?int $id): array
    {
        $row = $this->entityManager()->getConnection()->fetchAssociative('SELECT * FROM revert_product WHERE id = ?', [$id]);
        $this->assertIsArray($row);

        return $row;
    }

    private function flush(callable $change, string $class): string
    {
        $change();
        $this->entityManager()->flush();

        return (string) new Reader($this->provider)->createQuery($class, ['page' => 1, 'page_size' => 1])->resetOrderBy()->addOrderBy('id')->execute()[0]->transactionId;
    }

    private function entityManager(): EntityManagerInterface
    {
        return $this->provider->getAuditingServiceForEntity(Product::class)->getEntityManager();
    }

    private function createAndInitDoctrineProvider(): void
    {
        UuidBinaryType::register();
        NonceType::register();
        $this->provider = new DoctrineProvider($this->createProviderConfiguration(['full_snapshot_on_remove' => true === ($this->providedData()[0] ?? false)]));
        $this->createAuditor()->registerProvider($this->provider);
        $entityManager = $this->createEntityManager([
            __DIR__.'/../../Fixtures/Revert',
            __DIR__.'/../../Fixtures/Entity/Inheritance',
        ]);
        $this->provider->registerStorageService(new StorageService('default', $entityManager));
        $this->provider->registerAuditingService(new AuditingService('default', $entityManager));
    }

    private function configureEntities(): void
    {
        $this->provider->getConfiguration()->setEntities([
            Product::class => ['enabled' => true],
            Sheet::class => ['enabled' => true],
            Warranty::class => ['enabled' => true],
            Member::class => ['enabled' => true],
            Card::class => ['enabled' => true],
            Cart::class => ['enabled' => true],
            CartLine::class => ['enabled' => true],
            Box::class => ['enabled' => true],
            BoxItem::class => ['enabled' => true],
            Cat::class => ['enabled' => true],
            Vehicle::class => ['enabled' => true],
            Car::class => ['enabled' => true],
        ]);
    }

    private function setupEntities(): void {}
}
