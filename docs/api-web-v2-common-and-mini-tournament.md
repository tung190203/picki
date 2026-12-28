# Tài liệu API Picki — Phần Chung & Kèo Đấu (Phục vụ dựng Web v2)

> **Cập nhật:** 28/12/2026  
> **Phạm vi:** Toàn bộ API **Phần chung** và **Kèo đấu (MiniTournament)** trích trực tiếp từ `routes/api.php` và đối chiếu thực tế với Web cũ (`resources/js/`).  
> **Phân loại sử dụng:**
> - **`Web + App`**: Cả Web và Mobile App đang dùng chung — **Web mới cần tích hợp**.
> - **`Chỉ App`**: Hiện chỉ Mobile App đang dùng (hoặc đặc thù thiết bị/mobile flow) — **Web mới có thể bỏ qua hoặc làm sau**.
> - **`Legacy`**: Endpoint cũ giữ lại tương thích ngược, **Web mới nên dùng endpoint mới thay thế**.

---

## 0. Quy ước chung

### Base URL & Headers
- **Dev:** `https://dev.picki.vn/api`
- **Prod:** `https://picki.vn/api`
- **Auth:** `Authorization: Bearer <jwt_access_token>` (mọi endpoint có cột Auth = `JWT`).
- **Upload file** (avatar, poster, QR thanh toán, biên lai): dùng `multipart/form-data`.

### Cấu trúc Response chuẩn (`ResponseHelper`)
```json
// Thành công
{
  "status": true,
  "message": "Thành công",
  "data": { ... }
}

// Lỗi (400 / 401 / 403 / 404 / 422)
{
  "status": false,
  "message": "Thông báo lỗi tiếng Việt",
  "errors": { "field": ["Chi tiết lỗi"] }
}
```

### Quy ước Realtime (Laravel Echo / Pusher)
- Kênh kèo đấu / giải đấu / livescore: tham khảo chi tiết tại `docs/tournament-realtime-socket-api.md` và `docs/livescore-api.md`.
- Public livescore không cần auth: kênh `match.{matchId}`, event `.match.score_updated`.

---

## PHẦN 1 — API DÙNG CHUNG (COMMON)

### 1.1. Xác thực (Auth, OAuth, OTP, Biometric)

| Method | Endpoint | Auth | Phạm vi | Mô tả / Ghi chú |
|---|---|---|---|---|
| `POST` | `/api/auth/login` | Public | **Web + App** | Đăng nhập email/phone + password (`access_token`, `refresh_token`) |
| `POST` | `/api/auth/register` | Public | **Web + App** | Đăng ký tài khoản mới (gửi OTP xác thực) |
| `POST` | `/api/auth/verify-otp` | Public | **Web + App** | Xác thực OTP đăng ký |
| `POST` | `/api/auth/resend-otp` | Public | **Web + App** | Gửi lại OTP đăng ký |
| `POST` | `/api/auth/forgot-password` | Public | **Web + App** | Yêu cầu OTP quên mật khẩu |
| `POST` | `/api/auth/verify-otp-password` | Public | **Web + App** | Xác thực OTP đặt lại mật khẩu |
| `POST` | `/api/auth/resend-otp-password` | Public | **Web + App** | Gửi lại OTP quên mật khẩu |
| `POST` | `/api/auth/reset-password` | Public | **Web + App** | Đặt lại mật khẩu mới |
| `POST` | `/api/auth/fill-password` | Public | **Web + App** | Tạo mật khẩu lần đầu cho tài khoản OAuth |
| `POST` | `/api/auth/refresh-token` | Public | **Web + App** | Làm mới `access_token` bằng `refresh_token` |
| `GET` | `/api/verify-email` | Public | **Web + App** | Link xác thực email |
| `POST` | `/api/resend-email` | Public | **Chỉ App** | Gửi lại email xác thực |
| `GET` | `/api/auth/google/redirect` | Public | **Web + App** | OAuth Google redirect (Web flow) |
| `GET` | `/api/auth/google/callback` | Public | **Web + App** | OAuth Google callback (server redirect về Web) |
| `GET` | `/api/auth/facebook/redirect` | Public | **Web + App** | OAuth Facebook redirect (Web flow) |
| `GET` | `/api/auth/facebook/callback` | Public | **Web + App** | OAuth Facebook callback |
| `GET` | `/api/auth/apple/redirect` | Public | **Web + App** | OAuth Apple redirect (Web flow) |
| `POST` | `/api/auth/apple/callback` | Public | **Web + App** | OAuth Apple callback |
| `POST` | `/api/auth/google` | Public | **Chỉ App** | Đăng nhập bằng Google ID Token từ SDK mobile |
| `POST` | `/api/auth/facebook` | Public | **Chỉ App** | Đăng nhập bằng Facebook Access Token từ SDK mobile |
| `POST` | `/api/auth/apple` | Public | **Chỉ App** | Đăng nhập bằng Apple Identity Token từ iOS SDK |
| `POST` | `/api/auth/biometric/register` | JWT | **Chỉ App** | Đăng ký sinh trắc học (FaceID / vân tay) |
| `POST` | `/api/auth/biometric/challenge` | Public | **Chỉ App** | Lấy challenge đăng nhập sinh trắc học |
| `POST` | `/api/auth/biometric/login` | Public | **Chỉ App** | Đăng nhập bằng chữ ký sinh trắc học |
| `GET` | `/api/auth/biometric/list` | JWT | **Chỉ App** | Danh sách thiết bị sinh trắc học đã đăng ký |
| `DELETE` | `/api/auth/biometric/{id}` | JWT | **Chỉ App** | Gỡ thiết bị sinh trắc học |

**Response mẫu `POST /api/auth/login` & `POST /api/auth/refresh-token`:**
```json
{
  "status": true,
  "message": "Đăng nhập thành công",
  "data": {
    "access_token": "eyJ0eXAiOiJKV1QiLCJhbGci...",
    "refresh_token": "eyJ0eXAiOiJKV1QiLCJhbGci...",
    "token_type": "Bearer",
    "expires_in": 3600,
    "user": { "id": 12, "full_name": "Nguyễn Văn A", "email": "a@picki.vn", "role": "player", "is_profile_completed": true }
  }
}
```
*(OAuth Web redirect `/api/auth/{provider}/callback` sẽ redirect về `APP_REDIRECT_SUCCESS_URL/login-success?access_token=...&refresh_token=...&expires_in=3600`)*

---

