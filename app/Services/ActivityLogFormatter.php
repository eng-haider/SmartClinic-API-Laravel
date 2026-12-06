<?php

namespace App\Services;

use App\Models\Bill;
use App\Models\CaseCategory;
use App\Models\CaseModel;
use App\Models\ClinicExpenseCategory;
use App\Models\Image;
use App\Models\Note;
use App\Models\Patient;
use App\Models\Status;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Turns activity_log rows into what the Activity Log page shows: who, when, which
 * record (with a readable label and its patient), and each changed field as
 * old → new, with ids of people, patients, categories and statuses resolved to names.
 *
 * Everything is loaded in a few batched queries per page, never per row.
 */
class ActivityLogFormatter
{
    /** Changed fields whose ids are shown as names: field => lookup */
    private const REFERENCES = [
        'doctor_id' => 'users',
        'doctors_id' => 'users',
        'creator_id' => 'users',
        'patient_id' => 'patients',
        'case_categores_id' => 'categories',
        'status_id' => 'statuses',
        'clinic_expense_category_id' => 'expense_categories',
    ];

    /** Not worth a line when a record is created or deleted (ids and internal class names) */
    private const HIDDEN_ON_SNAPSHOT = ['id', 'deleted_at', 'billable_type', 'noteable_type', 'imageable_type'];

    private string $locale = 'ar';

    /** @var array<string, array<int, string>> lookup => id => name */
    private array $names = [];

    /** @var array<string, Collection<int, Model>> morph type => subjects by id */
    private array $subjects = [];

    public function format(Collection $activities, string $locale = 'ar'): array
    {
        $this->locale = $locale;
        $this->loadSubjects($activities);
        $this->loadNames($activities);

        return $activities->map(fn ($activity) => $this->formatOne($activity))->all();
    }

    private function formatOne($activity): array
    {
        $subject = $this->subjects[$activity->subject_type][$activity->subject_id] ?? null;
        $properties = $activity->properties?->toArray() ?? [];
        $snapshot = $properties['attributes'] ?? $properties['old'] ?? [];
        $patientId = $this->patientIdOf($activity, $subject, $snapshot);

        return [
            'id' => $activity->id,
            'event' => $activity->event ?: $activity->description,
            'type' => $activity->log_name,
            'created_at' => $activity->created_at?->toIso8601String(),
            'causer' => $activity->causer_id
                ? ['id' => (int) $activity->causer_id, 'name' => $this->names['users'][$activity->causer_id] ?? null]
                : null,
            'subject' => [
                'type' => $activity->subject_type,
                'id' => $activity->subject_id ? (int) $activity->subject_id : null,
                'label' => $this->labelOf($activity, $subject, $snapshot),
                // Deleted since (soft or for good): the page can't open it
                'deleted' => !$subject || ($subject->deleted_at ?? null) !== null,
            ],
            'patient' => $patientId
                ? ['id' => $patientId, 'name' => $this->names['patients'][$patientId] ?? null]
                : null,
            'changes' => $this->changesOf($activity->event, $properties),
        ];
    }

    /**
     * Each changed field: [field, old, new] plus old_display/new_display for ids
     * that stand for a person, patient, category or status.
     */
    private function changesOf(?string $event, array $properties): array
    {
        $new = $properties['attributes'] ?? [];
        $old = $properties['old'] ?? [];
        $snapshot = in_array($event, ['created', 'deleted'], true);

        $changes = [];
        foreach (array_unique(array_merge(array_keys($new), array_keys($old))) as $field) {
            $oldValue = $old[$field] ?? null;
            $newValue = $new[$field] ?? null;

            // A new or deleted record lists what it holds, not its empty fields
            if ($snapshot && (in_array($field, self::HIDDEN_ON_SNAPSHOT, true) || $this->isEmpty($oldValue) && $this->isEmpty($newValue))) {
                continue;
            }

            $change = ['field' => $field, 'old' => $oldValue, 'new' => $newValue];
            if ($lookup = self::REFERENCES[$field] ?? null) {
                $change['old_display'] = $this->nameOf($lookup, $oldValue);
                $change['new_display'] = $this->nameOf($lookup, $newValue);
            }
            $changes[] = $change;
        }

        return $changes;
    }

    private function labelOf($activity, ?Model $subject, array $snapshot): string
    {
        $record = $subject ? $subject->getAttributes() : $snapshot;
        $patient = $this->names['patients'][$record['patient_id'] ?? null] ?? null;
        $join = fn (...$parts) => implode(' — ', array_filter($parts, fn ($p) => $p !== null && $p !== ''));

        $label = match ($this->classOf($activity->subject_type)) {
            Patient::class => $record['name'] ?? null,
            CaseModel::class => $join($this->nameOf('categories', $record['case_categores_id'] ?? null), $patient),
            Bill::class => $join(isset($record['price']) ? number_format((float) $record['price']) : null, $patient),
            \App\Models\Reservation::class => $join(substr((string) ($record['reservation_start_date'] ?? ''), 0, 10), $patient),
            \App\Models\Recipe::class => $patient,
            Note::class => Str::limit(strip_tags((string) ($record['content'] ?? '')), 60),
            Image::class => $record['alt_text'] ?? basename((string) ($record['path'] ?? '')),
            \App\Models\ClinicSetting::class => $record['setting_key'] ?? null,
            default => $record['name'] ?? null,
        };

        return $label !== null && $label !== '' ? $label : '#' . $activity->subject_id;
    }

