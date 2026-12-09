<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Department extends Model
{
    use HasFactory;

    protected $fillable = [
        'department_code',
        'department_name',
    ];

    public function programChairs(): HasMany
    {
        return $this->hasMany(User::class)->where('role', 'program_chair');
    }

    public function instructors(): BelongsToMany
    {
        return $this->belongsToMany(
            User::class,
            'instructor_departments',
            'department_id',
            'instructor_id',
        )->where('role', 'instructor');
    }

    public function sectionConfigurations(): HasMany
    {
        return $this->hasMany(DepartmentSection::class);
    }

    public function students(): HasMany
    {
        return $this->hasMany(User::class)->where('role', 'student');
    }
    
}
