# Picki – Tài Liệu Tích Hợp API Màn Điều Phối Giải & Màn Hình TV

> **Nguồn:** SPEC Màn điều phối giải (02/12/2026)  
> **Cập nhật:** 15/12/2026 (đã bổ sung idempotent session, `GET /dispatch/sessions`, `dispatch_session_id` cho trọng tài, định dạng ngày/giờ, JSON mẫu thật và chốt Hướng A đồng bộ chấm điểm)  
> **Base URL:** `{BASE_URL}/api`  
> **Xác thực:** `Authorization: Bearer <access_token>` (tất cả API `/api/dispatch/...` yêu cầu đăng nhập; riêng `GET /api/public/tv/{slug}` là **Public**, không cần đăng nhập).

---

## 1. Quy ước chung, Định dạng giờ & Kiến trúc đồng bộ

### 1.1. Response chuẩn
```json
// Thành công (200 / 201)
{ "status": true, "message": "...", "data": { ... } }

// Lỗi (403 / 404 / 409 / 422)
{ "status": false, "message": "Mô tả lỗi", "errors": { "error_code": "..." } }
```

* **Định dạng tên đội:** Tên các VĐV trong cùng 1 đội ngăn cách bằng ` & ` (ví dụ: `"Tuấn & Long"`).

### 1.2. Quy ước định dạng Ngày / Giờ
| Trường | Định dạng | Ví dụ | Ghi chú |
| :--- | :--- | :--- | :--- |
| `estimated_start_time`, `estimated_finish_time`, `estimated_finish_at`, `planned_finish_at`, `finish_time`, `logs[].time` | Chuỗi `"HH:mm"` | `"11:30"` | Giờ địa phương giải đấu (client parse dạng `String`) |
| `started_at`, `submitted_at`, `called_at`, `created_at`, `updated_at` | Chuỗi **ISO-8601** (UTC) | `"2026-12-15T04:10:00.000000Z"` | Nullable khi chưa phát sinh |

### 1.3. Trạng thái trận trong Điều phối (`status`)
| Trạng thái | Nghĩa | Chuyển sang | Ai thực hiện |
| :--- | :--- | :--- | :--- |
| `waiting` | Đang nằm trong hàng đợi sân | `playing` | BTC bấm **Gọi lên sân** hoặc Trọng tài bấm **Bắt đầu** |
| `playing` | Đang thi đấu trên sân | `paused`, `pending_confirmation`, `completed` | Trọng tài chấm điểm / tạm dừng / gửi kết quả; BTC nhập & chốt thẳng |
| `paused` | Tạm dừng giữa chừng (đã lưu điểm, khóa cộng điểm) | `playing` | Trọng tài hoặc BTC bấm **Đánh tiếp** |
| `pending_confirmation` | Trọng tài đã gửi kết quả, **sân đã giải phóng thành Trống** | `completed`, `playing` (Sửa lại) | BTC bấm **Chốt**; Trọng tài bấm **Sửa lại** khi BTC chưa chốt & sân chưa có trận mới |
| `completed` | Đã chốt chính thức (tính BXH, điền nhánh loại trực tiếp, chạy ticker TV) | *(khóa)* | — |

