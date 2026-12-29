<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use OpenApi\Annotations as OA;
use App\Models\Course;
use App\Models\CourseResource;
use App\Models\Enrollment;
use App\Models\Topic;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class CourseController extends Controller
{
    /**
     * @OA\Get(
     *     path="/api/courses",
     *     tags={"Courses"},
     *     summary="List published courses with filters (public)",
     *     description="Staff-only courses are left out unless the caller is staff (a user marked `is_staff`, or an admin, tutor or facilitator). Send the Bearer token to include them.",
     *     @OA\Parameter(name="search", in="query", required=false, @OA\Schema(type="string")),
     *     @OA\Parameter(name="category_id", in="query", required=false, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="level", in="query", required=false, @OA\Schema(type="string", enum={"beginner","intermediate","advanced"})),
     *     @OA\Parameter(name="min_rating", in="query", required=false, @OA\Schema(type="number")),
     *     @OA\Parameter(name="min_duration", in="query", required=false, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="max_duration", in="query", required=false, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="per_page", in="query", required=false, @OA\Schema(type="integer", default=20)),
     *     @OA\Response(
     *         response=200,
     *         description="Paginated courses",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean"),
     *             @OA\Property(property="data", type="array", @OA\Items(ref="#/components/schemas/Course")),
     *             @OA\Property(property="pagination", ref="#/components/schemas/Pagination")
     *         )
     *     )
     * )
     */
    public function index(Request $request)
    {
        $user = $request->user();

        $query = Course::visibleTo()
            ->with(['category', 'tutor:id,name,avatar,bio', 'tutors:id,name,avatar,bio', 'modules' => function ($q) {
                $q->where('is_active', true);
            }]);

        // Category filter
        if ($request->has('category_id')) {
            $query->where('category_id', $request->category_id);
        }

        // Level filter
        if ($request->has('level')) {
            $query->where('level', $request->level);
        }

        // Rating filter (minimum rating)
        if ($request->has('min_rating')) {
            $query->where('rating', '>=', $request->min_rating);
        }

        // Duration filters
        if ($request->has('min_duration')) {
            $query->where('duration_minutes', '>=', $request->min_duration);
        }

        if ($request->has('max_duration')) {
            $query->where('duration_minutes', '<=', $request->max_duration);
        }

        // Comprehensive search - searches in title, description, short_description, and tags
        if ($request->has('search') && !empty($request->search)) {
            $searchTerm = $request->search;
            $query->where(function ($q) use ($searchTerm) {
                $q->where('title', 'like', '%' . $searchTerm . '%')
                    ->orWhere('short_description', 'like', '%' . $searchTerm . '%')
                    ->orWhere('description', 'like', '%' . $searchTerm . '%')
                    ->orWhereJsonContains('tags', $searchTerm);
            });
        }

        // Default pagination
        $perPage = $request->get('per_page', 20);
        $courses = $query->orderBy('created_at', 'desc')->paginate($perPage);

        // Add enrollment status and format image URLs
        // Query enrollments directly from database to avoid relationship cache issues
        // Use exact same query format as EnrollmentController::enroll()
        $enrolledCourseIds = $user ? Enrollment::where('user_id', $user->id)->pluck('course_id') : collect();

        $formattedCourses = $courses->getCollection()->map(function ($course) use ($enrolledCourseIds) {
            $course->is_enrolled = $enrolledCourseIds->contains($course->id);
            $course->image_url = $course->image ? (str_starts_with($course->image, 'http') ? $course->image : asset('storage/' . $course->image)) : null;
            // Add module count (use loaded relationship if available, otherwise query)
            if ($course->relationLoaded('modules')) {
                $course->modules_count = $course->modules->where('is_active', true)->count();
            } else {
                $course->modules_count = $course->modules()->where('is_active', true)->count();
            }
            return $course;
        });

        return response()->json([
            'success' => true,
            'data' => $formattedCourses,
            'pagination' => [
                'current_page' => $courses->currentPage(),
                'last_page' => $courses->lastPage(),
                'per_page' => $courses->perPage(),
                'total' => $courses->total(),
                'from' => $courses->firstItem(),
                'to' => $courses->lastItem(),
            ],
            'message' => 'Courses retrieved successfully'
        ]);
    }

    /**
     * @OA\Get(
     *     path="/api/courses/{course}",
     *     tags={"Courses"},
     *     summary="Get full course details (public)",
     *     description="Returns 404 for unpublished courses and for staff-only courses when the caller isn't staff.",
     *     @OA\Parameter(name="course", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Course details", @OA\JsonContent(@OA\Property(property="success", type="boolean"), @OA\Property(property="data", ref="#/components/schemas/Course"))),
     *     @OA\Response(response=404, description="Course not found")
     * )
     */
    public function show(Request $request, Course $course)
    {
        if (!$course->isVisibleTo()) {
            return response()->json(['message' => 'Course not found'], 404);
        }

        $user = $request->user();

        // Get course ID before loading relationships to ensure we use the correct ID
        $courseId = $course->id;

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
            'resources',
            'reviews' => function ($query) {
                $query->with('user:id,name,avatar')
                    ->orderBy('created_at', 'desc')
                    ->limit(10);
            },
            'vrContent',
            'diyContent',
            'recommendations.recommendedCourse:id,title,image,slug',
        ]);

        // Get recommended courses (limit to 2)
        $recommendedCourses = $course->recommendations()
            ->whereHas('recommendedCourse', fn ($q) => $q->visibleTo())
            ->with('recommendedCourse:id,title,image,slug,short_description')
            ->limit(2)
            ->get()
            ->pluck('recommendedCourse');

        $course->recommended_courses = $recommendedCourses;

        // Add enrollment status - use EXACT same query as EnrollmentController::enroll()
        // EnrollmentController line 32-34 uses: Enrollment::where('user_id', $user->id)->where('course_id', $course->id)->first()
        if ($user) {
            // Use exact same query pattern as EnrollmentController - check if enrollment exists
            $existingEnrollment = Enrollment::where('user_id', $user->id)
                ->where('course_id', $course->id)
                ->first();

            $isEnrolled = $existingEnrollment !== null;
        } else {
            $isEnrolled = false;
        }
        $course->is_enrolled = $isEnrolled;

        // Format image URL
        $course->image_url = $course->image ? (str_starts_with($course->image, 'http') ? $course->image : asset('storage/' . $course->image)) : null;

        // Format resources with file URLs
        $course->resources = $course->resources->map(function ($resource) {
            if ($resource->file_path) {
                $resource->file_url = $resource->file_url;
            }
            return $resource;
        });

        // Calculate lessons count
        $course->lessons_count = $course->modules->sum(function ($module) {
            return $module->topics->count();
        });

        return response()->json([
            'success' => true,
            'data' => $course,
            'message' => 'Course details retrieved successfully'
        ]);
    }

    /**
     * @OA\Get(
     *     path="/api/recommended-courses",
     *     tags={"Courses"},
     *     summary="COCO's course picks for me (up to 10), each with a reason",
     *     description="Ranked on interests (latest COCO chat answers, else the profile's value chain track) and strengths: quiz averages per subject, completed courses (steps up a level), and admin 'after course X take Y' links. Courses already enrolled in are excluded. Each course carries `coco_label` and `coco_reason`.",
     *     security={{"sanctumAuth":{}}},
     *     @OA\Response(response=200, description="Recommended courses", @OA\JsonContent(
     *         @OA\Property(property="success", type="boolean"),
     *         @OA\Property(property="message", type="string"),
     *         @OA\Property(property="data", type="array", @OA\Items(allOf={
     *             @OA\Schema(ref="#/components/schemas/Course"),
     *             @OA\Schema(@OA\Property(property="coco_label", type="string", example="Best match"),
     *                 @OA\Property(property="coco_reason", type="string", example="Is the recommended next step after Broilers 101. A intermediate livestock course."))
     *         }))
     *     ))
     * )
     */
    public function recommendedCourses(Request $request)
    {
        $user = $request->user();

        // COCO: ranked on the learner's interests (COCO answers / profile) and
        // strengths (quiz scores, completions, admin "next course" links).
        $picks = collect(app(\App\Services\RecommendationService::class)->forUser($user, 10));
        $byId = Course::visibleTo($user)
            ->whereIn('id', $picks->pluck('course.id'))
            ->with(['category:id,name,slug', 'tutor:id,name,avatar', 'tutors:id,name,avatar'])
            ->get()
            ->keyBy('id');

        $recommendedCourses = $picks
            ->map(function ($pick) use ($byId) {
                $course = $byId->get($pick['course']['id']);
                if (! $course) {
                    return null;
                }
                $course->setAttribute('coco_label', $pick['label']);
                $course->setAttribute('coco_reason', $pick['course']['rationale']);
                return $course;
            })
            ->filter()
            ->values();

        return response()->json([
            'success' => true,
            'data' => $recommendedCourses,
            'message' => 'Recommended courses retrieved successfully'
        ]);
    }

    /**
     * @OA\Get(
     *     path="/api/courses/{course}/modules",
     *     tags={"Courses"},
     *     summary="List modules (with topics) for a course",
     *     description="Includes lock_status, quiz_status, quiz_passed and quiz_completed on each module so the client can disable the next lesson after a failed module quiz (80% threshold).",
     *     security={{"sanctumAuth":{}}},
     *     @OA\Parameter(name="course", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(
     *         response=200,
     *         description="Modules list with lock and quiz status",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=true),
     *             @OA\Property(property="message", type="string"),
     *             @OA\Property(property="data", type="object",
     *                 @OA\Property(property="course_id", type="integer"),
     *                 @OA\Property(property="course_title", type="string"),
     *                 @OA\Property(property="modules", type="array", @OA\Items(type="object",
     *                     @OA\Property(property="id", type="integer"),
     *                     @OA\Property(property="title", type="string"),
     *                     @OA\Property(property="quiz_passed", type="boolean", example=false),
     *                     @OA\Property(property="quiz_completed", type="boolean", example=true),
     *                     @OA\Property(property="lock_status", ref="#/components/schemas/ModuleLockStatus"),
     *                     @OA\Property(property="quiz_status", ref="#/components/schemas/ModuleQuizStatus")
     *                 ))
     *             )
     *         )
     *     ),
     *     @OA\Response(response=404, description="Course not found")
     * )
     */
    public function modules(Request $request, Course $course)
    {
        if (!$course->isVisibleTo()) {
            return response()->json([
                'success' => false,
                'message' => 'Course not found'
            ], 404);
        }

        // Check if user is enrolled (for protected content)
        $user = $request->user();
        // Query enrollments directly from database to avoid relationship cache issues
        // Use exact same query format as EnrollmentController::enroll()
        $isEnrolled = $user ? Enrollment::where('user_id', $user->id)
            ->where('course_id', $course->id)
            ->exists() : false;

        $modules = $course->modules()
            ->where('is_active', true)
            ->with(['topics' => function ($query) use ($isEnrolled) {
                $query->where('is_active', true)
                    ->orderBy('sort_order');
            }, 'topics.resources'])
            ->orderBy('sort_order')
            ->get();

        // Attach lock status per module so the curriculum sidebar can show
        // padlocks without a round-trip per module. The real enforcement
        // happens server-side in ModuleController::show().
        $modules->each(function ($module) use ($user) {
            $module->lock_status = $module->lockStatusFor($user);
            $module->quiz_status = $module->quizStatusFor($user);
            // Flat flags for clients that only need pass/fail for next-lesson gating.
            $module->quiz_passed = (bool) ($module->quiz_status['quiz_passed'] ?? false);
            $module->quiz_completed = (bool) ($module->quiz_status['quiz_completed'] ?? false);
            \App\Services\ContentLocalizer::apply($module, $user, ['title', 'description']);
            $module->topics->each(fn ($topic) => \App\Services\ContentLocalizer::apply($topic, $user, ['title', 'write_up']));
        });

        return response()->json([
            'success' => true,
            'data' => [
                'course_id' => $course->id,
                'course_title' => $course->title,
                'modules' => $modules
            ],
            'message' => 'Course modules retrieved successfully'
        ]);
    }

    /**
     * @OA\Get(
     *     path="/api/courses/{course}/information",
     *     tags={"Courses"},
     *     summary="Get detailed course information (description, requirements, instructors, etc.)",
     *     security={{"sanctumAuth":{}}},
     *     @OA\Parameter(name="course", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Course information"),
     *     @OA\Response(response=404, description="Course not found")
     * )
     */
    public function courseInformation(Request $request, Course $course)
    {
        if (!$course->isVisibleTo()) {
            return response()->json([
                'success' => false,
                'message' => 'Course not found'
            ], 404);
        }

        $user = $request->user();
        // Query enrollments directly from database to avoid relationship cache issues
        // Use exact same query format as EnrollmentController::enroll()
        $isEnrolled = $user ? Enrollment::where('user_id', $user->id)
            ->where('course_id', $course->id)
            ->exists() : false;

        // Calculate lessons count
        $lessonsCount = $course->modules()->withCount('topics')->get()->sum('topics_count');

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $course->id,
                'title' => $course->title,
                'description' => $course->description,
                'short_description' => $course->short_description,
                'about' => $course->about,
                'requirements' => $course->requirements,
                'what_to_expect' => $course->what_to_expect,
                'what_you_will_learn' => $course->what_you_will_learn,
                'what_you_will_get' => $course->what_you_will_get,
                'course_information' => $course->course_information,
                'image_url' => $course->image ? (str_starts_with($course->image, 'http') ? $course->image : asset('storage/' . $course->image)) : null,
                'preview_video_url' => $course->preview_video_url,
                'level' => $course->level,
                'duration_minutes' => $course->duration_minutes,
                'language' => $course->language,
                'rating' => $course->rating,
                'rating_count' => $course->rating_count,
                'enrollment_count' => $course->enrollment_count,
                'lessons_count' => $lessonsCount,
                'certificate_included' => $course->certificate_included ?? false,
                'category' => $course->category,
                'main_instructor' => $course->tutor ? [
                    'id' => $course->tutor->id,
                    'name' => $course->tutor->name,
                    'bio' => $course->tutor->bio,
                    'avatar' => $course->tutor->avatar,
                ] : null,
                'instructors' => $course->tutors->map(function ($tutor) {
                    return [
                        'id' => $tutor->id,
                        'name' => $tutor->name,
                        'bio' => $tutor->bio,
                        'avatar' => $tutor->avatar,
                    ];
                }),
                'is_enrolled' => $isEnrolled,
            ],
            'message' => 'Course information retrieved successfully'
        ]);
    }

    /**
     * @OA\Get(
     *     path="/api/courses/{course}/diy-content",
     *     tags={"Courses"},
     *     summary="Get DIY (do-it-yourself) content for a course (enrollment required)",
     *     security={{"sanctumAuth":{}}},
     *     @OA\Parameter(name="course", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="DIY content list"),
     *     @OA\Response(response=403, description="Not enrolled")
     * )
     */
    public function diyContent(Request $request, Course $course)
    {
        if (!$course->isVisibleTo()) {
            return response()->json([
                'success' => false,
                'message' => 'Course not found'
            ], 404);
        }

        // Check if user is enrolled
        $user = $request->user();
        // Query enrollments directly from database to avoid relationship cache issues
        // Use exact same query format as EnrollmentController::enroll()
        $isEnrolled = $user ? Enrollment::where('user_id', $user->id)
            ->where('course_id', $course->id)
            ->exists() : false;

        if (!$isEnrolled) {
            return response()->json([
                'success' => false,
                'message' => 'You must be enrolled in this course to access DIY content'
            ], 403);
        }

        $diyContent = $course->diyContent()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get();
        $mine = \App\Models\CourseDiySubmission::query()
            ->where('user_id', $user->id)
            ->whereIn('course_diy_content_id', $diyContent->pluck('id'))
            ->get()
            ->keyBy('course_diy_content_id');
        $diyContent = $diyContent->map(fn ($d) => \App\Http\Controllers\Api\DiyController::forLearner($d, $mine->get($d->id)))->values();

        return response()->json([
            'success' => true,
            'data' => $diyContent,
            'message' => 'Course DIY content retrieved successfully'
        ]);
    }

    /**
     * @OA\Get(
     *     path="/api/courses/{course}/vr-content",
     *     tags={"Courses"},
     *     summary="Get VR learning content for a course (enrollment required)",
     *     security={{"sanctumAuth":{}}},
     *     @OA\Parameter(name="course", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="VR content list"),
     *     @OA\Response(response=403, description="Not enrolled"),
     *     @OA\Response(response=404, description="Course not found")
     * )
     */
    public function vrContent(Request $request, Course $course)
    {
        if (!$course->isVisibleTo()) {
            return response()->json([
                'success' => false,
                'message' => 'Course not found'
            ], 404);
        }

        // Check if user is enrolled
        $user = $request->user();
        $isEnrolled = $user ? Enrollment::where('user_id', $user->id)
            ->where('course_id', $course->id)
            ->exists() : false;

        if (!$isEnrolled) {
            return response()->json([
                'success' => false,
                'message' => 'You must be enrolled in this course to access VR content'
            ], 403);
        }

        $vrContent = $course->vrContent()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get();

        // Simulations: tell the Academy which items are simulations and how this learner did
        $attempts = \App\Models\CourseVrSimAttempt::query()
            ->where('user_id', $user->id)
            ->whereIn('course_vr_content_id', $vrContent->pluck('id'))
            ->get()
            ->groupBy('course_vr_content_id');
        $vrContent->each(function ($item) use ($attempts) {
            $mine = $attempts->get($item->id);
            $item->setAttribute('kind', $item->isSimulation() ? 'simulation' : 'vr');
            $item->setAttribute('my_result', $mine ? [
                'attempts' => $mine->count(),
                'best_score' => (int) $mine->max('score'),
                'passed' => $mine->contains('passed', true),
            ] : null);
        });

        return response()->json([
            'success' => true,
            'data' => $vrContent,
            'message' => 'Course VR content retrieved successfully'
        ]);
    }

    /**
     * @OA\Get(
     *     path="/api/courses/{course}/resources",
     *     tags={"Courses"},
     *     summary="Get downloadable resources for a course (enrollment required)",
     *     security={{"sanctumAuth":{}}},
     *     @OA\Parameter(name="course", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Resources list"),
     *     @OA\Response(response=403, description="Not enrolled")
     * )
     */
    public function resources(Request $request, Course $course)
    {
        if (!$course->isVisibleTo()) {
            return response()->json([
                'success' => false,
                'message' => 'Course not found'
            ], 404);
        }

        // Check if user is enrolled
        $user = $request->user();
        // Query enrollments directly from database to avoid relationship cache issues
        // Use exact same query format as EnrollmentController::enroll()
        $isEnrolled = $user ? Enrollment::where('user_id', $user->id)
            ->where('course_id', $course->id)
            ->exists() : false;

        if (!$isEnrolled) {
            return response()->json([
                'success' => false,
                'message' => 'You must be enrolled in this course to access resources'
            ], 403);
        }

        $resources = $course->resources()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get()
            ->map(function ($resource) {
                // Add file_url for download resources
                if ($resource->file_path) {
                    $resource->file_url = $resource->file_url;
                }
                return $resource;
            });

        return response()->json([
            'success' => true,
            'data' => $resources,
            'message' => 'Course resources retrieved successfully'
        ]);
    }

    /**
     * @OA\Post(
     *     path="/api/topics/{topic}/resources/{resource}/download",
     *     tags={"Courses"},
     *     summary="Log a resource download for usage analytics",
     *     description="Call this alongside (or just before) opening the resource's file_url. Records who downloaded what, from which lesson, and when.",
     *     security={{"sanctumAuth":{}}},
     *     @OA\Parameter(name="topic", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="resource", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Download logged"),
     *     @OA\Response(response=403, description="Not enrolled")
     * )
     */
    public function logResourceDownload(Request $request, Topic $topic, CourseResource $resource)
    {
        $user = $request->user();
        $course = $topic->module->course;

        $isEnrolled = Enrollment::where('user_id', $user->id)
            ->where('course_id', $course->id)
            ->exists();

        if (!$isEnrolled) {
            return response()->json([
                'success' => false,
                'message' => 'You must be enrolled in this course to download resources'
            ], 403);
        }

        \App\Models\TopicDownload::create([
            'user_id' => $user->id,
            'topic_id' => $topic->id,
            'course_resource_id' => $resource->id,
            'downloaded_at' => now(),
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Download logged',
        ]);
    }
}



