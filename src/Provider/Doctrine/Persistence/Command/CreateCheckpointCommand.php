<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Persistence\Command;

use DH\Auditor\Auditor;
use DH\Auditor\Exception\CheckpointDispatchException;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Integrity\Checkpoint;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Persistence\Integrity\IntegrityManager;
use DH\Auditor\Tests\Provider\Doctrine\Persistence\Command\IntegrityCommandsTest;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @see IntegrityCommandsTest
 */
#[AsCommand(
    name: 'audit:checkpoint',
    description: 'Seals the chained audit tables with a signed checkpoint of their last entry',
)]
final class CreateCheckpointCommand extends Command
{
    private Auditor $auditor;

    public function setAuditor(Auditor $auditor): self
    {
        $this->auditor = $auditor;

        return $this;
    }

    protected function configure(): void
    {
        $this
            ->addArgument('entities', InputArgument::OPTIONAL | InputArgument::IS_ARRAY, 'Entities (FQCN) whose audit table is sealed, every chained audit table by default')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        /** @var DoctrineProvider $provider */
        $provider = $this->auditor->getProvider(DoctrineProvider::class);
        $manager = new IntegrityManager($provider);

        /** @var list<string> $entities */
        $entities = $input->getArgument('entities');

        try {
            $tables = $manager->getChainedTables($entities);
            if ([] !== $tables) {
                $manager->assertCanSeal();
            }
        } catch (InvalidArgumentException|\LogicException $exception) {
            $io->getErrorStyle()->error($exception->getMessage());

            return Command::FAILURE;
        }

        if ([] === $tables) {
            $io->getErrorStyle()->warning('No audit table is chained: enable the "integrity" option of the provider or of an entity.');

            return Command::SUCCESS;
        }

        // a table that cannot be sealed does not stop the others
        $rows = [];
        $failures = [];
        foreach (array_keys($tables) as $auditTable) {
            try {
                $checkpoint = $manager->seal($auditTable);
            } catch (CheckpointDispatchException $checkpointDispatchException) {
                // sealed: only its publication failed
                $checkpoint = $checkpointDispatchException->checkpoint;
                $failures[] = $checkpointDispatchException->getMessage();
            } catch (\Throwable $throwable) {
                $failures[] = \sprintf('The audit table "%s" could not be sealed: %s', $auditTable, $throwable->getMessage());

                continue;
            }

            $rows[] = $checkpoint instanceof Checkpoint
                ? [$auditTable, $checkpoint->id ?? '-', $checkpoint->entryId ?? '-', $checkpoint->keyId ?? '-']
                : [$auditTable, 'already sealed', '-', '-'];
        }

        if ([] !== $rows) {
            $io->table(['Audit table', 'Checkpoint', 'Sealed entry', 'Key'], $rows);
        }

        if ([] !== $failures) {
            $io->getErrorStyle()->error($failures);

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
