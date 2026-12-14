<?php

namespace Templite\Cms\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Templite\Cms\Models\GlobalField;
use Templite\Cms\Models\GlobalFieldValue;

final class GlobalSettingsValues
{
    /** Обновляем только переданные корневые поля. Каждый повторитель заменяется целиком. */
    public function save(array $values): void
    {
        DB::transaction(function () use ($values) {
            $roots = GlobalField::whereNull('parent_id')->with('allChildren')->get();
            $this->writeFields($roots, $values, null, 'values');
        });
    }

    private function writeFields(Collection $fields, array $values, ?int $parentId, string $path): void
    {
        $byId = $fields->keyBy('id');
        $byKey = $fields->keyBy('key');
        $seen = [];
        foreach ($values as $key => $value) {
            if ($key === '__uid') {
                continue;
            }

            $field = is_int($key) ? $byId->get($key) : $byKey->get($key);
            if (! $field || isset($seen[$field->id])) {
                throw ValidationException::withMessages(["$path.$key" => 'Неизвестное или повторно переданное поле. Обновите форму.']);
            }
            $seen[$field->id] = true;

            if ($field->isRepeater()) {
                $this->writeRows($field, $value, $parentId, "$path.$key");
                continue;
            }

            $attributes = ['global_field_id' => $field->id, 'parent_id' => $parentId];
            $data = ['value' => is_array($value) ? json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : $value];
            if ($parentId === null) {
                GlobalFieldValue::updateOrCreate($attributes, $data);
            } else {
                GlobalFieldValue::create($attributes + $data);
            }
        }

        // Пропуск обязательного вложенного массива равносилен пустому списку.
        if ($parentId !== null) {
            foreach ($fields as $field) {
                if ($field->isRepeater() && ! isset($seen[$field->id])) {
                    $this->writeRows($field, [], $parentId, "$path.$field->key");
                }
            }
        }
    }

    private function writeRows(GlobalField $field, mixed $rows, ?int $parentId, string $path): void
    {
        if (! is_array($rows) || ! array_is_list($rows)) {
            throw ValidationException::withMessages([$path => 'Ожидается список строк.']);
        }
        if ($error = $field->rowCountError(count($rows))) {
            throw ValidationException::withMessages([$path => $error]);
        }

        if ($parentId === null) {
            // Вложенные значения удалятся по FK вместе с прежними строками.
            $field->values()->whereNull('parent_id')->delete();
        }
        foreach ($rows as $order => $row) {
            if (! is_array($row)) {
                throw ValidationException::withMessages(["$path.$order" => 'Ожидается объект с полями строки.']);
            }
            $record = $field->values()->create(['parent_id' => $parentId, 'order' => $order]);
            $this->writeFields($field->allChildren, $row, $record->id, "$path.$order");
        }
    }
}
