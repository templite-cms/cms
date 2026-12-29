<?php

namespace Templite\Cms\Services\Ai\Gateway;

use LengthException;
use Templite\Cms\Services\Ai\Connections\ConnectionError;
use Throwable;

/** Единственный способ собрать отправляемый контекст cms-1. Снимок редактора сюда не входит. */
final readonly class GatewayContext
{
    public function __construct(private ContentFilter $filter) {}

    public function preview(array $context): array
    {
        $messages = $this->messages($context, [
            'command_id' => 'cmd_'.str_repeat('a', 56),
            'data' => $this->structure($context['block_id']),
        ]);

        return [
            'message' => $messages[0]['text'],
            'page_id' => $context['page_id'],
            'block' => $messages[2]['data']['block_types'][0],
            'tools' => $context['tools'],
            'characters' => mb_strlen(json_encode($messages, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
        ];
    }

    public function structure(int $blockId): array
    {
        return ['block_types' => [['id' => $blockId, 'slug' => CoffeeProfile::SLUG]]];
    }

    public function body(string $runId, array $context, ?array $reading): array
    {
        $messages = $this->messages($context, $reading);
        $stepId = $reading === null ? 's1' : 's2';
        $body = [
            'request_id' => hash('sha256', $runId.'/'.$stepId), 'step_id' => $stepId,
            'catalog_version' => $context['catalog_version'], 'profile' => $context['profile'], 'kind' => 'chat',
            'editor' => ['page_id' => $context['page_id']], 'tools' => $context['tools'],
            'messages' => $messages,
        ];
        $this->check(array_diff_key($body, ['request_id' => true]));

        return $body;
    }

    private function messages(array $context, ?array $reading): array
    {
        CoffeeProfile::checkContract($context);
        if ($reading !== null) {
            $this->check($reading);
            if (count($reading) !== 2 || ! is_string($reading['command_id'] ?? null)
                || ! preg_match('/\Acmd_[a-f0-9]{56}\z/', $reading['command_id'])
                || ($reading['data'] ?? null) !== $this->structure($context['block_id'])) {
                throw new ConnectionError('UNSAFE_INPUT');
            }
        }

        $messages = CoffeeProfile::messages($reading['command_id'] ?? null, $reading['data'] ?? null);
        $this->check([$context['page_id'], $context['tools'], $messages]);

        return $messages;
    }

    public function check(mixed $value, bool $output = false): void
    {
        if (config('templite-ai.filter_policy') !== ContentFilter::VERSION) {
            throw new ConnectionError('SERVICE_UNAVAILABLE');
        }
        try {
            $rule = $this->filter->inspect($value);
        } catch (LengthException) {
            throw new ConnectionError($output ? 'UNSAFE_OUTPUT' : 'PAYLOAD_TOO_LARGE');
        } catch (Throwable) {
            throw new ConnectionError('SERVICE_UNAVAILABLE');
        }
        if ($rule !== null) {
            throw new ConnectionError(match (true) {
                $output => 'UNSAFE_OUTPUT',
                str_starts_with($rule, 'PII_') => 'PERSONAL_DATA_DETECTED',
                $rule === 'SECRET_KEY' => 'SECRET_DETECTED',
                default => 'UNSAFE_INPUT',
            });
        }
    }
}
