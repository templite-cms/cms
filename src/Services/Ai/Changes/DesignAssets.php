<?php

namespace Templite\Cms\Services\Ai\Changes;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Templite\Cms\Models\AiRun;
use Templite\Cms\Models\File;
use Templite\Cms\Models\Manager;
use Templite\Cms\Models\PageBlock;
use Templite\Cms\Services\Ai\Connections\ConnectionError;
use Templite\Cms\Services\Ai\Gateway\AssistantCatalog;
use Templite\Cms\Services\BlockRenderer;
use Throwable;

/** Only the local installation resolves an asset id into a URL. */
final class DesignAssets
{
    private const STOCK = [
        'summit' => 'Unsplash, снежная вершина над долиной, Юкон',
        'sunrise' => 'Pexels, панорама гор над облаками на рассвете',
        'mist' => 'Pexels, тёмные склоны в тумане',
    ];

    private const FONTS = [
        'manrope' => ['Manrope', '200 800'],
        'onest' => ['Onest', '100 900'],
        'pt-serif' => ['PT Serif', '400', '700'],
        'cormorant-garamond' => ['Cormorant Garamond', '300 700'],
    ];

    public static function file(string $file): string
    {
        if (! preg_match('/\A[a-z0-9-]+\.(?:jpg|woff2)\z/', $file)) {
            abort(404);
        }
        $path = dirname(__DIR__, 4).'/resources/design/'.$file;
        abort_unless(is_file($path), 404);

        return $path;
    }

    /** The model sees only the palette, family names and order. No source, settings or paths. */
    public function context(int $pageId): array
    {
        $items = PageBlock::where('page_id', $pageId)->with('block')->orderBy('order')->orderBy('id')->limit(6)->get();
        $palette = $fonts = $blocks = [];
        foreach ($items as $item) {
            $blocks[] = ['id' => $item->id, 'name' => $item->block->name];
            $path = app(BlockRenderer::class)->resolveBlockPath($item->block);
            if (! $path) {
                continue;
            }
            $file = $path.(is_file($path.'/style.scss') ? '/style.scss' : '/style.css');
            if (! is_file($file) || is_link($file)) {
                continue;
            }
            $css = file_get_contents($file, false, null, 0, 24576);
            preg_match_all('/#[a-f0-9]{6}\b/i', $css, $colors);
            preg_match_all('/font-family\s*:\s*["\x27]?([a-z][a-z -]{1,34})/i', $css, $families);
            $palette = array_merge($palette, $colors[0]);
            $fonts = array_merge($fonts, $families[1]);
        }

        return ['neighbours' => $blocks, 'palette' => array_slice(array_values(array_unique($palette)), 0, 6),
            'fonts' => array_slice(array_values(array_unique($fonts)), 0, 4), 'photos' => self::STOCK];
    }

    public function search(AiRun $run, array $args): array
    {
        $provider = $args['provider'];
        $key = config('templite-ai.photos.'.$provider);
        if (! $key) {
            return ['available' => false, 'local' => self::STOCK];
        }
        $unsplash = $provider === 'unsplash';
        try {
            $response = Http::acceptJson()->withoutRedirecting()->connectTimeout(2)->timeout(5)
                ->withHeaders(['Authorization' => $unsplash ? 'Client-ID '.$key : $key])
                ->get($unsplash ? 'https://api.unsplash.com/search/photos' : 'https://api.pexels.com/v1/search', [
                    'query' => $args['query'], 'per_page' => 5, 'orientation' => 'landscape',
                ])->throw();
            $found = [];
            foreach ($response->json($unsplash ? 'results' : 'photos', []) as $row) {
                $id = (string) $row['id'];
                $url = $unsplash ? $row['urls']['regular'] : $row['src']['large2x'];
                $host = $unsplash ? 'images.unsplash.com' : 'images.pexels.com';
                if (! preg_match('/\A[a-zA-Z0-9_-]{1,48}\z/', $id) || ! str_starts_with($url, 'https://'.$host.'/')
                    || ! preg_match('~\Ahttps://[a-zA-Z0-9_./?%=&+-]+\z~', $url)) {
                    continue;
                }
                $token = $provider.':'.$id;
                $asset = ['url' => $url, 'author' => $unsplash ? $row['user']['name'] : $row['photographer'],
                    'link' => $unsplash ? 'https://unsplash.com/@'.rawurlencode($row['user']['username']).'?utm_source=templite&utm_medium=referral'
                        : 'https://www.pexels.com/photo/'.$id.'/'];
                if ($unsplash) {
                    $asset['download'] = $row['links']['download_location'];
                    if (! preg_match('~\Ahttps://api\.unsplash\.com/photos/'.preg_quote($id, '~').'/download(?:\?[a-zA-Z0-9_=%&.-]+)?\z~', $asset['download'])) {
                        continue;
                    }
                }
                Cache::put("design:{$run->id}:$token", $asset, 600);
                $found[] = ['photo' => $token, 'description' => mb_substr($row['alt_description'] ?? $row['alt'] ?? '', 0, 100)];
            }

            return ['available' => true, 'photos' => $found];
        } catch (Throwable) {
            return ['available' => false, 'local' => self::STOCK];
        }
    }

