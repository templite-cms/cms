<?php

namespace Templite\Cms\Services\Ai\Changes;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Templite\Cms\Jobs\ProcessImage;
use Templite\Cms\Models\AiChangeSet;
use Templite\Cms\Models\AiRun;
use Templite\Cms\Models\File;
use Templite\Cms\Models\FileFolder;
use Templite\Cms\Models\Manager;
use Templite\Cms\Models\PageBlock;
use Templite\Cms\Services\Ai\Connections\AccountApi;
use Templite\Cms\Services\Ai\Connections\ConnectionError;
use Templite\Cms\Services\Ai\EditorContext;
use Templite\Cms\Services\Ai\Gateway\AssistantCatalog;
use Templite\Cms\Services\Ai\Gateway\AssistantProfile;
use Templite\Cms\Services\Ai\Gateway\GatewayContext;
use Templite\Cms\Services\Ai\Gateway\ImagePng;
use Templite\Cms\Services\Ai\Gateway\StrictJson;
use Templite\Cms\Services\Ai\Runs\EditorOpStore;
use Templite\Cms\Services\Ai\Tools\UpdateBlockTool;
use Templite\Cms\Services\FileService;

final class ImageReviews
{
    public function record(Manager $manager, AiRun $run, array $call): array
    {
        $args = StrictJson::object($call['function']['arguments'], 4);
        if (! $args || ! AssistantCatalog::valid('generate_image', $args)
            || ! in_array('generate_image', $run->context['tools'], true) || $run->manager_id !== $manager->id) {
            throw new ConnectionError('GRANT_DENIED');
        }
        app(GatewayContext::class)->check($args);
        $prompt = trim($args->prompt);
        $constraints = ' Без людей, лиц, надписей, логотипов и QR-кодов.';
        if (mb_strlen($prompt.$constraints) <= 500 && ! preg_match('~без людей.{0,30}(?:текст|надпис)~iu', $prompt)) {
            $prompt .= $constraints;
        }
        $base = [
            'kind' => 'image', 'prompt' => $prompt, 'name' => trim($args->name ?? '') ?: 'Иллюстрация',
            'alt' => trim($args->alt ?? ''), 'folder_id' => $args->folder_id ?? null,
        ];
        $pageId = $run->context['editor']['page_id'] ?? null;
        $task = $run->session->messages()->findOrFail($run->message_id)->content;
        // Для новой страницы допустим только блок, добавленный в созданный этим же ходом черновик.
        $draft = $this->draftTarget($run, $args);
        if ($draft) {
            $base['draft'] = true;
            $pageId = $draft;
        }
        // «Первый экран» означает первый экземпляр по порядку, а не первый ID типа.
        if (! $draft && $pageId && preg_match('~(?:постав|помест|встав|добав|установ|замен).{0,70}перв(?:ый|ом|ого) (?:блок|экран)~iu', $task)) {
            $first = PageBlock::where('page_id', $pageId)->orderBy('order')->orderBy('id')->first();
            $fields = $first?->block?->rootFields()->where('type', 'img')->pluck('key');
            if ($fields?->count() === 1 && ! $first->preset_id) {
                $args->page_block_id = $first->id;
                $args->field = $fields->first();
            } elseif (isset($args->page_block_id) && $args->page_block_id !== $first?->id) {
                throw new ConnectionError('PAGE_CHANGED');
            }
        }
        if (isset($args->page_block_id)) {
            $base += ['page_id' => $pageId,
                'page_block_id' => $args->page_block_id, 'field' => $args->field];
            $base['revision'] = $this->revision($manager, $base);
        }
        $this->check($manager, $base);
        $set = AiChangeSet::create([
            'run_id' => $run->id, 'command_id' => $call['id'], 'base' => $base,
            'changes' => [], 'status' => AiChangeSet::PENDING,
        ]);

        return ['change_set_id' => $set->id] + array_diff_key($base, ['revision' => true]);
    }

    public function siteOffer(Manager $manager, AiChangeSet $site, array $record, array $entry): int
    {
        $base = [
            'kind' => 'image', 'site_id' => $site->id, 'draft' => true, 'page_id' => $record['page_id'],
            'page_block_id' => $record['blocks']['content'], 'field' => 'image', 'folder_id' => null,
            'name' => $entry['title'], 'alt' => $entry['alt'],
            'prompt' => $entry['photo'].' Без людей, лиц, надписей, логотипов и QR-кодов.',
        ];
        $base['revision'] = $this->revision($manager, $base);
        $this->check($manager, $base);

        return AiChangeSet::create([
            'run_id' => $site->run_id, 'command_id' => 'photo-'.$record['page_id'], 'base' => $base,
            'changes' => [], 'status' => AiChangeSet::PENDING,
        ])->id;
    }

