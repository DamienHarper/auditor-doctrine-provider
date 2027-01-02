<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Persistence\Command;

use DH\Auditor\Attribute\Auditable;
use DH\Auditor\Attribute\Ignore;
use DH\Auditor\Attribute\Security;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @internal
 */
trait ObsoleteAttributesReportTrait
{
    /**
     * @param array<string, list<string>> $obsolete former attributes keyed by entity
     */
    private function reportObsoleteAttributes(SymfonyStyle $io, array $obsolete): void
    {
        $io->text(\sprintf('<comment>%d</comment> entity class(es) still use attributes of a previous version:', \count($obsolete)));

        // a list rather than a block, which would cut the class names
        $io->listing(\array_map(
            static fn (string $entity, array $attributes): string => \sprintf('<info>%s</info> (%s)', $entity, implode(', ', $attributes)),
            array_keys($obsolete),
            $obsolete,
        ));

        $io->text([
            'PHP ignores them, as their classes are gone: without #[Auditable] the entity is not audited any more, without',
            '#[Ignore] the field is audited, and without #[Security] everybody can read the entries.',
            \sprintf('Import <info>%s</info>, <info>%s</info> or <info>%s</info> instead.', Auditable::class, Ignore::class, Security::class),
        ]);
        $io->newLine();
    }
}
