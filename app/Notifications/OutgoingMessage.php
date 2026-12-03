<?php

namespace App\Notifications;

/**
 * Everything a provider gets for one message: one number, one approved template and its values in order.
 */
final readonly class OutgoingMessage
{
    /**
     * @param  string  $to  E.164, e.g. +919876543210
     * @param  array<string, string>  $template  the rule's template fields (MSG91: template_id; wacrm: name, language)
     * @param  list<string>  $values  the template parameters, in order, each cut to the provider's maxValueLength() when it has one
     * @param  ?string  $preview  the approved text with the values filled in, for the log only; never sent
     * @param  string  $reference  the notification_log id, for providers that accept a client reference
     * @param  list<Attachment>  $attachments  files to send with it, for providers that send files (SendsFiles)
     * @param  ?string  $text  the rule's text with the values filled in, to send, for providers that send it (SendsRuleText)
     */
    public function __construct(
        public string $to,
        public array $template,
        public array $values,
        public ?string $preview,
        public string $reference,
        public array $attachments = [],
        public ?string $text = null,
    ) {}
}
