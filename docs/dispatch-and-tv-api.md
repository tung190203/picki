# Picki – Tài Liệu Tích Hợp API Màn Điều Phối Giải & Màn Hình TV

## 1. Quy ước chung & Vòng đời Trận

### Response chuẩn
```json
// Thành công (200 / 201)
{ "status": true, "message": "...", "data": { ... } }

// Lỗi (403 / 404 / 409 / 422)
{ "status": false, "message": "Mô tả lỗi", "errors": { "error_code": "..." } }
```

* **Định dạng tên đội:** Tên các VĐV trong cùng 1 đội được ngăn cách bằng ` & ` (ví dụ: `Tuấn & Long`).

### Trạng thái trận trong Điều phối (`status`)
| Trạng thái | Nghĩa | Chuyển sang | Ai thực hiện |
| :--- | :--- | :--- | :--- |
| `waiting` | Đang nằm trong hàng đợi sân | `playing` | BTC bấm **Gọi lên sân** hoặc Trọng tài bấm **Bắt đầu** |
| `playing` | Đang thi đấu trên sân | `paused`, `pending_confirmation`, `completed` | Trọng tài tạm dừng / gửi kết quả; BTC nhập & chốt thẳng |
| `paused` | Tạm dừng giữa chừng (đã lưu điểm, khóa cộng điểm) | `playing` | Trọng tài hoặc BTC bấm **Đánh tiếp** |
| `pending_confirmation` | Trọng tài đã gửi kết quả, **sân đã giải phóng thành Trống** | `completed`, `playing` (Sửa lại) | BTC bấm **Chốt**; Trọng tài bấm **Sửa lại** khi BTC chưa chốt & sân chưa có trận mới |
| `completed` | Đã chốt chính thức (tính BXH, điền nhánh loại trực tiếp, chạy ticker TV) | *(khóa)* | — |

---

## 2. Nhóm API Phiên Điều Phối & Kịch Bản

### 2.1. Tạo phiên điều phối (1 giải hoặc nhiều giải/hạng mục dùng chung sân)
`POST /api/dispatch/sessions` *(Quyền: BTC / Admin)*

```json
// Request
{
  "tournament_ids": [1315],
  "name": "Picki Open 2026"
}
```
* Tự động điền sẵn số sân & phân công trọng tài từ thiết lập gốc của giải.
* Tự động tạo sẵn **Màn 1 TV** (`display_mode = "courts_all"`, `slug = "<code>-1"`).

### 2.2. Chạy mô phỏng kịch bản
`POST /api/dispatch/sessions/{sessionId}/simulate` *(Quyền: BTC / Admin)*

```json
// Request
{
  "court_count": 4,
  "match_duration_minutes": 15,
  "start_time": "2026-12-15 08:00:00"
}
```
* `court_count`: số sân sử dụng (`1..99`).
* `match_duration_minutes`: thời lượng mỗi trận (`5..60` phút, gợi ý nhanh: `10, 12, 15, 18, 20, 25, 30`).
* **Giải 1 hạng mục:** trả 1 kịch bản duy nhất `group_per_court` (*Bảng theo sân*).
* **Giải ≥ 2 hạng mục:** trả tối đa 4 kịch bản: `overlap` (*Gối đầu*), `alternate` (*Xen kẽ từng trận*), `two_then_mix` (*Hai hạng mục xen kẽ, Mix sau*), `dedicated` (*Sân riêng cố định* — tự ẩn nếu `court_count < số hạng mục`).
* Response có `recommended_scenario`, `recommendation_reason`, và từng thẻ có `finish_time`, `finish_diff_label`, `avg_wait_minutes`, `max_wait_minutes`, `wait_color` (`green` | `yellow` | `red`), `court_utilization_pct`, `category_timelines`.

### 2.3. Áp dụng hoặc Đổi kịch bản giữa chừng
`POST /api/dispatch/sessions/{sessionId}/apply` *(Quyền: BTC / Admin)*

