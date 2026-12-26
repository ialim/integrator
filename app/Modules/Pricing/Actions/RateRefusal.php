<?php

namespace App\Modules\Pricing\Actions;

/** Why a well-formed Platform Rate change or reconfirmation was refused. */
enum RateRefusal
{
    /** Above 3%, up to and including 10%. */
    case NeedsSecondPerson;

    /** Above 10%: only an Admin can override it. */
    case ProbableTypingError;

    /** A request to a second person for a change of 3% or less. */
    case NoSecondPersonNeeded;

    /** Another change already waits for a second person. */
    case RequestWaiting;

    /** An override of a change that is within 10%. */
    case NoOverrideNeeded;

    /** The first rate has nothing to compare with, so it is shown back in words first. */
    case FirstRateNotConfirmed;

    case NoRateYet;

    /** Reconfirmed or set already on this Lagos day. */
    case AlreadyConfirmedToday;

    /** The rate changed after the page was read, so the person has not seen the one in force. */
    case RateChangedSince;
}
