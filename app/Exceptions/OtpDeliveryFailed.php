<?php

namespace App\Exceptions;

use RuntimeException;

/** Deliberately excludes provider response bodies, credentials and the OTP. */
final class OtpDeliveryFailed extends RuntimeException
{
}
