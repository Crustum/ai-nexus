<?php
declare(strict_types=1);

namespace Crustum\AiNexus\Test\Fixtures;

use Crustum\Ai\Attributes\CacheInstructions;
use Crustum\Ai\Attributes\CacheToolDefinitions;
use Crustum\Ai\Attributes\MaxSteps;
use Crustum\Ai\Contracts\HasMiddleware;
use Crustum\Ai\Contracts\HasSkills;
use Crustum\Ai\Skills\Skill;
use Crustum\Ai\Support\ToolChoice;
use TestApp\Ai\Agents\SupportAgent;
use TestApp\Ai\Middleware\PiiRedactor;

/**
 * Agent fixture with cache attributes, skills, and middleware.
 */
#[CacheInstructions('1h')]
#[CacheToolDefinitions('1h')]
#[MaxSteps(3)]
#[ToolChoice(ToolChoice::REQUIRED)]
class CachedSkillAgent extends SupportAgent implements HasMiddleware, HasSkills
{
    /**
     * Middleware applied to each step.
     *
     * @var array<int, mixed>
     */
    public array $stepMiddleware = [PiiRedactor::class];

    /**
     * Skills exposed by the agent.
     *
     * @return iterable
     */
    public function skills(): iterable
    {
        return [new Skill('catalog', 'Catalog search guidance', 'Check availability before answering.')];
    }

    /**
     * Middleware wrapping each step.
     *
     * @return array<int, mixed>
     */
    public function middleware(): array
    {
        return $this->stepMiddleware;
    }
}
