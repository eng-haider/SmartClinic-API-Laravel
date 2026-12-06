<?php

namespace App\Models;

use App\Traits\RecordsActivity;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

class CaseCategory extends Model
{
    use HasFactory, SoftDeletes, RecordsActivity;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'category_type',
        'is_orthodontic',
        'is_implant',
        'is_active',
        'department_id',
        'order',
        'item_cost',
        'without_detect_tooth',
    ];

    /**
     * Default attribute values, so a freshly created category is active
     * before it is reloaded from the database.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_active' => true,
    ];

    /**
     * The attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'order' => 'integer',
            'item_cost' => 'integer',
            'without_detect_tooth' => 'boolean',
            'is_orthodontic' => 'boolean',
            'is_implant' => 'boolean',
            'is_active' => 'boolean',
            'department_id' => 'integer',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /**
     * A dental category created without choosing is_implant (from the add-case
     * dialog, a seeder) is flagged when its name reads like an implant, so the
     * teeth chart shows its implants. A chosen value is always kept.
     */
    protected static function booted(): void
    {
        static::creating(function (CaseCategory $category) {
            // Nothing to fill in a clinic database not yet migrated to the flag.
            if ($category->getAttribute('is_implant') !== null
                || ! $category->getConnection()->getSchemaBuilder()->hasColumn($category->getTable(), 'is_implant')) {
                return;
            }
            $dental = in_array($category->category_type, [null, 'dental'], true);
            $category->is_implant = $dental && self::looksLikeImplant(
                $category->name,
                $category->getAttribute('name_ar'),
                $category->getAttribute('name_en'),
            );
        });
    }

    /**
     * Whether any of the names reads like a dental implant ("زراعة", "Implant",
     * "چاندنی ددان"). Only a default: the clinic decides with is_implant.
     */
    public static function looksLikeImplant(?string ...$names): bool
    {
        foreach ($names as $name) {
            if ($name === null || $name === '') {
                continue;
            }
            $normalized = mb_strtolower(preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $name));
            if (preg_match('/\bimplant|زرع|زراع|چاندن.*ددان/u', $normalized)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get the cases in this category.
     */
    public function cases()
    {
        return $this->hasMany(CaseModel::class, 'case_categores_id');
    }

    /**
     * The department this category belongs to (e.g. Orthodontics), if any.
     */
    public function department()
    {
        return $this->belongsTo(Department::class);
    }

    /**
     * Subquery of the ids of the categories in a department, for whereIn() on
     * cases.case_categores_id. Deleted categories are kept, so their old cases
     * still count for the department.
     */
    public static function idsInDepartment(int $departmentId): QueryBuilder
    {
        return DB::table('case_categories')
            ->select('id')
            ->where('department_id', $departmentId);
    }

    /**
     * Default warehouse items ("kit") consumed by cases of this category.
     */
    public function warehouseItems()
    {
        return $this->belongsToMany(WarehouseItem::class, 'case_category_warehouse_item', 'case_category_id', 'warehouse_item_id')
            ->withPivot(['quantity'])
            ->withTimestamps();
    }

    /**
     * Check if this is a dental category.
     */
    public function isDental(): bool
    {
        return $this->category_type === 'dental';
    }

    /**
     * Check if this is a beauty category.
     */
    public function isBeauty(): bool
    {
        return $this->category_type === 'beauty';
    }

    /**
     * Check if this dental category is flagged as orthodontics.
     * Used by the frontend to conditionally show orthodontics-only fields.
     */
    public function isOrthodontic(): bool
    {
        return (bool) $this->is_orthodontic;
    }

    /**
     * Whether cases of this category are dental implants: the teeth chart
     * draws an implant screw on their teeth, whatever the category is named.
     */
    public function isImplant(): bool
    {
        return (bool) $this->is_implant;
    }

    /**
     * Check if this category requires tooth detection.
     * Only dental categories can require tooth detection.
     */
    public function requiresToothDetection(): bool
    {
        return $this->isDental() && !$this->without_detect_tooth;
    }

    /**
     * Scope a query to only include active categories (the ones that can be
     * picked for a new case).
     */
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /**
     * Scope a query to only include dental categories.
     */
    public function scopeDental($query)
    {
        return $query->where('category_type', 'dental');
    }

    /**
     * Scope a query to only include beauty categories.
     */
    public function scopeBeauty($query)
    {
        return $query->where('category_type', 'beauty');
    }
}
