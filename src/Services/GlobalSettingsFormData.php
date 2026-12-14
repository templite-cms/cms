<?php

namespace Templite\Cms\Services;

use Illuminate\Support\Collection;
use Templite\Cms\Models\GlobalFieldPage;

/**
 * Данные экрана значений глобальных настроек (`/cms/settings`): вкладки со
 * структурой и плоская карта «ключ поля → значение».
 *
 * Сборка живёт отдельно от контроллеров, потому что потребителей у неё два:
 * серверный рендер страницы (`Admin\GlobalSettingsController::index()`) и
 * эндпоинт перечитывания (`Api\GlobalSettingsController::form()`), которым
 * экран обновляет себя после структурных правок ассистента. Разойдись эти две
 * сборки — форма после обновления показывала бы не то же самое, что после F5,
 * и разницу пришлось бы ловить по симптомам.
 */
class GlobalSettingsFormData
{
    /**
     * @return array{
     *     pages: Collection<int,GlobalFieldPage>,
     *     values: array<string,mixed>
     * }
     */
    public function build(): array
    {
        $pages = GlobalFieldPage::with([
            'sections' => fn ($q) => $q->orderBy('order'),
            'sections.fields' => fn ($q) => $q->whereNull('parent_id')->orderBy('order'),
            'sections.fields.values' => fn ($q) => $q->whereNull('parent_id')->orderBy('id'),
            'sections.fields.values.allDescendants',
            'sections.fields.allChildren',
        ])->orderBy('order')->get();

        $resolver = app(GlobalFieldsResolver::class);
        $values = [];

        foreach ($pages as $page) {
            foreach ($page->sections as $section) {
                foreach ($section->fields as $field) {
                    $values[$field->key] = $resolver->resolveField($field);
                }
            }
        }

        return [
            'pages' => $pages,
            'values' => $values,
        ];
    }
}
