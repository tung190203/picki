# Tournament Realtime Socket API (BXH các bảng, Lịch thi đấu & BXH chung cuộc)

## 1. Thông tin kênh 

| Thuộc tính | Giá trị |
| --- | --- |
| **Broadcaster** | Pusher |
| **Loại kênh** | **Public Channel** (không cần `/api/broadcasting/auth`) |
| **Tên kênh** | `tournament.{tournamentId}` (ví dụ: `tournament.123`) |
| **Giới hạn payload** | Luôn giữ **< 8KB** (an toàn với giới hạn 10KB của Pusher) |

> **Lưu ý tên event theo SDK:**
> - **Pusher SDK thuần (Flutter / iOS / Android / JS):** lắng nghe đúng tên không có dấu chấm đầu, ví dụ `tournament.schedule_updated`.

---

## 2. Luồng tích hợp

Client chỉ cần subscribe kênh `tournament.{tournamentId}` và lắng nghe **1 event duy nhất**:

### Event: `tournament.schedule_updated`

Bắn ra mỗi khi một trận đấu được **lưu điểm** (`action = "saved"`), **xác nhận kết quả** (`action = "confirmed"`), hoặc lịch/sơ đồ thi đấu thay đổi (`action = "updated"`).

#### Payload mẫu

```json
{
  "tournament_id": 55,
  "tournament_type_id": 12,
  "action": "confirmed",
  "reason": "match_confirmed",
  "scope": "match",
  "is_confirmed": true,
  "is_final": true,
  "is_tournament_completed": true,
  "match_id": 301,
  "trigger_match_id": 301,
  "match": {
    "id": 301,
    "match_id": 301,
    "group_id": null,
    "round": 3,
    "bracket_type": "main",
    "is_third_place": false,
    "home_team": {
      "id": 21,
      "name": "Team Alpha",
      "team_avatar": "https://...",
      "members": [
        {
          "id": 101,
          "full_name": "Nguyễn Văn A",
          "avatar_url": "https://...",
          "name": "Nguyễn Văn A",
          "avatar": "https://..."
        }
      ]
    },
    "away_team": {
      "id": 22,
      "name": "Team Beta",
      "team_avatar": "https://...",
      "members": []
    },
    "is_bye": false,
    "is_final": true,
    "legs": [
      {
        "id": 301,
        "leg": 1,
        "court": 2,
        "court_id": 10,
        "court_name": "Sân 2",
        "home_score": 11,
        "away_score": 7,
        "status": "completed",
        "live_status": "finished",
        "scheduled_at": "2026-12-09 10:00:00",
        "is_completed": true,
        "home_team_confirm": true,
        "away_team_confirm": true,
        "referee": {
          "id": 5,
          "name": "Trọng tài 1"
        },
        "sets": {
          "set_1": [
            { "team_id": 21, "score": 11 },
            { "team_id": 22, "score": 7 }
          ]
        }
      }
    ],
    "aggregate_score": {
      "home": 3,
      "away": 0
    },
    "winner_team_id": 21,
    "status": "completed",
    "live_status": "finished",
    "home_team_confirm": true,
    "away_team_confirm": true,
    "current_set": 1,
    "match_version": 9
  },
  "updated_at": "2026-12-09T09:15:00+07:00",
  "version": 1796782500000
}
```

#### Ý nghĩa các trường chính

