<?php

namespace App\Models;

use App\Support\Region;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Course extends Model
{
    protected $fillable = [
        'category_id',
        'tutor_id',
        'region',
        'title',
        'slug',
        'short_description',
        'description',
        'about',
        'requirements',
        'what_to_expect',
        'what_you_will_learn',
        'what_you_will_get',
        'image',
        'preview_video_url',
        'materials_count',
        'lessons_count',
        'tags',
        'rating',
        'rating_count',
        'enrollment_count',
        'price',
        'is_free',
        'is_published',
        'is_featured',
        'is_staff_only',
        'certificate_included',
        'certificate_template_id',
        'duration_minutes',
        'level',
        'language',
        'course_information',
    ];

    protected function casts(): array
    {
        return [
            'tags' => 'array',
            'what_you_will_learn' => 'array',
            'what_you_will_get' => 'array',
            'course_information' => 'array',
            'rating' => 'decimal:2',
            'price' => 'decimal:2',
            'is_free' => 'boolean',
            'is_published' => 'boolean',
            'is_featured' => 'boolean',
            'is_staff_only' => 'boolean',
            'certificate_included' => 'boolean',
        ];
    }

    // Relationships
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    // Primary tutor (backward compatibility)
    public function tutor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'tutor_id');
    }

    // Multiple tutors (many-to-many)
    public function tutors(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'course_tutors', 'course_id', 'tutor_id')
            ->withPivot('is_primary', 'sort_order')
            ->withTimestamps()
            ->orderByPivot('sort_order');
    }

    public function modules(): HasMany
    {
        return $this->hasMany(Module::class)->orderBy('sort_order');
    }

    public function enrollments(): HasMany
    {
        return $this->hasMany(Enrollment::class);
    }

    public function certificateTemplate(): BelongsTo
    {
        return $this->belongsTo(CertificateTemplate::class);
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(CourseReview::class);
    }

    public function resources(): HasMany
    {
        return $this->hasMany(CourseResource::class)->orderBy('sort_order');
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(Assignment::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    public function certificates(): HasMany
    {
        return $this->hasMany(Certificate::class);
    }

    public function vrContent(): HasMany
    {
        return $this->hasMany(CourseVrContent::class)->orderBy('sort_order');
    }

    public function diyContent(): HasMany
    {
        return $this->hasMany(CourseDiyContent::class)->orderBy('sort_order');
    }

    public function recommendations(): HasMany
    {
        return $this->hasMany(CourseRecommendation::class, 'course_id');
    }

    public function recommendedCourses(): HasMany
    {
        return $this->hasMany(CourseRecommendation::class, 'recommended_course_id');
    }

    public function savedByUsers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'saved_courses');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(CourseComment::class);
    }

    /**
     * Courses this tutor owns as primary author or co-tutor.
     * Does not include other tutors' or admin-owned courses.
     */
    /**
     * Published courses this viewer may see: staff-only courses are left out
     * unless the viewer is staff, and so are other regions' courses. With no user given, the request's signed-in
     * user (Sanctum token, if any) is used — so public routes work too.
     */
    public function scopeVisibleTo($query, ?User $user = null)
    {
        $user ??= self::viewer();
        $query->where('is_published', true);
        if (! $user?->isStaff()) {
            $query->where('is_staff_only', false);
        }
        return $query->whereIn($query->qualifyColumn('region'), Region::reach(Region::for($user)));
    }

    /** Single-course form of scopeVisibleTo(). */
    public function isVisibleTo(?User $user = null): bool
    {
        $user ??= self::viewer();
        if (! $this->is_published || ($this->is_staff_only && ! $user?->isStaff())) {
            return false;
        }
        if (in_array($this->region, Region::reach(Region::for($user)), true)) {
            return true;
        }

        // Another region's course stays open to people already on it or teaching it
        return $user !== null
            && ($this->enrollments()->where('user_id', $user->id)->exists() || $this->isAccessibleByTutor($user->id));
    }

    /** The signed-in user on this request, also on routes without auth middleware. */
    public static function viewer(): ?User
    {
        try {
            return auth('sanctum')->user();
        } catch (\Throwable) {
            return null;
        }
    }

    public function scopeAccessibleByTutor($query, $tutorId)
    {
        return $query->where(function ($q) use ($tutorId) {
            $q->where('tutor_id', $tutorId)
              ->orWhereHas('tutors', fn ($query) => $query->where('tutor_id', $tutorId));
        });
    }

    public function isAccessibleByTutor(?int $tutorId): bool
    {
        if (!$tutorId) {
            return false;
        }

        if ((int) $this->tutor_id === (int) $tutorId) {
            return true;
        }

        return $this->tutors()->where('tutor_id', $tutorId)->exists();
    }

    /**
     * Transfer primary ownership to another tutor.
     */
    public function transferOwnershipTo(int $newTutorId, bool $clearCoTutors = false): void
    {
        $previousTutorId = $this->tutor_id;
        $this->tutor_id = $newTutorId;
        $this->save();

        if ($clearCoTutors) {
            $this->tutors()->sync([]);
            return;
        }

        // Keep previous primary as co-tutor unless they are the new owner
        $coTutorIds = $this->tutors()->pluck('users.id')->all();
        $coTutorIds = array_values(array_unique(array_filter(
            array_merge($coTutorIds, $previousTutorId ? [(int) $previousTutorId] : []),
            fn ($id) => (int) $id !== (int) $newTutorId
        )));
        $this->tutors()->sync($coTutorIds);
    }

    // Auto-generate slug and create notifications
    protected static function boot()
    {
        parent::boot();

        static::creating(function ($course) {
            if (empty($course->slug)) {
                $course->slug = Str::slug($course->title);
            }
        });

        // Create notification when a new course is published
        static::created(function ($course) {
            if ($course->is_published) {
                // Notify all students about new course
                \App\Services\NotificationService::createForRole(
                    'student',
                    'course_added',
                    'New Course Available',
                    "A new course '{$course->title}' has been added and is now available for enrollment.",
                    'course',
                    $course->id,
                    [
                        'course_id' => $course->id,
                        'course_title' => $course->title,
                        'course_slug' => $course->slug,
                        'category_id' => $course->category_id,
                    ],
                    $course->region === Region::ALL ? null : $course->region
                );
            }
        });

        // Create notification when a course is published (status changed)
        static::updated(function ($course) {
            if ($course->is_published && $course->wasChanged('is_published') && !$course->getOriginal('is_published')) {
                // Notify all students when course is published
                \App\Services\NotificationService::createForRole(
                    'student',
                    'course_published',
                    'New Course Published',
                    "The course '{$course->title}' has been published and is now available for enrollment.",
                    'course',
                    $course->id,
                    [
                        'course_id' => $course->id,
                        'course_title' => $course->title,
                        'course_slug' => $course->slug,
                        'category_id' => $course->category_id,
                    ],
                    $course->region === Region::ALL ? null : $course->region
                );
            }
        });
    }
}
