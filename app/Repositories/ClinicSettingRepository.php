<?php

namespace App\Repositories;

use App\Models\ClinicSetting;
use App\Models\SettingDefinition;
use Illuminate\Support\Collection;

class ClinicSettingRepository extends BaseRepository
{
    /**
     * How baby (primary) teeth are labelled on the dental chart.
     * 'fdi' -> 51-85, 'universal' -> A-T, 'palmer' -> A-E per quadrant.
     * Cases are always STORED with the FDI number - this only changes the label,
     * so switching notation never touches existing data.
     */
    public const BABY_TEETH_NOTATION_KEY = 'baby_teeth_notation';
    public const BABY_TEETH_NOTATIONS = ['fdi', 'universal', 'palmer'];
    public const DEFAULT_BABY_TEETH_NOTATION = 'fdi';

    /**
     * When on, the dashboard opens with its counts and amounts hidden and
     * shows a button to reveal them. Off (and missing) means always shown.
     */
    public const HIDE_DASHBOARD_NUMBERS_KEY = 'hide_dashboard_numbers';

    /**
     * When on, case categories can be put in departments (e.g. Orthodontics,
     * Cosmetic) and the cases and bills pages can be filtered by department.
     * Off (and missing) hides departments everywhere.
     */
    public const ENABLE_DEPARTMENTS_KEY = 'enable_departments';

    /**
     * When on, the Orthodontics module (cephalometric, 3D model, CBCT and
     * facial analysis) appears inside cases whose category is flagged
     * is_orthodontic. Off (and missing) hides it and its API refuses requests;
     * saved orthodontic records are kept either way.
     */
    public const ENABLE_ORTHODONTICS_KEY = 'enable_orthodontics';

    /**
     * When on, the patient page has a "3D Imaging" tab (experimental) for CBCT
     * scans, opened in the implant planner. Off (and missing) hides it and its
     * API refuses requests; scans and plans are kept either way.
     */
    public const ENABLE_3D_IMAGING_KEY = 'enable_3d_imaging';

    /**
     * When on, an orthodontic case on the patient page shows a summary card, and
     * follow-up sessions are added in the orthodontics window. Off (and missing)
     * keeps the notes box under the case. A display choice only: notes are the same.
     */
    public const ORTHODONTICS_NEW_UI_KEY = 'orthodontics_new_ui';

    /**
     * When on, the menu has the patient raffle page (a winner drawn among patients
     * whose total bills reach an amount). On by default; off hides it. The page reads
     * the patient accounts report, which keeps its own view-reports check.
     */
    public const ENABLE_PATIENT_RAFFLE_KEY = 'enable_patient_raffle';

    /**
     * When on, picking a case category on the patient's dental chart opens the
     * add-case dialog (to enter price, status, notes) instead of creating the
     * case straight away. Off (and missing) keeps the direct create.
     */
    public const CASE_DIALOG_ON_CATEGORY_KEY = 'case_dialog_on_category';

    /**
     * When on, the add-patient dialog has a field for a second phone number
     * (patients.phone2). Off (and missing) hides the field; a second number
     * already saved is kept and still shown on the patient's page.
     */
    public const SHOW_PATIENT_PHONE2_KEY = 'show_patient_phone2';

    /**
     * When on, the add-patient dialog has a field for systemic conditions
     * (patients.systemic_conditions). Off (and missing) hides it there; the edit
     * dialog always has it. A display setting, so secretaries' forms follow it.
     */
    public const SHOW_PATIENT_SYSTEMIC_KEY = 'show_patient_systemic_conditions';

    /**
     * When on, each reservation on the reservations calendar also shows the
     * doctor's name. Off (and missing) shows the time and patient only.
     */
    public const SHOW_CALENDAR_DOCTOR_KEY = 'show_calendar_doctor';

    /**
     * When on, adding a case, bill or prescription for a patient marks their
     * reservation for today completed (ReservationAutoComplete). Off (and
     * missing) leaves reservation statuses to staff.
     */
    public const AUTO_COMPLETE_RESERVATION_KEY = 'auto_complete_reservation';

