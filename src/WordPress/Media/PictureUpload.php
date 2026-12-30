<?php declare(strict_types=1);

namespace Taxmod\WordPress\Media;

use Taxmod\Core\Code\QrCode;
use Taxmod\Core\Model\SimpleType;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Admin\NodesScreen;
use Taxmod\WordPress\Admin\Screen;
use Taxmod\WordPress\Draw\DialogMarkup;
use Taxmod\WordPress\Draw\Html;
use Taxmod\WordPress\ModelDoor;
use Taxmod\WordPress\Plugin;
use Taxmod\WordPress\Rights;

/**
 * Pictures uploaded to a record come with their texts filled in (Stefan 2026-12-28): title «name - view», alt text, caption with
 * author and licence, description with the licence or source link — all from the record and one choice of view and origin, all
 * editable before the upload. One building block for every record with a picture field, on the PC and on the phone.
 *
 * ```mermaid
 * flowchart LR
 *   PC["«+ Mediathek» at a picture list"] --> M["mask: view · origin · texts"]
 *   QR["QR code in the record head"] --> P["phone page: the same mask + camera/gallery"]
 *   M -->|"upload with texts"| A["add_attachment sets title, alt, caption, description"]
 *   P -->|"upload with texts"| A
 *   P --> W["media:<id> into the record's picture field, «oblique» first"]
 *   M --> R["new row in the list, saved with the form"]
 * ```
 *
 * The texts are composed in the browser (assets/picture-upload.js) from the patterns {@see self::words()} gives, so what the
 * person sees is what is stored; the server only checks and stores them. The own author, site and licence are options with a
 * default, never hard-wired into a text (`AR-2`).
 *
 * @see docs/NewConcept/90-decision-log.md D-858 (media library at a media field), D-1205 (first picture = title picture)
 */
final class PictureUpload
{
    /** The hidden admin page the record head's QR code opens. */
    public const PAGE = 'taxmod-picture';

    /** admin-ajax: the record's name and the defaults for the mask. */
    public const CONTEXT_ACTION = 'taxmod_picture_context';

    /** admin-ajax: one file from the phone page, stored and hung onto the record. */
    /**
     * Platinen-Regel (Stefan 2026-12-22): a picture may belong on related records too (bare board ↔ revision). A module answers
     * `apply_filters(ALSO_FILTER, [], $record)` with `list<array{record: int, label: string, checked?: bool}>`; the mask offers each
     * as a tick, and only records named here are ever written.
     */
    public const ALSO_FILTER = 'taxmod_picture_also';
    public const HANG_ACTION = 'taxmod_picture_hang';
    public const UPLOAD_ACTION = 'taxmod_picture_upload';

    /** admin-ajax: «−» at a picture just added on the phone page — off the record (and the related ones), out of the library if unused. */
    public const REMOVE_ACTION = 'taxmod_picture_remove';

    /** admin-ajax: the record's pictures in a new order (Stefan 29.12. «Bilder nach oben, nach unten schieben»); the first is the title picture. */
    public const ORDER_ACTION = 'taxmod_picture_order';

    /** The upload's request field with the texts as JSON, and its nonce field. */
    public const TEXTS_FIELD = 'taxmod_picture';

    public const NONCE_FIELD = 'taxmod_picture_nonce';

    private const NONCE = 'taxmod_picture_texts';

    /** The person named as author of own pictures; empty: the user's display name. */
    public const AUTHOR_OPTION = 'taxmod_picture_author';

    /** The licence of own pictures and its address (Stefan 2026-12-03: CC BY 4.0). */
    public const LICENCE_OPTION = 'taxmod_picture_licence';

    public const LICENCE_URL_OPTION = 'taxmod_picture_licence_url';

    private const DEFAULT_LICENCE = 'CC BY 4.0';

    private const DEFAULT_LICENCE_URL = 'https://creativecommons.org/licenses/by/4.0/';

    /** The script of the mask, shared by the record editor and the phone page. */
    public const SCRIPT = 'taxmod-picture-upload';

    /** @param \Closure(): NodesScreen $screen */
    public function __construct(private readonly \Closure $screen)
    {
    }

