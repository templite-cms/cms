<?php

namespace Templite\Cms\Services\Ai\Changes;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Templite\Cms\Models\Action;
use Templite\Cms\Models\AiChangeSet;
use Templite\Cms\Models\AiRun;
use Templite\Cms\Models\Block;
use Templite\Cms\Models\BlockField;
use Templite\Cms\Models\BlockPreset;
use Templite\Cms\Models\CmsConfig;
use Templite\Cms\Models\File;
use Templite\Cms\Models\FileFolder;
use Templite\Cms\Models\GlobalField;
use Templite\Cms\Models\GlobalFieldPage;
use Templite\Cms\Models\GlobalFieldSection;
use Templite\Cms\Models\Library;
use Templite\Cms\Models\Manager;
use Templite\Cms\Models\Page;
use Templite\Cms\Models\PageBlock;
use Templite\Cms\Models\TemplatePage;
use Templite\Cms\Services\ActionChannel;
use Templite\Cms\Services\Ai\Connections\ConnectionError;
use Templite\Cms\Services\Ai\Gateway\AssistantCatalog;
use Templite\Cms\Services\Ai\Gateway\StrictJson;
use Templite\Cms\Services\Ai\Tools\ToolRegistry;
use Templite\Cms\Services\GlobalFieldsResolver;

/** A signed command is a proposal. Only the author's local review endpoint can commit it. */
final class SharedChanges
{
    private const LABELS = [
        'create_action' => 'Создать PHP-действие', 'update_action_code' => 'Обновить PHP-действие',
        'delete_settings_node' => 'Удалить узел настроек', 'upload_media_from_url' => 'Импортировать файл',
        'add_cdn_library' => 'Установить библиотеку',
        'add_block_field' => 'Добавить поле блока', 'update_block_field' => 'Изменить поле блока',
        'add_template_field' => 'Добавить поле шаблона', 'create_block_preset' => 'Создать пресет',
        'update_block_preset' => 'Изменить пресет', 'create_media_folder' => 'Создать папку',
        'update_media_file' => 'Изменить файл',
        'apply_settings_layout' => 'Настроить вкладку и поля', 'update_settings_field' => 'Изменить глобальное поле',
        'set_global_values' => 'Изменить общие значения',
        'attach_library' => 'Изменить подключение библиотеки', 'attach_action' => 'Изменить привязку действия',
    ];

    public function allowed(Manager $manager, string $name, array $args = []): bool
    {
        if (! isset(self::LABELS[$name]) || ! $manager->is_active || ! $manager->hasPermission('ai.use')
            || ! in_array($name, config('templite-ai.assistant_tools', []), true)) {
            return false;
        }
        if (in_array($name, ['create_action', 'update_action_code', 'upload_media_from_url', 'add_cdn_library'], true)
            && ! config('templite-ai.isolation')) {
            return false;
        }
        $extra = match ($name) {
            'create_action' => ['actions.view', 'actions.code', 'ai.apply_code'],
            'update_action_code' => ['actions.view', 'actions.code', 'ai.apply_code', 'blocks.view', 'pages.view'],
            'add_cdn_library' => ['blocks.view', 'blocks.code', 'ai.apply_code'],
            'delete_settings_node' => ['settings.view'],
            'create_media_folder', 'update_media_file', 'upload_media_from_url' => ['media.view'],
            'set_global_values', 'apply_settings_layout', 'update_settings_field' => ['settings.view'],
            'add_template_field' => ['templates.view', 'pages.view'],
            'attach_action' => ['blocks.view', 'actions.view', 'actions.code', 'ai.apply_code', 'pages.view'],
            'attach_library' => ($args['target'] ?? '') === 'template'
                ? ['templates.view', 'templates.edit', 'templates.code', 'ai.apply_code', 'pages.view']
                : ['blocks.view', 'blocks.code', 'ai.apply_code', 'pages.view'],
            default => ['blocks.view', 'pages.view'],
        };
        foreach ([AssistantCatalog::TOOLS[$name][0], ...$extra] as $permission) {
            if (! $manager->hasPermission($permission)) {
                return false;
            }
        }

        return true;
    }

