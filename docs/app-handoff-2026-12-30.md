# Tài liệu thay đổi Backend gửi team App (30/12/2026)

> Tổng hợp toàn bộ thay đổi BE đợt fix 30/12 có ảnh hưởng đến App (API mới, đổi field, kiểu dữ liệu, mã lỗi HTTP và hành vi). Các mục không liệt kê ở phần 1–2 thì **giữ nguyên cấu trúc JSON và kiểu dữ liệu cũ**.

---

## 1. API mới & Thay đổi Request / Response (Field, Kiểu dữ liệu)

### 1.1. `#1` Thêm API đăng xuất — `POST /api/auth/logout` *(Mới)*
- **Auth:** Bắt buộc `Authorization: Bearer <access_token>`
- **Request body (JSON, tùy chọn):**
  ```json
  {
    "refresh_token": "eyJhbGciOi..."
  }
  ```
  - `refresh_token` (`string | null`, optional): gửi kèm để server thu hồi cả refresh token lẫn access token ngay lập tức.
- **Response `200`:**
  ```json
  {
    "status": true,
    "message": "Đăng xuất thành công",
    "data": null
  }
  ```
- **Lưu ý cho App:**
  - Sau khi gọi `/api/auth/logout`, token cũ bị chặn ngay lập tức (`blacklist_grace_period = 0`) trên **mọi cách gửi** (Header `Bearer`, query `?token=`, body `token`, cookie).
  - Refresh token (`type = refresh`) bị chặn ở mọi API (kể cả gửi qua `?token=`), trả `401` với `data.status_code = "REFRESH_TOKEN_NOT_ALLOWED"` — chỉ dùng được tại `POST /api/auth/refresh-token`.

---

### 1.2. `#3` Ẩn thông tin riêng tư khi xem hồ sơ người khác — `UserResource`
- **API ảnh hưởng:** `GET /api/users/{id}`, `GET /api/users/index`, và các API trả `UserResource` của người khác.
- **Thay đổi giá trị field (GIỮ NGUYÊN tên field, KHÔNG xoá key, chuyển về `null` khi không phải chính chủ / super admin):**

| Field | Kiểu dữ liệu | Chính chủ / Super Admin / `/api/auth/*` | Người khác xem |
|---|---|---|---|
| `phone` | `string \| null` | Giá trị thật | `null` |
| `email` | `string \| null` | Giá trị thật | `null` |
| `date_of_birth` | `string \| null` (`d-m-Y`) | Giá trị thật | `null` |
| `address` | `string \| null` | Giá trị thật | `null` |
| `latitude` | `float \| string \| null` | Giá trị thật | `null` |
| `longitude` | `float \| string \| null` | Giá trị thật | `null` |
| `latest_used_qr` | `string \| null` | Giá trị thật | `null` |
| `last_login` | `string \| null` (ISO-8601) | Giá trị thật | `null` |

- **Lưu ý cho App:** Đảm bảo model `UserModel.fromJson` parse nullable cho 8 field trên khi hiển thị profile người khác.

---

### 1.3. `#17` Thêm nhiều khách một lượt — `POST /api/mini-tournaments/{id}/guests/batch`
- **Thay đổi kiểu dữ liệu & giá trị trả về trong mỗi phần tử `data.guests[]` (`MiniParticipantResource`):**
  - `user_id`: **trước đây luôn `null`** → **nay luôn là `int` (non-null)** — BE tạo sẵn 1 `User` (`is_guest: true`) riêng cho từng khách (nếu có `phone` trùng thì dùng lại user đó, không có `phone` thì mỗi khách 1 `user_id` riêng).
  - `user`: **trước đây `null`** → **nay là object `User` (`is_guest: true`)** giống luồng thêm từng khách `POST /api/mini-tournaments/{id}/guests`.
- **Tác dụng:** App đếm đúng tổng số người chơi và 2 khách trùng tên không còn bị gộp trận trên BXH.

---

