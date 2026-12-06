<?php

/**
 * R76 (review round 34, medium 6): a mail MailService::send() answered rate_limited ($result): the job sending it waits for
 * the window (MailService::deferRateLimited()) instead of counting it as a failed try.
 */
class MailRateLimited extends RuntimeException {
    public function __construct(public readonly array $result, string $message = 'mail rate limited', ?Throwable $previous = null) {
        parent::__construct($message, 0, $previous);
    }
}
