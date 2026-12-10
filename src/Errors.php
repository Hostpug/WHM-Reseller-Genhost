<?php
declare(strict_types=1);

namespace GenHost\Reseller;

/** A problem the person using the page caused or can fix; its message is shown to them. */
class UserError extends \RuntimeException
{
}

/** whmapi1 failed or returned something unusable. */
class WhmApiException extends \RuntimeException
{
}
