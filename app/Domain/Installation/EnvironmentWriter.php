<?php

namespace App\Domain\Installation;

use RuntimeException;

class EnvironmentWriter
{
    public function write(array $values): void
    {
        $path = config('installation.env_path');
        $content = is_file($path) ? file_get_contents($path) : file_get_contents(base_path('.env.example'));
        foreach ($values as $key => $value) {
            if (! preg_match('/^[A-Z][A-Z0-9_]*$/', $key) || preg_match('/[\r\n\0]/', (string) $value)) {
                throw new RuntimeException('Invalid environment value.');
            }
            $escaped = str_replace(['\\', '"', '$'], ['\\\\', '\\"', '\\$'], (string) $value);
            $line = $key.'="'.$escaped.'"';
            $pattern = '/^'.preg_quote($key, '/').'=[^\r\n]*$/m';
            $content = preg_match($pattern, $content) ? preg_replace_callback($pattern, fn () => $line, $content) : rtrim($content).PHP_EOL.$line.PHP_EOL;
        }
        $temp = tempnam(dirname($path), '.gi-env-');
        if (! $temp || file_put_contents($temp, $content, LOCK_EX) === false) {
            throw new RuntimeException('Could not save environment configuration.');
        }
        chmod($temp, is_file($path) ? (fileperms($path) & 0777) : 0600);
        if (! rename($temp, $path)) {
            @unlink($temp);
            throw new RuntimeException('Could not publish environment configuration.');
        }
    }
}
