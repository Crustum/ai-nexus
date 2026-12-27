<?php
declare(strict_types=1);

use Aws\BedrockRuntime\BedrockRuntimeClient;
use Crustum\Ai\Ai;
use Crustum\Ai\Contracts\Agent;
use Crustum\Ai\Contracts\HasProviderOptions;
use Crustum\Ai\Contracts\HasSkills;
use Crustum\Ai\Enums\Lab;
use Crustum\Ai\Skills\Skill;
use Crustum\Ai\Tools\AgentTool;
use Crustum\Ai\Tools\LoadSkill;
use Crustum\Ai\Trait\PromptableTrait;
use Crustum\AiNexus\Discovery\AgentMetadata;
use Crustum\AiNexus\Discovery\DiscoveredAgent;
use Crustum\AiNexus\Discovery\GenerationOptions;
use Crustum\AiNexus\Discovery\InstantiationDiagnostic;
use Crustum\AiNexus\Discovery\ToolClassifier;
use Crustum\AiNexus\Discovery\ToolDetail;
use League\Container\Container;
use League\Container\ReflectionContainer;
use TestApp\Ai\Agents\SupportAgent;
use TestApp\Ai\Agents\WeatherAgent;

beforeEach(function (): void {
    Ai::manager()->resetFakeState();
    useTestAppAgents();
});

function sdk21AgentShown(string $slug): array
{
    test()->get("/ai_nexus/api/agents/{$slug}");
    test()->assertResponseOk();

    return test()->viewVariable('data');
}

function sdk21MetadataFor(string $class, array $instances = []): DiscoveredAgent
{
    $container = new Container();
    $container->delegate(new ReflectionContainer());

    foreach ($instances as $overrideClass => $override) {
        $container->add($overrideClass, static fn() => $override);
    }

    return (new AgentMetadata(
        new ToolClassifier(),
        new InstantiationDiagnostic($container),
        $container,
    ))->for($class);
}

it('discovers the injected tool for an agent with only skills', function (): void {
    $agent = new class implements Agent, HasSkills {
        use PromptableTrait;

        /**
         * @return string
         */
        public function instructions(): string
        {
            return 'Use the catalog skill.';
        }

        /**
         * @return iterable
         */
        public function skills(): iterable
        {
            return [new Skill('catalog', 'Catalog guidance', 'Search before answering.')];
        }
    };

    shareInstance(SupportAgent::class, $agent);

    try {
        $shown = sdk21AgentShown('test-app.ai.agents.support-agent');

        expect($shown['tools'][0]['name'])->toBe('LoadSkill')
            ->and($shown['tools'][0]['parameters'][0]['name'])->toBe('name')
            ->and((new ToolClassifier())->classify($agent))->toBe([['name' => 'LoadSkill', 'type' => 'tool']])
            ->and((new ToolDetail())->all($agent)[0]['description'])->toContain('catalog: Catalog guidance');
    } finally {
        restoreShared(SupportAgent::class);
    }
});

it('merges declared skills with an explicit LoadSkill without duplicates', function (): void {
    $agent = new class extends SupportAgent implements HasSkills {
        /**
         * @return iterable
         */
        public function skills(): iterable
        {
            return [new Skill('catalog', 'Catalog guidance', 'Search first.')];
        }

        /**
         * @return iterable
         */
        public function tools(): iterable
        {
            return [new LoadSkill([new Skill('returns', 'Returns guidance', 'Thirty days.')])];
        }
    };

    $details = (new ToolDetail())->all($agent);

    expect((new ToolClassifier())->classify($agent))->toBe([['name' => 'LoadSkill', 'type' => 'tool']])
        ->and($details)->toHaveCount(1)
        ->and($details[0]['description'])->toContain('catalog: Catalog guidance', 'returns: Returns guidance');
});

it('does not invent a skill loader when the agent declares no skills', function (): void {
    $agent = new class extends SupportAgent implements HasSkills {
        /**
         * @return iterable
         */
        public function skills(): iterable
        {
            return [];
        }
    };

    expect(array_column((new ToolClassifier())->classify($agent), 'name'))->toBe(['SearchProductsTool']);
});

