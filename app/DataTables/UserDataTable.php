<?php

namespace App\DataTables;

use App\Models\User;
use Yajra\DataTables\Facades\DataTables;

class UserDataTable {
    public function ajax() {
        $query = User::query()->withoutArchived()
            ->with([
                'roles',
                'manager' => fn ($manager) => $manager->withoutArchived()->select('id', 'name'),
            ]);

        if ( request()->filled('status') ) {
            $query->where('is_active', request('status') === 'active');
        }

        if ( request()->filled('role') ) {
            $query->role(request('role'));
        }

        if ( request()->filled('filter_search') ) {
            $search = request('filter_search');

            $query->where(function ( $query ) use ( $search ) {
                $query->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('username', 'like', "%{$search}%");
            });
        }

        return DataTables::eloquent($query)
            ->addColumn('crm_id', function ( User $user ) {
                return $user->crm_user_id ?? $user->external_crm_id ?? '-';
            })
            ->addColumn('manager_name', function ( User $user ) {
                return $user->manager?->name ?? '-';
            })
            ->addColumn('roles_list', function ( User $user ) {
                return $user->roles->pluck('name')
                    ->implode('، ') ? : '-';
            })
            ->addColumn('source_badge', function ( User $user ) {
                if ( $user->sync_source === 'crm' ) {
                    return '<span class="badge bg-info-subtle text-info">
                                CRM
                            </span>';
                }

                return '<span class="badge bg-secondary-subtle text-secondary">
                            داخلی
                        </span>';
            })
            ->addColumn('status_badge', function ( User $user ) {
                $activeSelected   = $user->is_active ? 'selected' : '';
                $inactiveSelected = !$user->is_active ? 'selected' : '';

                return '
            <select 
    class="form-select form-select-sm user-status status-pill ' . ($user->is_active ? 'active' : 'inactive') . '"
    data-user-id="' . $user->id . '"
        >
            <option value="1" ' . $activeSelected . '>
                فعال
            </option>

            <option value="0" ' . $inactiveSelected . '>
                غیرفعال
            </option>
        </select>
    ';
            })

            ->editColumn('synced_at', function ( User $user ) {
                return $user->synced_at ? $user->synced_at->format('Y-m-d H:i') : '-';
            })
            ->rawColumns([
                'source_badge',
                'status_badge',
            ])
            ->only([
                'id', 'crm_id', 'name', 'phone', 'email', 'username', 'manager_name',
                'roles_list', 'source_badge', 'status_badge', 'synced_at',
            ])
            ->toJson();
    }
}