### 1.4. `#24` Cảnh báo xoá trận khi đổi thể thức — `POST/PUT /api/mini-tournaments/update/{id}`
- **Request param mới (optional):**
  - `confirm_clear_matches` (`boolean`, mặc định `false`): truyền `true` khi người dùng đã bấm đồng ý xoá các trận cũ để đổi thể thức.
- **Response mới khi đổi `match_format` mà kèo đã có trận xếp sẵn (chưa gửi `confirm_clear_matches: true`):**
  - **HTTP Status:** `409 Conflict`
  ```json
  {
    "status": false,
    "error_code": "CONFIRM_CLEAR_MATCHES",
    "message": "Đổi thể thức sẽ xoá 6 trận đã xếp. Vui lòng xác nhận để tiếp tục.",
    "data": {
      "matches_to_delete": 6,
      "requires_confirmation": true
    }
  }
  ```
  - Field mới trong response lỗi:
    - `error_code` (`string`): `"CONFIRM_CLEAR_MATCHES"`
    - `data.matches_to_delete` (`int`): số trận sẽ bị xoá
    - `data.requires_confirmation` (`bool`): `true`
- **Flow cho App:** Gặp `409` + `error_code == "CONFIRM_CLEAR_MATCHES"` → bật popup hỏi xác nhận với số lượng `matches_to_delete` → nếu user đồng ý thì gọi lại đúng request đó kèm `confirm_clear_matches: true`.

---

### 1.5. `#25` Huỷ chuỗi kèo lặp lại — `DELETE/POST /api/mini-tournaments/{id}/cancel-recurrence-series`
- **Response `200` (GIỮ NGUYÊN `deleted_count`, BỔ SUNG thêm 3 field mới):**
  ```json
  {
    "status": true,
    "message": "Đã xóa các kèo hợp lệ trong chuỗi lặp lại",
    "data": {
      "deleted_count": 3,
      "deleted_ids": [101, 102, 103],
      "skipped_count": 1,
      "skipped": [
        {
          "id": 100,
          "name": "Kèo sáng T7",
          "start_time": "2026-12-27T07:00:00+07:00",
          "reason": "Buổi chơi đã có trận đấu hoàn thành"
        }
      ]
    }
  }
  ```
- **Chi tiết field mới:**
  - `deleted_ids` (`int[]`): danh sách ID buổi đã huỷ.
  - `skipped_count` (`int`): số buổi không huỷ được.
  - `skipped` (`array<object>`): danh sách buổi bị bỏ qua, mỗi phần tử gồm:
    - `id` (`int`)
    - `name` (`string`)
    - `start_time` (`string | null`, ISO-8601)
    - `reason` (`string`, tiếng Việt: `"Buổi chơi đã kết thúc"` / `"Buổi chơi đã có trận đấu hoàn thành"` / `"Buổi chơi đã bắt đầu và đã có trận đấu"`).

---

### 1.6. `#28` Chặn spam nhắc thanh toán — `remind` & `remind-all`
- **API 1:** `POST /api/mini-tournaments/{id}/payments/remind/{participantId}`
  - Nếu vừa nhắc người này trong vòng **12 giờ** gần nhất → trả **`429 Too Many Requests`**:
    ```json
    {
      "status": false,
      "message": "Bạn vừa nhắc thanh toán cho thành viên này. Vui lòng thử lại sau."
    }
    ```
- **API 2:** `POST /api/mini-tournaments/{id}/payments/remind-all`
  - Response `200` **bổ sung thêm field `skipped_cooldown_count` (`int`)**:
    ```json
    {
      "status": true,
      "message": "Đã gửi nhắc nhở cho 2 thành viên",
      "data": {
        "reminded_count": 2,
        "skipped_cooldown_count": 3
      }
    }
    ```
  - Nếu tất cả người chưa đóng đều đang trong cooldown 12 giờ (`reminded_count == 0 && skipped_cooldown_count > 0`) → trả **`429 Too Many Requests`**.

---

### 1.7. Bổ sung cho Màn 4B (Sổ tiền, Hoàn tiền & `split_suggestion`)

