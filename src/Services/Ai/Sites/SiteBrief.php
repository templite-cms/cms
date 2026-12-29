<?php

namespace Templite\Cms\Services\Ai\Sites;

use Templite\Cms\Services\Ai\Connections\ConnectionError;
use Templite\Cms\Services\Ai\Gateway\GatewayContext;
use Templite\Cms\Services\Ai\Gateway\StrictJson;

/** These two requests have no tools. The only output they can supply is plain copy. */
final class SiteBrief
{
    public static function requested(string $message): bool
    {
        $build = '(?:спланир|согласу|собер|созда|сдела|разработа|подготов|постро|сгенерир|нужен|хочу|build|create|plan)';
        $pages = '(?:[2-9]|\d{2,3}|две|три|четыре|пять|шесть|семь|восемь|девять|десять|несколько)\s+страниц';
        $site = '(?:\bсайт\b|(?:карт[уы]|структур[уы]|план)\s+(?:нового\s+)?сайта\b|многостранич|website|multi.page site)';

        return (bool) preg_match("~$build.{0,75}$pages|$build\w*\s+(?:(?!на\s|для\s|в\s)[\w-]+\s+){0,4}$site|$site\s+(?:нужен|хочу|построить|создать|разработать|собрать|сделать)\b~isu", $message);
    }

    public static function firstStop(string $message, int $count): int
    {
        if (preg_match('~(?:остановись|прервись|сделай паузу)\s+после\s+(\d+|первой|второй|третьей|четв[её]ртой|пятой|шестой|седьмой|восьмой)\b~iu', $message, $match)) {
            $number = str_replace('ё', 'е', mb_strtolower($match[1]));
            $index = array_search($number, ['первой', 'второй', 'третьей', 'четвертой', 'пятой', 'шестой', 'седьмой', 'восьмой'], true);

            return min($count, max(1, $index === false ? (int) $number : $index + 1));
        }

        return $count;
    }

    public static function outline(string $message): string
    {
        return <<<'PROMPT'
            Подготовь только карту нового сайта для согласования в Templite CMS. Ничего не выполняй.
            Ответ строго один JSON без Markdown. Схема {"brand":"Название","footer":"Короткая подпись","pages":[{"url":"/","title":"Главная","brief":"Смысл страницы"}]}.
            От 2 до 8 разных страниц. Точно соблюдай число, порядок и пути из задания. Путь / или /slug латиницей. title — короткий пункт общего меню. В brief включай необходимые факты дословно, только факты и тему, без указаний про дизайн и навигацию. В том числе ВСЕ позиции меню с ценами для страницы меню, часы работы для страницы визита. Не придумывай факты.
            Только при явном запросе новых фото добавь в нужные элементы pages строковые поля photo (предметная фотография без людей и текста, до 200 символов) и alt. Не включай пустые поля. Не добавляй других ключей.
            Задание пользователя
            PROMPT
            ."\n".$message;
    }

    public static function page(array $plan, int $index): string
    {
        $page = $plan['pages'][$index];
        $data = ['brand' => $plan['brand'], 'url' => $page['url'], 'title' => $page['title'], 'brief' => $page['brief']];

        return <<<'PROMPT'
            Напиши готовый текст только одной страницы сайта для Templite CMS. Карта уже согласована. Ничего не выполняй.
            Верни только JSON без Markdown и кода. Схема {"heading":"Заголовок","lead":"Вступление в 1–2 предложения","details":["Первый факт","Второй факт"]}.
            Заголовок до 60 символов. lead — одна короткая фраза. details — массив из 1–6 коротких строк полезной информации для посетителя, до 350 символов в сумме. В меню каждый элемент details содержит название и цену с ₽ в одной строке, без пояснений. Не пиши о разметке, ссылках или страницах. На странице визита дословно сохрани часы. Учитывай только переданные факты. Не выдумывай адресов, цен и контактов. Не описывай работу CMS или фото.
            Данные одной страницы
            PROMPT
            ."\n".json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function plan(string $raw): array
    {
        $data = self::decode($raw);
        $plan = self::strings($data, ['brand' => 80, 'footer' => 180], ['pages']);
        if (! is_array($data['pages'] ?? null) || ! array_is_list($data['pages']) || count($data['pages']) < 2 || count($data['pages']) > 8) {
            throw new ConnectionError('INVALID_MODEL_RESPONSE');
        }
        $pages = [];
        foreach ($data['pages'] as $entry) {
            $fields = ['url' => 80, 'title' => 60, 'brief' => 650];
            if (isset($entry->photo) || isset($entry->alt)) {
                $fields += ['photo' => 400, 'alt' => 180];
            }
            $page = self::strings((array) $entry, $fields);
            $url = $page['url'];
            if (! preg_match('~\A/(?:[a-z0-9]+(?:-[a-z0-9]+)*)?\z~D', $url)
                || in_array($url, ['/api', '/cms', '/storage', '/admin', '/build', '/login', '/up', '/'.trim(config('cms.admin_url', 'cms'), '/')], true)
                || isset($pages[$url])) {
                throw new ConnectionError('INVALID_MODEL_RESPONSE');
            }
            $pages[$url] = $page;
        }

        return $plan + ['pages' => array_values($pages)];
    }

    public static function copy(string $raw): array
    {
        $data = self::decode($raw);
        if (is_array($data['details'] ?? null)) {
            if (! array_is_list($data['details']) || count($data['details']) > 12 || array_filter($data['details'], fn ($line) => ! is_string($line))) {
                throw new ConnectionError('INVALID_MODEL_RESPONSE');
            }
            $data['details'] = implode("\n", $data['details']);
        }

        return self::strings($data, ['heading' => 140, 'lead' => 450, 'details' => 1200]);
    }

    private static function decode(string $raw): array
    {
        $raw = preg_replace('/\A\x60{3}(?:json)?\s*(.*?)\s*\x60{3}\z/is', '$1', trim($raw));
        $object = StrictJson::object($raw, 6) ?? throw new ConnectionError('INVALID_MODEL_RESPONSE');
        app(GatewayContext::class)->check($object, output: true);

        return (array) $object;
    }

    private static function strings(array $data, array $fields, array $other = []): array
    {
        if (array_diff(array_keys($data), array_keys($fields), $other)) {
            throw new ConnectionError('INVALID_MODEL_RESPONSE');
        }
        $result = [];
        foreach ($fields as $key => $limit) {
            $value = $data[$key] ?? null;
            if (! is_string($value) || trim($value) === '' || mb_strlen($value) > $limit
                || preg_match('/[<>\x00-\x08\x0b\x0c\x0e-\x1f]/u', $value)) {
                throw new ConnectionError('INVALID_MODEL_RESPONSE');
            }
            $result[$key] = trim($value);
        }

        return $result;
    }
}
