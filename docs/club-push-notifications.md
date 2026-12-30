# Tài liệu tổng hợp toàn bộ Push Notification & NotificationModel (Inbox) bên CLB (30/12/2026)

> Tài liệu mô tả đầy đủ cả **2 nguồn** cho mọi thông báo thuộc module **CLB**:
> 1. **Push Notification (FCM `message.data`)**: mọi giá trị ID đều là `string` theo chuẩn FCM.
> 2. **Inbox API (`GET /api/notifications` → `NotificationModel`)**: cấu trúc bọc ngoài do `NotificationResource` trả về:
>    ```json
>    {
>      "id": "uuid",
>      "type": "<data.type nếu có, ngược lại là tên class Notification>",
>      "data": { "title": "...", "message": "...", ... },
>      "read_at": null,
>      "created_at": "2026-12-30T10:00:00.000000Z"
>    }
>    ```
>    *(Lưu ý cho Flutter/Dart: nên parse các ID bằng helper `int.tryParse(val.toString())` vì FCM trả `String`, còn Inbox đa số trả `int` — riêng `ClubInvitationDeclinedNotification` trả `String` ngay cả trong Inbox.)*

---

## 1. Thông báo CLB & Tạo mới Giải / Kèo / Sự kiện

### 1.1. CLB tạo Giải đấu mới (`CLUB_TOURNAMENT_CREATED`)
- **Màn đích:** Chi tiết giải đấu (`tournament_id` hoặc `entity_id`)
- **FCM Push `data`:**
  ```json
  {
    "type": "CLUB_TOURNAMENT_CREATED",
    "club_id": "10",
    "club_notification_id": "55",
    "entity_type": "tournament",
    "entity_id": "1409",
    "tournament_id": "1409"
  }
  ```
- **Inbox `NotificationModel`:**
  ```json
  {
    "type": "CLUB_TOURNAMENT_CREATED",
    "data": {
      "title": "Giải mới: ...",
      "message": "...",
      "type": "CLUB_TOURNAMENT_CREATED",
      "club_id": 10,
      "club_notification_id": 55,
      "entity_type": "tournament",
      "entity_id": 1409,
      "tournament_id": 1409,
      "target_tab": null,
      "attachment_url": null,
      "priority": "normal",
      "metadata": { "entity_type": "tournament", "entity_id": 1409 },
      "created_by": 7
    }
  }
  ```
  *(Lưu ý: với bản ghi cũ trước 30/12 trong Inbox, `type` ngoài là `"ClubNotificationSentNotification"` và chưa có `tournament_id` ở top-level — App có thể fallback đọc `data.metadata.entity_type` + `data.metadata.entity_id` để hỗ trợ cả thông báo cũ.)*

### 1.2. CLB tạo Kèo đấu mới (`CLUB_MINI_TOURNAMENT_CREATED`)
- **Màn đích:** Chi tiết kèo đấu (`mini_tournament_id` hoặc `entity_id`)
- **FCM Push `data`:**
  ```json
  {
    "type": "CLUB_MINI_TOURNAMENT_CREATED",
    "club_id": "10",
    "club_notification_id": "56",
    "entity_type": "mini_tournament",
    "entity_id": "820",
    "mini_tournament_id": "820"
  }
  ```
- **Inbox `NotificationModel`:**
  ```json
  {
    "type": "CLUB_MINI_TOURNAMENT_CREATED",
    "data": {
      "title": "Kèo mới: ...",
      "message": "...",
      "type": "CLUB_MINI_TOURNAMENT_CREATED",
      "club_id": 10,
      "club_notification_id": 56,
      "entity_type": "mini_tournament",
      "entity_id": 820,
      "mini_tournament_id": 820,
      "target_tab": null,
      "attachment_url": null,
      "priority": "normal",
      "metadata": { "entity_type": "mini_tournament", "entity_id": 820 },
      "created_by": 7
    }
  }
  ```
  *(Ngoài ra, nếu tạo qua `ClubTournamentCreatedNotification` trực tiếp, Inbox `data` có: `type` (`"CLUB_TOURNAMENT_CREATED"` hoặc `"CLUB_MINI_TOURNAMENT_CREATED"`), `club_id`, `club_name`, `tournament_id`, `tournament_type` (`"tournament"` \| `"mini_tournament"`), `title`, `message`.)*

