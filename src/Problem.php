<?php

namespace App;

/** Something the person did that can't be done, with the HTTP status the API answers (400 bad input, 404 unknown, 409 not now). */
final class Problem extends \RuntimeException
{
    public function __construct(string $message, public readonly int $status = 400)
    {
        parent::__construct($message);
    }
}