### 1.4. Chốt kiến trúc Trọng tài & Hai hệ chấm điểm (Hướng A)
* **Cùng 1 nguồn dữ liệu gốc:** Cả hệ chấm điểm chi tiết sẵn có (`/api/matches/{matchId}/score/*` của `TournamentRefereePage`) và bộ API điều phối (`/api/dispatch/...`) **đều ghi/đọc chung 1 bảng `matches` và `match_results`**.
* **Luồng khuyên dùng cho App Trọng tài (Hướng A):**
  1. App gọi `GET /api/referee/tournaments` → mỗi giải trả thêm trường **`dispatch_session_id`** (`int | null`) để nhận biết giải có đang bật điều phối hay không.
  2. Trọng tài vẫn chấm điểm bình thường trên màn **`TournamentRefereePage`** sẵn có (`/api/matches/{matchId}/score/start` và `/api/matches/{matchId}/score/update`).
  3. BE **tự động bắn realtime `dispatch.updated` (`action = "score_updated"`)** sang màn Điều phối BTC & Màn hình TV ngay mỗi khi `/matches/{matchId}/score/*` cập nhật điểm.
  4. Khi trận được chốt (`completed`) từ màn Sơ đồ / Trọng tài, BE điều phối **tự động giải phóng slot sân thành Trống** khi BTC gọi trận kế tiếp.
  5. Nếu trọng tài muốn gửi kết quả về hàng *"Chờ BTC chốt"* thay vì chốt thẳng, gọi `POST /api/dispatch/sessions/{sessionId}/matches/{matchId}/submit`.

#### Bổ sung trên `GET /api/referee/tournaments`
```json
{
  "status": true,
  "data": [
    {
      "id": 1315,
      "name": "GIẢI PICKLEBALL CBNV BÁO XÂY DỰNG 2026",
      "short": "GIẢI PICKLEBALL CBNV BÁO XÂY DỰNG 2026",
      "poster_url": "https://...",
      "location": "Sân Pickleball Mỹ Đình",
      "start_date": "2026-12-15",
      "end_date": "2026-12-16",
      "roles": ["BTC", "Trọng tài"],
      "my_courts": [{ "id": 10, "name": "Sân 1", "order": 1 }],
      "waiting_count": 4,
      "dispatch_session_id": 2
    }
  ]
}
```

---

## 2. Nhóm API Phiên Điều Phối & Kịch Bản (Mục 3)

### 2.1. Lấy phiên điều phối hiện có theo giải
`GET /api/dispatch/sessions?tournament_id={tournamentId}` *(Quyền: BTC / Trọng tài / Admin)*

* Trả về phiên điều phối mới nhất có chứa `tournament_id` (hoặc `data: null` nếu giải chưa tạo phiên).

### 2.2. Tạo hoặc Mở lại phiên điều phối (**Idempotent**)
`POST /api/dispatch/sessions` *(Quyền: BTC / Admin)*

```json
// Request
{
  "tournament_ids": [1315],
  "name": "Picki Open 2026",
  "force_new": false
}
```
* **Idempotent mặc định (`force_new = false`):** Nếu đã có phiên điều phối cho đúng bộ `tournament_ids`, trả lại **phiên đang có** (HTTP `200`, giữ nguyên hàng đợi & màn TV). Truyền `"force_new": true` nếu muốn ép tạo phiên mới (HTTP `201`).
* Tự động điền sẵn số sân & phân công trọng tài từ thiết lập gốc của giải và tạo sẵn **Màn 1 TV** (`display_mode = "courts_all"`, `slug = "<code>-1"`).

```json
// Response (200 khi mở lại phiên cũ / 201 khi tạo mới)
{
  "status": true,
  "message": "Mở lại phiên điều phối hiện có",
  "data": {
    "id": 2,
    "name": "GIẢI PICKLEBALL CBNV BÁO XÂY DỰNG 2026",
    "code": "dtw18pm8",
    "tournament_ids": [1315],
    "scenario": "group_per_court",
    "match_duration_minutes": 20,
    "court_count": 6,
    "court_configs": [
      { "court_no": 1, "name": "Sân 1", "referee_user_id": 33 },
      { "court_no": 2, "name": "Sân 2", "referee_user_id": null }
    ],
    "court_queues": { "1": [10548, 10544], "2": [10551] },
    "court_active_matches": { "1": null, "4": 10561 },
    "is_started": true,
    "started_at": "2026-12-15T03:40:00.000000Z",
    "last_call_banner": {
      "court_no": 3,
      "match_id": 10557,
      "code": "C3",
      "team_a": "Mùa Thu & Nguyễn Xuân Huy",
      "team_b": "Tường Cao Sơn & Nguyễn Văn Trường",
      "called_at": "2026-12-15T03:55:10.000000Z"
    },
    "created_by": 1,
    "created_at": "2026-12-15T03:35:00.000000Z",
    "updated_at": "2026-12-15T04:10:00.000000Z",
    "tv_screens": [
      {
        "id": 2,
        "dispatch_session_id": 2,
        "screen_no": 1,
        "slug": "dtw18pm8-1",
        "display_mode": "courts_all",
        "category_tournament_id": null
      }
    ]
  }
}
```

