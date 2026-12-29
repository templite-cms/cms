<?php

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Support\Facades\Route;
use Templite\Cms\Http\Controllers\Web\RenderController;
use Templite\Cms\Http\Controllers\Web\SitemapController;
use Templite\Cms\Http\Controllers\Web\BlockActionController;
use Templite\Cms\Http\Controllers\Web\DirectActionController;

/*
|--------------------------------------------------------------------------
| CMS Public Routes
|--------------------------------------------------------------------------
|
| Маршруты публичной части сайта.
| Рендеринг страниц, sitemap, actions блоков.
| Middleware: web, cms.global_fields, cms.timezone
|
*/

Route::get('/cms-design/{file}/content', \Templite\Cms\Http\Controllers\Web\DesignAssetController::class)
    ->where('file', '[a-z0-9-]+\.(jpg|woff2)')->name('cms.design-asset');

Route::middleware(['web', 'cms.security_headers', 'cms.global_fields', 'cms.timezone'])->group(function () {

    // Direct Action (CSRF проверяется per-action через csrfEnabled() в классе действия)
    // Защита: throttle + honeypot + allow_http флаг + опциональный CSRF
    Route::match(['get', 'post'], '/action/{actionSlug}', [DirectActionController::class, 'handle'])
        ->where('actionSlug', '[a-z0-9_-]+')
        ->middleware(['throttle:10,1', 'cms.honeypot'])
        ->withoutMiddleware([PreventRequestForgery::class, VerifyCsrfToken::class])
        ->name('cms.direct-action');

    // XML Sitemap
    Route::get('/sitemap.xml', [SitemapController::class, 'index'])->name('cms.sitemap');

    // Block Actions (обработка POST-запросов форм)
    // TASK-S01: Rate limiting (10 запросов/мин) + honeypot anti-bot защита.
    // CSRF-токен проверяется автоматически через middleware 'web'.
    Route::post('/cms/block-action/{pageBlockId}', [BlockActionController::class, 'handle'])
        ->middleware(['throttle:10,1', 'cms.honeypot'])
        ->name('cms.block-action');
    Route::post('/cms/action/{blockSlug}', [BlockActionController::class, 'handleBySlug'])
        ->middleware(['throttle:10,1', 'cms.honeypot'])
        ->name('cms.action');

    // Главная страница
    Route::get('/', [RenderController::class, 'home'])->name('cms.home');

    // Явные маршруты приложения (включая /up) имеют приоритет над страницами CMS.
    // Исключаем префикс админки и API из catch-all
    $adminUrl = config('cms.admin_url', 'cms');
    Route::get('/{url}', [RenderController::class, 'page'])
        ->fallback()
        ->where('url', '^(?!' . preg_quote($adminUrl, '/') . '(/|$)|api/|action/|\.well-known/|oauth/).*')
        ->name('cms.page');
});
