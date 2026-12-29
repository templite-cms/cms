<?php

namespace Templite\Cms\Services\Ai\Gateway;

use Templite\Cms\Models\AiRun;
use Templite\Cms\Services\Ai\Connections\ConnectionError;
use Templite\Cms\Services\Ai\Runs\EventSink;

/** The two optional steps cannot execute CMS tools. Only the selected design reaches the editor. */
final readonly class DesignCheck
{
    public function __construct(private GatewayRun $gateway) {}

    public function inspect(AiRun $run, EventSink $sink, array $task, array $call, int $step): array
    {
        if (! config('templite-ai.design_review')) {
            return [$call, ''];
        }
        $review = [
            'role' => 'tool', 'command_id' => $call['id'], 'name' => AssistantCatalog::DESIGN,
            'arguments' => $call['function']['arguments'], 'text' => 'design_review',
        ];
        // Optional review never sends a draft that fails the site's outbound policy.
        try {
            app(GatewayContext::class)->check($review);
        } catch (ConnectionError $e) {
            if (in_array($e->reason, ['PERSONAL_DATA_DETECTED', 'PAYLOAD_TOO_LARGE'], true)) {
                $summary = $e->reason === 'PAYLOAD_TOO_LARGE'
                    ? 'Макет слишком большой для проверки по снимкам. Оставил его в CMS.'
                    : 'Проверка данных не разрешила отправить макет на проверку по снимкам. Оставил его в CMS.';
                $sink->emit('tool_result', ['name' => 'design_review', 'summary' => $summary]);

                return [$call, $summary];
            }
            throw $e;
        }
        $summary = 'Не удалось проверить макет на двух экранах.';
        $selected = $call;
        $sink->emit('tool_call', ['name' => 'design_review', 'args' => []]);
        try {
            $result = $this->gateway->chat($run, $sink, [$task], [$review], $step, false, internal: true);
            $feedback = trim($result->text);
            if ($feedback !== '') {
                $summary = 'Проверил макет на компьютере и телефоне.';
                if (preg_match('/\AFIX\b/iu', $feedback)) {
                    $review['text'] = 'design_refine: '.mb_substr($feedback, 0, 600);
                    $result = $this->gateway->chat($run, $sink, [$task], [$review], $step + 1, false, internal: true);
                    if (count($result->toolCalls) === 1 && $this->sameTarget($call, $result->toolCalls[0])) {
                        $selected = $result->toolCalls[0];
                        $summary = 'Доработал макет по снимкам для компьютера и телефона.';
                    } else {
                        $summary = 'Проверил макет, сохранил исходный вариант.';
                    }
                }
            }
        } catch (ConnectionError $e) {
            if (! in_array($e->reason, ['DESIGN_RENDER_UNAVAILABLE', 'PROVIDER_FAILED', 'RATE_LIMITED',
                'BUDGET_EXCEEDED', 'PAYLOAD_TOO_LARGE', 'INVALID_TOOL_ARGUMENTS', 'INVALID_MODEL_RESPONSE'], true)) {
                throw $e;
            }
            $summary = 'Дополнительная проверка не завершена. Использовал исходный вариант.';
        }
        $sink->emit('tool_result', ['name' => 'design_review', 'summary' => $summary]);
        $sink->emit('step_end', ['has_tools' => true]);

        return [$selected, $summary];
    }

    private function sameTarget(array $first, array $next): bool
    {
        if ($next['function']['name'] !== AssistantCatalog::DESIGN) {
            return false;
        }
        $before = json_decode($first['function']['arguments'], true, flags: JSON_THROW_ON_ERROR);
        $after = json_decode($next['function']['arguments'], true, flags: JSON_THROW_ON_ERROR);

        return $before['page_block_id'] === $after['page_block_id']
            && ($before['photo'] ?? null) === ($after['photo'] ?? null)
            && ! array_diff_key($before['fields'], $after['fields']);
    }
}