1. **Nút "Cần hoàn lại" cho người đã trả — `POST /api/mini-tournaments/{id}/refunds`** *(Mới)*
   - **Request body:**
     ```json
     {
       "participant_id": 123,
       "amount": 100000,
       "reason": "player_left",
       "note": "Rút kèo trước giờ"
     }
     ```
     - `participant_id` (`int`, required)
     - `amount` (`int`, optional, `min:1` — bỏ trống BE tự lấy phần dư nếu `balance_diff > 0`, ngược lại lấy `amount_paid`)
     - `reason` (`string`, optional: `removed_by_host | player_left | event_cancelled | overpayment`)
     - `note` (`string | null`, optional)
   - **Response `201`:** `{ "status": true, "message": "Đã tạo khoản cần hoàn tiền", "data": { "refund": { ... } } }`

2. **Nút "Đã trả lại phần dư" / "Đã thu thêm" — `POST /api/mini-tournaments/{id}/ledger/settle-balance/{paymentId}`** *(Mới)*
   - **Request body (mọi field đều optional):**
     ```json
     {
       "action": "return_surplus",
       "amount": 12000,
       "payment_method": "cash",
       "note": "Đã trả lại tiền mặt"
     }
     ```
     - `action` (`"return_surplus" | "collect_shortfall"`, optional — bỏ trống BE tự nhận theo dấu `balance_diff`: `> 0` là `return_surplus`, `< 0` là `collect_shortfall`)
     - `amount` (`int`, optional — mặc định `abs(balance_diff)`)
     - `payment_method` (`"cash" | "transfer"`, optional — dùng cho `collect_shortfall` hoặc ghi nhận hình thức hoàn)
     - `note` (`string | null`, optional)
   - **Response `200`:**
     ```json
     {
       "status": true,
       "message": "Đã trả lại phần dư thành công",
       "data": {
         "action": "return_surplus",
         "settled_amount": 12000,
         "amount_due": 88000,
         "amount_paid": 88000,
         "balance_diff": 0,
         "payment": { ... },
         "refund": { ... }
       }
     }
     ```
     *(Lưu ý: `refund` là object khi `action == "return_surplus"`, và `null` khi `action == "collect_shortfall"`.)*

3. **Cấu trúc `split_suggestion` trong `GET /api/mini-tournaments/{id}/ledger` (khi khác `null`):**
   - Xuất hiện khi kèo bật `has_fee = true`, `auto_split_fee = true`, đã chốt `final_fee_per_person` và số người chơi hiện tại làm thay đổi mức chia (làm tròn lên 1.000đ):
     ```json
     "split_suggestion": {
       "current_per_person": 100000,
       "suggested_per_person": 88000,
       "participant_count": 9
     }
     ```
     - `current_per_person` (`int`)
     - `suggested_per_person` (`int`)
     - `participant_count` (`int`)

---

## 2. Thay đổi quyền truy cập & mã lỗi HTTP (App cần bắt lỗi đúng)

| Mục | Endpoint | Thay đổi | HTTP Status |
|---|---|---|---|
| **#2** | `POST /api/auth/facebook`, `POST /api/auth/apple` | Nếu server chưa cấu hình đủ key OAuth sẽ từ chối đăng nhập (`data.status_code = "OAUTH_NOT_CONFIGURED"`) | `503` |
| **#4** | `GET /api/tournaments/{id}/payments` | Người không thuộc giải trả `403`; người chơi trong giải chỉ nhận các khoản của mình (+ khách mình bảo lãnh); BTC/Admin nhận toàn bộ | `401` / `403` |
| **#5** | `POST /api/participants/{participantId}/accept-invite` | Người tự đăng ký (`self_registered = true`) không thể tự bấm chấp nhận để tự duyệt | `403` |
| **#6** | `POST /api/chat/conversations/group` | Người không phải thành viên của CLB/Kèo/Giải không được xem nhóm chat | `403` |
| **#7** | `GET /api/quick-matches/{id}` | Người không nằm trong trận (và không phải người tạo / admin) không được xem | `403` |
| **#7** | `POST /api/quick-matches` & `PUT /api/quick-matches/{id}/score` | Người chơi thường không thể tự chốt trận bằng `is_referee_scoring: true` hoặc tự gọi `updateScore`. Khi người tạo (hoặc đồng đội) gọi `updateScore`, trận **giữ nguyên `status = "pending"`** và chưa tính điểm cho đến khi **phía đối thủ** xác nhận (qua QR hoặc `updateScore`). | `200` (status giữ `pending`) |
| **#8** | `POST /api/user/update` | Nếu user đã có điểm trình cho môn đó, BE sẽ **bỏ qua** `score_value` gửi lên (không báo lỗi, không ghi đè điểm) và không cho xoá môn đã có điểm trình | `200` (giữ điểm cũ) |

