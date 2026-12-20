<?php

namespace App\Services\Activity;

use App\Models\Activity;
use App\Models\ActivityLog;
use App\Models\BoardMeeting;
use App\Models\BoardTask;
use App\Models\Competition;
use App\Models\EquipmentCatalog;
use App\Models\EquipmentItem;
use App\Models\EquipmentRental;
use App\Models\FinanceTransfer;
use App\Models\Game;
use App\Models\InventorySession;
use App\Models\LiteraryReport;
use App\Models\MailEntry;
use App\Models\MemberJob;
use App\Models\MissionOrder;
use App\Models\PaymentOrder;
use App\Models\Player;
use App\Models\PlayerAcademicRecord;
use App\Models\PlayerDocument;
use App\Models\PurchaseOrder;
use App\Models\Role;
use App\Models\Subscription;
use App\Models\Team;
use App\Models\TrainingSession;
use App\Models\Transaction;
use App\Models\User;
use App\Support\PlayerTab;
use App\Support\UiLang;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;

/**
 * Turns an activity log's subject into something a report can show: a short
 * label and the page it lives on. History outlives its records, so a subject
 * that no longer exists comes back as "record deleted" with no link.
 *
 * Labels carry only what the linked page already shows (a player's name, a
 * transaction's title) — never a rental's recipient or other personal data.
 */
final class ActivitySubjectLink
{
    /** Relations a subject type needs for its label and URL, eager-loaded with it. */
    private const WITH = [
        PlayerDocument::class => ['type', 'player'],
        PlayerAcademicRecord::class => ['academicYear.player'],
        EquipmentRental::class => ['equipmentItem.catalog'],
        EquipmentItem::class => ['catalog'],
        TrainingSession::class => ['category'],
    ];

    /**
     * The modules whose view right a viewer needs to see a subject's label and
     * link (the module guarding the linked page, plus players when the label
     * names a player). Subject types not listed are shown as is.
     */
    private const MODULES = [
        Player::class => ['players'],
        PlayerAcademicRecord::class => ['players'],
        PlayerDocument::class => ['documents', 'players'],
        Transaction::class => ['transactions'],
        PaymentOrder::class => ['payment_orders'],
        PurchaseOrder::class => ['purchase_orders'],
        MailEntry::class => ['mail'],
        MissionOrder::class => ['missions'],
        FinanceTransfer::class => ['finance'],
        Subscription::class => ['subscriptions'],
        MemberJob::class => ['jobs'],
        EquipmentCatalog::class => ['equipment'],
        EquipmentItem::class => ['equipment'],
        EquipmentRental::class => ['equipment'],
        InventorySession::class => ['inventory'],
        BoardMeeting::class => ['board'],
        BoardTask::class => ['board'],
        Activity::class => ['activities'],
        LiteraryReport::class => ['literary_reports'],
        TrainingSession::class => ['attendance'],
        User::class => ['users'],
        Role::class => ['users'],
    ];

    /**
     * Load the subjects of many logs at once: one query per subject type,
     * whatever the number of logs. Sets each log's `subject` relation (null
     * when the row is gone).
     *
     * @param  iterable<ActivityLog>  $logs
     */
    public static function preload(iterable $logs): void
    {
        $pending = Collection::make($logs)->filter(
            fn (ActivityLog $log) => $log->subject_type !== null
                && $log->subject_id !== null
                && ! $log->relationLoaded('subject'),
        );

        foreach ($pending->groupBy('subject_type') as $type => $group) {
            $class = self::modelClass((string) $type);
            $models = $class === null
                ? Collection::make()
                : $class::query()
                    ->with(self::WITH[$class] ?? [])
                    ->whereKey($group->pluck('subject_id')->unique()->values()->all())
                    ->get()
                    ->keyBy(fn (Model $model) => (string) $model->getKey());

            foreach ($group as $log) {
                $log->setRelation('subject', $models->get((string) $log->subject_id));
            }
        }
    }

    /** @return array{label: string, url: ?string, deleted: bool} */
    public static function for(ActivityLog $log, ?User $viewer = null): array
    {
        if ($log->subject_type === null || $log->subject_id === null) {
            return ['label' => self::propertiesLabel($log->properties ?? []), 'url' => null, 'deleted' => false];
        }

        if (! $log->relationLoaded('subject')) {
            self::preload([$log]);
        }

        $subject = $log->getRelation('subject');

        if (! $subject instanceof Model) {
            return ['label' => UiLang::get('activity.record_deleted', 'Record deleted'), 'url' => null, 'deleted' => true];
        }

        // A subject from a module the viewer cannot view comes back neutral —
        // the action's label and the record's id, no link — so the activity
        // pages never reveal another module's data (or link to a 403).
        if ($viewer !== null && ! self::canSee($viewer, $subject)) {
            return [
                'label' => UiLang::get('activity.action.'.$log->action, $log->action).' #'.$log->subject_id,
                'url' => null,
                'deleted' => false,
                'neutral' => true,
            ];
        }

        [$label, $url] = self::describe($subject);

        // Settings lists share one action code: say which list.
        if (($kind = self::kindLabel($log->properties ?? [])) !== null) {
            $label = $kind.' · '.$label;
        }

        return ['label' => $label, 'url' => $url, 'deleted' => false];
    }

    private static function canSee(User $viewer, Model $subject): bool
    {
        foreach (self::MODULES as $class => $modules) {
            if ($subject instanceof $class) {
                foreach ($modules as $module) {
                    if (! $viewer->hasPermission($module, 'view')) {
                        return false;
                    }
                }

                return true;
            }
        }

        return true;
    }

