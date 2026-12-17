<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Persistence\Command;

use DH\Auditor\Auditor;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Integrity\IntegrityReport;
use DH\Auditor\Integrity\Violation;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Persistence\Integrity\IntegrityManager;
use DH\Auditor\Tests\Provider\Doctrine\Persistence\Command\VerifyAuditLogsCommandTest;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @see VerifyAuditLogsCommandTest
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

        $reports = [];
        foreach (array_keys($tables) as $auditTable) {
            $reports[] = $manager->verify($auditTable, (bool) $input->getOption('from-last-seal'));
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
        $output->writeln(json_encode([
            'valid' => array_all($reports, static fn (IntegrityReport $report): bool => $report->isValid()),
            'tables' => array_map(static fn (IntegrityReport $report): array => $report->toArray(), $reports),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);

        return array_all($reports, static fn (IntegrityReport $report): bool => $report->isValid()) ? Command::SUCCESS : Command::FAILURE;
    }

    private function text(SymfonyStyle $io, IntegrityReport $report): bool
    {
        $io->section($report->auditTable);
        $io->writeln(\sprintf(
            '%d chained entries, %d checkpoints%s%s.',
            $report->entries,
            $report->checkpoints,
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
