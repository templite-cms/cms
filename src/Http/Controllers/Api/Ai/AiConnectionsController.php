<?php

namespace Templite\Cms\Http\Controllers\Api\Ai;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Templite\Cms\Http\Controllers\Api\Controller;
use Templite\Cms\Models\Manager;
use Templite\Cms\Services\Ai\Connections\AccountApi;
use Templite\Cms\Services\Ai\Connections\AiBrowser;
use Templite\Cms\Services\Ai\Connections\ConnectionError;
use Templite\Cms\Services\Ai\Connections\Payers;
use Templite\Cms\Services\Ai\Connections\RunGrants;
use Templite\Cms\Services\Ai\Connections\SharedConnections;

final class AiConnectionsController extends Controller
{
    public function __construct(
        private readonly Payers $payers,
        private readonly SharedConnections $shared,
        private readonly AiBrowser $browser,
        private readonly AccountApi $api,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return $this->success($this->payers->list($request->user()));
    }

    public function start(Request $request): JsonResponse
    {
        $input = $request->validate([
            'mode' => ['required', 'in:shared,personal'],
            'name' => ['required_if:mode,shared', 'nullable', 'string', 'max:80'],
            'email' => ['required', 'string', 'email:filter', 'max:254'],
            'limit_mu' => ['required', 'integer', 'between:0,180000'],
            'terms_version' => ['required', Rule::in([config('templite-ai.terms')])],
            'accepted' => ['accepted'],
            'request_id' => ['required', 'uuid'],
        ]);
        $this->checkMode($input['mode']);
        $session = $request->session();
        $previous = $session->get('templite_ai.login');
        $params = [
            'mode' => $input['mode'], 'site_host' => parse_url(config('app.url'), PHP_URL_HOST),
            'limit_mu' => (int) $input['limit_mu'], 'email' => $input['email'], 'terms_version' => $input['terms_version'],
        ];
        $fingerprint = hash('sha256', json_encode($params, JSON_THROW_ON_ERROR));
        $sameAttempt = ($previous['fingerprint'] ?? null) === $fingerprint
            && (! isset($previous['expires_at']) || strtotime($previous['expires_at']) > now()->timestamp);
        $loginId = $sameAttempt ? $previous['login_id'] : bin2hex(random_bytes(24));
        $attempt = [
            'login_id' => $loginId, 'mode' => $input['mode'], 'name' => $input['name'] ?? null,
            'fingerprint' => $fingerprint, 'terms' => $input['terms_version'],
            'failed_requests' => $sameAttempt ? ($previous['failed_requests'] ?? []) : [],
        ];
        if (($previous['login_id'] ?? null) !== $loginId) {
            $session->put('templite_ai.login', $attempt);
        }
        $challenge = $this->api->start($params + ['login_id' => $loginId, 'request_id' => $input['request_id']]);
        $session->put('templite_ai.login', $attempt + $challenge);

        return $this->success($challenge, 'Код отправлен.', 202);
    }

    public function verify(Request $request): JsonResponse
    {
        $input = $request->validate([
            'code' => ['required', 'string', 'regex:/\A[0-9]{6}\z/'],
            'challenge_id' => ['required', 'string', 'max:64'],
            'registration_version' => ['sometimes', 'string', 'max:32'],
            'terms_accepted' => ['sometimes', 'boolean:strict'],
            'personal_data_accepted' => ['sometimes', 'boolean:strict'],
            'advertising_accepted' => ['sometimes', 'boolean:strict'],
            'request_id' => ['required', 'uuid'],
        ]);
        $attempt = $request->session()->get('templite_ai.login');
        if (($attempt['challenge_id'] ?? null) !== $input['challenge_id']
            || $attempt['terms'] !== config('templite-ai.terms') || strtotime($attempt['expires_at']) <= now()->timestamp) {
            throw new ConnectionError('INVALID_CHALLENGE');
        }
        $mode = $attempt['mode'];
        $this->checkMode($mode);
        try {
            $result = $this->api->verify($input + ['login_id' => $attempt['login_id']], $mode);
        } catch (ConnectionError $e) {
            if ($e->reason === 'REGISTRATION_REQUIRED') {
                return $this->success(['status' => 'registration_required'], 'Подтвердите условия регистрации.', 202);
            }
            if ($e->reason === 'CHALLENGE_CONSUMED') {
                $request->session()->forget('templite_ai.login');
            } elseif ($e->reason === 'INVALID_CHALLENGE') {
                $failures = $attempt['failed_requests'] ?? [];
                $failures[$input['request_id']] = true;
                if (count($failures) >= 5) {
                    $request->session()->forget('templite_ai.login');
                } else {
                    $request->session()->put('templite_ai.login.failed_requests', $failures);
                }
            }
            throw $e;
        }
        $request->session()->forget('templite_ai.login');
        $id = $result['connection_id'];
        if ($mode === 'personal') {
            $this->browser->remember($id, $result['connection_token'], strtotime($result['activate_before']), true);

            return $this->success(['connection_id' => $id, 'mode' => $mode, 'status' => 'pending'], 'Подтверждаем подключение.', 201);
        }

        $this->shared->store($id, $attempt['name'], $result['connection_token'], $request->user());

        return $this->success($this->payers->status($request->user(), $id, activate: true), 'Подключение создано.', 201);
    }

    private function checkMode(string $mode): void
    {
        if ($mode === 'shared') {
            abort_unless(auth()->user()->hasPermission('ai.connections.manage'), 403);
            if (! $this->shared->ready()) {
                throw new ConnectionError('MASTER_KEY');
            }
        } elseif ($this->browser->personalId()) {
            throw new ConnectionError('PAYER_CHANGED');
        }
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->success($this->payers->status($request->user(), $id));
    }

    public function activate(Request $request, string $id): JsonResponse
    {
        return $this->success($this->payers->status($request->user(), $id, activate: true));
    }

    public function select(Request $request, string $id): JsonResponse
    {
        return $this->success($this->payers->status($request->user(), $id, select: true));
    }

    public function logout(): JsonResponse
    {
        $this->browser->forgetPersonal();

        return $this->success();
    }

    public function revoke(Request $request, string $id): JsonResponse
    {
        $this->payers->revoke($request->user(), $id);

        return $this->success();
    }

    public function access(string $id): JsonResponse
    {
        abort_unless(DB::table('cms_ai_connections')->where('connection_id', $id)->exists(), 404);
        $ids = DB::table('cms_ai_connection_access')->where('connection_id', $id)->pluck('manager_id');

        return $this->success(Manager::with('type')->orderBy('login')->get()
            ->filter(fn (Manager $m) => $ids->contains($m->id) || ($m->is_active && $m->hasPermission('ai.use')))
            ->map(fn (Manager $m) => ['id' => $m->id, 'name' => $m->name ?: $m->login, 'allowed' => $ids->contains($m->id)])
            ->values());
    }

    public function grant(string $id, int $managerId): JsonResponse
    {
        abort_unless(DB::table('cms_ai_connections')->where('connection_id', $id)->where('activated', true)->exists(), 404);
        $this->shared->grant($id, Manager::findOrFail($managerId));

        return $this->success();
    }

    public function remove(string $id, int $managerId, RunGrants $grants): JsonResponse
    {
        $where = ['connection_id' => $id, 'manager_id' => $managerId];
        abort_unless(DB::table('cms_ai_connection_access')->where($where)->delete(), 404);
        $grants->stop($where);
        if (auth()->id() === $managerId) {
            $this->browser->deselect($id);
        }

        return $this->success();
    }
}
