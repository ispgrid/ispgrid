<?php

namespace App\Notifications;

/**
 * One file sent with a message, held in memory only: it is rendered at send time and never written to disk.
 */
final readonly class Attachment
{
    public function __construct(
        public string $filename,
        public string $mimetype,
        public string $contents,
    ) {}

    public function base64(): string
    {
        return base64_encode($this->contents);
    }
}
