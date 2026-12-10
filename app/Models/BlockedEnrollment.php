<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BlockedEnrollment extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'student_id',
        'subject_id',
        'blocked_by',
        'reason',
    ];

    protected function casts(): array
    {
        return [
            'blocked_at' => 'datetime',
        ];
    }
}