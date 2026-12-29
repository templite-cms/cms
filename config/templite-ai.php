<?php

use Templite\Cms\Services\Ai\Gateway\AssistantCatalog;

return [
    'filter_policy' => 'p1',
    'skip_chat_output_filter' => env('TEMPLITE_AI_LOCAL_SKIP_OUTPUT_FILTER', false) === true,
    'api' => env('TEMPLITE_AI_API_URL', 'https://api.ai.templite.ru'),
    'owner_url' => env('TEMPLITE_AI_OWNER_URL', 'https://ai.templite.ru'),
    'gateway' => env('TEMPLITE_AI_GATEWAY_URL', 'https://gateway.ai.templite.ru'),
    // Установка может сузить каталог чата. На разрешения MCP список не влияет.
    'isolation' => env('TEMPLITE_AI_ISOLATION', is_dir(base_path('storage/app/ai-tools/php'))),
    'assistant_tools' => array_keys(AssistantCatalog::TOOLS),
    // Файлы установленных блоков остаются в CMS, пока владелец сайта не разрешит передачу исходников.
    'photos' => ['unsplash' => env('UNSPLASH_ACCESS_KEY'), 'pexels' => env('PEXELS_API_KEY')],
    'design_review' => env('TEMPLITE_AI_DESIGN_REVIEW', true),
    'send_code' => env('TEMPLITE_AI_SEND_CODE', false) === true,
    'allowed_tools' => ['list_block_types', 'add_block_to_page'],
    'terms' => 'test-1',
    'master_key' => env('TEMPLITE_AI_MASTER_KEY'),
    'key_version' => (int) env('TEMPLITE_AI_KEY_VERSION', 1),
    'previous_key' => env('TEMPLITE_AI_PREVIOUS_KEY'),
];
