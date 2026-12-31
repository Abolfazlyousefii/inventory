<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LearningMedia extends Model
{
    protected $fillable = [
        'learning_lesson_id', 'uploaded_by', 'kind', 'disk', 'path', 'original_name',
        'mime_type', 'size_bytes', 'status', 'is_primary', 'upload_expires_at', 'multipart_upload_id', 'multipart_part_size_bytes',
    ];

    protected function casts(): array
    {
        return [
            'is_primary' => 'boolean',
            'size_bytes' => 'integer',
            'multipart_part_size_bytes' => 'integer',
            'upload_expires_at' => 'datetime',
        ];
    }

    public function lesson(): BelongsTo
    {
        return $this->belongsTo(LearningLesson::class, 'learning_lesson_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