    /** @param \Closure(): NodesScreen $screen */
    public static function boot(\Closure $screen, Plugin $plugin): void
    {
        $self = new self($screen);

        // Stefan 30.12. «Später nachrechnen»: the other image sizes after the answer, never missing in a post.
        LaterSizes::boot();
        add_action('add_attachment', [self::class, 'applyTexts']);
        add_action('wp_ajax_' . self::CONTEXT_ACTION, $self->context(...));
        add_action('wp_ajax_' . self::UPLOAD_ACTION, $self->upload(...));
        add_action('wp_ajax_' . self::HANG_ACTION, $self->hangMore(...));
        add_action('wp_ajax_' . self::REMOVE_ACTION, $self->remove(...));
        add_action('wp_ajax_' . self::ORDER_ACTION, $self->order(...));
        add_action('admin_menu', static function () use ($self, $plugin): void {
            // A page without a menu entry: the QR code links it, nothing else needs to. Hung under the modeller's menu, so it has a
            // parent and a title (an empty parent left admin-header.php without one: «strip_tags(null)», Earth 29.12.); the entry is
            // taken out only when the menu is drawn — WordPress checks access against the submenu (as Fertigung's BareBoardPage).
            $hook = add_submenu_page('taxmod', __('Add pictures', 'taxmod'), __('Add pictures', 'taxmod'), Rights::WRITE_DATA, self::PAGE, static fn () => print $self->page());
            add_action('admin_head', static fn () => remove_submenu_page('taxmod', self::PAGE));

            if ($hook !== false) {
                add_action('admin_print_styles-' . $hook, $plugin->enqueueStyle(...));
                add_action('admin_print_scripts-' . $hook, static function () use ($plugin): void {
                    $plugin->enqueueScript();
                });
            }
        }, 11); // after the modeller's own menu, so the parent «taxmod» is known
    }

    /** The script and its words; the modeller's script loader calls this wherever a record form can stand. */
    public static function enqueue(string $url, string $version): void
    {
        wp_enqueue_script(self::SCRIPT, $url, ['taxmod-admin'], $version, true);
        wp_add_inline_script(self::SCRIPT, 'window.taxmodPictureUpload=' . wp_json_encode(self::words()) . ';', 'before');
    }

    /**
     * The mask's dialog, once per record form: the one dialog look (D-730, D-804), title, the mask the script fills, «Upload file»
     * first, «Choose from media library» (no texts — the picture is there already), «Cancel». The opener is the media button of a
     * picture list; the script opens the dialog, so its own opener stays hidden.
     */
    public static function dialog(): string
    {
        return '<div class="taxmod-picture-dialog">' . DialogMarkup::of(
            'taxmod-picture-dialog',
            esc_html__('Add picture', 'taxmod'),
            '',
            '<span class="taxmod-dialog-body"><span class="taxmod-picture-mask"></span></span>',
            ListPage::button(__('Upload file', 'taxmod'), attributes: ['type' => 'button', 'data-taxmod-picture-go' => 'upload'], icon: 'upload')
                . ListPage::button(__('Choose from media library', 'taxmod'), attributes: ['type' => 'button', 'data-taxmod-picture-go' => 'library'], icon: 'admin-media'),
            'taxmod-picture-opener',
            cancel: __('Cancel', 'taxmod'),
            title: __('Add picture', 'taxmod'),
            wide: true,
        ) . '</div>';
    }

    /** The address of the phone page for one record — what the QR code holds; `taxmod_open_record` also lets the scanner open the record (D-1206). */
    public static function pageUrl(int $record): string
    {
        return add_query_arg(['page' => self::PAGE, NodesScreen::openRecordArgument() => (string) $record], admin_url('admin.php'));
    }

    /**
     * The QR code in the record head (Stefan 2026-12-28: «Das wäre dann was für den Seitenkopf»): scanned with the phone, it opens
     * the upload of this record. Drawn only for whoever may upload, and only for a record with a picture list.
     */
    public static function headCode(int $record): string
    {
        if ($record <= 0 || ! current_user_can('upload_files') || ! current_user_can(Rights::WRITE_DATA)) {
            return '';
        }

        $url   = self::pageUrl($record);
        $words = __('Add pictures with the phone: scan the code', 'taxmod');

        return '<a class="taxmod-record-head-code" href="' . esc_url($url) . '" title="' . esc_attr($words) . '">'
            . self::svg(QrCode::encode($url), $words)
            . '<span class="taxmod-record-head-code-word">' . esc_html__('Pictures by phone', 'taxmod') . '</span></a>';
    }

    /** One path of dark modules, the quiet zone included; the size is the stylesheet's. */
    private static function svg(\Taxmod\Core\Code\Matrix $code, string $label): string
    {
        $quiet = $code->quietModules();
        $side  = $code->width() + 2 * $quiet;
        $path  = '';

        for ($y = 0; $y < $code->height(); $y++) {
            for ($x = 0; $x < $code->width(); $x++) {
                if ($code->isDark($x, $y)) {
                    $path .= 'M' . ($x + $quiet) . ' ' . ($y + $quiet) . 'h1v1h-1z';
                }
            }
        }

        return '<svg class="taxmod-qr" viewBox="0 0 ' . $side . ' ' . $side . '" role="img" aria-label="' . esc_attr($label) . '" shape-rendering="crispEdges">'
            . '<rect width="' . $side . '" height="' . $side . '" fill="#fff"/><path d="' . $path . '" fill="#000"/></svg>';
    }

