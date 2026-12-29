<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Persistence\Command;

use DH\Auditor\Auditor;
use DH\Auditor\Provider\Doctrine\Persistence\Command\DoctorCommand;
use DH\Auditor\Provider\Doctrine\Service\AuditingService;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Tag;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\BlogSchemaSetupTrait;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @internal
 */
#[Small]
final class DoctorCommandTest extends TestCase
{
    use BlogSchemaSetupTrait;

    public function testWorkingSetup(): void
    {
        [$status, $output] = $this->doctor([]);

        $this->assertSame(Command::SUCCESS, $status);
        $this->assertStringContainsString('✓ Entity manager "default"', $output);
        $this->assertStringContainsString('[OK] No error found.', $output);
        // what no check can see
        $this->assertStringContainsString('DQL and QueryBuilder UPDATE and DELETE statements', $output);
    }

    public function testWarningsDoNotFail(): void
    {
        $this->provider->getConfiguration()->setEntities([Tag::class => ['audited_columns' => []]]);

        [$status, $output] = $this->doctor([]);

        $this->assertSame(Command::SUCCESS, $status);
        $this->assertStringContainsString('! Audited fields', $output);
        $this->assertStringContainsString('Warning: No field of "'.Tag::class.'" is audited', $output);
        $this->assertStringContainsString('→ Review "ignored_columns"', $output);
    }

    public function testErrorsFail(): void
    {
        $this->provider->getAuditor()->getConfiguration()->disable();

        [$status, $output] = $this->doctor([]);

        $this->assertSame(Command::FAILURE, $status);
        $this->assertStringContainsString('✗ Auditor', $output);
        $this->assertStringContainsString('Error: Auditing is disabled: nothing is audited.', $output);
        $this->assertStringNotContainsString('No error found', $output);
    }

    public function testAuditedEntity(): void
    {
        $this->provider->getConfiguration()->setEntities([Post::class => ['ignored_columns' => ['body']], Tag::class => ['audited_columns' => []]]);

        [$status, $output] = $this->doctor(['entity' => 'Post']);

        $this->assertSame(Command::SUCCESS, $status);
        $this->assertMatchesRegularExpression('/Audited\s+yes/', $output);
        $this->assertMatchesRegularExpression('/Audit table\s+post_audit/', $output);
        $this->assertMatchesRegularExpression('/Last entry\s+20\d\d-/', $output);
        $this->assertMatchesRegularExpression('/title\s+yes/', $output);
        $this->assertMatchesRegularExpression('/body\s+no\s+the field has an #\[Ignore\] attribute/', $output);
        // the findings about the other entities are left out
        $this->assertStringNotContainsString(Tag::class, $output);
    }

    public function testEntityThatIsNotAudited(): void
    {
        $this->provider->getConfiguration()->setEntities([Tag::class => null]);

        [$status, $output] = $this->doctor(['entity' => Post::class]);

        $this->assertSame(Command::FAILURE, $status);
        $this->assertMatchesRegularExpression('/Audited\s+no: the entity has no #\[Auditable\] attribute/', $output);
        $this->assertMatchesRegularExpression('/Audit table\s+none/', $output);
    }

    public function testUnknownEntity(): void
    {
        [$status, $output] = $this->doctor(['entity' => 'Unknown']);

        $this->assertSame(Command::FAILURE, $status);
        $this->assertStringContainsString('No auditing entity manager maps "Unknown"', $output);
    }

    public function testEntityWhenTheEntitiesCannotBeLoaded(): void
    {
        $this->provider->getConfiguration()->setEntities(['App\Entity\Typo' => null]);

        [$status, $output] = $this->doctor(['entity' => 'Post']);

        $this->assertSame(Command::FAILURE, $status);
        $this->assertStringContainsString('The audited entities cannot be loaded', $output);
    }

    public function testAmbiguousEntity(): void
    {
        $this->provider->registerAuditingService(new AuditingService('other', $this->createEntityManager([__DIR__.'/../../Fixtures/Issue112'])));

        [$status, $output] = $this->doctor(['entity' => 'DummyEntity']);

        $this->assertSame(Command::FAILURE, $status);
        $this->assertStringContainsString('"DummyEntity" is ambiguous', $output);
    }

    public function testWithoutProvider(): void
    {
        [$status, $output] = $this->doctor([], $this->createAuditor());

        $this->assertSame(Command::FAILURE, $status);
        $this->assertStringContainsString('The Doctrine provider is not registered', $output);
    }

    /**
     * @param array<string, string> $input
     *
     * @return array{int, string}
     */
    private function doctor(array $input, ?Auditor $auditor = null): array
    {
        $commandTester = new CommandTester(new DoctorCommand()->setAuditor($auditor ?? $this->provider->getAuditor()));
        $commandTester->execute($input);

        return [$commandTester->getStatusCode(), (string) preg_replace('/\s*\n\s*(?=\S)/', "\n", $commandTester->getDisplay(true))];
    }
}
