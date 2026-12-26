<?php

namespace App\Services\Activity;

/**
 * The closed set of action codes activity is recorded under. Every code
 * recorded via ActivityRecorder::record() must appear in ALL, belong to
 * exactly one area in AREAS, and — if it can later be cancelled/archived —
 * be listed in QUALITY.
 */
class ActivityAction
{
    // players
    const PLAYER_REGISTERED = 'player_registered';

    const PLAYER_IMPORTED = 'player_imported';

    const PLAYER_ARCHIVED = 'player_archived';

    const MEMBERSHIP_ID_CHANGED = 'membership_id_changed';

    const MEMBERSHIP_IDS_CONVERTED = 'membership_ids_converted';

    const JOB_CREATED = 'job_created';

    const ACADEMIC_RECORD_ADDED = 'academic_record_added';

    // money
    const TRANSACTION_RECORDED = 'transaction_recorded';

    const TRANSACTION_IMPORTED = 'transaction_imported';

    const PAYMENT_RECORDED = 'payment_recorded';

    const PAYMENT_EDITED = 'payment_edited';

    const TRANSACTION_CANCELLED = 'transaction_cancelled';

    const TRANSFER_RECORDED = 'transfer_recorded';

    const SUBSCRIPTION_CREATED = 'subscription_created';

    const PLAYERS_ASSIGNED = 'players_assigned';

    // equipment
    const STOCK_RECEIVED = 'stock_received';

    const EQUIPMENT_IMPORTED = 'equipment_imported';

    const EQUIPMENT_RENTED = 'equipment_rented';

    const EQUIPMENT_ASSIGNED = 'equipment_assigned';

    const EQUIPMENT_RETURNED = 'equipment_returned';

    // handouts (free items: uniform, gift) — recorded from the route map in config/activity.php
    const HANDOUT_CREATED = 'handout_created';

    const HANDOUT_UPDATED = 'handout_updated';

    const HANDOUT_DELETED = 'handout_deleted';

    const HANDOUT_PLAYERS_ASSIGNED = 'handout_players_assigned';

    const HANDOUT_ROW_SAVED = 'handout_row_saved';

    const HANDOUT_PLAYER_REMOVED = 'handout_player_removed';

    const STOCKTAKE_STARTED = 'stocktake_started';

    const STOCKTAKE_COMPLETED = 'stocktake_completed';

    // board
    const MEETING_CREATED = 'meeting_created';

    const MEETING_CANCELLED = 'meeting_cancelled';

    const MEETING_DELETED = 'meeting_deleted';

    const TASK_CREATED = 'task_created';

    const TASK_COMPLETED = 'task_completed';

    // social activities
    const ACTIVITY_CREATED = 'activity_created';

    const ACTIVITY_UPDATED = 'activity_updated';

    const ACTIVITY_DELETED = 'activity_deleted';

    const LITERARY_REPORT_CREATED = 'literary_report_created';

    const LITERARY_REPORT_UPDATED = 'literary_report_updated';

    const LITERARY_REPORT_DELETED = 'literary_report_deleted';

    // documents
    const DOCUMENT_RECEIVED = 'document_received';

    const DOCUMENT_RENEWED = 'document_renewed';

    const DOCUMENT_EXEMPTED = 'document_exempted';

    const DOCUMENT_FILE_UPLOADED = 'document_file_uploaded';

    // attendance
    const ATTENDANCE_MARKED = 'attendance_marked';

    const TRAINING_SESSION_CREATED = 'training_session_created';

    const TRAINING_SESSION_CANCELLED = 'training_session_cancelled';

    const TRAINING_SESSION_MOVED = 'training_session_moved';

    const TRAINING_SESSION_CATEGORIES_CHANGED = 'training_session_categories_changed';

    const TRAINING_SESSION_UPDATED = 'training_session_updated';

    const TRAINING_SESSION_DELETED = 'training_session_deleted';

