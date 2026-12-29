<?php

namespace Templite\Cms\Services\Ai\Tools;

use Templite\Cms\Services\Ai\EditorContext;
use Templite\Cms\Services\Mcp\McpScope;

class ToolRegistry
{
    private const STRUCTURE_FIRST = ['get_page' => 'with_data', 'list_global_fields' => 'with_values'];

    /** @var array<string,Tool> */
    private array $tools = [];

    public function __construct(
        private readonly ToolCatalog $catalog,
        ListPagesTool $listPages,
        ListPageTypesTool $listPageTypes,
        GetPageTool $getPage,
        GetPageBlockTool $getPageBlock,
        GetPageSeoTool $getPageSeo,
        ListBlockTypesTool $listBlockTypes,
        CreatePageTool $createPage,
        AddBlockTool $addBlock,
        RemoveBlockFromPageTool $removeBlockFromPage,
        ReorderPageBlocksTool $reorderPageBlocks,
        SetPageBlockStatusTool $setPageBlockStatus,
        UpdateBlockTool $updateBlock,
        GetCodeFilesTool $getCodeFiles,
        UploadCodeFilesTool $uploadCodeFiles,
        GetBlockCodeTool $getBlockCode,
        PreviewBlockTool $previewBlock,
        CreateBlockTypeTool $createBlockType,
        DeleteBlockTypeTool $deleteBlockType,
        AddBlockFieldTool $addBlockField,
        UpdateBlockFieldTool $updateBlockField,
        DeleteBlockFieldTool $deleteBlockField,
        UpdateBlockCodeTool $updateBlockCode,
        RestoreBlockCodeVersionTool $restoreBlockCodeVersion,
        ListMediaTool $listMedia,
        ListMediaFoldersTool $listMediaFolders,
        UploadMediaFromUrlTool $uploadMediaFromUrl,
        UploadMediaFileTool $uploadMediaFile,
        CreateMediaFolderTool $createMediaFolder,
        UpdateMediaFileTool $updateMediaFile,
        SearchCdnLibrariesTool $searchCdnLibraries,
        AddCdnLibraryTool $addCdnLibrary,
        ListLibrariesTool $listLibraries,
        ListTemplatesTool $listTemplates,
        AttachLibraryTool $attachLibrary,
        GetActionGuideTool $getActionGuide,
        ListActionsTool $listActions,
        GetActionCodeTool $getActionCode,
        CreateActionTool $createAction,
        UpdateActionTool $updateAction,
        UpdateActionCodeTool $updateActionCode,
        AttachActionTool $attachAction,
        SetActionParamsTool $setActionParams,
        SetBlockCacheTool $setBlockCache,
        ValidateActionCodeTool $validateActionCode,
        TestActionTool $testAction,
        CreateTemplateTool $createTemplate,
        GetTemplateCodeTool $getTemplateCode,
        UpdateTemplateCodeTool $updateTemplateCode,
        PreviewTemplateTool $previewTemplate,
        AddTemplateFieldTool $addTemplateField,
        DeleteTemplateFieldTool $deleteTemplateField,
        UpdatePageTool $updatePage,
        ListComponentsTool $listComponents,
        GetComponentCodeTool $getComponentCode,
        CreateComponentTool $createComponent,
        UpdateComponentCodeTool $updateComponentCode,
        PreviewComponentTool $previewComponent,
        GetBlockGuideTool $getBlockGuide,
        GetTemplateGuideTool $getTemplateGuide,
        GetComponentGuideTool $getComponentGuide,
        GetMediaGuideTool $getMediaGuide,
        GetAssetsGuideTool $getAssetsGuide,
        ListGlobalFieldsTool $listGlobalFields,
        GetGlobalValueTool $getGlobalValue,
        GetSettingsGuideTool $getSettingsGuide,
        ApplySettingsLayoutTool $applySettingsLayout,
        UpdateSettingsFieldTool $updateSettingsField,
        DeleteSettingsNodeTool $deleteSettingsNode,
        SetGlobalValuesTool $setGlobalValues,
        ListBlockPresetsTool $listBlockPresets,
        GetBlockPresetTool $getBlockPreset,
        CreateBlockPresetTool $createBlockPreset,
        UpdateBlockPresetTool $updateBlockPreset,
        ApplyPresetToBlockTool $applyPresetToBlock,
    ) {
        foreach ([
            $listPages, $listPageTypes, $getPage, $getPageBlock, $getPageSeo, $listBlockTypes, $createPage,
            $addBlock, $removeBlockFromPage, $reorderPageBlocks, $setPageBlockStatus, $updateBlock,
            $getCodeFiles, $uploadCodeFiles, $getBlockCode, $previewBlock, $createBlockType, $deleteBlockType,
            $addBlockField, $updateBlockField, $deleteBlockField, $updateBlockCode, $restoreBlockCodeVersion,
            $listMedia, $listMediaFolders, $uploadMediaFromUrl, $uploadMediaFile,
            $createMediaFolder, $updateMediaFile,
            $searchCdnLibraries, $addCdnLibrary,
            $listLibraries, $listTemplates, $attachLibrary,
            $getActionGuide, $listActions, $getActionCode,
            $createAction, $updateAction, $updateActionCode, $attachAction, $setActionParams, $setBlockCache, $validateActionCode, $testAction,
            $createTemplate, $getTemplateCode, $updateTemplateCode, $previewTemplate,
            $addTemplateField, $deleteTemplateField, $updatePage,
            $listComponents, $getComponentCode, $createComponent,
            $updateComponentCode, $previewComponent,
            $getBlockGuide, $getTemplateGuide, $getComponentGuide,
            $getMediaGuide, $getAssetsGuide,
            $listGlobalFields, $getGlobalValue, $getSettingsGuide, $applySettingsLayout, $updateSettingsField,
            $deleteSettingsNode, $setGlobalValues,
            $listBlockPresets, $getBlockPreset, $createBlockPreset, $updateBlockPreset,
            $applyPresetToBlock,
        ] as $tool) {
            if (! $this->catalog->has($tool->name())) {
                throw new \LogicException("Инструмент {$tool->name()} не описан в ToolCatalog.");
            }

            $this->tools[$tool->name()] = $tool;
        }
    }

