<?php
declare(strict_types=1);

namespace Crustum\AiNexus\Model\Entity;

use Cake\ORM\Entity;

/**
 * A single message row inside a dashboard conversation.
 *
 * @property string $id
 * @property string $conversation_id
 * @property string $role
 * @property string|null $content
 * @property array<int, mixed> $attachments
 * @property array<int, mixed>|null $steps
 * @property ?array<int, mixed> $step_observations
 * @property array<int, mixed>|null $parts
 * @property string|null $approval_state
 * @property array<string, mixed>|null $approval
 * @property string|null $status
 * @property array<string, mixed> $usage
 * @property array<string, mixed> $meta
 * @property array<string, mixed> $metadata
 * @property int|null $input_tokens
 * @property int|null $output_tokens
 * @property int|null $duration_ms
 * @property \Cake\I18n\DateTime|null $created_at
 */
class AiNexusMessage extends Entity
{
    /**
     * Mass-assignable fields, with the primary key guarded.
     *
     * @var array<string, bool>
     */
    protected array $_accessible = [
        'id' => false,
        'conversation_id' => true,
        'role' => true,
        'content' => true,
        'attachments' => true,
        'steps' => true,
        'step_observations' => true,
        'parts' => true,
        'approval_state' => true,
        'approval' => true,
        'status' => true,
        'usage' => true,
        'meta' => true,
        'metadata' => true,
        'input_tokens' => true,
        'output_tokens' => true,
        'duration_ms' => true,
        'created_at' => true,
    ];
}
