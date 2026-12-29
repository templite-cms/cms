<?php

namespace Templite\Cms\Services\Ai\Gateway;

use stdClass;

/** Каталог cms-2. Схемы задаются при выпуске, клиент передаёт только имена. */
final class AssistantCatalog
{
    private const PAGE = [
        'views' => 'integer', 'created_at' => 'string', 'updated_at' => 'string',
        'title' => 'string', 'alias' => 'string', 'type_id' => 'integer', 'template_id' => 'integer',
        'bread_title' => 'string', 'template_data' => 'object', 'seo_data' => 'object', 'social_data' => 'object', 'img' => 'integer',
    ];

    private const OFFSET = ['offset' => 'integer', 'limit' => 'integer'];

    public const GROUP = 'use_tool_group';

    public const ORDER = 'reorder_page_blocks';

    public const STATUS = 'set_page_block_status';

    public const EDITOR = [self::ORDER, self::STATUS, 'set_block_cache', 'set_action_params'];

    public const PREVIEW = ['preview_block', 'preview_template', 'preview_component'];

    private const PREVIEW_ARGS = [
        'template' => 'string', 'style' => 'string', 'script' => 'string', 'preview_id' => 'string', ...self::OFFSET,
    ];

    public const REVIEW = [
        'create_action', 'update_action_code', 'delete_settings_node', 'upload_media_from_url', 'add_cdn_library',
        'add_block_field', 'update_block_field', 'add_template_field',
        'create_block_preset', 'update_block_preset', 'create_media_folder', 'update_media_file',
        'set_global_values', 'apply_settings_layout', 'update_settings_field', 'attach_library', 'attach_action',
    ];

    public const GROUPS = [
        'page' => ['list_pages', 'get_page_seo', 'create_page', 'update_page', 'add_block_to_page',
            'apply_preset_to_block', 'list_block_presets', 'update_block_data',
            self::ORDER, self::STATUS, self::REMOVE, 'set_block_cache', self::DESIGN, self::PHOTOS, 'list_media', 'propose_block_code'],
        'blocks' => ['get_block_guide', 'get_template_guide', 'list_templates', 'list_page_types', 'get_page_seo', 'update_page', 'add_block_field', 'update_block_field',
            'add_template_field', 'list_block_presets', 'get_block_preset', 'create_block_preset', 'update_block_preset',
            'apply_preset_to_block', 'update_block_data', 'add_block_to_page', 'list_media', 'get_block_code', 'get_template_code'],
        'assets' => ['generate_image', 'upload_media_from_url', 'add_cdn_library', 'get_media_guide', 'get_assets_guide', 'list_media', 'list_media_folders', 'create_media_folder',
            'update_media_file', 'list_libraries', 'search_cdn_libraries', 'attach_library', 'list_templates', self::PHOTOS, self::DESIGN],
        'settings' => ['delete_settings_node', 'get_settings_guide', 'list_global_fields', 'get_global_value', 'set_global_values', 'apply_settings_layout', 'update_settings_field', 'list_media'],
        'actions' => ['create_action', 'update_action_code', 'test_action', 'get_action_guide', 'list_actions', 'get_action_code', 'validate_action_code', 'attach_action', 'set_action_params', 'set_block_cache'],
        'preview' => [...self::PREVIEW, 'list_templates', 'list_components', 'get_block_guide', 'get_component_guide', 'get_template_guide'],
        'code' => ['list_templates', 'list_components', 'get_block_guide', 'get_template_guide', 'get_component_guide',
            'get_block_code', 'get_template_code', 'get_component_code', 'propose_block_code', 'propose_template_code',
            'propose_component_code', 'list_libraries', 'list_global_fields', 'list_actions', 'list_block_versions', 'restore_block_code_version'],
    ];

    public const REMOVE = 'remove_page_blocks';

    public const DESIGN = 'design_page_block';

    public const PHOTOS = 'search_design_photos';

    public const PROPOSALS = [
        'propose_block_code' => 'block',
        'restore_block_code_version' => 'block',
        'propose_template_code' => 'template',
        'propose_component_code' => 'component',
    ];

