<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

/** Where a child process of a test writes: a file, as a read from a pipe blocks on Windows. */
final class ChildOutput
{
    /**
     * proc_open()'s descriptors for stdout and stderr in one file, opened once: PHP's mode `a` does not
     * append on Windows, so of two handles each overwrites what the other wrote.
     *
     * @return array{1: resource, 2: resource}
     */
    public static function to(string $path): array
    {
        $file = fopen($path, 'a') ?: throw new \RuntimeException("cannot open $path");
        return [1 => $file, 2 => $file];
    }
}