    const TRAINING_SESSION_RESET = 'training_session_reset';

    const COACH_PRESENCE_SAVED = 'coach_presence_saved';

    const COACH_PAID = 'coach_paid';

    const SERVICE_PAID = 'service_paid';

    const COACH_ADJUSTMENT_ADDED = 'coach_adjustment_added';

    const COACH_ADJUSTMENT_DELETED = 'coach_adjustment_deleted';

    // Competitions & matches — recorded from the route map in config/activity.php.

    const TEAM_CREATED = 'team_created';

    const TEAM_UPDATED = 'team_updated';

    const TEAM_DELETED = 'team_deleted';

    const TEAM_ROSTER_SAVED = 'team_roster_saved';

    const TEAM_COACHES_SAVED = 'team_coaches_saved';

    const COMPETITION_CREATED = 'competition_created';

    const COMPETITION_UPDATED = 'competition_updated';

    const COMPETITION_DELETED = 'competition_deleted';

    const SQUAD_SAVED = 'squad_saved';

    const GAME_CREATED = 'game_created';

    const GAME_UPDATED = 'game_updated';

    const GAME_DELETED = 'game_deleted';

    const CALL_UP_SAVED = 'call_up_saved';

    const LINEUP_SAVED = 'lineup_saved';

    const REPORT_SAVED = 'report_saved';

    const SUSPENSION_ADDED = 'suspension_added';

    const SUSPENSION_REMOVED = 'suspension_removed';

    // Edits, deletions, sign-ins and settings (2026-10 users batch) — most are
    // recorded from the route map in config/activity.php.

    const PLAYER_UPDATED = 'player_updated';

    const PLAYER_RESTORED = 'player_restored';

    const PLAYER_DELETED = 'player_deleted';

    const PLAYERS_MERGED = 'players_merged';

    const ACADEMIC_RECORD_UPDATED = 'academic_record_updated';

    const ACADEMIC_RECORD_DELETED = 'academic_record_deleted';

    const JOB_UPDATED = 'job_updated';

    const JOB_DELETED = 'job_deleted';

    const TRANSACTION_UPDATED = 'transaction_updated';

    const SUBSCRIPTION_UPDATED = 'subscription_updated';

    const SUBSCRIPTION_DELETED = 'subscription_deleted';

    const BUDGET_UPDATED = 'budget_updated';

    const PAYMENT_ORDER_CREATED = 'payment_order_created';

    const PAYMENT_ORDER_UPDATED = 'payment_order_updated';

    const PAYMENT_ORDER_APPROVED = 'payment_order_approved';

    const PAYMENT_ORDER_PAID = 'payment_order_paid';

    const PAYMENT_ORDER_CANCELLED = 'payment_order_cancelled';

    const PAYMENT_ORDER_PRINTED = 'payment_order_printed';

    const PURCHASE_ORDER_CREATED = 'purchase_order_created';

    const PURCHASE_ORDER_UPDATED = 'purchase_order_updated';

    const PURCHASE_ORDER_SENT = 'purchase_order_sent';

    const PURCHASE_ORDER_RECEIVED = 'purchase_order_received';

    const PURCHASE_ORDER_CANCELLED = 'purchase_order_cancelled';

    const PURCHASE_ORDER_PRINTED = 'purchase_order_printed';

    const MAIL_ENTRY_CREATED = 'mail_entry_created';

    const MAIL_ENTRY_UPDATED = 'mail_entry_updated';

    const MAIL_ENTRY_CANCELLED = 'mail_entry_cancelled';

    const MAIL_ENTRY_REGISTERED = 'mail_entry_registered';

    const MISSION_ORDER_CREATED = 'mission_order_created';

    const MISSION_ORDER_UPDATED = 'mission_order_updated';

    const MISSION_ORDER_CANCELLED = 'mission_order_cancelled';

    const MISSION_ORDER_PRINTED = 'mission_order_printed';

    const LEGACY_DATA_IMPORTED = 'legacy_data_imported';

