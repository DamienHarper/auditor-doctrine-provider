<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Docs;

use Symfony\Component\OptionsResolver\Debug\OptionsResolverIntrospector;
use Symfony\Component\OptionsResolver\Exception\NoConfigurationException;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Table of the options of an OptionsResolver: name, allowed types, default and info.
 */
final class OptionsReference
{
    public static function render(OptionsResolver $resolver): string
    {
        $introspector = new OptionsResolverIntrospector($resolver);
        $lines = ['| Option | Type | Default | Description |', '|---|---|---|---|'];

        foreach ($resolver->getDefinedOptions() as $option) {
            if ($resolver->isNested($option) || null !== self::tryGet(static fn (): array => $introspector->getLazyClosures($option))) {
                throw new \LogicException(\sprintf('The default of the "%s" option is computed: the options table cannot show it.', $option));
            }

            $types = self::tryGet(static fn (): array => $introspector->getAllowedTypes($option)) ?? ['mixed'];
            $lines[] = \sprintf(
                '| `%s` | `%s` | %s | %s |',
                $option,
                implode('\|', $types),
                $resolver->hasDefault($option) ? '`'.str_replace('|', '\|', self::value($introspector->getDefault($option))).'`' : 'required',
                str_replace('|', '\|', $resolver->getInfo($option) ?? ''),
            );
        }

        return implode("\n", $lines);
    }

    /**
     * @template T
     *
     * @param \Closure(): T $read
     *
     * @return null|T
     */
    private static function tryGet(\Closure $read): mixed
    {
        try {
            return $read();
        } catch (NoConfigurationException) {
            return null;
        }
    }

    private static function value(mixed $value): string
    {
        return match (true) {
            null === $value => 'null',
            \is_bool($value) => $value ? 'true' : 'false',
            \is_string($value) => "'".$value."'",
            [] === $value => '[]',
            default => (string) json_encode($value),
        };
    }
}