    /**
     * The words of the mask and the patterns of its texts, for the script. The views are suggestions; any other word may be typed.
     *
     * @return array<string, mixed>
     */
    public static function words(): array
    {
        return [
            'ajax'    => admin_url('admin-ajax.php'),
            'context' => self::CONTEXT_ACTION,
            'upload'  => self::UPLOAD_ACTION,
            'hang'    => self::HANG_ACTION,
            'remove'  => self::REMOVE_ACTION,
            'order'   => self::ORDER_ACTION,
            'field'   => self::TEXTS_FIELD,
            'nonceField' => self::NONCE_FIELD,
            'nonce'   => wp_create_nonce(self::NONCE),
            // Stefan 2026-12-19: the oblique view is always the title picture.
            'views'   => [
                ['word' => __('Oblique', 'taxmod'), 'alt' => __('oblique view', 'taxmod'), 'title' => true],
                ['word' => __('Front side', 'taxmod'), 'alt' => __('front view', 'taxmod')],
                ['word' => __('Back side', 'taxmod'), 'alt' => __('back view', 'taxmod')],
                ['word' => __('Top', 'taxmod'), 'alt' => __('top view', 'taxmod')],
                ['word' => __('Bottom', 'taxmod'), 'alt' => __('bottom view', 'taxmod')],
                ['word' => __('Side', 'taxmod'), 'alt' => __('side view', 'taxmod')],
                ['word' => __('Detail', 'taxmod'), 'alt' => __('detail', 'taxmod')],
                // Stefan 29.12.: «da könnte man noch Beutel hinzufügen».
                ['word' => __('Bag', 'taxmod'), 'alt' => __('in its bag', 'taxmod')],
                ['word' => __('Render', 'taxmod'), 'alt' => __('rendering', 'taxmod'), 'origin' => 'render'],
            ],
            'origins' => [
                'photo'   => __('Own photo', 'taxmod'),
                'render'  => __('Own rendering', 'taxmod'),
                'screen'  => __('Own screenshot', 'taxmod'),
                'foreign' => __('Someone else\'s', 'taxmod'),
            ],
            // How the caption names the kind of an own picture (Stefan 2026-12-03: «Foto:», «Rendering:», «Screenshot:»).
            'kinds'   => [
                'photo'  => __('Photo', 'taxmod'),
                'render' => __('Rendering', 'taxmod'),
                'screen' => __('Screenshot', 'taxmod'),
            ],
            'patterns' => [
                /* translators: 1: record name, 2: view */
                'title'   => __('%1$s - %2$s', 'taxmod'),
                /* translators: 1: record name, 2: view as alt text */
                'alt'     => __('%1$s, %2$s', 'taxmod'),
                /* translators: 1: title, 2: kind (Photo …), 3: author, 4: site, 5: licence */
                'own'     => __('%1$s | %2$s: %3$s, %4$s, licence %5$s', 'taxmod'),
                /* translators: 1: title, 2: author, 3: licence */
                'foreign' => __('%1$s (picture: %2$s, %3$s)', 'taxmod'),
                /* translators: 1: kind (Photo …), 2: author, 3: site, 4: licence link */
                'ownText' => __('%1$s: %2$s, %3$s. Licence: %4$s', 'taxmod'),
                /* translators: 1: author, 2: licence, 3: source link */
                'foreignText' => __('Picture: %1$s, %2$s. Source: %3$s', 'taxmod'),
            ],
            'labels'  => [
                'heading'   => __('Add picture', 'taxmod'),
                'view'      => __('Picture view', 'taxmod'),
                'free'      => __('Other view …', 'taxmod'),
                'titleHint' => __('The oblique view becomes the title picture (first place).', 'taxmod'),
                'origin'    => __('Origin', 'taxmod'),
                'author'    => __('Author', 'taxmod'),
                'licence'   => __('Licence', 'taxmod'),
                'source'    => __('Source (address)', 'taxmod'),
                'foreignHint' => __('Someone else\'s picture needs author, licence and source.', 'taxmod'),
                'title'     => __('Title', 'taxmod'),
                'alt'       => __('Alt text', 'taxmod'),
                'caption'   => __('Caption', 'taxmod'),
                // Stefan 29.12. «das ist die Lizenz, ne?»: the description holds author and licence (with its link).
                'description' => __('Description (author and licence)', 'taxmod'),
                'upload'    => __('Upload file', 'taxmod'),
                'library'   => __('Choose from media library', 'taxmod'),
                'cancel'    => __('Cancel', 'taxmod'),
                'camera'    => __('Take photo', 'taxmod'),
                'gallery'   => __('Choose pictures', 'taxmod'),
                'galleryHint' => __('Gallery or files; several at once.', 'taxmod'),
                'remove'    => __('Remove', 'taxmod'),
                /* translators: %s: picture title */
                'removeAsk' => __('Remove «%s» from the record and delete it from the media library?', 'taxmod'),
                'keep'      => __('Keep', 'taxmod'),
                'up'        => __('Move up', 'taxmod'),
                'down'      => __('Move down', 'taxmod'),
                'titleImage' => __('Title picture', 'taxmod'),
                'onRecord'  => __('Pictures of the record', 'taxmod'),
                'moved'     => __('Order saved.', 'taxmod'),
                /* translators: %s: picture title */
                'removed'   => __('Removed and deleted: %s', 'taxmod'),
                /* translators: %s: picture title */
                'unhung'    => __('Removed from the record: %s. It stays in the media library, it is used elsewhere.', 'taxmod'),
                'loading'   => __('Reading the record …', 'taxmod'),
                'sending'   => __('Uploading …', 'taxmod'),
                /* translators: %s: picture title */
                'sent'      => __('Added: %s', 'taxmod'),
                'also'      => __('Also add to', 'taxmod'),
                'failed'    => __('The upload failed.', 'taxmod'),
                'missing'   => __('Please fill in author, licence and source.', 'taxmod'),
            ],
        ];
    }

