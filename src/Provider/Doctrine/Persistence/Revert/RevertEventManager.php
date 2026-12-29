<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Persistence\Revert;

use Doctrine\Common\EventArgs;
use Doctrine\Common\EventManager;
use Doctrine\Common\EventSubscriber;
use Doctrine\ORM\Events;

/**
 * The event manager of the application, whose listeners are not told about the end of a flush that writes a part of a plan
 * only: they would take for done the deletions that they saw coming. The subscriber of the provider confirms the entries of
 * both flushes after the last one.
 *
 * @internal
 */
final class RevertEventManager extends EventManager
{
    public bool $isPartialFlush = false;

    /** @var null|\Closure(): void called once the listeners of the next flush know what it writes */
    public ?\Closure $afterOnFlush = null;

    public function __construct(private readonly EventManager $eventManager) {}

    #[\Override]
    public function dispatchEvent(string $eventName, ?EventArgs $eventArgs = null): void
    {
        if (!$this->isPartialFlush || Events::postFlush !== $eventName) {
            $this->eventManager->dispatchEvent($eventName, $eventArgs);
        }

        if (Events::onFlush === $eventName && $this->afterOnFlush instanceof \Closure) {
            // once: a listener may flush again
            [$afterOnFlush, $this->afterOnFlush] = [$this->afterOnFlush, null];
            $afterOnFlush();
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
