<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Subject extends Model
{
    use HasFactory;

    protected $fillable = [
        'subject_code',
        'subject_name',
        'department_id',
        'year_level',
        'section',
        'semester',
        'units',
        'instructor_id',
        'description',
        'school_year',
    ];

    protected function casts(): array
    {
        return [
            'units' => 'integer',
        ];
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function instructor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'instructor_id');
    }

    public function syllabus(): HasMany
    {
        return $this->hasMany(Syllabus::class, 'subject_id');
    }
}