    private const CODE = [
        'name' => 'string', 'slug' => 'string', 'target_id' => 'integer',
        'template' => 'string', 'style' => 'string', 'script' => 'string',
    ];

    public const TOOLS = [
        'preview_block' => ['blocks.code', 'Проверить Blade, SCSS и JS блока на примере без записи.', ['block_id' => 'integer', ...self::PREVIEW_ARGS], ['block_id']],
        'preview_template' => ['templates.code', 'Проверить шаблон с примером блока.', ['template_id' => 'integer', ...self::PREVIEW_ARGS], ['template_id']],
        'preview_component' => ['components.code', 'Проверить компонент на тестовых данных.', ['component_id' => 'integer', ...self::PREVIEW_ARGS], ['component_id']],
        'create_action' => ['actions.create', 'Предложить класс PHP без открывающего тега. Сначала get_action_guide. HTTP выключен.', [
            'name' => 'string', 'slug' => 'string', 'description' => 'string', 'allow_http' => 'boolean', 'code' => 'string',
        ], ['name', 'slug']],
        'update_action_code' => ['actions.edit', 'Предложить класс PHP без открывающего тега.', ['action_id' => 'integer', 'code' => 'string'], ['action_id', 'code']],
        'test_action' => ['actions.code', 'Изолированный запуск действия на тестовой странице. Внешние обращения отключены.', [
            'action_id' => 'integer', 'params' => 'object', 'page_id' => 'integer',
        ], ['action_id']],
        'delete_settings_node' => ['settings.edit', 'Только по явному запросу предложить удаление page, section или field с отчётом.', [
            'kind' => 'string', 'id' => 'integer',
        ], ['kind', 'id']],
        'upload_media_from_url' => ['media.upload', 'Импорт по ссылке из сообщения. В url только метка media_ref_1 из запроса.', [
            'url' => 'string', 'folder_id' => 'integer', 'name' => 'string',
        ], ['url']],
        'add_cdn_library' => ['blocks.create', 'Установить пакет из cdnjs после просмотра. mode link или download.', [
            'package' => 'string', 'version' => 'string', 'files' => 'array', 'mode' => 'string', 'name' => 'string', 'slug' => 'string',
        ], ['package']],
        self::GROUP => ['ai.use', 'Разделы CMS. page — страницы и дизайн, blocks — поля, типы и пресеты, assets — медиа и библиотеки, settings — настройки, actions — PHP-действия, code — код, preview — проверка вёрстки.', ['group' => 'string'], ['group']],
        self::ORDER => ['pages.edit', 'Задать полный порядок блоков открытой страницы массивом всех page_block_id из get_page.', ['page_id' => 'integer', 'page_block_ids' => 'array'], ['page_id', 'page_block_ids']],
        self::STATUS => ['pages.edit', 'Видимость блока. По номеру передай original_position от 1 до перестановок. По ID передай page_block_id. Только одно поле.', ['original_position' => 'integer', 'page_block_id' => 'integer', 'status' => 'string'], ['status']],
        'set_block_cache' => ['pages.edit', 'Кэш HTML блока в редакторе.', ['page_block_id' => 'integer', 'enabled' => 'boolean'], ['page_block_id', 'enabled']],
        'set_action_params' => ['pages.edit', 'Изменить параметры подключённого действия в блоке.', ['page_block_id' => 'integer', 'action_id' => 'integer', 'params' => 'object'], ['page_block_id', 'action_id', 'params']],
        'list_actions' => ['actions.view', 'Действия сайта и их параметры.', []],
        'restore_block_code_version' => ['blocks.code', 'Предложить восстановление версии, выбранной по list_block_versions.', ['block_id' => 'integer', 'version_id' => 'integer'], ['block_id', 'version_id']],
        'list_block_versions' => ['blocks.code', 'ID сохранённых версий блока, сначала новые.', ['block_id' => 'integer', ...self::OFFSET], ['block_id']],
        'validate_action_code' => ['actions.code', 'Проверить класс PHP без открывающего тега и без выполнения.', ['code' => 'string'], ['code']],
        'apply_settings_layout' => ['settings.edit', 'Настроить вкладку page с name, секции sections с name и полями fields (key, name, type).', ['page' => 'object', 'sections' => 'array'], ['page', 'sections']],
        'update_settings_field' => ['settings.edit', 'Изменить глобальное поле по ID из list_global_fields.', [
            'field_id' => 'integer', 'name' => 'string', 'type' => 'string', 'hint' => 'string', 'required' => 'boolean',
            'options' => 'array', 'default_value' => 'string', 'section_id' => 'integer', 'order' => 'integer',
        ], ['field_id']],
        'get_action_code' => ['actions.code', 'Код действия.', ['action_id' => 'integer'], ['action_id']],
        'list_libraries' => ['blocks.view', 'Библиотеки сайта.', []],
        'search_cdn_libraries' => ['blocks.view', 'Поиск в cdnjs по query или файлы package.', ['query' => 'string', 'package' => 'string', 'version' => 'string']],
        'list_global_fields' => ['settings.view', 'Структура общих настроек. with_values только при необходимости, по умолчанию false.', ['page' => 'string', 'with_values' => 'boolean']],
        'get_global_value' => ['settings.view', 'Значение поля по ключу.', ['key' => 'string', ...self::OFFSET], ['key']],
        'get_settings_guide' => ['settings.view', 'Справка по настройкам.', []],
        'get_component_guide' => ['components.view', 'Справка по компонентам.', []],
        'get_template_guide' => ['templates.view', 'Справка по шаблонам.', []],
        'get_block_guide' => ['blocks.view', 'Справка по блокам.', []],
        'get_media_guide' => ['media.view', 'Справка по медиатеке.', []],
        'get_assets_guide' => ['blocks.view', 'Справка по библиотекам.', []],
        'get_action_guide' => ['actions.view', 'Справка по действиям.', []],
        'add_block_field' => ['blocks.edit', 'Новое поле блока. Для повторителя type=array, дочерним укажи parent_id.', [
            'block_id' => 'integer', 'name' => 'string', 'key' => 'string', 'type' => 'string', 'hint' => 'string', 'parent_id' => 'integer',
        ], ['block_id', 'name', 'key', 'type']],
        'update_block_field' => ['blocks.edit', 'Изменить поле блока.', [
            'field_id' => 'integer', 'name' => 'string', 'type' => 'string', 'hint' => 'string',
        ], ['field_id']],
        'add_template_field' => ['templates.edit', 'Новое поле шаблона.', [
            'template_id' => 'integer', 'name' => 'string', 'key' => 'string', 'type' => 'string', 'hint' => 'string', 'parent_id' => 'integer',
        ], ['template_id', 'name', 'key', 'type']],
        'create_block_preset' => ['blocks.edit', 'Новый пресет local или global из data или from_page_block_id.', [
            'block_id' => 'integer', 'name' => 'string', 'type' => 'string', 'is_default' => 'boolean', 'description' => 'string', 'data' => 'object', 'from_page_block_id' => 'integer',
        ], ['block_id', 'name', 'type']],
        'update_block_preset' => ['blocks.edit', 'Изменить пресет. data задаёт все поля.', [
            'preset_id' => 'integer', 'name' => 'string', 'description' => 'string', 'is_default' => 'boolean', 'data' => 'object',
        ], ['preset_id']],
        'create_media_folder' => ['media.upload', 'Новая папка медиатеки.', ['name' => 'string', 'parent_id' => 'integer'], ['name']],
        'update_media_file' => ['media.edit', 'Переименовать или переместить файл, изменить alt и title.', [
            'file_id' => 'integer', 'name' => 'string', 'alt' => 'string', 'title' => 'string', 'folder_id' => 'integer',
        ], ['file_id']],
        'set_global_values' => ['settings.edit', 'Общие значения по ключам. Повторитель целиком.', ['values' => 'object'], ['values']],
        'attach_library' => ['blocks.edit', 'Подключить или отключить библиотеку. target block или template.', [
            'library_id' => 'integer', 'target' => 'string', 'target_id' => 'integer', 'action' => 'string',
        ], ['library_id', 'target', 'target_id']],
        'attach_action' => ['blocks.edit', 'Подключить или отключить существующее действие у типа блока.', [
            'action_id' => 'integer', 'block_id' => 'integer', 'action' => 'string', 'params' => 'object', 'order' => 'integer',
        ], ['action_id', 'block_id']],
        'list_pages' => ['pages.view', 'Список страниц сайта, их ID, адреса и статусы.', self::OFFSET],
        'list_page_types' => ['page_types.view', 'Типы страниц.', self::OFFSET],
        'get_page' => ['pages.view', 'Страница и её блоки. Данные по with_data.', [
            'page_id' => 'integer', 'with_data' => 'boolean', 'with_blocks' => 'boolean', 'page_block_id' => 'integer', 'with_template_data' => 'boolean', ...self::OFFSET,
        ], ['page_id']],
        'get_page_block' => ['pages.view', 'Блок на странице. Данные по with_data.', [
            'page_block_id' => 'integer', 'with_data' => 'boolean',
        ], ['page_block_id']],
        'get_page_seo' => ['pages.view', 'SEO страницы.', ['page_id' => 'integer'], ['page_id']],
        'list_templates' => ['templates.view', 'Шаблоны страниц.', []],
        'list_block_types' => ['blocks.view', 'Типы блоков. Для схемы данных укажи with_fields.', [
            'block_id' => 'integer', 'with_fields' => 'boolean', 'with_categories' => 'boolean', ...self::OFFSET,
        ]],
        'list_block_presets' => ['blocks.view', 'Пресеты типа блока.', ['block_id' => 'integer'], ['block_id']],
        'get_block_preset' => ['blocks.view', 'Данные пресета.', ['preset_id' => 'integer'], ['preset_id']],
        'generate_image' => ['media.upload', 'Предложи одну новую картинку 1024×1024. prompt до 500 символов без людей и текста. Если нужно вставить после принятия, передай page_block_id и ключ img-поля field.', [
            'prompt' => 'string', 'aspect_ratio' => 'string', 'name' => 'string', 'alt' => 'string',
            'folder_id' => 'integer', 'page_block_id' => 'integer', 'field' => 'string',
        ], ['prompt']],
        'list_media_folders' => ['media.view', 'Папки медиатеки.', []],
        'list_media' => ['media.view', 'Поиск в медиатеке.', [
            'search' => 'string', 'type' => 'string', 'folder_id' => 'integer', 'limit' => 'integer',
        ]],
        'create_page' => ['pages.create', 'Создать черновик. alias — сегмент URL латиницей.', [
            ...self::PAGE, 'parent_id' => 'integer',
        ], ['title', 'alias']],
        'update_page' => ['pages.edit', 'Правка страницы. В форме title, alias, img, seo_data и social_data.', [
            'page_id' => 'integer', ...self::PAGE,
        ], ['page_id']],
        'add_block_to_page' => ['pages.edit', 'Добавить блок. Укажи data по схеме либо preset_id.', [
            'page_id' => 'integer', 'block_id' => 'integer', 'data' => 'object', 'order' => 'integer', 'preset_id' => 'integer',
        ], ['page_id', 'block_id']],
        self::REMOVE => ['pages.edit', 'Только по просьбе удалить. except_first оставляет первый, selected убирает page_block_ids, all убирает все.', [
            'page_id' => 'integer', 'mode' => 'string', 'page_block_ids' => 'array',
        ], ['page_id', 'mode']],
        'apply_preset_to_block' => ['pages.edit', 'Применить пресет блока, либо отвязать глобальный через unlink.', [
            'page_block_id' => 'integer', 'preset_id' => 'integer', 'unlink' => 'boolean',
        ], ['page_block_id']],
        'list_components' => ['components.view', 'Список компонентов.', []],
        'get_block_code' => ['blocks.code', 'Исходный код типа блока.', ['block_id' => 'integer'], ['block_id']],
        'get_template_code' => ['templates.code', 'Исходный код шаблона.', ['template_id' => 'integer'], ['template_id']],
        'get_component_code' => ['components.code', 'Исходный код компонента.', ['slug' => 'string'], ['slug']],
        self::PHOTOS => ['media.view', 'Фотографии из подключённого фотобанка. provider unsplash или pexels, query — общие слова на английском без данных сайта.', [
            'provider' => 'string', 'query' => 'string',
        ], ['provider', 'query']],
        self::DESIGN => ['blocks.code', 'Оформить блок. page_block_id из get_page, 0 только для добавления. fields — тексты.', [
            'page_block_id' => 'integer', 'name' => 'string', 'template' => 'string', 'style' => 'string', 'fields' => 'object',
            'font' => 'string', 'photo' => 'string',
        ], ['page_block_id', 'name', 'template', 'style', 'fields']],
        'propose_block_code' => ['blocks.code', 'Создать тип (name, slug) или изменить код (target_id). fields — тексты по ключам. page_id — вставка черновика после согласования.', [
            ...self::CODE, 'fields' => 'object', 'page_id' => 'integer', 'description' => 'string',
            'block_type_id' => 'integer', 'tags' => 'string',
        ]],
        'propose_template_code' => ['templates.code', 'Предложить шаблон страницы. Передай содержимое body с @yield("blocks"), CMS добавит каркас и ресурсы.', self::CODE],
        'propose_component_code' => ['components.code', 'Предложить компонент. params — список key, name, type, default.', [
            ...self::CODE, 'params' => 'array', 'description' => 'string',
        ]],
        'update_block_data' => ['pages.edit', 'Обновить содержимое экземпляра блока по его схеме.', [
            'page_block_id' => 'integer', 'data' => 'object',
        ], ['page_block_id', 'data']],
    ];