### 1.2. Hồ sơ cá nhân, Cài đặt, Huy hiệu & Lịch sử thi đấu

| Method | Endpoint | Auth | Phạm vi | Mô tả / Ghi chú |
|---|---|---|---|---|
| `GET` | `/api/me` | JWT | **Web + App** | Thông tin user đang đăng nhập (kèm `sports` đã dedupe theo `sport_id`, `badges`, `rank_percentile`, `latest_used_qr`) |
| `GET` | `/api/user/{id}` | JWT | **Web + App** | Xem hồ sơ chi tiết 1 người chơi |
| `GET\|POST` | `/api/user/index` | JWT | **Web + App** | Danh sách người chơi (hiện ưu tiên dùng `/api/search?tab=user`) |
| `POST` | `/api/user/update` | JWT | **Web + App** | Cập nhật hồ sơ cá nhân (`multipart/form-data` hỗ trợ avatar/thumbnail) |
| `POST` | `/api/user/settings` | JWT | **Web + App** | Cập nhật cài đặt cá nhân (chế độ tối, quyền riêng tư, thông báo…) |
| `DELETE` | `/api/user/delete/{id}` | JWT | **Web + App** | Xoá tài khoản |
| `GET` | `/api/user/{id}/badges` | JWT | **Web + App** | Danh sách toàn bộ huy hiệu (đã mở & chưa mở, tên tiếng Việt) |
| `PUT` | `/api/user/badges/avatar` | JWT | **Web + App** | Chọn huy hiệu gắn trên avatar |
| `PUT` | `/api/user/badges/featured` | JWT | **Web + App** | Ghim danh sách huy hiệu nổi bật |
| `PUT` | `/api/user/badges/primary` | JWT | **Chỉ App** | Alias của `/api/user/badges/avatar` |
| `GET` | `/api/user/matches/list` | JWT | **Web + App** | Lịch sử các trận đã đấu theo `sport_id`. Field `format` trả 5 case: `solo`, `team`, `team_rally`, `team_mlp`, `quick` |
| `GET\|POST` | `/api/user/mini-tournaments/list` | JWT | **Web + App** | Danh sách kèo đấu của user (trong Hồ sơ) |
| `GET\|POST` | `/api/user/tournaments/list` | JWT | **Web + App** | Danh sách giải đấu của user (trong Hồ sơ) |
| `GET` | `/api/user/matches/dataset` | JWT | **Chỉ App** | Dataset biểu đồ lịch sử điểm trình / phong độ trên App |
| `GET` | `/api/user/{id}/clubs` | JWT | **Chỉ App** | Danh sách CLB của 1 user |
| `POST` | `/api/user/change-email` | JWT | **Chỉ App** | Yêu cầu đổi email (gửi OTP) |
| `POST` | `/api/user/verify-change-email` | JWT | **Chỉ App** | Xác thực OTP đổi email |
| `POST` | `/api/user/resend-change-email-otp` | JWT | **Chỉ App** | Gửi lại OTP đổi email |
| `GET` | `/api/partners` | JWT | **Chỉ App** | Top đồng đội hay đánh cặp cùng (Partner stats) |
| `GET` | `/api/opponents` | JWT | **Chỉ App** | Top đối thủ hay gặp (Opponent stats) |
| `POST` | `/api/score-verifications` | JWT | **Chỉ App** | Nộp ảnh bằng chứng xác minh điểm trình SPCN/DUPR (nhận huy hiệu Mỏ Neo) |

**Response mẫu `GET /api/me` & `GET /api/user/{id}` (`UserResource`):**
```json
{
  "status": true,
  "data": {
    "id": 131,
    "full_name": "Nguyễn Văn A",
    "email": "a@picki.vn",
    "phone": "0912345678",
    "avatar_url": "https://picki.vn/storage/...",
    "thumbnail": "https://picki.vn/storage/...",
    "gender": 1,
    "gender_text": "Nam",
    "date_of_birth": "15-05-1995",
    "address": "Hà Nội",
    "role": "player",
    "is_super_admin": false,
    "is_profile_completed": true,
    "is_guest": false,
    "vn_rank": 42,
    "rank_percentile": 12.5,
    "friends_count": 20,
    "followers_count": 35,
    "following_count": 18,
    "total_matches": 64,
    "latest_used_qr": "https://picki.vn/storage/qr_codes/...",
    "sports": [
      {
        "id": 2331,
        "sport_id": 1,
        "sport_name": "Pickleball",
        "scores": { "vndupr_score": 3.25, "dupr_score": null, "personal_score": 3.0 }
      }
    ],
    "primary_badge": { "id": 1, "code": "VERIFIED", "name": "Đã Xác Minh" },
    "featured_badges": [],
    "badges": []
  }
}
```

**Response mẫu `GET /api/user/matches/list?sport_id=1`:**
```json
{
  "status": true,
  "data": {
    "matches": [
      {
        "id": 501,
        "type_text": "Giải đấu",
        "format": "team_mlp",
        "tournament_id": 1410,
        "tournament_name": "Giải MLP Hà Nội",
        "match_name": "Giải MLP Hà Nội - Chung kết",
        "my_team_id": 10,
        "opponent_team_id": 11,
        "my_member_names": ["Nguyễn Văn A", "Trần B"],
        "opponent_member_names": ["Lê C", "Phạm D"],
        "scores": [{ "set_number": 1, "my_score": 11, "opponent_score": 8 }],
        "is_win": true,
        "status": "completed",
        "vndupr_score_change": 0.045,
        "match_date": "2026-12-25 14:30:00"
      }
    ]
  }
}
```
*(Giá trị `format`: `solo` | `team` | `team_rally` | `team_mlp` | `quick`)*

---

### 1.3. Quan hệ xã hội (Theo dõi & Bạn bè)

| Method | Endpoint | Auth | Phạm vi | Mô tả / Ghi chú |
|---|---|---|---|---|
| `POST` | `/api/follows/store` | JWT | **Web + App** | Theo dõi 1 người chơi |
| `DELETE\|POST` | `/api/follows/delete` | JWT | **Web + App** | Bỏ theo dõi |
| `GET\|POST` | `/api/follows/list-friends` | JWT | **Web + App** | Danh sách bạn bè (theo dõi chéo) |
| `GET\|POST` | `/api/follows/index` | JWT | **Chỉ App** | Danh sách đang theo dõi / người theo dõi |

---

### 1.4. Tìm kiếm thống nhất (Search V2), Bản đồ, Địa điểm & Môn thể thao

