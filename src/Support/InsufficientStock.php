<?php

namespace Goldnead\StatamicPayments\Support;

use RuntimeException;

/** Roll back checkout before returning a stock refusal. */
final class InsufficientStock extends RuntimeException {}
