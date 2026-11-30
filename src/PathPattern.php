<?php
declare(strict_types=1);

/**
 * R63 (review round 28, finding 8): a configured path inside a glob() pattern. Its [, ], *, ? and braces were read as
 * wildcards: with the SQLite database at /x/shop[1]/db the doctor listed and the restore sweep deleted the files of
 * /x/shop1. quote() escapes them, so only the pattern's own wildcards match.
 */
final class PathPattern
{
    /**
     * $literal escaped for glob() (no GLOB_NOESCAPE, no GLOB_BRACE). Windows has no glob escape (\ separates directories)
     * and its paths cannot hold * or ?; a [ is matched literally as the class [[] (] alone and braces already are).
     * R65 (review round 25, low): was returned as it was there, so C:\x\shop[1]\db still matched C:\x\shop1\db.
     */
    public static function quote(string $literal, ?bool $windows = null): string
    {
        if ($windows ?? DIRECTORY_SEPARATOR === '\\') return str_replace('[', '[[]', $literal);
        return (string)preg_replace('/[\\\\*?\[\]{}]/', '\\\\$0', $literal);
    }
}
