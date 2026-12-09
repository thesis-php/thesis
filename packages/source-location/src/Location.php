<?php

declare(strict_types=1);

namespace Thesis\SourceLocation;

/**
 * A location identifies a line in a file.
 *
 * @api
 */
final readonly class Location
{
    /**
     * The code of eval() is in a file like "/app/src/foo.php(12) : eval()'d code", nested eval() appends more:
     * its location is the line of the outermost eval().
     *
     * @param non-empty-string $file
     * @param positive-int $line
     */
    public static function of(string $file, int $line): self
    {
        if (!str_ends_with($file, " : eval()'d code")) {
            // Without this return, ordinary paths reach the same result after running the regex.
            // @infection-ignore ReturnRemoval
            return new self($file, $line);
        }

        // Match the entire chain so a marker inside a directory name stays part of the path.
        $suffix = "\\([1-9]\\d*\\) : eval\\(\\)'d code";

        if (preg_match("/^(.+?)\\(([1-9]\\d*)\\) : eval\\(\\)'d code(?:{$suffix})*\\z/s", $file, $matches) === 1) {
            /** @var non-empty-string */
            $evalFile = $matches[1];
            /** @var positive-int */
            $evalLine = (int) $matches[2];

            return new self($evalFile, $evalLine);
        }

        return new self($file, $line);
    }

    /**
     * Where the function is declared, null for an internal one.
     */
    public static function ofFunction(\ReflectionFunctionAbstract $function): ?self
    {
        return self::declaration($function);
    }

    /**
     * Where the class is declared, null for an internal one.
     *
     * @param \ReflectionClass<*> $class
     */
    public static function ofClass(\ReflectionClass $class): ?self
    {
        return self::declaration($class);
    }

    /**
     * @param \ReflectionClass<*>|\ReflectionFunctionAbstract $declaration
     */
    private static function declaration(\ReflectionClass|\ReflectionFunctionAbstract $declaration): ?self
    {
        $file = $declaration->getFileName();
        $line = $declaration->getStartLine();

        if ($file === false || $file === '' || $line === false) {
            return null;
        }

        return self::of($file, $line);
    }

    /**
     * @param non-empty-string $file
     * @param positive-int $line
     */
    private function __construct(
        public string $file,
        public int $line,
    ) {}

    /**
     * @return non-empty-string
     */
    public function __toString(): string
    {
        return $this->file . ':' . $this->line;
    }
}
