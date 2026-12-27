<?php
declare(strict_types=1);

use Cake\Collection\Collection;
use Crustum\Ai\Responses\AgentResponse;
use Crustum\Ai\Responses\Data\FinishReason;
use Crustum\Ai\Responses\Data\Meta;
use Crustum\Ai\Responses\Data\Step;
use Crustum\Ai\Responses\Data\TextUsage;
use Crustum\Ai\Responses\Data\ToolCall;
use Crustum\Ai\Responses\Data\ToolResult;
use Crustum\Ai\Utility\Uuid;
use Crustum\AiNexus\Model\Entity\AiNexusConversation;

function historyResponse(bool $completed): AgentResponse
{
    $call = new ToolCall('call', 'Search', ['query' => 'hoodie'], resultId: 'result', thoughtSignature: 'provider-signature');
    $step = new Step(
        'Searching.',
        [$call],
        $completed ? [new ToolResult('call', 'Search', ['query' => 'hoodie'], 'Found.', resultId: 'result')] : [],
        FinishReason::ToolCalls,
        new TextUsage(),
        new Meta('gemini', 'test'),
        '',
        [['type' => 'private-provider-block']],
    );
    $response = new AgentResponse('invocation', 'Searching.', new TextUsage(), new Meta('gemini', 'test'));
    $response->withSteps(new Collection([$step]));

    return $response;
}

function historyConversation(): AiNexusConversation
{
    [$conversations] = chatTables();

    $conversation = $conversations->newEntity(['agent_class' => 'A', 'title' => 'History']);
    $conversation->set('id', Uuid::v7());

    return $conversations->saveOrFail($conversation);
}

it('preserves provider tool-call fields when rebuilding generic history', function (): void {
    $conversation = historyConversation();

    $message = testConversationWriter()->storeAssistantMessage($conversation, historyResponse(true), 10);
    [, $messages] = chatTables();
    $fresh = $messages->get((string)$message->get('id'));
    $history = testMessageHistory()->for((string)$conversation->get('id'));

    expect($fresh->get('steps')[0]['replay_blocks'])->toBe([])
        ->and($history[0]->toolCalls->first()->thoughtSignature)->toBe('provider-signature')
        ->and($history[0]->toolCalls->first()->resultId)->toBe('result')
        ->and($history[1]->toolResults->first()->resultId)->toBe('result')
        ->and($history[0]->replayBlocks)->toBe([]);
});

it('retains raw provider blocks only until a paused turn receives a new prompt', function (): void {
    $conversation = historyConversation();
    $writer = testConversationWriter();

    $message = $writer->storeAssistantMessage($conversation, historyResponse(false), 10, [], 'paused');

    [, $messages] = chatTables();
    expect($messages->get((string)$message->get('id'))->get('steps')[0]['replay_blocks'])->not->toBeEmpty();

    $history = testMessageHistory()->for((string)$conversation->get('id'));

    expect($history)->toHaveCount(1)
        ->and($history[0]->content)->toBe('Searching.')
        ->and($history[0]->toolCalls)->toBeEmpty()
        ->and($history[0]->replayBlocks)->toBe([]);

    $writer->storeUserMessage($conversation, 'New request');

    expect($messages->get((string)$message->get('id'))->get('steps')[0]['replay_blocks'])->toBe([]);
});

it('pairs interrupted calls with failed placeholders while excluding error cards', function (): void {
    $conversation = historyConversation();
    $writer = testConversationWriter();

    $writer->storeAssistantMessage(
        $conversation,
        historyResponse(false),
        10,
        [['id' => 'notice', 'type' => 'notice', 'message' => 'Retrying']],
        'failed',
    );
    $writer->storeError($conversation, new RuntimeException('Private diagnostic'));

    $history = testMessageHistory()->for((string)$conversation->get('id'));

    expect($history)->toHaveCount(2)
        ->and($history[1]->toolResults->first()->failed)->toBeTrue()
        ->and($history[1]->toolResults->first()->result)->toContain('may or may not have run')
        ->and($history[1]->toolResults->first()->resultId)->toBe('result')
        ->and((string)json_encode($history))->not->toContain('Private diagnostic')
        ->not->toContain('Retrying');
});
