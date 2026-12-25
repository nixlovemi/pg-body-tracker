<?php

namespace Tests\Feature\Engagement;

use App\Models\User;
use App\Services\Engagement\EngagementDigestTransport;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Mailer;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Event;
use Mockery;
use RuntimeException;
use Swift_Mailer;
use Swift_Transport;
use Tests\TestCase;

class EngagementTransportTest extends TestCase
{
    public function testTheSingleRecipientMustBeAcceptedBySmtp(): void
    {
        $swiftTransport = Mockery::mock(Swift_Transport::class);
        $swiftTransport->shouldReceive('isStarted')->once()->andReturn(true);
        $swiftTransport->shouldReceive('send')->once()->andReturn(1);
        $swiftTransport->shouldReceive('stop')->once();

        $this->send($swiftTransport);
    }

    public function testZeroAcceptedRecipientsIsFailureEvenIfLaravelFiresMessageSent(): void
    {
        $swiftTransport = Mockery::mock(Swift_Transport::class);
        $swiftTransport->shouldReceive('isStarted')->once()->andReturn(true);
        $swiftTransport->shouldReceive('send')->once()->andReturn(0);
        $swiftTransport->shouldReceive('stop')->once();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('SMTP did not confirm engagement acceptance.');
        $this->send($swiftTransport);
    }

    public function testSmtpAcceptanceSurvivesAnErrorClosingTheConnection(): void
    {
        $swiftTransport = Mockery::mock(Swift_Transport::class);
        $swiftTransport->shouldReceive('isStarted')->once()->andReturn(true);
        $swiftTransport->shouldReceive('send')->once()->andReturn(1);
        $swiftTransport->shouldReceive('stop')->once()->andThrow(new RuntimeException('private SMTP reply'));

        $this->send($swiftTransport);
    }

    public function testCancelledLaravelSendIsFailure(): void
    {
        Event::listen(MessageSending::class, fn () => false);
        $swiftTransport = Mockery::mock(Swift_Transport::class);
        $swiftTransport->shouldNotReceive('send');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('SMTP did not confirm engagement acceptance.');
        $this->send($swiftTransport);
    }

    private function send(Swift_Transport $swiftTransport): void
    {
        $mailer = new Mailer('smtp', app('view'), new Swift_Mailer($swiftTransport), app('events'));
        $mailer->alwaysFrom('sender@example.test');
        $manager = Mockery::mock(MailManager::class);
        $manager->shouldReceive('mailer')->with('smtp')->once()->andReturn($mailer);
        $manager->shouldReceive('createTransport')->once()->withArgs(
            fn (array $config) => $config['transport'] === 'smtp' && $config['timeout'] === 10
        )->andReturn($swiftTransport);
        $user = User::factory()->make(['id' => 1, 'email' => 'authorized@example.test']);

        (new EngagementDigestTransport($manager))->send($user, ['reasons' => []]);
    }
}
