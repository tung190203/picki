# Picki – Tài Liệu Tích Hợp API Thể Thức Đội MLP (Mobile & Web)

## 1. Quy ước chung & Thay đổi ở Tạo/Sửa Giải

### 1.1. Response chuẩn
```json
// Thành công (200 / 201)
{ "status": true, "message": "...", "data": { ... } }

// Lỗi (403 / 404 / 409 / 422)
{ "status": false, "message": "Mô tả lỗi", "errors": { "error_code": "..." } }
```

### 1.2. Hình thức thi đấu (`play_format`) — Nguồn sự thật duy nhất
4 giá trị ngang hàng (dùng chung cho Tạo giải, Thể thức, App Trọng tài):

| `play_format` | Nhãn UI | `scoring_type` trả về | `participant` (legacy) | `player_per_team` |
| :--- | :--- | :--- | :--- | :--- |
| `single` | **Đơn** | `side_out` | `user` | `1` (1 người 1 đội) |
| `double` | **Đôi** | `side_out` | `team` | `2` |
| `team_rally` | **Rally** | `rally` | `team` | `>= 3` (mặc định `4`, **không giới hạn cứng**) |
| `team_mlp` | **MLP** | `mlp` | `team` | `>= 3` (mặc định `4`, **không giới hạn cứng**) |

* **Chuyển dữ liệu cũ:** giải đội 2 người → `double`; đội ≥ 3 người → `team_rally`; cá nhân → `single`. Không giải cũ nào tự chuyển thành `team_mlp`.
* **Giải đánh đơn (1 người 1 đội):** App gửi `play_format: "single"` (hoặc `participant: "user"` / `"player"` đều được BE chuẩn hóa tự động thành `participant = "user"`, `player_per_team = 1`, `max_team = max_player`).
* **Đổi hình thức sau khi có người đăng ký:** **Cho phép** qua `PUT/POST /api/tournaments/{id}` — BE tự nạp lại `match_rules` mặc định của hình thức mới cho các `tournament_types` hiện có (và mặc định thứ tự xếp hạng MLP `[1, 3, 4, 5]` khi chuyển sang `team_mlp`).

### 1.3. Tạo / Cập nhật giải đấu
`POST /api/tournaments/store` · `POST /api/tournaments/{id}`

```json
// Request tạo giải MLP
{
  "name": "Picki MLP Open 2026",
  "sport_id": 1,
  "start_date": "2026-12-25 08:00:00",
  "duration": 1,
  "play_format": "team_mlp",
  "participant": "team",
  "max_team": 8,
  "player_per_team": 4,
  "gender_policy": 3,
  "age_group": 1
}
```

Response (`TournamentResource`) bổ sung 2 trường:
```json
{
  "id": 1319,
  "name": "Picki MLP Open 2026",
  "participant": "team",
  "play_format": "team_mlp",
  "scoring_type": "mlp",
  "max_team": 8,
  "player_per_team": 4
}
```

---

## 2. Cấu hình Luật MLP trong Thể thức giải (`tournament_types`)

### 2.1. Lưu / Cập nhật Thể thức giải
`POST /api/tournament-types/store` · `PUT /api/tournament-types/{id}`

Khi giải có `play_format = "team_mlp"`, truyền khối `mlp` bên trong `match_rules[0]`:

```json
{
  "tournament_id": 1319,
  "format": 3,
  "num_legs": 1,
  "match_rules": [
    {
      "mlp": {
        "games": [
          { "game_no": 1, "type": "women" },
          { "game_no": 2, "type": "men" },
          { "game_no": 3, "type": "mixed" },
          { "game_no": 4, "type": "mixed" }
        ],
        "game_to": 11,
        "win_by": 2,
        "play_all": true,
        "db_enabled": true,
        "db_to": 21,
        "db_win_by": 2,
        "db_rotation": 4
      }
    }
  ],
  "format_specific_config": {
    "ranking": [1, 3, 4, 5]
  }
}
```

### 2.2. Ràng buộc validate phía BE
| Trường | Hợp lệ | Mặc định |
| :--- | :--- | :--- |
| `games` | Mảng `1..5` phần tử, `type` thuộc `women \| men \| mixed` | `[women, men, mixed, mixed]` |
| `game_to` | `11 \| 15 \| 21` | `11` |
| `win_by` | `1 \| 2` | `2` |
| `play_all` | `boolean` (`true` = đánh đủ 4 game, `false` = dừng khi 1 đội thắng đa số) | `true` |
| `db_enabled` | `boolean` (bật/tắt DreamBreaker khi hòa) | `true` |
| `db_to` | `15 \| 21` | `21` |
| `db_win_by` | `1 \| 2` | `2` |
| `db_rotation` | `2 \| 4` (số pha đổi người trong DreamBreaker) | `4` |

