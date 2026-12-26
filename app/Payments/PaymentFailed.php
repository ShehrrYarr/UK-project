<?php

namespace App\Payments;

use RuntimeException;

/** The message is safe to show to staff. */
class PaymentFailed extends RuntimeException {}
