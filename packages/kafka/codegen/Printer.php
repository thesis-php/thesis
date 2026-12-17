<?php

declare(strict_types=1);

namespace Thesis\Kafka\Generator;

use Nette\PhpGenerator\ClassType;
use Nette\PhpGenerator\EnumType;
use Nette\PhpGenerator\InterfaceType;
use Nette\PhpGenerator\Method;
use Nette\PhpGenerator\PhpFile;
use Nette\PhpGenerator\PhpNamespace;
use Nette\PhpGenerator\PsrPrinter;
use Nette\PhpGenerator\TraitType;

/**
 * @internal
 */
final class Printer extends PsrPrinter
{
    private const string EMPTY_BODY_SUFFIX = "{\n}\n";

    /**
     * Prints a file with strict types that holds the namespace.
     */
    public static function file(\Nette\PhpGenerator\Printer $printer, PhpNamespace $namespace): string
    {
        $file = new PhpFile()
            ->setStrictTypes()
            ->add($namespace)
        ;

        return $printer
            ->setTypeResolving(true)
            ->printFile($file)
        ;
    }

    #[\Override]
    public function printMethod(Method $method, ?PhpNamespace $namespace = null, bool $isInterface = false): string
    {
        $method = parent::printMethod($method, $namespace, $isInterface);

        if (str_ends_with($method, self::EMPTY_BODY_SUFFIX)) {
            $method = rtrim($method, self::EMPTY_BODY_SUFFIX) . "{}\n";
        }

        return self::normalize($method);
    }

    #[\Override]
    public function printClass(
        TraitType|InterfaceType|ClassType|EnumType $class,
        ?PhpNamespace $namespace = null,
    ): string {
        $class = parent::printClass($class, $namespace);

        if (str_ends_with($class, self::EMPTY_BODY_SUFFIX)) {
            $class = rtrim($class, self::EMPTY_BODY_SUFFIX) . " {}\n";
        }

        return self::normalize($class);
    }

    private static function normalize(string $code): string
    {
        return str_replace('else if', 'elseif', $code);
    }
}