### 2.3. Chạy mô phỏng kịch bản
`POST /api/dispatch/sessions/{sessionId}/simulate` *(Quyền: BTC / Admin)*

```json
// Request
{
  "court_count": 6,
  "match_duration_minutes": 20,
  "start_time": "2026-12-15 08:00:00"
}
```
* `court_count`: `1..99` (không giới hạn 8 sân).
* `match_duration_minutes`: `5..60` phút (gợi ý nhanh: `10, 12, 15, 18, 20, 25, 30`).
* **Giải 1 hạng mục:** trả 1 kịch bản `group_per_court` (*Bảng theo sân*).
* **Giải ≥ 2 hạng mục:** trả tối đa 4 kịch bản: `overlap`, `alternate`, `two_then_mix`, `dedicated` (tự ẩn nếu `court_count < số hạng mục`).

```json
// Response (200)
{
  "status": true,
  "data": {
    "court_count": 6,
    "match_duration_minutes": 20,
    "is_multi_category": false,
    "recommended_scenario": "group_per_court",
    "recommendation_reason": "Giải 1 hạng mục: mỗi bảng xếp tập trung trên sân cố định, nghỉ tối thiểu 1 trận.",
    "scenarios": [
      {
        "scenario": "group_per_court",
        "label": "Bảng theo sân",
        "description": "Mỗi bảng đấu cố định trên các sân gần nhau, tối ưu thời gian nghỉ.",
        "finish_time": "11:20",
        "finish_minutes": 200,
        "finish_diff_label": "Nhanh nhất",
        "avg_wait_minutes": 22,
        "max_wait_minutes": 40,
        "wait_color": "green",
        "court_utilization_pct": 89,
        "category_timelines": [
          {
            "tournament_id": 1315,
            "name": "GIẢI PICKLEBALL CBNV BÁO XÂY DỰNG 2026",
            "segments": [{ "start": 0, "end": 200 }]
          }
        ]
      }
    ]
  }
}
```

### 2.4. Áp dụng hoặc Đổi kịch bản giữa chừng
`POST /api/dispatch/sessions/{sessionId}/apply` *(Quyền: BTC / Admin)*

```json
// Request
{
  "scenario": "overlap",
  "court_count": 6,
  "match_duration_minutes": 20,
  "court_configs": [
    { "court_no": 1, "name": "Sân 1", "referee_user_id": 33 },
    { "court_no": 2, "name": "Sân 2", "referee_user_id": 11 }
  ]
}
```
* **Response:** trả về đúng JSON của `GET /api/dispatch/sessions/{sessionId}/board`.
* **Đổi giữa chừng:** chỉ xếp lại các trận `waiting`; giữ nguyên trận đang đánh, tạm dừng, chờ chốt, đã chốt. Chặn bớt `court_count` xuống dưới sân cao nhất đang có trận (`422`).
* Thay đổi `court_configs` chỉ áp dụng trong phiên điều phối, **không sửa thiết lập gốc của giải**.

---

## 3. Nhóm API Màn Điều Phối BTC & Điều Phối Sân (Mục 4, 5, 6)

### 3.1. Lấy toàn bộ Snapshot màn điều phối
`GET /api/dispatch/sessions/{sessionId}/board?tournament_id={optionalFilter}` *(Quyền: BTC / Admin)*

