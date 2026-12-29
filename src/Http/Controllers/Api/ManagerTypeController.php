<?php

namespace Templite\Cms\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Templite\Cms\Dashboard\DashboardWidgetRegistry;
use Templite\Cms\Http\Resources\ManagerTypeResource;
use Templite\Cms\Models\ManagerType;

class ManagerTypeController extends Controller
{
    /** @OA\Get(path="/manager-types", summary="Список типов менеджеров", tags={"Manager Types"}, security={{"bearerAuth":{}}}, @OA\Response(response=200, description="Список")) */
    public function index(): JsonResponse
    {
        return $this->success(ManagerTypeResource::collection(ManagerType::withCount('managers')->get()));
    }

    /** @OA\Post(path="/manager-types", summary="Создать тип менеджера", tags={"Manager Types"}, security={{"bearerAuth":{}}}, @OA\RequestBody(required=true, @OA\JsonContent(required={"name","slug"}, @OA\Property(property="name", type="string"), @OA\Property(property="slug", type="string"), @OA\Property(property="permissions", type="array", @OA\Items(type="string")))), @OA\Response(response=201, description="Создано")) */
    public function store(Request $request): JsonResponse
    {
        $allowedPermissions = ManagerType::assignablePermissions();

        $data = $request->validate([
            'name' => 'required|string|max:255', 'slug' => 'required|string|max:255|unique:manager_types',
            'permissions' => 'nullable|array|list',
            'permissions.*' => ['string', Rule::in($allowedPermissions)],
        ] + $this->dashboardRules());

        if ($request->user()->getExceedingPermissions($data['permissions'] ?? [])) {
            return $this->error('Нельзя назначить права, которых у вас нет.', 403);
        }

        if (array_key_exists('dashboard', $data)) {
            $data['dashboard'] = $this->normalizeDashboard($data['dashboard']);
        }

        $type = ManagerType::create($data);

        $this->logAction('create', 'manager_type', $type->id, ['name' => $type->name, 'slug' => $type->slug]);

        return $this->success(new ManagerTypeResource($type), 'Тип менеджера создан.', 201);
    }

    /** @OA\Get(path="/manager-types/{id}", summary="Получить тип менеджера", tags={"Manager Types"}, security={{"bearerAuth":{}}}, @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")), @OA\Response(response=200, description="Данные")) */
    public function show(int $id): JsonResponse
    {
        return $this->success(new ManagerTypeResource(ManagerType::withCount('managers')->findOrFail($id)));
    }

    /** @OA\Put(path="/manager-types/{id}", summary="Обновить тип менеджера", tags={"Manager Types"}, security={{"bearerAuth":{}}}, @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")), @OA\Response(response=200, description="Обновлено")) */
    public function update(Request $request, int $id): JsonResponse
    {
        $type = ManagerType::findOrFail($id);
        if (auth()->user()->getExceedingPermissions($type->permissions ?? [])) {
            return $this->error('Недостаточно прав для изменения этого типа.', 403);
        }
        $allowedPermissions = [...ManagerType::assignablePermissions(), ...($type->permissions ?? [])];

        $data = $request->validate([
            'name' => 'sometimes|string|max:255', 'slug' => 'sometimes|string|max:255|unique:manager_types,slug,' . $id,
            'permissions' => 'nullable|array|list',
            'permissions.*' => ['string', Rule::in($allowedPermissions)],
        ] + $this->dashboardRules());

        if ($request->user()->getExceedingPermissions($data['permissions'] ?? [])) {
            return $this->error('Нельзя назначить права, которых у вас нет.', 403);
        }

        if (array_key_exists('dashboard', $data)) {
            $data['dashboard'] = $this->normalizeDashboard($data['dashboard']);
        }

        $actor = $request->user();
        if ($actor->type_id === $type->id && !$actor->use_personal_permissions && $actor->isAdmin()
            && array_key_exists('permissions', $data) && !in_array('*', $data['permissions'] ?? [], true)) {
            return $this->error('Нельзя отключить свой полный доступ через тип менеджера.', 403);
        }

        $type->update($data);

        $this->logAction('update', 'manager_type', $type->id, ['name' => $type->name]);

        return $this->success(new ManagerTypeResource($type->fresh()));
    }

    /** Правила раскладки дашборда: только известные виджеты, без повторов */
    private function dashboardRules(): array
    {
        $slugs = array_keys(app(DashboardWidgetRegistry::class)->all());

        return [
            'dashboard' => 'nullable|array',
            'dashboard.*.slug' => ['required', 'string', 'distinct', Rule::in($slugs)],
            'dashboard.*.width' => 'required|integer|in:50,100',
        ];
    }

    /** Пустая раскладка — это «по умолчанию» (null), а не []; width — всегда int */
    private function normalizeDashboard(?array $dashboard): ?array
    {
        if (empty($dashboard)) {
            return null;
        }

        return array_map(fn (array $item) => [
            'slug' => $item['slug'],
            'width' => (int) $item['width'],
        ], $dashboard);
    }

    /** @OA\Delete(path="/manager-types/{id}", summary="Удалить тип менеджера", tags={"Manager Types"}, security={{"bearerAuth":{}}}, @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")), @OA\Response(response=200, description="Удалено")) */
    public function destroy(int $id): JsonResponse
    {
        $type = ManagerType::findOrFail($id);
        if (auth()->user()->getExceedingPermissions($type->permissions ?? [])) {
            return $this->error('Недостаточно прав для изменения этого типа.', 403);
        }
        if ($type->managers()->exists()) {
            return $this->error('Сначала назначьте менеджерам другой тип.', 422);
        }

        $name = $type->name;
        $type->delete();

        $this->logAction('delete', 'manager_type', $id, ['name' => $name]);

        return $this->success(null, 'Тип менеджера удалён.');
    }
}