    /** admin-ajax GET: capability → nonce → the record's name and the own defaults. */
    public function context(): void
    {
        if (! current_user_can('upload_files') || ! current_user_can(Rights::WRITE_DATA)) {
            wp_send_json_error(['message' => __('Not allowed.', 'taxmod')], 403);
        }

        check_ajax_referer(self::NONCE, 'nonce');

        $record = absint($_GET['record'] ?? 0);

        if ($record <= 0) {
            wp_send_json_error(['message' => __('No record named.', 'taxmod')], 400);
        }

        wp_send_json_success(['name' => ($this->screen)()->recordName($record), 'also' => $this->also($record)] + self::own());
    }

    /**
     * The own author, site and licence (Stefan 2026-12-03: «<Art>: Stefan Fambach, fambach.net, Lizenz CC BY 4.0»).
     *
     * @return array{author: string, site: string, licence: string, licenceUrl: string}
     */
    private static function own(): array
    {
        // The setting first, then the person's own first and last name, then the display name (which is often a nickname).
        $author = trim((string) get_option(self::AUTHOR_OPTION, ''));
        $user   = wp_get_current_user();
        $full   = trim($user->first_name . ' ' . $user->last_name);
        $host   = (string) wp_parse_url(home_url(), PHP_URL_HOST);

        return [
            'author'     => $author !== '' ? $author : ($full !== '' ? $full : (string) $user->display_name),
            'site'       => (string) preg_replace('/^www\./', '', $host),
            'licence'    => trim((string) get_option(self::LICENCE_OPTION, '')) ?: self::DEFAULT_LICENCE,
            'licenceUrl' => trim((string) get_option(self::LICENCE_URL_OPTION, '')) ?: self::DEFAULT_LICENCE_URL,
        ];
    }

    /**
     * `add_attachment`: an upload that carries the mask's texts gets them — title, caption, description and alt text. Any other
     * upload is left alone. The upload itself was already allowed by WordPress; the nonce shows the texts came from the mask.
     */
    public static function applyTexts(int $attachment): void
    {
        $raw = isset($_REQUEST[self::TEXTS_FIELD]) ? (string) wp_unslash($_REQUEST[self::TEXTS_FIELD]) : '';

        if ($raw === '' || ! current_user_can('upload_files')
            || ! wp_verify_nonce(sanitize_text_field((string) wp_unslash($_REQUEST[self::NONCE_FIELD] ?? '')), self::NONCE)) {
            return;
        }

        $texts = json_decode($raw, true);

        if (! is_array($texts)) {
            return;
        }

        $text  = static fn (string $key): string => sanitize_text_field((string) ($texts[$key] ?? ''));
        $post  = ['ID' => $attachment];
        $title = $text('title');

        if ($title !== '') {
            $post['post_title'] = $title;
            $post['post_name']  = sanitize_title($title);
        }

        if ($text('caption') !== '') {
            $post['post_excerpt'] = $text('caption');
        }

        $description = wp_kses((string) ($texts['description'] ?? ''), ['a' => ['href' => true, 'rel' => true, 'target' => true]]);

        if (trim($description) !== '') {
            $post['post_content'] = $description;
        }

        if (count($post) > 1) {
            wp_update_post(wp_slash($post));
        }

        if ($text('alt') !== '') {
            update_post_meta($attachment, '_wp_attachment_image_alt', wp_slash($text('alt')));
        }
    }