    private function draftTarget(AiRun $run, \stdClass $args): ?int
    {
        $pages = [];
        $blocks = [];
        foreach (DB::table('cms_ai_command_results')->where('run_id', $run->id)->pluck('result') as $json) {
            $row = json_decode($json, true);
            $name = $row['name'] ?? '';
            if ($name !== 'create_page' && $name !== 'add_block_to_page') {
                continue;
            }
            $data = json_decode($row['text'], true);
            if ($name === 'create_page' && isset($data['page_id'])) {
                $pages[] = $data['page_id'];
            } elseif ($name === 'add_block_to_page' && isset($data['page_block_id'])) {
                $blocks[] = $data['page_block_id'];
            }
        }
        if (! $pages || ! $blocks) {
            return null;
        }
        $candidates = PageBlock::whereIn('page_id', $pages)->whereIn('id', $blocks)->whereNull('preset_id')
            ->when(isset($args->page_block_id), fn ($q) => $q->whereKey($args->page_block_id))
            ->whereHas('block.fields', fn ($q) => $q->whereNull('parent_id')->where('type', 'img'))->get();
        if ($candidates->count() !== 1) {
            return null;
        }
        $block = $candidates->first();
        $fields = $block->block->rootFields()->where('type', 'img')->pluck('key');
        if (! isset($args->field) && $fields->count() !== 1) {
            return null;
        }
        $args->page_block_id = $block->id;
        $args->field ??= $fields->first();

        return $block->page_id;
    }

    private function revision(Manager $manager, array $base): string
    {
        if ($base['draft'] ?? false) {
            if (! $manager->hasPermission('pages.create') || ! in_array('update_block_data', config('templite-ai.assistant_tools', []), true)) {
                throw new ConnectionError('ACCESS_DENIED');
            }
            app(AssistantProfile::class)->checkWrite('update_block_data', $base, []);
        }
        $block = PageBlock::where('page_id', $base['page_id'])->whereNull('preset_id')->find($base['page_block_id']);
        if (! $base['page_id'] || ! $manager->hasPermission('pages.edit') || ! $manager->hasPermission('pages.view')
            || ! $manager->hasPermission('blocks.view') || ! $block
            || ! $block->block?->rootFields()->where('type', 'img')->where('key', $base['field'])->exists()) {
            throw new ConnectionError('PAGE_CHANGED');
        }

        $alt = ($base['draft'] ?? false) ? ($block->data['alt'] ?? null) : null;

        return hash('sha256', serialize([$block->block_id, $block->data[$base['field']] ?? null, $alt]));
    }

    private function check(Manager $manager, array $base, bool $target = true): void
    {
        if (! in_array('generate_image', app(AssistantProfile::class)->context($manager, [])['tools'], true)) {
            throw new ConnectionError('ACCESS_DENIED');
        }
        if ($target && isset($base['site_id']) && ! AiChangeSet::whereKey($base['site_id'])->where('status', AiChangeSet::PENDING)->exists()) {
            throw new ConnectionError('REVIEW_CHANGED');
        }
        if ($target && isset($base['folder_id']) && ! FileFolder::whereKey($base['folder_id'])->exists()) {
            throw new ConnectionError('REVIEW_CHANGED');
        }
        if ($target && isset($base['field']) && $this->revision($manager, $base) !== $base['revision']) {
            throw new ConnectionError('PAGE_CHANGED');
        }
    }

    private function own(Manager $manager, int $id, string $kind, bool $lock = false): AiChangeSet
    {
        $set = AiChangeSet::whereHas('run', fn ($query) => $query->where('manager_id', $manager->id))
            ->when($lock, fn ($query) => $query->lockForUpdate())->findOrFail($id);
        $run = $set->run;
        abort_unless(($set->base['kind'] ?? null) === $kind && $run->connection_id
            && $run->session()->where('manager_id', $manager->id)->exists(), 404);
        if ($run->status !== AiRun::COMPLETED || $run->cancel_requested_at) {
            throw new ConnectionError('REVIEW_UNAVAILABLE');
        }

        return $set;
    }

    public function offer(Manager $manager, int $id, bool $lock = false): AiChangeSet
    {
        $set = $this->own($manager, $id, 'image', $lock);
        if ($set->status !== AiChangeSet::PENDING) {
            throw new ConnectionError('REVIEW_CHANGED');
        }
        $this->check($manager, $set->base);

        return $set;
    }

    public function description(AiRun $run): array
    {
        $offer = AiChangeSet::findOrFail($run->context['proposal_id']);
        if (($offer->base['kind'] ?? null) !== 'image' || $offer->status !== AiChangeSet::APPLIED
            || ($offer->recovery['run_id'] ?? null) !== $run->id || $offer->run->session_id !== $run->session_id
            || $offer->run->connection_id !== $run->connection_id || $offer->run->manager_id !== $run->manager_id) {
            throw new ConnectionError('GRANT_DENIED');
        }

        return $offer->base;
    }

    public function canAccess(Manager $manager, AiRun $run): bool
    {
        $this->check($manager, $this->description($run));

        return $run->context['installation'] === AccountApi::installation() && $run->context['profile'] === 'image';
    }

