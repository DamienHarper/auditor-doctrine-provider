<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Persistence\Command;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Provider\Doctrine\Persistence\Command\RevertCommand;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Reader;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\BlogSchemaSetupTrait;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @internal
 */
#[Small]
final class RevertCommandTest extends TestCase
{
    use BlogSchemaSetupTrait;

    public function testADryRunShowsThePlanOnly(): void
    {
        $transaction = $this->rename('<info>Bob</info>');

        $tester = $this->execute(['transactions' => [$transaction], '--dry-run' => true]);

        $tester->assertCommandIsSuccessful();
        $this->assertStringContainsString('update', $tester->getDisplay());
        $this->assertStringContainsString('fullname: "<info>Bob</info>" => "John Doe"', $tester->getDisplay());
        $this->assertStringContainsString('Dry run: nothing was written.', $tester->getDisplay());
        $this->assertSame('<info>Bob</info>', $this->fullname());
    }

    public function testTheRevertIsConfirmed(): void
    {
        $transaction = $this->rename('Bob');

        $tester = $this->execute(['transactions' => [$transaction]], ['no']);
        $tester->assertCommandIsSuccessful();
        $this->assertStringContainsString('Cancelled.', $tester->getDisplay());
        $this->assertSame('Bob', $this->fullname());

        $tester = $this->execute(['transactions' => [$transaction]], ['yes']);
        $tester->assertCommandIsSuccessful();
        $this->assertStringContainsString('Operations written: 1.', $tester->getDisplay());
        $this->assertSame('John Doe', $this->fullname());
    }

    public function testWithoutInteractionTheRevertMustBeAskedFor(): void
    {
        $transaction = $this->rename('Bob');

        $tester = $this->execute(['transactions' => [$transaction]], interactive: false);
        $this->assertSame(Command::INVALID, $tester->getStatusCode());
        $this->assertStringContainsString('--no-confirm', $tester->getDisplay());
        $this->assertSame('Bob', $this->fullname());

        $this->execute(['transactions' => [$transaction], '--no-confirm' => true], interactive: false)->assertCommandIsSuccessful();
        $this->assertSame('John Doe', $this->fullname());

        $tester = $this->execute(['transactions' => [$transaction], '--no-confirm' => true], interactive: false);
        $tester->assertCommandIsSuccessful();
        $this->assertStringContainsString('There is nothing to revert.', $tester->getDisplay());
    }

    public function testAConflictFailsUnlessAStrategyIsChosen(): void
    {
        $transaction = $this->rename('Bob');
        $this->rename('Carl');

        $tester = $this->execute(['transactions' => [$transaction], '--no-confirm' => true]);
        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('Obstacles', $tester->getDisplay());
        $this->assertStringContainsString('(fullname)', $tester->getDisplay());
        $this->assertStringContainsString('nothing was written', $tester->getDisplay());
        $this->assertSame('Carl', $this->fullname());

        $tester = $this->execute(['transactions' => [$transaction], '--no-confirm' => true, '--conflict' => 'skip']);
        $tester->assertCommandIsSuccessful();
        $this->assertStringContainsString('Notices', $tester->getDisplay());
        $this->assertSame('Carl', $this->fullname());

        $this->execute(['transactions' => [$transaction], '--no-confirm' => true, '--conflict' => 'overwrite'])->assertCommandIsSuccessful();
        $this->assertSame('John Doe', $this->fullname());
    }

    public function testWhatIsWrittenIsThePlanThatWasShown(): void
    {
        $transaction = $this->rename('Bob');
        $command = new RevertCommand();
        $command->setAuditor($this->provider->getAuditor());
        $output = new class(fn (): string => $this->rename('Meanwhile')) extends BufferedOutput {
            public function __construct(private readonly \Closure $change)
            {
                parent::__construct();
            }

            protected function doWrite(string $message, bool $newline): void
            {
                parent::doWrite($message, $newline);
                if (str_contains($message, 'Do you want to proceed')) {
                    // someone else, while the user reads the plan
                    ($this->change)();
                }
            }
        };
        $input = new ArrayInput(['transactions' => [$transaction], '--conflict' => 'overwrite']);
        $stream = fopen('php://memory', 'r+');
        $this->assertIsResource($stream);
        fwrite($stream, "yes\n");
        rewind($stream);
        $input->setStream($stream);

        $this->assertSame(Command::FAILURE, $command->run($input, $output));
        $this->assertStringContainsString('What the revert would do has changed since', $output->fetch());
        $this->assertSame('Meanwhile', $this->fullname());
    }

    public function testTheRunOfAnAgent(): void
    {
        $stack = $this->provider->getAuditor()->getConfiguration()->getBlameContextStack();
        $agent = new BlameContext('agent', 'assistant', ['tool' => 'rename', 'run' => 'run-1']);
        $stack->run($agent, fn (): string => $this->rename('Bob'));
        $stack->run($agent, fn (): string => $this->rename('Carl'));
        $stack->run(new BlameContext('import', 'rename', ['run' => 'run-2']), fn (): string => $this->rename('Dave'));

        $tester = $this->execute(['--agent-run' => 'run-2', '--no-confirm' => true]);
        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('No transaction was written by the agent run "run-2".', $tester->getDisplay());

        $this->execute(['--agent-run' => 'run-1', '--no-confirm' => true, '--conflict' => 'overwrite'])->assertCommandIsSuccessful();
        $this->assertSame('John Doe', $this->fullname());
    }

    public function testInvalidInput(): void
    {
        foreach ([[], ['transactions' => ['T'], '--agent-run' => 'run'], ['transactions' => ['T'], '--conflict' => 'ask']] as $input) {
            $this->assertSame(Command::INVALID, $this->execute($input)->getStatusCode());
        }

        $tester = $this->execute(['transactions' => ['01UNKNOWN']]);
        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('There is no audit entry for this transaction.', $tester->getDisplay());
    }

    /**
     * @param array<string, mixed> $input
     * @param list<string>         $answers
     */
    private function execute(array $input, array $answers = [], bool $interactive = true): CommandTester
    {
        $command = new RevertCommand();
        $command->setAuditor($this->provider->getAuditor());
        $tester = new CommandTester($command);
        $tester->setInputs($answers);
        $tester->execute($input, ['interactive' => $interactive]);

        return $tester;
    }

    private function rename(string $name): string
    {
        $entityManager = $this->provider->getAuditingServiceForEntity(Author::class)->getEntityManager();
        $entityManager->clear();
        $author = $entityManager->getRepository(Author::class)->findOneBy(['email' => 'john.doe@gmail.com']);
        $this->assertInstanceOf(Author::class, $author);
        $author->setFullname($name);
        $entityManager->flush();

        return (string) new Reader($this->provider)->createQuery(Author::class, ['page_size' => 1])->execute()[0]->transactionId;
    }

    private function fullname(): string
    {
        $entityManager = $this->provider->getAuditingServiceForEntity(Author::class)->getEntityManager();
        $entityManager->clear();

        return (string) $entityManager->getRepository(Author::class)->findOneBy(['email' => 'john.doe@gmail.com'])?->getFullname();
    }
}
