# Đồng bộ Output API sang `ResponseHelper` — Hướng dẫn cập nhật Mobile App

Tài liệu tổng hợp toàn bộ các API trước đây trả về `response()->json(...)` rời rạc đã được đồng bộ về chuẩn **`App\Helpers\ResponseHelper`**, kèm sự thay đổi **Before → After** của từng endpoint để team Mobile đối chiếu và cập nhật.

---

## 1. Chuẩn Output thống nhất (`ResponseHelper`)

### Thành công — `ResponseHelper::success($data, $message, $code, $meta)`
```json
{
  "status": true,
  "message": "Success",
  "data": { },
  "meta": null
}
```

### Lỗi — `ResponseHelper::error($message, $code, $errors)`
```json
{
  "status": false,
  "message": "Thông báo lỗi",
  "errors": []
}
```

---

## 2. Bảng tổng hợp nhanh mức độ ảnh hưởng Mobile

| Mức độ | Nhóm API | Điểm thay đổi chính |
| --- | --- | --- |
| **Cần sửa ở App** | **Match Suggestions** (`generate`, `regenerate`) | Lỗi đổi `success: false` → `status: false`; trường hợp `match === null` (422) đổi `data` → `errors`; thành công thêm `status`, `message`, `meta` bọc ngoài `data` |
| **Cần sửa ở App** | **Public Live Score** (`/api/live-score/{type}/{matchId}`) | Đổi `success: true/false` → `status: true/false`; field `type` (`"tournament"` / `"mini"`) chuyển vào `meta.type` |
| **Cần sửa ở App** | **Chatbot AI** (`/api/chatbot/message`, `/prompts`) | Đổi `success: true` → `status: true`; nhánh fallback 200 khi AI lỗi đổi `success: false` → `status: true` + `meta.is_fallback: true` (vẫn giữ `data.reply`, `data.cards`, `data.suggestions`) |
| **Tương thích ngược** | **User Badges** (`/api/user/{id}/badges`, `/featured`, `/avatar`, `/primary`) | Vẫn giữ nguyên key `data`, `message` và HTTP status; chỉ bổ sung `status`, `meta`, `errors` |
| **Tương thích ngược** | **Club Suggest** (`/api/clubs/suggest`) | Vẫn giữ nguyên `data` và `meta.total`; bổ sung `status`, `message` (lỗi 401 thêm `status: false`, `errors: []`) |
| **Tương thích ngược** | **User Match Stats** (`/api/user/matches/dataset`) | Nhánh rỗng `data: []` nay trả đủ `status: true`, `message`, `meta` giống nhánh có dữ liệu |
| **Tương thích ngược** | **Join Tournament** (`/api/participants/join/{tournamentId}`) | Lỗi 422 "Bạn đã tham gia giải này." bổ sung `status: false`, `errors: []` |
| **Chỉ Web Admin** | **Admin Badges & Badge Types** (`/api/admin/badges*`, `/api/admin/badge-types*`) | Mobile không dùng; vẫn giữ nguyên `data`, `meta`, `message`, bổ sung `status`, `errors` |

---

## 3. Chi tiết thay đổi từng API (Before → After)

### 3.1. Match Suggestions (`MatchSuggestionController`) — **Cần kiểm tra/sửa ở App**

- `POST /api/match-suggestions/mini-tournaments/{miniTournamentId}/generate`
- `POST /api/match-suggestions/mini-tournaments/{miniTournamentId}/regenerate`

#### Thành công (`200 OK`)
- **Before (trả thẳng `MatchSuggestionResource`):**
```json
{
  "data": { "match": { ... }, "meta": { ... } }
}
```
- **After (`ResponseHelper::success`):**
```json
{
  "status": true,
  "message": "Tạo gợi ý trận đấu thành công",
  "data": { "match": { ... }, "meta": { ... } },
  "meta": null
}
```
> Key `data` vẫn giữ nguyên vị trí. Nếu App chỉ đọc `json['data']` thì không bị lệch.

#### Lỗi `422` khi không tạo được trận (`suggestion->match === null`)
- **Before:**
```json
{
  "success": false,
  "message": "Không tạo được trận gợi ý.",
  "data": { "match": null, "error_message": "..." }
}
```
- **After (`ResponseHelper::error`):**
```json
{
  "status": false,
  "message": "Không tạo được trận gợi ý.",
  "errors": { "match": null, "error_message": "..." }
}
```
> **Lưu ý cho App:** đổi check `success` → `status`; payload chi tiết lỗi (nếu App có đọc) chuyển từ `data` → `errors`.

#### Lỗi `422` khác (`mini_tournament_id không khớp`, `Session chưa bắt đầu`, `InvalidArgumentException`)
- **Before:** `{ "success": false, "message": "..." }`
- **After:** `{ "status": false, "message": "...", "errors": [] }`

---

### 3.2. Public Live Score (`PublicLiveScoreController`) — **Cần sửa ở App (nếu App có gọi)**

- `GET /api/live-score/{type}/{matchId}` (`type` = `tournament` | `mini`)

#### Thành công (`200 OK`)
- **Before:**
```json
{
  "success": true,
  "data": { "id": 123, "team1": { ... }, "team2": { ... }, "sets": [ ... ] },
  "type": "tournament"
}
```
- **After (`ResponseHelper::success`):**
```json
{
  "status": true,
  "message": "Success",
  "data": { "id": 123, "team1": { ... }, "team2": { ... }, "sets": [ ... ] },
  "meta": {
    "type": "tournament"
  }
}
```
> **Lưu ý cho App:** đổi check `res.success` → `res.status`; nếu đọc loại trận thì đọc `res.meta.type` thay vì `res.type`.

