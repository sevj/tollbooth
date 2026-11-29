<?php

declare(strict_types=1);

namespace Tollbooth\Inbound\Expectation;

enum ExpectationStatus: string
{
    case None = 'none';
    case OnTime = 'on_time';
    case Late = 'late';
    case Missing = 'missing';
}
