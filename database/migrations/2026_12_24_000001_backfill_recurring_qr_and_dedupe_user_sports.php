<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Backfill qr_code_url & poster cho các kèo con bị thiếu trong chuỗi lặp lại
        $seriesWithMedia = DB::table('mini_tournaments')
            ->whereNotNull('recurrence_series_id')
            ->where(function ($q) {
                $q->where(function ($sub) {
                    $sub->whereNotNull('qr_code_url')->where('qr_code_url', '!=', '');
                })->orWhere(function ($sub) {
                    $sub->whereNotNull('poster')->where('poster', '!=', '');
                });
            })
            ->orderBy('id')
            ->get(['recurrence_series_id', 'qr_code_url', 'poster'])
            ->groupBy('recurrence_series_id');

        foreach ($seriesWithMedia as $seriesId => $rows) {
            $qrUrl = $rows->first(fn ($r) => !empty($r->qr_code_url))?->qr_code_url;
            $poster = $rows->first(fn ($r) => !empty($r->poster))?->poster;

            if ($qrUrl) {
                DB::table('mini_tournaments')
                    ->where('recurrence_series_id', $seriesId)
                    ->where(function ($q) {
                        $q->whereNull('qr_code_url')->orWhere('qr_code_url', '');
                    })
                    ->update(['qr_code_url' => $qrUrl]);
            }

            if ($poster) {
                DB::table('mini_tournaments')
                    ->where('recurrence_series_id', $seriesId)
                    ->where(function ($q) {
                        $q->whereNull('poster')->orWhere('poster', '');
                    })
                    ->update(['poster' => $poster]);
            }
        }

        // 2. Gộp & xóa bản ghi user_sport bị trùng theo (user_id, sport_id)
        // Giữ lại bản ghi mới nhất (MAX(id), thường chứa điểm admin nhập), xóa các bản ghi trùng cũ hơn.
        if (Schema::hasTable('user_sport')) {
            $duplicates = DB::table('user_sport')
                ->select('user_id', 'sport_id', DB::raw('MAX(id) as keep_id'), DB::raw('COUNT(*) as cnt'))
                ->groupBy('user_id', 'sport_id')
                ->havingRaw('COUNT(*) > 1')
                ->get();

            foreach ($duplicates as $dup) {
                $obsoleteIds = DB::table('user_sport')
                    ->where('user_id', $dup->user_id)
                    ->where('sport_id', $dup->sport_id)
                    ->where('id', '!=', $dup->keep_id)
                    ->pluck('id')
                    ->all();

                if (!empty($obsoleteIds)) {
                    if (Schema::hasTable('user_sport_scores')) {
                        DB::table('user_sport_scores')->whereIn('user_sport_id', $obsoleteIds)->delete();
                    }
                    DB::table('user_sport')->whereIn('id', $obsoleteIds)->delete();
                }
            }
        }
    }

    public function down(): void
    {
        // Data backfill & deduplication migration is irreversible.
    }
};