    public static function standalone(string $name): bool
    {
        return in_array($name, [self::GROUP, self::DESIGN, self::REMOVE, 'generate_image', ...self::REVIEW], true) || isset(self::PROPOSALS[$name]);
    }

    public static function valid(string $name, stdClass $args): bool
    {
        $entry = self::TOOLS[$name] ?? null;
        if (! $entry || array_diff($entry[3] ?? [], array_keys((array) $args))) {
            return false;
        }
        foreach ($args as $field => $value) {
            $type = $entry[2][$field] ?? null;
            $zeroAllowed = in_array($field, ['offset', 'order', 'template_id', 'views'], true) || ($name === self::DESIGN && $field === 'page_block_id')
                || ($name === 'update_media_file' && $field === 'folder_id');
            if ($type !== gettype($value) || (is_int($value) && $value < ($zeroAllowed ? 0 : 1))) {
                return false;
            }
        }

        if ($name === 'generate_image') {
            return trim($args->prompt) !== '' && mb_strlen($args->prompt) <= 500
                && ($args->aspect_ratio ?? '1:1') === '1:1' && mb_strlen($args->name ?? '') <= 90
                && mb_strlen($args->alt ?? '') <= 255 && isset($args->page_block_id) === isset($args->field)
                && (! isset($args->field) || preg_match('/\A[a-zA-Z_][a-zA-Z_0-9]{0,63}\z/', $args->field));
        }
        if (in_array($name, self::PREVIEW, true)) {
            return ($args->limit ?? 1) <= 4000 && (! isset($args->preview_id) ||
                (preg_match('/\A[a-f0-9]{32}\z/', $args->preview_id) && ! array_intersect(['template', 'style', 'script'], array_keys((array) $args))));
        }
        if ($name === 'create_action' || $name === 'update_action_code') {
            return ($name !== 'create_action' || (trim($args->name) !== '' && mb_strlen($args->name) <= 255
                && preg_match('/\A[a-z][a-z0-9_-]{0,99}\z/', $args->slug)))
                && (! isset($args->code) || (strlen($args->code) <= 8192 && trim($args->code) !== ''));
        }
        if ($name === 'delete_settings_node') {
            return in_array($args->kind, ['page', 'section', 'field'], true);
        }
        if ($name === 'upload_media_from_url') {
            return (bool) preg_match('/\Amedia_ref_[1-9]\z/', $args->url);
        }
        if ($name === 'add_cdn_library') {
            $files = $args->files ?? [];

            return self::valid('search_cdn_libraries', (object) array_intersect_key((array) $args, array_flip(['package', 'version'])))
                && in_array($args->mode ?? 'link', ['link', 'download'], true)
                && (! isset($args->slug) || preg_match('/\A[a-z][a-z0-9-]{0,99}\z/', $args->slug))
                && array_is_list($files) && count($files) <= 8 && ! array_filter($files, static fn ($value) => ! is_string($value) || str_contains($value, '..') || ! preg_match('~\A[\w./-]+\.(css|js)\z~', $value))
                && count(array_unique($files)) === count($files);
        }
        if ($name === 'restore_block_code_version') {
            return true;
        }
        if ($name === 'apply_settings_layout') {
            return is_string($args->page->name ?? null) && $args->sections && array_is_list($args->sections)
                && ! array_filter($args->sections, fn ($item) => ! is_string($item->name ?? null));
        }
        if ($name === 'update_settings_field' && isset($args->options)) {
            return array_is_list($args->options) && ! array_filter($args->options, fn ($option) => ! is_string($option));
        }
        if ($name === self::GROUP) {
            return isset(self::GROUPS[$args->group]);
        }
        if ($name === self::STATUS) {
            return (isset($args->original_position) !== isset($args->page_block_id))
                && in_array($args->status, ['draft', 'hidden', 'published'], true);
        }
        if ($name === 'search_cdn_libraries') {
            return (isset($args->query) !== isset($args->package)) && (! isset($args->version) || isset($args->package))
                && ! array_filter((array) $args, static fn ($value) => ! preg_match('~\A[a-zA-Z0-9][a-zA-Z0-9._-]{0,62}\z~', $value));
        }
        if (in_array($name, ['attach_action', 'attach_library'], true)) {
            return in_array($args->action ?? 'attach', ['attach', 'detach'], true)
                && in_array($args->target ?? 'block', ['block', 'template'], true);
        }
        if ($name === 'create_block_preset') {
            return in_array($args->type, ['local', 'global'], true) && ! isset($args->data, $args->from_page_block_id);
        }
        if ($name === 'get_global_value' && preg_match('/password|secret|token|key_api|api_key|credential|private_key|парол/iu', $args->key)) {
            return false;
        }
        if ($name === self::ORDER || $name === self::REMOVE) {
            if ($name === self::REMOVE && $args->mode !== 'selected') {
                return in_array($args->mode, ['except_first', 'all'], true) && ! isset($args->page_block_ids);
            }
            $ids = $args->page_block_ids ?? [];

            return $ids && array_is_list($ids) && count($ids) <= 250
                && ! array_filter($ids, static fn ($id) => ! is_int($id) || $id < 1)
                && count($ids) === count(array_unique($ids));
        }
        if ($name === 'get_component_code') {
            return (bool) preg_match('/\A[a-z0-9][a-z0-9_-]{0,119}\z/', $args->slug);
        }
        if ($name === 'apply_preset_to_block') {
            return isset($args->preset_id) !== ($args->unlink ?? false);
        }
        if ($name === self::PHOTOS) {
            return in_array($args->provider, ['unsplash', 'pexels'], true)
                && preg_match('/\A[a-zA-Z][a-zA-Z -]{1,63}\z/', $args->query);
        }
        if ($name === self::DESIGN) {
            if (! self::validAssets($args)) {
                return false;
            }

            return trim($args->style) !== '' && self::validCode((object) (['slug' => 'page-block'] + (array) $args))
                && self::designTemplate($args->template, $args->style, (array) $args->fields) !== null;
        }
        if ($name === 'propose_component_code' && isset($args->params)) {
            if (! array_is_list($args->params) || count($args->params) > 40) {
                return false;
            }
            $seen = [];
            foreach ($args->params as $item) {
                if (! $item instanceof stdClass || array_diff(array_keys((array) $item), ['key', 'type', 'name', 'default', 'description'])
                    || array_filter((array) $item, fn ($v) => ! is_string($v))
                    || ! preg_match('/\A[a-z_][a-z0-9_]{0,62}\z/', $item->key ?? '') || isset($seen[$item->key])
                    || ! in_array($item->type ?? 'string', ['string', 'number', 'boolean', 'array', 'object'], true)) {
                    return false;
                }
                $seen[$item->key] = true;
            }
        }
        if (isset(self::PROPOSALS[$name])) {
            return self::validCode($args);
        }

        return true;
    }

