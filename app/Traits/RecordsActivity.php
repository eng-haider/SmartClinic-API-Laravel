<?php

namespace App\Traits;

use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * Records in the clinic's activity_log table (spatie/laravel-activitylog v4) who created,
 * changed, deleted or restored a record, and which fields changed from what to what.
 * The user is the one the JWT middleware logged in; the log name is the table name.
 *
 * Optional per model:
 *   protected array $activityLogIgnore = [...]; // never logged (tokens that change by themselves)
 *   protected array $activityLogMasked = [...]; // logged as changed, value hidden (passwords)
 *
 * Only Eloquent events are logged: DB::table() writes, saveQuietly(), updateQuietly() and
 * Model::withoutEvents() are not, nor anything while activity()->disableLogging() is on.
 */
trait RecordsActivity
{
    use LogsActivity {
        shouldLogEvent as private spatieShouldLogEvent;
        attributeValuesToBeLogged as private spatieAttributeValuesToBeLogged;
    }

    public function getActivitylogOptions(): LogOptions
    {
        // Timestamps and the editor's id change on every save and say nothing new
        $ignored = array_merge(['created_at', 'updated_at', 'updator_id'], $this->activityLogIgnoredAttributes());

        return LogOptions::defaults()
            ->useLogName($this->getTable())
            ->logAll()
            ->logExcept($ignored)
            ->logOnlyDirty()
            ->dontLogIfAttributesChangedOnly($ignored)
            ->dontSubmitEmptyLogs();
    }

    /**
     * The changes to store: on an update only the columns the UPDATE wrote, and masked
     * attributes' values replaced, so the log shows that a password changed without
     * holding the hash.
     */
    public function attributeValuesToBeLogged(string $processingEvent): array
    {
        $changes = $this->spatieAttributeValuesToBeLogged($processingEvent);

        // The package compares the reloaded row with the attributes this instance had. A
        // record created and edited in the same request lacks its database defaults, so
        // they would show as "null → 1" although the update never touched them.
        if ($processingEvent === 'updated') {
            $written = array_keys($this->getChanges());
            foreach (['attributes', 'old'] as $side) {
                if (isset($changes[$side])) {
                    $changes[$side] = array_intersect_key($changes[$side], array_flip($written));
                }
            }
        }

        foreach ($this->activityLogMaskedAttributes() as $attribute) {
            foreach (['attributes', 'old'] as $side) {
                if (isset($changes[$side]) && array_key_exists($attribute, $changes[$side])) {
                    $changes[$side][$attribute] = '********';
                }
            }
        }

        return $changes;
    }

    protected function shouldLogEvent(string $eventName): bool
    {
        return $this->spatieShouldLogEvent($eventName) && self::activityLogTableExists();
    }

    protected function activityLogIgnoredAttributes(): array
    {
        return property_exists($this, 'activityLogIgnore') ? $this->activityLogIgnore : [];
    }

    protected function activityLogMaskedAttributes(): array
    {
        return property_exists($this, 'activityLogMasked') ? $this->activityLogMasked : [];
    }

    /**
     * Whether activity_log exists in the database activities are written to (the clinic's).
     * Saving a patient or a bill must keep working in a clinic whose migrations have not
     * run yet, so logging is skipped there instead of failing the save. Only "exists" is
     * remembered, per database, so a clinic is logged as soon as it is migrated.
     */
    private static function activityLogTableExists(): bool
    {
        static $existing = [];

        $connection = DB::connection(config('activitylog.database_connection'));
        $key = $connection->getName() . '|' . $connection->getDatabaseName();

        if (!isset($existing[$key])) {
            if (!$connection->getSchemaBuilder()->hasTable(config('activitylog.table_name', 'activity_log'))) {
                return false;
            }
            $existing[$key] = true;
        }

        return true;
    }
}
