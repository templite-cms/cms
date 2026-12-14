<?php

namespace Templite\Cms\Services\Ai\Tools;

use Templite\Cms\Http\Controllers\Api\BlockController;
use Templite\Cms\Models\Block;

class PreviewBlockTool extends PreviewTool
{
    protected const KIND = 'block';
    protected const MODEL = Block::class;
    protected const CONTROLLER = BlockController::class;
}
