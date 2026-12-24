import { http, httpErrorToHuman, useExtensionTranslation } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';

type Texts = { [key: string]: string | Texts };
export type Say = (key: string, values?: Record<string, string | number>) => string;

async function load(language: string, group: string): Promise<Texts> {
    const { data } = await http.get<Record<string, Record<string, Texts>>>('/locales/locale.json', { params: { locale: language, namespace: group } });
    return data[language]?.[group] ?? {};
}

function find(texts: Texts, key: string): string | undefined {
    const found = key.split('.').reduce<string | Texts | undefined>((from, part) => (typeof from === 'object' ? from[part] : undefined), texts);
    return typeof found === 'string' ? found : undefined;
}

/**
 * One file of resources/lang/<language>. Text for people never stands in the code.
 *
 * For any language but English the panel asks its own route for two at once ("ar+en"), and that route refuses. People would read the
 * names of the words then, so in that case each language is asked for by itself. "probe" is a word that is never the same as its name.
 */
export function useGroup(name: 'ui', probe: string): { t: Say; ready: boolean; locale: string } {
    const { t, locale, ready } = useExtensionTranslation(name);
    const missing = ready && t(probe) === probe;
    const language = locale.slice(0, 2).toLowerCase();
    const group = `ext-proxy::${name}`;
    const { data } = useQuery({
        queryKey: ['proxy', 'words', name, language],
        queryFn: () => Promise.all([load(language, group).catch(() => ({})), load('en', group)]),
        enabled: missing,
        staleTime: Infinity,
        gcTime: Infinity,
    });
    const own: Say = (key, values = {}) => (data ? (find(data[0], key) ?? find(data[1], key) ?? key).replace(/\{\{([\w.-]+)\}\}/g, (all, one: string) => String(values[one] ?? all)) : '');
    return { t: missing ? own : t, ready: ready && (!missing || data !== undefined), locale };
}

export function useWords() {
    const { t, ready, locale } = useGroup('ui', 'title');
    return {
        t,
        ready,
        /** The panel itself does not turn its pages round. */
        dir: /^(ar|fa|he|ur)/.test(locale) ? ('rtl' as const) : undefined,
        /** "3 hours ago", in the language of the reader. */
        ago: (date: string): string => ago(date, locale),
        /** "10 Dec 2026", in the language of the reader. */
        day: (date: string): string => new Intl.DateTimeFormat(locale, { day: 'numeric', month: 'short', year: 'numeric' }).format(new Date(date)),
        /** What went wrong, in the language of the person. */
        problem: (error: unknown): string => {
            const refused = refusalOf(error);
            return refused ? t(`why.${refused.reason}`, refused.names) : httpErrorToHuman(error);
        },
    };
}

export function refusalOf(error: unknown): { reason: string; names: Record<string, string | number> } | null {
    const data = (error as { response?: { data?: { reason?: unknown; names?: Record<string, string | number> } } } | null)?.response?.data;
    return typeof data?.reason === 'string' ? { reason: data.reason, names: data.names ?? {} } : null;
}

const steps: [Intl.RelativeTimeFormatUnit, number][] = [
    ['year', 31_536_000],
    ['month', 2_592_000],
    ['day', 86_400],
    ['hour', 3600],
    ['minute', 60],
];

function ago(date: string, locale: string): string {
    const seconds = (new Date(date).getTime() - Date.now()) / 1000;
    const [unit, size] = steps.find(([, size]) => Math.abs(seconds) >= size) ?? ['second', 0];
    return new Intl.RelativeTimeFormat(locale, { numeric: 'auto' }).format(size ? Math.trunc(seconds / size) : 0, unit);
}
