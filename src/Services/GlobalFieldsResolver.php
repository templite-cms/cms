<?php

namespace Templite\Cms\Services;

use Illuminate\Support\Collection;
use Templite\Cms\Models\GlobalField;
use Templite\Cms\Support\FieldValueCaster;

/**
 * Сборка глобальных полей в плоскую карту `ключ => значение` — ровно ту,
 * что уходит в Blade как $global и в actions как $context->global.
 *
 * Логика переехала из GlobalFieldsMiddleware: её вторым потребителем стали
 * инструменты ассистента, а расхождение между тем, что агент читает, и тем,
 * что рендерится на странице, — худший из возможных багов этой области.
 */
class GlobalFieldsResolver
{
    /**
     * @return array<string,mixed>
     */
    public function resolve(): array
    {
        $fields = GlobalField::with([
            'allChildren',
            'values' => fn ($q) => $q->whereNull('parent_id')->orderBy('id'),
            'values.allDescendants',
        ])
            ->whereNull('parent_id')
            ->get();

        $result = [];

        foreach ($fields as $field) {
            $result[$field->key] = $this->resolveField($field);
        }

        return $result;
    }

    /** Те же значения для Blade и точечного чтения. Пагинация применяется к строкам повторителя. */
    public function resolveField(GlobalField $field, int $offset = 0, ?int $limit = null): mixed
    {
        $values = $field->relationLoaded('values') && $limit === null
            ? $field->values
            : $field->values()->whereNull('parent_id')->orderBy('id')
                ->when($limit !== null, fn ($q) => $q->offset($offset)->limit($limit))
                ->with('allDescendants')->get();

        if (! $field->isRepeater()) {
            $first = $values->first();

            return FieldValueCaster::cast($first ? $first->value : $field->default_value, $field->type);
        }

        return $this->rows($field, $values);
    }

    /** В старых записях ID мог принадлежать одноимённому полю другого массива. */
    private ?Collection $legacyKeys = null;

    private function rows(GlobalField $field, Collection $values): array
    {
        $children = $field->allChildren;
        $byId = $children->keyBy('id');
        $rows = [];

        foreach ($values as $record) {
            // До перехода на дерево вложенный список сохранялся одной JSON-строкой.
            if ($record->value !== null && $record->allDescendants->isEmpty()) {
                $legacy = json_decode($record->value, true);
                if (is_array($legacy) && array_is_list($legacy)) {
                    array_push($rows, ...$this->legacyRows($field, $legacy));
                    continue;
                }
            }

            $groups = $record->allDescendants->groupBy('global_field_id');
            $fallback = [];
            foreach ($groups as $id => $group) {
                if (! $byId->has($id)) {
                    $this->legacyKeys ??= GlobalField::pluck('key', 'id');
                    $fallback[$this->legacyKeys->get($id)] = $group;
                }
            }

            $row = [];
            foreach ($children as $child) {
                $items = $groups->get($child->id) ?? $fallback[$child->key] ?? collect();
                $row[$child->key] = $child->isRepeater()
                    ? $this->rows($child, $items)
                    : FieldValueCaster::cast($items->first()?->value, $child->type);
            }
            $rows[] = $row;
        }

        return $rows;
    }

    private function legacyRows(GlobalField $field, array $items): array
    {
        $rows = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $row = [];
            foreach ($field->allChildren as $child) {
                $value = $item[$child->key] ?? $item[$child->id] ?? null;
                $row[$child->key] = $child->isRepeater()
                    ? $this->legacyRows($child, is_array($value) ? $value : [])
                    : FieldValueCaster::cast($value, $child->type);
            }
            $rows[] = $row;
        }

        return $rows;
    }
}
