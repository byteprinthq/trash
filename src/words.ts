import { http, useExtensionTranslation } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { fill, short, type Texts } from './texts';

const NAME = 'ext-trash::ui';

const load = async (language: string): Promise<Texts> => {
    try {
        const { data } = await http.get<Record<string, Record<string, Texts>>>('/locales/locale.json', { params: { locale: language, namespace: NAME } });
        return data[language]?.[NAME] ?? {};
    } catch {
        return {};
    }
};

/**
 * The words of resources/lang/<language>/ui.php. Text for people never stands in the code.
 *
 * With any language but English the panel asks for two languages in one request ("de+en"), and its own route refuses that.
 * Nothing is loaded then and people would read the names of the words. In that case they are asked for one language at a time.
 */
export function useWords() {
    const { t, locale, ready } = useExtensionTranslation('ui');
    const missing = t('title') === 'title';
    const language = short(locale);
    const { data } = useQuery({
        queryKey: ['ext', 'trash', 'words', language],
        queryFn: async () => {
            const all = { ...(await load('en')), ...(language === 'en' ? {} : await load(language)) };
            if (!all.title) throw new Error('No words');
            return all;
        },
        // Not before the panel has tried: until then nothing is said rather than the names of the words.
        enabled: ready && missing,
        // Until they are here the page waits. It never shows the names of the words.
        retry: true,
        retryDelay: 2500,
        staleTime: Infinity,
        gcTime: Infinity,
    });
    return { locale, silent: missing && !data, t: missing ? (key: string, values?: Record<string, string | number>) => fill(data, key, values, locale) : t };
}