    /**
     * What the patient form asks for: 'birth_date' (the age is worked out from it
     * and stays current) or 'age' (a plain number of years). Both columns always
     * exist - this only picks which one staff fill in.
     */
    public const PATIENT_AGE_INPUT_KEY = 'patient_age_input';
    public const PATIENT_AGE_INPUTS = ['birth_date', 'age'];
    public const DEFAULT_PATIENT_AGE_INPUT = 'birth_date';

    /**
     * How the waiting list shows today's reservations: 'table' (the original
     * data table) or 'cards' (queue numbers, next patient highlighted).
     */
    public const WAITING_LIST_STYLE_KEY = 'waiting_list_style';
    public const WAITING_LIST_STYLES = ['table', 'cards'];
    public const DEFAULT_WAITING_LIST_STYLE = 'table';

    /**
     * When on, a patient's payments on one case also settle their other cases with
     * the same doctor, on the Bills page and on the patient page (so it is a display
     * setting, which every signed-in user can read). Off (and missing) keeps a balance
     * per case, where overpaying one case never settles another.
     * Set with: php artisan clinic:balance-per-patient
     */
    public const BALANCE_PER_PATIENT_KEY = 'balance_per_patient';

    /**
     * When on, the API refuses a payment on a case without a price, payments over the
     * price and a price below what was paid (CasePaymentGuard). Off (and missing)
     * accepts them. Set with: php artisan clinic:strict-payments
     */
    public const STRICT_PAYMENTS_KEY = 'strict_payments';

    /**
     * When on, every doctor sees only their own cases and expenses (see OwnDataOnly).
     * Only clinic admins may change it. Off (and missing) shows doctors the whole clinic
     * as their permissions allow.
     */
    public const DOCTORS_OWN_DATA_ONLY_KEY = 'doctors_own_data_only';

    public function __construct(ClinicSetting $model)
    {
        parent::__construct($model);
    }

    /**
     * Get all settings for a specific clinic.
     */
    public function getAllByClinic(): Collection
    {
        // Don't eager load 'definition' - it's in central DB, not tenant DB
        $query = $this->query();
        
        return $query->orderBy('setting_key')->get();
    }

    /**
     * Get all settings grouped by category.
     * Groups settings by inferring category from setting key prefix.
     */
    public function getAllByClinicGrouped(): array
    {
        // Don't eager load 'definition' - it's in central DB, not tenant DB
        $query = $this->query();
        
        $settings = $query->get();

        // Group by category (inferred from setting key or default)
        $grouped = [];
        $categories = SettingDefinition::categories();

        foreach ($categories as $categoryKey => $categoryLabel) {
            $grouped[$categoryKey] = [
                'label' => $categoryLabel,
                'settings' => [],
            ];
        }

        foreach ($settings as $setting) {
            // Infer category from setting key
            $category = $this->inferCategory($setting->setting_key);
            
            if (!isset($grouped[$category])) {
                $grouped[$category] = [
                    'label' => $category,
                    'settings' => [],
                ];
            }

            // The logo is stored as a disk-relative path; hand the client a URL it can
            // actually render (the raw path stays available in setting_value_raw).
            $value = $setting->setting_key === 'logo'
                ? ClinicSetting::fileUrl($setting->setting_value)
                : $setting->getValue();

            $grouped[$category]['settings'][] = [
                'id' => $setting->id,
                'setting_key' => $setting->setting_key,
                'setting_value' => $value,
                'setting_value_raw' => $setting->setting_value,
                'setting_type' => $setting->setting_type,
                'description' => $setting->description,
                'is_required' => false, // Default since we don't have definition
                'display_order' => $this->getDisplayOrder($setting->setting_key),
                'is_active' => $setting->is_active,
                'updated_at' => $setting->updated_at?->format('Y-m-d H:i:s'),
            ];
        }

        // Sort settings within each category by display_order
        foreach ($grouped as $category => &$data) {
            usort($data['settings'], fn($a, $b) => $a['display_order'] <=> $b['display_order']);
        }

        // Remove empty categories
        $grouped = array_filter($grouped, fn($data) => !empty($data['settings']));

        return $grouped;
    }