```json
// Request
{
  "scenario": "overlap",
  "court_count": 4,
  "match_duration_minutes": 15,
  "court_configs": [
    { "court_no": 1, "name": "Sân 1", "referee_user_id": 33 },
    { "court_no": 2, "name": "Sân 2", "referee_user_id": 11 }
  ]
}
```
* **Lần đầu:** xếp hàng đợi cho tất cả sân, đánh dấu `is_started = true`.
* **Đổi giữa chừng:** chỉ xếp lại các trận `waiting`; giữ nguyên trận đang đánh, tạm dừng, chờ chốt, đã chốt. Chặn bớt `court_count` xuống dưới sân cao nhất đang có trận (`422`).
* Thay đổi `court_configs` chỉ áp dụng trong phiên điều phối, **không sửa thiết lập gốc của giải**. Đổi trọng tài sân nào sẽ gửi Push `"Bạn được chuyển sang Sân X"`.

---

## 3. Nhóm API Màn Điều Phối BTC & Điều Phối Sân

### 3.1. Lấy toàn bộ Snapshot màn điều phối
`GET /api/dispatch/sessions/{sessionId}/board?tournament_id={optionalFilter}` *(Quyền: BTC / Admin)*

Trả về 1 JSON đầy đủ cho Desktop / Tablet / Mobile BTC:
* `session`: thông tin phiên, kịch bản, `last_call_banner`
* `metrics`: 5 chỉ số (`elapsed_minutes`, `confirmed_count`, `total_count`, `avg_actual_duration`, `planned_duration`, `estimated_finish_at`, `delay_minutes`, `active_courts`, `total_courts`)
* `categories[]`: chip lọc hạng mục + tiến độ `confirmed_count / total_count`
* `courts[]`: danh sách ô sân (`playing` / `paused` / `empty`), `active_match`, `next_ready_match` (tự bỏ qua trận có đội đang ở sân khác hoặc vòng trước chưa chốt), `queue[]` kèm `estimated_start_time`, `ready`, `not_ready_reason`
* `pending_confirmations[]`: thẻ Chờ BTC chốt
* `workload`: `teams[]` (top 7 theo thời gian nghỉ tăng dần, `warning` khi `< 5'` hoặc `> 30'`) & `referees[]` (số trận, thời gian làm liên tục, `warning` khi `>= 90'`)
* `logs[]`: 7 dòng nhật ký mới nhất
* `tv_screens[]`: danh sách 1–3 màn TV

### 3.2. Gọi trận kế tiếp sẵn sàng lên sân
`POST /api/dispatch/sessions/{sessionId}/courts/{courtNo}/call-next` *(Quyền: BTC / Admin)*
* Chuyển `tranKeTiep(san)` sang `playing`, điểm `0–0`, lưu `last_call_banner` (hiển thị trên TV), bắn Push cho VĐV 2 đội + trọng tài sân đó + Push *"Chuẩn bị"* cho đội vừa lên vị trí thứ 2 trong hàng, ghi nhật ký `match_called`.

### 3.3. Gọi đội vào sân (Ghi log & trả nội dung hiển thị đọc loa)
`POST /api/dispatch/sessions/{sessionId}/courts/{courtNo}/announce` *(Quyền: BTC / Admin)*
* Không đổi trạng thái trận, không tự phát giọng đọc TTS. Ghi nhật ký `announced`, cập nhật `last_call_banner` và trả về thông tin để hiển thị popup tên đầy đủ 2 đội cho BTC đọc loa:
```json
{
  "court_no": 1,
  "match_id": 105,
  "speech_text": "Mời Tuấn & Long và Đức & Minh, vào sân số 1.",
  "repeat_count": 2,
  "speech_rate": 0.95
}
```

### 3.4. Đưa trận lên đánh trước (đổi chỗ với trận ngay trước)
`POST /api/dispatch/sessions/{sessionId}/matches/{matchId}/move-up` *(Quyền: BTC / Admin)*

### 3.5. Chuyển trận sang đầu hàng sân khác
`POST /api/dispatch/sessions/{sessionId}/matches/{matchId}/transfer-court` *(Quyền: BTC / Admin)*
```json
{ "dest_court_no": 2 }
```

### 3.6. Xem toàn bộ Nhật ký điều phối (chỉ đọc, bất biến)
`GET /api/dispatch/sessions/{sessionId}/logs?limit=50` *(Quyền: BTC / Admin)*

