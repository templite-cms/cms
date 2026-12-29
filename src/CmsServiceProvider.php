<?php

namespace Templite\Cms;

use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Queue\Worker;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Routing\Router;
use Templite\Cms\Http\Middleware\AddSecurityHeaders;
use Templite\Cms\Http\Middleware\AuthManager;
use Templite\Cms\Http\Middleware\GlobalFieldsMiddleware;
use Templite\Cms\Http\Middleware\HoneypotProtection;
use Templite\Cms\Http\Middleware\OptimizeImages;
use Templite\Cms\Http\Middleware\Timezone;
use Templite\Cms\Jobs\RunScheduledAction;
use Templite\Cms\Models\Manager;
use Templite\Cms\Models\Queue;
use Templite\Cms\Models\ScheduledTask;
use Templite\Cms\Services\ActionRegistry;
use Templite\Cms\Services\Ai\Changes\DraftCleanup;
use Templite\Cms\Services\Ai\Connections\AiBrowser;
use Templite\Cms\Services\Ai\Connections\RunGrants;
use Templite\Cms\Services\BlockRegistry;
use Templite\Cms\Services\CacheManager;
use Templite\Cms\Services\ComponentRegistry;
use Templite\Cms\Services\HandlerRegistry;
use Templite\Cms\Services\ModuleRegistry;
use Templite\Cms\Modules\CmsModule;

class CmsServiceProvider extends ServiceProvider
{
    /**
     * Регистрация сервисов.
     */
    public function register(): void
    {
        // 0. Глобальные хелперы шаблонов (cms_file, cms_file_url)
        require_once __DIR__ . '/Helpers/functions.php';

        // 1. Конфигурация
        $this->mergeConfigFrom(__DIR__ . '/../config/cms.php', 'cms');
        $this->mergeConfigFrom(__DIR__ . '/../config/templite-ai.php', 'templite-ai');

        // 2. Модульная система
        $this->app->singleton(ModuleRegistry::class);
        $this->app->singleton(HandlerRegistry::class);
        $this->app->singleton(CmsModule::class);
        $this->app->tag([CmsModule::class], 'cms.modules');

        // 3. Синглтоны сервисов
        $this->app->singleton(CacheManager::class);
        $this->app->singleton(BlockRegistry::class);
        $this->app->singleton(ActionRegistry::class);
        $this->app->singleton(ComponentRegistry::class);
        $this->app->singleton(\Templite\Cms\Services\TwoFactorService::class);
        $this->app->singleton(\Templite\Cms\Services\AssetResolver::class);
        $this->app->singleton(\Templite\Cms\Services\TiptapHtmlProcessor::class);
        $this->app->singleton(\Templite\Cms\Dashboard\DashboardWidgetRegistry::class);

        // scoped: очередь сбрасывает экземпляр между заданиями — канал хода
        // ассистента не достанется следующему заданию воркера
        $this->app->scoped(\Templite\Cms\Services\ActionChannel::class);
    }