    /**
     * The 'display' category alone, in the same shape as getAllByClinicGrouped().
     */
    public function getDisplaySettingsGrouped(): array
    {
        return array_intersect_key($this->getAllByClinicGrouped(), ['display' => true]);
    }

    /**
     * Get a specific setting by key for a clinic.
     */
    public function getByKey( string $key): ?ClinicSetting
    {
        // Don't eager load 'definition' - it's in central DB, not tenant DB
        $query = $this->query()->where('setting_key', $key);
        
        return $query->first();
    }

    /**
     * Update only the value of a clinic setting.
     * Does not allow creating new settings (must exist from definition).
     */
    public function updateValue(string $key, $value): ?ClinicSetting
    {
        $setting = $this->getByKey($key);
        
        if (!$setting) {
            return null;
        }

        $setting->setting_value = $this->prepareValue($this->normalizeValue($key, $value), $setting->setting_type);
        $setting->save();

        return $setting->fresh();
    }

    /**
     * Update or create a clinic setting.
     */
    public function updateOrCreate(string $key, array $data): ClinicSetting
    {
        $settingData = [
            'setting_key' => $key,
            'setting_value' => $this->prepareValue(
                $this->normalizeValue($key, $data['setting_value'] ?? ''),
                $data['setting_type'] ?? 'string'
            ),
            'setting_type' => $data['setting_type'] ?? 'string',
            'description' => $data['description'] ?? null,
            'is_active' => $data['is_active'] ?? true,
        ];

        $whereConditions = ['setting_key' => $key];

        return $this->model->updateOrCreate($whereConditions, $settingData);
    }

    /**
     * Delete a setting by ID.
     */
    public function delete(int $id): bool
    {
        return $this->query()->where('id', $id)->delete();
    }

    /**
     * Get active settings for a clinic.
     */
    public function getActiveByClinic(): Collection
    {
        $query = $this->query()->where('is_active', true);
        
        return $query->orderBy('setting_key')->get();
    }

    /**
     * Get settings by type.
     */
    public function getByType( string $type): Collection
    {
        $query = $this->query()->where('setting_type', $type);
        
        return $query->orderBy('setting_key')->get();
    }

    /**
     * Prepare value based on type for storage.
     */
    private function normalizeValue(string $key, $value)
    {
        // Guard the keys that only accept a known set of values, so a typo from
        // any client cannot leave the chart with a notation nothing understands.
        if ($key === self::BABY_TEETH_NOTATION_KEY) {
            return in_array($value, self::BABY_TEETH_NOTATIONS, true)
                ? $value
                : self::DEFAULT_BABY_TEETH_NOTATION;
        }

        if ($key === self::PATIENT_AGE_INPUT_KEY) {
            return in_array($value, self::PATIENT_AGE_INPUTS, true)
                ? $value
                : self::DEFAULT_PATIENT_AGE_INPUT;
        }

        if ($key === self::WAITING_LIST_STYLE_KEY) {
            return in_array($value, self::WAITING_LIST_STYLES, true)
                ? $value
                : self::DEFAULT_WAITING_LIST_STYLE;
        }

        return $value;
    }

    /**
     * Prepare a value for storage based on its type.
     */
    private function prepareValue($value, string $type): string
    {
        return match ($type) {
            'boolean' => $value ? '1' : '0',
            'integer' => (string) (int) $value,
            'json' => is_string($value) ? $value : json_encode($value),
            default => is_array($value) ? json_encode($value) : (string) $value,
        };
    }

    /**
     * Search settings by key pattern.
     */
    public function searchByKey( string $searchTerm): Collection
    {
        $query = $this->query()->where('setting_key', 'like', "%{$searchTerm}%");
        
        return $query->orderBy('setting_key')->get();
    }

    /**
     * Get multiple settings by keys.
     */
    public function getByKeys( array $keys): Collection
    {
        $query = $this->query()->whereIn('setting_key', $keys);
        
        return $query->get()->keyBy('setting_key');
    }