```json
// Response (200)
{
  "status": true,
  "data": {
    "session": {
      "id": 2,
      "name": "GIẢI PICKLEBALL CBNV BÁO XÂY DỰNG 2026",
      "code": "dtw18pm8",
      "is_started": true,
      "is_multi_category": false,
      "scenario": "group_per_court",
      "scenario_label": "Bảng theo sân",
      "match_duration_minutes": 20,
      "court_count": 6,
      "started_at": "2026-12-15T03:40:00.000000Z",
      "last_call_banner": {
        "court_no": 3,
        "match_id": 10557,
        "code": "C3",
        "team_a": "Mùa Thu & Nguyễn Xuân Huy",
        "team_b": "Tường Cao Sơn & Nguyễn Văn Trường",
        "called_at": "2026-12-15T03:55:10.000000Z"
      }
    },
    "metrics": {
      "elapsed_minutes": 52,
      "confirmed_count": 5,
      "total_count": 31,
      "avg_actual_duration": 18,
      "planned_duration": 20,
      "effective_duration_minutes": 18,
      "estimated_finish_at": "12:15",
      "planned_finish_at": "12:25",
      "delay_minutes": -10,
      "active_courts": 3,
      "total_courts": 6
    },
    "categories": [
      {
        "tournament_id": 1315,
        "name": "GIẢI PICKLEBALL CBNV BÁO XÂY DỰNG 2026",
        "prefix": "HM1",
        "color": "#1D4ED8",
        "confirmed_count": 5,
        "total_count": 31
      }
    ],
    "courts": [
      {
        "court_no": 1,
        "name": "Sân 1",
        "status": "empty",
        "referee": { "id": 33, "name": "Trọng tài A", "matches_officiated": 2 },
        "active_match": null,
        "elapsed_minutes": null,
        "paused_minutes": null,
        "next_ready_match": {
          "match_id": 10548,
          "code": "A6",
          "short_code": "A6",
          "tournament_id": 1315,
          "category_name": "GIẢI PICKLEBALL CBNV BÁO XÂY DỰNG 2026",
          "category_color": "#1D4ED8",
          "court_no": 1,
          "queue_position": 1,
          "status": "waiting",
          "team_a_id": 1521,
          "team_b_id": 1522,
          "team_a": "Trần Đình Trường & Phạm Thị Thanh Huyền",
          "team_b": "Phan Hoàng Sơn & linh doan",
          "score_a": 0,
          "score_b": 0,
          "points_to_win": 11,
          "win_by": 2,
          "note": null,
          "estimated_start_time": "11:41",
          "ready": true,
          "not_ready_reason": null
        },
        "queue_count": 4,
        "estimated_finish_time": "13:01",
        "queue": [
          {
            "match_id": 10548,
            "code": "A6",
            "short_code": "A6",
            "tournament_id": 1315,
            "category_name": "GIẢI PICKLEBALL CBNV BÁO XÂY DỰNG 2026",
            "category_color": "#1D4ED8",
            "court_no": 1,
            "queue_position": 1,
            "status": "waiting",
            "team_a_id": 1521,
            "team_b_id": 1522,
            "team_a": "Trần Đình Trường & Phạm Thị Thanh Huyền",
            "team_b": "Phan Hoàng Sơn & linh doan",
            "score_a": 0,
            "score_b": 0,
            "points_to_win": 11,
            "win_by": 2,
            "note": null,
            "estimated_start_time": "11:41",
            "ready": true,
            "not_ready_reason": null
          }
        ]
      }
    ],
    "pending_confirmations": [
      {
        "match_id": 10550,
        "code": "B2",
        "category_name": "GIẢI PICKLEBALL CBNV BÁO XÂY DỰNG 2026",
        "court_no": 6,
        "team_a": "Dung Nguyễn & Cao Sỹ Hòa",
        "team_b": "Bình Trần & Lê Thanh Tùng",
        "score_a": 11,
        "score_b": 7,
        "submitted_by_name": "Trọng tài A",
        "submitted_at": "2026-12-15T04:12:00.000000Z",
        "note": null
      }
    ],
    "workload": {
      "teams": [
        {
          "team_id": 1521,
          "team_name": "Trần Đình Trường & Phạm Thị Thanh Huyền",
          "state": "resting",
          "court_no": null,
          "rest_minutes": 4,
          "warning": "short_rest"
        }
      ],
      "referees": [
        {
          "user_id": 33,
          "name": "Trọng tài A",
          "court_no": 1,
          "matches_officiated": 2,
          "continuous_minutes": 45,
          "warning": false
        }
      ]
    },
    "logs": [
      {
        "id": 18,
        "time": "11:38",
        "actor_name": "BTC Minh",
        "event_type": "result_confirmed",
        "message": "BTC chốt C3: Mùa Thu & Nguyễn Xuân Huy thắng Tường Cao Sơn & Nguyễn Văn Trường 11-0",
        "court_no": 3,
        "match_id": 10557
      }
    ],
    "tv_screens": [
      {
        "id": 2,
        "screen_no": 1,
        "slug": "dtw18pm8-1",
        "public_url": "/tv/dtw18pm8-1",
        "display_mode": "courts_all",
        "category_tournament_id": null
      }
    ]
  }
}
```