| Field | Kiểu | Mô tả |
| --- | --- | --- |
| `tournament_id` | `int` | ID giải đấu |
| `tournament_type_id` | `int\|null` | ID thể thức giải đấu |
| `action` | `string` | `"saved"` (lưu điểm/chặng), `"confirmed"` (đã xác nhận kết quả), `"updated"` (thay đổi lịch/sân/trọng tài/đổi cặp) |
| `reason` | `string` | Lý do chi tiết: `match_updated`, `match_confirmed`, `stages_updated`, `teams_swapped`, `manual_advance`, `matches_generated`, `matches_regenerated`, `knockout_rebuilt`, `tiebreaker_updated`, `court_board_updated`, `referee_updated` |
| `scope` | `string` | `"match"` (1 trận cụ thể — có `match` để ghi đè thẳng), `"bracket"` (thay đổi nhiều trận/cả sơ đồ — nên gọi lại API bracket), `"court"` (thay đổi phân sân) |
| `is_confirmed` | `bool` | `true` khi trận đã xác nhận xong (2 đội xác nhận hoặc BTC xác nhận) |
| `is_final` | `bool` | `true` khi trận này là trận chung kết (Mixed / Elimination) hoặc trận cuối cùng của giải (Round Robin) |
| `is_tournament_completed` | `bool` | `true` khi toàn bộ giải đấu đã chuyển sang trạng thái hoàn thành (`CLOSED`) |
| `match_id` | `int\|null` | `match_id` gốc của cặp đấu trong bracket (thường là ID của leg 1) |
| `trigger_match_id` | `int\|null` | ID chính xác của leg vừa thao tác |
| `match` | `object\|null` | Bản mới nhất của trận theo **đúng format item trận của API `getBracket`**. Khi `scope === "bracket"` hoặc `"court"` có thể là `null` |
| `version` | `int` | Timestamp ms dùng để bỏ qua event đến lệch thứ tự (`payload.version < lastVersion`) |

## 3. Các event bổ trợ trên cùng kênh `tournament.{tournamentId}`

Nếu client muốn tối ưu hiển thị tức thì (0ms, không cần đợi HTTP round-trip), có thể lắng nghe thêm các event sau trên cùng kênh `tournament.{tournamentId}`:

### 3.1. `tournament.standings_updated` (BXH các bảng & BXH chung cuộc)

Phát khi BXH thay đổi (xác nhận trận, chọn đội đi tiếp thủ công, sửa tiebreaker, tạo lại lịch, hoặc giải đấu hoàn thành).

```json
{
  "tournament_id": 55,
  "tournament_type_id": 12,
  "format": 1,
  "is_completed": false,
  "reason": "match_confirmed",
  "trigger_match_id": 301,
  "truncated": false,
  "group_rankings": [
    {
      "group_id": 1,
      "group_name": "Bảng A",
      "rankings": [
        {
          "team_id": 21,
          "rank": 1,
          "rank_label": null,
          "played": 3,
          "wins": 3,
          "losses": 0,
          "points": 6,
          "point_diff": 18
        }
      ]
    }
  ],
  "overall_rankings": [
    {
      "team_id": 21,
      "overall_rank": 1,
      "rank": 1,
      "rank_label": "1",
      "played": 5,
      "wins": 5,
      "losses": 0,
      "points": 10,
      "point_diff": 25,
      "_is_champion": true
    }
  ],
  "updated_at": "2026-12-09T09:15:00+07:00",
  "version": 1796782500100
}
```

- Chỉ gửi ID + số liệu (`points`, `point_diff`, `played`, `wins`, `losses`, `rank`, `overall_rank`, `rank_label`) để giữ payload < 8KB.
- Nếu giải cực lớn (> 8KB), backend đặt `truncated: true` và trả mảng rỗng -> client gọi lại `GET /api/tournament-types/{tournamentId}/rank`.

### 3.2. `tournament.advanced` (Đội đi tiếp vòng sau)

Phát khi xác nhận trận hoặc chọn đội thắng thủ công làm xuất hiện đội mới ở các trận vòng sau (`round > currentRound`).

```json
{
  "tournament_id": 55,
  "trigger_match_id": 301,
  "matches": [
    {
      "match_id": 310,
      "round": 2,
      "team1": { "id": 21, "name": "Team Alpha", "members": [...] },
      "team2": { "id": null, "name": "TBD", "members": [] }
    }
  ]
}
```

### 3.3. `tournament.score_updated` (Tỉ số live từng điểm)

Phát liên tục khi trọng tài bấm điểm live (`MatchScoreService`) hoặc BTC lưu điểm (`MatchesController::update`) / xác nhận trận (`confirmResult`, `confirmRallyResult`).