| Method | Endpoint | Auth | Phạm vi | Mô tả / Ghi chú |
|---|---|---|---|---|
| `GET` | `/api/search` | Public *(nhận JWT nếu có)* | **Web + App** | **API tìm kiếm chính.** `tab`: `match` (kèo), `tournament` (giải), `user` (người chơi — tìm theo tên/email/SĐT), `club` (CLB), `court` (sân). `sub_tab`: `all`, `today`, `week`, `past`, `mine`, `same_club`, `friends`, `suggest`. Hỗ trợ `map_mode=1` |
| `GET` | `/api/search/quick` | Public | **Chỉ App** | Gợi ý nhanh khi đang gõ ô search trên App |
| `GET\|POST` | `/api/matches/search` | Public | **Legacy** | Alias trỏ về `SearchV2Controller@search` (`tab=match`) |
| `GET\|POST` | `/api/players/search` | Public | **Legacy** | Alias trỏ về `SearchV2Controller@search` (`tab=user`) |
| `GET\|POST` | `/api/courts/search` | Public | **Legacy** | Alias trỏ về `SearchV2Controller@search` (`tab=court`) |
| `GET` | `/api/map/public-config` | Public | **Web + App** | Lấy cấu hình map provider (Goong/OSM) và key public |
| `GET\|POST` | `/api/map/match` | JWT | **Legacy / Chỉ App** | Lấy kèo trên bản đồ bản cũ (Web mới dùng `/api/search?tab=match&map_mode=1`) |
| `GET\|POST` | `/api/locations` | JWT | **Web + App** | Danh sách tỉnh/thành phố |
| `GET` | `/api/search-location` | JWT | **Web + App** | Autocomplete tìm địa chỉ (Goong/Google Places) |
| `GET` | `/api/location-detail` | JWT | **Web + App** | Chi tiết toạ độ lat/lng theo `place_id` |
| `GET\|POST` | `/api/competition-locations/index` | JWT | **Web + App** | Danh sách sân thi đấu (địa điểm) trong hệ thống |
| `GET` | `/api/competition-locations/{id}/events` | JWT | **Web + App** | Danh sách kèo & giải sắp diễn ra tại 1 sân |
| `GET` | `/api/competition-locations/{id}/home-clubs` | JWT | **Chỉ App** | Danh sách CLB lấy sân này làm sân nhà |
| `POST` | `/api/competition-locations/{id}/toggle-save` | JWT | **Chỉ App** | Lưu / bỏ lưu sân yêu thích |
| `GET` | `/api/competition-location-yards` | JWT | **Chỉ App** | Danh sách sân con (yard) của địa điểm |
| `GET` | `/api/facilities/index` | JWT | **Web + App** | Danh sách tiện ích sân (bãi xe, mái che, nước uống…) |
| `GET\|POST` | `/api/sports/index` | JWT | **Web + App** | Danh sách môn thể thao (`1 = Pickleball`) |
| `POST` | `/api/sports/update/{id}` | JWT | **Web + App** | Cập nhật môn thể thao / điểm tự khai của user |

**Response mẫu `GET /api/search?tab=match&sub_tab=all&keyword=&page=1&per_page=20`:**
```json
{
  "status": true,
  "message": "Tìm kiếm thành công",
  "data": {
    "data": [ /* Mảng item theo tab: ListMiniTournamentResource / ListTournamentResource / SearchPlayerResource / ClubResource / CourtResource */ ],
    "meta": {
      "current_page": 1,
      "last_page": 5,
      "per_page": 20,
      "total": 96
    }
  }
}
```
*(Khi truyền `map_mode=1`, `data` trả thêm `bounds: { north, south, east, west }` và `meta.map_mode = true`)*

---

### 1.5. Trang chủ, BXH hệ thống, Banner & Tài trợ

| Method | Endpoint | Auth | Phạm vi | Mô tả / Ghi chú |
|---|---|---|---|---|
| `GET\|POST` | `/api/home` | JWT | **Web + App** | Dữ liệu trang chủ (kèo gần bạn, giải nổi bật, thống kê nhanh) |
| `GET` | `/api/leaderboard` | JWT | **Web + App** | BXH người chơi & CLB toàn hệ thống (`scope`: `all`, `friends`, `club`, `top100`…) |
| `GET` | `/api/sponsors` | JWT | **Web + App** | Danh sách nhà tài trợ hiển thị trên Web/App |
| `POST` | `/api/banners/store` | JWT | **Chỉ App** | Upload/tạo banner |
| `GET` | `/api/promotion/recipients` | JWT | **Web + App** | Lấy danh sách người nhận tin quảng bá sự kiện |
| `POST` | `/api/promotion/send` | JWT | **Chỉ App** | Gửi thông báo quảng bá sự kiện |

---

### 1.6. Thông báo & Push Token

| Method | Endpoint | Auth | Phạm vi | Mô tả / Ghi chú |
|---|---|---|---|---|
| `GET\|POST` | `/api/user-notifications/index` | JWT | **Web + App** | Danh sách thông báo cá nhân của user (khuyến nghị dùng endpoint này) |
| `GET\|POST` | `/api/user-notifications/list` | JWT | **Chỉ App** | Alias của `/api/user-notifications/index` |
| `POST` | `/api/user-notifications/mark-as-read` | JWT | **Web + App** | Đánh dấu đã đọc 1 hoặc tất cả thông báo |
| `POST` | `/api/user-notifications/delete` | JWT | **Web + App** | Xoá thông báo |
| `GET\|POST` | `/api/notifications/index` | JWT | **Legacy** | Alias cũ của `/api/user-notifications/index` |
| `POST` | `/api/notifications/mark-as-read` | JWT | **Legacy** | Alias cũ |
| `POST` | `/api/notifications/delete` | JWT | **Legacy** | Alias cũ |
| `POST` | `/api/notifications/setting` | JWT | **Chỉ App** | Bật/tắt nhận push notification theo thiết bị |
| `POST` | `/api/device-token/sync` | JWT | **Chỉ App** | Đồng bộ FCM/APNs device token (mobile push) |
| `DELETE` | `/api/device-token/delete` | JWT | **Chỉ App** | Xoá device token khi đăng xuất trên mobile |

---

### 1.7. Chat, Hộp thư (Inbox) & Trợ lý AI (Chatbot)

