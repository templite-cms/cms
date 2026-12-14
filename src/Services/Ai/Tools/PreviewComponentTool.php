<?php

namespace Templite\Cms\Services\Ai\Tools;

use Templite\Cms\Http\Controllers\Api\ComponentController;
use Templite\Cms\Models\Component;

class PreviewComponentTool extends PreviewTool
{
    protected const KIND = 'component';
    protected const MODEL = Component::class;
    protected const CONTROLLER = ComponentController::class;
}
