<?php

namespace ElgiborSolution\Authentication\Support;

/**
 * The `<section>` key of every top-level config except `authentication` (e.g. config('inventory.permissions'),
 * config('inventory.menu')). Shared by authentication:sync-permissions and authentication:sync-menu.
 */
class ConfigDiscovery
{
    /** @return array<string, array<mixed>> config key => that config's section (arrays only) */
    public static function sections(string $section): array
    {
        $found = [];
        foreach (config()->all() as $key => $config) {
            $value = is_array($config) ? ($config[$section] ?? null) : null;
            if ($key !== 'authentication' && is_array($value)) {
                $found[(string) $key] = $value;
            }
        }

        return $found;
    }
}
