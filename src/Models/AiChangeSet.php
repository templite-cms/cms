<?php

namespace Templite\Cms\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiChangeSet extends Model
{
    public const STAGED = 'staged';

    public const PENDING = 'pending';

    public const APPLIED = 'applied';

    public const DISCARDED = 'discarded';

    public const RESTORED = 'restored';

    protected $table = 'cms_ai_change_sets';

    protected $fillable = ['run_id', 'command_id', 'base', 'changes', 'status', 'page_block_id'];

    protected $casts = ['base' => 'array', 'changes' => 'array', 'page_block_id' => 'integer', 'recovery' => 'array'];

    public function run(): BelongsTo
    {
        return $this->belongsTo(AiRun::class, 'run_id');
    }
}