    /**
     * Whether the dashboard should open with its numbers hidden.
     */
    public function hideDashboardNumbers(): bool
    {
        return (bool) $this->getByKey(self::HIDE_DASHBOARD_NUMBERS_KEY)?->getValue();
    }

    /**
     * Whether patients are entered with a birth date or an age ('birth_date' when
     * the setting is missing, e.g. a clinic whose migrations have not run yet).
     */
    public function patientAgeInput(): string
    {
        return $this->normalizeValue(
            self::PATIENT_AGE_INPUT_KEY,
            $this->getByKey(self::PATIENT_AGE_INPUT_KEY)?->getValue()
        );
    }

    /**
     * The clinic's public identity: what an unauthenticated visitor is allowed
     * to see about the clinic itself (booking page, public patient profile).
     *
     * Kept here rather than in each controller so every public surface shows
     * the same branding.
     */
    public function publicIdentity(): array
    {
        $settings = $this->getByKeys([
            'clinic_name', 'logo', 'phone', 'email', 'address', 'working_hours',
            'location', 'website', 'whatsapp', 'facebook', 'instagram', 'twitter',
            'theme_color', 'currency', 'enable_online_booking', 'public_site_enabled',
            'clinic_description', 'hero_image', 'timezone',
            self::BABY_TEETH_NOTATION_KEY,
        ]);

        // Do not use a truthy fallback here: false is meaningful for public
        // website/booking switches and must not be converted to null.
        $value = function (string $key) use ($settings) {
            $setting = $settings->get($key);
            return $setting ? $setting->getValue() : null;
        };

        return [
            'name' => $value('clinic_name'),
            'logo' => ClinicSetting::fileUrl($settings->get('logo')?->setting_value),
            'phone' => $value('phone'),
            'email' => $value('email'),
            'address' => $value('address'),
            'working_hours' => $value('working_hours'),
            'location' => $value('location'),
            'website' => $value('website'),
            'whatsapp' => $value('whatsapp'),
            'facebook' => $value('facebook'),
            'instagram' => $value('instagram'),
            'twitter' => $value('twitter'),
            'theme_color' => $value('theme_color'),
            'currency' => $value('currency') ?: 'IQD',
            'enable_online_booking' => (bool) $value('enable_online_booking'),
            // Empty is backwards-compatible: existing clinics remain enabled.
            'public_site_enabled' => $value('public_site_enabled') === null
                ? true
                : (bool) $value('public_site_enabled'),
            'description' => $value('clinic_description'),
            'hero_image' => ClinicSetting::fileUrl($settings->get('hero_image')?->setting_value),
            'timezone' => $value('timezone'),
            // The public patient profile draws the same dental chart, so it needs
            // to know how this clinic labels baby teeth.
            'baby_teeth_notation' => $this->normalizeValue(
                self::BABY_TEETH_NOTATION_KEY,
                $value(self::BABY_TEETH_NOTATION_KEY)
            ),
        ];
    }

    /**
     * Bulk update clinic settings.
     */
    public function bulkUpdate(array $settings): Collection
    {
        $results = collect();

        foreach ($settings as $key => $value) {
            $setting = $this->updateOrCreate($key, [
                'setting_value' => $value,
                'setting_type' => $this->inferType($value),
            ]);
            
            $results->push($setting);
        }

        return $results;
    }

    /**
     * Infer setting type from value.
     */
    private function inferType($value): string
    {
        if (is_bool($value)) {
            return 'boolean';
        }
        
        
        if (is_int($value)) {
            return 'integer';
        }
        
        if (is_array($value)) {
            return 'json';
        }
        
        return 'string';
    }