    /**
     * admin-ajax POST from the phone page: capability → nonce → validate → store the file (its texts through {@see applyTexts()})
     * → write `media:<id>` into the record's picture field, first when it is the title picture (D-1205).
     */
    public function upload(): void
    {
        if (! current_user_can('upload_files') || ! current_user_can(Rights::WRITE_DATA)) {
            wp_send_json_error(['message' => __('Not allowed.', 'taxmod')], 403);
        }

        check_ajax_referer(self::NONCE, self::NONCE_FIELD);

        $record = absint($_POST['record'] ?? 0);
        $field  = absint($_POST['field'] ?? 0);
        $first  = ! empty($_POST['first']);
        $door   = new ModelDoor();
        $node   = $door->nodesOf([$record])[$record] ?? 0;
        $fields = $node > 0 ? $door->fields($node) : [];

        if ($node <= 0 || ! isset($fields[$field]) || $fields[$field]['type'] !== SimpleType::Media->value || empty($_FILES['file'])) {
            wp_send_json_error(['message' => __('This record has no such picture field.', 'taxmod')], 400);
        }

        require_once ABSPATH . 'wp-admin/includes/image.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';

        $renamed = self::number($record, $field);

        $id = LaterSizes::around(static fn () => media_handle_upload('file', 0));

        if (is_wp_error($id)) {
            wp_send_json_error(['message' => $id->get_error_message()], 400);
        }

        try {
            self::hang($record, $field, (int) $id, $first, $fields[$field]['multiplicity']);
            $this->hangAlso($record, [(int) $id], $first);
        } catch (\Throwable $e) {
            wp_send_json_error(['message' => $e->getMessage()], 500);
        }

        wp_send_json_success([
            'id'    => (int) $id,
            'title' => (string) get_post_field('post_title', (int) $id, 'raw'),
            'thumb' => (string) wp_get_attachment_image_url((int) $id, 'medium'),
            'also'  => array_values(array_map('absint', (array) wp_unslash($_POST['also'] ?? []))),
            // The picture that carried the title bare and is now «… 1», so the page can say so.
            'renamed' => $renamed > 0 ? ['id' => $renamed, 'title' => (string) get_post_field('post_title', $renamed, 'raw')] : null,
            'pictures' => self::pictures($record, $field),
        ]);
    }

    /**
     * Stefan 29.12. «beim Titel, wenn ich mehrere mache … einen Zähler, 1 ist das erste»: a title the record's pictures already
     * carry gets the next number; the one that carried it bare becomes «… 1». Different views need no number. Rewrites the
     * request's texts before {@see applyTexts()} reads them.
     */
    private static function number(int $record, int $field): int
    {
        $texts = json_decode((string) wp_unslash($_POST[self::TEXTS_FIELD] ?? ''), true);
        $base  = is_array($texts) ? sanitize_text_field((string) ($texts['title'] ?? '')) : '';

        if ($base === '') {
            return 0;
        }

        $bare = 0;
        $high = 0;
        $held = (new ModelDoor())->valuesOf([$record])[$record][$field] ?? [];
        self::primePosts($held);

        foreach ($held as $raw) {
            $media = str_starts_with((string) $raw, 'media:') ? (int) substr((string) $raw, 6) : 0;
            $title = $media > 0 ? (string) get_post_field('post_title', $media, 'raw') : '';

            if ($title === $base) {
                $bare = $media;
                $high = max($high, 1);
            } elseif (preg_match('/^' . preg_quote($base, '/') . ' (\d+)$/u', $title, $m) === 1) {
                $high = max($high, (int) $m[1]);
            }
        }

        if ($high === 0) {
            return 0;
        }

        if ($bare > 0) {
            self::retitle($bare, $base, $base . ' 1');
        }

        $texts['title'] = $base . ' ' . ($high + 1);

        if (str_starts_with((string) ($texts['caption'] ?? ''), $base)) {
            $texts['caption'] = $texts['title'] . substr((string) $texts['caption'], strlen($base));
        }

        $_POST[self::TEXTS_FIELD] = $_REQUEST[self::TEXTS_FIELD] = wp_slash((string) wp_json_encode($texts));

        return $bare;
    }

    /** Title (and the caption that starts with it) of a picture from `$from` to `$to`. */
    private static function retitle(int $media, string $from, string $to): void
    {
        $caption = (string) get_post_field('post_excerpt', $media, 'raw');

        wp_update_post(wp_slash([
            'ID'           => $media,
            'post_title'   => $to,
            'post_name'    => sanitize_title($to),
            'post_excerpt' => str_starts_with($caption, $from) ? $to . substr($caption, strlen($from)) : $caption,
        ]));
    }

