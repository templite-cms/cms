<?php

namespace Templite\Cms\Services\Ai\Changes;

use Illuminate\Support\Collection;
use Templite\Cms\Enums\PageBlockStatus;
use Templite\Cms\Models\PageBlock;
use Templite\Cms\Services\Ai\Connections\ConnectionError;

/** Карта принадлежит одному сравнению в CMS. Значения остаются в блоке-источнике. */
final class LocalContacts
{
    private const MARKERS = ['phone' => 'CONTACT_PHONE_1', 'email' => 'CONTACT_EMAIL_1'];

    public static function markers(Collection $blocks, Collection $fields, int $blockId): ?array
    {
        $sources = $blocks->filter(fn (PageBlock $item) => (int) $item->block_id === $blockId
            && $item->status === PageBlockStatus::Published && $item->preset_id === null);
        if ($sources->count() !== 1) {
            return null;
        }
        $source = $sources->first();
        $markers = [];
        foreach (self::MARKERS as $field => $marker) {
            $matches = $fields->whereNull('parent_id')->whereStrict('key', $field);
            if ($matches->count() === 1 && in_array($matches->first()->type, ['text', 'textfield'], true)
                && self::valid($field, $source->data[$field] ?? null)) {
                $markers[$field] = $marker;
            }
        }

        return $markers ? ['source_id' => $source->id, 'fields' => $markers] : null;
    }

    /** Только при подтверждении, под блокировками той же версии страницы и схемы полей. */
    public static function resolve(array $change, array $markers): array
    {
        $source = PageBlock::where('page_id', $change['page_id'])->where('block_id', $change['block_id'])
            ->published()->whereNull('preset_id')->lockForUpdate()->find($markers['source_id']);
        if (! $source) {
            throw new ConnectionError('REVIEW_CHANGED');
        }

        $values = [];
        foreach ($markers['fields'] as $field => $marker) {
            if (! isset(self::MARKERS[$field]) || self::MARKERS[$field] !== $marker
                || ! self::valid($field, $source->data[$field] ?? null)) {
                throw new ConnectionError('REVIEW_CHANGED');
            }
            $values[$field] = $source->data[$field];
        }

        return $values;
    }

    private static function valid(string $field, mixed $value): bool
    {
        if (! is_string($value) || strlen($value) > 160) {
            return false;
        }

        return match ($field) {
            'phone' => preg_match('/\A(?:\+7|8)(?:[ ().-]*[0-9]){10}\z/', $value) === 1,
            'email' => preg_match('/\A[a-z0-9._%+-]+@[a-z0-9.-]+\.[a-z]{2,}\z/i', $value) === 1
                && filter_var($value, FILTER_VALIDATE_EMAIL) !== false,
            default => false,
        };
    }
}
