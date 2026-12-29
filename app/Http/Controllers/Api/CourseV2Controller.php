<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Region;
use OpenApi\Annotations as OA;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\StudentProgress;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class CourseV2Controller extends Controller
{
    /**
     * @OA\Get(
     *     path="/api/daily-recommended-courses",
     *     tags={"Courses"},
     *     summary="Get today's personalised recommended courses (up to 10, cached 5 min)",
     *     security={{"sanctumAuth":{}}},
     *     @OA\Response(response=200, description="Daily recommended courses", @OA\JsonContent(@OA\Property(property="success", type="boolean"), @OA\Property(property="data", type="array", @OA\Items(ref="#/components/schemas/Course"))))
     * )
     *
     * Get daily recommended courses for authenticated user
     * Cached per user for 5 minutes
     */
    public function dailyRecommended(Request $request)
    {
        $user = $request->user();
        
        $cacheKey = "user_{$user->id}_daily_recommended_courses_" . Region::for($user);
        
        $courses = Cache::remember($cacheKey, 300, function () use ($user) {
            $enrolledCourseIds = $user->enrollments()->pluck('course_id');
            
            // Get courses based on user's enrolled categories
            $userCategories = $user->enrollments()
                ->with('course.category')
                ->get()
                ->pluck('course.category_id')
                ->unique()
                ->filter();
            
            $recommended = Course::visibleTo()
                ->whereNotIn('id', $enrolledCourseIds)
                ->where(function ($query) use ($userCategories) {
                    if ($userCategories->isNotEmpty()) {
                        $query->whereIn('category_id', $userCategories);
                    }
                })
                ->with(['category:id,name,slug', 'tutor:id,name,avatar,bio', 'tutors:id,name,avatar,bio'])
                ->orderBy('rating', 'desc')
                ->orderBy('enrollment_count', 'desc')
                ->limit(10)
                ->get();
            
            // If not enough, add featured courses
            if ($recommended->count() < 10) {
                $featured = Course::visibleTo()
                    ->where('is_featured', true)
                    ->whereNotIn('id', $enrolledCourseIds)
                    ->whereNotIn('id', $recommended->pluck('id'))
                    ->with(['category:id,name,slug', 'tutor:id,name,avatar,bio', 'tutors:id,name,avatar,bio'])
                    ->limit(10 - $recommended->count())
                    ->get();
                
                $recommended = $recommended->merge($featured);
            }
            
            return $recommended->take(10)->map(function ($course) use ($user) {
                return $this->formatCourseWithEnrollment($course, $user);
            });
        });
        
        return response()->json([
            'success' => true,
            'data' => $courses,
            'message' => 'Daily recommended courses retrieved successfully'
        ]);
    }

    /**
     * @OA\Get(
     *     path="/api/latest-courses",
     *     tags={"Courses"},
     *     summary="Get the 10 most recently published courses",
     *     security={{"sanctumAuth":{}}},
     *     @OA\Response(response=200, description="Latest courses")
     * )
     *
     * Get latest 10 courses
     */
    public function latest(Request $request)
    {
        $user = $request->user();
        
        // Staff also see staff-only courses, so they get their own cache entry
        $cacheKey = 'latest_10_courses_' . Region::for(Course::viewer()) . (Course::viewer()?->isStaff() ? '_staff' : '');
        
        $courses = Cache::remember($cacheKey, 300, function () {
            return Course::visibleTo()
                ->with(['category:id,name,slug', 'tutor:id,name,avatar,bio', 'tutors:id,name,avatar,bio'])
                ->orderBy('created_at', 'desc')
                ->limit(10)
                ->get();
        });
        
        $formatted = $courses->map(function ($course) use ($user) {
            return $this->formatCourseWithEnrollment($course, $user);
        });
        
        return response()->json([
            'success' => true,
            'data' => $formatted,
            'message' => 'Latest courses retrieved successfully'
        ]);
    }

    /**
     * @OA\Get(
     *     path="/api/featured-courses",
     *     tags={"Courses"},
     *     summary="Get featured/highlighted courses (public; auth optional for enrollment status)",
     *     @OA\Response(response=200, description="Featured courses")
     * )
     *
     * Get featured courses (public endpoint - no auth required)
     * If user is authenticated, includes enrollment status
     */
    public function featured(Request $request)
    {
        $user = $request->user(); // Can be null if not authenticated
        
        // Staff also see staff-only courses, so they get their own cache entry
        $cacheKey = 'featured_courses_' . Region::for(Course::viewer()) . (Course::viewer()?->isStaff() ? '_staff' : '');
        
        $courses = Cache::remember($cacheKey, 300, function () {
            return Course::visibleTo()
                ->where('is_featured', true)
                ->with(['category:id,name,slug', 'tutor:id,name,avatar,bio', 'tutors:id,name,avatar,bio'])
                ->orderBy('rating', 'desc')
                ->orderBy('enrollment_count', 'desc')
                ->get();
        });
        
        $formatted = $courses->map(function ($course) use ($user) {
            return $this->formatCourseWithEnrollment($course, $user);
        });
        
        return response()->json([
            'success' => true,
            'data' => $formatted,
            'message' => 'Featured courses retrieved successfully'
        ]);
    }

    /**
     * Get course details with full information
     */
    public function show(Request $request, Course $course)
    {
        if (!$course->isVisibleTo()) {
            return response()->json(['message' => 'Course not found'], 404);
        }

        $user = $request->user();
        
        // Get course ID before caching to ensure we use the correct ID
        $courseId = $course->id;
        
        $cacheKey = "course_{$courseId}_details";
        
        $courseData = Cache::remember($cacheKey, 300, function () use ($course) {
            $course->load([
                'category',
                'tutor:id,name,bio,avatar',
                'tutors:id,name,bio,avatar',
                'modules' => function ($query) {
                    $query->where('is_active', true)
                        ->orderBy('sort_order')
                        ->with(['topics' => function ($q) {
                            $q->where('is_active', true)
                                ->orderBy('sort_order');
                        }]);
                },
                'resources' => function ($query) {
                    $query->where('is_active', true)
                        ->orderBy('sort_order');
                },
                'reviews' => function ($query) {
                    $query->with('user:id,name,avatar')
                        ->orderBy('created_at', 'desc')
                        ->limit(10);
                },
            ]);
            
            // Format resources with file URLs
            $course->resources = $course->resources->map(function ($resource) {
                if ($resource->file_path) {
                    $resource->file_url = $resource->file_url;
                }
                return $resource;
            });
            
            // Calculate total lessons
            $lessonsCount = $course->modules->sum(function ($module) {
                return $module->topics->count();
            });
            $course->lessons_count = $lessonsCount;
            
            return $course;
        });
        
        // Add enrollment status - query directly from database to avoid relationship cache issues
        // Use exact same query format as EnrollmentController::enroll() - use $course->id directly
        $isEnrolled = $user ? Enrollment::where('user_id', $user->id)
            ->where('course_id', $course->id)
            ->exists() : false;
        $courseData->is_enrolled = $isEnrolled;
        
        // Add completion percentage if enrolled
        if ($isEnrolled) {
            $completion = $this->getCourseCompletion($user, $course);
            $courseData->completion_percentage = $completion;
        }
        
        return response()->json([
            'success' => true,
            'data' => $courseData,
            'message' => 'Course details retrieved successfully'
        ]);
    }

    /**
     * @OA\Get(
     *     path="/api/courses/{course}/curriculum",
     *     tags={"Courses"},
     *     summary="Get full course curriculum: modules, topics, tests, assignments, VR/DIY content",
     *     security={{"sanctumAuth":{}}},
     *     @OA\Parameter(name="course", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Full curriculum"),
     *     @OA\Response(response=403, description="Not enrolled")
     * )
     *
     * Get course curriculum with modules, lessons, assignments, VR, DIY, tests
     */
    public function curriculum(Request $request, Course $course)
    {
        $user = $request->user();
        
        // Check enrollment
        $isEnrolled = $user->enrollments()->where('course_id', $course->id)->exists();
        if (!$isEnrolled) {
            return response()->json([
                'success' => false,
                'message' => 'You must be enrolled in this course to view curriculum'
            ], 403);
        }
        
        $cacheKey = "course_{$course->id}_curriculum";
        
        $curriculum = Cache::remember($cacheKey, 600, function () use ($course) {
            $modules = $course->modules()
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->with([
                    'topics' => function ($query) {
                        $query->where('is_active', true)
                            ->orderBy('sort_order');
                    },
                    'test' => function ($query) {
                        $query->where('is_active', true)
                            ->with('questions');
                    },
                    'assignments' => function ($query) {
                        $query->where('is_active', true)
                            ->orderBy('sort_order');
                    },
                ])
                ->get();
            
            // Add module-level data
            $modules->each(function ($module) use ($course) {
                // Module duration (sum of lesson durations)
                $module->duration_minutes = $module->topics->sum('duration_minutes');
                $module->lessons_count = $module->topics->count();
                
                // Add VR and DIY for module
                $module->vr_experience = $course->vrContent()
                    ->where('module_id', $module->id)
                    ->where('is_active', true)
                    ->first();
                
                $module->diy_instructions = $course->diyContent()
                    ->where('module_id', $module->id)
                    ->where('is_active', true)
                    ->get();
            });
            
            return $modules;
        });
        
        // Get course resources
        $resources = $course->resources()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get()
            ->map(function ($resource) {
                if ($resource->file_path) {
                    $resource->file_url = $resource->file_url;
                }
                return $resource;
            });

        return response()->json([
            'success' => true,
            'data' => [
                'course_id' => $course->id,
                'course_title' => $course->title,
                'modules' => $curriculum,
                'resources' => $resources
            ],
            'message' => 'Course curriculum retrieved successfully'
        ]);
    }

    /**
     * @OA\Get(
     *     path="/api/courses/{course}/completion",
     *     tags={"Courses"},
     *     summary="Get the authenticated user's completion percentage for a course",
     *     security={{"sanctumAuth":{}}},
     *     @OA\Parameter(name="course", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Completion percentage", @OA\JsonContent(@OA\Property(property="success", type="boolean"), @OA\Property(property="data", type="object", @OA\Property(property="course_id", type="integer"), @OA\Property(property="completion_percentage", type="number")))),
     *     @OA\Response(response=403, description="Not enrolled")
     * )
     *
     * Get course completion percentage for authenticated user
     */
    public function completion(Request $request, Course $course)
    {
        $user = $request->user();
        
        $isEnrolled = $user->enrollments()->where('course_id', $course->id)->exists();
        if (!$isEnrolled) {
            return response()->json([
                'success' => false,
                'message' => 'You must be enrolled in this course'
            ], 403);
        }
        
        $completion = $this->getCourseCompletion($user, $course);
        
        return response()->json([
            'success' => true,
            'data' => [
                'course_id' => $course->id,
                'completion_percentage' => $completion
            ],
            'message' => 'Course completion retrieved successfully'
        ]);
    }

    /**
     * Format course with enrollment status
     */
    private function formatCourseWithEnrollment($course, $user)
    {
        // Query enrollment directly from database to avoid relationship cache issues
        $isEnrolled = $user ? \App\Models\Enrollment::where('user_id', $user->id)
            ->where('course_id', $course->id)
            ->exists() : false;
        
        return [
            'id' => $course->id,
            'title' => $course->title,
            'slug' => $course->slug,
            'short_description' => $course->short_description,
            'image_url' => $course->image ? (str_starts_with($course->image, 'http') ? $course->image : asset('storage/' . $course->image)) : null,
            'preview_video_url' => $course->preview_video_url,
            'rating' => $course->rating,
            'rating_count' => $course->rating_count,
            'enrollment_count' => $course->enrollment_count,
            'duration_minutes' => $course->duration_minutes,
            'level' => $course->level,
            'lessons_count' => $course->lessons_count ?? 0,
            'certificate_included' => $course->certificate_included ?? false,
            'category' => $course->category,
            'main_instructor' => $course->tutor,
            'instructors' => $course->tutors,
            'is_enrolled' => $isEnrolled,
        ];
    }

    /**
     * Calculate course completion percentage
     */
    private function getCourseCompletion($user, $course)
    {
        $totalTopics = $course->modules()
            ->withCount('topics')
            ->get()
            ->sum('topics_count');
        
        if ($totalTopics == 0) {
            return 0;
        }
        
        $completedTopics = $user->progress()
            ->where('course_id', $course->id)
            ->where('is_completed', true)
            ->count();
        
        return round(($completedTopics / $totalTopics) * 100, 2);
    }

    /**
     * @OA\Get(
     *     path="/api/courses/{course}/reviews",
     *     tags={"Courses"},
     *     summary="Get paginated reviews for a course",
     *     security={{"sanctumAuth":{}}},
     *     @OA\Parameter(name="course", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="per_page", in="query", required=false, @OA\Schema(type="integer", default=10)),
     *     @OA\Response(response=200, description="Reviews list with pagination")
     * )
     *
     * Get course reviews
     */
    public function reviews(Request $request, Course $course)
    {
        if (!$course->isVisibleTo()) {
            return response()->json(['success' => false, 'message' => 'Course not found'], 404);
        }

        $perPage = $request->get('per_page', 10);
        
        $cacheKey = "course_{$course->id}_reviews_page_{$perPage}";
        
        $reviews = Cache::remember($cacheKey, 300, function () use ($course, $perPage) {
            return $course->reviews()
                ->with('user:id,name,avatar')
                ->orderBy('created_at', 'desc')
                ->paginate($perPage);
        });
        
        return response()->json([
            'success' => true,
            'data' => $reviews->items(),
            'pagination' => [
                'current_page' => $reviews->currentPage(),
                'last_page' => $reviews->lastPage(),
                'per_page' => $reviews->perPage(),
                'total' => $reviews->total(),
            ],
            'message' => 'Course reviews retrieved successfully'
        ]);
    }

    /**
     * @OA\Post(
     *     path="/api/courses/{course}/reviews",
     *     tags={"Courses"},
     *     summary="Submit a review for a course (enrollment required, one review per user)",
     *     security={{"sanctumAuth":{}}},
     *     @OA\Parameter(name="course", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\RequestBody(required=true, @OA\JsonContent(required={"rating"}, @OA\Property(property="rating", type="integer", minimum=1, maximum=5), @OA\Property(property="review", type="string", nullable=true, maxLength=2000))),
     *     @OA\Response(response=201, description="Review submitted"),
     *     @OA\Response(response=400, description="Already reviewed"),
     *     @OA\Response(response=403, description="Not enrolled")
     * )
     *
     * Add course review
     */
    public function addReview(Request $request, Course $course)
    {
        $user = $request->user();
        
        // Check if user is enrolled
        $isEnrolled = $user->enrollments()->where('course_id', $course->id)->exists();
        if (!$isEnrolled) {
            return response()->json([
                'success' => false,
                'message' => 'You must be enrolled in this course to submit a review'
            ], 403);
        }
        
        // Check if user already reviewed
        $existingReview = \App\Models\CourseReview::where('user_id', $user->id)
            ->where('course_id', $course->id)
            ->first();
        
        if ($existingReview) {
            return response()->json([
                'success' => false,
                'message' => 'You have already reviewed this course'
            ], 400);
        }
        
        $validated = $request->validate([
            'rating' => 'required|integer|min:1|max:5',
            'review' => 'nullable|string|max:2000',
        ]);
        
        $review = \App\Models\CourseReview::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'rating' => $validated['rating'],
            'review' => $validated['review'] ?? null,
            'is_verified_purchase' => true, // User is enrolled
            'is_approved' => false, // May need admin approval
        ]);
        
        // Update course rating
        $this->updateCourseRating($course);
        
        // Clear cache
        Cache::forget("course_{$course->id}_reviews_page_10");
        
        return response()->json([
            'success' => true,
            'message' => 'Review submitted successfully',
            'data' => $review->load('user:id,name,avatar')
        ], 201);
    }

    /**
     * @OA\Put(
     *     path="/api/courses/{course}/reviews/{review}",
     *     tags={"Courses"},
     *     summary="Update the authenticated user's review for a course",
     *     security={{"sanctumAuth":{}}},
     *     @OA\Parameter(name="course", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="review", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\RequestBody(@OA\JsonContent(@OA\Property(property="rating", type="integer", minimum=1, maximum=5), @OA\Property(property="review", type="string", nullable=true))),
     *     @OA\Response(response=200, description="Review updated"),
     *     @OA\Response(response=404, description="Review not found")
     * )
     *
     * Update course review
     */
    public function updateReview(Request $request, Course $course, $reviewId)
    {
        $user = $request->user();
        
        $review = \App\Models\CourseReview::where('id', $reviewId)
            ->where('course_id', $course->id)
            ->where('user_id', $user->id)
            ->first();
        
        if (!$review) {
            return response()->json([
                'success' => false,
                'message' => 'Review not found'
            ], 404);
        }
        
        $validated = $request->validate([
            'rating' => 'sometimes|integer|min:1|max:5',
            'review' => 'nullable|string|max:2000',
        ]);
        
        $review->update($validated);
        
        // Update course rating
        $this->updateCourseRating($course);
        
        // Clear cache
        Cache::forget("course_{$course->id}_reviews_page_10");
        
        return response()->json([
            'success' => true,
            'message' => 'Review updated successfully',
            'data' => $review->load('user:id,name,avatar')
        ]);
    }

    /**
     * @OA\Delete(
     *     path="/api/courses/{course}/reviews/{review}",
     *     tags={"Courses"},
     *     summary="Delete the authenticated user's review for a course",
     *     security={{"sanctumAuth":{}}},
     *     @OA\Parameter(name="course", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="review", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Review deleted"),
     *     @OA\Response(response=404, description="Review not found")
     * )
     *
     * Delete course review
     */
    public function deleteReview(Request $request, Course $course, $reviewId)
    {
        $user = $request->user();
        
        $review = \App\Models\CourseReview::where('id', $reviewId)
            ->where('course_id', $course->id)
            ->where('user_id', $user->id)
            ->first();
        
        if (!$review) {
            return response()->json([
                'success' => false,
                'message' => 'Review not found'
            ], 404);
        }
        
        $review->delete();
        
        // Update course rating
        $this->updateCourseRating($course);
        
        // Clear cache
        Cache::forget("course_{$course->id}_reviews_page_10");
        
        return response()->json([
            'success' => true,
            'message' => 'Review deleted successfully'
        ]);
    }

    /**
     * Update course rating based on reviews
     */
    private function updateCourseRating(Course $course)
    {
        $reviews = $course->reviews()->where('is_approved', true);
        $rating = $reviews->avg('rating');
        $ratingCount = $reviews->count();
        
        $course->update([
            'rating' => round($rating, 2),
            'rating_count' => $ratingCount,
        ]);
    }
}
