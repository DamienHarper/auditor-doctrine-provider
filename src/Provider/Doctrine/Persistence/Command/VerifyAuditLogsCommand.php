<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Persistence\Command;

use DH\Auditor\Auditor;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Integrity\Anchor\NdjsonCheckpointLog;
use DH\Auditor\Integrity\IntegrityReport;
use DH\Auditor\Integrity\Violation;
use DH\Auditor\Integrity\ViolationKind;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Persistence\Integrity\IntegrityManager;
use DH\Auditor\Tests\Provider\Doctrine\Persistence\Command\IntegrityCommandsTest;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @see IntegrityCommandsTest
 */
#[AsCommand(
    name: 'audit:verify',
    description: 'Verifies the chains and the checkpoints of the chained audit tables',
)]
final class VerifyAuditLogsCommand extends Command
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
            ->addArgument('entities', InputArgument::OPTIONAL | InputArgument::IS_ARRAY, 'Entities (FQCN) whose audit table is verified, every chained audit table by default')
            ->addOption('from-last-seal', null, InputOption::VALUE_NONE, 'Verify the entries written after the last seal of each table only (faster; the seal itself is checked)')
            ->addOption('anchor', null, InputOption::VALUE_REQUIRED, 'Copy of the checkpoints kept outside the database (an NDJSON file): every checkpoint it holds must be in the database, unchanged')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output format: "text" or "json"', 'text')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $format = $input->getOption('format');
        if (!\in_array($format, ['text', 'json'], true)) {
            $io->getErrorStyle()->error(\sprintf('The format must be "text" or "json", "%s" given.', \is_string($format) ? $format : get_debug_type($format)));

            return Command::INVALID;
        }

        /** @var DoctrineProvider $provider */
        $provider = $this->auditor->getProvider(DoctrineProvider::class);
        $manager = new IntegrityManager($provider);

        /** @var list<string> $entities */
        $entities = $input->getArgument('entities');

        try {
            $tables = $manager->getChainedTables($entities);
        } catch (InvalidArgumentException $invalidArgumentException) {
            $io->getErrorStyle()->error($invalidArgumentException->getMessage());

            return Command::FAILURE;
        }

        if ([] === $tables) {
            $io->getErrorStyle()->warning('No audit table is chained: enable the "integrity" option of the provider or of an entity.');

            return 'json' === $format ? $this->json($output, []) : Command::SUCCESS;
        }

        // a copy that cannot be read does not stop the verification: the tables are verified without it, and each
        // report says so (anchor_unavailable), so that the verification fails
        $log = null;
        $anchored = null;
        $unreadable = false;
        $anchor = $input->getOption('anchor');
        if (\is_string($anchor) && '' !== $anchor) {
            $log = new NdjsonCheckpointLog($anchor);

            try {
                // created empty when the copy is set up: until then, a table without checkpoint has nothing to compare
                $anchored = $log->exists() ? $log->read() : null;
            } catch (InvalidArgumentException $invalidArgumentException) {
                $io->getErrorStyle()->error($invalidArgumentException->getMessage().' The tables are verified without it.');
                $unreadable = true;
            }
        }

        $reports = [];
        foreach (array_keys($tables) as $auditTable) {
            try {
                $report = $manager->verify($auditTable, (bool) $input->getOption('from-last-seal'), $anchored);
                if ($unreadable) {
                    $report->add(new Violation(ViolationKind::AnchorUnavailable, \sprintf('The anchored copy "%s" cannot be read: the table was verified without it.', $anchor)));
                } elseif ($log instanceof NdjsonCheckpointLog && null === $anchored && [] !== $manager->getCheckpoints($auditTable)) {
                    $report->add(new Violation(ViolationKind::AnchorUnavailable, \sprintf('The anchored copy "%s" does not exist, although the table has checkpoints: they were never published, or the copy was deleted.', $anchor)));
                }
            } catch (\Throwable $throwable) {
                // a table that cannot be verified does not stop the others: it is reported as unverifiable
                $io->getErrorStyle()->error(\sprintf('The audit table "%s" could not be verified: %s', $auditTable, $throwable->getMessage()));
                $report = new IntegrityReport($auditTable);
                $report->add(new Violation(ViolationKind::Unverifiable, \sprintf('The table could not be verified: %s', $throwable->getMessage())));
            }

            $reports[] = $report;
        }

        if ('json' === $format) {
            return $this->json($output, $reports);
        }

        $valid = true;
        foreach ($reports as $report) {
            $valid = $this->text($io, $report) && $valid;
        }

        return $valid ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * @param list<IntegrityReport> $reports
     */
    private function json(OutputInterface $output, array $reports): int
    {
        $valid = array_all($reports, static fn (IntegrityReport $report): bool => $report->isValid());
        $output->writeln(json_encode([
            'valid' => $valid,
            'tables' => array_map(static fn (IntegrityReport $report): array => $report->toArray(), $reports),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);

        return $valid ? Command::SUCCESS : Command::FAILURE;
    }

    private function text(SymfonyStyle $io, IntegrityReport $report): bool
    {
        $io->section($report->auditTable);
        $io->writeln(\sprintf(
            '%d chained entries, %d checkpoints%s%s%s%s.',
            $report->entries,
            $report->checkpoints,
            $report->timestampedCheckpoints > 0 ? \sprintf(' (%d timestamped, the latest on %s UTC)', $report->timestampedCheckpoints, $report->lastTimestamp?->format('Y-m-d H:i:s')) : '',
            $report->anchoredCheckpoints > 0 ? \sprintf(', %d found in the anchored copy', $report->anchoredCheckpoints) : '',
            $report->redactedEntries > 0 ? \sprintf(', %d redacted entries', $report->redactedEntries) : '',
            null === $report->lastEntryId ? '' : \sprintf(', last entry #%d', $report->lastEntryId),
        ));

        foreach ($report->getNotices() as $notice) {
            $io->note($notice->message);
        }

        if ($report->isValid()) {
            $io->success('The chain is intact.');

            return true;
        }

        $io->table(
            ['Finding', 'Entry', 'Checkpoint', 'Message'],
            array_map(static fn (Violation $violation): array => [
                $violation->kind->value,
                $violation->entryId ?? '-',
                $violation->checkpointId ?? '-',
                $violation->message,
            ], $report->getViolations()),
        );

        $shown = \count($report->getViolations());
        $io->error(\sprintf('%d findings%s.', $report->violationCount(), $report->violationCount() > $shown ? \sprintf(' (first %d shown)', $shown) : ''));

        return false;
    }
}
