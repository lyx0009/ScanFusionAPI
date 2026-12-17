<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Syllabus extends Model
{
    protected $table = 'syllabus';

    public $timestamps = false;

    protected $fillable = [
        'subject_id',
        'week_number',
        'week_label',
        'topic_title',
        'summary',
        'instructor_summary',
        'objectives',
        'study_instructions',
        'key_concepts',
        'is_locked',
    ];

    protected function casts(): array
    {
        return [
            'is_locked' => 'boolean',
        ];
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }
}