    /** @return array<int,array<string,mixed>> function-calling `tools` для модели ассистента */
    public function schemas(): array
    {
        return array_map(fn (array $d) => [
            'type' => 'function',
            'function' => $d,
        ], $this->definitions(ToolCatalog::CHANNEL_ASSISTANT));
    }

    /**
     * Доступные инструменты канала: имя, описание, JSON-схема параметров.
     *
     * @return array<int,array{name:string,description:string,parameters:array<string,mixed>,annotations?:array{destructiveHint:bool}}>
     */
    public function definitions(string $channel, ?McpScope $scope = null): array
    {
        $result = [];

        foreach ($this->tools as $name => $tool) {
            if (! $this->allows($name, $channel, $scope)) {
                continue;
            }

            $parameters = $tool->definition();
            if ($channel === ToolCatalog::CHANNEL_ASSISTANT && isset(self::STRUCTURE_FIRST[$name])) {
                $parameters['properties'][self::STRUCTURE_FIRST[$name]] = [
                    'type' => 'boolean', 'default' => false,
                    'description' => 'По умолчанию только структура. Запрашивай значения явно, если они нужны для задачи.',
                ];
            }
            if ($tool instanceof CreatePageTool || $tool instanceof UpdatePageTool) {
                $parameters['properties'] = $tool->forPageChannel($parameters['properties'], $channel);
            }
            $result[] = [
                'name' => $name,
                'description' => $this->catalog->description($name, $channel),
                'parameters' => $parameters,
                ...($channel === ToolCatalog::CHANNEL_MCP && $this->catalog->ability($name) === 'delete'
                    ? ['annotations' => ['destructiveHint' => true]] : []),
            ];
        }

        return $result;
    }

    public function has(string $name): bool
    {
        return isset($this->tools[$name]);
    }

    public function allows(string $name, string $channel, ?McpScope $scope = null): bool
    {
        if (! $this->has($name) || ! $this->catalog->inChannel($name, $channel)) {
            return false;
        }

        if ($name === 'upload_code_files' && $scope && !$scope->allows('read', false)) {
            return false;
        }

        return $scope === null
            || $scope->allows($this->catalog->ability($name), $this->catalog->inContent($name));
    }

    /**
     * @param  array<string,mixed>  $args
     * @return array<string,mixed>
     */
    public function execute(string $name, array $args, ?EditorContext $ctx, string $channel = ToolCatalog::CHANNEL_ASSISTANT): array
    {
        // Инструмент чужого канала для модели не существует — как и неизвестный.
        if (! $this->has($name) || ! $this->catalog->inChannel($name, $channel)) {
            return ['error' => 'unknown_tool', 'tool' => $name];
        }

        try {
            $tool = $this->tools[$name];
            if ($channel === ToolCatalog::CHANNEL_ASSISTANT && isset(self::STRUCTURE_FIRST[$name])) {
                $field = self::STRUCTURE_FIRST[$name];
                $args[$field] = ($args[$field] ?? false) === true;
            }
            if ($tool instanceof CreatePageTool || $tool instanceof UpdatePageTool) {
                return $tool->execute($args, $ctx, $channel);
            }

            return $tool->execute($args, $ctx);
        } catch (\Illuminate\Validation\ValidationException $e) {
            // Аргументы не прошли валидацию модели/контроллера — агент может исправиться.
            return ['error' => 'validation_failed', 'tool' => $name, 'details' => $e->errors()];
        } catch (\Throwable $e) {
            // Исключение инструмента (например, findOrFail на чужом id) раньше рвало
            // SSE-поток посреди ответа: клиент не получал done и висел с индикатором.
            // Возвращаем ошибку агенту как результат — он сообщит о ней или повторит иначе.
            report($e);

            return ['error' => 'tool_failed', 'tool' => $name, 'message' => $e->getMessage()];
        }
    }

