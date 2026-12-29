<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Personnel\OrganizationManagement;
use App\Support\ArchivedUsers;
use App\Support\PageAccessCatalog;
use Illuminate\Http\Request;

class PersonnelOrganizationController extends Controller
{
    public function update(Request $request, User $user, OrganizationManagement $organization)
    {
        abort_unless(PageAccessCatalog::userCan($request->user(), 'page.roles'), 403);
        abort_if(ArchivedUsers::contains($user->id), 404);
        if ($request->input('manager_id') === 'unchanged' && ArchivedUsers::contains($user->manager_id)) {
            $request->merge(['manager_id' => $user->manager_id]);
        }
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'manager_id' => ['nullable', 'integer', 'exists:users,id'],
            'department' => ['nullable', 'string', 'max:100'],
            'position' => ['nullable', 'string', 'max:100'],
            'personnel_code' => ['nullable', 'string', 'max:100'],
            'branch' => ['nullable', 'string', 'max:100'],
            'organization_level' => ['nullable', \Illuminate\Validation\Rule::in(array_keys(\App\Services\Personnel\OrganizationHierarchy::LEVELS))],
            'organization_version' => ['required', 'string', 'size:64'],
            'show_in_organization_chart' => ['sometimes', 'required', 'boolean'],
        ]);
        $managerId = $request->integer('manager_id');
        abort_if(ArchivedUsers::contains($managerId) && $managerId !== (int) $user->manager_id, 404);
        $organization->update($user, $request->user(), $data);
        if ($request->expectsJson()) return response()->json(['ok'=>true,'message'=>'مشخصات سازمانی ذخیره شد.']);
        return to_route('admin.permissions.index', ['user_id' => $user->id])->with('success', 'مشخصات سازمانی ذخیره شد؛ مدیر مستقیم این فرد در INV مدیریت می‌شود.');
    }
}
