<?php

namespace Templite\Cms\Services\Ai\Sites;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Templite\Cms\Http\Controllers\Api\PageController;
use Templite\Cms\Models\AiChangeSet;
use Templite\Cms\Models\AiRun;
use Templite\Cms\Models\BlockType;
use Templite\Cms\Models\File;
use Templite\Cms\Models\Manager;
use Templite\Cms\Models\Page;
use Templite\Cms\Services\Ai\Changes\ImageReviews;
use Templite\Cms\Services\Ai\Changes\PageBlockDesign;
use Templite\Cms\Services\Ai\Connections\AccountApi;
use Templite\Cms\Services\Ai\Connections\ConnectionError;
use Templite\Cms\Services\Ai\Connections\Payers;
use Templite\Cms\Services\Ai\Gateway\AssistantProfile;

final readonly class SitePlans
{
    public function __construct(private SiteKit $kit) {}

    public function authorize(Manager $author, bool $photos = false): void
    {
        $tools = app(AssistantProfile::class)->context($author, [])['tools'];
        $needed = ['create_page', 'add_block_to_page', 'update_block_data', 'create_block_preset', 'propose_block_code'];
        if ($photos) {
            $needed[] = 'generate_image';
        }
        if (! PageBlockDesign::allowed($author) || ! $author->hasPermission('pages.create') || array_diff($needed, $tools)) {
            throw new ConnectionError('ACCESS_DENIED');
        }
    }

    public function propose(Manager $author, AiRun $run, array $plan): AiChangeSet
    {
        $this->authorize($author, (bool) array_column($plan['pages'], 'photo'));

        $task = $run->session->messages()->findOrFail($run->message_id)->content;
        $firstStop = SiteBrief::firstStop($task, count($plan['pages']));

        return AiChangeSet::create([
            'run_id' => $run->id, 'command_id' => 'site', 'base' => ['kind' => 'site', 'first_stop' => $firstStop] + $plan,
            'changes' => ['results' => [], 'runs' => []], 'status' => AiChangeSet::PENDING,
        ]);
    }

    public function own(Manager $author, int $id, bool $lock = false): AiChangeSet
    {
        $set = AiChangeSet::where('command_id', 'site')->whereHas('run', fn ($q) => $q->where('manager_id', $author->id))
            ->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($id);
        $run = $set->run;
        abort_unless(($set->base['kind'] ?? null) === 'site' && $run->connection_id
            && $run->session()->where('manager_id', $author->id)->exists(), 404);
        if (! $author->hasPermission('pages.view') || ! $author->hasPermission('blocks.view') || ! $author->hasPermission('ai.use')) {
            throw new ConnectionError('ACCESS_DENIED');
        }
        if ($run->status !== AiRun::COMPLETED || $run->cancel_requested_at || $run->context['installation'] !== AccountApi::installation()) {
            throw new ConnectionError('REVIEW_UNAVAILABLE');
        }

        return $set;
    }

    public function canAccess(Manager $author, AiRun $run): bool
    {
        $set = $this->own($author, $run->context['site_id']);
        $this->authorize($author, (bool) array_column($set->base['pages'], 'photo'));

        return $set->status === AiChangeSet::PENDING && $set->run->session_id === $run->session_id
            && $set->run->connection_id === $run->connection_id && $run->context['installation'] === AccountApi::installation()
            && in_array($run->id, $set->changes['runs'], true);
    }

    /** A closed turn may have outlived its worker. Reconcile only the counters, never replay the request. */
    public function reconcile(Manager $author, AiChangeSet $set): void
    {
        $runs = AiRun::whereIn('id', $set->changes['runs'])->whereNotIn('status', AiRun::ACTIVE)
            ->where('manager_id', $author->id)->where('connection_id', $set->run->connection_id)
            ->whereNotNull('remote_run_id')->where('usage->pending', true)->get();
        foreach ($runs as $run) {
            try {
                $charged = app(Payers::class)->settledCharge($author, $run->connection_id, $run->remote_run_id);
            } catch (ConnectionError) {
                continue;
            }
            if ($charged !== null && $charged >= $run->usage['charged_mu'] && $charged <= $run->context['max_mu']) {
                $run->update(['usage' => ['charged_mu' => $charged, 'pending' => false] + $run->usage]);
            }
        }
    }

    public function costs(AiChangeSet $set): array
    {
        $spent = $set->run->usage['charged_mu'];
        $pending = $active = false;
        $ids = $set->changes['runs'];
        $runs = AiRun::whereIn('id', $ids)->get();
        if (count($ids) !== $runs->count()) {
            throw new ConnectionError('OUTCOME_UNKNOWN');
        }
        foreach ($runs as $run) {
            $spent += $run->usage['charged_mu'] ?? 0;
            $active = $active || $run->isActive();
            $pending = $pending || ($run->usage['pending'] ?? false);
        }

        return [
            'planning_mu' => $set->run->usage['charged_mu'], 'spent_mu' => $spent, 'active' => $active, 'pending' => $pending,
            'max_mu' => $set->changes['max_mu'] ?? null,
        ];
    }

    public function review(Manager $author, AiChangeSet $set): array
    {
        $state = $set->changes;
        $costs = $this->costs($set);
        $pages = [];
        $photos = [];
        $valid = $this->kit->intact($set);
        $photosReady = true;
        $unchanged = true;
        $done = count($state['results']);
        foreach ($set->base['pages'] as $index => $entry) {
            $record = $state['results'][$index] ?? null;
            $page = $entry;
            if ($record) {
                $snapshot = $this->kit->snapshot($record);
                $data = $snapshot['data'] ?? [];
                $correct = $snapshot && $snapshot['structure'] === $record['structure']
                    && $snapshot['status'] === (int) ($set->status === AiChangeSet::APPLIED)
                    && $snapshot['url'] === $entry['url'] && $this->validContent($data);
                $valid = $valid && $correct;
                $page += [
                    'status' => $correct ? ($snapshot['status'] ? 'published' : 'ready') : 'changed',
                    'page_id' => $record['page_id'], 'blocks' => $record['blocks'], 'content' => $data,
                    'original' => $record['original'], 'charged_mu' => $record['charged_mu'],
                ];
                $unchanged = $unchanged && $data === $record['original'];
                if (isset($record['offer_id'])) {
                    $offer = AiChangeSet::findOrFail($record['offer_id']);
                    $page['image'] = ['change_set_id' => $offer->id, 'status' => $offer->status]
                        + array_diff_key($offer->base, ['revision' => true]);
                    $photo = $data['image'] ?? null;
                    $photosReady = $photosReady && $this->acceptedPhoto($offer, $photo)
                        && is_string($data['alt'] ?? null) && trim($data['alt']) !== '' && ! in_array($photo, $photos, true);
                    $photos[] = $photo;
                } elseif (! empty($data['image'])) {
                    $valid = false;
                }
            } else {
                $occupied = Page::where('url', $entry['url'])->exists();
                $valid = $valid && ! $occupied;
                $status = $costs['active'] && $index === $done ? 'building' : 'waiting';
                if ($index === $done && ! $costs['active'] && $state['runs']) {
                    $last = AiRun::find(end($state['runs']));
                    if ($last->status !== AiRun::COMPLETED) {
                        $status = 'interrupted';
                    }
                }
                $page['status'] = $occupied ? 'occupied' : $status;
            }
            $pages[] = $page;
        }
        $complete = $done === count($pages);
        $stop = $set->base['first_stop'] ?? count($pages);
        $open = $set->status === AiChangeSet::PENDING && ! $costs['active'] && ! $costs['pending'];
        $view = $costs + [
            'id' => $set->id, 'status' => $set->status, 'brand' => $set->base['brand'], 'footer' => $set->base['footer'],
            'connection_id' => $set->run->connection_id, 'pages' => $pages, 'done' => $done,
            'through' => $done < $stop ? $stop : count($pages),
            'conflict' => ! $valid, 'links_ok' => $complete && $valid, 'photos_ready' => $photosReady,
            'can_start' => $open && ! $complete && $valid, 'can_cancel' => $open,
            'can_publish' => $open && $valid && $complete && $photosReady && $author->hasPermission('pages.edit') && $author->hasPermission('ai.publish_site'),
            'can_undo' => $open && $done && $unchanged && $valid && $author->hasPermission('pages.delete'),
        ];

        return $view + ['version' => hash('sha256', serialize([$view, $state['runs']]))];
    }

    private function acceptedPhoto(AiChangeSet $offer, mixed $photo): bool
    {
        if (! is_int($photo) || $offer->status !== AiChangeSet::APPLIED) {
            return false;
        }
        $review = AiChangeSet::where('run_id', $offer->recovery['run_id'])->where('command_id', 'image')
            ->where('status', AiChangeSet::APPLIED)->lockForUpdate()->first();

        return ($review?->recovery['file_id'] ?? null) === $photo && File::whereKey($photo)->where('ai_pending', false)->exists();
    }

    private function validContent(array $data): bool
    {
        foreach (['section', 'heading', 'lead', 'details'] as $key) {
            if (! is_string($data[$key] ?? null) || trim($data[$key]) === '') {
                return false;
            }
        }

        return ! array_diff(array_keys($data), ['section', 'heading', 'lead', 'details', 'image', 'alt'])
            && (! isset($data['alt']) || is_string($data['alt']));
    }

    public function checkStart(Manager $author, AiChangeSet $set, string $version): array
    {
        $this->authorize($author, (bool) array_column($set->base['pages'], 'photo'));
        if (! BlockType::exists() && ! $author->hasPermission('block_types.create')) {
            throw new ConnectionError('NO_BLOCK_CATEGORY');
        }
        $view = $this->review($author, $set);
        if (! $view['can_start'] || ! hash_equals($view['version'], $version)) {
            throw new ConnectionError('REVIEW_CHANGED');
        }

        return $view;
    }

    /** The result and the page with all three blocks share the same commit. */
    public function savePage(Manager $author, AiRun $run, int $index, array $copy, int $charge): void
    {
        $set = $this->own($author, $run->context['site_id'], true);
        $state = $set->changes;
        $entry = $set->base['pages'][$index] ?? throw new ConnectionError('REVIEW_CHANGED');
        if ($set->status !== AiChangeSet::PENDING || ! in_array($run->id, $state['runs'], true)
            || $index >= $run->context['through'] || count($state['results']) !== $index || Page::where('url', $entry['url'])->exists()) {
            throw new ConnectionError('PAGE_CHANGED');
        }
        $state['kit'] ??= $this->kit->prepare($author, $set);
        $set->changes = $state;
        if (! $this->kit->intact($set)) {
            throw new ConnectionError('REVIEW_CHANGED');
        }
        $record = $this->kit->create($state['kit'], $entry, $copy);
        if (isset($entry['photo'])) {
            $record['offer_id'] = app(ImageReviews::class)->siteOffer($author, $set, $record, $entry);
        }
        $state['results'][] = $record + ['charged_mu' => $charge];
        $set->update(['changes' => $state]);
    }

    public function decide(Manager $manager, int $id, string $version, string $decision): array
    {
        return DB::transaction(function () use ($manager, $id, $version, $decision) {
            $author = Manager::lockForUpdate()->findOrFail($manager->id);
            $set = $this->own($author, $id, true);
            $view = $this->review($author, $set);
            if (($decision === 'publish' && (! $author->hasPermission('ai.publish_site') || ! $author->hasPermission('pages.edit')))
                || ($decision === 'undo' && ! $author->hasPermission('pages.delete'))) {
                throw new ConnectionError('ACCESS_DENIED');
            }
            if (! hash_equals($view['version'], $version) || ! ($view['can_'.$decision] ?? false)) {
                throw new ConnectionError('REVIEW_CHANGED');
            }
            $ids = array_column($set->changes['results'], 'page_id');
            if ($decision === 'undo' && Page::whereIn('parent_id', $ids)->lockForUpdate()->exists()) {
                throw new ConnectionError('REVIEW_CHANGED');
            }
            if ($decision !== 'cancel') {
                $request = Request::create('/api/cms/pages/bulk', 'POST', [
                    'action' => $decision === 'publish' ? 'status' : 'delete', 'ids' => $ids, 'status' => 1,
                ]);
                $response = app(PageController::class)->bulk($request);
                if (! $response->isSuccessful()) {
                    throw new ConnectionError('REVIEW_CHANGED');
                }
            }
            $set->update(['status' => $decision === 'publish' ? AiChangeSet::APPLIED : AiChangeSet::DISCARDED]);

            return $this->review($author, $set);
        }, 3);
    }
}
