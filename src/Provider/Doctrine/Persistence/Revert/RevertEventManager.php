<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Persistence\Revert;

use Doctrine\Common\EventArgs;
use Doctrine\Common\EventManager;
use Doctrine\Common\EventSubscriber;
use Doctrine\ORM\Events;

/**
 * The event manager of the application, which may be told nothing about the deletions of a plan that is only checked: a
 * listener that remembers them until the next flush would take them for done.
 *
 * @internal
 */
final class RevertEventManager extends EventManager
{
    public bool $isCheck = false;

    public function __construct(private readonly EventManager $eventManager) {}

    #[\Override]
    public function dispatchEvent(string $eventName, ?EventArgs $eventArgs = null): void
    {
        if (!$this->isCheck || Events::preRemove !== $eventName) {
            $this->eventManager->dispatchEvent($eventName, $eventArgs);
        }
    }

    #[\Override]
    public function getListeners(string $event): array
    {
        return $this->eventManager->getListeners($event);
    }

    #[\Override]
    public function getAllListeners(): array
    {
        return $this->eventManager->getAllListeners();
    }

    #[\Override]
    public function hasListeners(string $event): bool
    {
        return $this->eventManager->hasListeners($event);
    }

    #[\Override]
    public function addEventListener(array|string $events, object $listener): void
    {
        $this->eventManager->addEventListener($events, $listener);
    }

    #[\Override]
    public function removeEventListener(array|string $events, object $listener): void
    {
        $this->eventManager->removeEventListener($events, $listener);
    }

    #[\Override]
    public function addEventSubscriber(EventSubscriber $subscriber): void
    {
        $this->eventManager->addEventSubscriber($subscriber);
    }

    #[\Override]
    public function removeEventSubscriber(EventSubscriber $subscriber): void
    {
        $this->eventManager->removeEventSubscriber($subscriber);
    }
}
