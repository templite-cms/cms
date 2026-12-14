<?php

namespace Templite\Cms\Services\Ai\Tools;

use Templite\Cms\Services\ActionCodeValidator;
use Templite\Cms\Services\Ai\EditorContext;

class ValidateActionCodeTool implements Tool
{
    use ChecksCodePermission;

    public function __construct(private readonly ActionCodeValidator $validator) {}

    public function name(): string
    {
        return 'validate_action_code';
    }

    public function definition(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'code' => ['type' => 'string', 'description' => 'Полный PHP-код черновика action, начиная с <?php'],
            ],
            'required' => ['code'],
        ];
    }

    public function execute(array $args, ?EditorContext $ctx): array
    {
        if ($denied = $this->denyIfNoCodePermission('actions.code')) {
            return $denied;
        }

        $input = validator($args, ['code' => 'required|string'])->validate();
        $errors = $this->validator->validate($input['code']);
        if ($errors) {
            return ['ok' => false, 'executed' => false, 'error' => 'validation_failed', 'details' => ['code' => $errors]];
        }

        return ['ok' => true, 'executed' => false];
    }
}