Gồm đủ 9 loại `event_type`: `scenario_applied`, `match_called`, `announced`, `moved_up`, `court_transferred`, `match_paused`, `match_resumed`, `result_submitted`, `result_confirmed`.

---

## 4. Nhóm API Trọng Tài, Tạm Dừng, Chờ Chốt & BTC Chốt

> **Lưu ý luồng UI:** Trên Web không tạo trang trọng tài tách riêng — trọng tài sử dụng màn Sơ đồ / Lịch thi đấu sẵn có (`/tournament-detail/:id/bracket`). Nhóm API dưới đây phục vụ đồng bộ điểm & trạng thái trận với phiên điều phối (cả Web lẫn App Mobile).

### 4.1. Lấy màn hình sân của Trọng tài
`GET /api/dispatch/sessions/{sessionId}/referee-court?court_no={optionalForBtc}`
* Trọng tài tự động nhận đúng sân được phân công; BTC có thể truyền `court_no` để vào sân bất kỳ.
* Trả `active_match`, `next_match`, `remaining_in_queue`, và `last_submitted` (kèm cờ `can_reopen`).

### 4.2. Trọng tài bấm "Bắt đầu" trận đầu hàng của sân mình
`POST /api/dispatch/sessions/{sessionId}/matches/{matchId}/start`

### 4.3. Cập nhật điểm trực tiếp (mỗi lần bấm `− / +1`)
`POST /api/dispatch/sessions/{sessionId}/matches/{matchId}/score`
```json
{ "score_a": 7, "score_b": 5 }
```
* Bị chặn `409 MATCH_PAUSED` khi trận đang tạm dừng. Trả kèm `validation` tỉ số hợp lệ.

### 4.4. Tạm dừng & Đánh tiếp
* `POST /api/dispatch/sessions/{sessionId}/matches/{matchId}/pause` — lưu điểm hiện tại, khóa cộng điểm, chuyển ô sân BTC sang màu vàng, ghi nhật ký `match_paused`.
* `POST /api/dispatch/sessions/{sessionId}/matches/{matchId}/resume` — mở lại trận với tỉ số đã lưu, ghi nhật ký `match_resumed`.

### 4.5. Trọng tài gửi kết quả cho BTC (Chờ chốt)
`POST /api/dispatch/sessions/{sessionId}/matches/{matchId}/submit`
```json
{ "score_a": 11, "score_b": 7, "note": "Ghi chú nếu có (hoặc W.O.)" }
```
* Validate tỉ số chuẩn (11/15 điểm, cách 2, quá 11 phải cách đúng 2).
* Chuyển trạng thái sang `pending_confirmation` và **giải phóng sân thành Trống ngay lập tức**.

### 4.6. Trọng tài bấm "Sửa lại (khi BTC chưa chốt)"
`POST /api/dispatch/sessions/{sessionId}/matches/{matchId}/reopen`
* Chỉ cho phép khi trận vẫn đang `pending_confirmation` **và** sân chưa có trận mới (`409 COURT_HAS_NEW_MATCH` nếu sân đã gọi trận mới).

### 4.7. BTC Chốt kết quả 1 trận (từ Chờ chốt hoặc nhập & chốt thẳng)
`POST /api/dispatch/sessions/{sessionId}/matches/{matchId}/confirm` *(Quyền: BTC / Admin)*
```json
// Chốt nguyên bản từ Chờ chốt: gửi {}
// Hoặc BTC nhập / sửa rồi chốt thẳng:
{ "score_a": 11, "score_b": 6, "note": "Đội B bỏ cuộc" }
```
* Dùng DB lock (`lockForUpdate`): 2 BTC bấm chốt cùng lúc → người sau nhận `409 ALREADY_CONFIRMED` kèm tên người vừa chốt.
* Tự động đẩy nhánh loại trực tiếp, cập nhật BXH, bắn `tournament.schedule_updated` + `tournament.standings_updated` và cập nhật ticker TV.

