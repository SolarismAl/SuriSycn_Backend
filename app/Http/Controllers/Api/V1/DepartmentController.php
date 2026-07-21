<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Department;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class DepartmentController extends BaseApiController
{
    public function index()
    {
        $departments = Cache::remember('departments_list', 3600, function () {
            return Department::all();
        });
        return $this->successResponse($departments, 'Departments retrieved successfully');
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
        ]);

        $department = Department::create($validated);
        Cache::forget('departments_list');
        return $this->successResponse($department, 'Department created successfully', 201);
    }
}
