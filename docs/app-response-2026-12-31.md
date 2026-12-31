# Phản hồi & Sửa lỗi BE cho 5 mục bên App (31/12/2026)

---

## 1. Mục #5 — Field `has_anchor` trong `MiniMatchResource`
- **Kết luận:** Field `has_anchor` (`bool`) trong từng trận kèo (`MiniMatchResource`) **VẪN ĐANG SỬ DỤNG và ĐÃ CẬP NHẬT CHÍNH XÁC** theo luật mới (#11 & #13):
  - `has_anchor` gọi trực tiếp `RatingVerificationService::hasAnyVerifiedUser($memberUserIds)`.
  - Trả về `true` khi có ít nhất 1 người chơi thật trong trận có `is_anchor = true` (PICKI) hoặc có 1 trong 3 huy hiệu `ANCHOR`, `VERIFIED`, `PICKI` (không tính khách, không tính `CHAMPION`).
- **App cần sửa:** Giữ nguyên điều kiện `playMode == competition && has_anchor != true`, chỉ đổi nội dung dialog thành:
  > *"Trận này vẫn tính điểm trình, nhưng chưa được đếm vào 10 trận để verify."*

---

## 2. Mục #7 — Lỗi tính `win_rate` (1 thắng 1 thua mà ghi 33% thay vì 50%)
- **Nguyên nhân đã tìm ra & fix ở BE:**
  1. **Tab Kết quả của giải** (`StandingsService::calculateTeamStats`): trước đây tính `$played = $matches->count()` (đếm luôn cả trận chưa đấu trong bảng → 1 thắng + 1 thua + 1 trận chưa đấu = `1/3 = 33.33%`). **Đã sửa** thành `$played = $wins + $draws + $losses` → `1/2 = 50%`.
  2. **BXH kèo (`/api/mini-tournaments/{id}/leaderboard`)** (`RoundRobinSchedulerService::calculateLeaderboard`): trước đây chỉ xác định thắng/thua theo `won_set == 1`, nếu trận nào thiếu cờ `won_set` trên kết quả set thì bị tính nhầm thành hòa (`draws++`, `total_matches++`) làm tụt `win_rate`. **Đã sửa** bổ sung fallback sang `team_win_id` và tổng điểm `t1_score` vs `t2_score` trước khi tính hòa.
- **Cấu trúc JSON trả về:** giữ nguyên `win_rate` (`float`, thang 0–100, VD: `50` / `50.0`), App không cần đổi model.

---

## 3. Mục #16 — Data thông báo "Xác nhận thanh toán thành công" bên giải
- **Inbox (`GET /api/notifications` → `NotificationModel`):**
  ```json
  {
    "id": "uuid",
    "type": "TournamentPaymentConfirmedNotification",
    "data": {
      "title": "Xác nhận thanh toán thành công",
      "message": "Thanh toán phí giải đấu \"Tên giải\" đã được xác nhận.",
      "tournament_id": 1409,
      "payment_id": 456
    },
    "read_at": null,
    "created_at": "2026-12-31T09:00:00.000000Z"
  }
  ```
- **FCM Push `data`:**
  ```json
  {
    "type": "TournamentPaymentConfirmedNotification",
    "tournament_id": "1409",
    "payment_id": "456"
  }
  ```
- **Lưu ý BE đã gia cố thêm:** Dùng fallback `$tournament?->id ?? $this->payment->tournament_id` để `tournament_id` luôn chắc chắn có giá trị ngay cả khi chạy qua queue. Bên App nhớ parse `int.tryParse(data['tournament_id'].toString())` (vì FCM trả `String`, Inbox trả `int`).

---

## 4. Mục #21 — Điều phối giải & Trọng tài báo "không thuộc ban tổ chức giải nào"
- **API:** `GET /api/referee/tournaments`
- **Nguyên nhân:** Trước đây BE chỉ lọc theo `tournament_staff` (`whereHas('staff', ...)`), bỏ sót:
  - Người tạo giải (`tournaments.created_by = user.id`) nếu không có bản ghi trong `tournament_staff`,
  - Trọng tài được gán trực tiếp ở sân (`tournament_courts.referee_user_id = user.id`),
  - Super Admin (`User::isAppAdmin`).
- **Đã sửa ở BE:**
  - `RefereeMatchService::getRefereeTournaments` và `Tournament::hasScoringPermission` đã mở rộng kiểm tra đủ cả `created_by`, `staff`, `courts.referee_user_id` và `isAppAdmin`.
  - `roles` trả về tự động gắn `1` (`ROLE_ORGANIZER`) cho người tạo giải / Super Admin và `3` (`ROLE_REFEREE`) cho trọng tài sân.

---

## 5. Mục #22 — Trọng tài chọn giải → Xem trận quay mãi không ra (`GET /api/referee/matches?tournament_ids=...`)
- **Nguyên nhân (lỗi 500 SQL ở BE):**
  - Trong `RefereeMatchService::getMergedMatches` (và cả `DispatchBoardService`) đang eager-load `'homeTeam.members:id,full_name'` / `'awayTeam.members:id,full_name'`.
  - Vì quan hệ `Team::members()` join `users` với `team_members` (cả 2 bảng đều có cột `id`), MySQL báo lỗi **`1052 Column 'id' in field list is ambiguous`** (HTTP 500) nên App gọi bị lỗi/treo mãi không ra danh sách trận.
- **Đã sửa ở BE:** Đổi sang `'homeTeam.members:users.id,users.full_name'` và `'awayTeam.members:users.id,users.full_name'` ở toàn bộ `RefereeMatchService` và `DispatchBoardService`.
- **Response `200` của `GET /api/referee/matches?tournament_ids=1,2`:**
  ```json
  {
    "status": true,
    "message": "Success",
    "data": {
      "tournaments": [
        { "id": 1, "short": "Tên giải", "color": "c1", "roles": [1], "can_move": true }
      ],
      "courts": [
        { "name": "Sân 1", "ids": { "1": 10 }, "mine": true, "referee": "Nguyễn A", "order": 1 }
      ],
      "matches": [
        {
          "id": 100,
          "tournament_id": 1,
          "court_id": 10,
          "court_name": "Sân 1",
          "scheduled_at": "09:00",
          "scheduled_at_iso": "2026-12-31T09:00:00.000000Z",
          "priority_at": null,
          "round": "Bảng A · Lượt 1",
          "title": "Đội 1 vs Đội 2",
          "team_a": "Đội 1",
          "team_b": "Đội 2",
          "status": "waiting",
          "score": [0, 0],
          "referee": null,
          "court_referee": "Nguyễn A",
          "busy": null,
          "is_next": true,
          "can_claim": true,
          "can_move": true
        }
      ]
    }
  }
  ```
