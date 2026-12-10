<?php

namespace App\Jobs;

use App\Mail\CourseAnnouncementMail;
use App\Models\CourseAnnouncement;
use App\Services\NotificationService;
use App\Support\CourseAudience;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Mail;

/** Queues one email (and optionally an in-app notice) per recipient of a course announcement. */
class SendCourseAnnouncementJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 600;
    public int $tries = 1;

    public function __construct(public int $announcementId) {}

    public function handle(): void
    {
        $a = CourseAnnouncement::with('course')->find($this->announcementId);
        if (! $a || ! $a->course || $a->finished_at) {
            return;
        }

        $queued = 0;
        CourseAudience::query($a->audience, $a->course)->select(['id', 'name', 'first_name', 'email', 'notification_preferences'])
            ->chunkById(200, function ($users) use ($a, &$queued) {
                foreach ($users as $user) {
                    Mail::to($user->email)->queue(new CourseAnnouncementMail($user, $a->course, $a->subject, $a->message));
                    $queued++;
                }
                if ($a->in_app) {
                    NotificationService::createForUsers(
                        $users, 'course_added', $a->subject,
                        $a->message ?: "A new course '{$a->course->title}' is now available for enrollment.",
                        'course', $a->course->id,
                        ['course_id' => $a->course->id, 'course_title' => $a->course->title, 'course_slug' => $a->course->slug],
                    );
                }
            });

        $a->update(['queued' => $queued, 'finished_at' => now()]);
    }
}
