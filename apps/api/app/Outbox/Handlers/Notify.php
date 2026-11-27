<?php

namespace App\Outbox\Handlers;

use App\Models\OutboxEvent;
use App\Support\Notifier;

/** Outbox handler for type "notify": creates the in-app notification(s) after commit. */
class Notify
{
    public function handle(array $payload, OutboxEvent $event): void
    {
        Notifier::deliver($payload, $event->id);
    }
}
