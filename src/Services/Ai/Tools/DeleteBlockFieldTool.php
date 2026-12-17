<?php

namespace Templite\Cms\Services\Ai\Tools;

use Templite\Cms\Models\Block;

class DeleteBlockFieldTool extends DeleteFieldTool
{
    protected const NAME = 'delete_block_field';

    protected const PERMISSION = 'blocks.edit';

    protected const OWNER = Block::class;

    protected const IDS = [
        'block_id' => 'ID блока из list_block_types',
        'field_id' => 'ID поля из list_block_types с with_fields=true или get_block_code',
    ];
}
