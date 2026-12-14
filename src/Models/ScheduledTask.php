<?php

namespace Templite\Cms\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Cache;

class ScheduledTask extends Model
{
    protected $table = 'cms_scheduled_tasks';

    protected $fillable = [
        'command',
        'arguments',
        'action_id',
        'queue_id',
        'action_params',
        'expression',
        'description',
        'is_system',
        'is_active',
        'without_overlapping',
    ];

    protected $casts = [
        'action_id' => 'integer',
        'queue_id' => 'integer',
        'action_params' => 'array',
        'is_system' => 'boolean',
        'is_active' => 'boolean',
        'without_overlapping' => 'boolean',
    ];

    public function action(): BelongsTo
    {
        return $this->belongsTo(Action::class);
    }

    public function queue(): BelongsTo
    {
        return $this->belongsTo(Queue::class);
    }

    // У одного Action может быть несколько независимых расписаний.
    public function runKey(): string
    {
        return $this->action_id ? 'action:'.$this->id : $this->command;
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeSystem($query)
    {
        return $query->where('is_system', true);
    }

    public function scopeCustom($query)
    {
        return $query->where('is_system', false);
    }

    public static function clearScheduleCache(): void
    {
        Cache::forget('cms:schedule_config');
    }
}