| Method | Endpoint | Auth | Phạm vi | Mô tả / Ghi chú |
|---|---|---|---|---|
| `GET` | `/api/inbox` | JWT | **Web + App** | Danh sách hội thoại hợp nhất (DM, nhóm kèo, nhóm giải, CLB) |
| `GET` | `/api/inbox/unread-count` | JWT | **Web + App** | Tổng số tin nhắn chưa đọc (badge header) |
| `POST` | `/api/inbox/read-all` | JWT | **Web + App** | Đánh dấu đọc tất cả hội thoại |
| `GET` | `/api/inbox/strangers` | JWT | **Web + App** | Danh sách tin nhắn chờ từ người lạ |
| `POST` | `/api/chat/conversations/dm` | JWT | **Web + App** | Mở / tạo hội thoại 1-1 với `user_id` |
| `POST` | `/api/chat/conversations/group` | JWT | **Web + App** | Lấy hội thoại nhóm theo kèo / giải |
| `GET` | `/api/chat/conversations/{id}` | JWT | **Web + App** | Chi tiết hội thoại |
| `GET` | `/api/chat/conversations/{id}/messages` | JWT | **Web + App** | Danh sách tin nhắn phân trang cursor |
| `POST` | `/api/chat/conversations/{id}/messages` | JWT | **Web + App** | Gửi tin nhắn (text, ảnh, card kèo/giải) |
| `POST` | `/api/chat/conversations/{id}/read` | JWT | **Web + App** | Đánh dấu đã đọc hội thoại |
| `POST\|PUT\|PATCH` | `/api/chat/conversations/{id}/mute` | JWT | **Web + App** | Tắt/bật thông báo hội thoại |
| `GET\|POST\|DELETE` | `/api/chat/recent-searches` | JWT | **Web + App** | Lịch sử tìm kiếm người dùng trong chat |
| `DELETE` | `/api/chat/recent-searches/{targetUserId}` | JWT | **Web + App** | Xoá 1 mục lịch sử tìm kiếm chat |
| `POST` | `/api/chat/reports` | JWT | **Web + App** | Báo cáo tin nhắn / người dùng vi phạm |
| `GET\|POST` | `/api/send-message/mini-tournament/index/{tournamentId}` | JWT | **Web + App** | Lấy tin nhắn tab Chat trong trang chi tiết kèo |
| `POST` | `/api/send-message/mini-tournament/{tournamentId}` | JWT | **Web + App** | Gửi tin nhắn trong tab Chat của kèo |
| `GET\|POST` | `/api/messages/conversation/{userId}` | JWT | **Legacy** | Chat DM bản cũ (Web mới dùng `/api/chat/conversations/*`) |
| `POST` | `/api/messages/store` | JWT | **Legacy / Chỉ App** | Gửi tin nhắn DM bản cũ |
| `POST` | `/api/messages/mark-as-read/{senderId}` | JWT | **Legacy** | Đánh dấu đọc DM bản cũ |
| `GET` | `/api/chatbot/prompts` | Public | **Web + App** | Danh sách câu hỏi gợi ý cho Trợ lý AI Picki |
| `POST` | `/api/chatbot/message` | Public | **Web + App** | Gửi câu hỏi tới Trợ lý AI Picki (hỗ trợ hỏi hướng dẫn dùng web + tìm kèo/giải) |

**Response mẫu `GET /api/inbox` & `POST /api/chatbot/message`:**
```json
// GET /api/inbox
{
  "status": true,
  "data": {
    "conversations": [
      {
        "id": 88,
        "type": "dm",
        "title": "Trần B",
        "avatar_url": "https://...",
        "unread_count": 2,
        "is_muted": false,
        "last_message": { "id": 910, "content": "Tối nay ra sân nhé", "created_at": "2026-12-28T08:00:00Z" }
      }
    ]
  }
}

// POST /api/chatbot/message  (Body: { "message": "Làm sao nhập điểm?", "history": [] })
{
  "status": true,
  "data": {
    "reply": "Để nhập điểm và xác nhận kết quả...",
    "cards": [],
    "suggestions": ["Cách tạo kèo đấu trên web", "Tìm kèo hôm nay"]
  }
}
```

---

## PHẦN 2 — API KÈO ĐẤU (MINI TOURNAMENT)

### Các hằng số / Enum quan trọng của Kèo đấu
- **`status`**: `1 = draft` (Nháp), `2 = open` (Đang mở / Đã công bố), `3 = closed` (Đã kết thúc), `4 = cancelled` (Đã huỷ).
- **`play_mode`**: `1 = Giải trí` (`casual`), `2 = Thi đấu` (`competition`), `3 = Luyện tập` (`practice`). Response trả kèm `play_mode_text`.
- **`format`**: `1 = Đánh đơn`, `2 = Đánh đôi`, `3 = Đôi nam`, `4 = Đôi nữ`, `5 = Đôi nam nữ`. Response trả kèm `format_text`.
- **`match_format`**: `standard` (Tiêu chuẩn), `partner_rotation` (Xoay vòng partner), `mixed_gender` (Mix nam nữ), `rank_pairing` (Ghép hạng A/B).
- **`session_status`**: `null`, `pending_group`, `ready`, `ongoing`, `finished`.
- **Cờ bảo vệ & rating trong `MiniTournamentResource`:**
  - `can_edit`, `can_delete`, `deletion_block_reason`: quyền sửa/xoá theo `EventEditGuardService` (không tính payment tự động của admin).
  - `has_guest`, `is_rated`: xác định kèo có khách hay không và có tính điểm rating không.

---

### 2.1. CRUD Kèo đấu, Kèo CLB, Chuỗi lặp lại & Mẫu kèo

