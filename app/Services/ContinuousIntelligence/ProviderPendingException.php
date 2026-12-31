<?php

namespace App\Services\ContinuousIntelligence;

use RuntimeException;

/**
 * A paid provider task was submitted but has not finished yet. It is deferred, never counted
 * as a collection failure, and a scheduled reconciliation picks its result up later.
 */
class ProviderPendingException extends RuntimeException {}
