<?php declare(strict_types=1);

/**
 * The checks compare the source texts, which are English since F20 (i18n, 16.12.2026). The admin of a test system often reads
 * German (user locale de_DE), and then every such comparison failed although the screen was right. A check that requires this
 * file draws in English, whatever the user's locale; the translation itself is guarded by translation-check.
 */
foreach (['pre_determine_locale', 'determine_locale', 'locale'] as $hook) {
    add_filter($hook, static fn (): string => 'en_US', 9999);
}

if (function_exists('switch_to_locale')) {
    switch_to_locale('en_US');
}
