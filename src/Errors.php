<?php
declare(strict_types=1);

namespace Gryphon\Backup;

/** A problem whose message is safe to show to the cPanel user. Anything else is logged and shown as a reference number. */
class UserError extends \RuntimeException
{
}

/** The network connection failed (DNS, TCP, TLS, timeout). Safe to show; worth retrying. */
class NetError extends UserError
{
}

/** The remote service answered "busy" or 5xx. Worth retrying. */
class RetryableError extends UserError
{
}

/** The Google/Microsoft access was revoked or expired: the customer must click Reconnect. */
class ReauthRequired extends UserError
{
}

/** The server's license is not active: everything stops. The message is neutral (no product names). */
class LicenseError extends UserError
{
}