it('classifies an SDK wrapped subagent consistently with a raw agent', function (): void {
    $agent = new class extends SupportAgent {
        /**
         * @return iterable
         */
        public function tools(): iterable
        {
            return [new AgentTool(new WeatherAgent())];
        }
    };

    expect((new ToolClassifier())->classify($agent))->toBe([['name' => 'WeatherAgent', 'type' => 'agent']])
        ->and((new ToolDetail())->all($agent)[0]['agent_slug'])->toBe('test-app.ai.agents.weather-agent');
});

it('displays the primary provider model pair from a failover map', function (): void {
    shareInstance(SupportAgent::class, new class extends SupportAgent {
        /**
         * @return array<string, string>
         */
        public function provider(): array
        {
            return ['anthropic' => 'primary-model', 'openai' => 'fallback-model'];
        }

        /**
         * @return string
         */
        public function model(): string
        {
            return 'ignored-for-provider-map';
        }
    });

    try {
        $shown = sdk21AgentShown('test-app.ai.agents.support-agent');

        expect($shown['provider'])->toBe('anthropic')
            ->and($shown['model'])->toBe('primary-model')
            ->and($shown['models'][0]['id'])->toBe('primary-model');
    } finally {
        restoreShared(SupportAgent::class);
    }
});

it('uses provider defaults for a failover list instead of the model method', function (): void {
    $override = new class extends SupportAgent {
        /**
         * @return array<int, \Crustum\Ai\Enums\Lab>
         */
        public function provider(): array
        {
            return [Lab::Anthropic, Lab::OpenAI];
        }

        /**
         * @return string
         */
        public function model(): string
        {
            return 'ignored-for-provider-list';
        }
    };

    $agent = sdk21MetadataFor(SupportAgent::class, [SupportAgent::class => $override]);

    expect($agent->provider)->toBe('anthropic')
        ->and($agent->model)->toBeNull();
});

it('resolves provider options with the SDK enum semantics', function (): void {
    $agent = new class extends SupportAgent implements HasProviderOptions {
        /**
         * @param \Crustum\Ai\Enums\Lab|string $provider Provider name.
         * @return array<string, mixed>
         */
        public function providerOptions(Lab|string $provider): array
        {
            return ['matched' => $provider === Lab::Anthropic];
        }
    };

    expect((new GenerationOptions())->providerOptions($agent, 'anthropic'))->toBe(['matched' => true]);
});

it('preserves custom provider names in provider options', function (): void {
    $agent = new class extends SupportAgent implements HasProviderOptions {
        /**
         * @param \Crustum\Ai\Enums\Lab|string $provider Provider name.
         * @return array<string, mixed>
         */
        public function providerOptions(Lab|string $provider): array
        {
            return ['matched' => $provider === 'internal-gateway'];
        }
    };

    expect((new GenerationOptions())->providerOptions($agent, 'internal-gateway'))->toBe(['matched' => true]);
});

it('keeps Bedrock discovery available without the optional AWS SDK', function (): void {
    shareInstance(SupportAgent::class, new class extends SupportAgent {
        /**
         * @return string
         */
        public function provider(): string
        {
            return 'bedrock';
        }

        /**
         * @return string
         */
        public function model(): string
        {
            return 'anthropic.claude-test';
        }
    });

    try {
        $shown = sdk21AgentShown('test-app.ai.agents.support-agent');

        expect($shown['available'])->toBeTrue()
            ->and($shown['models'][0]['id'])->toBe('anthropic.claude-test')
            ->and(class_exists(BedrockRuntimeClient::class))->toBeFalse();

        $response = sendMessage('test-app.ai.agents.support-agent', 'Hello');

        expect(chatPart($response, 'error')['errorText'])->toContain('composer require aws/aws-sdk-php');
    } finally {
        restoreShared(SupportAgent::class);
    }
});
