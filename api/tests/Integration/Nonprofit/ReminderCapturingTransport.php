<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Nonprofit;

use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

final class ReminderCapturingTransport implements TransportInterface
{
    /** @var list<Email> */
    public array $messages = [];
    public ?string $failFor = null;

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        if ($this->failFor !== null && $message instanceof Email && in_array($this->failFor, array_map(static fn ($a) => $a->getAddress(), $message->getTo()), true)) {
            throw new \RuntimeException('Synthetic SMTP failure');
        }
        $this->messages[] = $message;
        return new SentMessage($message, $envelope ?? Envelope::create($message));
    }

    public function __toString(): string
    {
        return 'synthetic://reminders';
    }
}
