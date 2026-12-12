<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Docs;

use Symfony\Component\Console\Command\Command;

/**
 * Table of the arguments and options of a console command, read from its definition.
 */
final class CommandReference
{
    public static function render(Command $command): string
    {
        $definition = $command->getDefinition();
        $lines = [
            '| Argument / option | Shortcut | Default | Description |',
            '|---|---|---|---|',
        ];

        foreach ($definition->getArguments() as $argument) {
            $lines[] = self::row(
                $argument->getName().($argument->isArray() ? '...' : ''),
                '',
                $argument->isRequired() ? 'required' : self::value($argument->getDefault()),
                self::sentence($argument->getDescription()),
            );
        }

        foreach ($definition->getOptions() as $option) {
            // written as in the synopsis of the --help output
            $value = mb_strtoupper(str_replace('-', '_', $option->getName()));
            $name = match (true) {
                $option->isNegatable() => '--[no-]'.$option->getName(),
                $option->isValueOptional() => '--'.$option->getName().'[='.$value.']',
                $option->acceptValue() => '--'.$option->getName().'='.$value,
                default => '--'.$option->getName(),
            };
            $lines[] = self::row(
                $name,
                null === $option->getShortcut() ? '' : '`-'.$option->getShortcut().'`',
                $option->acceptValue() ? self::value($option->getDefault()) : '',
                self::sentence($option->getDescription()).($option->isArray() ? ' (repeatable)' : ''),
            );
        }

        return implode("\n", $lines);
    }

    /**
     * A description of the --help output, written with or without a final period, without it.
     */
    private static function sentence(string $description): string
    {
        return mb_rtrim($description, '.');
    }

    private static function row(string $name, string $shortcut, string $default, string $description): string
    {
        return \sprintf('| `%s` | %s | %s | %s |', $name, $shortcut, str_replace('|', '\|', $default), str_replace('|', '\|', $description));
    }

    private static function value(mixed $value): string
    {
        return match (true) {
            null === $value, [] === $value, false === $value => '',
            \is_string($value) => '`'.$value.'`',
            default => '`'.json_encode($value).'`',
        };
    }
}