### 1.3. CLB tạo Sự kiện mới (`CLUB_ACTIVITY_CREATED`)
- **Màn đích:** Chi tiết sự kiện CLB (`club_id`, `activity_id` hoặc `entity_id`)
- **FCM Push `data`:**
  ```json
  {
    "type": "CLUB_ACTIVITY_CREATED",
    "club_id": "10",
    "club_notification_id": "57",
    "entity_type": "activity",
    "entity_id": "312",
    "activity_id": "312"
  }
  ```
- **Inbox `NotificationModel`:**
  ```json
  {
    "type": "CLUB_ACTIVITY_CREATED",
    "data": {
      "title": "...",
      "message": "...",
      "type": "CLUB_ACTIVITY_CREATED",
      "club_id": 10,
      "club_notification_id": 57,
      "entity_type": "activity",
      "entity_id": 312,
      "activity_id": 312,
      "target_tab": null,
      "attachment_url": null,
      "priority": "normal",
      "metadata": { "entity_type": "activity", "entity_id": 312 },
      "created_by": 7
    }
  }
  ```

### 1.4. Thông báo chung của CLB (`CLUB_NOTIFICATION`)
- **Màn đích:** CLB (`club_id`) → **Tab Thông báo** (hoặc chi tiết `club_notification_id`)
- **FCM Push `data`:**
  ```json
  {
    "type": "CLUB_NOTIFICATION",
    "club_id": "10",
    "club_notification_id": "58",
    "target_tab": "notifications"
  }
  ```
- **Inbox `NotificationModel`:**
  ```json
  {
    "type": "CLUB_NOTIFICATION",
    "data": {
      "title": "Thông báo từ CLB",
      "message": "...",
      "type": "CLUB_NOTIFICATION",
      "club_id": 10,
      "club_notification_id": 58,
      "entity_type": null,
      "entity_id": null,
      "target_tab": "notifications",
      "attachment_url": "https://...",
      "priority": "normal",
      "metadata": null,
      "created_by": 7
    }
  }
  ```

---

## 2. Thành viên, Lời mời & Yêu cầu gia nhập CLB

| # | Case | FCM Push `data` | Inbox `NotificationModel` (`type` + `data`) | Màn / Tab đích |
|---|---|---|---|---|
| 2.1 | Mời tham gia CLB | `{ "type": "CLUB_INVITATION", "club_id": "10", "club_member_id": "88" }` | `type: "ClubInvitationNotification"`<br>`data: { title, message, club_id: int, club_member_id: int, invited_by: int, inviter_name: string, role: string }` | Chi tiết CLB (`club_id`) *(nếu gọi API bị lỗi → hiện message server)* |
| 2.2 | Super Admin thêm thẳng vào CLB | `{ "type": "CLUB_JOINED", "club_id": "10", "club_member_id": "88" }` | `type: "ClubJoinRequestApprovedNotification"`<br>`data: { title, message, club_id: int }` | Chi tiết CLB (`club_id`) |
| 2.3 | Hủy lời mời tham gia CLB | `{ "type": "CLUB_INVITATION_CANCELLED", "club_id": "10" }` | `type: "ClubInvitationCancelledNotification"`<br>`data: { title, message, club_id: int, inviter_name: string }` | Không mở CLB riêng tư — chỉ hiện thông báo |
| 2.4 | Người được mời từ chối lời mời | `{ "type": "CLUB_INVITATION_DECLINED", "club_id": "10" }` | `type: "ClubInvitationDeclinedNotification"`<br>`data: { title, message, club_id: string, declined_user_id: string }` | CLB (`club_id`) → **Tab Thành viên** |
| 2.5 | Có người xin gia nhập CLB (gửi Admin) | `{ "type": "CLUB_JOIN_REQUEST", "club_id": "10", "applicant_id": "42" }` | `type: "ClubJoinRequestReceivedNotification"`<br>`data: { title, message, club_id: int, applicant_id: int, applicant_name: string }` | CLB (`club_id`) → **Tab Thành viên / Chờ duyệt** |
| 2.6 | Yêu cầu gia nhập CLB được duyệt | `{ "type": "CLUB_JOIN_APPROVED", "club_id": "10" }` | `type: "ClubJoinRequestApprovedNotification"`<br>`data: { title, message, club_id: int }` | Chi tiết CLB (`club_id`) |
| 2.7 | Yêu cầu gia nhập CLB bị từ chối | `{ "type": "CLUB_JOIN_REJECTED", "club_id": "10" }` | `type: "ClubJoinRequestRejectedNotification"`<br>`data: { title, message, club_id: int, rejection_reason: string\|null }` | Chi tiết CLB (`club_id`) hoặc chỉ hiện thông báo |
| 2.8 | Đổi vai trò trong CLB | `{ "type": "CLUB_ROLE_CHANGE", "club_id": "10", "club_member_id": "88" }` | `type: "ClubRoleChangeNotification"`<br>`data: { title, message, club_id: int, club_member_id: int, new_role: string, updated_by: int }` | CLB (`club_id`) → **Tab Thành viên** |
| 2.9 | Bị buộc rời / đuổi khỏi CLB | `{ "type": "CLUB_MEMBER_KICKED", "club_id": "10" }` | `type: "ClubMemberKickedNotification"`<br>`data: { title, message, club_id: int }` | Không mở CLB riêng tư — chỉ hiện thông báo |

