<?php

namespace Templite\Cms\Services\Ai\Connections;

use Illuminate\Support\Facades\Http;
use Templite\Cms\Services\Ai\Gateway\GatewayCatalog;
use Throwable;

final class AccountApi
{
    public static function installation(): string
    {
        return hash('sha256', config('app.url').'|'.config('templite-ai.api'));
    }

    public function start(array $input): array
    {
        $result = $this->send('auth/start', [202], $input);
        if (! self::validId($result['challenge_id'] ?? null) || ! is_int($result['resend_after_s'] ?? null)
            || ! is_string($result['expires_at'] ?? null)) {
            throw new ConnectionError;
        }

        return array_intersect_key($result, array_flip(['challenge_id', 'expires_at', 'resend_after_s']));
    }

    public function verify(#[\SensitiveParameter] array $input, string $mode): array
    {
        $result = $this->send('auth/verify', [201], $input);
        if (! self::validId($result['connection_id'] ?? null) || ($result['mode'] ?? null) !== $mode
            || ($result['status'] ?? null) !== 'pending' || ! self::validToken($result['connection_token'] ?? null)
            || ! is_string($result['activate_before'] ?? null) || strtotime($result['activate_before']) <= now()->timestamp) {
            throw new ConnectionError;
        }

        return $result;
    }

    public function current(string $id, string $mode, #[\SensitiveParameter] string $token, bool $activate = false): array
    {
        $result = $activate
            ? $this->send('connections/current/activate', [200], [], $token)
            : $this->send('connections/current', [200], null, $token);
        if (($result['connection_id'] ?? null) !== $id || ($result['mode'] ?? null) !== $mode
            || ! in_array($result['status'] ?? null, ['active', 'pending', 'suspended', 'expired', 'revoked'], true)
            || ! is_int($result['available_mu'] ?? null) || $result['available_mu'] < 0
            || ! is_string($result['owner_hint'] ?? null)
            || ! array_key_exists('expires_at', $result)
            || ($result['expires_at'] !== null && (! is_string($result['expires_at']) || ! strtotime($result['expires_at'])))) {
            throw new ConnectionError;
        }
        foreach (['scopes', 'catalog_versions', 'kinds'] as $field) {
            if (! is_array($result[$field] ?? null) || array_filter($result[$field], 'is_string') !== $result[$field]) {
                throw new ConnectionError;
            }
        }

        if ($result['status'] !== 'suspended' || ! ConnectionError::validIncident($result['incident_id'] ?? null)) {
            unset($result['incident_id']);
        }

        return array_intersect_key($result, array_flip([
            'connection_id', 'mode', 'status', 'owner_hint', 'available_mu', 'expires_at', 'scopes', 'catalog_versions', 'kinds', 'incident_id',
        ]));
    }

    public function revoke(string $id, #[\SensitiveParameter] string $token): void
    {
        try {
            $result = $this->send('connections/current/revoke', [200], [], $token);
            if (($result['connection_id'] ?? null) === $id && ($result['status'] ?? null) === 'revoked') {
                return;
            }
        } catch (ConnectionError) {
            // После обрыва даже 401 не подтверждает, что отзыв выполнил именно этот запрос.
        }
        throw new ConnectionError('REVOKE_FAILED');
    }

    public function estimate(#[\SensitiveParameter] string $token, int $characters, bool $chat = false, bool $image = false): array
    {
        $quote = $this->send('estimates', [200], [
            'task' => $image ? 'image' : ($chat ? 'chat' : 'block'), 'pages' => $chat || $image ? 0 : 1,
            'blocks' => $chat || $image ? 0 : 1, 'images' => (int) $image, 'new_code' => false,
            'context_chars' => $characters, 'kinds' => [$image ? 'image' : 'chat'], 'catalog_version' => $chat || $image ? 'cms-2' : GatewayCatalog::VERSION,
        ], $token);
        if (($quote['preview_only'] ?? false) !== false || ! self::validId($quote['estimate_id'] ?? null) || ! self::validId($quote['price_version'] ?? null)
            || ! is_string($quote['expires_at'] ?? null) || strtotime($quote['expires_at']) <= now()->timestamp
            || ! is_int($quote['low_mu'] ?? null) || ! is_int($quote['high_mu'] ?? null) || ! is_int($quote['max_mu'] ?? null)
            || $quote['low_mu'] < 0 || $quote['low_mu'] > $quote['high_mu'] || $quote['high_mu'] > $quote['max_mu']) {
            throw new ConnectionError;
        }

        if ($image && (($quote['basis'] ?? null) !== 'image' || ($quote['images'] ?? null) !== 1
            || $quote['low_mu'] !== $quote['max_mu'] || $quote['max_mu'] < 1)) {
            throw new ConnectionError;
        }
        if (array_key_exists('recommended_mu', $quote)
            && (! is_int($quote['recommended_mu']) || $quote['recommended_mu'] < 1 || $quote['recommended_mu'] > $quote['max_mu'])) {
            throw new ConnectionError;
        }

        return array_intersect_key($quote, array_flip([
            'estimate_id', 'low_mu', 'high_mu', 'max_mu', 'recommended_mu', 'price_version', 'expires_at',
        ]));
    }

    public function project(#[\SensitiveParameter] string $token, array $parameters): array
    {
        $quote = $this->send('estimates', [200], [
            'preview_only' => true, 'catalog_version' => GatewayCatalog::VERSION, 'kinds' => ['chat'],
        ] + $parameters, $token);
        if (($quote['preview_only'] ?? null) !== true || isset($quote['estimate_id'])
            || ! is_array($quote['stages'] ?? null) || ! array_is_list($quote['stages'])
            || ! $quote['stages'] || count($quote['stages']) > 5
            || ! self::validId($quote['price_version'] ?? null)
            || ! is_string($quote['expires_at'] ?? null) || strtotime($quote['expires_at']) <= now()->timestamp) {
            throw new ConnectionError;
        }

        $totals = ['low_mu' => 0, 'high_mu' => 0, 'max_mu' => 0];
        $stages = [];
        foreach ($quote['stages'] as $stage) {
            if (! in_array($stage['stage'] ?? null, ['structure', 'pages', 'blocks', 'code', 'images'], true)
                || ! is_int($stage['count'] ?? null) || $stage['count'] < 1
                || ! is_int($stage['low_mu'] ?? null) || ! is_int($stage['high_mu'] ?? null) || ! is_int($stage['max_mu'] ?? null)
                || $stage['low_mu'] < 0 || $stage['low_mu'] > $stage['high_mu'] || $stage['high_mu'] > $stage['max_mu']) {
                throw new ConnectionError;
            }
            foreach ($totals as $key => $value) {
                $totals[$key] += $stage[$key];
            }
            $stages[] = array_intersect_key($stage, $totals + ['stage' => true, 'count' => true]);
        }
        foreach ($totals as $key => $value) {
            if (($quote[$key] ?? null) !== $value) {
                throw new ConnectionError;
            }
        }

        return $totals + [
            'preview_only' => true, 'stages' => $stages, 'expires_at' => $quote['expires_at'], 'price_version' => $quote['price_version'],
        ];
    }

    /** Сверка после потери ответа. Восстановить содержимое генерации из статуса нельзя. */
    public function runStatus(string $id, #[\SensitiveParameter] string $token): array
    {
        if (! self::validId($id)) {
            throw new ConnectionError('GRANT_DENIED');
        }
        $status = $this->send('runs/'.$id, [200], null, $token);
        if (($status['run_id'] ?? null) !== $id || ! is_array($status['steps'] ?? null)
            || ! is_int($status['charged_mu'] ?? null) || $status['charged_mu'] < 0
            || ! is_int($status['held_mu'] ?? null) || $status['held_mu'] < 0) {
            throw new ConnectionError;
        }

        return $status;
    }

    public function reserve(#[\SensitiveParameter] string $token, string $estimate, ?int $maxMu, string $requestId, string $catalog = GatewayCatalog::VERSION, bool $site = false): array
    {
        $body = ['estimate_id' => $estimate, 'request_id' => $requestId];
        if ($maxMu !== null) {
            $body['max_mu'] = $maxMu;
        } elseif ($catalog !== 'cms-2') {
            throw new ConnectionError('GRANT_DENIED');
        }
        try {
            $result = $this->send('runs', [200, 201, 202], $body, $token);
        } catch (ConnectionError $e) {
            if ($e->reason !== 'UNAVAILABLE') {
                throw $e;
            }
            // При потере первого ответа секрет повторно получить нельзя.
            $result = $this->send('runs/by-request/'.$requestId, [200, 202], null, $token);
        }
        $image = ! $site && $catalog === 'cms-2' && $maxMu !== null;
        if (! self::validId($result['run_id'] ?? null) || ($result['status'] ?? null) !== 'active'
            || ($result['max_mu'] ?? null) !== ($maxMu ?? 0) || ($result['catalog_version'] ?? null) !== $catalog
            || ($maxMu === null && (! array_key_exists('step_limit', $result) || $result['step_limit'] !== null || ($result['free_mu'] ?? null) !== 0))
            || ($site && (($result['step_limit'] ?? null) !== 8 || ($result['free_mu'] ?? null) !== $maxMu))
            || ($image && (($result['step_limit'] ?? null) !== 1 || ($result['free_mu'] ?? null) !== $maxMu))
            || ($result['kinds'] ?? null) !== [$image ? 'image' : 'chat'] || ! is_string($result['expires_at'] ?? null)
            || strtotime($result['expires_at']) <= now()->timestamp || ! is_string($result['run_token'] ?? null)
            || ! preg_match('/\Art_[a-f0-9]{64}\z/', $result['run_token'])) {
            if (self::validId($result['run_id'] ?? null) && ($result['status'] ?? null) === 'active') {
                $this->closeRun($result['run_id'], $token, false);
            }
            throw new ConnectionError('GRANT_DENIED');
        }

        return $result;
    }

    public function closeRun(string $id, #[\SensitiveParameter] string $token, bool $finished): void
    {
        if (! self::validId($id)) {
            throw new ConnectionError('GRANT_DENIED');
        }
        $action = $finished ? 'finish' : 'cancel';
        $result = $this->send("runs/$id/$action", [200, 202], [
            'request_id' => hash('sha256', $id.'/'.$action),
        ], $token);
        if (($result['run_id'] ?? null) !== $id || ! in_array($result['status'] ?? null, ['finished', 'cancelled', 'cancelling', 'expired'], true)) {
            throw new ConnectionError;
        }
    }

    public static function validId(mixed $id): bool
    {
        return is_string($id) && preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $id);
    }

    public static function validToken(#[\SensitiveParameter] mixed $token): bool
    {
        return is_string($token) && preg_match('/\Atc_[a-f0-9]{64}\z/', $token);
    }

    private function send(string $path, array $statuses, #[\SensitiveParameter] ?array $input, #[\SensitiveParameter] ?string $token = null): array
    {
        $base = rtrim((string) config('templite-ai.api'), '/');
        $local = app()->environment('local', 'testing') && preg_match('~\Ahttp://(?:127\.0\.0\.1|localhost|host\.docker\.internal):[0-9]{1,5}\z~', $base);
        if (! $local && $base !== 'https://api.ai.templite.ru') {
            throw new ConnectionError;
        }

        try {
            $http = Http::acceptJson()->asJson()->withHeaders(['Cache-Control' => 'no-store'])
                ->withoutRedirecting()->connectTimeout(2)->timeout(5);
            if ($token !== null) {
                $http->withToken($token);
            }
            $url = $base.'/v1/'.$path;
            $response = $input === null ? $http->get($url) : $http->post($url, $input + ['request_id' => bin2hex(random_bytes(16))]);
        } catch (Throwable) {
            // Не передаём наружу исключение HTTP-клиента с запросом или ответом.
            throw new ConnectionError;
        }

        $body = $response->json();
        if (! in_array($response->status(), $statuses, true) || ! is_array($body)) {
            $code = $body['error']['code'] ?? null;
            throw new ConnectionError(in_array($code, [
                'INVALID_CHALLENGE', 'CHALLENGE_CONSUMED', 'REGISTRATION_REQUIRED', 'INVALID_TOKEN', 'TOKEN_EXPIRED',
                'INVALID_REQUEST', 'RATE_LIMITED', 'ACCESS_DENIED', 'CONNECTION_SUSPENDED', 'BUDGET_EXCEEDED', 'ESTIMATE_EXPIRED', 'ESTIMATE_USED', 'UNSUPPORTED_VERSION',
            ], true) ? $code : 'UNAVAILABLE', $body['error']['incident_id'] ?? null);
        }

        return $body;
    }
}
