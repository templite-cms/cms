<?php

namespace Templite\Cms\Services\Ai\Connections;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Templite\Cms\Models\Manager;
use Templite\Cms\Services\Ai\Gateway\BudgetDrafts;
use Templite\Cms\Services\Ai\Gateway\GatewayCatalog;

final readonly class Payers
{
    public function __construct(
        private Request $request,
        private AiBrowser $browser,
        private SharedConnections $shared,
        private AccountApi $api,
        private RunGrants $grants,
        private BudgetDrafts $drafts,
        private ConnectionUsage $usage,
    ) {}

    public function list(Manager $manager): array
    {
        $manage = $manager->hasPermission('ai.connections.manage');
        $ids = DB::table('cms_ai_connection_access')->where('manager_id', $manager->id)->pluck('connection_id');
        $items = DB::table('cms_ai_connections')
            ->when(! $manage, fn ($query) => $query->whereIn('connection_id', $ids)->where('activated', true))
            ->orderBy('name')->get(['connection_id', 'name', 'activated'])
            ->map(fn ($row) => [
                'connection_id' => $row->connection_id, 'name' => $row->name,
                'mode' => 'shared', 'pending' => ! $row->activated, 'allowed' => $ids->containsStrict($row->connection_id),
            ]);
        if ($id = $this->browser->personalId()) {
            $items->prepend([
                'connection_id' => $id, 'name' => 'Только для меня', 'mode' => 'personal',
                'pending' => $this->request->session()->get('templite_ai.personal.pending'), 'allowed' => true,
            ]);
        }

        $selected = $this->request->session()->get('templite_ai.payer');
        if ($selected && ! $items->contains(fn ($item) => $item['connection_id'] === $selected && $item['allowed'] && ! $item['pending'])) {
            $this->browser->deselect($selected);
            $selected = null;
        }

        return [
            'legal_url' => rtrim(config('templite-ai.owner_url'), '/').'/v1/owner/legal/',
            'registration_version' => '2026-12-29',
            'owner_url' => rtrim(config('templite-ai.owner_url'), '/').'/#payments',
            'items' => $items, 'selected' => $selected, 'can_manage' => $manage,
            'budget_drafts' => $selected && $manager->hasPermission('pages.view') && $manager->hasPermission('pages.edit')
                ? $this->drafts->forPayer($manager->id, $selected) : [],
            'shared_ready' => $manage && $this->shared->ready(), 'email' => $manager->email,
            'site_host' => parse_url(config('app.url'), PHP_URL_HOST), 'terms_version' => config('templite-ai.terms'),
        ];
    }

    public function status(Manager $manager, string $id, bool $activate = false, bool $select = false): array
    {
        $personal = $this->browser->personalId() === $id;
        try {
            $token = $personal
                ? $this->browser->personalToken() ?? throw new ConnectionError('INVALID_TOKEN')
                : $this->shared->token($id, $manager, $activate || (! $select && $manager->hasPermission('ai.connections.manage')));
            $state = $this->api->current($id, $personal ? 'personal' : 'shared', $token, $activate);
        } catch (ConnectionError $e) {
            $this->browser->deselect($id);
            if (in_array($e->reason, ['INVALID_TOKEN', 'TOKEN_EXPIRED'], true)) {
                $this->remove($id, $personal);
            }
            throw $e;
        }
        $state['local_usage'] = $this->usage->summary($manager, $id, $personal);
        if ($state['status'] !== 'active') {
            $this->browser->deselect($id);
            if ($activate || $select) {
                if ($state['status'] === 'suspended') {
                    throw new ConnectionError('CONNECTION_SUSPENDED', $state['incident_id'] ?? null);
                }
                throw new ConnectionError('INACTIVE');
            }

            return $state;
        }
        if ($activate) {
            if ($personal) {
                $expires = strtotime($state['expires_at'] ?? '');
                if (! $expires || $expires <= now()->timestamp) {
                    throw new ConnectionError('INVALID_TOKEN');
                }
                $this->browser->remember($id, $token, $expires, false);
            } else {
                DB::table('cms_ai_connections')->where('connection_id', $id)->update(['activated' => true, 'updated_at' => now()]);
            }
        }
        if ($select) {
            $this->request->session()->put('templite_ai.payer', $id);
        }

        return $state;
    }

    public function revoke(Manager $manager, string $id): void
    {
        $personal = $this->browser->personalId() === $id;
        $token = $personal
            ? $this->browser->personalToken() ?? throw new ConnectionError('INVALID_TOKEN')
            : $this->shared->token($id, $manager, true);
        $this->browser->deselect($id);
        $this->api->revoke($id, $token);
        $this->remove($id, $personal);
    }

    private function remove(string $id, bool $personal): void
    {
        if ($personal) {
            $this->browser->forgetPersonal();
        } else {
            DB::table('cms_ai_connections')->where('connection_id', $id)->delete();
            $this->grants->stop(['connection_id' => $id]);
        }
    }

    public function estimate(Manager $manager, string $payer, int $characters, bool $chat = false, bool $image = false): array
    {
        [$state, $token] = $this->spendingAccess($manager, $payer, 0);

        if ((($chat || $image) && ! in_array('cms-2', $state['catalog_versions'], true))
            || ($image && ! in_array('image', $state['kinds'], true))) {
            throw new ConnectionError('UNSUPPORTED_VERSION');
        }

        return $this->api->estimate($token, $characters, $chat, $image) + [
            'connection_id' => $payer, 'owner_hint' => $state['owner_hint'], 'available_mu' => $state['available_mu'],
        ];
    }

    public function project(Manager $manager, string $payer, array $parameters): array
    {
        try {
            [$state, $token] = $this->spendingAccess($manager, $payer, 0);
            $plan = $this->api->project($token, $parameters);
        } catch (ConnectionError $e) {
            if ($e->reason === 'BUDGET_EXCEEDED') {
                $this->drafts->save($manager->id, $payer, 'plan', $parameters);
            }
            throw $e;
        }
        $this->drafts->save($manager->id, $payer, 'plan', $parameters);

        return $plan + ['available_mu' => $state['available_mu'], 'owner_hint' => $state['owner_hint']];
    }

    /** Только из запроса менеджера. Возвращает разрешение задачи без постоянного токена. */
    public function authorizeRun(Manager $manager, string $expectedId, string $estimate, ?int $maxMu, string $requestId, string $catalog = GatewayCatalog::VERSION, bool $site = false): array
    {
        [$state, $token] = $this->spendingAccess($manager, $expectedId, $maxMu ?? 1);

        return [$state['mode'], $this->browser->device(), $this->api->reserve($token, $estimate, $maxMu, $requestId, $catalog, $site)];
    }

    public function settledCharge(Manager $author, string $payer, string $runId): ?int
    {
        [, $token] = $this->spendingAccess($author, $payer, 0);
        $status = $this->api->runStatus($runId, $token);
        if ($status['held_mu'] || ! in_array($status['status'] ?? null, ['finished', 'cancelled', 'expired'], true)) {
            return null;
        }

        return $status['charged_mu'];
    }

    private function spendingAccess(Manager $manager, string $expectedId, int $maxMu): array
    {
        $this->browser->check($manager);
        if ($this->request->session()->get('templite_ai.payer') !== $expectedId) {
            throw new ConnectionError('PAYER_CHANGED');
        }
        $personal = $expectedId === $this->browser->personalId();
        $token = $personal
            ? $this->browser->personalToken() ?? throw new ConnectionError('INVALID_TOKEN')
            : $this->shared->token($expectedId, $manager);
        $state = $this->api->current($expectedId, $personal ? 'personal' : 'shared', $token);
        if ($state['status'] === 'suspended') {
            throw new ConnectionError('CONNECTION_SUSPENDED', $state['incident_id'] ?? null);
        }
        if ($state['status'] !== 'active' || ! in_array('runs:create', $state['scopes'], true) || $state['available_mu'] < $maxMu) {
            throw new ConnectionError('BUDGET_EXCEEDED');
        }

        if (! in_array(GatewayCatalog::VERSION, $state['catalog_versions'], true) || ! in_array('chat', $state['kinds'], true)) {
            throw new ConnectionError('UNSUPPORTED_VERSION');
        }

        return [$state, $token];
    }
}
