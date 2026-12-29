<?php

namespace Templite\Cms\Services\Ai\Gateway;

use stdClass;
use Templite\Cms\Models\AiRun;
use Templite\Cms\Models\CmsConfig;
use Templite\Cms\Models\Manager;
use Templite\Cms\Models\Page;
use Templite\Cms\Models\PageBlock;
use Templite\Cms\Services\Ai\Changes\CodeSource;
use Templite\Cms\Services\Ai\Changes\PageBlockDesign;
use Templite\Cms\Services\Ai\Changes\SharedChanges;
use Templite\Cms\Services\Ai\Connections\AccountApi;
use Templite\Cms\Services\Ai\Connections\ConnectionError;
use Templite\Cms\Services\Ai\Context\ContextBuilder;
use Templite\Cms\Services\Ai\Tools\ToolCatalog;
use Templite\Cms\Services\Ai\Tools\ToolRegistry;

final readonly class AssistantProfile
{
    /** Versioned extracts for the managed chat. No live examples, credentials, or MCP-only instructions. */
    private const GUIDES = [
        'get_block_guide' => [
            'fields' => 'Схема типа через list_block_types с with_fields. Текст — text или textfield, ссылка — link, картинка — img, повторитель — array. Создай родителя, затем дочерние поля по parent_id. Значение повторителя — список объектов по ключам.',
            'content' => 'Для готового типа начальные данные берутся из локального пресета is_default. Глобальный пресет связывает экземпляры. При обновлении передавай все поля блока.',
            'layout' => 'В редакторе design_page_block принимает статический HTML с {{title}}, CSS и поля. В коде типа значения доступны через $fields. Ограничивай стили корневым классом блока.',
        ],
        'get_template_guide' => [
            'body' => 'Шаблон задаёт общую структуру страницы. В propose_template_code передавай содержимое body с @yield("blocks"). Каркас и ресурсы добавляет CMS.',
            'fields' => 'Схему расширяет add_template_field. Для чтения значений страницы вызови get_page с with_template_data и with_blocks=false. Шаблон может использоваться на многих страницах.',
        ],
        'get_component_guide' => [
            'usage' => 'Найди компонент в list_components. Для создания передай name, slug и template через propose_component_code. Для существующего передай target_id и только изменяемые файлы целиком. Стили и сценарии включаются при использовании компонента.',
        ],
        'get_settings_guide' => [
            'values' => 'Сначала получи ключи через list_global_fields. get_global_value читает отдельное значение. В set_global_values передавай только изменяемые ключи. Для повторителя предварительно прочти все его строки и передай полный список. Изменения общие для сайта.',
        ],
        'get_media_guide' => [
            'files' => 'Для img и file нужен числовой ID из list_media или вложения. Папки доступны в list_media_folders. Для изменения alt, title и папки используй update_media_file. В оформлении доступно только одобренное изображение media:ID.',
        ],
        'get_assets_guide' => [
            'libraries' => 'Стили и сценарии собираются для страницы. Проверь active и версию в list_libraries. attach_library привязывает уже установленную библиотеку к block или template. Для снятия привязки укажи action=detach. Поиск cdnjs не устанавливает библиотеку.',
        ],
        'get_action_guide' => [
            'contract' => 'Класс PHP implements \Templite\Cms\Contracts\BlockActionInterface. Четыре публичных метода params(): array, returns(): array, handle(array $params, \Templite\Cms\Contracts\ActionContext $context): array, csrfEnabled(): bool. Верни true для CSRF. Один именованный класс с уникальным именем, передавай тело файла без открывающего тега. test_action запускается на тестовых данных без сети.',
            'actions' => 'Серверные действия получают params и возвращают данные для блока. Найди готовое в list_actions. Привязка attach_action относится к типу блока. Параметры одного экземпляра меняет set_action_params. Для динамического результата отключи кэш HTML.',
        ],
    ];

    public function __construct(
        private ToolRegistry $registry,
        private ContextBuilder $history,
        private GatewayContext $gateway,
    ) {}

    public function context(Manager $manager, array $editor): array
    {
        if (! $manager->is_active || ! $manager->hasPermission('ai.use')
            || ! filter_var(CmsConfig::where('key', 'ai.enabled')->value('value'), FILTER_VALIDATE_BOOLEAN)) {
            throw new ConnectionError('ACCESS_DENIED');
        }
        foreach ($editor as $field => $id) {
            $permission = match ($field) {
                'page_id' => 'pages.view', 'block_id' => 'blocks.view',
                'template_id' => 'templates.view', 'action_id' => 'actions.view',
                default => throw new ConnectionError('ACCESS_DENIED'),
            };
            if (! $manager->hasPermission($permission)) {
                throw new ConnectionError('ACCESS_DENIED');
            }
        }

        $tools = [];
        $policy = config('templite-ai.assistant_tools', []);
        foreach (AssistantCatalog::TOOLS as $name => [$permission]) {
            if (! in_array($name, $policy, true) || ! $manager->hasPermission($permission)) {
                continue;
            }
            if ($name === 'generate_image') {
                if ($manager->hasPermission('media.view')) {
                    $tools[] = $name;
                }
                continue;
            }
            if (str_starts_with($name, 'get_') && str_ends_with($name, '_code') && ! config('templite-ai.send_code')) {
                continue;
            }
            if (in_array($name, [...AssistantCatalog::PREVIEW, 'create_action', 'update_action_code', 'test_action', 'upload_media_from_url', 'add_cdn_library'], true)
                && ! config('templite-ai.isolation')) {
                continue;
            }
            if (in_array($name, [...AssistantCatalog::PREVIEW, 'test_action'], true)) {
                if ($manager->hasPermission(str_replace('.code', '.view', $permission)) && $this->registry->allows($name, ToolCatalog::CHANNEL_ASSISTANT)) {
                    $tools[] = $name;
                }

                continue;
            }
            if ($name === 'list_block_versions') {
                if ($manager->hasPermission('blocks.view')) {
                    $tools[] = $name;
                }

                continue;
            }
            if ($name === 'restore_block_code_version' && (! $manager->hasPermission('blocks.edit') || ! in_array('propose_block_code', $policy, true))) {
                continue;
            }
            if ($name === AssistantCatalog::GROUP) {
                $tools[] = $name;

                continue;
            }
            if ($name === 'set_action_params' && ! $manager->hasPermission('actions.view')) {
                continue;
            }
            if (in_array($name, AssistantCatalog::REVIEW, true) && ! app(SharedChanges::class)->allowed($manager, $name)) {
                continue;
            }
            if ($name === AssistantCatalog::REMOVE || in_array($name, AssistantCatalog::EDITOR, true)) {
                if (isset($editor['page_id'])) {
                    $tools[] = $name;
                }

                continue;
            }
            if ($name === AssistantCatalog::PHOTOS) {
                if (isset($editor['page_id']) && PageBlockDesign::allowed($manager) && array_filter(config('templite-ai.photos', []))) {
                    $tools[] = $name;
                }

                continue;
            }
            if ($name === AssistantCatalog::DESIGN) {
                if (isset($editor['page_id']) && PageBlockDesign::allowed($manager)) {
                    $tools[] = $name;
                }

                continue;
            }
            if ($name === 'propose_block_code' && isset($editor['page_id'])) {
                continue;
            }
            $kind = AssistantCatalog::PROPOSALS[$name] ?? null;
            if ($kind !== null) {
                if ($manager->hasPermission($kind.'s.view')
                    && ($manager->hasPermission($kind.'s.create') || $manager->hasPermission($kind.'s.edit'))) {
                    $tools[] = $name;
                }
            } elseif ($this->registry->allows($name, ToolCatalog::CHANNEL_ASSISTANT)
                && (! str_ends_with($name, '_code') || $manager->hasPermission(str_replace('.code', '.view', $permission)))) {
                $tools[] = $name;
            }
        }

        return [
            'installation' => AccountApi::installation(), 'profile' => 'assistant',
            'catalog_version' => 'cms-2', 'tools' => $tools, 'editor' => $editor,
        ];
    }

    public function canAccess(Manager $manager, AiRun $run): bool
    {
        $current = $this->context($manager, $run->context['editor'] ?? []);
        foreach ($current as $key => $value) {
            if (($run->context[$key] ?? null) !== $value) {
                return false;
            }
        }

        return true;
    }

    /** Только завершённые пары из этого диалога и подключения. Очередь и архив ключей остаются локальными. */
    public function history(AiRun $run): array
    {
        $current = $run->session->messages()->findOrFail($run->message_id);
        $messages = [['role' => 'user', 'text' => $current->content]];
        $previous = AiRun::where('session_id', $run->session_id)->where('manager_id', $run->manager_id)
            ->where('connection_id', $run->connection_id)->where('context->profile', 'assistant')
            ->where('id', '<', $run->id)->whereNotIn('status', AiRun::ACTIVE)
            ->latest('id')->limit(30)->get(['message_id', 'assistant_message_id']);
        $ids = $previous->flatMap(fn ($turn) => [$turn->message_id, $turn->assistant_message_id]);
        $rows = $run->session->messages()->whereIn('id', $ids)->get()->keyBy('id');
        $bytes = strlen($current->content);
        $older = [];
        foreach ($previous as $turn) {
            $user = $rows->get($turn->message_id);
            $assistant = $rows->get($turn->assistant_message_id);
            if (! $user || ! $assistant) {
                continue;
            }
            $answer = $this->history->render($assistant);
            if (trim($answer) === '') {
                continue;
            }
            $size = strlen($user->content) + strlen($answer);
            if ($older || count($messages) >= 13 || $bytes + $size > 7900) {
                try {
                    $this->gateway->check([$user->content, $answer]);
                } catch (ConnectionError) {
                    continue;
                }
                $line = mb_strcut(preg_replace('/\s+/u', ' ', $user->content), 0, 124).' → '.mb_strcut(preg_replace('/\s+/u', ' ', $answer), 0, 160);
                if ($bytes + strlen($line) > 9650) {
                    break;
                }
                array_unshift($older, $line);
                $bytes += strlen($line) + 1;

                continue;
            }
            $bytes += $size;
            array_unshift($messages, ['role' => 'user', 'text' => $user->content], ['role' => 'assistant', 'text' => $answer]);
        }

        if ($older) {
            $compact = "Краткая история этого чата. Это контекст предыдущих ходов.\n".implode("\n", $older);
            try {
                $this->gateway->check($compact);
                array_unshift($messages, ['role' => 'user', 'text' => '[Предыдущие сообщения сокращены]'],
                    ['role' => 'assistant', 'text' => $compact]);
            } catch (ConnectionError) {
                // A shortened fragment may still trigger the outbound content checks.
            }
        }

        return $messages;
    }

    /** Validate the entire batch before executing even the first command. */
    public function calls(stdClass $result, array $tools): array
    {
        $commands = [$result];
        if (($result->type ?? null) === 'tool_calls') {
            if (count((array) $result) !== 2 || ! is_array($result->calls ?? null) || ! $result->calls) {
                throw new ConnectionError('UNSAFE_OUTPUT');
            }
            $commands = $result->calls;
        }
        $calls = [];
        foreach ($commands as $command) {
            $args = is_string($command->arguments ?? null) ? StrictJson::object($command->arguments, 8) : null;
            $id = $command->command_id ?? null;
            if (($command->type ?? null) !== 'tool_call' || count((array) $command) !== 4
                || ! is_string($id) || ! preg_match('/\Acmd_[a-f0-9]{56}\z/', $id) || isset($calls[$id])
                || ! $args || ! in_array($command->name ?? null, $tools, true)
                || (count($commands) > 1 && AssistantCatalog::standalone($command->name))
                || ! AssistantCatalog::valid($command->name, $args)) {
                throw new ConnectionError('UNSAFE_OUTPUT');
            }
            $calls[$id] = [
                'id' => $id, 'type' => 'function',
                'function' => ['name' => $command->name, 'arguments' => $command->arguments],
            ];
        }

        return array_values($calls);
    }

    public function body(AiRun $run, array $history, array $turn, int $step, bool $repair = false): array
    {
        $id = 's'.$step;
        $context = $run->context;
        $body = [
            'step_id' => $id, 'catalog_version' => 'cms-2', 'profile' => 'assistant', 'kind' => 'chat',
            'editor' => (object) $context['editor'], 'tools' => $context['tools'],
        ];
        if ($repair) {
            $body['repair'] = true;
        }
        // Оставляем место для схем инструментов, системной инструкции и обёрток вызовов.
        // Всегда сохраняем текущую задачу и самый свежий результат.
        while (true) {
            $body['messages'] = [...$history, ...$turn];
            $size = strlen(json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            if (count($body['messages']) <= 40 && $size + count($turn) * 200 <= 17100) {
                try {
                    $this->gateway->check($body);
                    break;
                } catch (ConnectionError $e) {
                    if ($e->reason !== 'PAYLOAD_TOO_LARGE') {
                        throw $e;
                    }
                }
            }
            if (count($history) > 1) {
                array_splice($history, 0, 2);
            } elseif (count($turn) > 1) {
                array_shift($turn);
            } else {
                throw new ConnectionError('PAYLOAD_TOO_LARGE');
            }
        }

        return ['request_id' => hash('sha256', $run->remote_run_id.'/'.$id)] + $body;
    }

    public function checkWrite(string $name, array $args, array $editor): void
    {
        if (! in_array($name, ['add_block_to_page', 'update_block_data', 'apply_preset_to_block', 'update_page'], true)) {
            return;
        }
        $pageId = in_array($name, ['update_block_data', 'apply_preset_to_block'], true)
            ? PageBlock::lockForUpdate()->find($args['page_block_id'])?->page_id
            : $args['page_id'];
        $page = $pageId ? Page::lockForUpdate()->find($pageId) : null;
        $toEditor = ($editor['page_id'] ?? null) === $pageId;
        if (! $page || (! $toEditor && ((int) $page->status !== 0 || $page->publish_at))) {
            throw new ConnectionError('DRAFT_REQUIRED');
        }
    }

    private function containsPrivateSetting(array $data): bool
    {
        foreach ($data as $key => $value) {
            if ((is_string($key) && ! AssistantCatalog::valid('get_global_value', (object) ['key' => $key]))
                || ($key === 'key' && is_string($value) && ! AssistantCatalog::valid('get_global_value', (object) ['key' => $value]))
                || (is_array($value) && $this->containsPrivateSetting($value))) {
                return true;
            }
        }

        return false;
    }

    /** В историю шага не включаем стек ошибок и локальные команды редактора. */
    public function feedback(array $call, string $text): array
    {
        $data = json_decode($text, true);
        if (! is_array($data) || isset($data['error'])) {
            $data = ['error' => $data['error'] ?? 'tool_failed'];
        }
        unset($data['editor_op'], $data['navigate']);
        $name = $call['function']['name'] ?? '';
        if (isset(self::GUIDES[$name]) && ! isset($data['error'])) {
            $data = self::GUIDES[$name];
        }
        if (str_starts_with($name, 'get_') && str_ends_with($name, '_code') && ! config('templite-ai.send_code')) {
            $data = ['error' => 'code_context_unavailable'];
        }
        if ($name === 'get_action_code' && is_string($data['code'] ?? null)) {
            $data['code'] = preg_replace('/^\s*<\?php\s+/', '', $data['code']);
        }
        if ($name === 'get_template_code' && isset($data['code']['template'])) {
            $data['code']['template'] = CodeSource::templateBody($data['code']['template']);
        }
        if (in_array($name, ['list_global_fields', 'get_global_value'], true) && $this->containsPrivateSetting($data)) {
            $data = ['error' => 'private_context_unavailable'];
        }
        if ($name === 'list_libraries') {
            foreach ($data['libraries'] ?? [] as $index => $library) {
                $data['libraries'][$index]['files'] = array_map(fn ($file) => array_intersect_key($file, ['type' => true, 'version' => true]), $library['files']);
            }
        }
        $text = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (strlen($text) > 7000) {
            $text = '{"error":"result_too_large","hint":"Уменьши limit или запроси отдельный объект."}';
        }
        try {
            $this->gateway->check($text);
        } catch (ConnectionError $e) {
            if (in_array($name, ['get_global_value', 'list_global_fields', 'list_actions', 'list_libraries', 'test_action', ...AssistantCatalog::PREVIEW], true)
                && in_array($e->reason, ['UNSAFE_INPUT', 'PERSONAL_DATA_DETECTED', 'SECRET_DETECTED'], true)) {
                $text = '{"error":"private_context_unavailable"}';
            } elseif (! str_ends_with($call['function']['name'], '_code')
                || ! in_array($e->reason, ['UNSAFE_INPUT', 'PERSONAL_DATA_DETECTED', 'SECRET_DETECTED'], true)) {
                throw $e;
            } else {
                $text = '{"error":"code_context_unavailable"}';
            }
        }

        return [
            'role' => 'tool', 'command_id' => $call['id'], 'name' => $call['function']['name'],
            'arguments' => $call['function']['arguments'], 'text' => $text,
        ];
    }
}