| Method | Endpoint | Auth | Phạm vi | Mô tả / Ghi chú |
|---|---|---|---|---|
| `GET\|POST` | `/api/mini-tournaments/index` | JWT | **Web + App** | Danh sách kèo đấu (ưu tiên dùng `/api/search?tab=match` cho trang tìm kiếm) |
| `GET\|POST` | `/api/mini-tournaments/search` | JWT | **Legacy** | Tìm kiếm kèo cũ (ưu tiên `/api/search?tab=match`) |
| `GET` | `/api/mini-tournaments/{id}` | JWT | **Web + App** | Chi tiết 1 kèo đấu (`MiniTournamentResource`) |
| `POST` | `/api/mini-tournaments/store` | JWT | **Web + App** | Tạo kèo đấu mới (`multipart/form-data` hỗ trợ `poster`, `qr_code_url`, `recurring_schedule`, tự sync QR/poster cho toàn bộ chuỗi) |
| `POST` | `/api/mini-tournaments/update/{id}` | JWT | **Web + App** | Cập nhật kèo đấu (hỗ trợ `edit_scope: this_occurrence \| entire_series`; tự khởi tạo `recurrence_series_id` khi edit thành lặp lại) |
| `POST` | `/api/mini-tournaments/delete/{id}` | JWT | **Web + App** | Huỷ / xoá kèo đấu (bị chặn nếu đã có người chơi khác nộp tiền hoặc đã có kết quả trận) |
| `POST` | `/api/mini-tournaments/{tournamentId}/recurrence-series/cancel` | JWT | **Web + App** | Huỷ toàn bộ chuỗi kèo lặp lại (xoá cả kèo đã qua giờ nếu chưa có trận nào) |
| `POST` | `/api/clubs/{clubId}/mini-tournaments` | JWT | **Web + App** | Tạo kèo đấu gắn CLB (hỗ trợ `use_club_fund`, `included_in_club_fund`, QR ví chung CLB) |
| `PUT\|PATCH` | `/api/clubs/{clubId}/mini-tournaments/{miniTournamentId}` | JWT | **Web + App** | Cập nhật kèo đấu của CLB |
| `GET` | `/api/mini-tournament-templates` | JWT | **Web + App** | Danh sách mẫu kèo đã lưu của user |
| `POST` | `/api/mini-tournament-templates` | JWT | **Web + App** | Lưu 1 cấu hình kèo thành mẫu |
| `POST` | `/api/mini-tournament-templates/{id}` | JWT | **Chỉ App** | Cập nhật mẫu kèo |
| `DELETE` | `/api/mini-tournament-templates/{id}` | JWT | **Chỉ App** | Xoá mẫu kèo |

**Response mẫu `GET /api/mini-tournaments/{id}` / `store` / `update` (`MiniTournamentResource`):**
```json
{
  "status": true,
  "data": {
    "id": 1343,
    "club_id": 555,
    "poster": "https://picki.vn/storage/posters/...",
    "name": "Kèo giao lưu tối thứ 5",
    "description": "Đánh vui vẻ nâng trình",
    "sport": { "id": 1, "name": "Pickleball" },
    "play_mode": 1,
    "play_mode_text": "Giải trí",
    "format": 2,
    "format_text": "Đánh đôi",
    "start_time": "2026-12-28T19:00:00",
    "end_time": "2026-12-28T21:00:00",
    "duration": 120,
    "competition_location": { "id": 10, "name": "ACE Pickleball Club", "address": "Hải Phòng", "latitude": 20.84, "longitude": 106.68 },
    "is_private": false,
    "status": 2,
    "status_text": "Đang mở",
    "is_completed": false,
    "can_edit": true,
    "can_delete": true,
    "delete_block_reason": null,
    "has_fee": true,
    "auto_split_fee": false,
    "fee_amount": 100000,
    "fee_per_person": 100000,
    "qr_code_url": "https://picki.vn/storage/qr_codes/...",
    "use_club_fund": false,
    "included_in_club_fund": false,
    "max_players": 8,
    "min_rating": 2.0,
    "max_rating": 4.0,
    "has_guest": false,
    "is_rated": false,
    "gender": 3,
    "gender_text": "Hỗn hợp",
    "apply_rule": true,
    "set_number": 1,
    "base_points": 11,
    "points_difference": 1,
    "max_points": 11,
    "allow_cancellation": true,
    "auto_approve": false,
    "match_format": "standard",
    "session_status": "ongoing",
    "is_session_started": true,
    "can_update_match_format": true,
    "recurring_schedule": { "period": "weekly", "week_days": [4] },
    "recurrence_series_id": "550e8400-e29b-41d4-a716-446655440000",
    "recurrence_series_cancelled_at": null,
    "is_joined": true,
    "has_invitation": false,
    "main_phone": "0912345678",
    "staff": { "organizer": [], "staff": [], "referee": [] },
    "participants": [ /* MiniParticipantResource[] */ ],
    "matches": [ /* MiniMatchResource[] */ ]
  }
}
```

---

### 2.2. Quản lý Người tham gia (Participants), Mời & Check-in

| Method | Endpoint | Auth | Phạm vi | Mô tả / Ghi chú |
|---|---|---|---|---|
| `GET\|POST` | `/api/mini-participants/index/{miniTournamentId}` | JWT | **Web + App** | Danh sách người tham gia kèo |
| `POST` | `/api/mini-participants/join/{miniTournamentId}` | JWT | **Web + App** | User tự đăng ký tham gia kèo |
| `POST` | `/api/mini-participants/invite/{miniTournamentId}` | JWT | **Web + App** | Mời người chơi (`user_ids[]`, `club_guest_profile_ids[]`, `is_invite_around`) |
| `POST` | `/api/mini-participants/invite-friends/{miniTournamentId}` | JWT | **Chỉ App** | Mời nhanh danh sách bạn bè |
| `POST` | `/api/mini-participants/accept/{participantId}` | JWT | **Web + App** | User chấp nhận lời mời vào kèo |
| `POST` | `/api/mini-participants/decline/{participantId}` | JWT | **Web + App** | User từ chối lời mời |
| `POST` | `/api/mini-participants/confirm/{participantId}` | JWT | **Web + App** | BTC duyệt yêu cầu tham gia của 1 user |
| `POST` | `/api/mini-participants/confirm-all` | JWT | **Web + App** | BTC duyệt tất cả yêu cầu chờ |
| `POST` | `/api/mini-participants/{miniTournamentId}/participants/{participantId}/admin-confirm` | JWT | **Web + App** | BTC xác nhận tham gia thay user |
| `POST` | `/api/mini-tournaments/{miniTournamentId}/participants/{participantId}/admin-confirm` | JWT | **Web + App** | Alias của endpoint trên |
| `POST` | `/api/mini-participants/delete/{participantId}` | JWT | **Web + App** | Xoá 1 người tham gia / rời kèo |
| `POST` | `/api/mini-participants/delete-all` | JWT | **Web + App** | Xoá tất cả người tham gia |
| `POST` | `/api/mini-participants/delete-staff/{staffId}` | JWT | **Web + App** | Gỡ 1 thành viên BTC khỏi kèo |
| `POST` | `/api/mini-participants/self/check-in/{miniTournamentId}` | JWT | **Web + App** | User tự check-in có mặt |
| `POST` | `/api/mini-participants/self/absent/{miniTournamentId}` | JWT | **Web + App** | User tự báo vắng |
| `POST` | `/api/mini-tournaments/{miniTournamentId}/participants/{participantId}/mark-check-in` | JWT | **Web + App** | BTC check-in hộ 1 người |
| `POST` | `/api/mini-tournaments/{miniTournamentId}/participants/mark-check-in-all` | JWT | **Web + App** | BTC check-in toàn bộ |
| `POST` | `/api/mini-tournaments/{miniTournamentId}/participants/{participantId}/mark-absent` | JWT | **Web + App** | BTC đánh dấu vắng 1 người |
| `POST` | `/api/mini-tournaments/{miniTournamentId}/participants/mark-absent-all` | JWT | **Chỉ App** | BTC đánh dấu vắng tất cả chưa check-in |
| `POST` | `/api/mini-tournaments/{id}/mark-absent-player` | JWT | **Web + App** | Đánh dấu vắng người chơi trong phiên đang chạy (cập nhật lại lịch) |
| `POST` | `/api/mini-tournaments/{miniTournamentId}/participants/{participantId}/modify-avatar` | JWT | **Web + App** | Chụp/cập nhật ảnh tạm thời cho VĐV trong kèo |
| `POST` | `/api/mini-tournaments/{miniTournamentId}/participants/{participantId}/modify-score` | JWT | **Chỉ App** | Chỉnh điểm trình tạm thời cho VĐV trong kèo (phục vụ chia cặp) |
| `POST` | `/api/mini-tournaments/{miniTournamentId}/participants/{participantId}/modify-gender` | JWT | **Chỉ App** | Chỉnh giới tính tạm thời (đặc biệt cho Guest trước khi gợi ý trận) |

