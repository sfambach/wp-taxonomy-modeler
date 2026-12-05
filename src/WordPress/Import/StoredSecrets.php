<?php declare(strict_types=1);

namespace Taxmod\WordPress\Import;

/**
 * The secrets of one connection that only work together (client ID + secret, private key + application secret), each
 * a {@see StoredSecret}, asked and kept as one. The one place instead of a «StoredKeys» per module (Prüftor G8, 05.12.).
 */
final class StoredSecrets
{
    /** @var list<StoredSecret> */
    private readonly array $secrets;

    public function __construct(StoredSecret ...$secrets)
    {
        $this->secrets = array_values($secrets);
    }

    /** @return list<string>|null all values in the given order, or null when one is missing */
    public function values(): ?array
    {
        $values = [];

        foreach ($this->secrets as $secret) {
            $value = $secret->value();

            if ($value === null || $value === '') {
                return null;
            }

            $values[] = $value;
        }

        return $values;
    }

    /** true when every value comes from wp-config.php */
    public function fromConstant(): bool
    {
        return $this->all(static fn (StoredSecret $s): bool => $s->slot()->fromConstant());
    }

    public function isStored(): bool
    {
        return ! $this->all(static fn (StoredSecret $s): bool => ! $s->slot()->isStored());
    }

    /** true when a value is stored but no longer opens — the salts in wp-config.php changed */
    public function broken(): bool
    {
        return ! $this->all(static fn (StoredSecret $s): bool => ! $s->slot()->broken());
    }

    /**
     * An empty value keeps the stored one. Caller has checked capability and nonce and sanitized.
     *
     * @param list<string> $values in the given order
     */
    public function save(#[\SensitiveParameter] array $values): void
    {
        foreach ($this->secrets as $i => $secret) {
            $secret->save((string) ($values[$i] ?? ''));
        }
    }

    public function forget(): void
    {
        foreach ($this->secrets as $secret) {
            $secret->forget();
        }
    }

    /** @param \Closure(StoredSecret): bool $test */
    private function all(\Closure $test): bool
    {
        foreach ($this->secrets as $secret) {
            if (! $test($secret)) {
                return false;
            }
        }

        return true;
    }
}
