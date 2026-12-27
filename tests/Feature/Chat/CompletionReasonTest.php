<?php
declare(strict_types=1);

use Cake\Collection\Collection;
use Crustum\Ai\Ai;
use Crustum\Ai\Exception\RateLimitedException;
use Crustum\Ai\Gateway\StepResponse;
use Crustum\Ai\Gateway\StepResult;
use Crustum\Ai\PendingStep;
use Crustum\Ai\Responses\Data\FinishReason;
use Crustum\Ai\Responses\Data\Meta;
use Crustum\Ai\Responses\Data\TextUsage;
use Crustum\Ai\Responses\Data\ToolCall;
use Crustum\Ai\Responses\Data\UrlCitation;
use Crustum\Ai\Responses\StreamedAgentResponse;
use Crustum\Ai\Streaming\Event\Error;
use Crustum\Ai\Streaming\Event\StreamEnd;
use Crustum\Ai\Streaming\Event\TextDelta;
use Crustum\Ai\TestSuite\Capture\HttpCapture;
use Crustum\AiNexus\Chat\CompletionReason;
use Crustum\AiNexus\Model\Table\AiNexusMessagesTable;
use Crustum\AiNexus\Test\Fixtures\StepSequenceAgent;
use Crustum\AiNexus\Test\Fixtures\StreamSequenceAgent;
use Crustum\AiNexus\Test\Fixtures\StructuredStepSequenceAgent;
use TestApp\Ai\Agents\SupportAgent;

beforeEach(function (): void {
    Ai::manager()->resetFakeState();
    useTestAppAgents();
});

afterEach(function (): void {
    HttpCapture::reset();
    restoreShared(SupportAgent::class);
});

/**
 * Assistant message rows for completion assertions.
 *
 * @return \Crustum\AiNexus\Model\Table\AiNexusMessagesTable
 */
function completionMessages(): AiNexusMessagesTable
{
    [, $messages] = chatTables();

    return $messages;
}

it('projects the terminal reason identically at completion and reload', function (FinishReason $reason, string $agent): void {
    fakeChatAgent(SupportAgent::class);
    shareInstance(SupportAgent::class, new $agent([
        new StepResponse('Partial answer.', [], $reason, new TextUsage(10, 2), new Meta('openai', 'test')),
    ]));

    $response = sendMessage('test-app.ai.agents.support-agent', 'Explain');
    $message = chatPart($response, 'data-ai-nexus-end')['data']['turn']['message'];

    expect($message['finish_reason'] ?? null)->toBe($reason->value)
        ->and($message['status'])->toBe('completed')
        ->and($message['content'])->toBe('Partial answer.')
        ->and($message['usage']['input_tokens'])->toBe(10)
        ->and(completionMessages()->find()->where(['role' => 'error'])->count())->toBe(0);

    [, $messages] = chatTables();
    $saved = $messages->find()->where(['id' => $message['id']])->firstOrFail();

    test()->get('/ai_nexus/api/conversations/' . $saved->get('conversation_id'));
    test()->assertResponseOk();

    expect(test()->viewVariable('data')['messages'][1])->toBe($message);
})->with([FinishReason::Length, FinishReason::ContentFilter, FinishReason::Stop])
    ->with([StepSequenceAgent::class, StructuredStepSequenceAgent::class]);

it('records middleware cancellation without inventing a model step', function (bool $afterStep): void {
    $steps = $afterStep ? [new StepResponse('Before cancellation.', [], FinishReason::Continue, new TextUsage(10, 2), new Meta('openai', 'test'))] : [];

    fakeChatAgent(SupportAgent::class);
    shareInstance(SupportAgent::class, new StepSequenceAgent([...$steps, StepResult::stop()]));

    $response = sendMessage('test-app.ai.agents.support-agent', 'Explain');
    $message = chatPart($response, 'data-ai-nexus-end')['data']['turn']['message'];

    expect($message['finish_reason'] ?? null)->toBe('cancelled')
        ->and($message['status'])->toBe('completed')
        ->and(count(completionMessages()->find()->where(['id' => $message['id']])->firstOrFail()->get('steps')))->toBe($afterStep ? 1 : 0)
        ->and($message['usage']['input_tokens'])->toBe($afterStep ? 10 : 0);
})->with([false, true]);