---

## 3. Thay đổi hành vi (KHÔNG đổi tên field / kiểu dữ liệu)

- **#10 `POST /api/mini-matches/{id}/score` (`mode: "confirm"`):** Đã cộng/trừ điểm trình VN-DUPR và đếm trận giống hệt API cũ `confirm-result`.
- **#11–#16 Luật điểm trình & Verify mới:**
  - Trận không có ai verify **vẫn tính điểm trình 100%** (Kèo, Giải, Trận nhanh).
  - Kèo chế độ **Giải trí (`play_mode = 1`)** và **Luyện tập (`play_mode = 3`)** không cộng/trừ điểm trình; chỉ **Thi đấu (`play_mode = 2`)** mới tính.
  - Đã verify chỉ gồm `is_anchor` (PICKI) và 3 huy hiệu `ANCHOR`, `VERIFIED`, `PICKI` (không tính `CHAMPION`).
  - Đếm 10 trận verify chỉ tính trận có ≥ 1 người đã verify, tối đa **3 trận/ngày/người**.
  - Giải đã công bố & đủ kết quả mọi trận → cấp `CHAMPION`; nếu ≥ 8 đội toàn tài khoản thật (không có khách) → tự động cấp thêm `VERIFIED`.
- **#18 Sửa phí kèo:** Không reset khoản đã đóng (`confirmed`/`paid`) về `pending`, giữ nguyên số tiền Đã thu.
- **#19 Chủ kèo tạo kèo có phí:** Khoản tạo tự động cho chủ kèo có `amount = 0` (miễn phí), không cộng ảo vào Đã thu.
- **#20 `POST /api/mini-tournaments/{id}/payments` (`pay`):** Khi `auto_approve = true`, gửi ảnh biên lai **không còn tự chuyển sang `confirmed`** mà luôn ở `paid` (`payment_status = pending`) chờ chủ kèo duyệt ảnh.
- **#21 `accept-invite` (Kèo):** Tự xoá `declined_at = null` khi người chơi từng từ chối nay nhận lại lời mời.
- **#22 Mời lúc tạo kèo (`invite_user`):** Nếu vượt `max_players`, người dư tự động vào `waitlist` (`is_confirmed: false`, `slot_status: "waitlist"`, có `waitlist_position`).
- **#26 `join` kèo riêng tư:** Bật `auto_approve = true` thì kèo riêng tư vẫn vào thẳng khi còn chỗ.
- **#27 Tạo kèo mới:** Không đặt `session_status = "ongoing"` và `is_session_started = true` ngay lúc tạo nữa (`session_status` là `null` hoặc `"pending_group"`, `is_session_started = false` cho tới khi bắt đầu buổi).
- **#29 (L19) Sửa cả chuỗi kèo:** Chỉ cập nhật từ buổi hiện tại trở về sau, không đổi các buổi đã qua / đã đóng.
- **#30 Câu báo lỗi:** Đã đổi các câu lỗi chứa từ kỹ thuật (`Participant không tồn tại`, `Thiếu participant_id`, `user_id không tồn tại`...) sang tiếng Việt tự nhiên.