```json
{
  "tournament_id": 55,
  "trigger_match_id": 301,
  "version": 9,
  "matches": [
    {
      "match_id": 301,
      "current_set": 1,
      "live_status": "playing",
      "team1_score": 8,
      "team2_score": 5,
      "version": 9,
      "is_going_on": true,
      "status": "pending",
      "is_finished": false
    }
  ]
}
```

---

## 4. Danh sách API trigger socket

| API / Action | Controller / Observer | `schedule_updated` (`action` / `reason` / `scope`) | `standings_updated` |
| --- | --- | --- | --- |
| `POST /api/matches/update/{matchId}` | `MatchesController::update` | `saved` / `match_updated` / `match` | Không |
| `POST /api/matches/confirm-result/{matchId}` | `MatchesController::confirmResult` & `confirmRallyResult` | `confirmed` (hoặc `saved` nếu mới 1 đội confirm) / `match_confirmed` / `match` | Có (khi cả 2 đội / BTC confirm) |
| `POST /api/matches/{matchId}/stages` | `MatchesController::saveStages` | `saved` / `stages_updated` / `match` | Không |
| `POST /api/matches/{match}/swap` | `MatchesController::swapTeams` | `updated` / `teams_swapped` / `bracket` | Có |
| `POST /api/matches/{matchId}/advance-team-manual` | `MatchesController::advanceTeamManual` | `updated` / `manual_advance` / `bracket` | Có |
| `POST /api/tournament-types/store` | `TournamentTypeController::store` | `updated` / `matches_generated` / `bracket` | Có |
| `POST /api/tournament-types/{id}/auto-generate-matches` | `TournamentTypeController::autoGenerateMatches` | `updated` / `matches_generated` / `bracket` | Có |
| `POST /api/tournament-types/{id}/regenerate-matches` | `TournamentTypeController::regenerateMatches` | `updated` / `matches_regenerated` / `bracket` | Có |
| `POST /api/tournament-types/{id}/assign-teams-and-generate` | `TournamentTypeController::assignTeamsAndGenerate` | `updated` / `matches_generated` / `bracket` (khi không phải draft) | Có |
| `POST /api/tournament-types/{id}/knockout-rebuild-pairing` | `TournamentTypeController::rebuildKnockoutPairing` | `updated` / `knockout_rebuilt` / `bracket` | Có |
| `POST/DELETE .../manual-tiebreaker` & `/cross` | `TiebreakerController` | `updated` / `tiebreaker_updated` / `bracket` | Có |
| `POST /api/teams/create/{tournamentId}`, `auto-assign`, `DELETE /delete/{teamId}` | `TeamController` | `updated` / `team_created`, `teams_auto_assigned`, `team_deleted` / `bracket` (tự chia lại sơ đồ nếu chưa có kết quả) | Có |
| `POST /api/teams/update/{teamId}`, `add-member`, `remove-member` | `TeamController` | `updated` / `team_updated`, `team_member_added`, `team_member_removed` / `bracket` | Có |
| `PUT /api/tournaments/{id}/court-board*`, `POST .../auto` | `TournamentCourtController` | `updated` / `court_board_updated` / `court` | Không |
| `POST /api/matches/{id}/claim`, `move`, `reassign` | `RefereeController` | `updated` / `referee_updated` / `match` | Không |
| Giải chuyển sang `status = CLOSED` | `TournamentObserver::updated` | Không | Có (`reason: tournament_completed`, `is_completed: true`) |

---

## 5. REST APIs liên quan để refetch khi cần

- **Lịch thi đấu / Bracket theo thể thức:** `GET /api/tournament-types/{tournamentType}/bracket`
- **Bracket công khai theo giải:** `GET /api/tournament-detail/{id}/bracket` hoặc `GET /api/tournaments/{id}/bracket`
- **BXH các bảng (điểm + hiệu số) & BXH chung cuộc:** `GET /api/tournament-types/{tournamentId}/rank`
  - Trả về `{ is_completed, group_rankings, overall_rankings, rankings }`
- **BXH so sánh liên bảng (Nhì/Ba):** `GET /api/tournament-types/{tournamentType}/cross-group-comparison`
- **Leaderboard công khai của giải:** `GET /api/tournaments/{tournamentId}/leaderboard`