    public function store(AiRun $run, #[\SensitiveParameter] string $encoded): array
    {
        $base = ['kind' => 'image_review'] + $this->description($run);
        $set = AiChangeSet::create([
            'run_id' => $run->id, 'command_id' => 'image', 'base' => $base,
            'changes' => [Crypt::encryptString($encoded)], 'status' => AiChangeSet::PENDING,
        ]);

        return [
            'review_id' => $set->id, 'file_id' => 'pending_'.$set->id, 'name' => $base['name'],
            'url' => '/api/cms/ai/templite/images/'.$set->id.'/preview', 'prompt' => $base['prompt'],
            'aspect_ratio' => '1:1', 'field' => $base['field'] ?? null,
            ...array_intersect_key($base, ['site_id' => true]),
        ];
    }

    private function bytes(AiChangeSet $set): string
    {
        abort_unless($set->status === AiChangeSet::PENDING, 404);
        $encoded = Crypt::decryptString($set->changes[0]);
        if (! (new ImagePng)->valid($encoded)) {
            throw new ConnectionError('UNSAFE_OUTPUT');
        }

        return base64_decode($encoded, true);
    }

    public function preview(Manager $manager, int $id): string
    {
        $set = $this->own($manager, $id, 'image_review');
        $this->check($manager, $set->base, false);

        return $this->bytes($set);
    }

    public function decide(Manager $author, int $id, bool $accept): array
    {
        return DB::transaction(function () use ($author, $id, $accept) {
            $manager = Manager::lockForUpdate()->findOrFail($author->id);
            $set = $this->own($manager, $id, 'image_review', true);
            $status = $accept ? AiChangeSet::APPLIED : AiChangeSet::DISCARDED;
            $base = $set->base;
            $this->check($manager, $base, false);
            if ($set->status === $status) {
                return $set->recovery;
            }
            if ($set->status !== AiChangeSet::PENDING) {
                throw new ConnectionError('REVIEW_CHANGED');
            }

            if (! $accept && isset($base['site_id'])) {
                $offer = AiChangeSet::lockForUpdate()->findOrFail($set->run->context['proposal_id']);
                if (($offer->recovery['run_id'] ?? null) === $set->run_id) {
                    // A fresh user decision is still required. The rejected preview stays in the site total.
                    $offer->forceFill(['status' => AiChangeSet::PENDING, 'recovery' => null])->save();
                }
            }
            $result = ['accepted' => $accept];
            if ($accept) {
                $this->check($manager, $base);
                $file = $this->upload($set);
                $result += ['file_id' => $file->id, 'url' => $file->url];
                if ($base['draft'] ?? false) {
                    $block = PageBlock::lockForUpdate()->findOrFail($base['page_block_id']);
                    $data = $block->data ?? [];
                    $data[$base['field']] = $file->id;
                    if ($file->alt && $block->block->rootFields()->where('key', 'alt')->where('type', 'text')->exists()) {
                        $data['alt'] = $file->alt;
                    }
                    $saved = app(UpdateBlockTool::class)->execute(['page_block_id' => $block->id, 'data' => $data], null);
                    if (($saved['status'] ?? null) !== 'updated') {
                        throw new ConnectionError('PAGE_CHANGED');
                    }
                    $result['draft_page_id'] = $base['page_id'];
                } elseif (isset($base['field'])) {
                    $op = ['op' => 'update_block', 'payload' => [
                        'page_block_id' => $base['page_block_id'], 'data' => [$base['field'] => $file->id],
                    ]];
                    $record = app(EditorOpStore::class)->record($set->run, new EditorContext('page', $base['page_id']), $op);
                    $result['editor_op'] = $op + ['op_id' => $record->id, 'target' => ['type' => 'page', 'id' => (string) $base['page_id']]];
                }
            }
            $set->forceFill(['changes' => [], 'status' => $status, 'recovery' => $result])->save();
            $set->run->session->messages()->whereKey($set->run->assistant_message_id)->update([
                'content' => $accept ? 'Изображение принято в медиатеку. file_id='.$result['file_id'] : 'Изображение отклонено и удалено.',
            ]);

            return $result;
        });
    }

    private function upload(AiChangeSet $set): File
    {
        $bytes = $this->bytes($set);
        $path = tempnam(sys_get_temp_dir(), 'cms_ai_');
        if ($path === false) {
            throw new ConnectionError('IMPORT_REJECTED');
        }
        try {
            if (file_put_contents($path, $bytes) !== strlen($bytes)) {
                throw new ConnectionError('IMPORT_REJECTED');
            }
            $base = $set->base;
            $name = Str::limit(Str::slug($base['name']), 90, '') ?: 'image';
            $upload = new UploadedFile($path, $name.'.png', 'image/png', null, true);
            $file = app(FileService::class)->upload($upload, $base['folder_id']);
            DB::afterRollBack(static fn () => Storage::disk('public')->delete($file->path));
            if (! Storage::disk('public')->exists($file->path)) {
                throw new ConnectionError('IMPORT_REJECTED');
            }
            $file->update(['name' => $base['name'], 'alt' => $base['alt']]);
            ProcessImage::dispatch($file->id)->afterCommit();

            return $file;
        } finally {
            unlink($path);
        }
    }
}
