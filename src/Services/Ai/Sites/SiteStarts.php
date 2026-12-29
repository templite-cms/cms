<?php

namespace Templite\Cms\Services\Ai\Sites;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Templite\Cms\Models\AiChangeSet;
use Templite\Cms\Models\AiRun;
use Templite\Cms\Models\Manager;
use Templite\Cms\Services\Ai\ChatHistory;
use Templite\Cms\Services\Ai\Connections\AccountApi;
use Templite\Cms\Services\Ai\Connections\ConnectionError;
use Templite\Cms\Services\Ai\Connections\Payers;
use Templite\Cms\Services\Ai\Connections\RunGrants;
use Templite\Cms\Services\Ai\Runs\AiRunDispatcher;
use Templite\Cms\Services\Ai\Runs\RunFinalizer;
use Templite\Cms\Services\Ai\Runs\RunWatchdog;

final readonly class SiteStarts
{
    public function __construct(private SitePlans $plans, private Payers $payers, private ChatHistory $history) {}

    public function estimate(Request $request, int $id, string $version): array
    {
        $author = $request->user();
        $set = $this->plans->own($author, $id);
        $payer = $set->run->connection_id;
        if ($request->session()->get('templite_ai.payer') !== $payer) {
            throw new ConnectionError('PAYER_CHANGED');
        }
        $view = $this->plans->checkStart($author, $set, $version);
        $remaining = count($view['pages']) - $view['done'];
        $length = max(array_map(fn ($i) => mb_strlen(SiteBrief::page($set->base, $i)), range($view['done'], count($view['pages']) - 1)));
        $quote = $this->payers->estimate($author, $payer, $length, chat: true);
        $count = count(array_column($set->base['pages'], 'photo'));
        $images = $count ? $count * $this->payers->estimate($author, $payer, 400, image: true)['max_mu'] : 0;
        // The common ceiling survives a temporarily low connection balance. Only the current text reserve shrinks.
        $amount = $view['max_mu'] ?? $view['spent_mu'] + $quote['max_mu'] + $images;
        $text = min($quote['max_mu'], $amount - $view['spent_mu'] - $images, $quote['available_mu'] - $images);
        if ($text < 1) {
            throw new ConnectionError('BUDGET_EXCEEDED');
        }
        $result = [
            'estimate_id' => $quote['estimate_id'], 'expires_at' => $quote['expires_at'], 'connection_id' => $payer,
            'price_version' => $quote['price_version'], 'max_mu' => $amount, 'text_mu' => $text,
            'low_mu' => min($amount, $view['spent_mu'] + $images + $remaining * $quote['low_mu']),
            'high_mu' => $amount, 'available_mu' => $quote['available_mu'],
            'images_mu' => $images, 'owner_hint' => $quote['owner_hint'], 'version' => $version,
        ];
        $request->session()->put('templite_ai.site.'.$id, $result + ['manager_id' => $author->id]);

        return $result;
    }

    public function start(Request $request, int $id, array $input): AiRun
    {
        $payer = $input['connection_id'];
        if ($request->session()->get('templite_ai.payer') !== $payer) {
            throw new ConnectionError('PAYER_CHANGED');
        }
        $quote = $request->session()->get('templite_ai.site.'.$id);
        $fingerprint = hash('sha256', serialize(['site', $id, $payer, $input['version'], $input['estimate_id'], $input['max_mu'], $input['through']]));
        [$run, $created] = DB::transaction(function () use ($request, $input, $payer, $quote, $fingerprint, $id) {
            $author = Manager::lockForUpdate()->findOrFail($request->user()->id);
            if ($existing = $this->history->findTurnByRequest($author->id, $input['request_id'])) {
                if (($existing->context['confirmation'] ?? null) !== $fingerprint) {
                    throw new ConnectionError('REQUEST_CONFLICT');
                }

                return [$existing, false];
            }
            $set = $this->plans->own($author, $id, true);
            if (! $quote || $quote['manager_id'] !== $author->id || $quote['connection_id'] !== $payer
                || $quote['version'] !== $input['version'] || $quote['estimate_id'] !== $input['estimate_id']
                || $set->run->connection_id !== $payer || $input['max_mu'] > $quote['max_mu']
                || strtotime($quote['expires_at']) <= now()->timestamp) {
                throw new ConnectionError('ESTIMATE_EXPIRED');
            }
            $view = $this->plans->checkStart($author, $set, $quote['version']);
            if ($input['through'] <= $view['done'] || $input['through'] > count($view['pages'])) {
                throw new ConnectionError('INVALID_REQUEST');
            }
            $reserve = min($quote['text_mu'], $input['max_mu'] - $view['spent_mu'] - $quote['images_mu']);
            if ($reserve < 1 || ($view['max_mu'] !== null && $view['max_mu'] !== $input['max_mu'])) {
                throw new ConnectionError('BUDGET_EXCEEDED');
            }
            $session = $this->history->forPayer($author->id, $set->run->session_id, $payer, lock: true);
            $run = $this->history->startTurn($session, 'Собрать сайт «'.$view['brand'].'» до страницы '.$input['through'], $input['request_id'], [
                'installation' => AccountApi::installation(), 'profile' => 'site', 'catalog_version' => 'cms-2',
                'site_id' => $id, 'through' => $input['through'], 'max_mu' => $reserve,
                'price_version' => $quote['price_version'], 'confirmation' => $fingerprint,
            ]);
            if (! $run->wasRecentlyCreated) {
                throw new ConnectionError('REQUEST_CONFLICT');
            }
            $run->forceFill(['connection_id' => $payer])->save();
            $state = $set->changes;
            $state['max_mu'] ??= $input['max_mu'];
            $state['runs'][] = $run->id;
            $set->update(['changes' => $state]);

            return [$run, true];
        }, 3);
        if ($created) {
            $request->session()->forget('templite_ai.site.'.$id);
            try {
                app(RunGrants::class)->issue($run, $payer, $quote['estimate_id'], $run->context['max_mu'], $this->plans->canAccess(...));
            } catch (ConnectionError $e) {
                app(RunFinalizer::class)->finalize($run, AiRun::FAILED, ['code' => $e->reason, 'message' => $e->getMessage()]);
                throw $e;
            }
        }
        app(RunWatchdog::class)->reapSession($run->session_id);
        app(AiRunDispatcher::class)->startNext($run->session_id);

        return $run->refresh();
    }

    /** Serialize image and text reservations on the same plan, even across tabs. */
    public function attachImage(Manager $author, AiChangeSet $offer, AiRun $run): void
    {
        $set = $this->plans->own($author, $offer->base['site_id'], true);
        $view = $this->plans->review($author, $set);
        if (! $view['links_ok'] || ! $view['can_cancel'] || $set->run_id !== $offer->run_id
            || ! in_array($offer->id, array_column($set->changes['results'], 'offer_id'), true)) {
            throw new ConnectionError('REVIEW_CHANGED');
        }
        if ($view['max_mu'] < $view['spent_mu'] + $run->context['max_mu']) {
            throw new ConnectionError('BUDGET_EXCEEDED');
        }
        $state = $set->changes;
        $state['runs'][] = $run->id;
        $set->update(['changes' => $state]);
    }
}
