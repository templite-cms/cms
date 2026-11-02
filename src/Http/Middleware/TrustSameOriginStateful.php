<?php

namespace Templite\Cms\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Запросы админки с того же сайта — stateful для Sanctum.
 *
 * Sanctum поднимает сессию, только если хост из Origin/Referer (вместе с портом)
 * есть в sanctum.stateful. Список строится из APP_URL, а он часто не совпадает
 * с тем, как реально открыт сайт: другой порт (Docker на :9090), прокси, IP.
 * Тогда сессии нет, и вход в админку падает «Session store not set on request».
 *
 * Если Origin/Referer указывает на тот же хост и порт, что и сам запрос,
 * этот хост добавляется в stateful-список на время запроса. CSRF-проверка
 * Sanctum при этом остаётся — чужие сайты так не пройдут.
 */
class TrustSameOriginStateful
{
    public function handle(Request $request, Closure $next): Response
    {
        $source = $request->headers->get('origin') ?: $request->headers->get('referer');

        if ($source) {
            $parts = parse_url($source);
            $sourceHost = ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
            $requestHost = $request->getHttpHost();

            if ($sourceHost !== '' && strcasecmp($sourceHost, $requestHost) === 0) {
                $stateful = config('sanctum.stateful', []);
                if (!in_array($requestHost, $stateful, true)) {
                    $stateful[] = $requestHost;
                    config(['sanctum.stateful' => $stateful]);
                }
            }
        }

        return $next($request);
    }
}
