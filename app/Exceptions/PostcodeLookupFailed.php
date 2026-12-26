<?php

namespace App\Exceptions;

use RuntimeException;

/** The postcode service did not answer. This says nothing about whether the postcode is real. */
class PostcodeLookupFailed extends RuntimeException {}
