<?php

namespace Templite\Cms\Services\Ai\Tools;

use Illuminate\Support\Arr;
use Templite\Cms\Models\Page;

trait WritesPageProperties
{
    use ChecksManagerPermission;

    /** Публикацией и расписанием в чате управляет только менеджер через редактор. */
    public function forPageChannel(array $properties, string $channel): array
    {
        return $channel === ToolCatalog::CHANNEL_MCP
            ? $properties
            : Arr::except($properties, ['status', 'publish_at', 'unpublish_at']);
    }

    private function pageProperties(): array
    {
        return [
            'title' => ['type' => 'string', 'description' => 'Заголовок страницы'],
            'alias' => ['type' => 'string', 'description' => 'ЧПУ-сегмент. Смена alias меняет адрес страницы'],
            'type_id' => ['type' => ['integer', 'null'], 'description' => 'ID из list_page_types или null'],
            'template_id' => ['type' => 'integer', 'minimum' => 0, 'description' => 'ID из list_templates. 0 отвязывает шаблон'],
            'template_data' => ['type' => ['object', 'null'], 'description' => 'Значения полей шаблона по ключам. При обновлении меняются указанные ключи, null очищает объект'],
            'bread_title' => ['type' => ['string', 'null'], 'description' => 'Название для хлебных крошек'],
            'status' => ['type' => 'integer', 'enum' => [0, 1], 'description' => '1 — опубликована, 0 — черновик'],
            'publish_at' => ['type' => ['string', 'null'], 'description' => 'Начало публикации или null'],
            'unpublish_at' => ['type' => ['string', 'null'], 'description' => 'Окончание публикации или null'],
            'views' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Импорт просмотров, требует settings.edit'],
            'created_at' => ['type' => 'string', 'description' => 'Исходная дата создания при импорте, требует settings.edit'],
            'updated_at' => ['type' => 'string', 'description' => 'Исходная дата обновления при импорте, требует settings.edit'],
            'seo_data' => ['type' => ['object', 'null'], 'description' => 'Частичное обновление SEO-ключей. Остальные ключи сохраняются, null очищает объект'],
            'social_data' => ['type' => ['object', 'null'], 'description' => 'Частичное обновление og_title, og_description, og_image. Остальные ключи сохраняются, null очищает объект'],
            'img' => ['type' => ['integer', 'null'], 'description' => 'ID изображения из медиатеки или null'],
        ];
    }

    private function pagePayload(array $args, ?Page $page = null): array
    {
        $payload = Arr::only($args, array_keys($this->pageProperties()));
        validator($payload, [
            'template_id' => 'sometimes|integer|min:0',
            'template_data' => 'sometimes|nullable|array',
            'seo_data' => 'sometimes|nullable|array',
            'social_data' => 'sometimes|nullable|array',
        ])->validate();

        if (isset($payload['template_id'])) {
            $payload['template_page_id'] = (int) $payload['template_id'] ?: null;
            unset($payload['template_id']);
        }

        if ($page) {
            foreach (['template_data', 'seo_data', 'social_data'] as $key) {
                if (isset($payload[$key])) {
                    $payload[$key] = array_replace($page->{$key} ?? [], $payload[$key]);
                }
            }
        }

        return Arr::except($payload, ['views', 'created_at', 'updated_at']);
    }

    private function importMetadata(array $args): array
    {
        return validator($args, [
            'views' => 'sometimes|integer|min:0|max:2147483647',
            'created_at' => 'sometimes|required|date',
            'updated_at' => 'sometimes|required|date',
        ])->validate();
    }
}
