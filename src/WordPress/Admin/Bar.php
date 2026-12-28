<?php declare(strict_types=1);

namespace Taxmod\WordPress\Admin;

use Taxmod\WordPress\Rights;

/**
 * The one bar of a Taxmod page (D-1665): the buttons of a page or a record — ← back, 💾 save first, the acts, forward → (D-1308,
 * D-1376) — and the one row over a list — bulk choice, filters, fold icons, search on the right, count last (D-1462, D-1500).
 * Replaces `ListPage::toolbar/listBar/bulkBar`, which now call it.
 *
 * @see docs/gestaltung-und-architektur.md
 * @see docs/pakete/rechte/storno-massen.md
 */
final class Bar
{
    /** The fields the bulk form carries for {@see self::refuseWithoutRight()}: marker, the seeing actions, their signature. */
    private const MARK = 'taxmod_bulk_form';
    private const SEEING = 'taxmod_bulk_seeing';
    private const SIGNED = 'taxmod_bulk_signed';

    /** D-1693 (3): the preview names at most this many rows, the rest only counted. */
    private const PREVIEW_ROWS = 20;

    /**
     * D-1308: the one bar of buttons above a form or a page — left-aligned, grouped by what the buttons do, a divider between
     * the groups. ⚠️ *His word, 2026-11-11: «im Grunde ist das auf jeder Seite, dass man die Buttons oben wie so eine Toolbar
     * arrangiert. Und nicht mehr unten … ganz lieber oben links», «Jede neue Funktion reiht sich dann praktisch in diese Toolbar
     * ein».* Saving comes first, with the diskette (`Control::saving`).
     *
     * @param list<string|list<string>> $groups escaped HTML; each entry one group (a string or a list of buttons), empty groups fall away
     */
    public static function buttons(array $groups): string
    {
        $parts = [];

        foreach ($groups as $group) {
            $html = is_array($group) ? implode(' ', array_filter($group, static fn (string $one): bool => trim($one) !== '')) : $group;

            if (trim($html) !== '') {
                $parts[] = '<span class="taxmod-toolbar-group">' . $html . '</span>';
            }
        }

        return $parts === [] ? '' : '<div class="taxmod-toolbar" role="toolbar">' . implode('<span class="taxmod-toolbar-sep" aria-hidden="true"></span>', $parts) . '</div>';
    }

