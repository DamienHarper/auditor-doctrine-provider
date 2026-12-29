<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Docs;

use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Provider\Doctrine\Persistence\Command\AdoptAuditLogsCommand;
use DH\Auditor\Provider\Doctrine\Persistence\Command\CleanAuditLogsCommand;
use DH\Auditor\Provider\Doctrine\Persistence\Command\CreateCheckpointCommand;
use DH\Auditor\Provider\Doctrine\Persistence\Command\DoctorCommand;
use DH\Auditor\Provider\Doctrine\Persistence\Command\ExportAuditLogsCommand;
use DH\Auditor\Provider\Doctrine\Persistence\Command\GenerateIntegrityKeyCommand;
use DH\Auditor\Provider\Doctrine\Persistence\Command\MigrateSchemaCommand;
use DH\Auditor\Provider\Doctrine\Persistence\Command\RebuildRootsCommand;
use DH\Auditor\Provider\Doctrine\Persistence\Command\RevertCommand;
use DH\Auditor\Provider\Doctrine\Persistence\Command\SnapshotCommand;
use DH\Auditor\Provider\Doctrine\Persistence\Command\UpdateSchemaCommand;
use DH\Auditor\Provider\Doctrine\Persistence\Command\VerifyAuditLogsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * The generated blocks of the documentation of this package.
 */
final class Reference
{
    /**
     * @var list<class-string<Command>>
     */
    private const array COMMANDS = [
        DoctorCommand::class,
        UpdateSchemaCommand::class,
        MigrateSchemaCommand::class,
        CleanAuditLogsCommand::class,
        SnapshotCommand::class,
        RevertCommand::class,
        ExportAuditLogsCommand::class,
        RebuildRootsCommand::class,
        VerifyAuditLogsCommand::class,
        AdoptAuditLogsCommand::class,
        CreateCheckpointCommand::class,
        GenerateIntegrityKeyCommand::class,
    ];

    public static function create(): MarkdownReference
    {
        return new MarkdownReference(static fn (string $kind, string $argument): string => match ($kind) {
            'options' => OptionsReference::render(self::configurationResolver()),
            'command' => CommandReference::render(self::command($argument)),
            default => throw new \InvalidArgumentException(\sprintf('Unknown reference block "%s".', $kind)),
        });
    }

    private static function configurationResolver(): OptionsResolver
    {
        $resolver = new OptionsResolver();
        $configuration = new \ReflectionClass(Configuration::class)->newInstanceWithoutConstructor();
        new \ReflectionMethod(Configuration::class, 'configureOptions')->invoke($configuration, $resolver);

        return $resolver;
    }

    private static function command(string $name): Command
    {
        foreach (self::COMMANDS as $class) {
            $command = new $class();
            if ($command->getName() === $name) {
                return $command;
            }
        }

        throw new \InvalidArgumentException(\sprintf('Unknown command "%s" in a reference block.', $name));
    }
}
