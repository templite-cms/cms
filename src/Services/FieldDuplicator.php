<?php

namespace Templite\Cms\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Templite\Cms\Models\BlockField;
use Templite\Cms\Models\GlobalField;

final class FieldDuplicator
{
    /** Копируем только структуру. Возвращаем плоский список для редактора. */
    public function duplicate(BlockField|GlobalField $source): Collection
    {
        return DB::transaction(function () use ($source) {
            $query = $source->newQuery()->whereNull('parent_id');
            if ($source instanceof BlockField) {
                $query->where('fieldable_type', $source->fieldable_type)->where('fieldable_id', $source->fieldable_id);
            }
            $roots = $query->lockForUpdate()->get();
            $root = $roots->findOrFail($source->id);
            $keys = $roots->pluck('key');
            $number = 1;
            do {
                $suffix = $number === 1 ? '_copy' : '_copy_'.$number;
                $key = mb_substr($root->key, 0, 64 - strlen($suffix)).$suffix;
                $number++;
            } while ($keys->contains($key));

            $copy = $root->replicate();
            $copy->key = $key;
            $copy->name = mb_substr($root->name, 0, 246).' (копия)';
            $copy->order = $roots->max('order') + 1;
            $copy->save();

            $created = collect([$copy]);
            $this->copyChildren($root, $copy->id, $created);

            return $created;
        });
    }

    private function copyChildren(BlockField|GlobalField $field, int $parentId, Collection $created): void
    {
        foreach ($field->children as $child) {
            $copy = $child->replicate();
            $copy->parent_id = $parentId;
            $copy->save();
            $created->push($copy);
            $this->copyChildren($child, $copy->id, $created);
        }
    }
}
