# Picki — API Contract Chốt Kèo Đấu v2 (Đợt 1 Backend)

> **Ngày chốt:** 28/12/2026  
> **Phạm vi đã chốt cùng PM & App:**
> - **Bỏ Màn 6** (bảng sân, chọn số sân, giao người ghi điểm). Lịch thi đấu giữ danh sách theo vòng như bản hiện tại.
> - **Giữ Màn 5** (xem trước lịch tính ở server) và **Màn 7** (chấm điểm nhanh, nhận mọi tỉ số kể cả hoà, chống ghi đè bằng `match_version`).
> - **Phân quyền 3 việc độc lập trong kèo (`PUT /api/mini-tournaments/{id}/duties`):** Thay cho role cũ `Admin / BTC / Trọng tài` (1 người 1 role), ngoài **Admin kèo** (`created_by`) và **Super Admin** (cả hai đều full quyền, được gọi `/duties` và mọi API chủ kèo), có thể gán cho 1 người giữ cùng lúc **tối đa 3 việc** (chỉ áp dụng cho kèo hiện tại, **KHÔNG clone sang các buổi sau trong chuỗi**; 1 việc có thể nhiều người cùng giữ như 2 Trọng tài / 2 Điều phối):
>   - `treasurer` (**Giữ tiền**): toàn bộ quyền tài chính kèo (duyệt/từ chối CK, nhắc tiền, ghi nhận/miễn, hoàn tiền, sửa phí). **Vẫn phải đóng tiền kèo bình thường.**
>   - `coordinator` (**Điều phối**): quản lý người chơi, set ảnh bìa, chọn thể thức, tạo trận, xác nhận trận, xếp lại lịch.
>   - `referee` (**Trọng tài**): chỉ được chấm điểm tạm (`draft`), **KHÔNG được xác nhận trận (`confirm`)** ở cả `/score` lẫn `confirm-result`.
>   - **Người chơi trong trận:** vẫn được lưu nháp và tự xác nhận cho đội mình (`team1_confirm` / `team2_confirm`) như cũ.
>   - **Migration dữ liệu vai cũ:** BTC cũ (`role=2`) → `coordinator`; Trọng tài cũ (`role=3`) → `referee`; Đồng admin (`role=1` khác `created_by`) → `treasurer` + `coordinator`.
> - **Giữ nút Từ chối ảnh chuyển khoản**, **Không tính điểm trình (`disable_scoring`)**, và **Xác nhận kết quả bằng QR**.
> - **100% tương thích ngược:** Mọi API cũ vẫn hoạt động song song; bản App cũ không bị bắt buộc cập nhật ngay.

---

## 1. Quy ước chung

- **Auth:** `Authorization: Bearer <token>` (`auth:api`).
- **Chống gửi trùng (Idempotency):** Mọi API tạo/cập nhật/xác nhận dưới đây hỗ trợ header tùy chọn `Idempotency-Key: <uuid>` (TTL 24h theo `(user_id, idempotency_key, method, path)`). Khi gửi trùng, server trả lại đúng response gốc kèm header `X-Idempotent-Replay: true`.
- **Hoàn tác (Undo 6 giây):** Các API hỗ trợ hoàn tác trả về `undo_token` và `undo_ttl_seconds: 15` (dư biên cho 6 giây UI).
- **Realtime:**
  - Kênh: `private-mini-tournament.{id}` (xác thực qua `/api/broadcasting/auth`, cho phép mọi user có quyền xem kèo `canView`).
  - Sự kiện: `mini_tournament.updated` (phát bằng `toOthers()`, dựa trên header `X-Socket-ID` App/Web gửi lên).
  - Payload:
    ```json
    {
      "mini_tournament_id": 123,
      "parts": ["tournament", "participants", "matches", "money"],
      "match_id": null
    }
    ```

---

## 2. Field bổ sung trên Resource hiện có (Additive)

### `MiniTournamentResource`, `ListMiniTournamentResource`, `UserMiniTournamentResource`
- `lifecycle_status`: `"draft" | "published" | "playing" | "closed" | "cancelled"` (đồng bộ 2 chiều với `status` cũ `1/2/3/4`).
- `started_at_actual`, `closed_at_actual`: thời điểm thật (`ISO-8601 GMT+7`).
- `invite_auto_join`: `boolean` (*"Mời là vào kèo luôn"* cho người quen).
- `branding`: `{ mode, preset, bg_color, cover_url, show_club_logo, show_sponsors }`.
- `series_occurrence_index`, `is_series_customized`, `public_slug`.
- `pending_counts`: `{ join_requests, pending_transfers, pending_refunds, waiting_confirm_matches, total }` (dùng cho badge tab và thẻ kèo ở Home).
- `duties`: danh sách toàn bộ người được giao việc trong kèo (bao gồm cả người **không tham gia chơi**): `[{ user_id, user: { id, full_name, avatar_url }, duties: ["treasurer", "coordinator"] }]`.

