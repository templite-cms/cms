<?php

namespace Templite\Cms\Dashboard\Widgets;

use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\PersonalAccessToken;
use Templite\Cms\Contracts\DashboardWidget;
use Templite\Cms\Models\AiRun;
use Templite\Cms\Models\Manager;
use Templite\Cms\Services\Mcp\McpScope;

class AiUsageWidget implements DashboardWidget
{
    private const DAYS = 30;

    public function slug(): string
    {
        return 'cms.ai-usage';
    }

    public function label(): string
    {
        return 'ИИ и MCP';
    }

    public function description(): string
    {
        return 'Мои задачи Templite AI и расход за 30 дней, активные MCP-токены';
    }

    public function permission(): ?string
    {
        return 'settings.view';
    }

    public function view(): string
    {
        return self::VIEW_COUNTERS;
    }

    public function defaultWidth(): int
    {
        return 50;
    }

    public function data(Manager $manager, array $query = []): array
    {
        $charged = 0;
        $pending = 0;
        $runs = 0;

        if ($manager->hasPermission('ai.use')) {
            $history = AiRun::where('manager_id', $manager->id)->whereNotNull('connection_id')
                ->where('created_at', '>=', now()->subDays(self::DAYS))
                ->select(['id', 'usage'])->lazyById();
            foreach ($history as $run) {
                $runs++;
                $charged += $run->usage['charged_mu'] ?? 0;
                $pending += (int) ($run->usage['pending'] ?? false);
            }
        }

        $mcpTokens = PersonalAccessToken::query()
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->get(['id', 'abilities'])
            ->filter(fn (PersonalAccessToken $t) => McpScope::isMcpToken($t))
            ->count();

        $url = $manager->hasPermission('ai.use') && Route::has('cms.ai-settings.index') ? route('cms.ai-settings.index') : null;

        return ['items' => [
            ...($manager->hasPermission('ai.use') ? [
                ['label' => 'Мои задачи Templite AI', 'value' => $runs, 'url' => $url, 'tone' => 'neutral'],
                ['label' => 'Мой расход, ед.', 'value' => number_format($charged / 1000, 3, ',', ' '), 'url' => $url, 'tone' => 'neutral'],
                ['label' => 'Ожидают сверки', 'value' => $pending, 'url' => $url, 'tone' => 'neutral'],
            ] : []),
            ['label' => 'Активных MCP-токенов', 'value' => $mcpTokens, 'url' => $url, 'tone' => 'neutral'],
        ]];
    }
}
