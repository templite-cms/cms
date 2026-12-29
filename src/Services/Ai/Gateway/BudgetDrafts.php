<?php

namespace Templite\Cms\Services\Ai\Gateway;

use Illuminate\Support\Facades\DB;
use Templite\Cms\Services\Ai\Connections\AccountApi;

/** Only the last unfinished task and numeric projection. Never reuse a quote or a grant. */
final class BudgetDrafts
{
    private function key(int $manager, string $payer): array
    {
        return ['manager_id' => $manager, 'scope' => hash('sha256', AccountApi::installation().'|'.$payer)];
    }

    public function save(int $manager, string $payer, string $kind, array $parameters): void
    {
        $key = $this->key($manager, $payer) + ['kind' => $kind];
        DB::table('cms_ai_budget_drafts')->upsert([$key + [
            'parameters' => json_encode($parameters, JSON_THROW_ON_ERROR),
            'updated_at' => now(),
        ]], array_keys($key), ['parameters', 'updated_at']);
    }

    public function forPayer(int $manager, string $payer): array
    {
        return DB::table('cms_ai_budget_drafts')->where($this->key($manager, $payer))
            ->pluck('parameters', 'kind')
            ->map(fn (string $value) => json_decode($value, true, flags: JSON_THROW_ON_ERROR))->all();
    }

    public function started(int $manager, string $payer, int $page): void
    {
        DB::table('cms_ai_budget_drafts')->where($this->key($manager, $payer))
            ->where('kind', 'block')->where('parameters->page_id', $page)->delete();
    }
}
