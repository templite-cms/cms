<?php

namespace Templite\Cms\Services\Ai\Tools;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Templite\Cms\Http\Controllers\Api\PageController;
use Templite\Cms\Models\Page;
use Templite\Cms\Models\TemplatePage;
use Templite\Cms\Services\Ai\EditorContext;

/**
 * Правка самой страницы: заголовок, адрес, шаблон, публикация.
 *
 * Блоки страницы правят другие инструменты — здесь только свойства страницы.
 */
class UpdatePageTool implements Tool
{
    use WritesPageProperties;

    public function name(): string
    {
        return 'update_page';
    }

    public function definition(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'page_id' => ['type' => 'integer', 'description' => 'ID страницы из list_pages'],
                ...$this->pageProperties(),
            ],
            'required' => ['page_id'],
        ];
    }

    public function execute(array $args, ?EditorContext $ctx): array
    {
        if ($denied = $this->denyWithoutPermission('pages.edit')) {
            return $denied;
        }

        return DB::transaction(fn () => $this->updatePage($args));
    }

    private function updatePage(array $args): array
    {
        validator($args, ['page_id' => 'required|integer'])->validate();
        $metadata = $this->importMetadata($args);
        if ($metadata && ($denied = $this->denyWithoutPermission('settings.edit'))) {
            return $denied;
        }
        $pageId = (int) ($args['page_id'] ?? 0);
        $page = Page::lockForUpdate()->find($pageId);

        if (!$page) {
            return ['error' => 'page_not_found', 'page_id' => $pageId];
        }

        $payload = $this->pagePayload($args, $page);
        if (isset($payload['template_page_id']) && !TemplatePage::whereKey($payload['template_page_id'])->exists()) {
            return [
                'error' => 'template_not_found',
                'template_id' => $payload['template_page_id'],
                'message' => 'Шаблона с таким id нет. Посмотри list_templates или создай его через create_template.',
            ];
        }
        if ($payload === [] && $metadata === []) {
            return ['error' => 'nothing_to_update', 'message' => 'Передай хотя бы одно изменяемое свойство страницы.'];
        }

        $request = Request::create("/api/cms/pages/{$pageId}", 'PUT', $payload);
        $request->setUserResolver(fn () => $this->currentManager());

        $response = app(PageController::class)->update($request, $pageId, $metadata);
        $data = $response->getData(true);

        if (($data['success'] ?? false) !== true) {
            return ['error' => 'save_failed', 'message' => $data['message'] ?? null];
        }

        $fresh = $page->fresh();

        return [
            'status' => 'saved',
            'page_id' => $pageId,
            // Адрес мог пересобраться из алиаса и родителя — показываем итог,
            // чтобы агент дал пользователю рабочую ссылку.
            'url' => $fresh?->url,
            'template_id' => $fresh?->template_page_id,
            'updated_fields' => array_keys($payload + $metadata),
        ];
    }
}