### 4.8. BTC Chốt tất cả các trận đang Chờ chốt
`POST /api/dispatch/sessions/{sessionId}/confirm-all` *(Quyền: BTC / Admin)*

### 4.9. Kiểm tra tỉ số hợp lệ (helper)
`POST /api/dispatch/validate-score`
```json
{ "score_a": 11, "score_b": 9, "target_points": 11, "win_by": 2, "team_a": "Tuấn & Long", "team_b": "Đức & Minh" }
```

---

## 5. Nhóm API Màn Hình TV

### 5.1. Quản lý màn TV (BTC)
* `GET /api/dispatch/sessions/{sessionId}/tv-screens` — danh sách màn hiện có.
* `POST /api/dispatch/sessions/{sessionId}/tv-screens` — thêm màn mới (tối đa 3; Màn 2 mặc định `standings_all`, Màn 3 mặc định `upcoming_schedule`).
* `PATCH /api/dispatch/tv-screens/{screenId}` — đổi `display_mode` (`courts_all`, `courts_first_half`, `courts_second_half`, `standings_all`, `standings_single`, `bracket`, `upcoming_schedule`) hoặc `category_tournament_id` → bắn realtime để TV đang mở đổi ngay.
* `DELETE /api/dispatch/tv-screens/{screenId}` — bỏ màn (chặn xóa Màn 1 với lỗi `422`).

### 5.2. Lấy dữ liệu TV Công khai (KHÔNG cần đăng nhập)
`GET /api/public/tv/{slug}`

Trả về: `screen`, `header` (tên giải, tiến độ từng hạng mục, đồng hồ, `estimated_finish_at`, `qr_url`), `call_banner` (biểu ngữ đỏ Mời vào sân), `on_deck` (danh sách trận chuẩn bị — giữ sẵn trong payload cho client cần dùng, màn TV Web mặc định không hiển thị lên header), `court_layout` (`columns`, `paginate`, `per_page: 8`, `page_interval_seconds: 15`), `courts[]`, `upcoming_schedule[]` (18 dòng), `standings[]` (chỉ tính trận Đã chốt), `brackets[]`, `confirmed_ticker[]` (kết quả đã chốt chạy ngang liên tục ở chân màn TV).

---

## 6. Realtime Pusher & Push Notification

### Pusher Public Channels
* `dispatch.{sessionId}` (dùng cho Desktop/Tablet/Mobile BTC & Trọng tài)
* `dispatch.code.{sessionCode}` (dùng cho các Màn hình TV public)
* **Event name:** `dispatch.updated`
* **Payload:** `{ session_id, session_code, action, payload, version, updated_at }`
* **Hỗ trợ `toOthers()`:** Client gửi kèm header `X-Socket-ID: <pusher.getSocketId()>` khi gọi API để tránh nhận lại socket từ chính thao tác của mình.

### Push Notifications (Firebase)
| Sự kiện | Người nhận | Nội dung |
| :--- | :--- | :--- |
| BTC gọi trận (`call-next`) | VĐV 2 đội + Trọng tài sân | `Mời vào Sân X · <mã> · <đội A> – <đội B>` |
| Trận lên vị trí thứ 2 trong hàng | VĐV 2 đội | `Chuẩn bị: trận kế tiếp trên Sân X, dự kiến ~<giờ>` |
| BTC đổi sân trọng tài (`apply`) | Trọng tài đó | `Bạn được chuyển sang Sân X` |

---

## 7. Bảng Mã Lỗi Chuẩn (`errors.error_code`)

| HTTP | `error_code` | Ý nghĩa |
| :---: | :--- | :--- |
| `403` | — | Không có quyền BTC / không phụ trách sân |
| `409` | `COURT_BUSY` | Sân đang có trận thi đấu |
| `409` | `NO_READY_MATCH` | Hàng đợi sân không có trận nào sẵn sàng |
| `409` | `MATCH_PAUSED` | Trận đang tạm dừng, không thể cộng/trừ điểm |
| `409` | `ALREADY_CONFIRMED` | Trận đã được BTC khác chốt trước đó |
| `409` | `COURT_HAS_NEW_MATCH` | Sân đã có trận mới đang đánh, trọng tài không thể bấm Sửa lại |
