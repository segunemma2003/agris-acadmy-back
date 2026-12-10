<?php

namespace App\Mail;

use App\Models\Course;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/** "New course" email sent from Admin → Courses → Notify people. */
class CourseAnnouncementMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public $tries = 3;
    public $backoff = [60, 300];
    public $timeout = 30;

    public function __construct(
        public User $user,
        public Course $course,
        public string $subjectLine,
        public ?string $note = null,
    ) {}

    public function build()
    {
        return $this->subject($this->subjectLine)
            ->view('emails.course-announcement', [
                'user' => $this->user,
                'course' => $this->course,
                'note' => $this->note,
                'url' => rtrim(config('services.frontend.url', 'https://academy.agrisiti.com'), '/') . '/courses/' . $this->course->slug,
            ]);
    }

    public function failed(\Throwable $exception): void
    {
        \Log::error('Course announcement email failed', [
            'user_id' => $this->user->id,
            'course_id' => $this->course->id,
            'error' => $exception->getMessage(),
        ]);
    }
}