    public function record(Manager $manager, AiRun $run, array $call): array
    {
        $name = $call['function']['name'];
        $input = StrictJson::object($call['function']['arguments'], 8);
        if (! $input || ! AssistantCatalog::valid($name, $input) || $manager->id !== $run->manager_id
            || ($run->context['profile'] ?? null) !== 'assistant' || ! in_array($name, $run->context['tools'] ?? [], true)) {
            throw new ConnectionError('GRANT_DENIED');
        }
        $args = json_decode($call['function']['arguments'], true, flags: JSON_THROW_ON_ERROR);
        if (! $this->allowed($manager, $name, $args)) {
            throw new ConnectionError('ACCESS_DENIED');
        }
        if (in_array($name, ['create_action', 'update_action_code'], true) && isset($args['code'])) {
            $args['code'] = ActionChanges::document($args['code']);
        }
        if ($name === 'upload_media_from_url') {
            $links = isset($run->context['media_links']) ? json_decode(Crypt::decryptString($run->context['media_links']), true, flags: JSON_THROW_ON_ERROR) : [];
            $args['url'] = $links[$args['url']] ?? throw new ConnectionError('IMPORT_REJECTED');
        }
        if ($name === 'add_cdn_library') {
            $args = app(AssetImport::class)->resolve($args);
        }
        $snapshot = $this->snapshot($name, $args);
        $meta = in_array($name, ['create_action', 'update_action_code'], true) ? app(ActionChanges::class)->inspect($args) : [];
        $set = AiChangeSet::create([
            'run_id' => $run->id, 'command_id' => $call['id'], 'status' => AiChangeSet::PENDING,
            'base' => ['kind' => 'shared', 'name' => $name, 'revision' => $snapshot['revision'], 'inspection' => $meta,
                'editor' => match ($name) {
                    'update_action_code' => EditorTransfer::identify($run, 'action', $args['action_id']),
                    'set_global_values' => EditorTransfer::identify($run, 'settings', null),
                    default => null,
                }],
            'changes' => [$args],
        ]);

        return ['kind' => 'shared', 'change_set_id' => $set->id, 'name' => self::LABELS[$name], 'tool' => $name];
    }

