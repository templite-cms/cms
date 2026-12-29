<?php

namespace Templite\Cms\Http\Controllers\Api\Ai;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Templite\Cms\Http\Controllers\Api\Controller;
use Templite\Cms\Services\Ai\Changes\PageChanges;

final class AiChangesController extends Controller
{
    public function __invoke(Request $request, PageChanges $changes, int $id, ?string $decision = null): JsonResponse
    {
        $manager = $request->user();
        abort_unless($request->attributes->get('sanctum') && $request->hasSession()
            && $manager->is(auth('manager')->user()), 403);
        abort_unless($request->expectsJson() && ($decision === null || $request->isJson()), 415);
        abort_if($request->query->count(), 400);

        $version = null;
        $keepContacts = false;
        if ($decision !== null) {
            $input = $request->validate([
                'version' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
                'confirmed' => ['required', 'accepted'],
            ]);
            $extra = array_diff_key($request->json()->all(), $input);
            $keepContacts = $decision === 'apply' && $extra === ['keep_contacts' => true];
            abort_if($input['confirmed'] !== true || ($extra && ! $keepContacts), 422);
            $version = $input['version'];
        }

        return $this->success($changes->review($manager, $id, $decision, $version, $keepContacts))->header('Cache-Control', 'no-store');
    }
}
