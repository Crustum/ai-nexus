<?php
declare(strict_types=1);

namespace Crustum\AiNexus\Test\Fixtures;

use Cake\Event\EventManager;
use Crustum\Ai\Event\StreamingAgent;
use Crustum\Ai\Gateway\StepResponse;
use Crustum\Ai\Messages\AssistantMessage;
use Crustum\Ai\Responses\Data\FinishReason;
use Crustum\Ai\Responses\Data\Meta;
use Crustum\Ai\Responses\Data\TextUsage;
use Crustum\Ai\Responses\Data\ToolResult;
use Crustum\Ai\Streaming\Event\TextDelta;
use Crustum\Ai\Streaming\Event\ToolResult as ToolResultEvent;
use Crustum\AiNexus\Chat\AiNexusConversationalAgent;

use function Cake\Collection\collection;

/**
 * UI fixture resuming a paused turn with canned tool results.
 *
 * Real approval execution is covered by HTTP-faked feature tests.
 */
class ApprovalResumeAgent extends StreamSequenceAgent
{
    /**
     * Wire canned tool results followed by the continuation text.
     *
     * @param list<\Crustum\Ai\Responses\Data\ToolResult> $results Settled tool results.
     * @param string $text Continuation text.
     * @param \Crustum\Ai\Responses\Data\TextUsage|null $usage Continuation usage.
     */
    public function __construct(array $results, string $text = 'Continued after your decision.', ?TextUsage $usage = null)
    {
        EventManager::instance()->on(StreamingAgent::eventName(), function (StreamingAgent $event): void {
            $agent = $event->prompt->agent;

            if ($agent instanceof AiNexusConversationalAgent && $agent->wrapped() === $this) {
                $last = collection([...$agent->messages()])
                    ->filter(fn($message): bool => $message instanceof AssistantMessage)
                    ->last();

                if ($last instanceof AssistantMessage) {
                    $last->toolCalls = collection([]);
                }
            }
        });

        parent::__construct(
            [
                ...array_map(
                    static fn(ToolResult $result): ToolResultEvent => new ToolResultEvent(
                        'result-' . $result->id,
                        $result,
                        $result->successful(),
                        $result->error(),
                        time(),
                        denied: $result->denied,
                    ),
                    $results,
                ),
                new TextDelta('answer', 'answer', $text, time()),
            ],
            new StepResponse($text, [], FinishReason::Stop, $usage ?? new TextUsage(20, 5), new Meta('openai', 'test')),
        );
    }
}
