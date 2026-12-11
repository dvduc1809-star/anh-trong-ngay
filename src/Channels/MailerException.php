<?php
declare(strict_types=1);

namespace App\Channels;

final class MailerException extends \RuntimeException
{
    public function __construct(string $message, public bool $retry)
    {
        parent::__construct($message);
    }
}