    public static function validAssets(stdClass $args): bool
    {
        if (! in_array($args->font ?? 'manrope', ['manrope', 'onest', 'pt-serif', 'cormorant-garamond'], true)
            || array_key_exists('photo', (array) $args->fields) || substr_count($args->template, '{{photo}}') !== (int) isset($args->photo)) {
            return false;
        }

        return ! isset($args->photo) || preg_match('/\A(?:summit|mist|sunrise|media:[1-9]\d{0,14}|(?:unsplash|pexels):[a-zA-Z0-9_-]{1,48})\z/', $args->photo);
    }

    /** Validate before billing in Gateway and again in CMS. Only named text slots are dynamic. */
    public static function designTemplate(string $template, string $style, array $fields): ?string
    {
        $template = preg_replace_callback(
            '~\{\{\s*(?:\$fields\[[\'"]([a-z][a-z0-9_]*)[\'"]\]|([a-z][a-z0-9_]*))\s*\}\}~',
            static fn (array $match) => '{{'.($match[1] ?: $match[2]).'}}',
            $template
        );
        $slots = array_map(static fn ($key) => '{{'.$key.'}}', array_keys($fields));
        $slots[] = '{{photo}}';
        $static = str_replace($slots, '', $template);
        if (preg_match('~<[^>]*\{\{~u', $template)
            || preg_match('~[{}@]|<\?|<\s*(?:x[-:]|livewire:|script|iframe|object|embed|style|link|base|meta|form|foreignObject|animate|set\b)|\bon\w+\s*=|(?:href|src|srcset|poster|formaction|action|background|ping|data-src)\s*=\s*(?!["\x27]#)|(?:javascript|data)\s*:~iu', html_entity_decode($static, ENT_QUOTES | ENT_HTML5))
            || preg_match('~[<$]|#\{|@(?!media\b|supports\b|container\b|(?:-webkit-)?keyframes\b)|url\(\s*(?!["\x27]?#)|https?:|expression\s*\(~iu', $style)) {
            return null;
        }

        return $template;
    }

