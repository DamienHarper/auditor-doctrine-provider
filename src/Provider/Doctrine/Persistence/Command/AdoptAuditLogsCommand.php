<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Persistence\Command;

use DH\Auditor\Auditor;
use DH\Auditor\Exception\CheckpointDispatchException;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Integrity\Checkpoint;
use DH\Auditor\Integrity\CheckpointSigner;
use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Persistence\Integrity\AuditAdopter;
use DH\Auditor\Provider\Doctrine\Persistence\Integrity\IntegrityManager;
use DH\Auditor\Tests\Provider\Doctrine\Persistence\Command\IntegrityCommandsTest;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\LockableTrait;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @see IntegrityCommandsTest
 */
#[AsCommand(
    name: 'audit:integrity:adopt',
    description: 'Chains the entries written before integrity was enabled, so that each chained audit table is one chain',
)]
final class AdoptAuditLogsCommand extends Command
{
    use LockableTrait;

    private Auditor $auditor;

    public function setAuditor(Auditor $auditor): self
    {
        $this->auditor = $auditor;

        return $this;
    }

    protected function configure(): void
    {
        $this
            ->addArgument('entities', InputArgument::OPTIONAL | InputArgument::IS_ARRAY, 'Entities (FQCN) whose audit table is adopted, every chained audit table by default')
            ->addOption('batch-size', null, InputOption::VALUE_REQUIRED, 'Entries chained (or unchained, with --abandon) per transaction', (string) AuditAdopter::BATCH_SIZE)
            ->addOption('seal', null, InputOption::VALUE_NONE, 'Seal each adopted table right away (needs the signing key)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Count the entries to chain, change nothing')
            ->addOption('abandon', null, InputOption::VALUE_NONE, 'Abandon the adoption in progress: the old entries it chained are unchained again')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $batchSize = $input->getOption('batch-size');
        if (!\is_string($batchSize) || 1 !== preg_match('/^[1-9]\d*$/D', $batchSize)) {
            $io->getErrorStyle()->error('The batch size must be a positive integer.');

            return Command::INVALID;
        }

        /** @var DoctrineProvider $provider */
        $provider = $this->auditor->getProvider(DoctrineProvider::class);
        $manager = new IntegrityManager($provider);
        $configuration = $provider->getConfiguration();
        \assert($configuration instanceof Configuration);
        $dryRun = (bool) $input->getOption('dry-run');
        $seal = (bool) $input->getOption('seal');
        $abandon = (bool) $input->getOption('abandon');
        if ($abandon && ($dryRun || $seal)) {
            $io->getErrorStyle()->error('--abandon cannot be combined with --dry-run or --seal.');

            return Command::INVALID;
        }

        /** @var list<string> $entities */
        $entities = $input->getArgument('entities');

        try {
            $tables = $manager->getChainedTables($entities);
            if ($seal && !$dryRun && [] !== $tables) {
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

        if (!$this->lock()) {
            $io->getErrorStyle()->warning('The command is already running in another process.');

            return Command::SUCCESS;
        }

        if ($abandon) {
            return $this->abandon($io, $manager, array_keys($tables), (int) $batchSize);
        }

        // a table that cannot be adopted does not stop the others
        $rows = [];
        $failures = [];
        foreach (array_keys($tables) as $auditTable) {
            try {
                [$old, $linked] = $manager->adopt($auditTable, (int) $batchSize, $dryRun);
            } catch (\Throwable $throwable) {
                $failures[] = \sprintf('The audit table "%s" could not be adopted: %s', $auditTable, $throwable->getMessage());

                try {
                    $inProgress = $manager->hasAdoptionInProgress($auditTable);
                } catch (\Throwable) {
                    // the database cannot be read either (the cause of the failure, most of the time)
                    $inProgress = null;
                }

                if (false !== $inProgress) {
                    $failures[] = \sprintf('The adoption of "%s" %s: no checkpoint can be written until it is finished. Run the command again once the cause is fixed, or abandon it (--abandon).', $auditTable, $inProgress ? 'is in progress' : 'may be in progress (it could not be checked)');
                }

                continue;
            }

            $sealed = '-';
            if ($seal && !$dryRun) {
                try {
                    $checkpoint = $manager->seal($auditTable);
                    $sealed = $checkpoint instanceof Checkpoint ? '#'.$checkpoint->id : 'already sealed';
                } catch (CheckpointDispatchException $checkpointDispatchException) {
                    // sealed: only its publication failed
                    $failures[] = $checkpointDispatchException->getMessage();
                    $sealed = '#'.$checkpointDispatchException->checkpoint->id;
                } catch (\Throwable $throwable) {
                    $failures[] = \sprintf('The audit table "%s" was adopted but could not be sealed: %s', $auditTable, $throwable->getMessage());
                    $sealed = 'failed';
                }
            }

            $rows[] = [$auditTable, $old, $linked, $sealed];
        }

        $this->release();

        if ([] !== $rows) {
            $io->table(['Audit table', $dryRun ? 'Old entries to chain' : 'Old entries chained', $dryRun ? 'Entries to link again' : 'Entries linked again', 'Seal'], $rows);
        }

        if ([] !== $failures) {
            $io->getErrorStyle()->error($failures);

            return Command::FAILURE;
        }

        if (!$dryRun) {
            $signer = $configuration->getCheckpointSigner();
            $io->success($seal || !$signer instanceof CheckpointSigner || !$signer->canSign()
                ? 'Adopted: run audit:verify to check the tables.'
                : 'Adopted: seal the tables (audit:checkpoint) to fix this state, then run audit:verify.');
        }

        return Command::SUCCESS;
    }

    /**
     * @param list<string> $tables
     */
    private function abandon(SymfonyStyle $io, IntegrityManager $manager, array $tables, int $batchSize): int
    {
        $rows = [];
        $failures = [];
        foreach ($tables as $auditTable) {
            try {
                $unchained = $manager->abandonAdoption($auditTable, $batchSize);
                $rows[] = [$auditTable, $unchained ?? 'no adoption in progress'];
            } catch (\Throwable $throwable) {
                $failures[] = \sprintf('The adoption of the audit table "%s" could not be abandoned: %s', $auditTable, $throwable->getMessage());
            }
        }

        $this->release();
        if ([] !== $rows) {
            $io->table(['Audit table', 'Old entries unchained again'], $rows);
        }

        if ([] !== $failures) {
            $io->getErrorStyle()->error($failures);

            return Command::FAILURE;
        }

        $io->success('Abandoned: the old entries are out of the chain again, run audit:verify to check the tables.');

        return Command::SUCCESS;
    }
}
