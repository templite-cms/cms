<?php

namespace Templite\Cms\Services\Ai\Tools;

use Templite\Cms\Models\TemplatePage;

class DeleteTemplateFieldTool extends DeleteFieldTool
{
    protected const NAME = 'delete_template_field';

    protected const PERMISSION = 'templates.edit';

    protected const OWNER = TemplatePage::class;

    protected const IDS = [
        'template_id' => 'ID шаблона из list_templates',
        'field_id' => 'ID поля из get_template_code',
    ];
}
