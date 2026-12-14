<?php

namespace Templite\Cms\Services\Ai\Settings;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Templite\Cms\Models\BlockField;

/**
 * Что можно класть в глобальное поле: типы и требования к ключу.
 */
class SettingsKeyRules
{
    /** Типы глобальных полей — фолбэк config('cms.field_types') из Admin\GlobalSettingsController. */
    public const TYPES = [
        'text', 'textfield', 'number', 'img', 'file', 'editor', 'tiptap', 'html',
        'select', 'checkbox', 'radio', 'link', 'date', 'datetime',
        'array', 'color', 'page',
    ];

    /**
     * Имена, занятые переменными Blade и контекста рендеринга.
     *
     * Список общий с полями блока не случайно: глобальное поле и поле блока
     * попадают в одно и то же Blade-окружение, поэтому расходиться эти наборы
     * не должны. Ссылка вместо копии — список и так продублирован по
     * форм-реквестам, седьмая копия ушла бы из синхронизации первой.
     */
    public const RESERVED = BlockField::RESERVED_KEYS;

    /** Уникальность среди соседей проверяет apply_settings_layout при обходе дерева. */
    public function validateKey(string $key): array
    {
        $validator = Validator::make(['key' => $key], [
            'key' => [
                'required', 'string', 'max:64', 'regex:/^[a-z][a-z0-9_]*$/',
                Rule::notIn(self::RESERVED),
            ],
        ], [
            'key.regex' => 'Ключ пишется латиницей в snake_case и начинается с буквы: site_phone.',
            'key.not_in' => 'Ключ занят служебной переменной Blade. Нельзя использовать: '.implode(', ', self::RESERVED).'.',
        ]);

        return $validator->fails() ? $validator->errors()->toArray() : [];
    }

    /** @return array<string,array<int,string>> */
    public function validateType(string $type): array
    {
        return in_array($type, self::TYPES, true)
            ? []
            : ['type' => ['Тип «'.$type.'» не поддерживается. Доступные: '.implode(', ', self::TYPES).'.']];
    }
}
