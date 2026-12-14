<?php

namespace Templite\Cms\Services;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Templite\Cms\Models\Page;
use Templite\Cms\Models\PageTypeAttribute;

class PageAttributeValues
{
    /** The editor addresses fields by id. The public attributes endpoint uses their keys. */
    public function read(Page $page, bool $byKey = false): array
    {
        $values = [];
        foreach ($page->attributeValues as $row) {
            $field = $row->attribute;
            if (!$field || $field->page_type_id != $page->type_id) {
                continue;
            }

            $values[$byKey ? $field->key : $field->id] = match ($field->type) {
                'boolean' => filter_var($row->value, FILTER_VALIDATE_BOOLEAN),
                'number' => is_numeric($row->value) ? $row->value + 0 : $row->value,
                'multi_select' => $this->decodeList($row->value),
                default => $row->value,
            };
        }

        return $values;
    }

    private function decodeList(string $value): array
    {
        $decoded = json_decode($value, true);
        return is_array($decoded) ? $decoded : ($value === '' ? [] : [$value]);
    }

    /** Validate the entire patch before applying it in the caller's transaction. */
    public function save(Page $page, array $values, string $prefix = 'attribute_values'): void
    {
        if (!$values) {
            return;
        }
        $fields = PageTypeAttribute::where('page_type_id', $page->type_id)->get()->keyBy('id');
        $encoded = [];
        foreach ($values as $id => $value) {
            $field = $fields->get($id);
            $path = "$prefix.$id";
            if (!$field) {
                throw ValidationException::withMessages([$path => 'Атрибут не принадлежит типу страницы.']);
            }

            $options = $field->options['options'] ?? $field->options ?? [];
            $choices = array_map(fn ($option) => is_array($option) ? ($option['value'] ?? null) : $option, $options);
            $choiceRules = $choices ? [Rule::in($choices)] : [];
            $rules = match ($field->type) {
                'boolean' => ['boolean'],
                'number' => ['numeric'],
                'date' => ['string', 'date'],
                'select' => ['string', ...$choiceRules],
                'multi_select' => ['array', 'list'],
                default => ['string'],
            };
            $validation = [$path => [$field->required ? 'required' : 'nullable', ...$rules]];
            if ($field->type === 'multi_select') {
                $validation["$path.*"] = ['required', 'string', ...$choiceRules];
            }
            Validator::make([$prefix => [$id => $value]], $validation)->validate();

            // Keep the existing indexed scalar representation for filters and exports.
            $encoded[$id] = match ($field->type) {
                'multi_select' => json_encode($value ?? [], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'boolean' => $value === null ? null : (string) (int) $value,
                'string', 'text' => $value ?? '',
                default => $value === null ? null : (string) $value,
            };
            if (mb_strlen($encoded[$id] ?? '') > 255) {
                throw ValidationException::withMessages([$path => 'Значение атрибута превышает 255 символов.']);
            }
        }

        foreach ($encoded as $id => $value) {
            if ($value === null) {
                $page->attributeValues()->where('attribute_id', $id)->delete();
            } else {
                $page->attributeValues()->updateOrCreate(['attribute_id' => $id], ['value' => $value]);
            }
        }
    }
}
