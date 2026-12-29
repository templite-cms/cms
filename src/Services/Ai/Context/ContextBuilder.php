<?php

namespace Templite\Cms\Services\Ai\Context;

use Templite\Cms\Models\AiChatMessage;
use Templite\Cms\Services\Ai\Runs\ToolLog;

class ContextBuilder
{
    /** Текст сообщения для модели. Пустой — сообщение в контекст не идёт. */
    public function render(AiChatMessage $m): string
    {
        $content = (string) $m->content;

        if ($m->role !== 'assistant') {
            return $content;
        }

        $meta = $m->meta ?? [];
        $log = $meta['tool_log'] ?? [];
        $parts = [];

        if ($log) {
            $parts[] = '[Действия: '.ToolLog::render($log).']';
        }

        if ($content !== '') {
            $parts[] = $content;
        } elseif ($log || ! empty($meta['error'])) {
            // Ход без ответа раньше выпадал из контекста целиком — модель не знала,
            // что уже начала работу и на чём остановилась.
            // Сообщение ошибки обычно уже кончается точкой — без rtrim вышло бы «..».
            $reason = rtrim((string) ($meta['error']['message'] ?? ''), '. ');
            $parts[] = '[Ход прерван'.($reason !== '' ? ': '.$reason : '').'. Ответ пользователю не дан.]';
        }

        return implode("\n", $parts);
    }
}