**Response mẫu 1 phần tử `MiniParticipantResource` (trả về trong `participants[]` và các API `join`/`confirm`/`accept`):**
```json
{
  "id": 901,
  "is_confirmed": true,
  "self_confirmed": true,
  "is_invited": false,
  "payment_status": "confirmed",
  "payment_status_label": "Đã thanh toán",
  "joined_at": "28-12-2026",
  "is_guest": false,
  "is_absent": false,
  "checked_in_at": "28-12-2026 18:55",
  "is_declined": false,
  "player_group": "a",
  "modified_score": null,
  "modify_gender": null,
  "effective_score": 3.25,
  "played_matches": 2,
  "user": { "id": 12, "full_name": "Nguyễn Văn A", "avatar_url": "https://...", "gender": 1, "is_guest": false }
}
```
*(Nếu `is_guest = true`, có thêm `guest_name`, `guest_phone`, `guest_avatar`, `guarantor_user_id`, `guarantor_name`, `estimated_level`, `is_pending_confirmation`)*

---

### 2.3. Quản lý Khách mời (Guest) trong kèo

| Method | Endpoint | Auth | Phạm vi | Mô tả / Ghi chú |
|---|---|---|---|---|
| `GET` | `/api/mini-tournaments/{id}/guests` | JWT | **Web + App** | Danh sách khách mời trong kèo |
| `POST` | `/api/mini-tournaments/{id}/guests` | JWT | **Web + App** | Thêm khách mời vào kèo (kèm người bảo lãnh `guarantor_user_id`, `estimated_level`) |
| `POST` | `/api/mini-tournaments/{id}/guests/confirm/{participantId}` | JWT | **Web + App** | BTC duyệt khách mời do VĐV bảo lãnh thêm vào |
| `GET` | `/api/mini-tournaments/{id}/guarantor-candidates` | JWT | **Web + App** | Danh sách VĐV có thể làm người bảo lãnh |
| `GET` | `/api/mini-tournaments/{id}/guaranteed-guests` | JWT | **Web + App** | Danh sách khách mời do user hiện tại bảo lãnh |
| `GET` | `/api/mini-tournaments/{id}/guarantor-guests/{userId}` | JWT | **Chỉ App** | Danh sách khách mời do `userId` bảo lãnh |
| `POST` | `/api/mini-tournaments/{id}/guests/{participantId}/mark-check-in` | JWT | **Web + App** | BTC check-in cho khách |
| `POST` | `/api/mini-tournaments/{id}/guests/{participantId}/mark-absent` | JWT | **Web + App** | BTC báo vắng cho khách |
| `POST` | `/api/mini-tournaments/{id}/guests/{participantId}/guarantor-check-in` | JWT | **Chỉ App** | Người bảo lãnh check-in hộ cho khách của mình |

---

### 2.4. Quản lý Ban tổ chức (Staff) của kèo

| Method | Endpoint | Auth | Phạm vi | Mô tả / Ghi chú |
|---|---|---|---|---|
| `POST` | `/api/mini-tournament-staff/add/{tournamentId}` | JWT | **Chỉ App** | Thêm staff/trọng tài cho kèo (Web đang gán qua `updateRole`) |
| `PATCH` | `/api/mini-tournament-staff/update/{tournamentId}` | JWT | **Web + App** | Đổi vai trò (Organizer / Referee / Player) trong kèo |
| `DELETE` | `/api/mini-tournament-staff/{tournamentId}/{staffId}` | JWT | **Chỉ App** | Gỡ staff (Web đang dùng `/api/mini-participants/delete-staff/{staffId}`) |

---

### 2.5. Thu tiền & Thanh toán kèo

| Method | Endpoint | Auth | Phạm vi | Mô tả / Ghi chú |
|---|---|---|---|---|
| `GET` | `/api/mini-tournaments/{id}/payments` | JWT | **Web + App** | Danh sách trạng thái đóng tiền của tất cả thành viên |
| `GET\|POST` | `/api/mini-tournaments/{id}/my-payment` | JWT | **Web + App** | Xem khoản đóng tiền & mã QR của bản thân (hoặc gửi biên lai) |
| `POST` | `/api/mini-tournaments/{id}/pay` | JWT | **Chỉ App** | Nộp biên lai thanh toán (`multipart/form-data` với `receipt_image`) |
| `POST` | `/api/mini-tournaments/{id}/payments/confirm/{participant_id}` | JWT | **Web + App** | BTC duyệt biên lai đã nộp |
| `POST` | `/api/mini-tournaments/{id}/payments/reject/{participant_id}` | JWT | **Web + App** | BTC từ chối biên lai |
| `POST` | `/api/mini-tournaments/{id}/payments/{participant_id}/mark-paid` | JWT | **Web + App** | BTC đánh dấu đã đóng tiền trực tiếp (không cần biên lai) |
| `POST` | `/api/mini-tournaments/{id}/payments/mark-paid-all` | JWT | **Web + App** | BTC đánh dấu đã đóng tiền hàng loạt (`participant_ids[]`) |
| `POST` | `/api/mini-tournaments/{id}/payments/remind/{participant_id}` | JWT | **Web + App** | Nhắc đóng tiền 1 người |
| `POST` | `/api/mini-tournaments/{id}/payments/remind-all` | JWT | **Web + App** | Nhắc đóng tiền tất cả người chưa đóng |

