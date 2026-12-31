<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Persistence\Command;

use DH\Auditor\Auditor;
use DH\Auditor\Provider\Doctrine\Auditing\NotAuditedReason;
use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Provider\Doctrine\Diagnostic\Check;
use DH\Auditor\Provider\Doctrine\Diagnostic\Doctor;
use DH\Auditor\Provider\Doctrine\Diagnostic\EntityReport;
use DH\Auditor\Provider\Doctrine\Diagnostic\Finding;
use DH\Auditor\Provider\Doctrine\Diagnostic\Severity;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Tests\Provider\Doctrine\Persistence\Command\DoctorCommandTest;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @see DoctorCommandTest
 */
#[AsCommand(
    name: 'audit:doctor',
    description: 'Explains why changes are not audited',
)]
final class DoctorCommand extends Command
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
            ->addArgument('entity', InputArgument::OPTIONAL, 'Entity to explain field by field (FQCN, or short name when unique)')
            ->setHelp(<<<'HELP'
                The <info>%command.name%</info> command looks for what prevents changes from being audited: disabled
                auditing, DBAL middleware or Doctrine listeners missing, entities not declared, attributes kept in a
                stale metadata cache, fields all ignored, audit tables missing or not up to date.

                  <info>php %command.full_name%</info>
                  <info>php %command.full_name% 'App\Entity\Post'</info>

                With an entity, it also tells whether each of its fields is audited, and why not. Run it in the
                environment that has the problem (<info>--env=prod</info>): the configuration and the metadata cache
                differ from one to another. It writes nothing to the database, and fails when it finds an error or
                when the given entity is not audited.
                HELP)
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $doctor = new Doctor($this->auditor);
        $checks = $doctor->examine();

        /** @var null|string $name */
        $name = $input->getArgument('entity');
        $entity = null;
        if (null !== $name && $doctor->areEntitiesLoaded()) {
            $candidates = $doctor->resolveEntity($name);
            if (1 !== \count($candidates)) {
                $io->error([] === $candidates
                    ? \sprintf('No auditing entity manager maps "%s": check the class name, and that its entity manager is one of the auditing services.', $name)
                    : \sprintf('"%s" is ambiguous: %s.', $name, implode(', ', $candidates)));

                return Command::FAILURE;
            }

            $entity = $candidates[0];
        }

        $failed = false;
        foreach ($checks as $check) {
            // with an entity, the findings about the other ones are left out
            $check = null === $entity ? $check : new Check($check->label, array_values(array_filter($check->findings, static fn (Finding $finding): bool => null === $finding->entity || $entity === $finding->entity)));
            $this->renderCheck($io, $check);
            $failed = $failed || $check->has(Severity::Error);
        }

        if (null !== $entity) {
            $report = $doctor->report($entity);
            $this->renderReport($io, $report);
            $failed = $failed || $report->reason instanceof NotAuditedReason;
        }

        if ($failed) {
            $io->error('Changes are not audited, or cannot be written: see the errors above.');

            return Command::FAILURE;
        }

        $io->success('No error found.');
        $io->text([
            'An entry is still missing? The auditor never sees:',
            ...$this->directQueryLimits($entity),
            '  - what the database changes by itself (triggers, foreign key cascades), nor SQL run on another connection,',
            '  - changes whose database transaction is not committed: the entries are written at the COMMIT,',
            '  - changes the "ignored_columns_resolver" ignores for one object, when there is one.',
        ]);

        return Command::SUCCESS;
    }

    /**
     * What is not audited of the statements run outside of a flush, as the "direct_queries" options tell.
     *
     * @return list<string>
     */
    private function directQueryLimits(?string $entity): array
    {
        /** @var DoctrineProvider $provider */
        $provider = $this->auditor->getProvider(DoctrineProvider::class);

        /** @var Configuration $configuration */
        $configuration = $provider->getConfiguration();

        $entities = array_filter(array_keys($configuration->getEntities()), $provider->isAudited(...));
        $audited = array_filter($entities, static fn (string $name): bool => Configuration::DIRECT_QUERIES_AUDIT === $configuration->getDirectQueriesFor($name));

        $limits = [];
        if ([] !== array_diff(null === $entity ? $entities : [$entity], $audited)) {
            $limits[] = '  - DQL and QueryBuilder UPDATE and DELETE statements, nor raw SQL: only flush() is audited,';
            $limits[] = [] === $audited
                ? '    unless the "direct_queries" option is "audit",'
                : '    except on the tables "direct_queries" audits,';
        }

        if ([] !== $audited) {
            $limits[] = '  - the join tables changed outside of a flush, nor bulk loads (MERGE, COPY, LOAD DATA),';
        }

        if ([] !== $audited && Configuration::DIRECT_QUERIES_UNSUPPORTED_LOG === $configuration->getDirectQueriesUnsupported()) {
            $limits[] = '  - the statements "direct_queries" cannot audit: with "direct_queries_unsupported" set to "log", they';
            $limits[] = '    run, and only a warning is logged,';
        }

        return $limits;
    }

    private function renderCheck(SymfonyStyle $io, Check $check): void
    {
        $io->writeln(\sprintf(
            ' %s %s',
            match (true) {
                $check->has(Severity::Error) => '<fg=red>✗</>',
                $check->has(Severity::Warning) => '<fg=yellow>!</>',
                default => '<fg=green>✓</>',
            },
            OutputFormatter::escape($check->label),
        ));

        foreach ($check->findings as $finding) {
            $io->writeln(\sprintf(
                '     %s %s',
                match ($finding->severity) {
                    Severity::Error => '<fg=red>Error:</>',
                    Severity::Warning => '<fg=yellow>Warning:</>',
                    Severity::Info => '<fg=gray>Note:</>',
                },
                OutputFormatter::escape($finding->message),
            ));
            if (null !== $finding->advice) {
                $io->writeln(\sprintf('     → %s', OutputFormatter::escape($finding->advice)));
            }
        }
    }

    private function renderReport(SymfonyStyle $io, EntityReport $report): void
    {
        $io->section(OutputFormatter::escape($report->entity));
        $io->definitionList(
            ['Audited' => $report->reason instanceof NotAuditedReason ? 'no: '.OutputFormatter::escape($report->reason->describe()) : 'yes'],
            ['Audit table' => $report->auditTable ?? 'none'],
            ['Last entry' => $report->lastEntry ?? 'none'],
        );

        if (!$report->reason instanceof NotAuditedReason) {
            $rows = [];
            foreach ($report->fields as $field => $reason) {
                $rows[] = [$field, $reason instanceof NotAuditedReason ? 'no' : 'yes', $reason instanceof NotAuditedReason ? OutputFormatter::escape($reason->describe()) : ''];
            }

            $io->table(['Field', 'Audited', 'Why not'], $rows);
        }
    }
}
