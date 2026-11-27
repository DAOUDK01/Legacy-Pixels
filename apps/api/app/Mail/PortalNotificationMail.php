<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * Optional transactional e-mail for ordinary notifications. By design it carries only the title and
 * a link to the authenticated detail page: no salaries, screenshots or private leave notes (section 15).
 */
class PortalNotificationMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public string $title, public string $href) {}

    public function build(): self
    {
        $url = rtrim((string) config('portal.portal_url'), '/').'/'.ltrim($this->href, '/');

        return $this->subject('[Legacy Pixels] '.$this->title)
            ->html(
                '<p>'.e($this->title).'</p>'
                .'<p>Sign in to the Workforce Portal to see the details: <a href="'.e($url).'">'.e($url).'</a></p>'
                .'<p style="color:#64748b;font-size:12px">For your privacy this message does not include pay, monitoring or leave details.</p>'
            );
    }
}
