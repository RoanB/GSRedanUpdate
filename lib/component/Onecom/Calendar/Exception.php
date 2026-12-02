<?php

declare(strict_types=1);

/**
 * Onecom_Calendar_Exception
 *
 * Non-retryable failure of the one.com sync (bad credentials,
 * malformed payload, rejected request). Thrown by the client and the
 * engine; the endpoint turns it into the run's last_error.
 *
 * @author Roan Buysse <roan@buysse.io>
 */

class Onecom_Calendar_Exception extends \Exception {
}