### 3.2. Gọi trận kế tiếp sẵn sàng lên sân
`POST /api/dispatch/sessions/{sessionId}/courts/{courtNo}/call-next` *(Quyền: BTC / Admin)*
* Chuyển `next_ready_match` sang `playing`, điểm `0–0`, lưu `last_call_banner` (hiển thị trên TV), bắn Push cho VĐV 2 đội + trọng tài sân + Push *"Chuẩn bị"* cho trận thứ 2 trong hàng, ghi nhật ký `match_called`.
* Tự động giải phóng slot sân nếu trận cũ đã được chốt từ màn Sơ đồ / Trọng tài.

```json
// Response (200)
{
  "status": true,
  "message": "Đã gọi trận lên sân",
  "data": {
    "match_id": 10548,
    "court_no": 1,
    "code": "A6",
    "banner": {
      "court_no": 1,
      "match_id": 10548,
      "code": "A6",
      "team_a": "Trần Đình Trường & Phạm Thị Thanh Huyền",
      "team_b": "Phan Hoàng Sơn & linh doan",
      "called_at": "2026-12-15T04:45:00.000000Z"
    }
  }
}
```

### 3.3. Gọi đội vào sân (Ghi log & trả nội dung hiển thị đọc loa)
`POST /api/dispatch/sessions/{sessionId}/courts/{courtNo}/announce` *(Quyền: BTC / Admin)*
* Không đổi trạng thái trận, không tự phát giọng đọc TTS. Ghi nhật ký `announced` và trả về thông tin để hiển thị popup tên đầy đủ 2 đội cho BTC đọc loa:
```json
// Response (200)
{
  "status": true,
  "data": {
    "court_no": 1,
    "match_id": 10548,
    "speech_text": "Mời Tuấn & Long và Đức & Minh, vào sân số 1.",
    "repeat_count": 2,
    "speech_rate": 0.95
  }
}
```

### 3.4. Đưa trận lên đánh trước (đổi chỗ với trận ngay trước)
`POST /api/dispatch/sessions/{sessionId}/matches/{matchId}/move-up` *(Quyền: BTC / Admin)*

### 3.5. Chuyển trận sang đầu hàng sân khác
`POST /api/dispatch/sessions/{sessionId}/matches/{matchId}/transfer-court` *(Quyền: BTC / Admin)*
```json
// Request
{ "dest_court_no": 2 }
```

### 3.6. Xem toàn bộ Nhật ký điều phối (chỉ đọc, bất biến)
`GET /api/dispatch/sessions/{sessionId}/logs?limit=50` *(Quyền: BTC / Admin)*

Gồm đủ 9 loại `event_type`: `scenario_applied`, `match_called`, `announced`, `moved_up`, `court_transferred`, `match_paused`, `match_resumed`, `result_submitted`, `result_confirmed`.

