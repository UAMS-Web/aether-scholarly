<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Publications;

/**
 * The verification state of a publication.
 *
 * Every fetched publication starts as a candidate; a verifier then approves or
 * rejects it. The backing values are what the `verification_status` field stores.
 */
enum VerificationStatus: string
{
    case Candidate = 'candidate';
    case Approved = 'approved';
    case Rejected = 'rejected';
}