    /** @return class-string<Model>|null */
    private static function modelClass(string $type): ?string
    {
        $class = Relation::getMorphedModel($type) ?? $type;

        return class_exists($class) && is_subclass_of($class, Model::class) ? $class : null;
    }

    /** @return array{0: string, 1: ?string} */
    private static function describe(Model $subject): array
    {
        return match (true) {
            $subject instanceof Player => [$subject->fullname, PlayerTab::url($subject)],
            $subject instanceof Transaction => [
                self::filled($subject->title) ?? self::amount($subject->amount),
                route('transactions.show', $subject),
            ],
            $subject instanceof PaymentOrder => [
                $subject->reference.' · '.$subject->subject,
                route('payment-orders.show', $subject),
            ],
            // The route comes with the controller (Task 5); a link is only built when a log is displayed.
            $subject instanceof PurchaseOrder => [
                UiLang::get('pur.title').' '.$subject->reference,
                route('purchase-orders.show', $subject),
            ],
            // The route comes with the controller (Task 4); a link is only built when a log is displayed.
            $subject instanceof MailEntry => [
                UiLang::get('mreg.title').' '.$subject->reference,
                route('mail.show', $subject),
            ],
            // The route comes with the controller (Task 5); a link is only built when a log is displayed.
            $subject instanceof MissionOrder => [
                UiLang::get('mis.title').' · '.$subject->destination,
                route('missions.show', $subject),
            ],
            $subject instanceof FinanceTransfer => [
                self::amount($subject->amount).(self::filled($subject->reference) !== null ? ' · '.$subject->reference : ''),
                route('finance.registers.index'),
            ],
            $subject instanceof Subscription => [(string) $subject->name, route('subscriptions.show', $subject)],
            $subject instanceof MemberJob => [(string) $subject->name, route('jobs.index')],
            $subject instanceof PlayerAcademicRecord => self::playerPart(
                $subject->academicYear?->player,
                (string) $subject->period,
                PlayerTab::STUDIES,
            ),
            $subject instanceof PlayerDocument => self::playerPart(
                $subject->player,
                (string) ($subject->type?->localized_name ?? ''),
                PlayerTab::DOCUMENTS,
            ),
            $subject instanceof EquipmentCatalog => [(string) $subject->name, route('equipment.catalogs.show', $subject)],
            $subject instanceof EquipmentItem => [self::itemLabel($subject), route('equipment.items.history', $subject)],
            $subject instanceof EquipmentRental => $subject->equipmentItem === null
                ? ['#'.$subject->getKey(), null]
                : [self::itemLabel($subject->equipmentItem), route('equipment.items.history', $subject->equipmentItem)],
            $subject instanceof InventorySession => [
                self::filled($subject->reference) ?? '#'.$subject->getKey(),
                route('inventory.show', $subject),
            ],
            $subject instanceof BoardMeeting => [(string) $subject->title, route('board.meetings.show', $subject)],
            $subject instanceof BoardTask => [(string) $subject->title, route('board.tasks')],
            $subject instanceof Activity => [(string) $subject->title, route('activities.show', $subject)],
            $subject instanceof LiteraryReport => [(string) $subject->title, route('literary-reports.edit', $subject)],
            $subject instanceof TrainingSession => [
                ((string) $subject->category?->localized_name).' · '.$subject->date,
                route('attendance.sessions.show', $subject),
            ],
            $subject instanceof Team => [(string) $subject->name, route('teams.show', $subject)],
            $subject instanceof Competition => [(string) $subject->name, route('competitions.show', $subject)],
            $subject instanceof Game => [
                ((string) $subject->opponent?->name).' · '.$subject->date,
                route('games.show', $subject),
            ],
            $subject instanceof User => [$subject->fullname, route('users.edit', $subject)],
            $subject instanceof Role => [
                (string) ($subject->name[app()->getLocale()] ?? $subject->name['en'] ?? $subject->key),
                route('roles.index'),
            ],
            default => [
                self::filled($subject->getAttribute('localized_name'))
                    ?? self::filled(is_string($subject->getAttribute('name')) ? $subject->getAttribute('name') : null)
                    ?? '#'.$subject->getKey(),
                null,
            ],
        };
    }

    /**
     * Records that belong to a player (documents, grades) link to the player's
     * page, opened on their tab (spec 2026-12-20 §2).
     *
     * @return array{0: string, 1: ?string}
     */
    private static function playerPart(?Player $player, string $what, string $tab): array
    {
        if ($player === null) {
            return [$what !== '' ? $what : '—', null];
        }

        return [
            $what !== '' ? $what.' · '.$player->fullname : $player->fullname,
            PlayerTab::url($player, $tab),
        ];
    }

    private static function itemLabel(EquipmentItem $item): string
    {
        return self::filled($item->designation)
            ?? self::filled($item->unique_identifier)
            ?? self::filled($item->catalog?->name)
            ?? '#'.$item->getKey();
    }

    /** The list a settings event belongs to ("Categories"), from its `kind`. */
    private static function kindLabel(array $properties): ?string
    {
        $kind = $properties['kind'] ?? null;

        return is_string($kind) && $kind !== '' ? UiLang::get('activity.kind.'.$kind, $kind) : null;
    }

    /** Events without a subject: imports by their row count, settings by their list. */
    private static function propertiesLabel(array $properties): string
    {
        if (($kind = self::kindLabel($properties)) !== null) {
            return $kind;
        }

        if (isset($properties['count']) && is_numeric($properties['count'])) {
            return str_replace('{count}', (string) (int) $properties['count'], UiLang::get('activity.rows_count', '{count} rows'));
        }

        return '—';
    }

    private static function amount(mixed $amount): string
    {
        return number_format((float) $amount, 2, '.', ' ');
    }

    private static function filled(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
