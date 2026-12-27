<?php
declare(strict_types=1);

namespace Crustum\AiNexus\Test\Fixtures;

use Crustum\Ai\Streaming\Event\StreamEvent;
use Crustum\AiNexus\Chat\StreamEmitter;

/**
 * Stream emitter capturing raw events for contract assertions.
 */
class RecordingEmitter extends StreamEmitter
{
    /**
     * Captured stream events.
     *
     * @var list<\Crustum\Ai\Streaming\Event\StreamEvent>
     */
    public array $events = [];

    /**
     * Wire the emitter without echoing.
     */
    public function __construct()
    {
        parent::__construct(echo: false);
    }

    /**
     * Capture one stream event.
     *
     * @param \Crustum\Ai\Streaming\Event\StreamEvent $event Stream event.
     * @return void
     */
    public function event(StreamEvent $event): void
    {
        $this->events[] = $event;
    }
}
