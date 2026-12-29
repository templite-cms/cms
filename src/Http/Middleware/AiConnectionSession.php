<?php

namespace Templite\Cms\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Templite\Cms\Services\Ai\Connections\AiBrowser;

final class AiConnectionSession
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->expectsJson() && ($request->isMethod('GET') || $request->isJson()), 415);
        abort_if($request->query->count(), 400);
        if ($request->routeIs('cms.api.ai.connections.*')) {
            $fields = match ($request->route()->getName()) {
                'cms.api.ai.connections.start' => ['mode', 'name', 'email', 'limit_mu', 'terms_version', 'accepted', 'request_id'],
                'cms.api.ai.connections.verify' => [
                    'code', 'challenge_id', 'request_id', 'registration_version',
                    'terms_accepted', 'personal_data_accepted', 'advertising_accepted',
                ],
                default => [],
            };
            abort_if(array_diff(array_keys($request->json()->all()), $fields), 422);
        }
        app(AiBrowser::class)->check($request->user());
        if ($request->routeIs('cms.api.ai.connections.access', 'cms.api.ai.connections.grant', 'cms.api.ai.connections.remove')
            && ! $request->user()->hasPermission('ai.connections.manage')) {
            abort(403);
        }
        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
