<?php

namespace Templite\Cms\Services\Ai\Gateway;

use Illuminate\Support\Facades\Auth;
use stdClass;
use Templite\Cms\Models\AiRun;
use Templite\Cms\Models\Manager;
use Templite\Cms\Services\Ai\Connections\ConnectionError;
use Templite\Cms\Services\Ai\Connections\RunGrants;
use Templite\Cms\Services\Ai\EditorContext;
use Templite\Cms\Services\Ai\Tools\ToolRegistry;

final readonly class GatewayActions
{
    public function __construct(
        private CoffeeProfile $profile,
        private GatewayContext $context,
        private RunGrants $grants,
        private ToolRegistry $registry,
    ) {}

    /** Вызывается под блокировкой хода. AgentRunner очищает guard после каждого задания. */
    public function execute(AiRun $run, stdClass $command, array $arguments): array
    {
        $manager = $this->grants->forAction($run->id, fn (Manager $actor, AiRun $current) => $this->profile->canAccess($actor, $current, lock: true));
        $context = $run->context;

        Auth::shouldUse('manager');
        Auth::guard('manager')->setUser($manager);

        if ($command->name === GatewayCatalog::READ) {
            return $this->read($command->command_id, $context['block_id']);
        }

        return $this->propose($command->command_id, $arguments, $context['page_id']);
    }

    private function read(string $id, int $blockId): array
    {
        // Фильтр задаёт сама CMS. Модель не может запросить остальные блоки, поля и категории.
        $result = $this->registry->execute(GatewayCatalog::READ, [
            'block_id' => $blockId, 'with_fields' => false, 'with_categories' => false,
        ], null);
        $block = $result['block_types'][0] ?? null;
        if (($block['id'] ?? null) !== $blockId || ($block['slug'] ?? null) !== CoffeeProfile::SLUG) {
            throw new ConnectionError('PAGE_CHANGED');
        }

        return ['command_id' => $id, 'data' => $this->context->structure($blockId)];
    }

    private function propose(string $id, array $arguments, int $pageId): array
    {
        // Контекст открытой страницы запрещает AddBlockTool перейти к записи.
        $editor = new EditorContext(kind: 'page', pageId: $pageId);
        $result = $this->registry->execute(GatewayCatalog::PROPOSE, $arguments, $editor);
        $op = $result['editor_op'] ?? null;
        if (($result['status'] ?? null) !== 'proposed_to_editor' || ($op['op'] ?? null) !== 'add_block'
            || ($op['payload']['block_id'] ?? null) !== $arguments['block_id']
            || ($op['payload']['data'] ?? null) !== $arguments['data']) {
            throw new ConnectionError('UNSAFE_OUTPUT');
        }

        // editor_op в браузере меняет форму сразу. Для Templite AI сохраняем только предложение.
        return [
            'status' => 'proposed_to_editor', 'command_id' => $id, 'name' => GatewayCatalog::PROPOSE,
            'page_id' => $pageId, 'block_id' => $arguments['block_id'], 'data' => $arguments['data'],
        ];
    }
}