    const FINANCE_RESET = 'finance_reset';

    const EQUIPMENT_UPDATED = 'equipment_updated';

    const EQUIPMENT_DELETED = 'equipment_deleted';

    const EQUIPMENT_SENT_TO_REPAIR = 'equipment_sent_to_repair';

    const EQUIPMENT_REPAIRED = 'equipment_repaired';

    const EQUIPMENT_MARKED_LOST = 'equipment_marked_lost';

    const EQUIPMENT_MARKED_FOUND = 'equipment_marked_found';

    const STOCKTAKE_DELETED = 'stocktake_deleted';

    const MEETING_UPDATED = 'meeting_updated';

    const TASK_UPDATED = 'task_updated';

    const TASK_DELETED = 'task_deleted';

    const BOARD_MEMBER_ADDED = 'board_member_added';

    const BOARD_MEMBER_UPDATED = 'board_member_updated';

    const BOARD_MEMBER_REMOVED = 'board_member_removed';

    const DOCUMENT_UPDATED = 'document_updated';

    const DOCUMENT_UNEXEMPTED = 'document_unexempted';

    const DOCUMENT_RECEIPT_REMOVED = 'document_receipt_removed';

    const DOCUMENT_FILE_DELETED = 'document_file_deleted';

    const SCHEDULE_CREATED = 'schedule_created';

    const SCHEDULE_UPDATED = 'schedule_updated';

    const SCHEDULE_DELETED = 'schedule_deleted';

    const CLOSURE_ADDED = 'closure_added';

    const CLOSURE_REMOVED = 'closure_removed';

    const INJURY_NOTE_SAVED = 'injury_note_saved';

    const INJURY_NOTE_DELETED = 'injury_note_deleted';

    const USER_LOGGED_IN = 'user_logged_in';

    const USER_LOGGED_OUT = 'user_logged_out';

    const USER_CREATED = 'user_created';

    const USER_UPDATED = 'user_updated';

    const USER_DELETED = 'user_deleted';

    const USER_APPROVED = 'user_approved';

    const USER_PASSWORD_RESET = 'user_password_reset';

    const USER_STATUS_CHANGED = 'user_status_changed';

    const USER_IMPERSONATED = 'user_impersonated';

    const ROLE_CREATED = 'role_created';

    const ROLE_UPDATED = 'role_updated';

    const ROLE_DELETED = 'role_deleted';

    const PROFILE_UPDATED = 'profile_updated';

    const PASSWORD_CHANGED = 'password_changed';

    const TWO_FACTOR_DEVICE_TRUSTED = 'two_factor_device_trusted';

    const TWO_FACTOR_RECOVERY_USED = 'two_factor_recovery_used';

    const TWO_FACTOR_METHOD_CHANGED = 'two_factor_method_changed';

    const TWO_FACTOR_RESET = 'two_factor_reset';

    const TWO_FACTOR_DEVICE_REVOKED = 'two_factor_device_revoked';

    const SETTINGS_UPDATED = 'settings_updated';

    const SETTING_ITEM_CREATED = 'setting_item_created';

    const SETTING_ITEM_UPDATED = 'setting_item_updated';

    const SETTING_ITEM_DELETED = 'setting_item_deleted';

    const BACKUP_CREATED = 'backup_created';

    const BACKUP_RESTORED = 'backup_restored';

    const BACKUP_DELETED = 'backup_deleted';

    /**
     * No longer recorded (the session Edit dialog records TRAINING_SESSION_UPDATED
     * instead, and the old software import page was removed), but kept so older
     * log rows keep their label and area.
     *
     * @var list<string>
     */
    const RETIRED = [
        self::TRAINING_SESSION_MOVED,
        self::TRAINING_SESSION_CATEGORIES_CHANGED,
        self::LEGACY_DATA_IMPORTED,
        self::FINANCE_RESET,
    ];

