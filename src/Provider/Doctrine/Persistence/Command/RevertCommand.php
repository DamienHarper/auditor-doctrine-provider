<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Persistence\Command;

use DH\Auditor\Auditor;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Exception\RevertException;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Persistence\Revert\Reverter;
use DH\Auditor\Revert\ConflictStrategy;
use DH\Auditor\Revert\Obstacle;
use DH\Auditor\Revert\PlanDescriber;
use DH\Auditor\Revert\RevertPlan;
use DH\Auditor\Tests\Provider\Doctrine\Persistence\Command\RevertCommandTest;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @see RevertCommandTest
 */
#[AsCommand(
    name: 'audit:revert',
    description: 'Reverts whole actions: everything that one or several transactions changed',
)]
final class RevertCommand extends Command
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
            ->addArgument('transactions', InputArgument::OPTIONAL | InputArgument::IS_ARRAY, 'Ids of the transactions to revert, together')
            ->addOption('agent-run', null, InputOption::VALUE_REQUIRED, 'Revert everything that a run of an AI agent changed (the "run" of its blame context)')
            ->addOption('conflict', null, InputOption::VALUE_REQUIRED, 'What to do with a value changed since: "refuse" the revert, "skip" the value, or "overwrite" it', ConflictStrategy::Refuse->value, array_column(ConflictStrategy::cases(), 'value'))
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show what the revert would do without writing anything')
            ->addOption('no-confirm', null, InputOption::VALUE_NONE, 'Skip the confirmation question')
            ->setHelp(<<<'HELP'
                The <info>%command.name%</info> command puts back what an action changed, all of it or nothing, in one
                database transaction: the entities it created are deleted, the ones it deleted are created again with
                their identifier, the fields and the links it changed get their former value.

                  <info>php %command.full_name% 01JGMEXAMPLE0000000000000A --dry-run</info>
                  <info>php %command.full_name% 01JGMEXAMPLE0000000000000A</info>
                  <info>php %command.full_name% --agent-run=conversation-42 --conflict=skip</info>

                The revert is audited as any other change, and can be reverted as well.
                HELP)
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        /** @var list<string> $transactionIds */
        $transactionIds = $input->getArgument('transactions');

        /** @var null|string $run */
        $run = $input->getOption('agent-run');

        /** @var string $conflict */
        $conflict = $input->getOption('conflict');
        $strategy = ConflictStrategy::tryFrom($conflict);

        if (null === $strategy) {
            $io->error(\sprintf('The "--conflict" option must be one of: %s.', implode(', ', array_column(ConflictStrategy::cases(), 'value'))));

            return Command::INVALID;
        }

        if ((null === $run) === ([] === $transactionIds)) {
            $io->error('Give the transactions to revert, or the "--agent-run" option.');

            return Command::INVALID;
        }

        /** @var DoctrineProvider $provider */
        $provider = $this->auditor->getProvider(DoctrineProvider::class);
        $reverter = new Reverter($provider);

        try {
            if (null !== $run) {
                $transactionIds = $reverter->findAgentRun($run);
                if ([] === $transactionIds) {
                    $io->error(\sprintf('No transaction was written by the agent run "%s".', $run));

                    return Command::FAILURE;
                }
            }

            $plan = $reverter->plan($transactionIds, $strategy);
            $this->show($io, $plan);

            if ([] !== $plan->obstacles) {
                $io->error('The action cannot be reverted: nothing was written.');

                return Command::FAILURE;
            }

            if ($plan->isEmpty()) {
                $io->success('There is nothing to revert.');

                return Command::SUCCESS;
            }

            if ((bool) $input->getOption('dry-run')) {
                $io->success('Dry run: nothing was written.');

                return Command::SUCCESS;
            }

            if (!(bool) $input->getOption('no-confirm')) {
                if (!$input->isInteractive()) {
                    $io->error('Nothing was written: add the "--no-confirm" option to revert without confirmation.');

                    return Command::INVALID;
                }

                if (!$io->confirm(\sprintf('Operations to write: %d. Do you want to proceed?', \count($plan->operations)), false)) {
                    $io->success('Cancelled.');

                    return Command::SUCCESS;
                }
            }

            $plan = $reverter->revert($transactionIds, $strategy, $plan->fingerprint());
        } catch (RevertException $revertException) {
            // changed between the plan and the revert
            $this->show($io, $revertException->plan);
            $io->error([] === $revertException->plan->obstacles
                ? 'What the revert would do has changed since: nothing was written. Run the command again.'
                : 'The action cannot be reverted any more: nothing was written.');

            return Command::FAILURE;
        } catch (InvalidArgumentException $invalidArgumentException) {
            $io->error($invalidArgumentException->getMessage());

            return Command::FAILURE;
        }

        $io->success(\sprintf('Reverted. Operations written: %d.', \count($plan->operations)));

        return Command::SUCCESS;
    }

    private function show(SymfonyStyle $io, RevertPlan $plan): void
    {
        if (!$plan->isEmpty()) {
            $io->table(['Operation', 'Object', 'Changes'], \array_map(
                static fn (array $row): array => \array_map(OutputFormatter::escape(...), $row),
                new PlanDescriber()->rows($plan),
            ));
        }

        foreach (['Obstacles' => $plan->obstacles, 'Notices' => $plan->notices] as $title => $messages) {
            if ([] !== $messages) {
                $io->section($title);
                $io->listing(\array_map(static fn (Obstacle $obstacle): string => OutputFormatter::escape($obstacle->message), $messages));
            }
        }
    }
}
