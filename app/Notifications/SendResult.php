<?php

namespace App\Notifications;

/**
 * What a provider says about one message. A provider maps every error of its API to failed(); it throws only when
 * it could not reach the API at all, and the job treats that as retryable. held() is a third answer: not sent, and
 * not the message's fault (the WhatsApp session is down, or WhatsApp limited new chats); it waits without using a try.
 */
final readonly class SendResult
{
    /**
     * @param  ?string  $heldKind  why it was held: 'unreachable', 'disconnected', 'timelock' or 'capping'
     */
    private function __construct(
        public bool $sent,
        public string $providerMessageId,
        public string $reason,
        public bool $retryable,
        public ?int $retryAfterSeconds,
        public bool $held = false,
        public ?string $heldKind = null,
    ) {}

    public static function sent(string $providerMessageId): self
    {
        return new self(true, $providerMessageId, '', false, null);
    }

    public static function failed(string $reason, bool $retryable = false, ?int $retryAfterSeconds = null): self
    {
        return new self(false, '', $reason, $retryable, $retryAfterSeconds);
    }

    public static function held(string $reason, int $retryAfterSeconds, ?string $kind = null): self
    {
        return new self(false, '', $reason, true, $retryAfterSeconds, true, $kind);
    }
}
