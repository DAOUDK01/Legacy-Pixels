<?php

namespace Tests\Feature\Identity;

use App\Mail\PortalNotificationMail;
use App\Models\Notification;
use App\Support\Notifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** E-mail copies of notifications (section 15: in-app first, optional transactional e-mail). */
class NotificationEmailTest extends TestCase
{
    private function notifyAli(string $kind = 'DUE_REMINDER'): void
    {
        $this->as('sana')->getApi('/me')->assertOk(); // an organization context, as in a real request
        DB::transaction(fn () => Notifier::employee($this->emp('ali'), $kind, 'Due soon', 'x', '/tasks'));
    }

    public function test_deployment_default_emails_people_who_never_changed_preferences(): void
    {
        config(['portal.notification_email_default' => true]);
        Mail::fake();
        $this->as('ali')->getApi('/me/notification-preferences')->assertOk()->assertJsonPath('preferences.email', true);

        $this->notifyAli();
        Mail::assertQueued(PortalNotificationMail::class, fn (PortalNotificationMail $m) => $m->hasTo('ali@legacypixels.test') && $m->href === '/tasks');
    }

    public function test_default_off_sends_no_email(): void
    {
        config(['portal.notification_email_default' => false]);
        Mail::fake();
        $this->notifyAli();
        Mail::assertNothingQueued();
    }

    public function test_people_can_turn_email_off(): void
    {
        config(['portal.notification_email_default' => true]);
        Mail::fake();
        $this->as('ali')->putApi('/me/notification-preferences', [
            'muted' => [], 'quietHours' => ['enabled' => false, 'start' => '20:00', 'end' => '08:00'], 'email' => false,
        ])->assertOk();
        $this->notifyAli();
        Mail::assertNothingQueued();
    }

    public function test_mandatory_notices_are_emailed_too(): void
    {
        config(['portal.notification_email_default' => true]);
        Mail::fake();
        $this->notifyAli('SECURITY');
        Mail::assertQueued(PortalNotificationMail::class);
    }

    public function test_mail_failure_never_blocks_the_in_app_notification(): void
    {
        config(['portal.notification_email_default' => true, 'mail.default' => 'failing']);
        config(['mail.mailers.failing' => ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 1, 'timeout' => 1]]);
        config(['queue.default' => 'sync']);
        $before = Notification::query()->where('user_id', $this->usr('ali'))->count();
        $this->notifyAli();
        $this->assertSame($before + 1, Notification::query()->where('user_id', $this->usr('ali'))->count());
    }
}
