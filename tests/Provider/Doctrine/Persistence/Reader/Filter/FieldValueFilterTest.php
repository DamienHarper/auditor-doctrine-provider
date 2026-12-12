<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Persistence\Reader\Filter;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\FieldValueFilter;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Query;
use DH\Auditor\Reader\ValueSide;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\MariaDB110700Platform;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * Reading through the filter is covered by ReaderCriteriaTest.
 *
 * @internal
 */
#[Small]
final class FieldValueFilterTest extends TestCase
{
    public function testAccessors(): void
    {
        $filter = new FieldValueFilter('address.street', 'Main street', ValueSide::Old);

        $this->assertSame(Query::DIFFS, $filter->getName());
        $this->assertSame('address.street', $filter->getField());
        $this->assertSame('Main street', $filter->getValue());
        $this->assertSame(ValueSide::Old, $filter->getSide());
        $this->assertSame(ValueSide::New, new FieldValueFilter('title', 'x')->getSide());
    }

    public function testInvalidField(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid field name "ti"tle"');

        new FieldValueFilter('ti"tle', 'x');
    }

    public function testAnyOtherFieldName(): void
    {
        foreach (['2fa_enabled', 'list-price', 'address.street', 'prix unitaire'] as $field) {
            $this->assertSame($field, new FieldValueFilter($field, 'x')->getField());
        }
    }

    public function testNonFiniteValue(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('cannot be NAN nor INF');

        new FieldValueFilter('total', INF);
    }

    public function testGetSqlNeedsAConnection(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new FieldValueFilter('title', 'x')->getSQL();
    }

    #[DataProvider('provideValuesAsJsonWritesThemCases')]
    public function testValuesAsJsonWritesThem(bool|float|int|string $value, string $text): void
    {
        $sql = new FieldValueFilter('address.street', $value)->getSQLWithConnection(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]));

        $this->assertStringStartsWith('(schema_version >= 2 AND (', $sql['sql']);
        $this->assertContains($text, $sql['params']);
        $this->assertContains('$.changes."address.street".new', $sql['params'], 'A dotted field name is one member of the path.');
        $this->assertContains('$.changes."address.street".new.value', $sql['params']);
        $this->assertContains('$.changes."address.street".new.id', $sql['params']);
    }

    /**
     * @return iterable<string, array{bool|float|int|string, string}>
     */
    public static function provideValuesAsJsonWritesThemCases(): iterable
    {
        yield 'string' => ['Main street', 'Main street'];

        yield 'integer' => [42, '42'];

        yield 'float' => [1.5, '1.5'];

        yield 'float without fraction' => [2.0, '2'];

        yield 'float as JSON writes it' => [0.1 + 0.2, '0.30000000000000004'];

        yield 'true' => [true, 'true'];

        yield 'false' => [false, 'false'];
    }

    public function testMariaDbKeysAreEscapedAsJsonWritesThem(): void
    {
        $mariadb = $this->createStub(Connection::class);
        $mariadb->method('getDatabasePlatform')->willReturn(new MariaDB110700Platform());
        $mariadb->method('getServerVersion')->willReturn('11.8.2-MariaDB');
        $this->assertContains('$.changes."caf\u00e9".new', new FieldValueFilter('café', 'x')->getSQLWithConnection($mariadb)['params']);

        $sqlite = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->assertContains('$.changes."café".new', new FieldValueFilter('café', 'x')->getSQLWithConnection($sqlite)['params']);
    }

    public function testBooleansAlsoMatchTheirRawValue(): void
    {
        $true = new FieldValueFilter('active', true)->getSQLWithConnection(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]));
        $this->assertContains('true', $true['params']);
        $this->assertContains('1', $true['params'], 'The raw old value of a boolean column.');
        $this->assertStringContainsString(' IN (:', $true['sql']);

        $false = new FieldValueFilter('active', false)->getSQLWithConnection(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]));
        $this->assertContains('false', $false['params']);
        $this->assertContains('0', $false['params']);

        $string = new FieldValueFilter('active', 'true')->getSQLWithConnection(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]));
        $this->assertStringNotContainsString(' IN (', $string['sql']);
        $this->assertNotContains('1', $string['params']);
    }
}
