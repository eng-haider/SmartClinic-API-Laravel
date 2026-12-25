<?php

namespace App\Models;

use App\Traits\RecordsActivity;
use App\Traits\HasNotifications;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Spatie\Permission\Traits\HasRoles;
use Tymon\JWTAuth\Contracts\JWTSubject;

class User extends Authenticatable implements JWTSubject
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, HasRoles, SoftDeletes, HasNotifications, RecordsActivity;

    /**
     * Activity log: tokens that change by themselves are left out, and a password
     * change is logged without the hash (see RecordsActivity).
     */
    protected array $activityLogIgnore = ['remember_token', 'onesignal_player_id'];
    protected array $activityLogMasked = ['password'];

    /**
     * The guard name for Spatie Permission
     * Using 'web' guard for compatibility with JWT authentication
     *
     * @var string
     */
    protected $guard_name = 'web';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'phone',
        'is_active',
        'onesignal_player_id',
        'profit_percentage',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'profit_percentage' => 'float',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /**
     * Get the identifier that will be stored in the JWT subject claim.
     *
     * @return mixed
     */
    public function getJWTIdentifier()
    {
        return $this->getKey();
    }

    /**
     * Return a key value array, containing any custom claims to be added to the JWT.
     *
     * @return array
     */
    public function getJWTCustomClaims()
    {
        return [
            'email' => $this->email,
            'role' => $this->role,
        ];
    }

    /**
     * Get the cases assigned to the doctor.
     */
    public function cases()
    {
        return $this->hasMany(CaseModel::class, 'doctor_id');
    }

    /**
     * Get the recipes created by the doctor.
     */
    public function recipes()
    {
        return $this->hasMany(Recipe::class, 'doctors_id');
    }

    /**
     * Get the reservations assigned to the doctor.
     */
    public function reservations()
    {
        return $this->hasMany(Reservation::class, 'doctor_id');
    }

    /**
     * Get the recipe items created by the doctor.
     */
    public function recipeItems()
    {
        return $this->hasMany(RecipeItem::class, 'doctors_id');
    }

    /**
     * Get the bills assigned to the doctor.
     */
    public function bills()
    {
        return $this->hasMany(Bill::class, 'doctor_id');
    }

    /**
     * Get the clinic that the user belongs to.
     */
    public function clinic()
    {
        return $this->belongsTo(Clinic::class);
    }

    /**
     * Get all of the user's images (profile picture, documents, etc.).
     */
    public function images()
    {
        return $this->morphMany(Image::class, 'imageable');
    }

    /**
     * The user's current profile photo, shown to patients next to their name.
     */
    public function profilePhoto()
    {
        return $this->morphOne(Image::class, 'imageable')
            ->ofMany(['id' => 'max'], fn ($query) => $query->where('type', 'profile'));
    }
}