```json
// Response (200)
{
  "status": true,
  "data": [
    {
      "id": 18,
      "time": "11:38",
      "created_at": "2026-12-15T04:38:13.000000Z",
      "actor_name": "BTC Minh",
      "event_type": "result_confirmed",
      "message": "BTC chốt C3: Mùa Thu & Nguyễn Xuân Huy thắng Tường Cao Sơn & Nguyễn Văn Trường 11-0",
      "court_no": 3,
      "match_id": 10557
    }
  ]
}
```

---

## 4. Nhóm API Trọng Tài, Tạm Dừng, Chờ Chốt & BTC Chốt (Mục 2, 7)

> **Nhắc lại Hướng A:** Trọng tài tiếp tục dùng màn chấm điểm `TournamentRefereePage` (`/api/matches/{matchId}/score/*`) — BE tự động đồng bộ điểm live lên màn Điều phối BTC & TV. Các endpoint `referee-court / pause / resume / submit / reopen` dưới đây dùng bổ trợ khi muốn xem hàng đợi sân hoặc gửi kết quả chờ BTC chốt.

### 4.1. Lấy thông tin sân của Trọng tài
`GET /api/dispatch/sessions/{sessionId}/referee-court?court_no={optionalForBtc}`

```json
// Response (200)
{
  "status": true,
  "data": {
    "assigned": true,
    "session_id": 2,
    "session_name": "GIẢI PICKLEBALL CBNV BÁO XÂY DỰNG 2026",
    "court_no": 1,
    "court_name": "Sân 1",
    "referee_name": "Trọng tài A",
    "status": "playing",
    "active_match": {
      "match_id": 10548,
      "code": "A6",
      "short_code": "A6",
      "tournament_id": 1315,
      "category_name": "GIẢI PICKLEBALL CBNV BÁO XÂY DỰNG 2026",
      "category_color": "#1D4ED8",
      "court_no": 1,
      "queue_position": 0,
      "status": "playing",
      "team_a_id": 1521,
      "team_b_id": 1522,
      "team_a": "Trần Đình Trường & Phạm Thị Thanh Huyền",
      "team_b": "Phan Hoàng Sơn & linh doan",
      "score_a": 7,
      "score_b": 5,
      "points_to_win": 11,
      "win_by": 2,
      "note": null,
      "estimated_start_time": null,
      "ready": true,
      "not_ready_reason": null
    },
    "next_match": null,
    "remaining_in_queue": 3,
    "last_submitted": {
      "match_id": 10545,
      "code": "A3",
      "status": "pending_confirmation",
      "is_confirmed_by_btc": false,
      "can_reopen": false,
      "note": null,
      "score": [11, 6]
    }
  }
}
```

### 4.2. Trọng tài bấm "Bắt đầu" trận đầu hàng của sân mình
`POST /api/dispatch/sessions/{sessionId}/matches/{matchId}/start`

### 4.3. Cập nhật điểm nhanh (tùy chọn nếu không dùng `/matches/{id}/score/update`)
`POST /api/dispatch/sessions/{sessionId}/matches/{matchId}/score`
```json
// Request
{ "score_a": 7, "score_b": 5 }

// Response (200)
{
  "status": true,
  "data": {
    "match_id": 10548,
    "score_a": 7,
    "score_b": 5,
    "validation": {
      "valid": false,
      "winner": null,
      "error": "Chưa đủ 11 điểm",
      "confirmation_text": null
    }
  }
}
```
* Bị chặn `409 MATCH_PAUSED` khi trận đang tạm dừng.

### 4.4. Tạm dừng & Đánh tiếp
* `POST /api/dispatch/sessions/{sessionId}/matches/{matchId}/pause` — lưu điểm hiện tại, khóa cộng điểm, chuyển ô sân BTC sang màu vàng, ghi nhật ký `match_paused`.
* `POST /api/dispatch/sessions/{sessionId}/matches/{matchId}/resume` — mở lại trận với tỉ số đã lưu, ghi nhật ký `match_resumed`.