    /**
     * Загрузка сервисов.
     */
    public function boot(): void
    {
        // 0. Morph map для полиморфных полей
        Relation::enforceMorphMap([
            'block' => \Templite\Cms\Models\Block::class,
            'template_page' => \Templite\Cms\Models\TemplatePage::class,
            'manager' => \Templite\Cms\Models\Manager::class,
        ]);

        // 0. Force HTTPS if APP_URL uses https
        if (str_starts_with(config('app.url', ''), 'https://')) {
            \Illuminate\Support\Facades\URL::forceScheme('https');
        }

        // 0. Auth guard & provider для менеджеров CMS
        $this->configureAuth();
        // Не сохраняем разрешения предыдущего запроса в Gate.
        Gate::before(static function ($user, string $ability): ?bool {
            return $user instanceof Manager && $user->hasPermission($ability) ? true : null;
        });
        $this->registerAiConnectionEvents();

        // 1. Миграции
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');

        // 2. Роуты
        $this->app['config']->set('cms.admin_url', \Templite\Cms\Models\CmsConfig::getAdminUrl());
        $this->loadRoutesFrom(__DIR__ . '/../routes/api.php');
        $this->loadRoutesFrom(__DIR__ . '/../routes/admin.php');
        $this->loadRoutesFrom(__DIR__ . '/../routes/web.php');

        // 3. Views (Blade)
        $this->loadViewsFrom(__DIR__ . '/../resources/views', 'cms');

        // 3.05. Blade directive for CMS asset resolution
        Blade::directive('cmsAsset', function ($expression) {
            return "<?php echo app(\Templite\Cms\Services\AssetResolver::class)->resolve({$expression}); ?>";
        });

        // 3.1. Anonymous Blade components: <x-cms::slug />
        // Resolves storage/cms/components/{slug}/index.blade.php
        Blade::anonymousComponentPath(storage_path('cms/components'), 'cms');

        // 3.2. Scan component registry (app, storage, vendor)
        app(ComponentRegistry::class)->scan();

        // 3.3. Scan action registry (app, storage) — иначе файловые
        // кастомные actions не резолвятся и тихо пропускаются ($actions = [])
        app(ActionRegistry::class)->scan();

        // 4. Middleware
        $this->registerMiddleware();

        // 5. Публикация конфигурации
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../config/cms.php' => config_path('cms.php'),
            ], 'cms-config');

            $this->publishes([
                __DIR__ . '/../resources/views' => resource_path('views/vendor/cms'),
            ], 'cms-views');

            $this->publishes([
                __DIR__ . '/../public' => public_path('vendor/cms'),
            ], 'cms-assets');

            $this->publishes([
                __DIR__ . '/../dist/build' => public_path('build'),
            ], 'cms-build');

            // Только queue:work --name=templite. Обычные воркеры с --queue
            // продолжают слушать указанные им очереди.
            Worker::popUsing('templite', static function (callable $pop) {
                $manager = app('queue');
                $checkPause = method_exists($manager, 'isPaused') && (Worker::$pausable ?? true);

                // Читаем список заново между заданиями, в том числе после простоя.
                foreach (Queue::activeNames() as $index => $name) {
                    if ($checkPause && $manager->isPaused($manager->getDefaultDriver(), $name)) {
                        continue;
                    }

                    if (($job = $pop($name, $index)) !== null) {
                        return $job;
                    }
                }

                // Нет активных очередей — ждём следующего опроса без перехода на default.
                return null;
            });

            // Команды
            $this->commands([
                Console\Commands\RotateAiConnections::class,
                Console\Commands\CmsInstallCommand::class,
                Console\Commands\CmsUpdateCommand::class,
                Console\Commands\MakeBlockCommand::class,
                Console\Commands\MakeActionCommand::class,
                Console\Commands\MakeComponentCommand::class,
                Console\Commands\ResizeImagesCommand::class,
                Console\Commands\CacheClearCommand::class,
                Console\Commands\CompileAssetsCommand::class,
                Console\Commands\ProcessScheduledPagesCommand::class,
                Console\Commands\CheckSecurityCommand::class,
                Console\Commands\CleanupExportsCommand::class,
                Console\Commands\CleanupExpiredSessionsCommand::class,
                Console\Commands\CleanupExpired2faDevicesCommand::class,
                Console\Commands\CleanupScheduleHistoryCommand::class,
                Console\Commands\PruneManagerLogCommand::class,
                Console\Commands\RunActionCommand::class,
                Console\Commands\ResetManagerPasswordCommand::class,
            ]);
        }

        // 6. Register queue stats listener
        \Illuminate\Support\Facades\Event::listen(
            \Illuminate\Queue\Events\JobProcessed::class,
            \Templite\Cms\Listeners\QueueStatsListener::class
        );

        // 6.1. Queue pause support — skip job processing when paused
        $this->app['queue']->looping(function () {
            return !\Illuminate\Support\Facades\Cache::get('cms:queue:paused', false);
        });

        // 6.1. Аргументы MCP-инструментов доходят как прислал клиент: пустая
        // строка в коде шаблона значит «удалить файл», а не null, и отступы
        // кода нельзя обрезать. Ассистент передаёт их мимо HTTP — так же.
        $isMcp = fn (\Illuminate\Http\Request $request) => $request->is('api/cms/mcp/*');
        $keepRawText = static fn (\Illuminate\Http\Request $request) => $isMcp($request)
            || ($request->isMethod('PUT') && $request->is('api/cms/file-manager/file'));
        \Illuminate\Foundation\Http\Middleware\TrimStrings::skipWhen($keepRawText);
        \Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull::skipWhen($keepRawText);
        // До auth:sanctum. При открытии ссылки браузером без токена Laravel
        // иначе пытается перенаправить на отсутствующий маршрут login.
        \Illuminate\Support\Facades\Route::matched(static function (\Illuminate\Routing\Events\RouteMatched $event) use ($isMcp) {
            if ($isMcp($event->request)) {
                $event->request->headers->set('Accept', 'application/json');
            }
        });

        // 6.2. Dynamic API rate limiter from CMS settings
        \Illuminate\Support\Facades\RateLimiter::for('cms-api', function (\Illuminate\Http\Request $request) {
            $limit = (int) \Templite\Cms\Models\CmsConfig::getValue('api_rate_limit', 120);

            return \Illuminate\Cache\RateLimiting\Limit::perMinute(max($limit, 10))
                ->by($request->user()?->id ?: $request->ip());
        });

        // 7. Расписание команд
        $this->registerSchedule();
    }

    /**
     * Настройка auth guard и provider для менеджеров CMS.
     */
    protected function configureAuth(): void
    {
        $config = $this->app['config'];

        $config->set('auth.guards.manager', [
            'driver' => 'session',
            'provider' => 'managers',
        ]);

        $config->set('auth.providers.managers', [
            'driver' => 'eloquent',
            'model' => \Templite\Cms\Models\Manager::class,
        ]);

        // Sanctum должен проверять guard 'manager' для SPA-аутентификации
        $config->set('sanctum.guard', ['manager']);

        // Гарантируем, что текущий домен приложения есть в stateful-списке Sanctum,
        // иначе EnsureFrontendRequestsAreStateful не инициализирует сессию
        $appHost = parse_url(config('app.url', ''), PHP_URL_HOST);
        if ($appHost) {
            $stateful = $config->get('sanctum.stateful', []);
            if (!in_array($appHost, $stateful)) {
                $stateful[] = $appHost;
                $config->set('sanctum.stateful', $stateful);
            }
        }
    }

    /**
     * Регистрация middleware.
     */
    protected function registerMiddleware(): void
    {
        /** @var Router $router */
        $router = $this->app->make(Router::class);

        // Middleware-алиасы
        $router->aliasMiddleware('cms.auth', AuthManager::class);
        $router->aliasMiddleware('cms.global_fields', GlobalFieldsMiddleware::class);
        $router->aliasMiddleware('cms.optimize_images', OptimizeImages::class);
        $router->aliasMiddleware('cms.timezone', Timezone::class);
        $router->aliasMiddleware('cms.honeypot', HoneypotProtection::class);
        $router->aliasMiddleware('cms.security_headers', AddSecurityHeaders::class);
    }

    private function registerAiConnectionEvents(): void
    {
        Event::listen([Login::class, Logout::class], static function (Login|Logout $event): void {
            if ($event->guard === 'manager') {
                app(AiBrowser::class)->logout();
            }
        });
        Manager::deleted(static function (Manager $manager): void {
            app(RunGrants::class)->stop(['manager_id' => $manager->id]);
        });
        Manager::updated(static function (Manager $manager): void {
            if ($manager->wasChanged(['is_active', 'type_id', 'personal_permissions', 'use_personal_permissions'])
                && (! $manager->is_active || ! $manager->fresh()->hasPermission('ai.use'))) {
                app(RunGrants::class)->stop(['manager_id' => $manager->id]);
            }
        });
    }

    /**
     * Регистрация расписания команд.
     */
    protected function registerSchedule(): void
    {
        $this->app->booted(function () {
            try {
                if (!\Illuminate\Support\Facades\Schema::hasTable('cms_scheduled_tasks')) {
                    return;
                }

                $config = \Illuminate\Support\Facades\Cache::remember('cms:schedule_config', 300, function () {
                    return [
                        'tasks' => \Templite\Cms\Models\ScheduledTask::active()->get()->toArray(),
                        'queues' => \Illuminate\Support\Facades\Schema::hasTable('cms_queues')
                            ? Queue::active()->processViaSchedule()->ordered()->get()->toArray()
                            : [],
                    ];
                });

                $schedule = $this->app->make(\Illuminate\Console\Scheduling\Schedule::class);

                $schedule->call(static fn () => app(RunGrants::class)->sweep())
                    ->name('cms:ai-grants')->everyMinute()->withoutOverlapping(5);
                $schedule->call(static fn () => app(DraftCleanup::class)->sweep())
                    ->name('cms:ai-draft-cleanup')->everyMinute()->withoutOverlapping(5);

                // Register scheduled tasks from DB
                foreach ($config['tasks'] as $task) {
                    if (!empty($task['action_id'])) {
                        $id = $task['id'];
                        $schedule->call(static function () use ($id) {
                            $current = ScheduledTask::active()->whereNotNull('action_id')->find($id);
                            if ($current) {
                                RunScheduledAction::enqueue($current);
                            }
                        })->name("action:{$id}")->cron($task['expression']);

                        // Историю пишет воркер после выполнения Action.
                        continue;
                    }

                    $arguments = !empty($task['arguments'])
                        ? str_getcsv($task['arguments'], ' ')
                        : [];

                    $event = $schedule->command($task['command'], $arguments)
                        ->cron($task['expression']);

                    if ($task['without_overlapping']) {
                        $event->withoutOverlapping();
                    }

                    $this->wrapScheduleEvent($event, $task['command']);
                }

                // Docker уже обслуживает все активные очереди отдельным сервисом.
                // Проверяем флаг вне общего кэша расписания для разных процессов.
                if (getenv('CMS_MANAGED_QUEUE_WORKER') === '1') {
                    return;
                }

                // Register queue workers via schedule (for non-Docker hosting)
                foreach ($config['queues'] as $queue) {
                    $event = $schedule->command('queue:work', [
                        '--stop-when-empty',
                        '--queue=' . $queue['name'],
                        '--tries=' . $queue['tries'],
                        '--timeout=' . $queue['timeout'],
                        '--sleep=' . $queue['sleep'],
                    ])->everyMinute()->withoutOverlapping();

                    $this->wrapScheduleEvent($event, 'queue:work:' . $queue['name']);
                }
            } catch (\Throwable $e) {
                // Fresh install before migrations — silently skip
                \Illuminate\Support\Facades\Log::debug('CMS schedule registration skipped: ' . $e->getMessage());
            }
        });
    }

    protected function wrapScheduleEvent($event, string $name): void
    {
        $startTime = null;

        $event
            ->before(function () use ($name, &$startTime) {
                $startTime = microtime(true);
                \Illuminate\Support\Facades\Cache::put("schedule:running:{$name}", true, 300);
            })
            ->after(function () use ($name, &$startTime) {
                $durationMs = $startTime ? (int) ((microtime(true) - $startTime) * 1000) : 0;
                \Templite\Cms\Models\ScheduleHistory::create([
                    'command' => $name,
                    'status' => 'success',
                    'duration_ms' => $durationMs,
                    'ran_at' => now(),
                ]);
                \Illuminate\Support\Facades\Cache::forget("schedule:running:{$name}");
            })
            ->onFailure(function () use ($name, &$startTime) {
                $durationMs = $startTime ? (int) ((microtime(true) - $startTime) * 1000) : 0;
                \Templite\Cms\Models\ScheduleHistory::create([
                    'command' => $name,
                    'status' => 'fail',
                    'duration_ms' => $durationMs,
                    'error' => 'Task failed',
                    'ran_at' => now(),
                ]);
                \Illuminate\Support\Facades\Cache::forget("schedule:running:{$name}");
            });
    }
}
