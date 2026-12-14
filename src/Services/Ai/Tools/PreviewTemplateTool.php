<?php

namespace Templite\Cms\Services\Ai\Tools;

use Templite\Cms\Http\Controllers\Api\TemplateCodeController;
use Templite\Cms\Models\TemplatePage;

class PreviewTemplateTool extends PreviewTool
{
    protected const KIND = 'template';
    protected const MODEL = TemplatePage::class;
    protected const CONTROLLER = TemplateCodeController::class;
}