* **Đổi luật giữa chừng:** Chỉ áp dụng cho trận chưa khởi tạo game (trận đã đấu giữ nguyên danh sách game đã tạo).
* **Xếp hạng bảng MLP mặc định (`ranking: [1, 3, 4, 5]`):**
  1. `1` — Thắng / Hòa / Thua (3 / 1 / 0 điểm)
  2. `3` — Số game thắng (**DreamBreaker tính là +1 game thắng** cho đội thắng)
  3. `4` — Hiệu số điểm (**có cộng cả điểm DreamBreaker**)
  4. `5` — Đối đầu

---

## 3. Nhóm API Trận cha & Game con MLP

### 3.1. Lấy chi tiết trận MLP (trận cha + 4 game + DreamBreaker + đội hình có giới tính)
`GET /api/matches/{matchId}/mlp`

* Tự động khởi tạo đủ các dòng game con theo luật MLP của giải nếu trận chưa có.
* Trả kèm `gender_summary`, `male_count`, `female_count`, `gender_warnings` (nhãn mềm `"Thiếu nữ"` / `"Thiếu nam"` — không chặn đăng ký) và `lineup_warnings` (nhắc đỏ mềm nếu chọn sai giới tính — không chặn chấm).

```json
// Response (200)
{
  "status": true,
  "data": {
    "match": {
      "id": 10594,
      "status": "pending",
      "live_status": null,
      "winner_id": null,
      "decided_by": null,
      "mlp_home_games_won": 0,
      "mlp_away_games_won": 0,
      "home_team_confirm": 0,
      "away_team_confirm": 0,
      "is_final": false,
      "is_third_place": false,
      "locked": false
    },
    "mlp_rules": {
      "games": [
        { "game_no": 1, "type": "women" },
        { "game_no": 2, "type": "men" },
        { "game_no": 3, "type": "mixed" },
        { "game_no": 4, "type": "mixed" }
      ],
      "game_to": 11,
      "win_by": 2,
      "play_all": true,
      "db_enabled": true,
      "db_to": 21,
      "db_win_by": 2,
      "db_rotation": 4
    },
    "dreambreaker_required": false,
    "home_team": {
      "id": 1540,
      "name": "Đội số 1",
      "male_count": 4,
      "female_count": 0,
      "gender_summary": "4 nam · 0 nữ",
      "gender_warnings": ["Thiếu nữ"],
      "members": [
        {
          "id": "u:953",
          "user_id": 953,
          "name": "Đoàn Hùng",
          "avatar": "https://...",
          "gender": "male",
          "is_guest": false
        }
      ]
    },
    "away_team": {
      "id": 1543,
      "name": "Đội số 4",
      "male_count": 2,
      "female_count": 2,
      "gender_summary": "2 nam · 2 nữ",
      "gender_warnings": [],
      "members": [
        {
          "id": "u:970",
          "user_id": 970,
          "name": "Trần Loan",
          "avatar": "https://...",
          "gender": "female",
          "is_guest": false
        }
      ]
    },
    "games": [
      {
        "id": 1,
        "game_no": 1,
        "game_type": "women",
        "type_label": "Đôi nữ",
        "home_player_ids": [],
        "away_player_ids": [],
        "score_a": 0,
        "score_b": 0,
        "winner_team_id": null,
        "status": "pending",
        "completed_at": null,
        "lineup_warnings": {
          "home": [],
          "away": []
        }
      }
    ]
  }
}
```

> **Quy ước `player_id` trong `home_player_ids` / `away_player_ids`:**
> * VĐV Picki: `"u:{user_id}"` (hoặc số `user_id` nguyên đều được BE nhận).
> * VĐV khách: `"g:{guest_member_id}"`.
> * Game thường: mảng 2 phần tử. DreamBreaker: mảng 4 phần tử theo đúng thứ tự xoay vòng `1 → 4`.

> **Ngoài ra:** `GET /api/matches/{id}` (`MatchDetailResource`) cũng đã bổ sung sẵn `decided_by`, `mlp_home_games_won`, `mlp_away_games_won`, `mlp_rules`, `mlp_games[]`.

---

### 3.2. Lưu đội hình 1 game (hoặc thứ tự 4+4 DreamBreaker)
`PUT /api/matches/{matchId}/games/{gameNo}/lineup` *(Quyền: BTC / Trọng tài / Có quyền nhập điểm)*

```json
// Request (game 1..4: 2 người/đội; game 5 DreamBreaker: 4 người theo thứ tự)
{
  "home_player_ids": ["u:953", "u:954"],
  "away_player_ids": ["u:970", "u:971"]
}
```
* Trả về toàn bộ JSON chi tiết trận MLP (như mục 3.1) kèm `lineup_warnings` mới nhất.
* Sai giới tính **không trả lỗi 422**, chỉ trả mảng `lineup_warnings` để UI nhắc đỏ.

---

### 3.3. Đẩy lô sự kiện chấm điểm game con (App Trọng tài — Idempotent theo `seq`)
`POST /api/matches/{matchId}/games/{gameNo}/events` *(Quyền: BTC / Trọng tài)*

