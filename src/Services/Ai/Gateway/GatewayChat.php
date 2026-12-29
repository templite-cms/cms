<?php

namespace Templite\Cms\Services\Ai\Gateway;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Templite\Cms\Models\AiChangeSet;
use Templite\Cms\Models\AiRun;
use Templite\Cms\Models\Manager;
use Templite\Cms\Services\Ai\Changes\AssetImport;
use Templite\Cms\Services\Ai\Changes\ImageReviews;
use Templite\Cms\Services\Ai\Connections\AccountApi;
use Templite\Cms\Services\Ai\ChatHistory;
use Templite\Cms\Services\Ai\Connections\ConnectionError;
use Templite\Cms\Services\Ai\Connections\Payers;
use Templite\Cms\Services\Ai\Connections\RunGrants;
use Templite\Cms\Services\Ai\Runs\AiRunDispatcher;
use Templite\Cms\Services\Ai\Runs\RunFinalizer;
use Templite\Cms\Services\Ai\Runs\RunWatchdog;
use Templite\Cms\Services\Ai\Sites\SiteBrief;
use Templite\Cms\Services\Ai\Sites\SitePlans;
use Templite\Cms\Services\Ai\Sites\SiteStarts;

final readonly class GatewayChat
{
    public function __construct(
        private CoffeeProfile $profile,
        private AssistantProfile $assistant,
        private GatewayContext $gateway,
        private Payers $payers,
        private BudgetDrafts $drafts,
        private ChatHistory $history,
        private RunGrants $grants,
        private RunWatchdog $watchdog,
        private AiRunDispatcher $dispatcher,
        private RunFinalizer $finalizer,
    ) {}

    public function imageEstimate(Request $request, int $id): array
    {
        $manager = $request->user();
        $set = app(ImageReviews::class)->offer($manager, $id);
        $quote = $this->payers->estimate($manager, $set->run->connection_id, mb_strlen($set->base['prompt']), image: true);
        $request->session()->put('templite_ai.image.'.$id, $quote + ['manager_id' => $manager->id]);

        return $quote;
    }

    public function image(Request $request, int $id, array $input): AiRun
    {
        $manager = $request->user();
        $payer = $input['connection_id'];
        if ($request->session()->get('templite_ai.payer') !== $payer) {
            throw new ConnectionError('PAYER_CHANGED');
        }
        $reviews = app(ImageReviews::class);
        $quote = $request->session()->get('templite_ai.image.'.$id);
        $fingerprint = hash('sha256', serialize(['image', $id, $payer, $input['estimate_id'], $input['max_mu']]));
        [$run, $created] = DB::transaction(function () use ($reviews, $id, $quote, $fingerprint, $manager, $payer, $input) {
            Manager::lockForUpdate()->findOrFail($manager->id);
            if ($existing = $this->history->findTurnByRequest($manager->id, $input['request_id'])) {
                if (($existing->context['confirmation'] ?? null) !== $fingerprint) {
                    throw new ConnectionError('REQUEST_CONFLICT');
                }

                return [$existing, false];
            }
            $set = $reviews->offer($manager, $id, true);
            if (! $quote || $quote['manager_id'] !== $manager->id || $set->run->connection_id !== $payer
                || $quote['connection_id'] !== $payer || $quote['estimate_id'] !== $input['estimate_id']
                || $quote['max_mu'] !== $input['max_mu'] || strtotime($quote['expires_at']) <= now()->timestamp) {
                throw new ConnectionError('ESTIMATE_EXPIRED');
            }

            $session = $this->history->forPayer($manager->id, $set->run->session_id, $payer, lock: true);
            $run = $this->history->startTurn($session, 'Создать изображение «'.$set->base['name'].'»', $input['request_id'], [
                'installation' => AccountApi::installation(), 'profile' => 'image', 'catalog_version' => 'cms-2',
                ...array_intersect_key($set->base, ['site_id' => true]),
                'proposal_id' => $id, 'max_mu' => $quote['max_mu'], 'price_version' => $quote['price_version'],
                'confirmation' => $fingerprint,
            ]);
            if (! $run->wasRecentlyCreated) {
                throw new ConnectionError('REQUEST_CONFLICT');
            }
            $run->forceFill(['connection_id' => $payer])->save();
            if (isset($set->base['site_id'])) {
                app(SiteStarts::class)->attachImage($manager, $set, $run);
            }
            $set->forceFill(['status' => AiChangeSet::APPLIED, 'recovery' => ['run_id' => $run->id]])->save();

            return [$run, true];
        }, 3);

        if ($created) {
            $request->session()->forget('templite_ai.image.'.$id);
            try {
                $this->grants->issue($run, $payer, $quote['estimate_id'], $quote['max_mu'], $reviews->canAccess(...));
            } catch (ConnectionError $e) {
                $this->finalizer->finalize($run, AiRun::FAILED, ['code' => $e->reason, 'message' => $e->getMessage()]);
                throw $e;
            }
        }
        $this->watchdog->reapSession($run->session_id);
        $this->dispatcher->startNext($run->session_id);

        return $run->refresh();
    }

    public function message(Request $request, array $input): AiRun
    {
        $manager = $request->user();
        $payer = $input['connection_id'];
        if ($request->session()->get('templite_ai.payer') !== $payer) {
            throw new ConnectionError('PAYER_CHANGED');
        }
        $fingerprint = hash('sha256', serialize([
            $payer, $input['session_id'] ?? null, $input['message'], $input['editor'], $input['draft'] ?? null,
        ]));
        $existing = function () use ($manager, $input, $fingerprint): ?AiRun {
            $run = $this->history->findTurnByRequest($manager->id, $input['request_id']);
            if ($run && (! $run->connection_id || ($run->context['confirmation'] ?? null) !== $fingerprint)) {
                throw new ConnectionError('REQUEST_CONFLICT');
            }

            return $run;
        };

        if ($previous = $existing()) {
            return $previous;
        }
        if (isset($input['session_id'])) {
            $this->history->forPayer($manager->id, $input['session_id'], $payer);
        }
        $context = $this->assistant->context($manager, $input['editor']);
        [$text,$links] = AssetImport::references($input['message']);
        $this->gateway->check($text);
        if (SiteBrief::requested($text)) {
            app(SitePlans::class)->authorize($manager);
            $context['site_outline'] = true;
        }
        if ($links) {
            if (! in_array('upload_media_from_url', $context['tools'], true)) {
                throw new ConnectionError('ACCESS_DENIED');
            }
            $context['media_links'] = Crypt::encryptString(json_encode($links, JSON_THROW_ON_ERROR));
            $input['message'] = $text;
        }
        if (isset($input['draft'])) {
            $context['draft'] = Crypt::encryptString(json_encode($input['draft'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        }
        $quote = $this->payers->estimate($manager, $payer, mb_strlen($input['message']), chat: true);
        if ($quote['available_mu'] < 1) {
            throw new ConnectionError('BUDGET_EXCEEDED');
        }

        [$run, $created] = DB::transaction(function () use ($manager, $input, $context, $existing, $quote, $fingerprint, $payer) {
            Manager::lockForUpdate()->findOrFail($manager->id);
            if ($previous = $existing()) {
                return [$previous, false];
            }
            $session = isset($input['session_id'])
                ? $this->history->forPayer($manager->id, $input['session_id'], $payer, lock: true)
                : $this->history->createSession($manager->id);
            $run = $this->history->startTurn($session, $input['message'], $input['request_id'], $context + [
                'confirmation' => $fingerprint, 'price_version' => $quote['price_version'],
            ]);
            if (! $run->wasRecentlyCreated) {
                throw new ConnectionError('REQUEST_CONFLICT');
            }
            $run->forceFill(['connection_id' => $payer])->save();

            return [$run, true];
        }, 3);

        if ($created) {
            try {
                $this->grants->issue($run, $payer, $quote['estimate_id'], null, $this->assistant->canAccess(...));
            } catch (ConnectionError $e) {
                $this->finalizer->finalize($run, AiRun::FAILED, ['code' => $e->reason, 'message' => $e->getMessage()]);
                throw $e;
            }
        }
        $this->watchdog->reapSession($run->session_id);
        $this->dispatcher->startNext($run->session_id);

        return $run->refresh();
    }

    public function estimate(Request $request, string $payer, int $pageId): array
    {
        $manager = $request->user();
        $context = $this->profile->snapshot($manager, $pageId);
        $preview = $this->gateway->preview($context);
        try {
            $quote = $this->payers->estimate($manager, $payer, $preview['characters']);
        } catch (ConnectionError $e) {
            if ($e->reason === 'BUDGET_EXCEEDED') {
                $this->drafts->save($manager->id, $payer, 'block', ['page_id' => $pageId]);
            }
            throw $e;
        }

        // Older v1 estimates don't include an admission recommendation.
        $required = $quote['recommended_mu'] ?? 1;
        if ($quote['available_mu'] < $required) {
            $this->drafts->save($manager->id, $payer, 'block', ['page_id' => $pageId]);

            return $quote + $preview + ['draft_saved' => true];
        }

        $session = $request->session();
        $quotes = array_filter($session->get('templite_ai.quotes', []), fn ($q) => $q['expires'] > now()->timestamp);
        $quotes[$quote['estimate_id']] = $context + [
            'connection_id' => $payer, 'max_mu' => min($quote['max_mu'], $quote['available_mu']),
            'price_version' => $quote['price_version'], 'expires' => strtotime($quote['expires_at']),
        ];
        $session->put('templite_ai.quotes', array_slice($quotes, -8, null, true));

        return $quote + $preview;
    }

    public function start(Request $request, array $input): AiRun
    {
        $manager = $request->user();
        $quote = $request->session()->get('templite_ai.quotes.'.$input['estimate_id']);
        $fingerprint = hash('sha256', serialize([
            $input['connection_id'], $input['estimate_id'], (int) $input['max_mu'],
            (int) $input['page_id'], (int) ($input['session_id'] ?? 0),
        ]));

        // Две вкладки могут одновременно отправить первое сообщение без session_id.
        // Закрепляем плательщика до того, как диспетчер увидит новый ход.
        [$run, $created] = DB::transaction(function () use ($manager, $input, $quote, $fingerprint, $request) {
            $locked = Manager::lockForUpdate()->findOrFail($manager->id);
            $previous = $this->history->findTurnByRequest($manager->id, $input['request_id']);
            if ($previous) {
                if (! $previous->connection_id || ($previous->context['confirmation'] ?? null) !== $fingerprint) {
                    throw new ConnectionError('REQUEST_CONFLICT');
                }

                return [$previous, false];
            }
            if (! $quote || $quote['expires'] <= now()->timestamp) {
                throw new ConnectionError('ESTIMATE_EXPIRED');
            }
            $payer = $input['connection_id'];
            if ($payer !== $quote['connection_id'] || $request->session()->get('templite_ai.payer') !== $payer) {
                throw new ConnectionError('PAYER_CHANGED');
            }
            if ((int) $input['max_mu'] > $quote['max_mu']) {
                throw new ConnectionError('BUDGET_EXCEEDED');
            }
            $context = $this->profile->verify($locked, $quote, (int) $input['page_id'], lock: true);
            $this->gateway->preview($context);
            $session = isset($input['session_id'])
                ? $this->history->forPayer($manager->id, (int) $input['session_id'], $payer, lock: true)
                : $this->history->createSession($manager->id);
            $run = $this->history->startTurn($session, CoffeeProfile::PROMPT, $input['request_id'], $context + [
                'confirmation' => $fingerprint, 'max_mu' => (int) $input['max_mu'], 'price_version' => $quote['price_version'],
            ]);
            if (! $run->wasRecentlyCreated) {
                throw new ConnectionError('REQUEST_CONFLICT');
            }
            $run->forceFill(['connection_id' => $payer])->save();
            $this->drafts->started($locked->id, $payer, $context['page_id']);

            return [$run, true];
        }, 3);

        if ($created) {
            $request->session()->forget('templite_ai.quotes.'.$input['estimate_id']);
            try {
                $this->grants->issue($run, $input['connection_id'], $input['estimate_id'], (int) $input['max_mu'], $this->profile->canAccess(...));
            } catch (ConnectionError $e) {
                if ($e->reason === 'BUDGET_EXCEEDED') {
                    $this->drafts->save($manager->id, $input['connection_id'], 'block', ['page_id' => (int) $input['page_id']]);
                }
                $this->finalizer->finalize($run, AiRun::FAILED, ['code' => $e->reason, 'message' => $e->getMessage()]);
                throw $e;
            }
        }

        $this->watchdog->reapSession($run->session_id);
        $this->dispatcher->startNext($run->session_id);

        return $run->refresh();
    }
}
