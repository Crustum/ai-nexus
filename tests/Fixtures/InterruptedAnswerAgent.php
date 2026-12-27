<?php
declare(strict_types=1);

namespace Crustum\AiNexus\Test\Fixtures;

use Crustum\Ai\Contracts\HasMiddleware;
use Crustum\Ai\Gateway\StepResponse;
use Crustum\Ai\Gateway\StepResult;
use Crustum\Ai\Messages\AssistantMessage;
use Crustum\Ai\PendingStep;
use Crustum\Ai\Responses\Data\FinishReason;
use Crustum\Ai\Responses\Data\Meta;
use Crustum\Ai\Responses\Data\TextUsage;
use Crustum\Ai\Responses\Data\ToolCall;
use Crustum\Ai\Streaming\Event\StreamStart;
use Crustum\Ai\Streaming\Event\TextDelta;
use Generator;
use RuntimeException;
use TestApp\Ai\Agents\SupportAgent;

/**
 * Agent fixture streaming a partial answer before failing mid-turn.
 */
class InterruptedAnswerAgent extends SupportAgent implements HasMiddleware
{
    /**
     * @param string $partial Partial answer text.
     */
    public function __construct(public string $partial = 'The hoodie stock is')
    {
    }

    /**
     * Middleware returning a tool call, then an interrupted stream.
     *
     * @return array<int, mixed>
     */
    public function middleware(): array
    {
        return [function (PendingStep $step): StepResponse|StepResult {
            $messages = is_array($step->messages) ? $step->messages : iterator_to_array($step->messages);

            if (($messages === [] ? null : end($messages))?->content === 'Continue') {
                $previous = null;

                foreach (array_reverse($messages) as $message) {
                    if ($message instanceof AssistantMessage) {
                        $previous = $message;

                        break;
                    }
                }

                return new StepResponse(
                    'Continuing: ' . $previous?->content,
                    [],
                    FinishReason::Stop,
                    new TextUsage(20, 4),
                    new Meta('openai', 'test'),
                );
            }

            return $step->number === 0
                ? new StepResponse(
                    'Searching.',
                    [new ToolCall('search', 'SearchProductsTool', ['query' => 'hoodie'])],
                    FinishReason::ToolCalls,
                    new TextUsage(10, 2),
                    new Meta('openai', 'test'),
                )
                : new StepResult($this->interrupted($step));
        }];
    }

    /**
     * Yield a partial answer then fail.
     *
     * @param \Crustum\Ai\PendingStep $step Current step.
     * @return \Generator<int, object, mixed, void>
     */
    protected function interrupted(PendingStep $step): Generator
    {
        yield (new StreamStart('start-answer', 'openai', 'test', time()))->withInvocationId($step->invocationId);
        yield (new TextDelta('answer', 'answer', $this->partial, time()))->withInvocationId($step->invocationId);

        throw new RuntimeException('Answer interrupted');
    }
}
