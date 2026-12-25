<?php

namespace App\Services\Engagement;

use App\Mail\EngagementDigest;
use App\Models\User;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Swift_Mailer;
use Swift_Mime_SimpleMessage;
use Swift_Transport;
use Throwable;

class EngagementDigestTransport
{
    public const SMTP_TIMEOUT = 10;

    public function __construct(private MailManager $mail)
    {
    }

    public function send(User $user, array $payload): void
    {
        $config = config('mail.mailers.smtp');
        if (($config['transport'] ?? null) !== 'smtp') {
            throw new RuntimeException('Engagement requires an SMTP mailer.');
        }

        $mailer = clone $this->mail->mailer('smtp');
        $config['timeout'] = self::SMTP_TIMEOUT;
        $swift = new class($this->mail->createTransport($config), $user->email) extends Swift_Mailer {
            public bool $accepted = false;

            public function __construct(Swift_Transport $transport, private string $recipient)
            {
                parent::__construct($transport);
            }

            public function send(Swift_Mime_SimpleMessage $message, &$failedRecipients = null)
            {
                if (array_keys($message->getTo() ?? []) !== [$this->recipient] || $message->getCc() || $message->getBcc()) {
                    throw new RuntimeException('Engagement recipient was overridden.');
                }

                $count = parent::send($message, $failedRecipients);
                $this->accepted = $count === 1;

                return $count;
            }
        };
        $mailer->setSwiftMailer($swift);
        try {
            $mailer->to($user->email)->send(new EngagementDigest($user, $payload));
        } catch (Throwable $error) {
            if (!$swift->accepted) {
                throw $error;
            }

            Log::warning('engagement.digest.after_acceptance_error', ['error_class' => get_class($error)]);
        }

        // In Laravel 8, MessageSent can fire even when Swift returns zero.
        if (!$swift->accepted) {
            throw new RuntimeException('SMTP did not confirm engagement acceptance.');
        }
    }
}
