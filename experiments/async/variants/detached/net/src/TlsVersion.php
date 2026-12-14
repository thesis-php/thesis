<?php

declare(strict_types=1);

namespace Thesis\Net;

/**
 * The lowest TLS version a side agrees to. Older ones are broken and not offered at all.
 *
 * @api
 */
enum TlsVersion
{
    case Tls12;
    case Tls13;
}