    private static function validCode(stdClass $args): bool
    {
        $size = 0;
        foreach (['template', 'style', 'script'] as $key) {
            $value = $args->$key ?? '';
            if (strlen($value) > 8192 || str_contains($value, "\0")) {
                return false;
            }
            $size += strlen($value);
        }
        if ($size > 16000) {
            return false;
        }
        if (isset($args->target_id)) {
            return ! array_intersect(['name', 'slug', 'fields', 'page_id', 'description', 'tags', 'block_type_id', 'params'], array_keys((array) $args))
                && array_intersect(['template', 'style', 'script'], array_keys((array) $args))
                && (! isset($args->template) || trim($args->template) !== '');
        }
        if (trim($args->name ?? '') === '' || mb_strlen($args->name) > 120
            || (isset($args->template) ? trim($args->template) === '' : array_intersect(['style', 'script', 'fields', 'page_id'], array_keys((array) $args)))
            || ! preg_match('/\A[a-z][a-z0-9]*(?:-[a-z0-9]+)*\z/', $args->slug ?? '') || strlen($args->slug) > 80) {
            return false;
        }
        $fields = (array) ($args->fields ?? []);
        foreach ($fields as $key => $value) {
            if (! preg_match('/\A[a-z][a-z0-9_]{0,47}\z/', (string) $key) || ! is_string($value) || mb_strlen($value) > 1500) {
                return false;
            }
        }

        return count($fields) <= 16;
    }
}
