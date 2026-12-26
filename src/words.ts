import { useExtensionTranslation } from './spoken';

/** The words of resources/lang/<language>/ui.php, from the build. Text for people never stands in the code. */
export function useWords() {
    const { t, locale, ready } = useExtensionTranslation('ui');
    // The panel lays everything out from left to right, so a reader of Arabic gets the direction from us.
    return { locale, silent: !ready, t, dir: /^(ar|fa|he|ur)/.test(locale) ? ('rtl' as const) : undefined };
}
