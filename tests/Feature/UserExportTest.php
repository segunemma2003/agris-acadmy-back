<?php

namespace Tests\Feature;

use App\Filament\Exports\UserExporter;
use App\Filament\Resources\ExportResource\Pages\ListExports;
use App\Models\Category;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\User;
use Filament\Actions\Exports\Models\Export;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class UserExportTest extends TestCase
{
    use RefreshDatabase;

    public function test_export_has_every_saved_field_with_readable_answers(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $u = User::factory()->cvReady()->create([
            'role' => 'student', 'first_name' => 'Amina', 'surname' => 'Bello', 'has_disability' => 'yes',
            'disability_types' => ['vision', 'self_describe'], 'disability_description' => 'Low vision', 'consent_method' => 'physical',
            'work_organisation' => 'ITF Minna', 'date_of_birth' => '2000-05-04',
        ]);
        $cat = Category::create(['name' => 'Crops', 'slug' => 'crops']);
        $course = Course::create(['category_id' => $cat->id, 'title' => 'Rice Farming', 'slug' => 'rice', 'description' => 'x', 'is_published' => true]);
        Enrollment::create(['user_id' => $u->id, 'course_id' => $course->id, 'status' => 'completed', 'progress_percentage' => 100, 'enrolled_at' => now(), 'completed_at' => now()]);

        $columns = UserExporter::getColumns();
        $names = array_map(fn ($c) => $c->getName(), $columns);
        foreach (['consent_method', 'disability_types', 'disability_description', 'main_work', 'income_band', 'value_chain_track', 'training_objective', 'work_organisation', 'courses', 'profile_complete'] as $field) {
            $this->assertContains($field, $names, "$field is exportable");
        }

        $export = Export::create(['exporter' => UserExporter::class, 'total_rows' => 1, 'file_disk' => 'local', 'user_id' => $admin->id]);
        $map = array_combine($names, array_map(fn ($c) => $c->getLabel(), $columns));
        $exporter = new UserExporter($export, $map, []);
        $record = UserExporter::modifyQuery(User::query())->find($u->id);
        $row = array_combine($names, $exporter($record));

        $this->assertSame('Vision / seeing (difficulty seeing clearly, even with glasses); Self-describe', $row['disability_types']);
        $this->assertSame('Yes (physical signed copy filed or photo uploaded)', $row['consent_method']);
        $this->assertSame('2000-05-04', $row['date_of_birth']);
        $this->assertStringContainsString('Rice Farming (completed, 100%)', $row['courses']);
        $this->assertSame('Yes', $row['profile_complete']);
        $this->assertEquals(1, $row['completed_enrollments_count']);
    }

    public function test_downloads_page_lists_exports_and_admins_can_download_any(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $other = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $mine = Export::create(['exporter' => UserExporter::class, 'total_rows' => 3, 'successful_rows' => 3, 'processed_rows' => 3, 'file_disk' => 'local', 'file_name' => 'users', 'user_id' => $other->id, 'completed_at' => now()]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);
        Livewire::test(ListExports::class)->assertSuccessful()->assertCanSeeTableRecords([$mine]);
        $this->assertTrue($admin->can('view', $mine), 'an admin can download an export another admin ran');
        $this->assertFalse(User::factory()->create(['role' => 'student'])->can('view', $mine));
    }

    public function test_admin_bell_uses_its_own_table_and_learner_notifications_are_untouched(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        \Illuminate\Support\Facades\DB::table('notifications')->insert([
            'user_id' => $admin->id, 'type' => 'course_added', 'title' => 'Learner notice', 'message' => 'x',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // what an export does when it finishes
        \Filament\Notifications\Notification::make()->title('Export completed')->sendToDatabase($admin);
        $this->assertSame(1, $admin->adminNotifications()->count());

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);
        Livewire::test(\App\Livewire\AdminDatabaseNotifications::class)
            ->assertSuccessful()
            ->call('markAllNotificationsAsRead')
            ->call('clearNotifications');

        $this->assertSame(0, $admin->adminNotifications()->count(), 'bell cleared');

        // the bell in the admin top bar is ours, not Filament's built-in one
        Filament::bootCurrentPanel();
        $html = (string) \Filament\Support\Facades\FilamentView::renderHook(\Filament\View\PanelsRenderHook::GLOBAL_SEARCH_AFTER);
        $this->assertStringContainsString('fi-topbar-database-notifications-btn', $html);
        $this->assertFalse(Filament::getPanel('admin')->hasDatabaseNotifications(), 'built-in bell (learner table) stays off');
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('notifications')->count(), 'learner notifications left alone');

        // a page still holding Filament's own bell (opened before the fix) goes to ours too
        \Filament\Notifications\Notification::make()->title('Another export')->sendToDatabase($admin);
        $id = $admin->adminNotifications()->value('id');
        Livewire::test('filament.livewire.database-notifications')->call('removeNotification', $id)->assertSuccessful();
        $this->assertSame(0, $admin->adminNotifications()->count());
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('notifications')->count());
    }
}