    /**
     * Bulk actions on the left, «Expand all» beside them, the count on the right. The form stands alone, because each
     * row's details may hold a form of their own and forms do not nest; each row's checkbox joins it through `form=`.
     *
     * @param array<string, string|array{0: string, 1: string, 2?: string, disabled?: string}> $actions action value => label, or => [label, right]: an action
     *                                                     whose right the person lacks is not drawn (D-1586); the handler asks
     *                                                     {@see ListPage::mayAct()} with the same list, so both read one right;
     *                                                     with `disabled` => why, it is drawn greyed with that reason and refused
     * @param string $filters from {@see ListPage::filters()}, beside the bulk actions
     * @param bool $expandable false for a list whose rows open their own view instead (D-1183): no «Expand all»
     * @param array<string, array{0: string, 1: string, 2?: bool, 3?: string}> $asking dialog switch → choice label, the dialog ({@see ListPage::dialogAction()} joining
     *                                                     `$formId`): chosen and run, the dialog opens for the rows ticked; with `true` third
     *                                                     the dialog opens at once and its own form counts its rows (D-1403); with
     *                                                     {@see Rights::VIEW} fourth it only sees (printing) and needs no right to change many (D-1693)
     * @param string $search from {@see ListPage::searchBox()}: the list's search, on the right of the same row (D-1462)
     * @param string $route  the admin-post handler the bar posts to (D-1558): admin-post routes on «action», so the choice then
     *                       travels as «bulk» and the handler's name stands in «action»; empty keeps the choice in «action»
     */
    public static function bulk(string $formId, string $nonceAction, array $actions, string $count, string $filters = '', bool $expandable = true, array $asking = [], string $search = '', string $pages = '', string $route = ''): string
    {
        // His word 2026-11-06: «-- , drucken ... und was wir noch für aktionen haben in das selekt und dann bulk ation asuführen
        // button (nimmt nur selektierte einträge» — every action of the list stands in the one choice (D-1202).
        $options = '<option value="">' . esc_html__('Bulk actions') . '</option>';
        $dialogs = '';
        $seeing  = [];

        foreach ($actions as $value => $label) {
            if (! ListPage::mayAct($actions, (string) $value, true)) {
                continue;
            }

            // Stefan 19.12. «was gerade nicht umkehrbar ist, erscheint grau, mit dem Hinweis»: a blocked action stays in the
            // choice, greyed, its reason beside the label and as its tooltip; it cannot be chosen, and the handler refuses it.
            $blocked = self::blocked($label);

            if ($blocked !== '') {
                $options .= '<option value="" disabled title="' . esc_attr($blocked) . '">' . esc_html((is_array($label) ? $label[0] : $label) . ' – ' . $blocked) . '</option>';

                continue;
            }

            if (self::onlySees($label)) {
                $seeing[] = (string) $value;
            }

            // D-1693 (3): «what happens», the module's sentence beside the action, shown in the preview.
            $what     = is_array($label) ? (string) ($label[2] ?? '') : '';
            $options .= '<option value="' . esc_attr((string) $value) . '"' . ($what === '' ? '' : ' data-taxmod-what="' . esc_attr($what) . '"') . '>' . esc_html(is_array($label) ? $label[0] : $label) . '</option>';
        }

        foreach ($asking as $switch => $ask) {
            // D-1693 (2): a dialog of the bar changes records — without the right to change many it is not drawn, unless it
            // names «see» fourth (printing); then its choice joins the seeing actions the server lets through.
            $sees = ($ask[3] ?? '') === Rights::VIEW;

            if (! $sees && ! current_user_can(Rights::BULK)) {
                continue;
            }

            if ($sees) {
                $seeing[] = 'ask:' . $switch;
            }

            [$label, $dialog] = $ask;
            // D-1403: a dialog that submits another form (a receipt form with its own ticks) opens without the bar's count.
            $options .= '<option value="ask:' . esc_attr($switch) . '" data-taxmod-ask="' . esc_attr($switch) . '"' . (($ask[2] ?? false) ? ' data-taxmod-own="1"' : '') . '>' . esc_html($label) . '</option>';
            $dialogs .= $dialog;
        }

        // Stefan 28.12.2026 (Logistik › Kontakte, «Mehrfachaktion angezeigt obwohl es keine gibt»): a list with no action for ticked
        // rows draws no choice and no «Apply». The form itself stays, empty and unseen, for row buttons that name it (`form=`);
        // Earth 28.12.: marked `taxmod-no-bulk`, so list-head.js takes away the tick column unless another control names the form.
        $none = $options === '<option value="">' . esc_html__('Bulk actions') . '</option>' && $dialogs === '';

        // WordPress's own words, untranslated here, so the bar reads like every other admin list (D-1433 G).
        // D-1462: one row — bulk actions, the page's filters, «Filter row», «Columns», expand and collapse as icons, the search on
        // the right, the count last. Architecture gate 18.11.: «Gefordert sind eine Zeile und das Suchfeld rechts darin.»
        return self::barRow('<form method="post" id="' . esc_attr($formId) . '" action="' . esc_url(admin_url('admin-post.php')) . '" class="alignleft actions bulkactions' . ($none ? ' taxmod-no-bulk" hidden' : '"') . ' onsubmit="' . esc_attr(self::confirmBulk($formId)) . '">'
            . wp_nonce_field($nonceAction, '_wpnonce', true, false)
            . ($none ? '' : '<label class="screen-reader-text" for="' . esc_attr($formId) . '-action">' . esc_html__('Select bulk action') . '</label>'
                . '<select name="' . ($route === '' ? 'action' : 'bulk') . '" id="' . esc_attr($formId) . '-action">' . $options . '</select> ')
            . ($route === '' ? '' : '<input type="hidden" name="action" value="' . esc_attr($route) . '">')
            . self::marks($seeing)
            . ($none ? '' : get_submit_button(__('Apply'), 'action', '', false)) . '</form>'
            . ($dialogs === '' ? '' : '<div class="taxmod-bulk-asks">' . $dialogs . '</div>'), $count, $filters, $expandable, $search, $pages);
    }

