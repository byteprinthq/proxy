<?php

declare(strict_types=1);

namespace WebDomains;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Tells the person who had a domain that it went to another server. */
final class Letter extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(private readonly string $name, private readonly string $server, private readonly string $link)
    {
        $this->queue = 'low';
    }

    /** @return list<string> */
    public function via(): array
    {
        return ['mail'];
    }

    public function toMail(): MailMessage
    {
        $say = fn (string $key): string => (string) trans("ext-proxy::ui.mail.$key", ['name' => $this->name, 'server' => $this->server]);

        return (new MailMessage)->subject($say('subject'))->greeting($say('subject'))->line($say('what'))->line($say('back'))->action($say('open'), $this->link);
    }
}
