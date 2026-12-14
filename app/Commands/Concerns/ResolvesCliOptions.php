<?php

namespace App\Commands\Concerns;

use CodeIgniter\CLI\CLI;

trait ResolvesCliOptions
{
    /**
     * Resolve an option from both invocation styles. CI4's parser (shared
     * by spark and the command() test helper) never splits on '=' —
     * '--option=value' lands under the literal key 'option=value' — so the
     * equals form is normalized here. Checking $params first keeps commands
     * testable through command(); CLI options cover direct spark argv.
     */
    private function resolveOption(array $params, string $name): string|bool|null
    {
        if (array_key_exists($name, $params)) {
            return $params[$name] ?? true;
        }

        foreach ($params as $key => $value) {
            if (is_string($key) && str_starts_with($key, $name . '=')) {
                return substr($key, strlen($name) + 1);
            }
        }

        $option = CLI::getOption($name);
        if ($option !== null) {
            return $option;
        }

        foreach (array_keys(CLI::getOptions()) as $key) {
            if (is_string($key) && str_starts_with($key, $name . '=')) {
                return substr($key, strlen($name) + 1);
            }
        }

        return null;
    }
}
