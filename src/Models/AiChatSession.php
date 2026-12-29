<?php

namespace Templite\Cms\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Диалог с AI-ассистентом.
 *
 * @property int $id
 * @property int $manager_id
 * @property string|null $title
 */
class AiChatSession extends Model
{
    protected $table = 'cms_ai_chat_sessions';

    protected $fillable = [
        'manager_id',
        'title',
    ];

    /** До выдачи разрешения у каждого хода уже должно быть выбрано подключение. */
    public function scopeTemplite(Builder $query): void
    {
        $query->whereHas('runs')
            ->whereDoesntHave('runs', fn (Builder $runs) => $runs->whereNull('connection_id')->orWhere('connection_id', ''));
    }

    public function messages(): HasMany
    {
        return $this->hasMany(AiChatMessage::class, 'session_id');
    }

    public function runs(): HasMany
    {
        return $this->hasMany(AiRun::class, 'session_id');
    }

    public function manager(): BelongsTo
    {
        return $this->belongsTo(Manager::class);
    }
}
