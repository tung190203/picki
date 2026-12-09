<?php

namespace App\Http\Controllers\Admin;

use App\Helpers\ResponseHelper;
use App\Http\Controllers\Controller;
use App\Models\Badge;
use App\Services\BadgeService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\DB;

class AdminBadgeController extends Controller
{
    public function index(Request $request)
    {
        $badges = Badge::query()
            ->when($request->search, function ($q) use ($request) {
                $q->where(function ($subQ) use ($request) {
                    $subQ->where('name', 'like', '%' . $request->search . '%')
                         ->orWhere('code', 'like', '%' . $request->search . '%');
                });
            })
            ->when($request->type, fn($q) => $q->where('type', $request->type))
            ->orderBy('created_at', 'desc')
            ->orderBy('priority', 'desc')
            ->paginate($request->per_page ?? 15);

        return ResponseHelper::success($badges->items(), 'Success', 200, [
            'current_page' => $badges->currentPage(),
            'last_page' => $badges->lastPage(),
            'total' => $badges->total(),
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'code' => 'required|string|unique:badges,code',
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'icon' => 'nullable|image|max:2048',
            'icon_url' => 'nullable|string',
            'type' => 'required|string|max:50',
            'priority' => 'integer',
            'is_active' => 'boolean',
        ]);

        if ($request->hasFile('icon')) {
            $path = $request->file('icon')->store('badges', 'public');
            $validated['icon_url'] = '/storage/' . $path;
        }

        $badge = Badge::create($validated);

        return ResponseHelper::success($badge, 'Created successfully', 201);
    }

    public function show(Badge $badge)
    {
        return ResponseHelper::success($badge);
    }

    public function update(Request $request, Badge $badge)
    {
        $validated = $request->validate([
            'code' => ['string', Rule::unique('badges', 'code')->ignore($badge->id)],
            'name' => 'string|max:255',
            'description' => 'nullable|string',
            'icon' => 'nullable|image|max:2048',
            'icon_url' => 'nullable|string',
            'type' => 'string|max:50',
            'priority' => 'integer',
            'is_active' => 'boolean',
        ]);

        if ($request->hasFile('icon')) {
            $path = $request->file('icon')->store('badges', 'public');
            $validated['icon_url'] = '/storage/' . $path;
        }

        $badge->update($validated);

        return ResponseHelper::success($badge);
    }

    public function destroy(Badge $badge)
    {
        $usersCount = DB::table('user_badges')->where('badge_id', $badge->id)->count();

        if ($usersCount > 0) {
            return ResponseHelper::error(
                "Không thể xoá! Đang có {$usersCount} người dùng sở hữu huy hiệu này.",
                400
            );
        }

        $badge->delete();
        return ResponseHelper::success([], 'Badge deleted successfully');
    }

    public function assignToUser(Request $request, int $userId)
    {
        $request->validate(['code' => 'required|string|exists:badges,code']);
        $badgeService = app(BadgeService::class);
        $userBadge = $badgeService->awardBadge($userId, $request->code, auth()->id());
        
        return ResponseHelper::success($userBadge, 'Assigned successfully');
    }

    public function revokeFromUser(int $userId, string $code)
    {
        $badgeService = app(BadgeService::class);
        $badgeService->revokeBadge($userId, $code);
        
        return ResponseHelper::success([], 'Revoked successfully');
    }
}