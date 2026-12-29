<?php

namespace Templite\Cms\Http\Controllers\Admin;

use Illuminate\Routing\Controller;
use Templite\Cms\Dashboard\DashboardWidgetRegistry;
use Templite\Cms\Http\CmsResponse;
use Templite\Cms\Models\Manager;
use Templite\Cms\Models\ManagerType;
use Templite\Cms\Services\ModuleRegistry;

class ManagerController extends Controller
{
    /**
     * Единая страница менеджеров: типы + менеджеры.
     * Экран: Managers/Index
     */
    public function index(ModuleRegistry $modules)
    {
        $actor = auth('manager')->user();
        $viewManagers = $actor->hasPermission('managers.view');
        $viewTypes = $actor->hasPermission('manager_types.view');
        abort_unless($viewManagers || $viewTypes, 403);

        $types = ManagerType::orderBy('name');
        if (!$viewTypes) {
            $types->select(['id', 'name', 'permissions']);
        } else {
            $types->withCount('managers');
        }

        return CmsResponse::page('packages/templite/cms/resources/js/entries/managers-index.js', [
            'currentManagerId' => $actor->id,
            'grants' => $actor->getPermissions(),
            'isAdmin' => $actor->isAdmin(),
            'currentIp' => request()->ip(),
            'defaultAvatarUrl' => Manager::DEFAULT_AVATAR_URL,
            'managers' => $viewManagers ? Manager::with(['managerType:id,name', 'avatar'])
                ->orderBy('name')->get(['id', 'name', 'login', 'email', 'avatar_id', 'type_id', 'is_active', 'use_personal_permissions']) : [],
            'managerTypes' => $viewTypes || $actor->hasPermission('managers.create') || $actor->hasPermission('managers.edit')
                ? $types->get() : [],
            'allPermissions' => $modules->getPermissions(),
            'dashboardWidgets' => app(DashboardWidgetRegistry::class)->catalog(),
        ], ['title' => 'Менеджеры']);
    }
}
