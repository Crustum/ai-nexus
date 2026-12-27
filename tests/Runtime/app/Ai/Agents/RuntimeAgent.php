<?php
declare(strict_types=1);

namespace App\Ai\Agents;

use App\Ai\Tools\RuntimeTool;
use Crustum\Ai\Attributes\MaxSteps;
use Crustum\Ai\Attributes\Model;
use Crustum\Ai\Attributes\Provider;
use Crustum\Ai\Contracts\Agent;
use Crustum\Ai\Contracts\Conversational;
use Crustum\Ai\Contracts\HasMiddleware;
use Crustum\Ai\Contracts\HasTools;
use Crustum\Ai\Gateway\StepResponse;
use Crustum\Ai\Gateway\StepResult;
use Crustum\Ai\Messages\MessageRole;
use Crustum\Ai\Messages\ToolResultMessage;
use Crustum\Ai\PendingStep;
use Crustum\Ai\Responses\Data\FinishReason;
use Crustum\Ai\Responses\Data\Meta;
use Crustum\Ai\Responses\Data\TextUsage;
use Crustum\Ai\Responses\Data\ToolCall;
use Crustum\Ai\Responses\Data\UrlCitation;
use Crustum\Ai\Streaming\Event\Citation;
use Crustum\Ai\Streaming\Event\TextDelta;
use Crustum\Ai\Streaming\Event\ToolCall as ToolCallEvent;
use Crustum\Ai\Trait\PromptableTrait;
use Generator;
use RuntimeException;
use Stringable;

/**
 * Deterministic runtime qualification agent.
 *
 * Supplies public step responses through middleware and never reaches a
 * provider, so no credentials are needed. The actual tool and approval loops
 * execute: the tool waits two seconds, the answer sends one chunk, waits one
 * second, then sends its final chunk. Unique markers distinguish requests.
 */
#[MaxSteps(4)]
#[Provider('openai')]
#[Model('runtime-fixture')]
class RuntimeAgent implements Agent, Conversational, HasMiddleware, HasTools
{
    use PromptableTrait;

    /**
     * Describe the agent behavior.
     *
     * @return \Stringable Agent instructions.
     */
    public function instructions(): Stringable|string
    {
        return 'Deterministic runtime qualification. No provider requests.';
    }

    /**
     * List the conversation history seed messages.
     *
     * @return iterable<int, \Crustum\Ai\Messages\Message>
     */
    public function messages(): iterable
    {
        return [];
    }

    /**
     * Tools exposed to the model.
     *
     * @return iterable<int, \Crustum\Ai\Contracts\Tool>
     */
    public function tools(): iterable
    {
        return [(new RuntimeTool())->withoutApproval()];
    }

    /**
     * Middleware replaying the deterministic qualification script.
     *
     * @return array<int, mixed>
     */
    public function middleware(): array
    {
        return [function (PendingStep $step): StepResult {
            return new StepResult($this->events($step));
        }];
    }

    /**
     * Yield the scripted events for the current step.
     *
     * @param \Crustum\Ai\PendingStep $step Current step.
     * @return \Generator<int, \Crustum\Ai\Streaming\Event\StreamEvent, mixed, \Crustum\Ai\Gateway\StepResponse>
     */
    private function events(PendingStep $step): Generator
    {
        $users = array_values(array_filter(
            $step->messages,
            static fn($message): bool => $message->role === MessageRole::User,
        ));
        $marker = end($users)->content;
        $done = false;

        foreach ($step->messages as $message) {
            if ($message instanceof ToolResultMessage) {
                foreach ($message->toolResults as $result) {
                    if (($result->arguments['marker'] ?? null) === $marker) {
                        $done = true;
                    }
                }
            }
        }

        if (!$done && !str_starts_with((string)$marker, 'recall')) {
            $call = new ToolCall('call-' . substr(hash('sha256', (string)$marker), 0, 16), 'RuntimeTool', ['marker' => $marker]);
            yield (new ToolCallEvent('call-event', $call, time()))->withInvocationId((string)$step->invocationId);

            return new StepResponse('', [$call], FinishReason::ToolCalls, new TextUsage(10, 2), new Meta('openai', $step->model));
        }

        $text = 'answer:' . $marker . ';users=' . count($users);
        yield (new TextDelta('text-1', 'answer', $text, time()))->withInvocationId((string)$step->invocationId);
        usleep(1000000);

        if (str_starts_with((string)$marker, 'fail')) {
            throw new RuntimeException('fixture failure:' . $marker);
        }

        yield (new TextDelta('text-2', 'answer', ';done', time()))->withInvocationId((string)$step->invocationId);
        $citation = new UrlCitation('https://example.com/runtime', 'Runtime source');
        yield (new Citation('citation', 'answer', $citation, time()))->withInvocationId((string)$step->invocationId);

        return new StepResponse($text . ';done', [], FinishReason::Stop, new TextUsage(15, 5), new Meta('openai', $step->model));
    }
}