### `MiniParticipantResource`
- `slot_status`: `"invited" | "pending" | "waitlist" | "confirmed" | "left"`.
- `waitlist_position`: `int | null`.
- `attendance_status`: `"not_arrived" | "arrived" | "late" | "absent" | "left_early"`.
- `guest_scope`: `"event_only" | "club"`.
- `match_tier`: `"3.5" | "2.5" | "1.5" | "1.0" | null` (chỉ dùng cho **màu hạng**: `3.5` = Tím, `2.5` = Đỏ, `1.5` = Vàng, `1.0` = Xanh lá; tách khỏi `modified_score` là điểm trình riêng và `player_group` là nhóm `a / b / male / female`).
- `duties`: `string[]` (các việc của người chơi này trong kèo: `["treasurer", "coordinator", "referee"]`).

### `MiniMatchResource`
- `match_version`: `int` (tăng +1 mỗi lần cập nhật điểm/đổi người).
- `score_reported_by`, `score_reported_at`, `score_report_note`.

---

## 3. Danh sách Endpoint v2

### Nhóm A — Kèo đấu, Vòng đời, Chuỗi & Audit
| Method | Endpoint | Ghi chú |
|---|---|---|
| `PATCH` | `/api/mini-tournaments/{id}/info` | Sửa thông tin chung — nhận: `name`, `description`, `play_mode`, `format`, `allow_participant_add_friends`, `creator_join`, `start_time`, `end_time`, `duration`, `competition_location_id`, `max_players`, `is_private`, `gender`, `min_rating`, `max_rating`, `apply_rule`, `set_number`, `base_points`, `points_difference`, `max_points`, `allow_cancellation`, `cancellation_duration`, `zalo_link`, `main_phone`, `sub_phone`, `recurring_schedule`, `recurrence_end_date`, `recurrence_count`, `edit_scope` (`this_occurrence \| this_and_following \| entire_series`). **Không chặn vì thiếu QR.** |
| `PATCH` / `POST` | `/api/mini-tournaments/{id}/fee` | Lưu cấu hình tiền riêng: `has_fee`, `fee_amount`, `auto_split_fee`, `use_club_fund`, `included_in_club_fund`, `fee_description`, `qr_code_url`, `payment_account_id`, `use_cached_qr`, `edit_scope`. Hỗ trợ **cả `POST` (multipart upload file QR trực tiếp)** lẫn `POST` + `_method=PATCH`. |
| `PATCH` / `POST` | `/api/mini-tournaments/{id}/branding` | Lưu ảnh bìa & nhận diện: `mode`, `preset` (`emerald \| crimson \| ocean \| sunset \| midnight \| club_default`), `bg_color`, `cover_image` / `cover_url`, `show_club_logo`, `show_sponsors`, **`edit_scope`** (`this_occurrence \| this_and_following \| entire_series`). Hỗ trợ `POST` multipart trực tiếp. Logo nhà tài trợ lấy từ `club.sponsors` / `GET /api/sponsors`. |
| `PUT` / `PATCH` | `/api/mini-tournaments/{id}/duties` | **Giao việc trong kèo (chỉ Admin kèo):** `{ user_id, duties: ["treasurer", "coordinator", "referee"] }` (gửi `[]` để gỡ hết; chỉ lưu cho kèo này, không clone chuỗi; không giao cho khách). |
| `POST` | `/api/mini-tournaments/{id}/publish` | Công bố kèo (`draft -> published`). Nếu là buổi đầu chuỗi → công bố cả chuỗi. Không chặn QR. |
| `POST` | `/api/mini-tournaments/{id}/unpublish` | Huỷ công bố (`published -> draft`). Chặn khi `playing` / `closed`. |
| `POST` | `/api/mini-tournaments/{id}/start` | **Bắt đầu buổi chơi** (`published -> playing`, ghi `started_at_actual`), dùng chung cho cả 4 thể thức (kể cả Tiêu chuẩn & Xoay vòng). Nhận tùy chọn `match_format`. |
| `POST` | `/api/mini-tournaments/{id}/close` *(alias `/close-session`)* | Chốt buổi (`closed`), soft-delete trận chưa đấu, gửi BXH vào Chat. Chốt được kể cả còn người chưa đóng tiền. |
| `POST` | `/api/mini-tournaments/{id}/reopen` *(alias `/reopen-session`)* | Mở lại buổi (`closed -> playing`). |
| `POST` | `/api/mini-tournaments/{id}/cancel` | Huỷ kèo 3 phạm vi (`scope: this_occurrence \| this_and_following \| entire_series`). Huỷ được khi **0 trận xác nhận điểm**, tự sinh khoản hoàn cho người đã đóng tiền. |
| `PATCH` | `/api/mini-tournaments/{id}/settings` | Lưu nhanh `auto_approve`, `invite_auto_join`, `allow_participant_add_friends`, `creator_join`. |
| `GET` | `/api/mini-tournaments/{id}/series` | Danh sách tất cả các buổi trong cùng chuỗi. |
| `GET` | `/api/mini-tournaments/{id}/audit-logs` | Nhật ký thay đổi của kèo (chỉ Admin/chủ kèo xem). |