    /**
     * The patient a record belongs to: itself, its patient_id, or (notes and images
     * of a case) the case's patient.
     */
    private function patientIdOf($activity, ?Model $subject, array $snapshot): ?int
    {
        $class = $this->classOf($activity->subject_type);
        $record = $subject ? $subject->getAttributes() : $snapshot;

        if ($class === Patient::class) {
            return $activity->subject_id ? (int) $activity->subject_id : null;
        }
        if (!empty($record['patient_id'])) {
            return (int) $record['patient_id'];
        }

        // Notes and images hang off a case (or, for images, a patient)
        foreach (['noteable', 'imageable'] as $morph) {
            $type = $record["{$morph}_type"] ?? null;
            $id = $record["{$morph}_id"] ?? null;
            if (!$type || !$id) {
                continue;
            }
            if ($this->classOf($type) === Patient::class || stripos($type, 'patient') !== false) {
                return (int) $id;
            }
            $caseId = (int) $id;
            return isset($this->names['case_patients'][$caseId]) ? (int) $this->names['case_patients'][$caseId] : null;
        }

        return null;
    }

    /**
     * The records the activities are about, soft-deleted ones included, by morph type.
     */
    private function loadSubjects(Collection $activities): void
    {
        $this->subjects = [];

        foreach ($activities->whereNotNull('subject_id')->groupBy('subject_type') as $type => $group) {
            $class = $this->classOf($type);
            if (!class_exists($class) || !is_subclass_of($class, Model::class)) {
                continue;
            }

            $query = $class::query();
            if (in_array(SoftDeletes::class, class_uses_recursive($class), true)) {
                $query->withTrashed();
            }

            $this->subjects[$type] = $query->whereKey($group->pluck('subject_id')->unique()->all())->get()->keyBy('id');
        }
    }

    /**
     * Names for every id the page shows: causers, patients, and referenced fields.
     */
    private function loadNames(Collection $activities): void
    {
        $ids = ['users' => [], 'patients' => [], 'categories' => [], 'statuses' => [], 'expense_categories' => [], 'cases' => []];

        foreach ($activities as $activity) {
            if ($activity->causer_id) {
                $ids['users'][] = $activity->causer_id;
            }

            $properties = $activity->properties?->toArray() ?? [];
            $subject = $this->subjects[$activity->subject_type][$activity->subject_id] ?? null;
            $records = [$properties['attributes'] ?? [], $properties['old'] ?? [], $subject?->getAttributes() ?? []];

            foreach ($records as $record) {
                foreach (self::REFERENCES as $field => $lookup) {
                    if (!empty($record[$field]) && is_scalar($record[$field])) {
                        $ids[$lookup][] = $record[$field];
                    }
                }
                foreach (['noteable', 'imageable'] as $morph) {
                    $type = $record["{$morph}_type"] ?? null;
                    if ($type && !empty($record["{$morph}_id"]) && $this->classOf($type) === CaseModel::class) {
                        $ids['cases'][] = $record["{$morph}_id"];
                    }
                }
            }
            if ($this->classOf($activity->subject_type) === Patient::class && $activity->subject_id) {
                $ids['patients'][] = $activity->subject_id;
            }
        }

        // Takes the list itself: an arrow function would capture $ids before the
        // case patients below are added to it
        $unique = fn (array $values) => array_values(array_unique(array_map('intval', $values)));

        // Patients of the cases that notes/images hang off
        $this->names['case_patients'] = $ids['cases']
            ? CaseModel::withTrashed()->whereKey($unique($ids['cases']))->pluck('patient_id', 'id')->all()
            : [];
        $ids['patients'] = array_merge($ids['patients'], array_values($this->names['case_patients']));

        $this->names['users'] = $ids['users'] ? User::withTrashed()->whereKey($unique($ids['users']))->pluck('name', 'id')->all() : [];
        $this->names['patients'] = $ids['patients'] ? Patient::withTrashed()->whereKey($unique($ids['patients']))->pluck('name', 'id')->all() : [];
        $this->names['categories'] = $ids['categories']
            ? CaseCategory::withTrashed()->whereKey($unique($ids['categories']))->get()
                ->mapWithKeys(fn ($c) => [$c->id => $this->localized($c->name_ar ?? null, $c->name_en ?? null) ?? $c->name])->all()
            : [];
        $this->names['statuses'] = $ids['statuses']
            ? Status::withTrashed()->whereKey($unique($ids['statuses']))->get()
                ->mapWithKeys(fn ($s) => [$s->id => $this->localized($s->name_ar, $s->name_en)])->all()
            : [];
        $this->names['expense_categories'] = $ids['expense_categories']
            ? ClinicExpenseCategory::withTrashed()->whereKey($unique($ids['expense_categories']))->pluck('name', 'id')->all()
            : [];
    }

    private function nameOf(string $lookup, $id): ?string
    {
        if ($id === null || $id === '' || !is_scalar($id)) {
            return null;
        }

        return $this->names[$lookup][(int) $id] ?? null;
    }

    private function localized(?string $ar, ?string $en): ?string
    {
        return $this->locale === 'en' ? ($en ?: $ar) : ($ar ?: $en);
    }

    private function classOf(?string $type): string
    {
        return $type ? (Relation::getMorphedModel($type) ?? $type) : '';
    }

    private function isEmpty($value): bool
    {
        return $value === null || $value === '' || $value === [];
    }
}
