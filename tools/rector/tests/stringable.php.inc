<?php

namespace Example;

use Stringable as Text;

interface Stringable {}
interface Address extends Text {}
abstract class Report implements \Stringable {}

interface Label extends \Stringable
{
    public function __toString(): string;
}

interface Caption extends Stringable, Text
{
    public function __toString(): string;
}

final class Title implements \Stringable, Stringable
{
    public function __toString(): string
    {
        return 'title';
    }
}

$message = new class implements \Stringable {
    public function __toString(): string
    {
        return 'message';
    }
};
-----
<?php

namespace Example;

use Stringable as Text;

interface Stringable {}
interface Address extends Text {}
abstract class Report implements \Stringable {}

interface Label
{
    public function __toString(): string;
}

interface Caption extends Stringable
{
    public function __toString(): string;
}

final class Title implements Stringable
{
    public function __toString(): string
    {
        return 'title';
    }
}

$message = new class
{
    public function __toString(): string
    {
        return 'message';
    }
};
