<?php

namespace App\Exceptions;

/** The first stock receipt needs a fresh transaction snapshot to see the new weekly period. */
final class WeeklyQuotaSnapshotConflict extends \RuntimeException
{
}