    public function review(Manager $author, int $id, ?string $decision, ?string $version): array
    {
        return DB::transaction(function () use ($author, $id, $decision, $version) {
            $manager = Manager::lockForUpdate()->findOrFail($author->id);
            $set = AiChangeSet::lockForUpdate()->findOrFail($id);
            $run = $set->run()->where('manager_id', $manager->id)->lockForUpdate()->firstOrFail();
            abort_unless($run->connection_id && $run->session()->where('manager_id', $manager->id)->exists()
                && ($run->context['profile'] ?? null) === 'assistant' && $set->base['kind'] === 'shared', 404);
            $name = $set->base['name'];
            $args = $set->changes[0];
            if (! $this->allowed($manager, $name, $args) || ! in_array($name, $run->context['tools'], true)
                || ! filter_var(CmsConfig::where('key', 'ai.enabled')->value('value'), FILTER_VALIDATE_BOOLEAN)) {
                throw new ConnectionError('ACCESS_DENIED');
            }
            if ($run->status !== AiRun::COMPLETED || $run->cancel_requested_at) {
                throw new ConnectionError('REVIEW_UNAVAILABLE');
            }

            if ($set->status === AiChangeSet::STAGED && $decision === 'stage') {
                return EditorTransfer::receipt($set);
            }
            $result = ['name' => self::LABELS[$name], 'editor' => $set->base['editor'] ?? null, 'tool' => $name, 'arguments' => $args, 'status' => $set->status];
            if ($set->recovery && $set->status === AiChangeSet::APPLIED && in_array($decision, [null, 'restore'], true)) {
                $revision = $this->afterRevision($name, $args);
                $matches = hash_equals($set->recovery['revision'], $revision);
                $token = hash('sha256', serialize([$id, 'restore', $revision]));
                if ($decision === null) {
                    return $result + ['can_restore' => $matches, 'version' => $token];
                }
                if (! $matches || ! hash_equals($token, (string) $version)) {
                    throw new ConnectionError('REVIEW_CHANGED');
                }
                $backup = json_decode(Crypt::decryptString($set->recovery['backup']), true, flags: JSON_THROW_ON_ERROR);
                $handler = $name === 'delete_settings_node' ? app(SettingsDeletion::class) : app(ActionChanges::class);
                $channel = app(ActionChannel::class);
                $channel->enter(ActionChannel::ASSISTANT, $run->id);
                try {
                    $handler->restore($args, $backup);
                } finally {
                    $channel->leave();
                }
                $set->forceFill(['status' => AiChangeSet::RESTORED, 'recovery' => null])->save();

                return ['status' => AiChangeSet::RESTORED] + $result;
            }
            if ($set->status !== AiChangeSet::PENDING) {
                abort_if($decision && ! (($decision === 'apply' && $set->status === AiChangeSet::APPLIED)
                    || ($decision === 'discard' && $set->status === AiChangeSet::DISCARDED)
                    || ($decision === 'restore' && $set->status === AiChangeSet::RESTORED)), 409);

                return $result;
            }
            $snapshot = $this->snapshot($name, $args);
            $current = hash('sha256', serialize([$id, $snapshot['revision'], $set->changes]));
            $changed = $snapshot['revision'] !== $set->base['revision'];
            if ($decision === null) {
                $result['status'] = $changed ? 'conflict' : $set->status;

                return $result + ['inspection' => $set->base['inspection'] ?? [], 'version' => $current, 'target' => $snapshot['target'], 'pages' => $snapshot['pages'], 'before' => $snapshot['before']];
            }
            if (! hash_equals($current, (string) $version) || ($changed && $decision !== 'discard')) {
                throw new ConnectionError('REVIEW_CHANGED');
            }
            if ($decision === 'stage') {
                return EditorTransfer::stage($run, $set);
            }
            if ($decision === 'apply' && isset($set->base['editor'])) {
                throw new ConnectionError('REVIEW_CHANGED');
            }
            if ($decision === 'discard') {
                $set->update(['status' => AiChangeSet::DISCARDED]);
            } else {
                abort_unless($decision === 'apply', 422);
                // The model cannot provide confirm, even when a global preset has consumers.
                if ($name === 'update_block_preset') {
                    $args['confirm'] = true;
                }
                $channel = app(ActionChannel::class);
                $channel->enter(ActionChannel::ASSISTANT, $run->id);
                try {
                    $outcome = match ($name) {
                        'delete_settings_node' => app(SettingsDeletion::class)->apply($args),
                        'create_action','update_action_code' => app(ActionChanges::class)->apply($args, $set->base['inspection']),
                        'upload_media_from_url' => app(AssetImport::class)->media($args),
                        'add_cdn_library' => app(AssetImport::class)->library($args),
                        default => app(ToolRegistry::class)->execute($name, $args, null),
                    };
                } finally {
                    $channel->leave();
                }
                if (isset($outcome['error'])) {
                    throw new ConnectionError('SHARED_INVALID');
                }
                if (in_array($name, ['delete_settings_node', 'update_action_code'], true)) {
                    $set->recovery = ['revision' => $this->afterRevision($name, $args),
                        'backup' => Crypt::encryptString(json_encode($outcome, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))];
                }
                $set->update(['status' => AiChangeSet::APPLIED]);
            }
            $result['status'] = $set->status;

            return $result;
        });
    }

    private function afterRevision(string $name, array $args): string
    {
        return $name === 'delete_settings_node' ? app(SettingsDeletion::class)->revision() : app(ActionChanges::class)->snapshot($args)['revision'];
    }

