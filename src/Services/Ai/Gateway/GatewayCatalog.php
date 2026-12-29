<?php

namespace Templite\Cms\Services\Ai\Gateway;

use stdClass;
use Templite\Cms\Models\Manager;
use Templite\Cms\Services\Ai\Connections\AccountApi;
use Templite\Cms\Services\Ai\Connections\ConnectionError;
use Templite\Cms\Services\Ai\Tools\ToolCatalog;
use Templite\Cms\Services\Ai\Tools\ToolRegistry;

/** Локальная часть контракта cms-1. Описания функций для модели остаются в Gateway. */
final readonly class GatewayCatalog
{
    public const VERSION = 'cms-1';

    public const READ = 'list_block_types';

    public const PROPOSE = 'add_block_to_page';

    // Объекты закрытые, все перечисленные поля обязательны. Порядок команд задаёт профиль.
    public const PARAMETERS = [
        self::READ => [],
        self::PROPOSE => ['page_id' => 'integer', 'block_id' => 'integer', 'data' => ['text' => 'string']],
    ];

    private const PERMISSIONS = [
        self::READ => 'blocks.view',
        self::PROPOSE => 'pages.edit',
    ];

    public function __construct(private ToolRegistry $registry, private GatewayContext $gateway) {}

    /** @return list<string> */
    public function available(Manager $manager): array
    {
        if (! $manager->is_active || ! $manager->hasPermission('ai.use') || ! $manager->hasPermission('pages.view')) {
            return [];
        }

        $policy = config('templite-ai.allowed_tools');
        $tools = [];
        foreach (array_keys(self::PARAMETERS) as $name) {
            if (is_array($policy) && in_array($name, $policy, true)
                && $this->registry->allows($name, ToolCatalog::CHANNEL_ASSISTANT)
                && $manager->hasPermission(self::PERMISSIONS[$name])) {
                $tools[] = $name;
            }
        }

        return $tools;
    }

    /** Проверяем исходные JSON-объекты до любого приведения типов в инструментах CMS. */
    public function arguments(stdClass $command, array $context, ?string $prior): array
    {
        $name = $prior === null ? self::READ : self::PROPOSE;
        if (count((array) $command) !== 4 || ($command->type ?? null) !== 'tool_call'
            || ! AccountApi::validId($command->command_id ?? null) || $command->command_id === $prior
            || ($command->name ?? null) !== $name || ! in_array($name, $context['tools'], true)) {
            throw new ConnectionError('UNSAFE_OUTPUT');
        }

        return $name === self::PROPOSE
            ? $this->addition($command->arguments ?? null, $context)
            : $this->parseObject($command->arguments ?? null, self::PARAMETERS[$name]);
    }

    public function addition(mixed $value, array $context): array
    {
        $arguments = $this->parseObject($value, self::PARAMETERS[self::PROPOSE]);
        $this->gateway->check($arguments, output: true);
        $title = $arguments['data']['text'];
        if ($arguments['page_id'] !== $context['page_id'] || $arguments['block_id'] !== $context['block_id']
            || mb_strlen($title) > 160 || ! preg_match('/\A[А-Яа-яЁё ,.!?«»—–-]+\z/u', $title)
            || ! preg_match('/коф/iu', $title)) {
            throw new ConnectionError('UNSAFE_OUTPUT');
        }

        return $arguments;
    }

    private function parseObject(mixed $value, array $schema): array
    {
        if (! $value instanceof stdClass || count((array) $value) !== count($schema)) {
            throw new ConnectionError('UNSAFE_OUTPUT');
        }

        $parsed = [];
        foreach ($schema as $key => $type) {
            $field = $value->$key ?? null;
            $parsed[$key] = match (true) {
                is_array($type) => $this->parseObject($field, $type),
                $type === 'integer' && is_int($field) && $field > 0 => $field,
                $type === 'string' && is_string($field) => $field,
                default => throw new ConnectionError('UNSAFE_OUTPUT'),
            };
        }

        return $parsed;
    }
}