---

## 3. Sự kiện CLB (Club Activity) & Phí sự kiện

| # | Case | FCM Push `data` | Inbox `NotificationModel` (`type` + `data`) | Màn / Tab đích |
|---|---|---|---|---|
| 3.1 | Mời tham gia sự kiện CLB | `{ "type": "CLUB_ACTIVITY_INVITATION", "club_id": "10", "club_activity_id": "312" }` | `type: "ClubActivityInvitationNotification"`<br>`data: { title, message, club_id: int, club_activity_id: int }` | Chi tiết sự kiện (`club_id`, `club_activity_id`) |
| 3.2 | Có người xin tham gia sự kiện (gửi Admin) | `{ "type": "CLUB_ACTIVITY_JOIN_REQUEST", "club_id": "10", "club_activity_id": "312" }` | `type: "ClubActivityJoinRequestNotification"`<br>`data: { title, message, club_id: int, club_activity_id: int, applicant_id: int, applicant_name: string }` | Chi tiết sự kiện → danh sách chờ duyệt |
| 3.3 | Yêu cầu tham gia sự kiện được duyệt | `{ "type": "CLUB_ACTIVITY_JOIN_APPROVED", "club_id": "10", "club_activity_id": "312" }` | `type: "ClubActivityJoinApprovedNotification"`<br>`data: { title, message, club_id: int, club_activity_id: int }` | Chi tiết sự kiện (`club_id`, `club_activity_id`) |
| 3.4 | Yêu cầu tham gia sự kiện bị từ chối | `{ "type": "CLUB_ACTIVITY_JOIN_REJECTED", "club_id": "10", "club_activity_id": "312" }` | `type: "ClubActivityJoinRejectedNotification"`<br>`data: { title, message, club_id: int, club_activity_id: int }` | Chi tiết sự kiện (`club_id`, `club_activity_id`) |
| 3.5 | Sự kiện CLB bị hủy | `{ "type": "CLUB_ACTIVITY_CANCELLED", "club_id": "10", "club_activity_id": "312" }` | `type: "ClubActivityCancelledNotification"`<br>`data: { title, message, club_id: int, club_activity_id: int }` | CLB (`club_id`) → **Tab Sự kiện / Lịch** |
| 3.6 | Nhắc Admin chốt bill sau sự kiện | `{ "type": "CLUB_ACTIVITY_COMPLETED_FEE_REMINDER", "club_id": "10", "club_activity_id": "312" }` | `type: "ClubActivityCompletedFeeReminderNotification"`<br>`data: { title, message, club_id: int, club_activity_id: int }` | Chi tiết sự kiện → phần thu tiền / chốt bill |
| 3.7 | Yêu cầu thanh toán phí sự kiện | `{ "type": "CLUB_ACTIVITY_PAYMENT_REQUEST", "club_id": "10", "club_activity_id": "312", "club_wallet_transaction_id": "501" }` | `type: "ClubActivityPaymentRequestNotification"`<br>`data: { title, message, club_id: int, club_activity_id: int, club_wallet_transaction_id: int }` | Chi tiết sự kiện → màn thanh toán |
| 3.8 | Xác nhận thanh toán phí sự kiện | `{ "type": "CLUB_ACTIVITY_PAYMENT_CONFIRMED", "club_id": "10", "club_activity_id": "312", "club_wallet_transaction_id": "501" }` | `type: "ClubActivityPaymentConfirmedNotification"`<br>`data: { title, message, club_id: int, club_activity_id: int, club_wallet_transaction_id: int }` | Chi tiết sự kiện (`club_id`, `club_activity_id`) |

