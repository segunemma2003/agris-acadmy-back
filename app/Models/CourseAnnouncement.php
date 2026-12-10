<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CourseAnnouncement extends Model
{
    protected $fillable = ['course_id', 'sent_by', 'subject', 'message', 'audience', 'in_app', 'recipients', 'queued', 'finished_at'];

    protected function casts(): array
    {
        return ['audience' => 'array', 'in_app' => 'boolean', 'finished_at' => 'datetime'];
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }
}