#### Lỗi (`400` / `404`)
- **Before:** `{ "success": false, "message": "Không tìm thấy trận đấu" }`
- **After:** `{ "status": false, "message": "Không tìm thấy trận đấu", "errors": [] }`

---

### 3.3. Chatbot AI (`ChatbotController`) — **Cần kiểm tra ở App (nếu App có dùng Chatbot)**

- `POST /api/chatbot/message`
- `GET /api/chatbot/prompts`

#### Thành công (`200 OK`)
- **Before:**
```json
{
  "success": true,
  "data": { "reply": "...", "cards": [], "suggestions": [] }
}
```
- **After:**
```json
{
  "status": true,
  "message": "Success",
  "data": { "reply": "...", "cards": [], "suggestions": [] },
  "meta": null
}
```

#### Fallback khi AI lỗi (`POST /api/chatbot/message`, vẫn trả `200 OK` để UI hiển thị tin nhắn fallback)
- **Before:**
```json
{
  "success": false,
  "message": "Đã xảy ra sự cố khi kết nối tới trợ lý AI. Vui lòng thử lại sau giây lát.",
  "data": { "reply": "Xin lỗi...", "cards": [], "suggestions": [...] }
}
```
- **After:**
```json
{
  "status": true,
  "message": "Đã xảy ra sự cố khi kết nối tới trợ lý AI. Vui lòng thử lại sau giây lát.",
  "data": { "reply": "Xin lỗi...", "cards": [], "suggestions": [...] },
  "meta": {
    "is_fallback": true
  }
}
```
> **Lưu ý cho App:** nếu App chỉ đọc `res.data.reply` / `cards` / `suggestions` thì không ảnh hưởng; nếu có check cờ fallback thì check `res.meta?.is_fallback === true` thay vì `res.success === false`.

---

### 3.4. User Badges (`Api\BadgeController`) — **Tương thích ngược**

- `GET /api/user/{id}/badges`
  - **Before:** `{ "data": [ ... ] }`
  - **After:** `{ "status": true, "message": "Success", "data": [ ... ], "meta": null }`
- `PUT /api/user/badges/featured`
- `PUT /api/user/badges/avatar`
- `PUT /api/user/badges/primary`
  - **Before (200):** `{ "message": "Featured badges updated successfully" }`
  - **After (200):** `{ "status": true, "message": "Featured badges updated successfully", "data": [], "meta": null }`
  - **Before (403):** `{ "message": "Invalid badge selection" }`
  - **After (403):** `{ "status": false, "message": "Invalid badge selection", "errors": [] }`

---

### 3.5. Club Suggest (`ClubSuggestController`) — **Tương thích ngược**

- `GET /api/clubs/suggest`
  - **Before (200):** `{ "data": [ ... ], "meta": { "total": 10 } }`
  - **After (200):** `{ "status": true, "message": "Success", "data": [ ... ], "meta": { "total": 10 } }`
  - **Before (401):** `{ "message": "Unauthorized" }`
  - **After (401):** `{ "status": false, "message": "Unauthorized", "errors": [] }`

---

### 3.6. User Match Stats (`UserMatchStatsController`) — **Tương thích ngược**

- `GET /api/user/matches/dataset` (nhánh user chưa có lịch sử trận)
  - **Before (200):** `{ "data": [] }`
  - **After (200):** `{ "status": true, "message": "Lấy dữ liệu thành công", "data": [], "meta": null }`
  *(Nhánh có dữ liệu trước đó đã dùng sẵn `ResponseHelper::success`.)*

---

### 3.7. Join Tournament (`ParticipantController::join`) — **Tương thích ngược**

- `POST /api/participants/join/{tournamentId}` (trường hợp đã tham gia — `422`)
  - **Before (422):** `{ "message": "Bạn đã tham gia giải này." }`
  - **After (422):** `{ "status": false, "message": "Bạn đã tham gia giải này.", "errors": [] }`

---

### 3.8. Admin Badges & Badge Types (Chỉ Web Admin)

- `GET/POST/PUT/DELETE /api/admin/badges*` (`AdminBadgeController`)
- `POST /api/admin/users/{id}/badges`, `DELETE /api/admin/users/{id}/badges/{code}` (`AdminBadgeController`)
- `GET/POST/PUT/DELETE /api/admin/badge-types*` (`AdminBadgeTypeController`)
  - Toàn bộ đã chuyển sang `ResponseHelper::success(...)` (giữ nguyên HTTP `201` cho tạo mới, giữ nguyên `data` và `meta` phân trang) và `ResponseHelper::error(..., 400)`.

---

## 4. Checklist nhanh cho Dev Mobile

1. Search trong codebase Mobile các chỗ check `response.success` ở 3 màn/service: **Match Suggestions**, **Public Live Score**, **Chatbot** → đổi sang `response.status` (hoặc `response.status ?? response.success`).
2. Ở **Match Suggestions**: khi nhận HTTP `422` và cần đọc `error_message` / object gợi ý lỗi, đọc từ `response.errors` (và `response.message`).
3. Ở **Public Live Score** (nếu Mobile có gọi): đọc `response.meta.type` thay cho `response.type`.
4. Các API còn lại (**Badges**, **Club Suggest**, **User Match Stats**, **Join Tournament**) đều giữ nguyên `data`, `meta`, `message`, HTTP status code nên tương thích ngược hoàn toàn.
