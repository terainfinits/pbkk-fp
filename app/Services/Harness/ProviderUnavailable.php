<?php
// Fitur: Harness tugas coding
// connect with ./SenopatiAgent.php, ../../Jobs/RunCodingAgent.php

namespace App\Services\Harness;

use RuntimeException;

/**
 * A provider failure that may succeed on retry: timeouts, dropped connections,
 * rate limits and gateway errors. Configuration errors stay plain RuntimeExceptions.
 */
class ProviderUnavailable extends RuntimeException {}