    public function photo(Manager $manager, AiRun $run, string $key): array
    {
        if (isset(self::STOCK[$key])) {
            return ['url' => '/cms-design/'.$key.'.jpg/content'];
        }
        if (! $manager->hasPermission('media.view') || (! str_starts_with($key, 'media:')
            && ! in_array(AssistantCatalog::PHOTOS, $run->context['tools'] ?? [], true))) {
            throw new ConnectionError('ACCESS_DENIED');
        }
        if (preg_match('/\Amedia:([1-9]\d*)\z/', $key, $matches)) {
            $file = File::approved()->where('type', 'image')->whereIn('mime', ['image/jpeg', 'image/png', 'image/webp', 'image/avif'])->find($matches[1]);
            if (! $file || $file->disk !== 'public' || ! preg_match('~\A/storage/[\pL\pN/_.%-]+\z~u', $path = parse_url($file->url, PHP_URL_PATH))
                || str_contains(rawurldecode($path), '..')) {
                throw new ConnectionError('CODE_INVALID');
            }

            return ['url' => $path];
        }
        $asset = Cache::get("design:{$run->id}:$key") ?? throw new ConnectionError('CODE_INVALID');
        if (isset($asset['download'])) {
            Http::withoutRedirecting()->timeout(4)->withToken(config('templite-ai.photos.unsplash'), 'Client-ID')
                ->get($asset['download'])->throw();
            unset($asset['download']);
        }

        return $asset;
    }

    /** Some models leave the label in the tag and put an unused value into fields. Keep visible copy editable. */
    private function editableCopy(string $html, array $fields): array
    {
        $used = array_filter($fields, static fn ($key) => str_contains($html, '{{'.$key.'}}'), ARRAY_FILTER_USE_KEY);
        $html = preg_replace_callback('~(<(h[1-6]|a|button|p|span|small|strong|em)\b[^>]*>)([^<{}]+)(</\2>)~iu',
            static function (array $match) use (&$used, $fields) {
                $text = html_entity_decode(trim($match[3]), ENT_QUOTES | ENT_HTML5);
                if (! preg_match('/\p{L}/u', $text) || mb_strlen($text) > 1500 || count($used) >= 16) {
                    return $match[0];
                }
                $key = array_search($text, $fields, true);
                if ($key === false) {
                    $base = match (strtolower($match[2])) {
                        'h1', 'h2', 'h3', 'h4', 'h5', 'h6' => 'title',
                        'a', 'button' => 'button_text',
                        default => 'text',
                    };
                    $key = $base;
                    for ($n = 2; isset($used[$key]); $n++) {
                        $key = $base.'_'.$n;
                    }
                }
                $used[$key] = $text;

                return $match[1].str_replace(trim($match[3]), '{{'.$key.'}}', $match[3]).$match[4];
            }, $html);

        return [$html, $used];
    }

    public function decorate(Manager $manager, AiRun $run, array $args, string $template): array
    {
        [$template, $fields] = $this->editableCopy($template, $args['fields']);
        $font = $args['font'] ?? 'manrope';
        $css = '';
        foreach (array_unique([$font, 'manrope']) as $family) {
            [$name] = self::FONTS[$family];
            foreach (array_slice(self::FONTS[$family], 1) as $weight) {
                $label = str_contains($weight, ' ') ? 'wght' : $weight;
                foreach (['latin' => 'U+0000-024F,U+2000-206F', 'cyrillic' => 'U+0400-052F,U+20BD,U+2116'] as $subset => $range) {
                    $file = "$family-$subset-$label-normal.woff2";
                    $css .= "@font-face{font-family:'$name';font-style:normal;font-weight:$weight;font-display:swap;src:url('/cms-design/$file/content') format('woff2');unicode-range:$range}\n";
                }
            }
        }
        $image = '';
        $credit = '';
        if (isset($args['photo'])) {
            $photo = $this->photo($manager, $run, $args['photo']);
            $image = '<img class="design-photo" src="'.e($photo['url']).'" alt="" referrerpolicy="no-referrer">';
            if (isset($photo['author'])) {
                $site = str_starts_with($args['photo'], 'unsplash:') ? 'Unsplash' : 'Pexels';
                $credit = '<small><a href="'.e($photo['link']).'" rel="noopener noreferrer">'.e(str_replace(['{', '}', '@'], '', $photo['author'])).' / '.$site.'</a></small>';
            }
        }
        $title = self::FONTS[$font][0];
        $base = "font-family:Manrope,sans-serif;--display:'$title';";
        $defaults = 'h1,h2,h3{font-family:var(--display)} .design-photo{width:100%;height:100%;object-fit:cover;display:block}';

        return [
            'name' => $args['name'], 'template' => str_replace('{{photo}}', $image, $template).$credit,
            'photo' => $args['photo'] ?? null, 'fonts' => $css, 'base' => $base, 'style' => $defaults."\n".$args['style'], 'fields' => $fields,
        ];
    }
}
