<?php
declare(strict_types=1);

namespace Crustum\AiNexus\Http;

use Cake\Http\Response\AbstractStreamResponse;
use Closure;
use Crustum\AiNexus\Chat\StreamEmitter;
use Fiber;
use Generator;

/**
 * Server-sent event stream for one chat turn.
 *
 * The turn runs when the response body is read — after the streaming headers
 * are on the wire — so a failure can always arrive as an error part rather
 * than truncating the stream.
 *
 * Two body modes share the turn runner. Regular serving echoes parts as the
 * turn produces them; nothing is buffered for the whole run. Inside a
 * Stimulus worker the turn instead yields framed chunks through a generator
 * producer, which the worker bridges stream incrementally instead of
 * delivering one buffered body.
 *
 * @extends \Cake\Http\Response\AbstractStreamResponse<mixed>
 */
class ChatStreamResponse extends AbstractStreamResponse
{
    /**
     * Turn runner, receiving a capturing emitter.
     *
     * @var \Closure(\Crustum\AiNexus\Chat\StreamEmitter): void
     */
    protected Closure $run;

    /**
     * Whether the body streams through a worker chunk producer.
     *
     * @var bool
     */
    protected bool $streamChunks;

    /**
     * @param \Closure(\Crustum\AiNexus\Chat\StreamEmitter): void $run Turn runner.
     * @param bool $streamChunks Whether the body yields worker chunks instead of echoing.
     */
    public function __construct(Closure $run, bool $streamChunks = false)
    {
        $this->run = $run;
        $this->streamChunks = $streamChunks;

        parent::__construct([]);
    }

    /**
     * The SSE MIME type without the charset suffix.
     *
     * @return string
     */
    protected function contentType(): string
    {
        return 'text/event-stream';
    }

    /**
     * SSE headers: no caching, no proxy buffering, protocol version.
     *
     * @return void
     */
    protected function applyStreamingHeaders(): void
    {
        parent::applyStreamingHeaders();

        $this->setHeader('Cache-Control', 'no-cache, no-transform');
        $this->setHeader('Connection', 'keep-alive');
        $this->setHeader('x-vercel-ai-ui-message-stream', 'v1');
    }

    /**
     * Run the turn, echoing each part as it is produced.
     *
     * @return void
     */
    protected function streamData(): void
    {
        ($this->run)(new StreamEmitter());
    }

    /**
     * Body callback for the worker chunk producer path.
     *
     * The worker inspects this callback and only streams bodies whose callback
     * declares a generator return. The turn runs inside a fiber; each emitted
     * part suspends the fiber and is yielded as a framed chunk, so the bridge
     * forwards bytes while the model still produces them.
     *
     * @return \Closure(): \Generator
     */
    protected function chunkProducer(): Closure
    {
        $run = $this->run;

        return static function () use ($run): Generator {
            $emitter = new StreamEmitter(echo: false);
            $emitter->setSink(static fn(string $payload): mixed => Fiber::suspend($payload));
            $fiber = new Fiber(static function () use ($run, $emitter): void {
                $run($emitter);
            });
            $payload = $fiber->start();

            while ($fiber->isSuspended()) {
                yield 'data: ' . $payload . "\n\n";
                $payload = $fiber->resume();
            }
        };
    }

    /**
     * Create the streaming callback installed on the response body.
     *
     * @return \Closure
     */
    protected function createStreamCallback(): Closure
    {
        if ($this->streamChunks) {
            return $this->chunkProducer();
        }

        return function (): void {
            $this->streamData();
        };
    }
}
