<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Persistence\Command;

use DH\Auditor\Auditor;
use DH\Auditor\Provider\Doctrine\Auditing\Attribute\ObsoleteAttributeFinder;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Persistence\Schema\SchemaManager;
use DH\Auditor\Tests\Provider\Doctrine\Persistence\Command\UpdateSchemaCommandTest;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\LockableTrait;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @see UpdateSchemaCommandTest
 */
#[AsCommand(
    name: 'audit:schema:update',
    description: 'Update audit tables structure',
)]
final class UpdateSchemaCommand extends Command
{
    use LockableTrait;
    use ObsoleteAttributesReportTrait;

    private Auditor $auditor;

    public function setAuditor(Auditor $auditor): self
    {
        $this->auditor = $auditor;

        return $this;
    }

    protected function configure(): void
    {
        $this
            ->addOption('dump-sql', null, InputOption::VALUE_NONE, 'Show the SQL statements without executing them')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Execute the SQL statements')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->lock()) {
            // a non-zero exit code: a deployment script must not go on as if the schema had been updated
            $output->writeln('The command is already running in another process.');

            return Command::FAILURE;
        }

        $io = new SymfonyStyle($input, $output);

        $dumpSql = true === $input->getOption('dump-sql');
        $force = true === $input->getOption('force');

        /** @var DoctrineProvider $provider */
        $provider = $this->auditor->getProvider(DoctrineProvider::class);
        $updateManager = new SchemaManager($provider);

        $obsoleteAttributes = new ObsoleteAttributeFinder($provider)->find();
        if ([] !== $obsoleteAttributes) {
            $io->warning('Some entities may not be audited as expected.');
            $this->reportObsoleteAttributes($io, $obsoleteAttributes);
        }

        // Refuse to run if any audit table still has the legacy v1 schema (any legacy column
        // present). Running audit:schema:update on a v1 table would silently drop transaction_hash,
        // blame_user and related columns, destroying data that audit:schema:migrate can convert.
        $legacyTables = $updateManager->collectLegacyAuditTables();
        if ([] !== $legacyTables) {
            $io->error([
                \sprintf('%d audit table(s) are still on the legacy v1 schema:', \count($legacyTables)),
                ...\array_map(static fn (string $t): string => '  - '.$t, $legacyTables),
                '',
                'Running audit:schema:update on v1 tables would silently drop transaction_hash and',
                'related columns, destroying data that can be preserved.',
                '',
                'Run audit:schema:migrate --force --convert-all first, then re-run audit:schema:update.',
            ]);
            $this->release();

            return Command::FAILURE;
        }

        $sqls = $updateManager->getUpdateAuditSchemaSql();

        $count = 0;
        foreach ($sqls as $queries) {
            $count += is_countable($queries) ? \count($queries) : 0;
        }

        if (0 === $count) {
            $io->success('Nothing to update.');
            $this->release();

            return Command::SUCCESS;
        }

        if ($dumpSql) {
            $io->text('The following SQL statements will be executed:');
            $io->newLine();

            foreach ($sqls as $queries) {
                foreach ($queries as $sql) {
                    $io->text(\sprintf('    %s;', $sql));
                }
            }
        }

        if ($force) {
            if ($dumpSql) {
                $io->newLine();
            }

            $io->text('Updating database schema...');
            $io->newLine();

            $progressBar = new ProgressBar($output, \count($sqls));
            $progressBar->start();

            $updateManager->updateAuditSchema($sqls, static function (array $progress) use ($progressBar): void {
                $progressBar->advance();
            });

            $progressBar->finish();
            $io->newLine(2);

            $pluralization = (1 === $count) ? 'query was' : 'queries were';

            $io->text(\sprintf('    <info>%s</info> %s executed', $count, $pluralization));
            $io->success('Database schema updated successfully!');
        }

        if ($dumpSql || $force) {
            $this->release();

            return Command::SUCCESS;
        }

        $io->caution('This operation should not be executed in a production environment!');
        $io->text(
            [
                \sprintf('The Schema-Tool would execute <info>"%s"</info> queries to update the database.', $count),
                '',
                'Please run the operation by passing one - or both - of the following options:',
                '',
                \sprintf('    <info>%s --force</info> to execute the command', $this->getName()),
                \sprintf('    <info>%s --dump-sql</info> to dump the SQL statements to the screen', $this->getName()),
            ]
        );

        $this->release();

        return Command::FAILURE;
    }
}
