<?php

namespace Templite\Cms\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Templite\Cms\Models\Page;
use Illuminate\Support\Facades\DB;
use Templite\Cms\Services\CacheManager;
use Templite\Cms\Services\PageAttributeValues;

class PageAttributeValueController extends Controller
{
    /** @OA\Get(path="/pages/{id}/attributes", summary="Значения атрибутов страницы", tags={"Page Type Attributes"}, security={{"bearerAuth":{}}}, @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")), @OA\Response(response=200, description="Значения")) */
    public function index(int $id): JsonResponse
    {
        $page = Page::with('attributeValues.attribute')->findOrFail($id);
        return $this->success(app(PageAttributeValues::class)->read($page, byKey: true));
    }

    /** @OA\Put(path="/pages/{id}/attributes", summary="Сохранить значения атрибутов", tags={"Page Type Attributes"}, security={{"bearerAuth":{}}}, @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")), @OA\RequestBody(required=true, @OA\JsonContent(@OA\Property(property="values", type="object"))), @OA\Response(response=200, description="Сохранено")) */
    public function update(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['values' => 'present|array']);
        $page = DB::transaction(function () use ($id, $data) {
            $page = Page::lockForUpdate()->findOrFail($id);
            app(PageAttributeValues::class)->save($page, $data['values'], 'values');
            return $page;
        });
        app(CacheManager::class)->invalidatePage($page);

        return $this->success(null, 'Значения атрибутов сохранены.');
    }
}