---

## 4. Quỹ CLB & Khoản thu (Club Fund)

| # | Case | FCM Push `data` | Inbox `NotificationModel` (`type` + `data`) | Màn / Tab đích |
|---|---|---|---|---|
| 4.1 | Tạo đợt thu quỹ mới | `{ "type": "CLUB_FUND_COLLECTION_CREATED", "club_id": "10", "club_fund_collection_id": "77" }` | `type: "ClubFundCollectionCreatedNotification"`<br>`data: { title, message, club_id: int, club_fund_collection_id: int, collection_title: string, amount_due: float }` | CLB (`club_id`) → **Tab Quỹ** / khoản thu `club_fund_collection_id` |
| 4.2 | Hủy đợt thu quỹ | `{ "type": "CLUB_FUND_COLLECTION_CANCELLED", "club_id": "10", "club_fund_collection_id": "77" }` | `type: "ClubFundCollectionCancelledNotification"`<br>`data: { title, message, club_id: int, club_fund_collection_id: int }` | CLB (`club_id`) → **Tab Quỹ** |
| 4.3 | Nhắc đóng quỹ | `{ "type": "CLUB_FUND_REMINDER", "club_id": "10", "club_fund_collection_id": "77" }` | `type: "ClubFundCollectionReminderNotification"`<br>`data: { title, message, club_id: int, club_fund_collection_id: int, collection_title: string, amount_due: float }` | CLB (`club_id`) → **Tab Quỹ** / khoản thu `club_fund_collection_id` |
| 4.4 | Thành viên nộp ảnh đóng quỹ (gửi Admin) | `{ "type": "CLUB_FUND_CONTRIBUTION_SUBMITTED", "club_id": "10", "club_fund_collection_id": "77", "club_fund_contribution_id": "901" }` | `type: "ClubFundContributionSubmittedNotification"`<br>`data: { title, message, club_id: int, club_fund_collection_id: int, club_fund_contribution_id: int, submitter_id: int, submitter_name: string, amount: float }` | CLB (`club_id`) → **Tab Quỹ** / duyệt đóng góp `club_fund_contribution_id` |
| 4.5 | Khoản đóng quỹ được duyệt | `{ "type": "CLUB_FUND_CONTRIBUTION_APPROVED", "club_id": "10", "club_fund_collection_id": "77", "club_fund_contribution_id": "901" }` | `type: "ClubFundContributionApprovedNotification"`<br>`data: { title, message, club_id: int, club_fund_collection_id: int, club_fund_contribution_id: int, amount: float }` | CLB (`club_id`) → **Tab Quỹ** / khoản thu `club_fund_collection_id` |
| 4.6 | Khoản đóng quỹ bị từ chối | `{ "type": "CLUB_FUND_CONTRIBUTION_REJECTED", "club_id": "10", "club_fund_collection_id": "77", "club_fund_contribution_id": "901" }` | `type: "ClubFundContributionRejectedNotification"`<br>`data: { title, message, club_id: int, club_fund_collection_id: int, club_fund_contribution_id: int, rejection_reason: string\|null }` | CLB (`club_id`) → **Tab Quỹ** / khoản thu `club_fund_collection_id` |

---

## 5. Trạng thái CLB

| # | Case | FCM Push `data` | Inbox `NotificationModel` (`type` + `data`) | Màn / Tab đích |
|---|---|---|---|---|
| 5.1 | CLB đổi tên | `{ "type": "CLUB_RENAMED", "club_id": "10" }` | `type: "ClubRenamedNotification"`<br>`data: { title, message, club_id: int, old_name: string, new_name: string }` | Chi tiết CLB (`club_id`) |
| 5.2 | CLB giải tán | `{ "type": "CLUB_DISSOLVED", "club_id": "10" }` | `type: "ClubDissolvedNotification"`<br>`data: { title, message, club_id: int }` | Không điều hướng vào CLB (đã giải tán) — chỉ hiện thông báo |
