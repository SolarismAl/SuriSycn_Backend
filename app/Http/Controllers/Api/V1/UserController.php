<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;

class UserController extends BaseApiController
{
    public function index(Request $request)
    {
        $currentUser = $request->user();
        $isPrivileged = $currentUser && ($currentUser->isAdmin() || $currentUser->isManager() || $currentUser->isStaff());

        $users = Cache::remember('users_list', 3600, function () {
            return User::select('id', 'first_name', 'last_name', 'email', 'role', 'department_id', 'created_at')
                ->orderBy('created_at', 'desc')
                ->get();
        });

        if (! $isPrivileged) {
            // Restrict non-privileged users to minimal directory info needed for tagging/assignments
            $users = $users->map(fn ($user) => $user->only('id', 'first_name', 'last_name', 'department_id'));
        }

        return $this->successResponse($users, 'Users retrieved successfully');
    }

    public function updateRole(Request $request, string $id)
    {
        $validated = $request->validate([
            'role' => ['required', 'string', Rule::in(array_column(Role::cases(), 'value'))],
        ]);

        $user = User::findOrFail($id);

        // Prevent demoting yourself
        if ($user->id === $request->user()->id) {
            return $this->errorResponse('You cannot change your own role.', 403);
        }

        $user->role = $validated['role'];
        $user->save();

        Cache::forget('users_list');

        return $this->successResponse(
            $user->only('id', 'first_name', 'last_name', 'email', 'role'),
            'User role updated successfully'
        );
    }
}
