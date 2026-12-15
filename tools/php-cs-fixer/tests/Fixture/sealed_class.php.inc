<?php

declare(strict_types=1);

namespace Example;

/**
 * @api
 * @phpstan-sealed Child
 */
class Base {}

/**
 * @api
 */
class Child extends Base {}

class Helper {}
-----
<?php

declare(strict_types=1);

namespace Example;

/**
 * @api
 * @phpstan-sealed Child
 */
class Base {}

/**
 * @api
 */
final class Child extends Base {}

final class Helper {}