    /**
     * admin-ajax POST, «−» on the phone page (Stefan 29.12. «wenn man es löscht, löscht man es aber auch aus der Galerie raus»):
     * capability → nonce → the picture leaves the record's field and the related records named in `also[]` (only those
     * {@see also()} offers); it is deleted from the media library only when nothing else uses it — no record, no post (featured
     * image or content) — and the person may delete it. Otherwise it stays there and the answer says so.
     */
    public function remove(): void
    {
        if (! current_user_can('upload_files') || ! current_user_can(Rights::WRITE_DATA)) {
            wp_send_json_error(['message' => __('Not allowed.', 'taxmod')], 403);
        }

        check_ajax_referer(self::NONCE, self::NONCE_FIELD);

        $record = absint($_POST['record'] ?? 0);
        $field  = absint($_POST['field'] ?? 0);
        $media  = absint($_POST['media'] ?? 0);
        $door   = new ModelDoor();
        $node   = $door->nodesOf([$record])[$record] ?? 0;
        $fields = $node > 0 ? $door->fields($node) : [];

        if ($media <= 0 || get_post_type($media) !== 'attachment' || ! isset($fields[$field]) || $fields[$field]['type'] !== SimpleType::Media->value) {
            wp_send_json_error(['message' => __('This record has no such picture field.', 'taxmod')], 400);
        }

        $asked = array_map('absint', (array) wp_unslash($_POST['also'] ?? []));

        try {
            self::unhang($record, $field, $media, $fields[$field]['multiplicity']);

            foreach ($this->also($record) as $one) {
                if (in_array($one['record'], $asked, true)) {
                    $other = $door->nodesOf([$one['record']])[$one['record']] ?? 0;
                    self::unhang($one['record'], $one['field'], $media, $other > 0 ? ($door->fields($other)[$one['field']]['multiplicity'] ?? '') : '');
                }
            }
        } catch (\Throwable $e) {
            wp_send_json_error(['message' => $e->getMessage()], 500);
        }

        $deleted = current_user_can('delete_post', $media) && ! self::used($media) && wp_delete_attachment($media, true) !== false;

        wp_send_json_success(['deleted' => $deleted, 'pictures' => self::pictures($record, $field)]);
    }

    /**
     * admin-ajax POST: the record's pictures in the order given (`media[]`) — only the same pictures the field holds, in a list
     * field; the first is the title picture (D-1205). One write.
     */
    public function order(): void
    {
        if (! current_user_can('upload_files') || ! current_user_can(Rights::WRITE_DATA)) {
            wp_send_json_error(['message' => __('Not allowed.', 'taxmod')], 403);
        }

        check_ajax_referer(self::NONCE, self::NONCE_FIELD);

        $record = absint($_POST['record'] ?? 0);
        $field  = absint($_POST['field'] ?? 0);
        $door   = new ModelDoor();
        $node   = $door->nodesOf([$record])[$record] ?? 0;
        $fields = $node > 0 ? $door->fields($node) : [];
        $kind   = (string) ($fields[$field]['multiplicity'] ?? '');

        if (! isset($fields[$field]) || $fields[$field]['type'] !== SimpleType::Media->value || (! str_ends_with($kind, '*') && ! str_ends_with($kind, 'n'))) {
            wp_send_json_error(['message' => __('This record has no such picture field.', 'taxmod')], 400);
        }

        $held  = array_values(array_filter(array_map('strval', $door->valuesOf([$record])[$record][$field] ?? []), static fn (string $one): bool => $one !== ''));
        $asked = array_map(static fn ($id): string => 'media:' . absint($id), (array) wp_unslash($_POST['media'] ?? []));
        $same  = $held;
        $want  = $asked;
        sort($same);
        sort($want);

        // Earth 29.12.: a second tab that only changed the order was overwritten silently; the page sends the order it showed.
        $shown = array_map(static fn ($id): string => 'media:' . absint($id), (array) wp_unslash($_POST['shown'] ?? []));

        if ($same !== $want || $shown !== $held) {
            wp_send_json_error(['message' => __('The pictures changed meanwhile; please reload the page.', 'taxmod')], 409);
        }

        try {
            if ($asked !== $held) {
                $door->write([['op' => 'set_values', 'record' => (string) $record, 'values' => [(string) $field => ['values' => $asked]]]]);
            }
        } catch (\Throwable $e) {
            wp_send_json_error(['message' => $e->getMessage()], 500);
        }

        wp_send_json_success(['pictures' => self::pictures($record, $field)]);
    }

    /**
     * The record's pictures in the field's order, for the phone page's list.
     *
     * @return list<array{id: int, title: string, thumb: string}>
     */
    public static function pictures(int $record, int $field): array
    {
        $list = [];
        $held = (new ModelDoor())->valuesOf([$record])[$record][$field] ?? [];
        self::primePosts($held);

        foreach ($held as $raw) {
            $id = str_starts_with((string) $raw, 'media:') ? (int) substr((string) $raw, 6) : 0;

            if ($id > 0 && get_post_type($id) === 'attachment') {
                $list[] = ['id' => $id, 'title' => (string) get_post_field('post_title', $id, 'raw'), 'thumb' => (string) wp_get_attachment_image_url($id, 'medium')];
            }
        }

        return $list;
    }

    /**
     * Grundlast 30.12. (Earth, upload at a record with 18 pictures): the posts and their metadata of the record's pictures in two
     * statements for all, not two a picture (17× `wp_posts` by ID, 17× `wp_postmeta` for one id).
     *
     * @param array<int, mixed> $held the field's raw values
     */
    private static function primePosts(array $held): void
    {
        $ids = [];

        foreach ($held as $raw) {
            $id = str_starts_with((string) $raw, 'media:') ? (int) substr((string) $raw, 6) : 0;

            if ($id > 0) {
                $ids[$id] = $id;
            }
        }

        if (count($ids) > 1) {
            _prime_post_caches(array_values($ids), false, true);
        }
    }

