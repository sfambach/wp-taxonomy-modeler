<?php declare(strict_types=1);

namespace Taxmod\WordPress\Http;

use Taxmod\Core\Http\CallLedger;

/** The calls of a {@see \Taxmod\Core\Http\CallLimit} in one option per counter, not autoloaded. */
final class OptionCallLedger implements CallLedger
{
    public const PREFIX = 'taxmod_calls_';

    public function state(string $name): array
    {
        $state = get_option(self::PREFIX . sanitize_key($name), []);

        return is_array($state) ? $state : [];
    }

    public function keep(string $name, array $state): void
    {
        update_option(self::PREFIX . sanitize_key($name), $state, false);
    }
}