    /**
     * Результат инструмента для модели. Слишком длинный заменяется явной
     * JSON-ошибкой. Точечное чтение, код и справки — см. isUnbounded().
     *
     * @param  array<string,mixed>  $result
     */
    public function encodeResult(string $name, array $result): string
    {
        return $this->formatResult($name, $result)['text'];
    }

    /** JSON остаётся целым; превышение лимита — явная ошибка с направлением для повтора. */
    public function formatResult(string $name, array $result): array
    {
        // Битый UTF-8 из файлов или внешних API не должен превращать результат в пустую строку.
        $json = (string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        $limit = \Templite\Cms\Services\Ai\Runs\RunSettings::toolResultLimit();
        $length = mb_strlen($json);
        if ($length > $limit && !$this->isUnbounded($name, $result)) {
            $offset = $result['pagination']['offset'] ?? 0;
            $blockId = $result['block_id'] ?? null;
            $result = [
                'error' => 'result_too_large', 'truncated' => true, 'tool' => $name,
                'original_chars' => $length, 'limit' => $limit,
            ] + match ($name) {
                'list_pages', 'list_page_types' => [
                    'hint' => "Повтори {$name} с offset={$offset} и limit=1. Продолжай с offset=pagination.next_offset.",
                    'retry' => ['offset' => $offset, 'limit' => 1],
                ],
                'list_block_types' => [
                    'hint' => 'Повтори list_block_types с limit=1, with_fields=false и with_categories=false. Для полной схемы укажи block_id, with_fields=true и with_categories=false.',
                    'retry' => $blockId
                        ? ['block_id' => $blockId, 'with_fields' => isset($result['block_types'][0]['fields']), 'with_categories' => false]
                        : ['offset' => $offset, 'limit' => 1, 'with_fields' => false, 'with_categories' => false],
                ],
                'get_page' => ['hint' => 'Для get_page используй with_data=false, offset/limit или with_blocks=false. Для всех свойств страницы передай with_blocks=false и with_template_data=true. Для блока и SEO доступны get_page_block и get_page_seo.'],
                'get_global_value' => ['hint' => 'Для повторителя сохрани key и offset, уменьши limit до 1.'],
                'list_global_fields' => ['hint' => 'Повтори list_global_fields с with_values=false или укажи вкладку в page.'],
                'list_media' => ['hint' => 'Уменьши limit в list_media или уточни search, folder_id и type.'],
                default => ['hint' => "Проверь схему {$name} и сузь выборку. Лимит ответа задаёт cms.ai.tool_result_limit."],
            };
            $json = (string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        }
        return ['ok' => !isset($result['error']), 'text' => $json];
    }

    /**
     * Чтение кода (get_*_code) и справок (get_*_guide) лимитом не режем:
     * модель правит код целиком, и обрезанная копия с последующим
     * update_*_code молча потеряет хвост файла. Справка без хвоста — это
     * неполные правила, по которым валидатор потом отклонит правку.
     */
    private function isUnbounded(string $name, array $result): bool
    {
        // Явное чтение одной сущности без сопутствующих списков.
        // Только метаданные максимум трёх файлов, без их содержимого.
        if ($name === 'get_code_files') {
            return isset($result['files']) && count($result['files']) <= 3;
        }
        // Прокси нужен полный ответ с хешами, чтобы обновить версии после записи.
        if ($name === 'upload_code_files') {
            return ($result['status'] ?? null) === 'saved';
        }
        if ($name === 'get_page') {
            return ($result['blocks'] ?? null) === [] && ($result['pagination'] ?? null) === null
                && array_key_exists('template_data', $result['page'] ?? []);
        }
        if ($name === 'list_block_types') {
            return isset($result['block_id'], $result['block_types'][0]['fields']) && !isset($result['categories']);
        }
        if ($name === 'get_global_value') {
            return array_key_exists('value', $result) && ($result['pagination']['limit'] ?? 1) === 1;
        }

        return in_array($name, ['get_page_block', 'get_page_seo'], true) || str_starts_with($name, 'get_')
            && (str_ends_with($name, '_code') || str_ends_with($name, '_guide'));
    }
}
