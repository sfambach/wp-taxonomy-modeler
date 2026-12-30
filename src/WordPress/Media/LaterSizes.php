<?php declare(strict_types=1);

namespace Taxmod\WordPress\Media;

/**
 * A picture uploaded in the logistics gets only the size its page shows at once; every other size of the site is made after the
 * answer has gone out.
 *
 * Grundlast 30.12. (Earth, live data): of an upload's 354 ms, 203 went to the image sizes (GD); live the upload took 7.5 s.
 * Stefan 30.12. (card «Später nachrechnen», and in words: «es sollte nur so lange dauern, wie das Bild hochgeladen ist und alle
 * zusätzlichen Views sollten dann im Hintergrund gemacht werden»). The module Entwicklung puts these pictures into posts, whose
 * featured image needs the theme's banner size: nothing may stay missing.
 *
 * - **At once:** {@see self::NOW} only, the picture is marked {@see self::META}.
 * - **After the answer:** the same request finishes the response and makes the missing sizes (`shutdown`).
 * - **Caught up:** a run cut short leaves the mark; a single cron event makes the sizes of marked pictures, a few at a time.
 * - **Never without:** a marked picture that becomes a featured image, or whose size is asked for, gets its sizes first.
 */
final class LaterSizes
{
    /** The sizes an upload makes at once: the one its page shows below the mask. */
    public const NOW = ['medium'];

    /** Marks a picture whose other sizes are still to be made. */
    public const META = '_taxmod_sizes_later';

    /** The catch-up event. */
    public const HOOK = 'taxmod_later_sizes';

    /** Pictures one catch-up run completes. */
    public const PER_RUN = 5;

    /** Seconds after an upload before the catch-up looks. */
    public const DELAY = 300;

    /** @var array<int, true> marked in this request, made after the answer */
    private static array $mine = [];

    private static bool $making = false;

    public static function boot(): void
    {
        add_action(self::HOOK, [self::class, 'catchUp']);
        add_action('added_post_meta', [self::class, 'featured'], 10, 4);
        add_action('updated_post_meta', [self::class, 'featured'], 10, 4);
        add_filter('image_downsize', [self::class, 'asked'], 1, 3);
    }

    /**
     * Runs an upload with only {@see self::NOW}; a picture it makes is marked and its other sizes come after the answer.
     *
     * @template T
     * @param  callable(): T $upload
     * @return T
     */
    public static function around(callable $upload): mixed
    {
        $only = static fn (array $sizes): array => array_intersect_key($sizes, array_flip(self::NOW));
        add_filter('intermediate_image_sizes_advanced', $only, PHP_INT_MAX);

        try {
            $id = $upload();
        } finally {
            remove_filter('intermediate_image_sizes_advanced', $only, PHP_INT_MAX);
        }

        if (is_int($id) && $id > 0 && wp_attachment_is_image($id)) {
            self::mark($id);
        }

        return $id;
    }

    /** Marks a picture, makes its sizes after this request's answer and keeps a catch-up in case that is cut short. */
    public static function mark(int $id): void
    {
        update_post_meta($id, self::META, '1');

        if (self::$mine === []) {
            // After everything else of the request (page times included), so the answer's time is the upload's.
            add_action('shutdown', [self::class, 'afterAnswer'], PHP_INT_MAX);
        }

        self::$mine[$id] = true;

        if (wp_next_scheduled(self::HOOK) === false) {
            wp_schedule_single_event(time() + self::DELAY, self::HOOK);
        }
    }

    /** `shutdown`: the answer goes out, then the sizes of this request's pictures are made. */
    public static function afterAnswer(): void
    {
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }

        foreach (array_keys(self::$mine) as $id) {
            self::complete($id);
        }

        self::$mine = [];
    }

    /** The cron event: a few marked pictures; if more are left, the next run is planned. */
    public static function catchUp(): void
    {
        $ids = get_posts([
            'post_type'      => 'attachment',
            'post_status'    => 'inherit',
            'meta_key'       => self::META,
            'fields'         => 'ids',
            'posts_per_page' => self::PER_RUN + 1,
            'orderby'        => 'ID',
            'order'          => 'ASC',
            'no_found_rows'  => true,
        ]);

        foreach (array_slice(array_map('intval', $ids), 0, self::PER_RUN) as $id) {
            self::complete($id);
        }

        if (count($ids) > self::PER_RUN && wp_next_scheduled(self::HOOK) === false) {
            wp_schedule_single_event(time() + 60, self::HOOK);
        }
    }

    /** `added_post_meta`/`updated_post_meta`: a marked picture that becomes a featured image gets its sizes first. */
    public static function featured(int $metaId, int $postId, string $key, mixed $value): void
    {
        if ($key === '_thumbnail_id' && (int) $value > 0) {
            self::complete((int) $value);
        }
    }

    /** `image_downsize`: a size of a marked picture is asked for (a post, a gallery) — its sizes are made before WordPress answers. */
    public static function asked(mixed $out, int $id, mixed $size): mixed
    {
        if ($out === false && ! self::$making && ! (is_string($size) && in_array($size, self::NOW, true)) && get_post_meta($id, self::META, true) !== '') {
            self::complete($id);
        }

        return $out;
    }

    /** Makes the missing sizes of a marked picture and takes the mark off; false when WordPress could not make them. */
    public static function complete(int $id): bool
    {
        if ($id <= 0 || get_post_meta($id, self::META, true) === '') {
            return true;
        }

        if (self::$making) {
            return false;
        }

        self::$making = true;

        try {
            require_once ABSPATH . 'wp-admin/includes/image.php';

            if (wp_get_missing_image_subsizes($id) !== []) {
                $made = wp_update_image_subsizes($id);

                if (is_wp_error($made)) {
                    return false;
                }
            }

            delete_post_meta($id, self::META);

            return true;
        } finally {
            self::$making = false;
        }
    }
}
