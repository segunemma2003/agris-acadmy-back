<?php

namespace Tests\Feature;

use App\Filament\Resources\CourseResource\Pages\ListCourses;
use App\Jobs\SendCourseAnnouncementJob;
use App\Mail\CourseAnnouncementMail;
use App\Models\Category;
use App\Models\Course;
use App\Models\CourseAnnouncement;
use App\Models\Enrollment;
use App\Models\User;
use App\Support\CourseAudience;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class CourseAnnouncementTest extends TestCase
{
    use RefreshDatabase;

    private Course $course;

    protected function setUp(): void
    {
        parent::setUp();
        $cat = Category::create(['name' => 'Crops', 'slug' => 'crops']);
        $this->course = Course::create(['category_id' => $cat->id, 'title' => 'Rice Farming', 'slug' => 'rice', 'description' => 'x', 'short_description' => 'Grow rice', 'is_published' => true]);
    }

    private function ids($q): array
    {
        return $q->pluck('id')->sort()->values()->all();
    }

    public function test_filters_pick_the_right_people(): void
    {
        $newKano = User::factory()->create(['role' => 'student', 'state' => 'Kano', 'gender' => 'female', 'is_active' => true]);
        $oldKano = User::factory()->create(['role' => 'student', 'state' => 'Kano', 'is_active' => true, 'created_at' => now()->subDays(60)]);
        $lagos = User::factory()->create(['role' => 'student', 'state' => 'Lagos', 'is_active' => true]);
        $tutor = User::factory()->create(['role' => 'tutor', 'state' => 'Kano', 'is_active' => true]);
        $inactive = User::factory()->create(['role' => 'student', 'state' => 'Kano', 'is_active' => false]);
        $already = User::factory()->create(['role' => 'student', 'state' => 'Kano', 'is_active' => true]);
        Enrollment::create(['user_id' => $already->id, 'course_id' => $this->course->id, 'status' => 'active', 'enrolled_at' => now()]);

        $q = fn (array $a) => $this->ids(CourseAudience::query($a + ['mode' => 'filters'], $this->course));

        $this->assertSame($this->ids(User::whereKey([$newKano->id, $oldKano->id])), $q(['roles' => ['student'], 'states' => ['Kano']]), 'Kano learners, skipping inactive and already enrolled');
        $this->assertSame([$newKano->id], $q(['roles' => ['student'], 'states' => ['Kano'], 'registered' => '30']));
        $this->assertSame([$newKano->id], $q(['roles' => ['student'], 'genders' => ['female']]));
        $this->assertSame([$tutor->id], $q(['roles' => ['tutor']]));
        $this->assertContains($already->id, $q(['roles' => ['student'], 'exclude_enrolled_in_course' => false]));
        $this->assertContains($inactive->id, $q(['roles' => ['student'], 'active_only' => false]));
        $this->assertSame([$already->id], $q(['roles' => ['student'], 'enrolment' => 'enrolled', 'exclude_enrolled_in_course' => false]));
        $this->assertSame([$lagos->id], $q(['states' => ['Lagos']]));

        $this->assertSame($this->ids(User::whereKey([$lagos->id, $tutor->id])), $this->ids(CourseAudience::query(['mode' => 'people', 'user_ids' => [$lagos->id, $tutor->id]], $this->course)));
    }

    public function test_staff_only_course_only_reaches_staff(): void
    {
        $this->course->update(['is_staff_only' => true]);
        $learner = User::factory()->create(['role' => 'student', 'is_active' => true]);
        $tutor = User::factory()->create(['role' => 'tutor', 'is_active' => true]);
        $ids = $this->ids(CourseAudience::query(['mode' => 'filters'], $this->course));
        $this->assertContains($tutor->id, $ids);
        $this->assertNotContains($learner->id, $ids);
    }

    public function test_job_queues_one_email_each_and_in_app_notices(): void
    {
        Mail::fake();
        $a = User::factory()->create(['role' => 'student', 'is_active' => true]);
        $b = User::factory()->create(['role' => 'student', 'is_active' => true]);
        $ann = CourseAnnouncement::create(['course_id' => $this->course->id, 'subject' => 'New course: Rice Farming', 'message' => 'Join us', 'audience' => ['mode' => 'filters', 'roles' => ['student']], 'in_app' => true, 'recipients' => 2]);

        (new SendCourseAnnouncementJob($ann->id))->handle();

        Mail::assertQueued(CourseAnnouncementMail::class, 2);
        Mail::assertQueued(CourseAnnouncementMail::class, fn ($m) => $m->hasTo($a->email) && $m->subjectLine === 'New course: Rice Farming');
        $this->assertSame(2, \Illuminate\Support\Facades\DB::table('notifications')->where('type', 'course_added')->where('action_id', $this->course->id)->count());
        $this->assertNotNull($ann->fresh()->finished_at);
        $this->assertSame(2, $ann->fresh()->queued);

        $html = (new CourseAnnouncementMail($a, $this->course, 'S', 'Join us'))->render();
        $this->assertStringContainsString('Rice Farming', $html);
        $this->assertStringContainsString('/courses/rice', $html);
    }

    public function test_admin_sends_from_the_courses_list(): void
    {
        Queue::fake();
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        User::factory()->count(3)->create(['role' => 'student', 'is_active' => true, 'state' => 'Kano']);
        User::factory()->create(['role' => 'student', 'is_active' => true, 'state' => 'Lagos']);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);
        Livewire::test(ListCourses::class)
            ->callTableAction('notifyPeople', $this->course, [
                'mode' => 'filters', 'roles' => ['student'], 'states' => ['Kano'], 'registered' => 'any',
                'enrolment' => 'any', 'profile' => 'any', 'exclude_enrolled_in_course' => true, 'active_only' => true,
                'subject' => 'New course: Rice Farming', 'message' => 'Hello Kano', 'in_app' => false,
            ])
            ->assertHasNoTableActionErrors();

        $ann = CourseAnnouncement::first();
        $this->assertSame(3, $ann->recipients);
        $this->assertSame($admin->id, $ann->sent_by);
        Queue::assertPushed(SendCourseAnnouncementJob::class, fn ($j) => $j->announcementId === $ann->id);
    }
}