    /**
     * Whether an action of a bulk bar only sees — its right is «see» (printing belongs there, D-1585). Everything else changes
     * records and is a mass change (D-1693 (2)), an action without a right of its own too.
     *
     * @param string|array{0: string, 1: string, 2?: string} $action
     */
    /**
     * Stefan 19.12.: why an action of the bar cannot go now — its `disabled` key, the step back it needs; '' when it can.
     *
     * @param string|array<int|string, string> $action
     */
    public static function blocked(string|array $action): string
    {
        return is_array($action) ? trim((string) ($action['disabled'] ?? '')) : '';
    }

    public static function onlySees(string|array $action): bool
    {
        return is_array($action) && ($action[1] ?? '') === Rights::VIEW;
    }

    /**
     * `admin_init`: a bulk form sent by a person without {@see Rights::BULK} runs only an action the bar offered as seeing — the
     * list it was drawn with travels signed for this person, so it cannot be widened (D-1693 (2)). A form button that sends no
     * choice is a row's own button and passes; every module's bulk handler is covered without a line of its own.
     */
    public static function refuseWithoutRight(): void
    {
        if (! isset($_POST[self::MARK]) || current_user_can(Rights::BULK)) {
            return;
        }

        // The choice travels as «bulk» when the bar posts to a route (D-1558) — or a module renamed the select to it.
        $field  = isset($_POST['bulk']) ? 'bulk' : 'action';
        $chosen = sanitize_text_field(wp_unslash((string) ($_POST[$field] ?? '')));
        $seeing = sanitize_text_field(wp_unslash((string) ($_POST[self::SEEING] ?? '')));
        $signed = sanitize_text_field(wp_unslash((string) ($_POST[self::SIGNED] ?? '')));

        if ($field === 'bulk' && $chosen === '') {
            return;
        }

        if (wp_verify_nonce($signed, self::MARK . '|' . $seeing) === false || ! in_array($chosen, explode(',', $seeing), true)) {
            wp_die(esc_html__('You may not change many records at once.', 'taxmod'), '', ['response' => 403, 'back_link' => true]);
        }
    }

    /** @param list<string> $seeing */
    private static function marks(array $seeing): string
    {
        $list = implode(',', $seeing);

        return '<input type="hidden" name="' . self::MARK . '" value="1">'
            . '<input type="hidden" name="' . self::SEEING . '" value="' . esc_attr($list) . '">'
            . '<input type="hidden" name="' . self::SIGNED . '" value="' . esc_attr(wp_create_nonce(self::MARK . '|' . $list)) . '">';
    }

    /**
     * D-1500: the bar of a list that has nothing to do with ticked rows — the same one row as {@see self::bulk()} (the page's
     * filters, the head's icons, the search on the right, the count last), only without the choice of actions. Every
     * {@see Table::list()} stands under one of the two, so no list draws a second kind of head (list-head.js builds its own row
     * only where neither stands).
     *
     * @param string $filters from {@see ListPage::filters()}
     * @param string $search  from {@see ListPage::searchBox()}
     * @param string $buttons the page's own buttons («Neuer Arbeitsplatz»), first in the same row — D-1526: one row, never a
     *                        toolbar above the bar; a list whose count stands in {@see ListPage::listHead()} passes `$count` ''
     */
    public static function list(string $count, string $filters = '', string $search = '', bool $expandable = false, string $buttons = '', string $pages = ''): string
    {
        return self::barRow($buttons === '' ? '' : '<div class="alignleft actions taxmod-list-buttons">' . $buttons . '</div>', $count, $filters, $expandable, $search, $pages);
    }