    /** @var list<string> */
    const ALL = [
        self::PLAYER_REGISTERED,
        self::PLAYER_IMPORTED,
        self::PLAYER_ARCHIVED,
        self::MEMBERSHIP_ID_CHANGED,
        self::MEMBERSHIP_IDS_CONVERTED,
        self::JOB_CREATED,
        self::ACADEMIC_RECORD_ADDED,
        self::TRANSACTION_RECORDED,
        self::TRANSACTION_IMPORTED,
        self::PAYMENT_RECORDED,
        self::PAYMENT_EDITED,
        self::TRANSACTION_CANCELLED,
        self::TRANSFER_RECORDED,
        self::SUBSCRIPTION_CREATED,
        self::PLAYERS_ASSIGNED,
        self::STOCK_RECEIVED,
        self::EQUIPMENT_IMPORTED,
        self::EQUIPMENT_RENTED,
        self::EQUIPMENT_ASSIGNED,
        self::EQUIPMENT_RETURNED,
        self::HANDOUT_CREATED,
        self::HANDOUT_UPDATED,
        self::HANDOUT_DELETED,
        self::HANDOUT_PLAYERS_ASSIGNED,
        self::HANDOUT_ROW_SAVED,
        self::HANDOUT_PLAYER_REMOVED,
        self::STOCKTAKE_STARTED,
        self::STOCKTAKE_COMPLETED,
        self::MEETING_CREATED,
        self::MEETING_CANCELLED,
        self::TASK_CREATED,
        self::TASK_COMPLETED,
        self::DOCUMENT_RECEIVED,
        self::DOCUMENT_RENEWED,
        self::DOCUMENT_EXEMPTED,
        self::DOCUMENT_FILE_UPLOADED,
        self::ATTENDANCE_MARKED,
        self::TRAINING_SESSION_CREATED,
        self::TRAINING_SESSION_CANCELLED,
        self::TRAINING_SESSION_MOVED,
        self::TRAINING_SESSION_CATEGORIES_CHANGED,
        self::TRAINING_SESSION_UPDATED,
        self::TRAINING_SESSION_DELETED,
        self::TRAINING_SESSION_RESET,
        self::COACH_PRESENCE_SAVED,
        self::COACH_PAID,
        self::COACH_ADJUSTMENT_ADDED,
        self::COACH_ADJUSTMENT_DELETED,
        self::SERVICE_PAID,
        self::PLAYER_UPDATED,
        self::PLAYER_RESTORED,
        self::PLAYER_DELETED,
        self::PLAYERS_MERGED,
        self::ACADEMIC_RECORD_UPDATED,
        self::ACADEMIC_RECORD_DELETED,
        self::JOB_UPDATED,
        self::JOB_DELETED,
        self::TRANSACTION_UPDATED,
        self::SUBSCRIPTION_UPDATED,
        self::SUBSCRIPTION_DELETED,
        self::BUDGET_UPDATED,
        self::PAYMENT_ORDER_CREATED,
        self::PAYMENT_ORDER_UPDATED,
        self::PAYMENT_ORDER_APPROVED,
        self::PAYMENT_ORDER_PAID,
        self::PAYMENT_ORDER_CANCELLED,
        self::PAYMENT_ORDER_PRINTED,
        self::PURCHASE_ORDER_CREATED,
        self::PURCHASE_ORDER_UPDATED,
        self::PURCHASE_ORDER_SENT,
        self::PURCHASE_ORDER_RECEIVED,
        self::PURCHASE_ORDER_CANCELLED,
        self::PURCHASE_ORDER_PRINTED,
        self::LEGACY_DATA_IMPORTED,
        self::FINANCE_RESET,
        self::EQUIPMENT_UPDATED,
        self::EQUIPMENT_DELETED,
        self::EQUIPMENT_SENT_TO_REPAIR,
        self::EQUIPMENT_REPAIRED,
        self::EQUIPMENT_MARKED_LOST,
        self::EQUIPMENT_MARKED_FOUND,
        self::STOCKTAKE_DELETED,
        self::MEETING_UPDATED,
        self::MEETING_DELETED,
        self::TASK_UPDATED,
        self::TASK_DELETED,
        self::BOARD_MEMBER_ADDED,
        self::BOARD_MEMBER_UPDATED,
        self::BOARD_MEMBER_REMOVED,
        self::MAIL_ENTRY_CREATED,
        self::MAIL_ENTRY_UPDATED,
        self::MAIL_ENTRY_CANCELLED,
        self::MAIL_ENTRY_REGISTERED,
        self::MISSION_ORDER_CREATED,
        self::MISSION_ORDER_UPDATED,
        self::MISSION_ORDER_CANCELLED,
        self::MISSION_ORDER_PRINTED,
        self::DOCUMENT_UPDATED,
        self::DOCUMENT_UNEXEMPTED,
        self::DOCUMENT_RECEIPT_REMOVED,
        self::DOCUMENT_FILE_DELETED,
        self::SCHEDULE_CREATED,
        self::SCHEDULE_UPDATED,
        self::SCHEDULE_DELETED,
        self::CLOSURE_ADDED,
        self::CLOSURE_REMOVED,
        self::INJURY_NOTE_SAVED,
        self::INJURY_NOTE_DELETED,
        self::TEAM_CREATED,
        self::TEAM_UPDATED,
        self::TEAM_DELETED,
        self::TEAM_ROSTER_SAVED,
        self::TEAM_COACHES_SAVED,
        self::COMPETITION_CREATED,
        self::COMPETITION_UPDATED,
        self::COMPETITION_DELETED,
        self::SQUAD_SAVED,
        self::GAME_CREATED,
        self::GAME_UPDATED,
        self::GAME_DELETED,
        self::CALL_UP_SAVED,
        self::LINEUP_SAVED,
        self::REPORT_SAVED,
        self::SUSPENSION_ADDED,
        self::SUSPENSION_REMOVED,
        self::USER_LOGGED_IN,
        self::USER_LOGGED_OUT,
        self::USER_CREATED,
        self::USER_UPDATED,
        self::USER_DELETED,
        self::USER_APPROVED,
        self::USER_PASSWORD_RESET,
        self::USER_STATUS_CHANGED,
        self::USER_IMPERSONATED,
        self::ROLE_CREATED,
        self::ROLE_UPDATED,
        self::ROLE_DELETED,
        self::PROFILE_UPDATED,
        self::PASSWORD_CHANGED,
        self::TWO_FACTOR_DEVICE_TRUSTED,
        self::TWO_FACTOR_RECOVERY_USED,
        self::TWO_FACTOR_METHOD_CHANGED,
        self::TWO_FACTOR_RESET,
        self::TWO_FACTOR_DEVICE_REVOKED,
        self::SETTINGS_UPDATED,
        self::SETTING_ITEM_CREATED,
        self::SETTING_ITEM_UPDATED,
        self::SETTING_ITEM_DELETED,
        self::BACKUP_CREATED,
        self::BACKUP_RESTORED,
        self::BACKUP_DELETED,
        self::ACTIVITY_CREATED,
        self::ACTIVITY_UPDATED,
        self::ACTIVITY_DELETED,
        self::LITERARY_REPORT_CREATED,
        self::LITERARY_REPORT_UPDATED,
        self::LITERARY_REPORT_DELETED,
    ];

