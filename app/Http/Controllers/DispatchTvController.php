<?php

namespace App\Http\Controllers;

use App\Helpers\ResponseHelper;
use App\Models\DispatchSession;
use App\Models\DispatchTvScreen;
use App\Services\Dispatch\DispatchTvService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

class DispatchTvController extends Controller
{
    public function __construct(
        private DispatchTvService $tvService,
    ) {}

    public function index(int $id): JsonResponse
    {
        $session = DispatchSession::with('tvScreens')->findOrFail($id);

        $screens = $session->tvScreens->map(fn (DispatchTvScreen $tv) => [
            'id' => $tv->id,
            'screen_no' => $tv->screen_no,
            'slug' => $tv->slug,
            'public_url' => $tv->public_url,
            'display_mode' => $tv->display_mode,
            'category_tournament_id' => $tv->category_tournament_id,
        ])->values();

        return ResponseHelper::success($screens);
    }

    public function store(Request $request, int $id): JsonResponse
    {
        $session = DispatchSession::findOrFail($id);

        try {
            $screen = $this->tvService->addScreen($session, $request->user());
        } catch (RuntimeException $e) {
            return ResponseHelper::error('Bạn không có quyền thêm màn hình TV.', 403);
        }

        return ResponseHelper::success([
            'id' => $screen->id,
            'screen_no' => $screen->screen_no,
            'slug' => $screen->slug,
            'public_url' => $screen->public_url,
            'display_mode' => $screen->display_mode,
            'category_tournament_id' => $screen->category_tournament_id,
        ], 'Đã thêm màn hình TV', 201);
    }

    public function update(Request $request, int $screenId): JsonResponse
    {
        $screen = DispatchTvScreen::with('session')->findOrFail($screenId);

        $validated = $request->validate([
            'display_mode' => ['sometimes', 'string', Rule::in(DispatchTvScreen::ALLOWED_MODES)],
            'category_tournament_id' => 'nullable|integer|exists:tournaments,id',
        ]);

        try {
            $updated = $this->tvService->updateScreen($screen, $validated, $request->user());
        } catch (RuntimeException $e) {
            return ResponseHelper::error('Bạn không có quyền cấu hình màn hình TV.', 403);
        }

        return ResponseHelper::success([
            'id' => $updated->id,
            'screen_no' => $updated->screen_no,
            'slug' => $updated->slug,
            'public_url' => $updated->public_url,
            'display_mode' => $updated->display_mode,
            'category_tournament_id' => $updated->category_tournament_id,
        ], 'Cập nhật màn hình TV thành công');
    }

    public function destroy(Request $request, int $screenId): JsonResponse
    {
        $screen = DispatchTvScreen::with('session')->findOrFail($screenId);

        try {
            $this->tvService->deleteScreen($screen, $request->user());
        } catch (RuntimeException $e) {
            return ResponseHelper::error('Bạn không có quyền xóa màn hình TV.', 403);
        }

        return ResponseHelper::success(null, 'Đã xóa màn hình TV');
    }

    /**
     * Public API (không cần đăng nhập): GET /api/public/tv/{slug}
     */
    public function publicShow(string $slug): JsonResponse
    {
        return ResponseHelper::success($this->tvService->getPublicTvPayload($slug));
    }
}