    /**
     * Infer category from setting key.
     * Maps setting keys to their categories without relying on central DB.
     */
    private function inferCategory(string $key): string
    {
        // General category
        if (in_array($key, ['clinic_name', 'logo', 'phone', 'email', 'address', 'clinic_reg_num', 'timezone', 'language', 'currency'])) {
            return 'general';
        }

        // Appointment category
        if (in_array($key, ['appointment_duration', 'working_hours', 'enable_online_booking', 'max_appointments_per_day', 'booking_time_mode'])) {
            return 'appointment';
        }

        // Notification category
        if (in_array($key, ['enable_sms', 'enable_email', 'enable_whatsapp', 'whatsapp_number', 'reminder_before_hours'])) {
            return 'notification';
        }

        // Financial category
        if (in_array($key, ['tax_rate', 'enable_invoicing', 'default_payment_method', 'doctor_bills_isolation', self::STRICT_PAYMENTS_KEY, self::DOCTORS_OWN_DATA_ONLY_KEY])) {
            return 'financial';
        }

        // Display category
        if (in_array($key, ['show_image_case', 'show_rx_id', 'teeth_v2', 'tooth_colors', self::BABY_TEETH_NOTATION_KEY, self::HIDE_DASHBOARD_NUMBERS_KEY, self::PATIENT_AGE_INPUT_KEY, self::ENABLE_DEPARTMENTS_KEY, self::ENABLE_ORTHODONTICS_KEY, self::ORTHODONTICS_NEW_UI_KEY, self::ENABLE_PATIENT_RAFFLE_KEY, self::ENABLE_3D_IMAGING_KEY, self::WAITING_LIST_STYLE_KEY, self::CASE_DIALOG_ON_CATEGORY_KEY, self::SHOW_PATIENT_PHONE2_KEY, self::SHOW_PATIENT_SYSTEMIC_KEY, self::BALANCE_PER_PATIENT_KEY, self::SHOW_CALENDAR_DOCTOR_KEY, self::AUTO_COMPLETE_RESERVATION_KEY])) {
            return 'display';
        }

        // Social category
        if (in_array($key, ['facebook_url', 'instagram_url', 'twitter_url'])) {
            return 'social';
        }

        // Medical category
        if (in_array($key, ['specializations'])) {
            return 'medical';
        }

        // Default to general
        return 'general';
    }

    /**
     * Get display order for a setting key.
     * Provides ordering without relying on central DB.
     */
    private function getDisplayOrder(string $key): int
    {
        $order = [
            // General (1-9)
            'clinic_name' => 1,
            'logo' => 2,
            'phone' => 3,
            'email' => 4,
            'address' => 5,
            'clinic_reg_num' => 6,
            'timezone' => 7,
            'language' => 8,
            'currency' => 9,

            // Appointment (10-13)
            'appointment_duration' => 10,
            'working_hours' => 11,
            'enable_online_booking' => 12,
            'max_appointments_per_day' => 13,

            // Notification (14-18)
            'enable_sms' => 14,
            'enable_email' => 15,
            'enable_whatsapp' => 16,
            'whatsapp_number' => 17,
            'reminder_before_hours' => 18,

            // Financial (19-22)
            'tax_rate' => 19,
            'enable_invoicing' => 20,
            'default_payment_method' => 21,
            'doctor_bills_isolation' => 22,
            'strict_payments' => 23,
            'doctors_own_data_only' => 24,

            // Display (22-25)
            'show_image_case' => 22,
            'show_rx_id' => 23,
            'teeth_v2' => 24,
            'tooth_colors' => 25,
            'baby_teeth_notation' => 26,
            'hide_dashboard_numbers' => 27,
            'patient_age_input' => 28,
            'enable_departments' => 29,
            'waiting_list_style' => 30,
            'case_dialog_on_category' => 31,
            'enable_orthodontics' => 32,
            'show_patient_phone2' => 33,
            'balance_per_patient' => 34,
            'show_patient_systemic_conditions' => 35,
            'show_calendar_doctor' => 36,
            'auto_complete_reservation' => 37,
            'enable_3d_imaging' => 38,
            'orthodontics_new_ui' => 39,
            'enable_patient_raffle' => 40,

            // Social (26-28)
            'facebook_url' => 26,
            'instagram_url' => 27,
            'twitter_url' => 28,

            // Medical (29)
            'specializations' => 29,
        ];

        return $order[$key] ?? 999; // Unknown settings go to the end
    }
}
