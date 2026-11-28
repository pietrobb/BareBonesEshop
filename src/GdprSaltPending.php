<?php
declare(strict_types=1);

/**
 * R63 (review round 28, finding 2): the GDPR salt is missing while a restore holds the backup's copy aside (or this user
 * cannot tell whether it does). Hashing waits for the copy; records that only log a hash are kept without it.
 */
final class GdprSaltPending extends RuntimeException
{
}
