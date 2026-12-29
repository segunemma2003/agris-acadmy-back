<?php

namespace App\Mail;

use App\Models\SupportMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/** Tells the team about a website enquiry. Replying goes straight to the sender. */
class EnquiryMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public int $tries = 3;
    public array $backoff = [60, 300];

    public function __construct(public SupportMessage $enquiry) {}

    public function build()
    {
        return $this->subject($this->enquiry->subject)
            ->replyTo($this->enquiry->email, $this->enquiry->name)
            ->text('emails.enquiry');
    }
}