it('reports exceptional terminal failures through one error card', function (FinishReason $reason, string $agent): void {
    fakeChatAgent(SupportAgent::class);
    shareInstance(SupportAgent::class, new $agent([
        new StepResponse('Partial answer.', [], $reason, new TextUsage(10, 2), new Meta('openai', 'test')),
    ]));

    $response = sendMessage('test-app.ai.agents.support-agent', 'Explain');

    expect(chatPart($response, 'data-ai-nexus-end')['data']['status'])->toBe('failed')
        ->and(completionMessages()->find()->where(['role' => 'error'])->count())->toBe(1)
        ->and(completionMessages()->find()->where(['role' => 'assistant'])->firstOrFail()->get('content'))->toBe('Partial answer.')
        ->and(array_count_values(chatPartTypes($response))['error'] ?? 0)->toBe(1)
        ->and(chatPartTypes($response))->not->toContain('finish');
})->with([FinishReason::Error, FinishReason::Unknown])
    ->with([StepSequenceAgent::class, StructuredStepSequenceAgent::class]);

it('uses the final step rather than an intermediate continuation', function (FinishReason $initial): void {
    fakeChatAgent(SupportAgent::class);
    shareInstance(SupportAgent::class, new StepSequenceAgent([
        new StepResponse(
            'First.',
            $initial === FinishReason::ToolCalls ? [new ToolCall('lookup', 'SearchProductsTool', ['query' => 'hoodie'])] : [],
            $initial,
            new TextUsage(10, 2),
            new Meta('openai', 'test'),
        ),
        new StepResponse('Done.', [], FinishReason::Stop, new TextUsage(20, 3), new Meta('openai', 'test')),
    ]));

    $response = sendMessage('test-app.ai.agents.support-agent', 'Explain');

    expect(chatPart($response, 'data-ai-nexus-end')['data']['turn']['message']['finish_reason'])->toBe('stop');
})->with([FinishReason::ToolCalls, FinishReason::Continue]);

it('does not guess cancellation for an empty structured middleware result', function (): void {
    fakeChatAgent(SupportAgent::class);
    shareInstance(SupportAgent::class, new StructuredStepSequenceAgent([StepResult::stop()]));

    $response = sendMessage('test-app.ai.agents.support-agent', 'Explain');
    $message = chatPart($response, 'data-ai-nexus-end')['data']['turn']['message'];

    expect($message['finish_reason'] ?? null)->toBeNull()
        ->and(completionMessages()->find()->where(['role' => 'assistant'])->firstOrFail()->get('meta'))->toHaveKey('finish_reason', null);
});

it('reads historical reasons without modifying the record', function (array $meta, array $steps, ?string $expected): void {
    fakeChatAgent(SupportAgent::class);
    shareInstance(SupportAgent::class, new StepSequenceAgent([
        new StepResponse('Old.', [], FinishReason::Stop, new TextUsage(), new Meta('openai', 'test')),
    ]));
    sendMessage('test-app.ai.agents.support-agent', 'Explain');

    [, $messages] = chatTables();
    $message = $messages->find()->where(['role' => 'assistant'])->firstOrFail();
    $message->set('meta', $meta);
    $message->set('steps', $steps);

    $messages->saveOrFail($message);

    test()->get('/ai_nexus/api/conversations/' . $message->get('conversation_id'));
    test()->assertResponseOk();

    expect(test()->viewVariable('data')['messages'][1]['finish_reason'] ?? null)->toBe($expected)
        ->and($messages->get($message->get('id'))->get('steps'))->toBe($steps)
        ->and($messages->get($message->get('id'))->get('meta'))->toBe($meta);
})->with([
    'last step' => [[], [['finish_reason' => 'length'], ['finish_reason' => 'stop']], 'stop'],
    'length' => [[], [['finish_reason' => 'length']], 'length'],
    'cancelled' => [[], [['finish_reason' => 'cancelled']], 'cancelled'],
    'unknown' => [[], [['finish_reason' => 'unknown']], 'unknown'],
    'error' => [[], [['finish_reason' => 'error']], 'error'],
    'missing' => [[], [], null],
    'invalid' => [[], [['finish_reason' => ['private' => 'secret']]], null],
    'future reason' => [[], [['finish_reason' => 'future']], null],
    'explicit null' => [['finish_reason' => null], [['finish_reason' => 'length']], null],
    'terminal event overrides step' => [['finish_reason' => 'cancelled'], [['finish_reason' => 'continue']], 'cancelled'],
]);

