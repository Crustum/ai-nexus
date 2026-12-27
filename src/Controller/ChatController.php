<?php
declare(strict_types=1);

namespace Crustum\AiNexus\Controller;

use Cake\Http\Exception\NotFoundException;
use Cake\Http\Response;
use Cake\Validation\Validator;
use Crustum\AiNexus\AiNexus;
use Crustum\AiNexus\Chat\AttachmentStore;
use Crustum\AiNexus\Chat\StreamEmitter;
use Crustum\AiNexus\Chat\ToolApprovals;
use Crustum\AiNexus\Discovery\DiscoveredAgent;
use Crustum\AiNexus\Http\ChatStreamResponse;
use Psr\Http\Message\UploadedFileInterface;

/**
 * Chat playground: send a message and stream the answer back.
 */
class ChatController extends AiNexusController
{
    /**
     * Send a message to an agent and stream the answer back.
     *
     * Uploads are moved to the disk before the stream opens: once the response
     * is being sent there is no way to report a storage failure other than as
     * an error part. The turn itself runs when the stream is read, after the
     * streaming headers are on the wire — the invoker never lets an exception
     * escape, so a failure arrives as an error part, not a status code.
     *
     * @param string $agent Agent slug.
     * @return \Cake\Http\Response
     */
    public function send(string $agent): Response
    {
        $data = $this->request->getData();

        $errors = $this->validator()->validate($data);

        if ($errors !== []) {
            return $this->invalid($errors);
        }

        $uploads = $this->uploads($data['attachments'] ?? null);

        if ($uploads === null) {
            return $this->invalid(['attachments' => ['Attachments must be uploaded files.']]);
        }

        $discovered = $this->discovery()->find($agent);

        if (!$discovered instanceof DiscoveredAgent) {
            throw new NotFoundException('Agent not found.');
        }

        $store = new AttachmentStore();
        $attachments = $store->store($uploads);
        $invoker = $this->invoker();
        $message = (string)$data['message'];
        $conversationId = isset($data['conversation_id']) && $data['conversation_id'] !== ''
            ? (string)$data['conversation_id']
            : null;
        $model = isset($data['model']) && $data['model'] !== '' ? (string)$data['model'] : null;

        [$conversations, $messages] = $this->tables();
        (new ToolApprovals($conversations, $messages))->assertCanSend($conversationId);

        return new ChatStreamResponse(
            function (StreamEmitter $emitter) use ($invoker, $discovered, $message, $conversationId, $attachments, $model): void {
                ignore_user_abort(true);

                $invoker->handle($discovered, $message, $conversationId, $emitter, $attachments, $model);
            },
            AiNexus::runsUnderWorker(),
        );
    }

    /**
     * Resolve pending tool approvals and stream the resumed turn.
     *
     * @param string $agent Agent slug.
     * @param string $message Paused assistant message id.
     * @return \Cake\Http\Response
     */
    public function approve(string $agent, string $message): Response
    {
        $data = $this->request->getData();
        $errors = $this->approveValidator()->validate($data);

        if ($errors !== []) {
            return $this->invalid($errors);
        }

        $decisions = is_array($data['decisions'] ?? null) ? $data['decisions'] : [];

        foreach ($decisions as $decision) {
            if ($decision !== 'approve' && $decision !== 'deny') {
                return $this->invalid(['decisions' => ['Provide one decision for every pending tool call.']]);
            }
        }

        $discovered = $this->discovery()->find($agent);

        if (!$discovered instanceof DiscoveredAgent) {
            throw new NotFoundException('Agent not found.');
        }

        [$conversations, $messages] = $this->tables();
        $paused = (new ToolApprovals($conversations, $messages))->claim(
            $message,
            $discovered->class,
            (string)$data['revision'],
            $decisions,
        );

        return new ChatStreamResponse(
            function (StreamEmitter $emitter) use ($discovered, $paused): void {
                ignore_user_abort(true);

                $this->invoker()->handle($discovered, '', (string)$paused->get('conversation_id'), $emitter, [], null, $paused);
            },
            AiNexus::runsUnderWorker(),
        );
    }

    /**
     * Approval submission rules.
     *
     * @return \Cake\Validation\Validator
     */
    protected function approveValidator(): Validator
    {
        $validator = new Validator();
        $validator
            ->requirePresence('revision')
            ->scalar('revision')
            ->notEmptyString('revision')
            ->uuid('revision')
            ->requirePresence('decisions')
            ->add('decisions', 'isArray', ['rule' => is_array(...)])
            ->notEmptyArray('decisions');

        return $validator;
    }

    /**
     * Send payload rules.
     *
     * The model override stays deliberately unconstrained: trying a model the
     * dashboard never heard of should surface the provider's rejection rather
     * than a guess made here.
     *
     * @return \Cake\Validation\Validator
     */
    protected function validator(): Validator
    {
        $validator = new Validator();
        $validator
            ->requirePresence('message')
            ->scalar('message')
            ->notEmptyString('message')
            ->allowEmptyString('conversation_id')
            ->allowEmptyString('model');

        return $validator;
    }

    /**
     * Uploaded files from the send payload, or null when it is malformed.
     *
     * No MIME allowlist: an unsupported type should reach the provider and come
     * back as an error card, exactly as it would in production.
     *
     * @param mixed $attachments Raw attachments value.
     * @return array<int, \Psr\Http\Message\UploadedFileInterface>|null
     */
    protected function uploads(mixed $attachments): ?array
    {
        if ($attachments === null) {
            return [];
        }

        if (!is_array($attachments)) {
            return null;
        }

        $uploads = [];

        foreach ($attachments as $upload) {
            if (
                !$upload instanceof UploadedFileInterface
                || $upload->getError() !== UPLOAD_ERR_OK
            ) {
                return null;
            }

            $uploads[] = $upload;
        }

        return $uploads;
    }
}
