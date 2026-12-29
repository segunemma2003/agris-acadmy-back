<?php

namespace Tests\Feature;

use App\Filament\Resources\CourseResource\Pages\CreateCourse;
use App\Filament\Resources\CourseResource\Pages\ListCourses;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Models\Category;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Module;
use App\Models\Notification as LearnerNotification;
use App\Models\Organisation;
use App\Models\SupportMessage;
use App\Models\User;
use App\Policies\ExportPolicy;
use App\Support\CourseAudience;
use App\Support\Region;
use Filament\Actions\Exports\Models\Export;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** Main site and UK site keep their own courses, tutors and learners. */
class RegionTest extends TestCase
{
    use RefreshDatabase;

    private Category $category;
    /** @var array<string, User> */
    private array $tutors;
    /** @var array<string, Course> */
    private array $courses;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Notification::fake();
        Queue::fake();

        $this->category = Category::create(['name' => 'Agri', 'slug' => 'agri', 'is_active' => true]);
        foreach (['ng', 'uk', 'all'] as $r) {
            $this->tutors[$r] = $this->user('tutor', $r);
            $this->courses[$r] = $this->course($r, $this->tutors[$r]);
        }
    }

    private function user(string $role, string $region): User
    {
        return User::factory()->create(['role' => $role, 'region' => $region, 'is_active' => true]);
    }

    private function course(?string $region, User $tutor, ?string $title = null): Course
    {
        $title ??= "Course {$region}";

        return Course::create([
            'category_id' => $this->category->id, 'tutor_id' => $tutor->id, 'title' => $title, 'slug' => \Str::slug($title . uniqid()),
            'description' => 'x', 'is_published' => true, 'is_featured' => true,
        ] + ($region ? ['region' => $region] : []));
    }

    private function titles(string $url, ?string $header = null): array
    {
        return collect($this->getJson($url, $header ? ['X-Region' => $header] : [])->assertOk()->json('data'))->pluck('title')->all();
    }

    private function as(?User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $user ? $this->actingAs($user, 'sanctum') : $this;
    }

    // ── Public site ─────────────────────────────────────────────

    public function test_each_site_lists_its_own_and_shared_courses(): void
    {
        foreach (['/api/courses', '/api/featured-courses'] as $url) {
            $this->assertEqualsCanonicalizing(['Course ng', 'Course all'], $this->titles($url));
            $this->assertEqualsCanonicalizing(['Course uk', 'Course all'], $this->titles($url, 'uk'));
            $this->assertEqualsCanonicalizing(['Course ng', 'Course all'], $this->titles($url, 'nonsense'));
        }
        $cats = $this->getJson('/api/categories-with-courses', ['X-Region' => 'uk'])->json('data.0.courses');
        $this->assertEqualsCanonicalizing(['Course uk', 'Course all'], collect($cats)->pluck('title')->all());

        $this->getJson("/api/courses/{$this->courses['uk']->id}")->assertNotFound();
        $this->getJson("/api/courses/{$this->courses['uk']->id}", ['X-Region' => 'uk'])->assertOk();
    }

    public function test_a_learners_own_region_wins_over_the_site(): void
    {
        $learner = $this->user('student', 'uk');
        $this->as($learner);
        $this->assertEqualsCanonicalizing(['Course uk', 'Course all'], $this->titles('/api/courses', 'ng'));
        $this->postJson('/api/enroll', ['course_id' => $this->courses['ng']->id])->assertStatus(400);
        $this->postJson('/api/enroll', ['course_id' => $this->courses['uk']->id])->assertSuccessful();
        $this->getJson('/api/user')->assertJsonPath('region', 'uk');

        // An enrolment made elsewhere stays usable
        Enrollment::create(['user_id' => $learner->id, 'course_id' => $this->courses['ng']->id, 'status' => 'active']);
        $this->getJson("/api/courses/{$this->courses['ng']->id}")->assertOk();
    }

    public function test_tutor_list_and_new_course_notices_stay_in_region(): void
    {
        $uk = $this->user('student', 'uk');
        $ng = $this->user('student', 'ng');
        $ids = collect($this->as($uk)->getJson('/api/instructors')->json('data'))->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$this->tutors['uk']->id, $this->tutors['all']->id], $ids);

        $new = $this->course('uk', $this->tutors['uk'], 'New UK course');
        $told = LearnerNotification::where('message', 'like', '%New UK course%')->pluck('user_id')->all();
        $this->assertSame([$uk->id], $told);
        $this->assertSame([$uk->id], CourseAudience::query(['roles' => ['student']], $new)->pluck('id')->all());

        $this->assertSame('uk', $this->course(null, $this->tutors['uk'], 'By UK tutor')->region);
    }

    public function test_uk_sign_up_is_closed_until_opened_then_saves_the_region(): void
    {
        $form = ['first_name' => 'Ailsa', 'surname' => 'Reid', 'email' => 'a@example.com', 'date_of_birth' => '1990-01-01',
            'state' => 'City of Edinburgh', 'password' => 'password1', 'password_confirmation' => 'password1', 'consent' => true];

        $this->getJson('/api/site', ['X-Region' => 'uk'])->assertJsonPath('data.registration_open', false);
        $this->postJson('/api/register', $form, ['X-Region' => 'uk'])->assertForbidden();

        config(['regions.uk.registration_open' => true]);
        $this->postJson('/api/register', $form, ['X-Region' => 'uk'])->assertCreated()->assertJsonPath('data.user.region', 'uk');
        $this->assertSame('uk-2026-12-signup', User::where('email', 'a@example.com')->value('consent_version'));
        // The main site still asks its programme questions
        $this->postJson('/api/register', ['email' => 'b@example.com'] + $form)->assertStatus(422)->assertJsonValidationErrors(['gender', 'has_disability']);
    }

    // ── Admin panel ─────────────────────────────────────────────

    public function test_superadmin_sees_everything_and_can_switch(): void
    {
        $this->user('student', 'uk');
        $this->actingAs($this->user('admin', 'all'));

        $this->assertSame(3, Course::count());
        $this->get('/admin')->assertOk()->assertSee('All regions');
        $this->post('/admin-tools/region', ['region' => 'uk'])->assertRedirect('/admin');

        Livewire::test(ListCourses::class)
            ->assertCanSeeTableRecords([$this->courses['uk'], $this->courses['all']])
            ->assertCanNotSeeTableRecords([$this->courses['ng']]);
        Livewire::test(ListUsers::class)->assertCanNotSeeTableRecords([$this->tutors['ng']]);

        $this->post('/admin-tools/region', ['region' => 'all']);
        $this->assertSame(3, Course::count());
    }

    public function test_uk_admin_only_reaches_uk_records(): void
    {
        $ngLearner = $this->user('student', 'ng');
        $ukLearner = $this->user('student', 'uk');
        foreach ([$ngLearner, $ukLearner] as $u) {
            Enrollment::create(['user_id' => $u->id, 'course_id' => $this->courses['all']->id, 'status' => 'active']);
        }
        SupportMessage::create(['name' => 'N', 'email' => 'n@example.com', 'subject' => 's', 'message' => 'm']);
        $super = $this->user('admin', 'all');
        $admin = $this->user('admin', 'uk');
        $this->actingAs($admin);

        $this->get('/admin')->assertOk()->assertDontSee('id="admin-region"', false);
        $this->get("/admin/users/{$ngLearner->id}/edit")->assertNotFound();
        $this->get("/admin/courses/{$this->courses['ng']->id}/edit")->assertNotFound();
        $this->get("/admin/courses/{$this->courses['all']->id}/edit")->assertForbidden();
        $this->post('/admin-tools/region', ['region' => 'ng'])->assertForbidden();
        session([Region::SESSION_KEY => 'ng']);

        $this->assertEqualsCanonicalizing(
            [$ukLearner->id, $admin->id, $this->tutors['uk']->id, $this->tutors['all']->id], User::pluck('id')->all());
        $this->assertNull(User::find($super->id));
        $this->assertSame([$ukLearner->id], Enrollment::pluck('user_id')->all());
        $this->assertSame(0, SupportMessage::count());
    }

    public function test_uk_admin_cannot_change_shared_records_or_leave_the_region(): void
    {
        $module = Module::create(['course_id' => $this->courses['all']->id, 'title' => 'M', 'sort_order' => 1, 'is_active' => true]);
        $admin = $this->user('admin', 'uk');
        $this->actingAs($admin);

        foreach ([
            fn () => Course::find($this->courses['all']->id)->update(['title' => 'Hacked']),
            fn () => User::find($this->tutors['all']->id)->update(['password' => 'x']),
            fn () => Module::find($module->id)->update(['title' => 'Hacked']),
            fn () => Course::find($this->courses['all']->id)->delete(),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('Should be refused');
            } catch (HttpException $e) {
                $this->assertSame(403, $e->getStatusCode());
            }
        }

        $admin->update(['region' => 'all']);
        $this->assertSame('uk', $admin->fresh()->region);
        $this->assertSame('uk', User::create(['name' => 'X', 'email' => 'x@example.com', 'password' => 'p', 'role' => 'admin', 'region' => 'all'])->region);
        // Enrolment counts still move on a shared course
        Course::find($this->courses['all']->id)->increment('enrollment_count');
        $this->assertSame(1, (int) $this->courses['all']->fresh()->enrollment_count);
    }

    public function test_form_refreshes_know_who_is_signed_in(): void
    {
        $admin = $this->user('admin', 'uk');
        \Illuminate\Support\Facades\Route::middleware('web')->post('/refresh-check', fn () => ['limit' => Region::lockedTo()]);
        $signedIn = fn () => $this->withSession([auth()->guard('web')->getName() => $admin->id]);

        $signedIn()->post('/refresh-check', [], ['X-Livewire' => 'true'])->assertExactJson(['limit' => 'uk']);
    }

    public function test_course_form_offers_only_tutors_from_its_region(): void
    {
        $this->actingAs($this->user('admin', 'all'));
        Livewire::test(CreateCourse::class)
            ->fillForm(['region' => 'uk'])
            ->assertFormFieldExists('tutor_id', function ($field) {
                $options = array_keys($field->getOptions());
                sort($options);

                return $options === [$this->tutors['uk']->id, $this->tutors['all']->id];
            });
    }

    public function test_exports_follow_the_region(): void
    {
        $super = $this->user('admin', 'all');
        $uk = $this->user('admin', 'uk');
        $export = (new Export)->forceFill(['user_id' => $super->id]);
        $this->assertFalse((new ExportPolicy)->view($uk, $export));
        $this->assertTrue((new ExportPolicy)->view($super, (new Export)->forceFill(['user_id' => $uk->id])));

        // Built in a UK view, then run on the queue with no session
        $this->actingAs($super);
        session([Region::SESSION_KEY => 'uk']);
        $query = \App\Filament\Exports\UserExporter::modifyQuery(User::query()->withoutGlobalScopes());
        session()->forget(Region::SESSION_KEY);
        $this->assertEqualsCanonicalizing([$super->id, $uk->id, $this->tutors['uk']->id, $this->tutors['all']->id], $query->pluck('id')->all());
    }

    public function test_partner_dashboard_counts_its_own_region(): void
    {
        $this->user('student', 'ng');
        $this->user('student', 'uk');
        $this->user('student', 'uk');
        $partner = $this->user('partner', 'uk');
        $partner->update(['dashboard_permissions' => array_keys(config('partner_dashboard.sections'))]);
        $json = $this->as($partner)->getJson('/api/partner/dashboard')->assertOk()->json();
        $kpis = collect(\Illuminate\Support\Arr::dot($json))->filter(fn ($v) => $v === 'total_learners')->keys()->first();
        $this->assertNotNull($kpis);
        $this->assertSame(2, data_get($json, \Str::beforeLast($kpis, '.key') . '.value'));
    }

    public function test_organisation_takes_its_accounts_region(): void
    {
        $owner = $this->user('organisation', 'uk');
        $this->assertSame('uk', Organisation::create(['user_id' => $owner->id, 'name' => 'Farm'])->region);
    }

    public function test_the_api_address_can_carry_the_region(): void
    {
        $this->assertEqualsCanonicalizing(['Course uk', 'Course all'], $this->titles('/api/uk/courses?per_page=50'));
        $this->assertEqualsCanonicalizing(['Course ng', 'Course all'], $this->titles('/api/ng/courses'));
        $this->assertEqualsCanonicalizing(['Course ng', 'Course all'], $this->titles('/api/courses'));
        $this->assertContains('Course uk', $this->titles('/api/uk/courses', 'ng')); // address beats header
        $this->getJson('/api/fr/courses')->assertNotFound();

        $this->getJson('/api/uk/courses/' . $this->courses['uk']->id)->assertOk();
        $this->getJson('/api/uk/courses/' . $this->courses['ng']->id)->assertNotFound();

        $this->assertContains('Fife', $this->getJson('/api/uk/locations/states')->json('data.*.name'));
        $this->assertContains('Lagos', $this->getJson('/api/ng/locations/states')->json('data.*.name'));

        // Changing the address doesn't open another region to someone signed in
        $this->as($this->user('student', 'ng'));
        $this->assertNotContains('Course uk', $this->titles('/api/uk/courses'));
    }

    public function test_uk_lists_only_categories_with_uk_courses(): void
    {
        $empty = Category::create(['name' => 'Main site only', 'slug' => 'main-only', 'is_active' => true]);
        foreach (['categories', 'categories-with-courses'] as $list) {
            $this->assertSame(['Agri'], $this->getJson("/api/uk/$list")->json('data.*.name'));
            $this->assertContains($empty->name, $this->getJson("/api/ng/$list")->json('data.*.name'));
        }
    }

    public function test_post_bodies_survive_the_region_address(): void
    {
        config(['regions.uk.registration_open' => true]);
        $org = [
            'contact_name' => 'Ailsa', 'email' => 'ailsa@example.com', 'password' => 'password1', 'password_confirmation' => 'password1',
            'name' => 'Leith Growers', 'organisation_type' => 'farm', 'talent_needs' => 'Growers',
            'country' => 'United Kingdom', 'state' => 'City of Edinburgh', 'city' => 'Leith',
        ];
        $this->postJson('/api/uk/organisations/register', $org)->assertCreated();
        $this->assertSame('uk', Organisation::where('name', 'Leith Growers')->value('region'));
        $this->assertSame('uk', User::where('email', 'ailsa@example.com')->value('region'));

        config(['regions.uk.registration_open' => false]);
        $this->postJson('/api/uk/organisations/register', ['email' => 'b@example.com'] + $org)->assertForbidden();
    }

    public function test_coco_belongs_to_its_site(): void
    {
        $uk = $this->postJson('/api/uk/chatbot/session', [])->assertOk()->json('data.session_token');
        $ng = $this->postJson('/api/chatbot/session', [])->assertOk()->json('data.session_token');
        $this->assertSame('uk', \App\Models\ChatbotSession::where('session_token', $uk)->value('region'));
        $this->assertSame('ng', \App\Models\ChatbotSession::where('session_token', $ng)->value('region'));

        $coco = app(\App\Services\ChatbotService::class);
        $prompt = $coco->buildSystemPrompt('uk');
        foreach (['Agrisiti Learn', 'Course uk', 'not open yet'] as $text) {
            $this->assertStringContainsString($text, $prompt);
        }
        foreach (['Course ng', 'Hausa', '/invest', 'Agrisiti Academy', '{$'] as $text) {
            $this->assertStringNotContainsString($text, $prompt);
        }
        $main = $coco->buildSystemPrompt('ng');
        $this->assertStringContainsString('Course ng', $main);
        $this->assertStringContainsString('Hausa', $main);
        $this->assertStringNotContainsString('Course uk', $main);

        $picks = $this->postJson('/api/uk/chatbot/recommendations', ['session_token' => $uk])->assertOk()->json('data.recommendations.*.course.title');
        $this->assertNotContains('Course ng', $picks);
        $this->assertNotEmpty($picks);

        // Each region's admins see their own chats; the superadmin sees both
        [$ukAdmin, $super] = [$this->user('admin', 'uk'), $this->user('admin', 'all')];
        $this->actingAs($ukAdmin);
        $this->assertSame([$uk], \App\Models\ChatbotSession::pluck('session_token')->all());
        $this->actingAs($super);
        $this->assertSame(2, \App\Models\ChatbotSession::count());
    }

    public function test_uk_cv_needs_no_programme_answers_and_starts_private(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $details = ['date_of_birth' => '1995-01-01', 'phone' => '0131 496 0000', 'state' => 'Fife'];
        $uk = tap($this->user('student', 'uk'))->update($details);
        $ng = tap($this->user('student', 'ng'))->update($details);

        $this->assertSame([], \App\Support\ParticipantProfile::missingForCv($uk));
        $this->assertNotSame([], \App\Support\ParticipantProfile::missingForCv($ng));
        $this->assertSame([$uk->id], \App\Support\ParticipantProfile::scopeCvReady(User::where('role', 'student'))->pluck('id')->all());

        $cvs = app(\App\Services\CvService::class);
        $cv = $cvs->build($uk);
        $this->assertFalse((bool) $cv->open_to_work);
        $this->assertSame('uk', $cv->template);
        $this->assertStringNotContainsString('Academy', json_encode($cv->data));
        $main = $cvs->build($ng);
        $this->assertTrue((bool) $main->open_to_work);
        $this->assertSame('nigeria', $main->template);
    }

    public function test_uk_enquiries_are_saved_and_emailed(): void
    {
        $body = ['name' => 'Isla', 'email' => 'isla@example.com', 'subject' => 'UK enquiry', 'message' => "It's <b>me</b>"];
        $this->postJson('/api/uk/support-messages', $body)->assertCreated();
        $this->assertSame('uk', SupportMessage::where('email', 'isla@example.com')->value('region'));
        Mail::assertQueued(\App\Mail\EnquiryMail::class, fn ($m) => $m->hasTo('info@agrisiti.com'));
        $mail = new \App\Mail\EnquiryMail(SupportMessage::first());
        $mail->assertHasReplyTo('isla@example.com');
        $mail->assertSeeInText("It's <b>me</b>");

        $this->postJson('/api/support-messages', $body)->assertCreated();
        Mail::assertQueued(\App\Mail\EnquiryMail::class, 1); // main site unchanged
    }

    public function test_one_address_sends_each_request_to_its_regions_copy(): void
    {
        $root = sys_get_temp_dir() . '/' . uniqid('region');
        foreach (['laravel', 'agrisiti-uk'] as $app) {
            mkdir("$root/$app/bootstrap", 0777, true);
            copy(base_path('bootstrap/region.php'), "$root/$app/bootstrap/region.php");
        }
        $sent = function (string $uri, ?string $header = null, ?string $cookie = null, string $from = 'laravel') use ($root) {
            [$server, $cookies, $get] = [$_SERVER, $_COOKIE, $_GET];
            $_SERVER = ['REQUEST_URI' => $uri] + ($header ? ['HTTP_X_REGION' => $header] : []);
            $_COOKIE = $cookie ? ['site_region' => $cookie] : [];
            try {
                return (require "$root/$from/bootstrap/region.php") ? 'uk' : 'ng';
            } finally {
                [$_SERVER, $_COOKIE, $_GET] = [$server, $cookies, $get];
            }
        };

        $this->assertSame('ng', $sent('/api/courses', 'uk')); // no UK copy yet
        touch("$root/agrisiti-uk/.ready");

        $this->assertSame('ng', $sent('/api/courses'));
        $this->assertSame('uk', $sent('/api/courses', 'uk'));
        $this->assertSame('uk', $sent('/api/courses?page=2', 'UK'));
        $this->assertSame('ng', $sent('/api/courses', 'ng'));
        $this->assertSame('ng', $sent('/api/courses', 'somewhere'));
        $this->assertSame('uk', $sent('/api/uk/courses'));
        $this->assertSame('ng', $sent('/api/ng/courses', 'uk'));
        $this->assertSame('ng', $sent('/api/courses', null, 'uk')); // the API ignores the panel's choice
        $this->assertSame('uk', $sent('/admin', null, 'uk'));
        $this->assertSame('ng', $sent('/admin'));
        $this->assertSame('ng', $sent('/api/courses', 'uk', null, 'agrisiti-uk')); // never hands on to itself
        \Illuminate\Support\Facades\File::deleteDirectory($root);
    }

    public function test_a_server_can_serve_one_region_only(): void
    {
        config(['regions.only' => 'uk', 'regions.uk.registration_open' => true]);

        $this->getJson('/api/ng/courses')->assertNotFound();
        $this->getJson('/api/uk/courses')->assertOk();
        $this->assertSame('uk', $this->getJson('/api/site', ['X-Region' => 'ng'])->json('data.region'));

        // Everything created here belongs to the UK
        $this->assertSame('uk', $this->course(null, $this->tutors['ng'])->fresh()->region);
        $this->assertSame('uk', User::factory()->create(['role' => 'student'])->fresh()->region);

        $boss = $this->user('admin', 'all');
        $this->get('/admin/login')->assertOk()->assertSee('panel-region');
        $this->actingAs($boss)->get('/admin/courses')->assertOk()->assertSee('panel-region')->assertDontSee('save-region');
        $this->get('/admin/courses/create')->assertOk()->assertSee('save-region');
        $this->assertSame('uk', Region::shown()); // no Nigerian figures on the UK dashboard
        \Livewire\Livewire::test(\App\Filament\Widgets\AdminStatsWidget::class)->assertSee('£0.00')->assertDontSee('Demo Hub');
        $this->assertStringEndsWith('/admin/users/5?region=uk', Region::panelUrl('/admin/users/5'));
    }
}