**Response mẫu `GET /api/mini-tournaments/{id}/payments` (`MiniParticipantPaymentResource[]`):**
```json
{
  "status": true,
  "data": [
    {
      "id": 412,
      "mini_tournament_id": 1343,
      "participant_id": 901,
      "user_id": 12,
      "amount": 100000,
      "status": "confirmed",
      "status_text": "Đã xác nhận",
      "receipt_image": "https://picki.vn/storage/receipts/...",
      "note": "CK Vietcombank",
      "admin_note": null,
      "paid_at": "2026-12-28T10:00:00Z",
      "confirmed_at": "2026-12-28T10:05:00Z",
      "confirmed_by": 5,
      "is_guest": false,
      "guarantor_id": null,
      "user": { "id": 12, "full_name": "Nguyễn Văn A", "avatar_url": "https://..." }
    }
  ]
}
```

---

### 2.6. Trận đấu kèo, Chấm điểm, Gợi ý cặp, Phiên & BXH kèo

| Method | Endpoint | Auth | Phạm vi | Mô tả / Ghi chú |
|---|---|---|---|---|
| `GET\|POST` | `/api/mini-matches/index/{miniTournamentId}` | JWT | **Web + App** | Danh sách trận đấu trong kèo |
| `GET` | `/api/mini-matches/{matchId}` | JWT | **Web + App** | Chi tiết 1 trận trong kèo |
| `POST` | `/api/mini-matches/store/{miniTournamentId}` | JWT | **Web + App** | Tạo trận mới trong kèo |
| `POST` | `/api/mini-matches/save/{miniTournamentId}` | JWT | **Web + App** | Tạo & lưu điểm trận trong 1 bước |
| `POST` | `/api/mini-matches/update/{matchId}` | JWT | **Web + App** | Cập nhật thông tin / điểm số trận |
| `DELETE\|POST` | `/api/mini-matches/delete` | JWT | **Web + App** | Xoá trận trong kèo |
| `POST` | `/api/mini-matches/add-set/{matchId}` | JWT | **Web + App** | Thêm / cập nhật điểm từng set |
| `DELETE` | `/api/mini-matches/delete-set/{matchId}/{setNumber}` | JWT | **Chỉ App** | Xoá 1 set điểm |
| `POST` | `/api/mini-matches/confirm-result/{matchId}` | JWT | **Web + App** | Xác nhận kết quả trận (tính VNDUPR nếu `is_rated = true`) |
| `GET` | `/api/mini-matches/{matchId}/generate-qr` | JWT | **Chỉ App** | Sinh mã QR để đối thủ quét xác nhận kết quả trận |
| `GET\|POST` | `/api/mini-matches/list-match` | JWT | **Chỉ App** | Danh sách các trận kèo liên quan đến user |
| `GET\|POST` | `/api/mini-tournaments/{miniTournamentId}/mini-matches/assigned-courts` | JWT | **Web + App** | Danh sách số sân đang có trận |
| `POST` | `/api/match-suggestions/mini-tournaments/{miniTournamentId}/generate` | JWT | **Web + App** | Gợi ý cặp đấu thông minh (cân trình, giới tính, xoay vòng) |
| `POST` | `/api/match-suggestions/mini-tournaments/{miniTournamentId}/regenerate` | JWT | **Web + App** | Đổi gợi ý cặp đấu khác (không lặp lại phương án vừa thử) |
| `GET` | `/api/mini-tournaments/{miniTournamentId}/player-pairs` | JWT | **Web + App** | Danh sách cặp cố định (fixed pairs) trong kèo |
| `POST` | `/api/mini-tournaments/{miniTournamentId}/player-pairs` | JWT | **Web + App** | Tạo cặp cố định |
| `DELETE` | `/api/mini-tournaments/{miniTournamentId}/player-pairs/{pairId}` | JWT | **Web + App** | Xoá cặp cố định |
| `PUT` | `/api/mini-tournaments/{id}/start-session` | JWT | **Web + App** | Bắt đầu phiên thi đấu (sinh lịch xoay vòng / mix / ghép hạng A-B) |
| `GET` | `/api/mini-tournaments/{id}/schedule` | JWT | **Web + App** | Lấy lịch thi đấu theo vòng của phiên kèo |
| `GET` | `/api/mini-tournaments/{id}/leaderboard` | JWT | **Web + App** | BXH kèo (tất cả VĐV đã `is_confirmed = true`, không cần chờ đóng tiền) |
| `GET` | `/api/live-score/mini/{matchId}` | Public | **Web + App** | Màn chiếu điểm trực tiếp (không cần đăng nhập) |
| `POST` | `/api/mini-tournament-notifications/subscribe/{miniTournamentId}` | JWT | **Chỉ App** | Bật nhận thông báo push riêng cho 1 kèo |
| `POST` | `/api/mini-tournament-notifications/unsubscribe/{miniTournamentId}` | JWT | **Chỉ App** | Tắt nhận thông báo push riêng cho 1 kèo |

**Response mẫu `GET /api/mini-matches/{matchId}` (`MiniMatchResource`) & `GET /api/mini-tournaments/{id}/leaderboard`:**
```json
// MiniMatchResource
{
  "status": true,
  "data": {
    "id": 771,
    "name": "Trận 1",
    "mini_tournament_id": 1343,
    "round_number": 1,
    "court_number": 2,
    "status": "completed",
    "is_bye": false,
    "team_win_id": 301,
    "team1_confirm": true,
    "team2_confirm": true,
    "disable_scoring": false,
    "team1": { "id": 301, "name": "Đội 1", "members": [{ "user_id": 12, "full_name": "Nguyễn Văn A" }] },
    "team2": { "id": 302, "name": "Đội 2", "members": [{ "user_id": 15, "full_name": "Trần B" }] },
    "results_by_sets": {
      "set1": [
        { "id": 1, "team_id": 301, "score": 11, "status": "approved" },
        { "id": 2, "team_id": 302, "score": 8, "status": "approved" }
      ]
    }
  }
}

// GET /api/mini-tournaments/{id}/leaderboard
{
  "status": true,
  "data": {
    "leaderboard": [
      {
        "rank": 1,
        "participant_id": 901,
        "user_id": 12,
        "name": "Nguyễn Văn A",
        "player_group": "a",
        "total_matches": 3,
        "wins": 3,
        "losses": 0,
        "win_rate": 100,
        "points_for": 33,
        "points_against": 21,
        "point_diff": 12,
        "avg_point_diff": 4.0
      }
    ]
    // Khi match_format = "rank_pairing" trả thêm: "group_a_leaderboard": [...], "group_b_leaderboard": [...]
  }
}
```

