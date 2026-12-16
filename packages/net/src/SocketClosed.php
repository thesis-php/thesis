<?php

declare(strict_types=1);

namespace Thesis\Net;

use Thesis\Io\IoException;

/**
 * A socket operation started after {@see Socket::close()} or {@see Socket::abort()}, or was waiting
 * when the local socket closed.
 *
 * @api
 */
final class SocketClosed extends IoException {}
