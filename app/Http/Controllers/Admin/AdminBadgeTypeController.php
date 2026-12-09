<?php

namespace App\Http\Controllers\Admin;

use App\Helpers\ResponseHelper;
use App\Http\Controllers\Controller;
use App\Models\Badge;
use App\Models\BadgeType;
use Illuminate\Http\Request;

class AdminBadgeTypeController extends Controller
{
    public function index()
    {
        $types = BadgeType::orderBy('id', 'desc')->get();
        return ResponseHelper::success($types);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'code' => 'required|string|unique:badge_types,code|max:50',
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
        ]);

        $badgeType = BadgeType::create($validated);
        return ResponseHelper::success($badgeType, 'Created successfully', 201);
    }

    public function update(Request $request, $id)
    {
        $badgeType = BadgeType::findOrFail($id);
        
        $validated = $request->validate([
            'code' => 'string|max:50|unique:badge_types,code,' . $badgeType->id,
            'name' => 'string|max:255',
            'description' => 'nullable|string',
        ]);

        $badgeType->update($validated);
        return ResponseHelper::success($badgeType);
    }

    public function destroy($id)
    {
        $badgeType = BadgeType::findOrFail($id);
        
        if (Badge::where('type', $badgeType->code)->exists()) {
            return ResponseHelper::error('Không thể xóa vì loại này đang được sử dụng.', 400);
        }

        $badgeType->delete();
        return ResponseHelper::success([], 'Xóa thành công');
    }
}