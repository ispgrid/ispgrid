<?php

namespace App\Enums;

/**
 * What Terminate does with the unpaid invoice of the period that runs: keep it owed, cancel it, or reissue it for
 * the days used only.
 */
enum TerminateInvoice: string
{
    case Keep = 'keep';
    case Cancel = 'cancel';
    case DaysUsed = 'days-used';
}
