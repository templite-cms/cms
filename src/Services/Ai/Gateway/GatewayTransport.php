<?php

namespace Templite\Cms\Services\Ai\Gateway;

use Illuminate\Support\Facades\Http;
use stdClass;
use Templite\Cms\Services\Ai\Connections\AccountApi;
use Templite\Cms\Services\Ai\Connections\ConnectionError;
use Throwable;

final class GatewayTransport
{
    public function __construct(private readonly GatewayContext $gateway) {}

    /** Один POST на шаг. Потеря ответа разрешает только сверку с журналом. */
    public function step(
        #[\SensitiveParameter] string $token,
        string $runId,
        array $context,
        ?array $reading = null,
    ): array {
        if ($reading !== null && ! AccountApi::validId($reading['command_id'] ?? null)) {
            throw new ConnectionError('GRANT_DENIED');
        }

        return $this->request($token, $runId, $this->gateway->body($runId, $context, $reading));
    }

    public function request(#[\SensitiveParameter] string $token, string $runId, array $body): array
    {
        $base = rtrim((string) config('templite-ai.gateway'), '/');
        $local = app()->environment('local', 'testing')
            && preg_match('~\Ahttp://(?:localhost|127\.0\.0\.1|host\.docker\.internal):[0-9]{1,5}\z~', $base);
        if (! $local && $base !== 'https://gateway.ai.templite.ru') {
            throw new ConnectionError('UNAVAILABLE');
        }
        if (! AccountApi::validId($runId) || ! preg_match('/\Art_[a-f0-9]{64}\z/', $token)) {
            throw new ConnectionError('GRANT_DENIED');
        }

        $stepId = $body['step_id'];
        $image = $body['profile'] === 'image' && $body['kind'] === 'image' && $body['catalog_version'] === 'cms-2';
        $limit = $image ? 3145728 : 32768;
        try {
            $response = Http::acceptJson()->asJson()->withToken($token)->withHeaders(['Cache-Control' => 'no-store'])
                ->withOptions([
                    'sink' => fopen('php://memory', 'w+b'),
                    'progress' => static function (float $size, float $received) use ($limit): void {
                        if (max($size, $received) > $limit) {
                            throw new ConnectionError('UNSAFE_OUTPUT');
                        }
                    },
                ])
                ->withoutRedirecting()->connectTimeout(2)->timeout(90)->post("$base/v1/runs/$runId/steps", $body);
        } catch (Throwable) {
            throw new ConnectionError('OUTCOME_UNKNOWN');
        }

        $raw = $response->body();
        $data = strlen($raw) <= $limit ? StrictJson::object($raw, 10) : null;
        if (! $response->ok()) {
            $code = $data->error->code ?? null;
            if ($response->status() === 422 && $code === 'INVALID_TOOL_ARGUMENTS'
                && ($data->error->charged_mu ?? null) === 0 && ($data->error->run_id ?? null) === $runId
                && ($data->error->step_id ?? null) === $stepId && ($data->error->request_id ?? null) === $body['request_id']) {
                throw new ConnectionError('INVALID_TOOL_ARGUMENTS');
            }
            if ($response->status() === 429 && $code === 'RATE_LIMITED') {
                $delay = max(1, min(60, (int) ($response->header('Retry-After') ?: 5)));
                throw new ConnectionError('RATE_LIMITED', retryAfter: $delay);
            }
            throw new ConnectionError(in_array($code, [
                'ACCESS_DENIED', 'INVALID_TOKEN', 'TOKEN_EXPIRED', 'BUDGET_EXCEEDED', 'UNSUPPORTED_VERSION',
                'PERSONAL_DATA_DETECTED', 'SECRET_DETECTED', 'OFF_TOPIC', 'UNSAFE_INPUT', 'SERVICE_UNAVAILABLE',
                'DESIGN_RENDER_UNAVAILABLE', 'PAYLOAD_TOO_LARGE', 'RESULT_UNAVAILABLE', 'UNSAFE_OUTPUT', 'INVALID_MODEL_RESPONSE', 'RATE_LIMITED', 'PROVIDER_FAILED',
            ], true) ? $code : 'OUTCOME_UNKNOWN', $data->error->incident_id ?? null);
        }
        $result = $data->result ?? null;
        $billing = $data->billing ?? null;
        if (($data->run_id ?? null) !== $runId || ($data->step_id ?? null) !== $stepId
            || ($data->status ?? null) !== 'settled' || ! is_int($billing->charged_mu ?? null) || $billing->charged_mu < 0
            || ! is_int($billing->free_mu ?? null) || $billing->free_mu < 0
            || count((array) $data) !== 5 || count((array) $billing) !== 2
            || ! $result instanceof stdClass) {
            throw new ConnectionError('UNSAFE_OUTPUT');
        }
        if ($image) {
            if (($result->type ?? null) !== 'image' || ($result->mime ?? null) !== 'image/png'
                || ($result->width ?? null) !== 1024 || ($result->height ?? null) !== 1024 || count((array) $result) !== 5
                || ! is_string($result->b64_json ?? null) || ! (new ImagePng)->valid($result->b64_json)
                || $billing->charged_mu < 1 || $billing->free_mu !== 0) {
                throw new ConnectionError('UNSAFE_OUTPUT');
            }

            return ['command' => $result, 'charged_mu' => $billing->charged_mu, 'free_mu' => 0];
        }
        $reply = $body['profile'] === 'assistant' && in_array($result->type ?? null, ['text', 'tool_calls'], true);
        if (! $reply && (! is_string($result->command_id ?? null)
            || ! preg_match('/\Acmd_[a-f0-9]{56}\z/', $result->command_id))) {
            throw new ConnectionError('UNSAFE_OUTPUT');
        }

        $localChat = $local && $body['profile'] === 'assistant' && $body['catalog_version'] === 'cms-2';
        if (! $localChat || config('templite-ai.skip_chat_output_filter') !== true) {
            $this->gateway->check($result, output: true);
        }

        return ['command' => $result, 'charged_mu' => $billing->charged_mu, 'free_mu' => $billing->free_mu];
    }
}