it('uses only the completed root stream outcome', function (): void {
    $response = new StreamedAgentResponse('root', new Collection([
        (new StreamEnd('root-end', 'length', new TextUsage(), time()))->withInvocationId('root'),
        (new StreamEnd('child-end', 'stop', new TextUsage(), time()))->withInvocationId('child'),
    ]), new Meta());

    expect(CompletionReason::forResponse($response))->toBe(FinishReason::Length);
});

it('preserves provider error details without an extra finish error', function (): void {
    fakeChatAgent(SupportAgent::class);
    shareInstance(SupportAgent::class, new StreamSequenceAgent([
        new TextDelta('text', 'answer', 'Partial.', time()),
        new Error('error', 'provider_error', 'Specific provider failure.', false, time()),
    ], new StepResponse('Partial.', [], FinishReason::Error, new TextUsage(10, 2), new Meta())));

    $response = sendMessage('test-app.ai.agents.support-agent', 'Explain');

    expect(completionMessages()->find()->where(['role' => 'error'])->firstOrFail()->get('content'))->toBe('Specific provider failure.')
        ->and(array_count_values(chatPartTypes($response))['error'] ?? 0)->toBe(1);
});

it('replaces earlier attempt reasons with the final failover outcome', function (?FinishReason $reason): void {
    fakeChatAgent(SupportAgent::class);
    shareInstance(SupportAgent::class, new class ($reason) extends StructuredStepSequenceAgent {
        /**
         * @param ?\Crustum\Ai\Responses\Data\FinishReason $reason Terminal reason to report.
         */
        public function __construct(public ?FinishReason $reason)
        {
        }

        /**
         * @return string[]
         */
        public function provider(): array
        {
            return ['openai' => 'primary', 'anthropic' => 'fallback'];
        }

        /**
         * @return array<int, mixed>
         */
        public function middleware(): array
        {
            return [function (PendingStep $step): StepResponse {
                if ($step->provider === 'openai' && $step->number > 0) {
                    throw RateLimitedException::forProvider('openai');
                }

                if ($step->provider === 'anthropic' && !$this->reason instanceof FinishReason) {
                    throw new RuntimeException('Fallback failed.');
                }

                return new StepResponse(
                    'Partial.',
                    [],
                    $step->provider === 'openai' ? FinishReason::Continue : $this->reason,
                    new TextUsage(10, 2),
                    new Meta($step->provider, $step->model),
                );
            }];
        }
    });

    $response = sendMessage('test-app.ai.agents.support-agent', 'Explain');
    $message = chatPart($response, 'data-ai-nexus-end')['data']['turn']['message'];

    expect($message['finish_reason'])->toBe($reason?->value)
        ->and($message['status'])->toBe($reason instanceof FinishReason ? 'completed' : 'failed')
        ->and(chatPart($response, 'data-ai-nexus-notice')['data']['message'])->toContain('Failed over from openai');
})->with([FinishReason::Stop, FinishReason::Length, FinishReason::ContentFilter, null]);

it('preserves content and accounting when a tool turn ends at a limit', function (): void {
    fakeChatAgent(SupportAgent::class);
    shareInstance(SupportAgent::class, new StructuredStepSequenceAgent([
        new StepResponse(
            'Searching.',
            [new ToolCall('lookup', 'SearchProductsTool', ['query' => 'hoodie'])],
            FinishReason::ToolCalls,
            new TextUsage(10, 2),
            new Meta('openai', 'test'),
        ),
        new StepResponse(
            'Partial answer.',
            [],
            FinishReason::Length,
            new TextUsage(20, 3),
            new Meta('openai', 'test', [new UrlCitation('https://example.com', 'Source')]),
            reasoning: 'Checked the results.',
        ),
    ]));

    $response = sendMessage('test-app.ai.agents.support-agent', 'Explain');
    $turn = chatPart($response, 'data-ai-nexus-end')['data']['turn'];

    expect($turn['message']['finish_reason'])->toBe('length')
        ->and($turn['message']['content'])->toContain('Searching.', 'Partial answer.')
        ->and($turn['message']['meta']['reasoning'])->toBe('Checked the results.')
        ->and($turn['message']['sources'])->toBe([['url' => 'https://example.com', 'title' => 'Source']])
        ->and($turn['message']['usage']['input_tokens'])->toBe(30)
        ->and($turn['message']['usage']['output_tokens'])->toBe(5)
        ->and($turn['tool_invocations'][0]['status'])->toBe('success');
});
