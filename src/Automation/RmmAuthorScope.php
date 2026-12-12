<?php

declare(strict_types=1);

namespace ITFlow\Automation;

/** IT-DS-156: optional extra of an RmmScriptDispatcher: may the administrator who saved the rule run scripts on this device (role ability and department scope)? */
interface RmmAuthorScope
{
    public function authorMayRun(int $authorUserId, int $deviceId): bool;
}
