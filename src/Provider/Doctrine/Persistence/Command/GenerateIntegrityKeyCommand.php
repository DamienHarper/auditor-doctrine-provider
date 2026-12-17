<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Persistence\Command;

use DH\Auditor\Integrity\KeyPair;
use DH\Auditor\Tests\Provider\Doctrine\Persistence\Command\GenerateIntegrityKeyCommandTest;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @see GenerateIntegrityKeyCommandTest
 */
#[AsCommand(
    name: 'audit:integrity:keygen',
    description: 'Generates an Ed25519 key pair to sign the integrity checkpoints',
)]
final class GenerateIntegrityKeyCommand extends Command
{
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $keyPair = KeyPair::generate();
        } catch (\LogicException $logicException) {
            $io->getErrorStyle()->error($logicException->getMessage());

            return Command::FAILURE;
        }

        $io->writeln([
            'Signing key (secret: keep it out of the database, e.g. in a secret of the application):',
            $keyPair->secretKey,
            '',
            'Verify key (public: give it to whoever verifies the audit tables):',
            $keyPair->publicKey,
            '',
            \sprintf('Key id: %s', KeyPair::keyId($keyPair->publicKey)),
        ], OutputInterface::OUTPUT_RAW);

        return Command::SUCCESS;
    }
}