### 4.5. Trọng tài gửi kết quả cho BTC (Chờ chốt)
`POST /api/dispatch/sessions/{sessionId}/matches/{matchId}/submit`
```json
// Request
{ "score_a": 11, "score_b": 7, "note": "Ghi chú nếu có (hoặc W.O.)" }
```
* Validate tỉ số chuẩn (11/15 điểm, cách 2, quá mốc phải cách đúng 2).
* Chuyển trạng thái sang `pending_confirmation` và **giải phóng sân thành Trống ngay lập tức**.

### 4.6. Trọng tài bấm "Sửa lại (khi BTC chưa chốt)"
`POST /api/dispatch/sessions/{sessionId}/matches/{matchId}/reopen`
* Chỉ cho phép khi trận vẫn đang `pending_confirmation` **và** sân chưa có trận mới (`409 COURT_HAS_NEW_MATCH`).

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
// Request
{ "score_a": 11, "score_b": 9, "target_points": 11, "win_by": 2, "team_a": "Tuấn & Long", "team_b": "Đức & Minh" }
```

---

## 5. Nhóm API Màn Hình TV (1–3 Màn & Public Link — Mục 8)

### 5.1. Quản lý màn TV (BTC)
* `GET /api/dispatch/sessions/{sessionId}/tv-screens` — danh sách màn hiện có.
* `POST /api/dispatch/sessions/{sessionId}/tv-screens` — thêm màn mới (tối đa 3; Màn 2 mặc định `standings_all`, Màn 3 mặc định `upcoming_schedule`).
* `PATCH /api/dispatch/tv-screens/{screenId}` — đổi `display_mode` (`courts_all`, `courts_first_half`, `courts_second_half`, `standings_all`, `standings_single`, `bracket`, `upcoming_schedule`) hoặc `category_tournament_id` → bắn realtime để TV đang mở đổi ngay.
* `DELETE /api/dispatch/tv-screens/{screenId}` — bỏ màn (chặn xóa Màn 1 với lỗi `422`).

```json
// Response mẫu GET /api/dispatch/sessions/{sessionId}/tv-screens (200)
{
  "status": true,
  "data": [
    {
      "id": 2,
      "dispatch_session_id": 2,
      "screen_no": 1,
      "slug": "dtw18pm8-1",
      "public_url": "/tv/dtw18pm8-1",
      "display_mode": "courts_all",
      "category_tournament_id": null
    }
  ]
}
```

### 5.2. Lấy dữ liệu TV Công khai (KHÔNG cần đăng nhập)
`GET /api/public/tv/{slug}`

Trả về: `screen`, `header` (tên giải, tiến độ từng hạng mục, đồng hồ, `estimated_finish_at`, `qr_url`), `call_banner` (biểu ngữ đỏ Mời vào sân), `on_deck` (giữ sẵn trong payload cho client nào cần, TV Web ẩn khỏi header), `court_layout` (`columns`, `paginate`, `per_page: 8`, `page_interval_seconds: 15`), `courts[]`, `upcoming_schedule[]` (18 dòng), `standings[]` (chỉ tính trận Đã chốt), `brackets[]`, `confirmed_ticker[]` (kết quả đã chốt chạy ngang liên tục ở chân màn TV).

---

## 6. Realtime Pusher & Push Notification (Mục 9)

### Pusher Public Channels
* `dispatch.{sessionId}` (dùng cho Desktop/Tablet/Mobile BTC & Trọng tài)
* `dispatch.code.{sessionCode}` (dùng cho các Màn hình TV public)
* **Event name:** `dispatch.updated`
* **Payload:** `{ session_id, session_code, action, payload, version, updated_at }`
* **Các giá trị `action`:** `scenario_applied`, `match_called`, `announced`, `queue_updated`, `score_updated`, `match_paused`, `match_resumed`, `result_submitted`, `result_confirmed`, `tv_updated`.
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