    /** @var array<string, list<string>> */
    const AREAS = [
        'players' => [
            self::PLAYER_REGISTERED,
            self::PLAYER_IMPORTED,
            self::PLAYER_ARCHIVED,
            self::MEMBERSHIP_ID_CHANGED,
            self::MEMBERSHIP_IDS_CONVERTED,
            self::JOB_CREATED,
            self::ACADEMIC_RECORD_ADDED,
            self::PLAYER_UPDATED,
            self::PLAYER_RESTORED,
            self::PLAYER_DELETED,
            self::PLAYERS_MERGED,
            self::ACADEMIC_RECORD_UPDATED,
            self::ACADEMIC_RECORD_DELETED,
            self::JOB_UPDATED,
            self::JOB_DELETED,
        ],
        'money' => [
            self::TRANSACTION_RECORDED,
            self::TRANSACTION_IMPORTED,
            self::PAYMENT_RECORDED,
            self::PAYMENT_EDITED,
            self::TRANSACTION_CANCELLED,
            self::TRANSFER_RECORDED,
            self::SUBSCRIPTION_CREATED,
            self::PLAYERS_ASSIGNED,
            self::TRANSACTION_UPDATED,
            self::SUBSCRIPTION_UPDATED,
            self::SUBSCRIPTION_DELETED,
            self::BUDGET_UPDATED,
            self::FINANCE_RESET,
            self::PAYMENT_ORDER_CREATED,
            self::PAYMENT_ORDER_UPDATED,
            self::PAYMENT_ORDER_APPROVED,
            self::PAYMENT_ORDER_PAID,
            self::PAYMENT_ORDER_CANCELLED,
            self::PAYMENT_ORDER_PRINTED,
            self::PURCHASE_ORDER_CREATED,
            self::PURCHASE_ORDER_UPDATED,
            self::PURCHASE_ORDER_SENT,
            self::PURCHASE_ORDER_RECEIVED,
            self::PURCHASE_ORDER_CANCELLED,
            self::PURCHASE_ORDER_PRINTED,
            self::LEGACY_DATA_IMPORTED,
            self::COACH_PAID,
            self::COACH_ADJUSTMENT_ADDED,
            self::COACH_ADJUSTMENT_DELETED,
            self::SERVICE_PAID,
        ],
        'equipment' => [
            self::STOCK_RECEIVED,
            self::EQUIPMENT_IMPORTED,
            self::EQUIPMENT_RENTED,
            self::EQUIPMENT_ASSIGNED,
            self::EQUIPMENT_RETURNED,
            self::HANDOUT_CREATED,
            self::HANDOUT_UPDATED,
            self::HANDOUT_DELETED,
            self::HANDOUT_PLAYERS_ASSIGNED,
            self::HANDOUT_ROW_SAVED,
            self::HANDOUT_PLAYER_REMOVED,
            self::STOCKTAKE_STARTED,
            self::STOCKTAKE_COMPLETED,
            self::EQUIPMENT_UPDATED,
            self::EQUIPMENT_DELETED,
            self::EQUIPMENT_SENT_TO_REPAIR,
            self::EQUIPMENT_REPAIRED,
            self::EQUIPMENT_MARKED_LOST,
            self::EQUIPMENT_MARKED_FOUND,
            self::STOCKTAKE_DELETED,
        ],
        'board' => [
            self::MEETING_CREATED,
            self::MEETING_CANCELLED,
            self::TASK_CREATED,
            self::TASK_COMPLETED,
            self::MEETING_UPDATED,
            self::MEETING_DELETED,
            self::TASK_UPDATED,
            self::TASK_DELETED,
            self::BOARD_MEMBER_ADDED,
            self::BOARD_MEMBER_UPDATED,
            self::BOARD_MEMBER_REMOVED,
            // The secretariat's mail register (the secretary general is a board role).
            self::MAIL_ENTRY_CREATED,
            self::MAIL_ENTRY_UPDATED,
            self::MAIL_ENTRY_CANCELLED,
            self::MAIL_ENTRY_REGISTERED,
            // The secretariat's mission orders.
            self::MISSION_ORDER_CREATED,
            self::MISSION_ORDER_UPDATED,
            self::MISSION_ORDER_CANCELLED,
            self::MISSION_ORDER_PRINTED,
        ],
        'social' => [
            self::ACTIVITY_CREATED,
            self::ACTIVITY_UPDATED,
            self::ACTIVITY_DELETED,
            self::LITERARY_REPORT_CREATED,
            self::LITERARY_REPORT_UPDATED,
            self::LITERARY_REPORT_DELETED,
        ],
        'documents' => [
            self::DOCUMENT_RECEIVED,
            self::DOCUMENT_RENEWED,
            self::DOCUMENT_EXEMPTED,
            self::DOCUMENT_FILE_UPLOADED,
            self::DOCUMENT_UPDATED,
            self::DOCUMENT_UNEXEMPTED,
            self::DOCUMENT_RECEIPT_REMOVED,
            self::DOCUMENT_FILE_DELETED,
        ],
        'attendance' => [
            self::ATTENDANCE_MARKED,
            self::TRAINING_SESSION_CREATED,
            self::TRAINING_SESSION_CANCELLED,
            self::TRAINING_SESSION_MOVED,
            self::TRAINING_SESSION_CATEGORIES_CHANGED,
            self::TRAINING_SESSION_UPDATED,
            self::TRAINING_SESSION_DELETED,
            self::TRAINING_SESSION_RESET,
            self::COACH_PRESENCE_SAVED,
            self::SCHEDULE_CREATED,
            self::SCHEDULE_UPDATED,
            self::SCHEDULE_DELETED,
            self::CLOSURE_ADDED,
            self::CLOSURE_REMOVED,
            self::INJURY_NOTE_SAVED,
            self::INJURY_NOTE_DELETED,
        ],
        'access' => [
            self::USER_LOGGED_IN,
            self::USER_LOGGED_OUT,
            self::USER_CREATED,
            self::USER_UPDATED,
            self::USER_DELETED,
            self::USER_APPROVED,
            self::USER_PASSWORD_RESET,
            self::USER_STATUS_CHANGED,
            self::USER_IMPERSONATED,
            self::ROLE_CREATED,
            self::ROLE_UPDATED,
            self::ROLE_DELETED,
            self::PROFILE_UPDATED,
            self::PASSWORD_CHANGED,
            self::TWO_FACTOR_DEVICE_TRUSTED,
            self::TWO_FACTOR_RECOVERY_USED,
            self::TWO_FACTOR_METHOD_CHANGED,
            self::TWO_FACTOR_RESET,
            self::TWO_FACTOR_DEVICE_REVOKED,
        ],
        'settings' => [
            self::SETTINGS_UPDATED,
            self::SETTING_ITEM_CREATED,
            self::SETTING_ITEM_UPDATED,
            self::SETTING_ITEM_DELETED,
            self::BACKUP_CREATED,
            self::BACKUP_RESTORED,
            self::BACKUP_DELETED,
        ],
        'competitions' => [
            self::TEAM_CREATED,
            self::TEAM_UPDATED,
            self::TEAM_DELETED,
            self::TEAM_ROSTER_SAVED,
            self::TEAM_COACHES_SAVED,
            self::COMPETITION_CREATED,
            self::COMPETITION_UPDATED,
            self::COMPETITION_DELETED,
            self::SQUAD_SAVED,
            self::GAME_CREATED,
            self::GAME_UPDATED,
            self::GAME_DELETED,
            self::CALL_UP_SAVED,
            self::LINEUP_SAVED,
            self::REPORT_SAVED,
            self::SUSPENSION_ADDED,
            self::SUSPENSION_REMOVED,
        ],
    ];

    /**
     * Codes whose subject can later be cancelled/archived, and which state
     * that later change is reported under (per action-code table's "Quality"
     * paragraph). A missing subject counts as neither.
     *
     * @var array<string, 'cancelled'|'archived'>
     */
    const QUALITY = [
        self::TRANSACTION_RECORDED => 'cancelled',
        self::PAYMENT_RECORDED => 'cancelled',
        self::PAYMENT_EDITED => 'cancelled',
        self::PLAYER_REGISTERED => 'archived',
    ];
}