```json
// Request
{
  "events": [
    {
      "seq": 1,
      "event_type": "cfg",
      "payload": { "mode": "mlp", "game_to": 11, "win_by": 2 },
      "ts": 1765850001000
    },
    {
      "seq": 2,
      "event_type": "rally",
      "payload": { "team": "A" },
      "ts": 1765850015000
    }
  ]
}

// Response (200)
{
  "status": true,
  "message": "Đã đồng bộ sự kiện game 1",
  "data": {
    "game_id": 1,
    "game_no": 1,
    "events_synced": 2,
    "total_events": 2
  }
}
```
* **Idempotent theo `(match_mlp_game_id, seq)`:** gửi lại lô khi có mạng không bao giờ bị nhân đôi sự kiện.
* Các `event_type` chuẩn: `cfg`, `lineup`, `serve`, `rally`, `switch`, `to`, `med`, `viol`, `dbOrder`, `gameSave`, `forfeit`.

---

### 3.4. Lưu điểm các game con (Nhập tay từ popup / Lưu từng game từ App Trọng tài)
`POST /api/matches/{matchId}/mlp/save` *(Quyền: BTC / Trọng tài)*

```json
// Request
{
  "games": [
    { "game_no": 1, "home_player_ids": ["u:953", "u:954"], "away_player_ids": ["u:970", "u:971"], "score_a": 11, "score_b": 7 },
    { "game_no": 2, "score_a": 9, "score_b": 11 },
    { "game_no": 3, "score_a": 11, "score_b": 5 },
    { "game_no": 4, "score_a": 8, "score_b": 11 }
  ]
}
```
* **Tự động xử lý luật trên BE:**
  * Hòa sau các game thường (ví dụ `2–2`) + `db_enabled = true` → BE tự tạo game 5 (`game_type: "dreambreaker"`), trả `dreambreaker_required: true`.
  * `play_all = false` và 1 đội đã thắng đa số (ví dụ `3–0`) → BE tự chuyển Game 4 sang `status: "skipped"` (`Không đánh`).
  * Tự đồng bộ các game đã đấu vào `match_results` (`set_number = game_no`).

---

### 3.5. Trọng tài gửi kết quả cả trận cha MLP → Chờ BTC xác nhận
`POST /api/matches/{matchId}/mlp/submit` *(Quyền: BTC / Trọng tài)*

```json
// Request (có thể gửi kèm games cuối cùng như DreamBreaker, hoặc {} nếu đã save đủ trước đó)
{
  "games": [
    { "game_no": 5, "game_type": "dreambreaker", "score_a": 21, "score_b": 18 }
  ]
}
```
* Chuyển trận cha sang `status = "pending_confirmation"`, ghi `submitted_by`, `submitted_at`, `decided_by` (`"games"` hoặc `"dreambreaker"`), `mlp_home_games_won`, `mlp_away_games_won`.
* Chặn `422` nếu trận chưa xác định được đội thắng (trừ khi số game chẵn và `db_enabled = false`).

---

### 3.6. BTC Xác nhận (hoặc Sửa rồi Xác nhận) trận cha MLP
`POST /api/matches/{matchId}/mlp/confirm` *(Quyền: BTC / Admin)*

```json
// Request: gửi {} để chốt nguyên bản trọng tài gửi, hoặc gửi kèm games[] nếu BTC sửa điểm trước khi chốt
{}
```
* Khóa toàn bộ trận cha (`status = "completed"`, `locked = true`) và mọi game con (`409 MATCH_LOCKED` nếu sửa tiếp).
* Đồng bộ `match_results` (`confirmed = 1`), tự cập nhật BXH (tính cả +1 game thắng và hiệu số điểm của DreamBreaker) và bắn socket `tournament.schedule_updated` + `tournament.standings_updated` (`toOthers()`).

---

## 4. Quy tắc App Trọng tài tự tính cho DreamBreaker (Mục 6 SPEC)
* **Câu đọc điểm:** 2 số (rally scoring — pha nào cũng có điểm, đội thắng pha giao pha sau).
* **Xoay người tự động:** người trên sân của mỗi đội tại tổng số pha `totalRallies` là vị trí thứ:
  `index = Math.floor(totalRallies / db_rotation) % 4` (với `db_rotation = 4` mặc định).
* **Đóng băng (Freeze):** khi một đội đã chạm `db_to - 1` (ví dụ `20` điểm) **và đang là đội nhận giao bóng** mà thắng pha → chỉ **giành quyền giao bóng**, **không cộng điểm**; chỉ được cộng điểm thắng trận khi đang giao bóng.
* **Đổi bên sân:** hỏi đổi sân khi một đội chạm nửa điểm (`Math.ceil(db_to / 2)`, tức `11` với DB 21, `8` với DB 15).

---

## 5. Bảng Mã Lỗi (`errors.error_code`)
| HTTP | `error_code` | Ý nghĩa |
| :---: | :--- | :--- |
| `403` | — | Không có quyền nhập điểm / không phải BTC |
| `409` | `MATCH_LOCKED` | Trận MLP đã được BTC xác nhận và khóa |
| `409` | `ALREADY_CONFIRMED` | Trận MLP đã được xác nhận trước đó |
| `422` | — | Tỉ số game chưa hợp lệ theo `game_to` / `win_by` hoặc trận chưa có đội thắng |
