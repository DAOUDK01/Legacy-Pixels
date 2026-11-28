<?php

namespace App\Domain\People;

use Illuminate\Mail\Mailable;
use Illuminate\Support\Carbon;

/**
 * Invitation e-mail. Deliberately NOT queued: the single-use token must never be written to the jobs
 * table, the outbox or a log — only its hash is stored (specification section 4).
 */
class InvitationMail extends Mailable
{
    public function __construct(public string $token, public Carbon $expiresAt) {}

    public function link(): string
    {
        return Invitations::link($this->token);
    }

    public function build(): self
    {
        $url = $this->link();

        return $this->subject('[Legacy Pixels] You are invited to the Workforce Portal')
            ->html(
                '<p>You have been invited to the Legacy Pixels Workforce Portal.</p>'
                .'<p>Open this link to accept and set up your sign-in: <a href="'.e($url).'">'.e($url).'</a></p>'
                .'<p style="color:#64748b;font-size:12px">This link can be used once and expires on '
                .e($this->expiresAt->copy()->utc()->format('j M Y H:i')).' UTC.</p>'
            );
    }
}
