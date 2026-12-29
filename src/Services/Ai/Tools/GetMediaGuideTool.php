<?php

namespace Templite\Cms\Services\Ai\Tools;

/**
 * Работа с медиабиблиотекой: файлы в полях, вложения, генерация картинок.
 */
class GetMediaGuideTool extends GuideTool
{
    public function name(): string
    {
        return 'get_media_guide';
    }

    protected function guide(): array
    {
        return [
            'field_values' => "В полях типа img и file значение — это ID файла из list_media (число), а не имя и не путь. Перед подстановкой посмотри библиотеку через list_media, не выдумывай id.",
            'attachments' => 'Если пользователь приложил файл к сообщению, его идентификатор указан строкой вида [Вложение: имя, file_id=42, mime, размер] — используй этот file_id.',
            'output' => 'Изображения в разметке выводи компонентом <x-cms::image :file="$fields[\'image\']" />: он сам собирает picture с webp-фолбэком.',
            'upload' => 'Файл по прямой ссылке добавляется в библиотеку через upload_media_from_url. Папки заводит create_media_folder.',
            'mcp_upload' => 'Если в MCP доступен upload_media_file, передай filename локального изображения или видео без пути из TEMPLITE_UPLOAD_DIR прокси. Файл появится в публичной медиатеке. В поле img или file подставь возвращённый file_id.',
            'generation' => [
                'cost' => 'В чате Templite AI generate_image предлагает одну картинку. Запуск оплачивается после подтверждения оценки. Через MCP эта команда недоступна.',
                'reuse_first' => 'Сначала посмотри, нет ли подходящей картинки в библиотеке через list_media.',
                'review' => 'После генерации пользователь принимает превью или отклоняет его. Только принятая картинка попадает в медиатеку.',
            ],
        ];
    }
}