### Nhóm B — Người chơi, Màn 3A, Dự bị, Có mặt, Khách & Hoàn tác
| Method | Endpoint | Ghi chú |
|---|---|---|
| `POST` | `/api/mini-participants/candidates/{id}` | **Màn 3A:** Tìm người sát theo kèo. Server tự lấy sân/CLB/lịch, gom 4 nhóm `previous_session`, `same_club`, `friends`, `near_court`, check `conflict` trùng giờ. |
| `POST` | `/api/mini-tournaments/{id}/participants/batch-action` | `action: approve \| check_in \| remind_payment \| remove`, `participant_ids[]`. Trả `undo_token`. |
| `POST` | `/api/mini-tournaments/{id}/participants/{pid}/admit` *(alias `/promote`)* | Đưa dự bị vào chính thức (tự tăng `max_players` +1 nếu đủ chỗ). |
| `PATCH` | `/api/mini-tournaments/{id}/participants/{pid}/attendance` | `attendance_status: not_arrived \| arrived \| late \| absent \| left_early`. **Người chơi được phép tự gọi cho chính mình** và Admin kèo / Điều phối (`coordinator`) / Super Admin gọi cho người khác. Vắng trước giờ chơi tự đẩy dự bị #1; vắng/về sớm khi đang chơi trả `suggest_reschedule: true`. |
| `PATCH` | `/api/mini-tournaments/{id}/participants/{pid}/event-profile` | Sửa `modify_gender`, `modified_score`, `player_group`, `match_tier` riêng trong kèo. |
| `DELETE` | `/api/mini-tournaments/{id}/participants/{pid}` | Xoá người (không xoá chủ kèo; nếu đã đóng tiền tự sinh Khoản hoàn; trả `undo_token`). |
| `POST` | `/api/mini-tournaments/{id}/participants/undo` | Hoàn tác `approve | check_in | remove` theo `undo_token`. |
| `POST` | `/api/mini-tournaments/{id}/leave` | Người chơi tự rời kèo (tự sinh Khoản hoàn nếu đã đóng tiền; đẩy dự bị #1 nếu trước giờ chơi). |
| `POST` | `/api/mini-tournaments/{id}/withdraw` | Rút yêu cầu xin vào / lời mời đang chờ. |
| `POST` | `/api/mini-tournaments/{id}/guests/batch` | Thêm nhiều khách 1 lượt (`guests: [{ name, phone, gender, estimated_level, avatar, guarantor_user_id }]`, `guest_scope: event_only \| club`, `guarantor_user_id?`). `event_only` **không** tạo thành viên ảo trong CLB. |

> **Lưu ý API cũ `POST /api/mini-tournaments/{id}/guests`:** Đã hỗ trợ thêm `guest_scope: "event_only"` — khi truyền giá trị này, BE sẽ **bỏ qua** việc tạo `ClubGuestProfile` ngay cả khi payload có `club_id`.

### Nhóm C — Sổ tiền & Khoản hoàn độc lập
| Method | Endpoint | Ghi chú |
|---|---|---|
| `GET` | `/api/mini-tournaments/{id}/ledger` | Sổ tiền tổng hợp: `summary` (`cash_total`, `transfer_total`, `total_held`, `missing_total`, `missing_count`, `pending_refund_total`, `split_suggestion`) + 4 danh sách `unpaid`, `pending_review`, `paid`, `refunds`. |
| `POST` | `/api/mini-tournaments/{id}/ledger/record-payment` | `participant_ids[]`, `payment_method: cash \| transfer`, `paid_by_user_id?`, `amount_paid?`. Trả `undo_token`. |
| `POST` | `/api/mini-tournaments/{id}/ledger/undo` | Hoàn tác `record-payment` trong 6s (TTL 15s) theo `undo_token`. Quá 6s dùng `revert-payment/{paymentId}`. |
| `POST` | `/api/mini-tournaments/{id}/ledger/exempt` | Miễn phí cho `participant_ids[]`. |
| `POST` | `/api/mini-tournaments/{id}/ledger/revert-payment/{paymentId}` | Bỏ ghi nhận đã trả. |
| `POST` | `/api/mini-tournaments/{id}/ledger/approve-transfer/{paymentId}` | Duyệt ảnh CK (**idempotent** — duyệt lần 2 vẫn trả `200`, `already_confirmed: true`). |
| `POST` | `/api/mini-tournaments/{id}/ledger/reject-transfer/{paymentId}` | **Từ chối** ảnh chuyển khoản (`admin_note?`). |
| `POST` | `/api/mini-tournaments/{id}/ledger/approve-all-transfers` | Duyệt tất cả ảnh CK đang chờ. |
| `POST` | `/api/mini-tournaments/{id}/ledger/recalculate-split` *(alias `/payments/reprice`)* | Chia lại tiền sân tự động (làm tròn lên 1.000đ, giữ khoản đã trả, trả `balance_diff`). |
| `POST` | `/api/mini-tournaments/{id}/ledger/settle-balance/{paymentId}` | Xử lý chênh lệch tiền (Màn 4B): `action?: return_surplus \| collect_shortfall` (tự suy theo `balance_diff` nếu bỏ trống), `amount?`, `payment_method?`, `note?`. |
| `POST` | `/api/mini-tournaments/{id}/ledger/remind` | Nhắc tiền (`participant_ids[]`), cooldown 12 tiếng, trả `"Đã nhắc lúc HH:mm"`. |
| `POST` | `/api/mini-tournaments/{id}/ledger/share-to-chat` *(alias `/payments/share-to-chat`)* | Gửi tóm tắt sổ tiền vào Chat kèo. |
| `POST` | `/api/mini-tournaments/{id}/refunds` | Tạo khoản "Cần hoàn lại" cho người đã trả (`participant_id`, `amount?`, `reason?`, `note?`). Trả `201` kèm `refund`. |
| `PATCH` | `/api/mini-tournaments/{id}/refunds/{refundId}` *(alias `POST .../resolve`)* | `action: refunded \| kept`, `note?`. |

### Nhóm D — Trận đấu (Màn 5 & Màn 7)
| Method | Endpoint | Ghi chú |
|---|---|---|
| `POST` | `/api/mini-tournaments/{id}/schedule/preview` | **Màn 5:** Tính trước `rounds_count`, `matches_count`, `estimated_minutes` ở server. |
| `POST` | `/api/mini-tournaments/{id}/matches/save-v2` | Tạo/cập nhật trận dùng **`participant_id`** (`team1: [pid1, pid2]`, `team2: [pid3, pid4]`), hỗ trợ **`court_number`**, `round_number`, `note`, `disable_scoring`, `action: draft \| confirm`, `version`, `sets`. |
| `POST` | `/api/mini-matches/{matchId}/score` | **Màn 7:** `mode` (hoặc `action`): `draft \| confirm`, `sets: [{ set_number, team1_score, team2_score }]`, `match_version` (hoặc `version`), `force_overwrite`, `note`, `disable_scoring`. Sau `draft`, trận có `status = "going_on"` (nếu chưa `completed`). Khi `confirm`: **chỉ Admin kèo hoặc Điều phối (`coordinator`) được gọi** (`referee` trả `403`); nhận mọi tỉ số kể cả **hoà** (`is_draw: true`) và **trả `undo_token`** (hoàn tác qua `POST /api/mini-tournaments/{id}/matches/undo`). Lệch version trả **409 `VERSION_CONFLICT`** kèm `current_match`. |
| `POST` | `/api/mini-matches/{matchId}/dispute` *(alias `/report-score`)* | Báo sai điểm → `waiting_confirm` + gửi thông báo chủ kèo. |
| `POST` | `/api/mini-matches/{matchId}/swap-player` | Đổi 1 người trong trận (`old_participant_id`, `new_participant_id`). |
| `POST` | `/api/mini-tournaments/{id}/matches/batch-cancel` | Huỷ nhiều trận chưa xác nhận (SoftDelete + `undo_token`). |
| `POST` | `/api/mini-tournaments/{id}/matches/undo` | Hoàn tác huỷ trận / xếp lại lịch theo `undo_token`. |
| `POST` | `/api/mini-tournaments/{id}/reschedule-remaining` | Xếp lại các trận chưa đấu theo danh sách có mặt hiện tại, giữ nguyên trận đã xác nhận. |

### Nhóm E — Cron tự động
- `php artisan mini-tournaments:remind-unclosed` (chạy mỗi 15 phút): tìm kèo `lifecycle_status = playing` quá `end_time` 2 tiếng chưa chốt → gửi **1** thông báo nhắc chủ kèo (không tự chốt buổi).

---

## 4. Nâng cấp tương thích ngược trên API cũ (Mục 4.3 & 4.6)

| Hạng mục | Endpoint | Hành vi mới (an toàn cho App cũ) |
|---|---|---|
| **Hết chỗ vào dự bị** | `POST /api/mini-participants/join/{id}`, `/confirm/{pid}`, `/confirm-all` | Khi số người đã duyệt >= `max_players`, tự chuyển sang `slot_status = "waitlist"` + đánh số `waitlist_position` thay vì báo lỗi đầy chỗ. `confirm-all` trả thêm `waitlisted_count`. |
| **Mời vào luôn (`invite_auto_join`)** | `POST /api/mini-participants/invite/{id}` | Khi kèo bật `invite_auto_join = true` và người được mời là người quen (cùng CLB / bạn bè / từng chơi cùng), tự vào `confirmed` (hoặc `waitlist` nếu đủ chỗ). Response bổ sung `joined_user_ids`, `waitlisted_user_ids`, `invited_user_ids`. |
| **Kèo riêng tư (`is_private`)** | `MiniTournamentResource` | Người ngoài (không có quyền `canView`) không nhận được `competition_location`, `participants`, `all_users`, `main_phone`, `sub_phone`, `zalo_link`. |
| **Danh sách kèo (1 chuỗi 1 thẻ)** | `GET/POST /api/mini-tournaments/index` | Mặc định ẩn kèo `cancelled`. Truyền thêm **`collapse_series=1`** để gom các buổi cùng `recurrence_series_id` thành **1 thẻ duy nhất** (App cũ không truyền vẫn thấy đủ buổi). |
| **Link chia sẻ kèo đã huỷ** | `GET /api/mini-tournaments/{id}` | Kèo công khai đã `cancelled` vẫn mở xem được bình thường (trả `lifecycle_status = "cancelled"`). |
| **Tạo kèo không chặn QR & giữ `status: 1`** | `POST /api/mini-tournaments/store`, `POST /api/clubs/{clubId}/mini-tournaments` | Bỏ hoàn toàn lỗi chặn thiếu `qr_code_url`. **Tôn trọng `status: 1` (nháp)** như logic cũ; chỉ công bố luôn khi client gửi `status: 2`, `publish_immediately: 1` hoặc `lifecycle_status: "published"`. |
| **Gộp thông báo xin vào 10 phút** | `POST /api/mini-participants/join/{id}` | Nhiều người xin vào cùng 1 kèo trong vòng 10 phút sẽ gộp vào 1 thông báo chưa đọc (`coalesced_count`, message `"N người xin vào kèo..."`). |

---

## 5. Danh sách Endpoint cũ BỎ không dùng ở App/Web mới (Deprecated)

> **Lưu ý:** Toàn bộ các endpoint dưới đây **vẫn được BE giữ chạy tạm** để bản App cũ trên store không bị gãy; chỉ xoá hẳn khi toàn bộ user đã nâng cấp. App mới & Web mới chuyển sang dùng endpoint thay thế tương ứng.

| Nhóm | Endpoint cũ (BỎ ở App/Web mới) | Endpoint v2 thay thế |
|---|---|---|
| **Kèo & Chuỗi** | `POST /api/mini-tournaments/update/{id}`<br>`PUT/PATCH /api/clubs/{clubId}/mini-tournaments/{id}` | `PATCH /info`, `PATCH /fee`, `PATCH /branding`, `PATCH /settings`, `POST /publish`, `/unpublish`, `/close`, `/reopen` |
| **Huỷ kèo / chuỗi** | `POST /api/mini-tournaments/delete/{id}`<br>`POST .../recurrence-series/cancel` | `POST /api/mini-tournaments/{id}/cancel` (gộp 3 phạm vi) |
| **Điểm danh & Báo vắng** | `POST .../participants/{pid}/mark-check-in`, `/mark-absent`, `/mark-check-in-all`, `/mark-absent-all`<br>`POST .../guests/{pid}/mark-check-in`, `/mark-absent`<br>`POST /api/mini-tournaments/{id}/mark-absent-player` | `PATCH /api/mini-tournaments/{id}/participants/{pid}/attendance` (5 trạng thái)<br>`POST /api/mini-tournaments/{id}/participants/batch-action` (`check_in`)<br>`POST /api/mini-tournaments/{id}/reschedule-remaining` |
| **Sửa trình / giới tính** | `POST .../participants/{pid}/modify-score`, `/modify-gender` | `PATCH /api/mini-tournaments/{id}/participants/{pid}/event-profile` |
| **Xoá người chơi** | `POST /api/mini-participants/delete/{pid}`<br>`POST /api/mini-participants/delete-all` | `DELETE /api/mini-tournaments/{id}/participants/{pid}`<br>`POST /api/mini-tournaments/{id}/participants/batch-action` (`remove`, tự hoàn tiền + có `undo_token`) |
| **Thêm khách lẻ** | `POST /api/mini-tournaments/{id}/guests` *(chỉ giữ tương thích cũ)* | `POST /api/mini-tournaments/{id}/guests/batch` (nhiều khách 1 lượt, có `guest_scope: event_only \| club`) |
| **Sổ tiền & Thanh toán** | `GET /api/mini-tournaments/{id}/payments`<br>`POST .../payments/{pid}/mark-paid`, `/mark-paid-all`<br>`POST .../payments/confirm/{pid}`, `/reject/{pid}`<br>`POST .../payments/remind/{pid}`, `/remind-all` | `GET /api/mini-tournaments/{id}/ledger`<br>`POST .../ledger/record-payment`, `/exempt`, `/revert-payment/{paymentId}`<br>`POST .../ledger/approve-transfer/{paymentId}`, `/approve-all-transfers`, `/reject-transfer/{paymentId}`<br>`POST .../ledger/remind` (cooldown 12h) |
| **Trận đấu & Chấm điểm** | `POST /api/mini-matches/save/{id}`, `/store/{id}`, `/update/{matchId}`<br>`POST /api/mini-matches/add-set/{matchId}`, `DELETE .../delete-set/{matchId}/{set}`<br>`DELETE/POST /api/mini-matches/delete` | `POST /api/mini-tournaments/{id}/matches/save-v2` (dùng `participant_id`)<br>`POST /api/mini-matches/{matchId}/score` (nhận mọi tỉ số + hoà + `match_version`)<br>`POST /api/mini-tournaments/{id}/matches/batch-cancel` (có `undo_token`) |
| **Bỏ theo chốt mới** | `PATCH .../delegation`, `POST /api/mini-participants/delete-staff/{staffId}` | Thay bằng `PUT /api/mini-tournaments/{id}/duties` (`duties: []` để gỡ hết việc) |

### Endpoint cũ VẪN GIỮ DÙNG bình thường (không bỏ)
- Tạo & xem kèo: `store`, `clubs/{clubId}/mini-tournaments`, `index`, `show`, `mini-tournament-templates`.
- Tham gia, mời & tự điểm danh: `join`, `invite`, `confirm`, `confirm-all`, `accept`, `decline`, `self/check-in/{id}`, `self/absent/{id}` (tất cả đã đồng bộ kiểm tra quyền theo `duties`).
- Đóng tiền phía user: `pay`, `my-payment`.
- Lịch đấu, sân & BXH: `start-session` (dùng cho Xoay vòng / Mix / Ghép hạng A-B để lưu nhóm + sinh lịch), `POST /start` (dùng cho Tiêu chuẩn), `mini-matches/index/{id}` (**vẫn dùng, đã trả `match_version`**), `assigned-courts` (**giữ lại để lọc sân**), `schedule`, `leaderboard`, `player-pairs`, `match-suggestions/generate|regenerate`, `generate-qr` & `confirm-result` (QR xác nhận điểm), `send-message/mini-tournament/*` (Chat).

---

## 6. Response JSON mẫu thật

### 6.1. `POST /api/mini-participants/candidates/{id}` (Màn 3A)
**Request mẫu:**
```json
{
  "search": "",
  "per_page": 30,
  "filters": {
    "min_level": 2.0,
    "max_level": 4.0,
    "distance": 5,
    "no_conflict": true,
    "gender": null
  }
}
```
**Response mẫu (có đủ `gender`, `rating`, `participation`, `conflict`):**
```json
{
  "status": true,
  "message": "Lấy danh sách gợi ý người chơi thành công",
  "data": {
    "hidden_count": 2,
    "groups": [
      {
        "key": "previous_session",
        "title": "Buổi trước",
        "total": 2,
        "items": [
          {
            "user": { "id": 42, "full_name": "Nguyễn Văn A", "avatar_url": "https://...", "gender": 1, "rating": 3.2 },
            "rating": 3.2,
            "distance_km": 1.2,
            "played_sessions": 4,
            "is_acquaintance": true,
            "participation": null,
            "conflict": null
          },
          {
            "user": { "id": 43, "full_name": "Trần Thị B", "avatar_url": "https://...", "gender": 2, "rating": 2.8 },
            "rating": 2.8,
            "distance_km": 2.5,
            "played_sessions": 2,
            "is_acquaintance": true,
            "participation": "joined",
            "conflict": {
              "mini_tournament_id": 99,
              "name": "Kèo sân khác trùng giờ",
              "start_time": "2026-12-28T18:00:00",
              "end_time": "2026-12-28T20:00:00"
            }
          }
        ]
      }
    ]
  }
}
```

> **Lưu ý Sổ tiền (`GET /ledger`):** Người được **Miễn phí** nằm trong mảng **`paid`** với `payment_method: "exempt"`, `amount_due: 0`, `amount_paid: 0`, `status: "confirmed"` (không cộng vào `cash_total` / `transfer_total` / `total_held` / `missing_total`).

### 6.2. `GET /api/mini-tournaments/{id}/ledger` (Màn 4 — Sổ tiền)
```json
{
  "status": true,
  "message": "Lấy sổ tiền thành công",
  "data": {
    "summary": {
      "has_fee": true,
      "auto_split_fee": true,
      "fee_amount": 250000,
      "fee_per_person": 84000,
      "cash_total": 90000,
      "transfer_total": 84000,
      "total_held": 174000,
      "missing_total": 0,
      "missing_count": 0,
      "pending_refund_total": 0,
      "split_suggestion": {
        "current_per_person": 100000,
        "suggested_per_person": 88000,
        "participant_count": 9
      }
    },
    "unpaid": [],
    "pending_review": [],
    "paid": [
      {
        "participant_id": 101,
        "user_id": 12,
        "name": "Quốc Bảo",
        "is_guest": false,
        "payment_id": 501,
        "status": "confirmed",
        "payment_method": "cash",
        "amount_due": 84000,
        "amount_paid": 90000,
        "balance_diff": 6000,
        "paid_by_user_id": null,
        "paid_by_name": null,
        "receipt_image": null,
        "reminded_at": null
      }
    ],
    "refunds": [
      {
        "id": 11,
        "participant_name": "Minh Tuấn",
        "amount": 100000,
        "payment_method": "transfer",
        "reason": "player_left",
        "status": "pending",
        "note": null
      }
    ]
  }
}
```

### 6.3. `POST /api/mini-tournaments/{id}/schedule/preview` & `PUT /api/mini-tournaments/{id}/start-session` (Màn 5)
**Request `schedule/preview`:**
```json
{
  "match_format": "mixed_gender",
  "excluded_participant_ids": [105],
  "groups": { "101": "male", "102": "female" },
  "minutes_per_match": 15
}
```
**Response `schedule/preview`:**
```json
{
  "status": true,
  "message": "Xem trước lịch thành công",
  "data": {
    "format": "mixed_gender",
    "player_count": 8,
    "rounds_count": 7,
    "matches_count": 14,
    "estimated_minutes": 105
  }
}
```
**Request `PUT /api/mini-tournaments/{id}/start-session` (giữ nguyên format cũ `participant_ids` dạng map + thêm `excluded_participant_ids`, tự chuyển `lifecycle_status = "playing"`):**
```json
{
  "participant_ids": { "101": "male", "102": "female", "103": "male", "104": "female" },
  "excluded_participant_ids": [105]
}
```
**Request `POST /api/mini-tournaments/{id}/reschedule-remaining` (đổi thể thức / đổi nhóm / loại người vắng / gộp người đến muộn):**
```json
{
  "match_format": "mixed_gender",
  "groups": { "101": "male", "102": "female" },
  "excluded_participant_ids": [105]
}
```
**Response `POST /api/mini-tournaments/{id}/reschedule-remaining`:**
```json
{
  "status": true,
  "message": "Đã xếp lại các trận chưa đấu",
  "data": {
    "deleted_unplayed_count": 6,
    "created_match_count": 6,
    "created_match_ids": [201, 202, 203, 204, 205, 206],
    "undo_token": "9d8a1234-...",
    "undo_ttl_seconds": 15
  }
}
```
**Response `POST /api/mini-tournaments/{id}/cancel`:**
```json
{
  "status": true,
  "message": "Huỷ kèo thành công",
  "data": {
    "cancelled_count": 2,
    "cancelled_ids": [123, 124],
    "skipped": [{ "id": 125, "name": "Buổi 3", "reason": "Đã có 1 trận xác nhận điểm nên không thể huỷ" }],
    "refunds_created": 3
  }
}
```

### 6.6. Quy chuẩn bổ sung (Màn 1C, `match_tier`, Thông báo, `/home`, Phân trang Candidates)
- **QR Check-in người chơi (Màn 1C — dùng chung App & Web):**
  ```json
  { "type": "mini_checkin", "mini_tournament_id": 123, "participant_id": 456 }
  ```
  Admin/Điều phối quét QR → gọi `PATCH /api/mini-tournaments/123/participants/456/attendance` với `{ "attendance_status": "arrived" }`.
- **Giá trị `match_tier` (màu hạng):** `"3.5"` = **Tím**, `"2.5"` = **Đỏ**, `"1.5"` = **Vàng**, `"1.0"` = **Xanh lá**. Phân nhóm thi đấu (`a / b / male / female`) dùng riêng field `player_group`.
- **Payload thông báo mở thẳng tab đích:** field `target_tab` (hoặc `meta.target_tab`): `"pending_requests"` (Chờ duyệt), `"money"` (Sổ tiền), `"matches"` (Trận đấu), `"leaderboard"` (BXH).
- **`/home` (`GET/POST /api/home`):** Danh sách `upcoming_mini_tournaments` dùng `ListMiniTournamentResource` nên **đã có `pending_counts`**, mặc định ẩn kèo `cancelled`, và hỗ trợ **`collapse_series=1`** để gom 1 chuỗi 1 thẻ.
- **Phân trang `candidates` (Màn 3A):** `previous_session` luôn trả đủ để *"Chọn cả N"*. Các nhóm còn lại (`same_club`, `friends`, `near_court`) phân trang bằng `group` + `page` + `per_page`, mỗi nhóm trả kèm `total`, `page`, `has_more`.

### 6.4. `GET /api/mini-tournaments/{id}` (Chi tiết kèo — các field v2 bổ sung)
```json
{
  "status": true,
  "message": "Lấy thông tin chi tiết kèo đấu thành công",
  "data": {
    "id": 123,
    "name": "Kèo tối thứ 4",
    "status": 2,
    "lifecycle_status": "published",
    "started_at_actual": null,
    "closed_at_actual": null,
    "invite_auto_join": true,
    "branding": { "mode": "custom", "preset": "emerald", "bg_color": "#10B981", "cover_url": null, "show_club_logo": true, "show_sponsors": false },
    "series_occurrence_index": 1,
    "is_series_customized": false,
    "pending_counts": {
      "join_requests": 2,
      "pending_transfers": 1,
      "pending_refunds": 1,
      "waiting_confirm_matches": 0,
      "total": 4
    }
  }
}
```

### 6.5. Lỗi xung đột phiên bản `409 VERSION_CONFLICT` (dùng chung cho `save-v2` & `/score`)
```json
{
  "status": false,
  "error_code": "VERSION_CONFLICT",
  "message": "Trận đấu vừa được người khác cập nhật. Vui lòng chọn giữ bản mới hoặc ghi đè.",
  "data": {
    "current_version": 3,
    "current_match": { "id": 55, "match_version": 3, "status": "completed", "results_by_sets": {} }
  }
}
```



