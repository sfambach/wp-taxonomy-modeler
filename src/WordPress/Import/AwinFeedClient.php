<?php declare(strict_types=1);

namespace Taxmod\WordPress\Import;

use Taxmod\Core\Http\CallLimit;
use Taxmod\Core\Http\HttpRequest;
use Taxmod\Core\Http\HttpTransport;
use Taxmod\Core\Import\AwinFeed;
use Taxmod\Core\Import\AwinFeedError;
use Taxmod\WordPress\Http\WpHttpTransport;

/**
 * A shop's Awin feed on this site: downloaded over the limited port (D-1713) only when asked — a search of the purchasing
 * page or the settings — and the kept list is older than a day; read into a slim list in a folder under wp-content that
 * the web cannot open, one file per shop. A search reads that list, never the web.
 */
final class AwinFeedClient
{
    /** Downloads a day at most per shop: the feed is renewed daily, the rest is for a failed try. */
    public const PER_DAY = 3;

    /** Age at which the kept list is renewed on the next search. */
    public const FRESH = DAY_IN_SECONDS;

    private readonly HttpTransport $transport;

    /**
     * @param string        $slug the shop's key, e.g. `reichelt`: names the list, its state and the call counter
     * @param StoredSecrets $url  the feed address (it carries the Awin key)
     */
    public function __construct(private readonly string $slug, private readonly StoredSecrets $url, ?HttpTransport $transport = null)
    {
        // D-1713: the limits on the modeller's port. The whole range takes a while.
        $this->transport = $transport ?? WpHttpTransport::limited(
            static fn (string $reason): \Throwable => AwinFeedError::unreachable($reason),
            CallLimit::perSecond('awin-' . $slug, 1, self::PER_DAY),
            static fn (string $why, CallLimit $limit): \Throwable => $why === 'day' ? AwinFeedError::dayUsed($limit->perDay) : AwinFeedError::busy(),
            timeout: 180,
        );
    }

    /**
     * The offers for a search under the shop's name; renews the list first when it is missing or older than a day. When
     * renewing fails but an older list is kept, that one answers and the failure goes along.
     *
     * @return array{0: list<array<string, mixed>>, 1: ?AwinFeedError} the offers and why the list could not be renewed, if so
     */
    public function search(string $query, string $merchant): array
    {
        $failed = null;
        $age    = $this->age();

        if ($age === null || $age > self::FRESH) {
            try {
                $this->load();
            } catch (AwinFeedError $e) {
                if (! is_readable($this->file())) {
                    throw $e;
                }

                $failed = $e;
            }
        }

        $slim = fopen($this->file(), 'rb');

        if ($slim === false) {
            throw AwinFeedError::unreachable('list not readable');
        }

        try {
            return [AwinFeed::search($slim, $query, $merchant), $failed];
        } finally {
            fclose($slim);
        }
    }

    /** Downloads the feed now and replaces the kept list. @return int the articles read */
    public function load(): int
    {
        $url = ($this->url->values() ?? throw AwinFeedError::noUrl())[0];

        if (! AwinFeed::isFeedUrl($url)) {
            throw AwinFeedError::badUrl();
        }

        $response = $this->transport->send(new HttpRequest('GET', $url, ['Accept' => 'text/csv, application/gzip, */*']));

        if ($response->status >= 400 || $response->body === '') {
            throw AwinFeedError::refused('HTTP ' . $response->status);
        }

        $dir  = $this->folder();
        $raw  = $this->file() . '.download';
        $next = $this->file() . '.next';
        file_put_contents($raw, $response->body);
        unset($response);
        $in  = gzopen($raw, 'rb');
        $out = fopen($next, 'wb');

        if ($in === false || $out === false) {
            @unlink($raw);

            throw AwinFeedError::unreachable('cannot write ' . $dir);
        }

        try {
            $count = AwinFeed::slim($in, $out);
        } finally {
            gzclose($in);
            fclose($out);
            @unlink($raw);
        }

        if ($count === 0) {
            @unlink($next);

            throw AwinFeedError::refused('no articles');
        }

        rename($next, $this->file());
        update_option($this->state(), ['at' => time(), 'count' => $count], false);

        return $count;
    }

    /** Seconds since the list was read, null when there is none. */
    public function age(): ?int
    {
        $state = get_option($this->state(), []);

        return is_array($state) && isset($state['at']) && is_readable($this->file()) ? max(0, time() - (int) $state['at']) : null;
    }

    /** The articles of the kept list. */
    public function count(): int
    {
        $state = get_option($this->state(), []);

        return is_array($state) ? (int) ($state['count'] ?? 0) : 0;
    }

    /** Removes the kept list (the address was deleted). */
    public function forget(): void
    {
        @unlink($this->file());
        delete_option($this->state());
    }

    /** When the list was last read and how many articles it has; not secret. */
    private function state(): string
    {
        return 'taxmod_awin_' . $this->slug;
    }

    private function file(): string
    {
        return WP_CONTENT_DIR . '/taxmod-awin/' . sanitize_key($this->slug) . '.tsv';
    }

    /** The folder, made on first use and closed to the web (prices are public, the lists need not be). */
    private function folder(): string
    {
        $dir = dirname($this->file());

        if (! is_dir($dir)) {
            wp_mkdir_p($dir);
        }

        if (! is_file($dir . '/.htaccess')) {
            file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n");
            file_put_contents($dir . '/index.php', "<?php\n// Silence.\n");
        }

        return $dir;
    }
}