    /** Fingerprints stay in the local journal. No snapshots of unrelated file data or credentials. */
    private function snapshot(string $name, array $args): array
    {
        if ($name === 'delete_settings_node') {
            return app(SettingsDeletion::class)->snapshot($args);
        }
        if (in_array($name, ['create_action', 'update_action_code'], true)) {
            return app(ActionChanges::class)->snapshot($args);
        }
        if (in_array($name, ['upload_media_from_url', 'add_cdn_library'], true)) {
            return app(AssetImport::class)->snapshot($args);
        }
        $state = $pages = $before = [];
        if (in_array($name, ['apply_settings_layout', 'update_settings_field'], true)) {
            $target = 'Структура общих настроек';
            $state[] = GlobalFieldPage::orderBy('id')->lockForUpdate()->get()->toArray();
            $state[] = GlobalFieldSection::orderBy('id')->lockForUpdate()->get()->toArray();
            $fields = GlobalField::orderBy('id')->lockForUpdate()->get();
            $state[] = $fields->toArray();
            if ($name === 'update_settings_field') {
                $field = $fields->firstWhere('id', $args['field_id']) ?? throw new ConnectionError('SHARED_INVALID');
                $before = $field->only(['name', 'key', 'type', 'global_field_section_id', 'order']);
                $state[] = $field->values()->orderBy('id')->lockForUpdate()->get()->toArray();
            } else {
                $target .= ' · '.$args['page']['name'];
                $before = ['fields' => $fields->map->only(['name', 'key', 'type'])->all()];
            }
        } elseif ($name === 'set_global_values') {
            $target = 'Общие настройки всего сайта';
            $keys = array_keys($args['values']);
            $fields = GlobalField::whereNull('parent_id')->whereIn('key', $keys)->orderBy('id')->lockForUpdate()->get();
            if (! $keys || $fields->count() !== count($keys)) {
                throw new ConnectionError('SHARED_INVALID');
            }
            foreach ($fields as $field) {
                if (! AssistantCatalog::valid('get_global_value', (object) ['key' => $field->key])) {
                    throw new ConnectionError('ACCESS_DENIED');
                }
                $state[] = $field->load('allChildren')->toArray();
                $before[$field->key] = app(GlobalFieldsResolver::class)->resolveField($field);
            }
        } elseif ($name === 'create_media_folder' || $name === 'update_media_file') {
            $target = 'Медиатека';
            $folderId = $args['parent_id'] ?? $args['folder_id'] ?? null;
            if ($folderId) {
                $folder = FileFolder::lockForUpdate()->findOrFail($folderId);
                $target .= ' / '.$folder->name;
                $state[] = $folder->getRawOriginal();
            }
            if (isset($args['file_id'])) {
                $file = File::approved()->lockForUpdate()->findOrFail($args['file_id']);
                $state[] = $file->getRawOriginal();
                $before = $file->only(['name', 'alt', 'title', 'folder_id']);
                $target .= ' · '.$file->name;
            }
        } else {
            $template = $name === 'add_template_field' || ($args['target'] ?? '') === 'template';
            $id = $args['block_id'] ?? $args['target_id'] ?? $args['template_id'] ?? null;
            if ($name === 'update_block_field') {
                $field = BlockField::where('fieldable_type', 'block')->lockForUpdate()->findOrFail($args['field_id']);
                $id = $field->fieldable_id;
                $before = $field->only(['name', 'key', 'type', 'hint']);
            }
            if ($name === 'update_block_preset') {
                $preset = BlockPreset::lockForUpdate()->findOrFail($args['preset_id']);
                $id = $preset->block_id;
                $before = $preset->only(['name', 'description', 'type', 'is_default', 'data']);
            }
            $model = $template ? TemplatePage::lockForUpdate()->findOrFail($id) : Block::lockForUpdate()->findOrFail($id);
            $target = ($template ? 'Шаблон' : 'Блок').' «'.$model->name.'»';
            $state[] = $model->getRawOriginal();
            $state[] = $model->fields()->orderBy('id')->lockForUpdate()->get()->toArray();
            if (! $template) {
                $state[] = $model->presets()->orderBy('id')->lockForUpdate()->get()->toArray();
            }
            if (isset($args['from_page_block_id'])) {
                $item = PageBlock::where('block_id', $id)->lockForUpdate()->findOrFail($args['from_page_block_id']);
                $state[] = $item->getRawOriginal();
                $before = ['source' => $item->data];
            }
            if ($name === 'attach_library') {
                $library = Library::lockForUpdate()->findOrFail($args['library_id']);
                $target .= ' · '.$library->name;
                $state[] = $library->load('files')->toArray();
                $before = ['libraries' => $model->libraries()->get()->modelKeys()];
            }
            if ($name === 'attach_action') {
                $action = Action::lockForUpdate()->findOrFail($args['action_id']);
                $target .= ' · '.$action->name;
                $state[] = $action->getRawOriginal();
                $state[] = $model->blockActions()->orderBy('id')->lockForUpdate()->get()->toArray();
                $before = ['actions' => $model->blockActions()->pluck('action_id')->all()];
            }
            $pages = $template ? Page::where('template_page_id', $id)->orderBy('id')->lockForUpdate()->pluck('id')->all()
                : PageBlock::where('block_id', $id)->when(isset($preset), fn ($q) => $q->where('preset_id', $args['preset_id']))
                    ->orderBy('id')->lockForUpdate()->pluck('page_id', 'id')->all();
        }
        $revision = hash('sha256', serialize([$target, $pages, $before, $state]));

        return compact('revision', 'target', 'pages', 'before');
    }
}
