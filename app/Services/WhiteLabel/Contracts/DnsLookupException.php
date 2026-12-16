<?php

namespace App\Services\WhiteLabel\Contracts;

use RuntimeException;

/** The resolver failed: nothing was learned about the records. */
class DnsLookupException extends RuntimeException {}