    /** `media:<id>` out of the record's picture field; a single field that held it is emptied. One write, only when it held it. */
    private static function unhang(int $record, int $field, int $media, string $multiplicity): void
    {
        $door  = new ModelDoor();
        $value = 'media:' . $media;
        $held  = array_values(array_filter($door->valuesOf([$record])[$record][$field] ?? [], static fn ($one): bool => (string) $one !== ''));

        if (! in_array($value, $held, true)) {
            return;
        }

        $rest = array_values(array_filter($held, static fn (string $one): bool => $one !== $value));

        if (! str_ends_with($multiplicity, '*') && ! str_ends_with($multiplicity, 'n')) {
            $door->write([['op' => 'set_values', 'record' => (string) $record, 'values' => [(string) $field => '']]]);

            return;
        }

        $door->write([['op' => 'set_values', 'record' => (string) $record, 'values' => [(string) $field => ['values' => $rest]]]]);
    }

    /**
     * Whether anything still uses the picture: a record's value, the site icon or logo, a post's featured image, or a post's
     * content — an image block or HTML (`wp-image-N`), a block that names it only by `"id":N` or `"ids":[…N…]`, or a gallery
     * shortcode `ids="…N…"` (Prüftor 29.12.: deleting from the library is final, an undo only brings the reference back).
     */
    private static function used(int $media): bool
    {
        global $wpdb;

        if ((new ModelDoor())->holdsText('media:' . $media)) {
            return true;
        }

        if ((int) get_option('site_icon') === $media || (int) get_theme_mod('custom_logo') === $media || (int) get_option('custom_logo') === $media) {
            return true;
        }

        if ((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_thumbnail_id' AND meta_value = %s", (string) $media)) > 0) {
            return true;
        }

        // The number as it stands in content: a coarse LIKE finds the candidates, the patterns below decide exactly.
        $contents = $wpdb->get_col($wpdb->prepare(
            "SELECT post_content FROM {$wpdb->posts} WHERE post_type NOT IN ('revision', 'attachment') AND post_content LIKE %s",
            '%' . $wpdb->esc_like((string) $media) . '%'
        ));

        foreach ($contents as $content) {
            if (self::named((string) $content, $media)) {
                return true;
            }
        }

        return false;
    }

    /** Whether `$content` names picture `$media`: class wp-image-N, block attribute "id":N or "ids":[…], gallery ids="…". */
    public static function named(string $content, int $media): bool
    {
        $n = (string) $media;

        if (preg_match('/\bwp-image-' . $n . '\b/', $content) === 1 || preg_match('/"id"\s*:\s*' . $n . '(?![0-9])/', $content) === 1) {
            return true;
        }

        foreach ([
            '/"ids"\s*:\s*\[([0-9,\s]*)\]/',
            '/\[gallery[^\]]*\bids\s*=\s*["\']?([0-9,\s]+)/i',
        ] as $pattern) {
            if (preg_match_all($pattern, $content, $found) > 0) {
                foreach ($found[1] as $list) {
                    if (in_array($n, array_map('trim', explode(',', $list)), true)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * The related records a module offers for `$record` ({@see ALSO_FILTER}), each with its picture field; one without is left out.
     *
     * @return list<array{record: int, label: string, checked: bool, field: int}>
     */
    public function also(int $record): array
    {
        $screen = ($this->screen)();
        $list   = [];

        foreach ((array) apply_filters(self::ALSO_FILTER, [], $record) as $one) {
            $other = is_array($one) ? absint($one['record'] ?? 0) : 0;
            $field = $other > 0 && $other !== $record ? $screen->pictureField($other) : 0;

            if ($field > 0) {
                $list[$other] = ['record' => $other, 'label' => sanitize_text_field((string) ($one['label'] ?? '')), 'checked' => ! empty($one['checked']), 'field' => $field];
            }
        }

        return array_values($list);
    }

    /**
     * The ticked related records (`also[]` in the request) take the pictures too — only those {@see also()} names for `$record`.
     *
     * @param list<int> $media
     */
    private function hangAlso(int $record, array $media, bool $first): void
    {
        $asked = array_map('absint', (array) wp_unslash($_POST['also'] ?? []));

        if ($asked === [] || $media === []) {
            return;
        }

        $door = new ModelDoor();

        foreach ($this->also($record) as $one) {
            if (! in_array($one['record'], $asked, true)) {
                continue;
            }

            $node = $door->nodesOf([$one['record']])[$one['record']] ?? 0;
            $kind = $node > 0 ? ($door->fields($node)[$one['field']]['multiplicity'] ?? '') : '';

            foreach ($first ? array_reverse($media) : $media as $id) {
                self::hang($one['record'], $one['field'], $id, $first, $kind);
            }
        }
    }

    /**
     * After the media library on the PC: the chosen pictures go to the ticked related records as well (the record itself gets
     * them through its form, as before).
     */
    public function hangMore(): void
    {
        if (! current_user_can('upload_files') || ! current_user_can(Rights::WRITE_DATA)) {
            wp_send_json_error(['message' => __('Not allowed.', 'taxmod')], 403);
        }

        check_ajax_referer(self::NONCE, self::NONCE_FIELD);

        $record = absint($_POST['record'] ?? 0);
        $media  = array_values(array_filter(array_map('absint', (array) wp_unslash($_POST['media'] ?? [])),
            static fn (int $id): bool => $id > 0 && get_post_type($id) === 'attachment'));

        try {
            $this->hangAlso($record, $media, ! empty($_POST['first']));
        } catch (\Throwable $e) {
            wp_send_json_error(['message' => $e->getMessage()], 500);
        }

        wp_send_json_success(['media' => $media]);
    }

    /**
     * `media:<id>` into the record's picture field: a list keeps what it holds and takes the new picture last, or first when it is
     * the title picture (D-1205); a single field takes it in place of what it held. One write, one act.
     */
    public static function hang(int $record, int $field, int $media, bool $first, string $multiplicity): void
    {
        $door  = new ModelDoor();
        $value = 'media:' . $media;

        if (! str_ends_with($multiplicity, '*') && ! str_ends_with($multiplicity, 'n')) {
            $door->write([['op' => 'set_values', 'record' => (string) $record, 'values' => [(string) $field => $value]]]);

            return;
        }

        $held = array_values(array_filter($door->valuesOf([$record])[$record][$field] ?? [], static fn (string $one): bool => $one !== '' && $one !== $value));
        $list = $first ? [$value, ...$held] : [...$held, $value];

        $door->write([['op' => 'set_values', 'record' => (string) $record, 'values' => [(string) $field => ['values' => $list]]]]);
    }

    /**
     * The phone page (Stefan 2026-12-28: «Foto mit dem Handy schießen, den Barcode anscannen und direkt die Bilder anhängen»): the
     * same mask, big buttons for camera and gallery, one picture after the other. The way back leads to the record.
     */
    public function page(): string
    {
        $record = absint($_GET[NodesScreen::openRecordArgument()] ?? 0);
        $screen = ($this->screen)();
        $name   = $record > 0 ? $screen->recordName($record) : '';
        $field  = $record > 0 ? $screen->pictureField($record) : 0;

        if ($name === '' || $field <= 0) {
            return Screen::record(self::PAGE, [
                'kind'    => __('Add pictures', 'taxmod'),
                'name'    => '',
                'back'    => '',
                // G30: the head of the record that was named, if it is one; none for a number that names nothing.
                'head'    => ['record' => $record, 'code' => false],
                // On the page itself, not as the title's «?» (where a phone shows nothing).
                'details' => '<p class="description">' . esc_html__('This record has no picture list.', 'taxmod') . '</p>',
            ], Plugin::VERSION, __('Pictures', 'taxmod'));
        }

        // Earth 29.12.: whoever may write data but not upload files saw the form and got «Not allowed.» only after the photo.
        if (! current_user_can('upload_files')) {
            return Screen::record(self::PAGE, [
                'kind'      => $name,
                'name'      => '',
                'back'      => $screen->recordPage($record),
                'backLabel' => __('Back to the record', 'taxmod'),
                'head'      => ['record' => $record, 'code' => false],
                'details'   => '<p class="description">' . esc_html__('You may not upload files. An administrator can give you the right to upload files.', 'taxmod') . '</p>',
            ], Plugin::VERSION, __('Pictures', 'taxmod'));
        }

        $mask = Html::tag('div', [
            'class'                      => 'taxmod-picture-mask taxmod-picture-phone',
            'data-taxmod-picture-record' => (string) $record,
            'data-taxmod-picture-field'  => (string) $field,
            'data-taxmod-picture-name'   => $name,
            'data-taxmod-picture-own'    => (string) wp_json_encode(self::own() + ['also' => $this->also($record)]),
            // Stefan 29.12. «wenn schon Bilder da sind, sollen die unten auch angezeigt werden».
            'data-taxmod-picture-list'   => (string) wp_json_encode(self::pictures($record, $field)),
        ]) . '</div>';

        return Screen::record(self::PAGE, [
            // The masthead reads «Bilder › <record>»: the page hangs in the modeller's menu, so without its own module name it said
            // «Taxonomy Modeller», and on a phone the record fell away behind «…» (Prüftor 29.12.).
            'kind'      => $name,
            'name'      => '',
            'back'      => $screen->recordPage($record),
            'backLabel' => __('Back to the record', 'taxmod'),
            // G30 (design night check 2026-12-29): the record's head as on every record page — which thing the photos go to,
            // with the pictures it already has; without the QR code, which would only lead back here.
            'head'      => ['record' => $record, 'code' => false],
            // The masthead shortens a long name to «…» on a phone; the name stands whole above the mask.
            'details'   => Screen::title($name, 'taxmod-picture-phone-name') . $mask,
        ], Plugin::VERSION, __('Pictures', 'taxmod'));
    }
}