    /** The one row of {@see self::bulk()} and {@see self::list()}: `$start` first, then filters, fold icons, search, count. */
    private static function barRow(string $start, string $count, string $filters, bool $expandable, string $search, string $pages = ''): string
    {
        return '<div class="tablenav top taxmod-list-bar">' . $start
            . $filters
            . (! $expandable ? '' : '<div class="alignleft actions taxmod-list-fold">'
            . \Taxmod\WordPress\Draw\IconMarkup::lifted('<button type="button" class="button" onclick="' . esc_attr(self::toggleAll(false)) . '">' . ListPage::icon('arrow-down-alt2', __('Expand all', 'taxmod')) . '</button>') . ' '
            . \Taxmod\WordPress\Draw\IconMarkup::lifted('<button type="button" class="button" onclick="' . esc_attr(self::toggleAll(true)) . '">' . ListPage::icon('arrow-up-alt2', __('Collapse all', 'taxmod')) . '</button>') . '</div>')
            . $search
            . ($count === '' && $pages === '' ? '' : '<div class="tablenav-pages taxmod-list-pages' . ($pages === '' || ! str_contains($pages, 'pagination-links') ? ' one-page' : '') . '">'
            . ($count === '' ? '' : '<span class="displaying-num">' . esc_html($count) . '</span>') . ($pages === '' ? '' : ' ' . $pages) . '</div>') . '<br class="clear"></div>';
    }

    /**
     * Asks before a bulk action, naming how many entries it reaches: a row that stands for several («;» between them)
     * counts each. ⚠️ *His report of 2026-10-25: «Diese Sammelaktion hat nicht nur die selektierten Einträge genommen,
     * sondern alle» — the page now says the number before anything happens.* D-1693 (3): and shows the preview — the
     * module's sentence «what happens» and the rows reached, from one row on.
     */
    private static function confirmBulk(string $formId): string
    {
        $message = (string) wp_json_encode(__('Apply «%1$s» to %2$d entries?', 'taxmod'));
        $none = (string) wp_json_encode(__('Nothing selected.', 'taxmod'));
        $more = (string) wp_json_encode(__('… and %d more', 'taxmod'));

        // A dialog's own confirm button has a name and has already asked; only the bar's button asks here.
        return "if(this.dataset.taxmodOk||(event.submitter&&event.submitter.name)){delete this.dataset.taxmodOk;return true}var f=this,n=0;document.querySelectorAll('input[name=\"selected[]\"][form=\"" . esc_js($formId) . "\"]:checked').forEach(function(c){n+=c.value.split(';').length});"
            . "var s=this.querySelector('select');if(!s.value){return false}"
            // A dialog that only fills the ticked rows of a form ({@see ListPage::fillAction()}) counts those rows itself.
            . "var o=s.options[s.selectedIndex];if(o.dataset.taxmodAsk&&(o.dataset.taxmodOwn||document.querySelector('[data-taxmod-fill][for=\"'+o.dataset.taxmodAsk+'\"]'))){var w=document.getElementById(o.dataset.taxmodAsk);w.checked=true;w.dispatchEvent(new Event('change',{bubbles:true}));return false}"
            . 'if(n===0){window.taxmodMessage?taxmodMessage(' . $none . ",'bad'):alert(" . $none . ');return false}'
            . "if(o.dataset.taxmodAsk){var w=document.getElementById(o.dataset.taxmodAsk);w.checked=true;w.dispatchEvent(new Event('change',{bubbles:true}));return false}"
            . "var r=window.taxmodBulkRows?taxmodBulkRows('" . esc_js($formId) . "'," . self::PREVIEW_ROWS . "):{rows:[],rest:0};"
            . 'taxmodConfirm(' . $message . ".replace('%1\$s',s.options[s.selectedIndex].text).replace('%2\$d',n),function(){f.dataset.taxmodOk=1;f.requestSubmit()},"
            . "{what:o.dataset.taxmodWhat||'',rows:r.rows,more:r.rest>0?" . $more . ".replace('%d',r.rest):''});return false";
    }

    private static function toggleAll(bool $hidden): string
    {
        return "this.closest('.wrap').querySelectorAll('.taxmod-list-toggle').forEach(function(b){taxmodListShow(b," . ($hidden ? 'false' : 'true') . ')})';
    }
}
