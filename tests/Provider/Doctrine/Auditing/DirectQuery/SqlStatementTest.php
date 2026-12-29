<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Auditing\DirectQuery;

use DH\Auditor\Provider\Doctrine\Auditing\DirectQuery\SqlStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class SqlStatementTest extends TestCase
{
    #[DataProvider('provideMayWriteCases')]
    public function testMayWrite(string $sql, bool $expected): void
    {
        $this->assertSame($expected, SqlStatement::mayWrite($sql));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideMayWriteCases(): iterable
    {
        yield 'update' => ['UPDATE post SET title = ?', true];

        yield 'delete, lowercase' => ['delete from post', true];

        yield 'truncate' => ['TRUNCATE post', true];

        yield 'cte' => ['WITH c AS (SELECT 1) DELETE FROM post', true];

        yield 'after spaces and comments' => ["  -- a comment\n /* another */ UPDATE post SET title = ?", true];

        yield 'select' => ['SELECT * FROM post', false];

        yield 'insert' => ['INSERT INTO post VALUES (1)', false];

        yield 'savepoint' => ['SAVEPOINT DOCTRINE_2', false];

        yield 'comment only' => ['-- UPDATE', false];

        yield 'drop' => ['DROP TABLE post', false];

        yield 'release savepoint' => ['RELEASE SAVEPOINT DOCTRINE_2', false];

        yield 'a word that starts like one' => ['DELETED', false];

        yield 'multiline comment' => ["/* a\ncomment */\nDELETE FROM post", true];
    }

    public function testUpdateOfDql(): void
    {
        // as written by the SqlWalker of the ORM: no alias, columns qualified by the table name
        $statement = SqlStatement::parse("UPDATE post SET title = ?, body = 'a ? b' WHERE post.id = ? AND post.author_id IN (SELECT id FROM author WHERE fullname = ?)", false);

        $this->assertInstanceOf(SqlStatement::class, $statement);
        $this->assertSame(SqlStatement::UPDATE, $statement->kind);
        $this->assertSame('post', $statement->table);
        $this->assertSame(['post'], $statement->tables);
        $this->assertSame('post', $statement->tableSql);
        $this->assertNull($statement->alias);
        $this->assertSame('post.id = ? AND post.author_id IN (SELECT id FROM author WHERE fullname = ?)', $statement->where);
        $this->assertSame([2, 3], $statement->whereParameters, 'The "?" of a string literal is no parameter.');
        $this->assertNull($statement->tail);
        $this->assertSame(['title', 'body'], $statement->assignedColumns);
        $this->assertNull($statement->unsupported);
    }

    public function testUpdateWithAliasSchemaAndTail(): void
    {
        $statement = SqlStatement::parse('update `blog`.`Post` p set p.title = :title where p.id > :id order by p.id limit 5', true);

        $this->assertInstanceOf(SqlStatement::class, $statement);
        $this->assertSame('blog.post', $statement->table);
        $this->assertSame('`blog`.`Post`', $statement->tableSql);
        $this->assertSame('p', $statement->alias);
        $this->assertSame('p.id > :id', $statement->where);
        $this->assertSame('order by p.id limit 5', $statement->tail);
        $this->assertSame(['id'], $statement->whereParameters);
        $this->assertSame(['title'], $statement->assignedColumns, 'The qualifier of an assigned column is left out.');
    }

    public function testDelete(): void
    {
        $statement = SqlStatement::parse('DELETE FROM post WHERE id = ?', false);

        $this->assertInstanceOf(SqlStatement::class, $statement);
        $this->assertSame(SqlStatement::DELETE, $statement->kind);
        $this->assertSame('post', $statement->table);
        $this->assertSame('id = ?', $statement->where);
        $this->assertSame([1], $statement->whereParameters);
        $this->assertNull($statement->unsupported);
    }

    public function testDeleteWithoutCondition(): void
    {
        $statement = SqlStatement::parse('DELETE FROM post', false);

        $this->assertInstanceOf(SqlStatement::class, $statement);
        $this->assertNull($statement->where);
        $this->assertNull($statement->unsupported);
    }

    public function testDeleteWithTailAndSubquery(): void
    {
        $statement = SqlStatement::parse('DELETE FROM post WHERE id IN (SELECT id FROM post WHERE title = ?) ORDER BY id LIMIT 5;', true);

        $this->assertInstanceOf(SqlStatement::class, $statement);
        $this->assertSame('id IN (SELECT id FROM post WHERE title = ?)', $statement->where, 'The WHERE of a subquery is not the one of the statement.');
        $this->assertSame('ORDER BY id LIMIT 5', $statement->tail, 'The final ";" is left out.');
        $this->assertSame([1], $statement->whereParameters);
        $this->assertNull($statement->unsupported);
    }

    public function testUpdateWithAliasAndFinalSemicolon(): void
    {
        $statement = SqlStatement::parse('UPDATE post AS p SET p.title = COALESCE(p.body, ?), p.body = ? WHERE p.id = ?;', false);

        $this->assertInstanceOf(SqlStatement::class, $statement);
        $this->assertSame('p', $statement->alias);
        $this->assertSame(['title', 'body'], $statement->assignedColumns, 'The "," of a function call separates no assignment.');
        $this->assertSame('p.id = ?', $statement->where);
        $this->assertSame([3], $statement->whereParameters);
        $this->assertNull($statement->unsupported);
    }

    /**
     * @param list<string> $tables
     */
    #[DataProvider('provideStatementsThatCannotBeReadCases')]
    public function testStatementsThatCannotBeRead(string $sql, string $reason, array $tables): void
    {
        $statement = SqlStatement::parse($sql, false);

        $this->assertInstanceOf(SqlStatement::class, $statement);
        $this->assertSame($reason, $statement->unsupported);
        $this->assertSame($tables, $statement->tables);
    }

    /**
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function provideStatementsThatCannotBeReadCases(): iterable
    {
        yield 'update without table' => ['UPDATE SET title = ?', 'its table could not be read', []];

        yield 'delete without table' => ['DELETE FROM WHERE id = ?', 'its table could not be read', []];

        yield 'empty where of an update' => ['UPDATE post SET title = ? WHERE', 'its WHERE clause is empty', ['post']];

        yield 'empty where of a delete' => ['DELETE FROM post WHERE LIMIT 5', 'its WHERE clause is empty', ['post']];

        yield 'several deletes' => ['DELETE FROM post WHERE id = ?; DELETE FROM author', 'it holds several statements', ['post', 'author']];

        yield 'tables of a list' => ['DELETE p, a FROM post p, author a WHERE a.id = p.author_id', 'it deletes from several tables', ['p', 'a', 'author', 'post']];

        yield 'update only' => ['UPDATE ONLY post SET title = ? WHERE id = ?', 'it names ONLY (PostgreSQL): the rows of the inheriting tables would be read with its condition', ['post']];

        yield 'delete only' => ['DELETE FROM ONLY "Post" WHERE id = ?', 'it names ONLY (PostgreSQL): the rows of the inheriting tables would be read with its condition', ['post']];

        yield 'update or replace' => ['UPDATE OR REPLACE post SET title = ?', 'UPDATE OR REPLACE (SQLite) deletes the rows its changes conflict with', ['post']];

        yield 'update or fail' => ['update or fail post SET title = ?', 'UPDATE OR FAIL (SQLite) keeps the changes made before an error', ['post']];
    }

    public function testCommentsQuotedNamesAndReturning(): void
    {
        $statement = SqlStatement::parse("/* c */ -- x\n UPDATE \"Post\" SET \"Title\" = $1::text WHERE id = ? RETURNING *", false);

        $this->assertInstanceOf(SqlStatement::class, $statement);
        $this->assertSame('post', $statement->table);
        $this->assertSame('"Post"', $statement->tableSql);
        $this->assertSame(['title'], $statement->assignedColumns);
        $this->assertSame('id = ?', $statement->where);
        $this->assertSame([1], $statement->whereParameters, 'A "::" cast is no named parameter.');
        $this->assertNull($statement->tail, 'RETURNING is left out.');
        $this->assertTrue($statement->returning);

        $statement = SqlStatement::parse("DELETE FROM post WHERE title = 'returning' LIMIT 1", false);
        $this->assertInstanceOf(SqlStatement::class, $statement);
        $this->assertFalse($statement->returning);
    }

    public function testTheParametersOfReturningAreLeftOut(): void
    {
        $statement = SqlStatement::parse('UPDATE post SET title = ? WHERE id = ? RETURNING id, ? AS tag', false);
        $this->assertInstanceOf(SqlStatement::class, $statement);
        $this->assertSame([2], $statement->whereParameters);

        $statement = SqlStatement::parse('UPDATE post SET title = :title WHERE id = :id ORDER BY id LIMIT :max RETURNING :tag', false);
        $this->assertInstanceOf(SqlStatement::class, $statement);
        $this->assertSame(['id', 'max'], $statement->whereParameters);
        $this->assertSame('ORDER BY id LIMIT :max', $statement->tail);
    }

    public function testIsDistinctFromIsNoUpdateFrom(): void
    {
        $statement = SqlStatement::parse('UPDATE post SET title = ? WHERE body IS NOT DISTINCT FROM ? AND title is distinct from ?', false);

        $this->assertInstanceOf(SqlStatement::class, $statement);
        $this->assertNull($statement->unsupported);
        $this->assertSame('body IS NOT DISTINCT FROM ? AND title is distinct from ?', $statement->where);
        $this->assertSame([2, 3], $statement->whereParameters);
    }

    public function testBackslashEscapes(): void
    {
        // MySQL: the quote after the backslash does not end the literal, so the "?" is inside it
        $statement = SqlStatement::parse("UPDATE post SET title = 'it\\'s ?' WHERE id = ?", true);
        $this->assertInstanceOf(SqlStatement::class, $statement);
        $this->assertSame([1], $statement->whereParameters);
    }

    /**
     * @param list<string> $tables
     */
    #[DataProvider('provideUnsupportedStatementsCases')]
    public function testUnsupportedStatements(string $sql, string $kind, array $tables): void
    {
        $statement = SqlStatement::parse($sql, true);

        $this->assertInstanceOf(SqlStatement::class, $statement);
        $this->assertSame($kind, $statement->kind);
        $this->assertNotNull($statement->unsupported);
        foreach ($tables as $table) {
            $this->assertContains($table, $statement->tables);
        }
    }

    /**
     * @return iterable<string, array{string, SqlStatement::DELETE|SqlStatement::UPDATE, list<string>}>
     */
    public static function provideUnsupportedStatementsCases(): iterable
    {
        yield 'several tables deleted' => ['DELETE p FROM post p JOIN author a ON a.id = p.author_id WHERE a.fullname = ?', SqlStatement::DELETE, ['post', 'author']];

        yield 'join' => ["UPDATE post p JOIN author a ON a.id = p.author_id SET p.title = 'x'", SqlStatement::UPDATE, ['post', 'author']];

        yield 'update from' => ['UPDATE post SET title = author.fullname FROM author WHERE author.id = post.author_id', SqlStatement::UPDATE, ['post']];

        yield 'delete using' => ['DELETE FROM post USING author WHERE author.id = post.author_id', SqlStatement::DELETE, ['post']];

        yield 'cte' => ["WITH c AS (SELECT id FROM post) UPDATE post SET title = 'x' WHERE id IN (SELECT id FROM c)", SqlStatement::UPDATE, ['post', 'c']];

        yield 'truncate' => ['TRUNCATE TABLE post', SqlStatement::DELETE, ['post']];

        yield 'several statements' => ["UPDATE post SET title = 'x'; DELETE FROM author", SqlStatement::UPDATE, ['post', 'author']];

        yield 'row assignment' => ['UPDATE OR IGNORE post SET (title, body) = (?, ?)', SqlStatement::UPDATE, ['post']];
    }

    public function testAnUpdateFromWritesToItsTableOnly(): void
    {
        $statement = SqlStatement::parse('UPDATE author SET fullname = post.title FROM post WHERE post.author_id = author.id', false);

        $this->assertInstanceOf(SqlStatement::class, $statement);
        $this->assertSame(['author'], $statement->tables, 'The table only read is not one written to.');
    }

    public function testADataModifyingCte(): void
    {
        $statement = SqlStatement::parse('WITH d AS (DELETE FROM post WHERE id = ? RETURNING id) SELECT * FROM d', false);

        $this->assertInstanceOf(SqlStatement::class, $statement);
        $this->assertSame(SqlStatement::DELETE, $statement->kind);
        $this->assertContains('post', $statement->tables);
    }

    public function testOtherStatements(): void
    {
        $this->assertNull(SqlStatement::parse('WITH c AS (SELECT id FROM post) SELECT * FROM post WHERE id IN (SELECT id FROM c) FOR UPDATE', false), 'A locking read is no write.');
        $this->assertNull(SqlStatement::parse('WITH c AS (SELECT id FROM post) SELECT * FROM c FOR NO KEY UPDATE', false));
        $this->assertNull(SqlStatement::parse('SELECT * FROM post', false));
        $this->assertNull(SqlStatement::parse('INSERT INTO post VALUES (1)', false));
        $this->assertNull(SqlStatement::parse('', false));
    }

    public function testRedact(): void
    {
        $this->assertSame(
            'UPDATE post SET title = ?, body = ? , views = ? WHERE id = ? AND x = :x',
            SqlStatement::redact("UPDATE post SET title = 'secret', body = 'it''s' /* token */, views = 1.5 WHERE id = ? AND x = :x", false),
        );
        $this->assertSame('UPDATE t1 SET a = ?', SqlStatement::redact("UPDATE t1 SET a = 'it\\'s'", true), 'Names keep their digits.');
    }

    #[TestWith(['UPDATE t SET a = "hunter2", `b` = 0x1F WHERE id = 1e5', true, 'UPDATE t SET a = ?, `b` = ? WHERE id = ?'], 'MySQL')]
    #[TestWith(['UPDATE "t" SET a = $$it\'s; secret$$, b = $x$a$$b$x$ WHERE id = $1', false, 'UPDATE "t" SET a = ?, b = ? WHERE id = $?'], 'dollar quotes')]
    #[TestWith(["UPDATE t SET a = E'it\\'s secret', b = e'x''y' WHERE c = .5", false, 'UPDATE t SET a = ?, b = ? WHERE c = ?'], 'escaped strings of PostgreSQL')]
    #[TestWith(["UPDATE t SET a = X'1F', b2 = -1.5E-3, c = 0b11 LIMIT 10", false, 'UPDATE t SET a = X?, b2 = -?, c = ? LIMIT ?'], 'numbers')]
    public function testRedactTheLiteralsOfEachDatabase(string $sql, bool $backslashEscapes, string $expected): void
    {
        $this->assertSame($expected, SqlStatement::redact($sql, $backslashEscapes));
    }

    public function testAStringThatHoldsAKeywordIsNotRead(): void
    {
        $statement = SqlStatement::parse("UPDATE t SET a = E'\\' WHERE ', b = $\$ WHERE '$\$ WHERE id = ?", false);

        $this->assertSame('id = ?', $statement?->where);
        $this->assertSame(['a', 'b'], $statement->assignedColumns);
    }

    public function testBytesThatAreNotUtf8(): void
    {
        $statement = SqlStatement::parse("UPDATE posts SET title = 'caf\xE9' WHERE id = 1", true);
        $this->assertSame('posts', $statement?->table);
        $this->assertSame('id = 1', $statement->where);

        $this->assertSame('café', SqlStatement::parse('DELETE FROM Café', true)?->table);
    }

    public function testANameThatStartsWithADigit(): void
    {
        $this->assertSame('2fa_codes', SqlStatement::parse('DELETE FROM 2fa_codes', true)?->table);
    }

    public function testNormalize(): void
    {
        $this->assertSame('post', SqlStatement::normalize('`Post`'));
        $this->assertSame('blog.post', SqlStatement::normalize('"Blog"."Post"'));
        $this->assertSame('blog.post', SqlStatement::normalize('[blog].[post]'));
    }
}