---

### 2.7. Trận nhanh (Quick Match) & Trận tự do (Free Match)

| Method | Endpoint | Auth | Phạm vi | Mô tả / Ghi chú |
|---|---|---|---|---|
| `POST` | `/api/quick-matches` | JWT | **Web + App** | Tạo trận nhanh ngoài kèo |
| `GET` | `/api/quick-matches/{id}` | JWT | **Web + App** | Chi tiết trận nhanh |
| `PUT` | `/api/quick-matches/{id}/score` | JWT | **Web + App** | Nhập điểm trận nhanh |
| `GET` | `/api/quick-matches/qr/{qr_code}` | JWT | **Web + App** | Quét mã QR tham gia / xem trận nhanh |
| `POST` | `/api/quick-matches/confirm/{qr_code}` | JWT | **Web + App** | Xác nhận kết quả trận nhanh qua QR |
| `GET` | `/api/free-matches` | JWT | **Web + App** | Danh sách trận tự do (bảng điểm trọng tài ngoài giải) |
| `POST` | `/api/free-matches` | JWT | **Web + App** | Tạo trận tự do mới |
| `PATCH` | `/api/free-matches/{id}` | JWT | **Web + App** | Cập nhật điểm trận tự do |

**Response mẫu `GET /api/quick-matches/{id}` (`QuickMatchResource`):**
```json
{
  "status": true,
  "data": {
    "id": 55,
    "name": "Trận nhanh sân 2",
    "match_type": "double",
    "status": "completed",
    "winner": "team_a",
    "team_a": { "user_ids": [12, 13], "team_name": "An & Bình", "users": [] },
    "team_b": { "user_ids": [14, 15], "team_name": "Cường & Dũng", "users": [] },
    "score": { "team_a": [11], "team_b": [7] },
    "qr_code_url": "https://picki.vn/api/quick-matches/confirm/ABC123"
  }
}
```

---

## PHẦN 3 — TỔNG HỢP NHANH CÁC API "CHỈ APP ĐANG DÙNG"

Team dựng Web mới **không cần triển khai ở Phase 1** các nhóm sau:

1. **Xác thực Mobile Native & Sinh trắc học:**
   - `POST /api/auth/google`, `POST /api/auth/facebook`, `POST /api/auth/apple` *(Web dùng flow `/redirect` + `/callback`)*
   - Toàn bộ `/api/auth/biometric/*` (`register`, `challenge`, `login`, `list`, `delete`)
2. **Mobile Push Notification:**
   - `POST /api/device-token/sync`, `DELETE /api/device-token/delete`
   - `POST /api/notifications/setting`
   - `POST /api/mini-tournament-notifications/subscribe/{id}` & `unsubscribe/{id}`
3. **Thống kê & Tiện ích riêng trên Mobile:**
   - `GET /api/search/quick` *(Web dùng `/api/search`)*
   - `GET /api/user/matches/dataset` *(biểu đồ mobile)*
   - `GET /api/partners`, `GET /api/opponents`
   - `POST /api/score-verifications` *(nộp bằng chứng SPCN/DUPR)*
   - `POST /api/user/change-email`, `verify-change-email`, `resend-change-email-otp`
   - `GET /api/user/{id}/clubs`
   - `GET /api/competition-locations/{id}/home-clubs`, `POST .../toggle-save`, `GET /api/competition-location-yards`
4. **Thao tác phụ của Kèo trên App:**
   - `POST /api/mini-participants/invite-friends/{id}` *(Web dùng `/api/mini-participants/invite/{id}`)*
   - `POST /api/mini-tournaments/{id}/participants/mark-absent-all`
   - `POST /api/mini-tournaments/{id}/participants/{pid}/modify-score` & `modify-gender`
   - `GET /api/mini-tournaments/{id}/guarantor-guests/{userId}`, `POST .../guarantor-check-in`
   - `POST /api/mini-tournaments/{id}/pay` *(Web đang dùng `/my-payment`)*
   - `DELETE /api/mini-matches/delete-set/{matchId}/{setNumber}`, `GET /api/mini-matches/{matchId}/generate-qr`, `GET /api/mini-matches/list-match`
   - `POST /api/mini-tournament-staff/add/{id}`, `DELETE /api/mini-tournament-staff/{id}/{staffId}`
   - `POST /api/mini-tournament-templates/{id}`, `DELETE /api/mini-tournament-templates/{id}`

---

## PHẦN 4 — Tài liệu chi tiết kèm theo trong repo `docs/`

Khi cần payload request/response chi tiết cho từng module, team Web xem trực tiếp các spec sẵn có:
- **Search V2 (Kèo, Sân, User, CLB):** `docs/search-user-api.md`, `docs/search-court-api.md`, `docs/search-club-api.md`, `docs/map-provider-goong.md`
- **Kèo đấu — Phiên, Gợi ý trận, Staff, Guest:** `docs/mini-match-session-api.md`, `docs/mini-match-features-api.md`, `docs/match-suggestion-api.md`, `docs/mini-tournament-staff-api.md`, `docs/guest-api-mobile.md`
- **Chat & Inbox:** `docs/chat-inbox-mobile-api.md`
- **Huy hiệu & Cài đặt user:** `docs/badge_system.md`, `docs/user-settings-and-biometrics-api.md`
- **Trận nhanh & Livescore:** `docs/quick-matches-api.md`, `docs/livescore-api.md`
- **OpenAPI Spec tổng:** `GET /api/docs.openapi`
- *(Các phần Phase sau — Giải đấu, MLP, Rally, Điều phối/TV, CLB v4 — đã có sẵn tài liệu riêng trong `docs/mlp-tournament-api.md`, `docs/rally-score-api.md`, `docs/dispatch-and-tv-api.md`, `docs/club-v4-api.md`.)*
