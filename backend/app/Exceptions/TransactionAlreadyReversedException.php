<?php

namespace App\Exceptions;

use DomainException;

final class TransactionAlreadyReversedException extends DomainException {}
