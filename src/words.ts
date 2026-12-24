import { http, httpErrorToHuman, useExtensionTranslation } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { stopOf, type Thing } from './api';

type Say = (key: string, values?: Record<string, string | number>) => string;
type Words = { [key: string]: string | Words };

const GROUP = 'ext-versions::ui';

async function load(language: string): Promise<Words> {
    const { data } = await http.get<Record<string, Record<string, Words>>>('/locales/locale.json', { params: { locale: language, namespace: GROUP } });
    return data[language]?.[GROUP] ?? {};
}

function find(words: Words | undefined, key: string): string | undefined {
    const found = key.split('.').reduce<string | Words | undefined>((from, part) => (typeof from === 'object' ? from[part] : undefined), words);
    return typeof found === 'string' ? found : undefined;
}

/** The form of a sentence for a number, "same_few", when the language has one; else the sentence itself. */
const read = (words: Words | undefined, key: string, count: string | number | undefined, language: string) =>
    (typeof count === 'number' ? find(words, `${key}_${new Intl.PluralRules(language).select(count)}`) : undefined) ?? find(words, key);

const fill = (text: string, values: Record<string, string | number>) => text.replace(/\{\{([\w.-]+)\}\}/g, (all, name: string) => String(values[name] ?? all));

/**
 * The words of resources/lang/<language>/ui.php. Text for people never stands in the code.
 *
 * For any language but English the panel asks its own route for two at once ("ar+en"), and that route refuses. Then people
 * would read the names of the words, so in that case each language is asked for by itself.
 */
export function useWords() {
    const { t: panel, locale, ready } = useExtensionTranslation('ui');
    const missing = panel('title') === 'title';
    const language = locale.slice(0, 2).toLowerCase();
    const { data } = useQuery({
        queryKey: ['versions', 'words', language],
        queryFn: () => Promise.all([load(language).catch(() => ({})), load('en')]),
        // Not before the panel has tried: until then nothing is said rather than the names of the words.
        enabled: ready && missing,
        // Until they are here the page waits. It never shows the names of the words.
        retry: true,
        retryDelay: 2500,
        staleTime: Infinity,
        gcTime: Infinity,
    });
    const own: Say = (key, values = {}) => (data ? fill(read(data[0], key, values.count, language) ?? read(data[1], key, values.count, 'en') ?? key, values) : '');
    // The panel itself always reads from left to right, so the page says how its own words run.
    const dir = language === 'ar' ? ('rtl' as const) : undefined;
    const say: Say = missing ? own : panel;
    // Names, versions and folders keep their own direction inside an Arabic sentence.
    const t: Say = dir ? (key, values = {}) => say(key, Object.fromEntries(Object.entries(values).map(([name, value]) => [name, typeof value === 'string' ? `\u2068${value}\u2069` : value]))) : say;
    return { t, silent: missing && !data, locale, dir, problem: (error: unknown) => problem(t, error) };
}

function problem(t: Say, error: unknown): string {
    const stop = stopOf(error);
    if (stop) return t(`stops.${stop}`);
    const status = (error as { response?: { status?: number } } | null)?.response?.status;
    if (status === undefined) return t('trouble.away');
    if (status === 403) return t('trouble.right');
    // What the panel itself says is only worth reading when it is about the request, for example that the server is being installed.
    return (status < 500 && status !== 404 && httpErrorToHuman(error).trim()) || t('trouble.other');
}

/** "Paper 26.3", or "Paper 26.3, build 277" where the build says something of its own. */
export function named(t: Say, thing: Thing, withBuild = false): string {
    const name = [thing.name ?? t('unknown'), thing.version].filter(Boolean).join(' ');
    return withBuild && thing.build && thing.build !== thing.version ? t('with_build', { name, build: thing.build }) : name;
}

/** A sentence about a software; the one nobody knows needs a sentence of its own in most languages. */
export const about = (t: Say, key: string, thing: Thing) => (thing.name === null ? t(`${key}_unknown`) : t(key, { name: named(t, thing) }));

/** For the start of a sentence or a line: "Unknown software". */
export const first = (text: string) => text.replace(/^\u2068?\p{Ll}/u, (letter) => letter.toUpperCase());

const steps: [Intl.RelativeTimeFormatUnit, number][] = [
    ['year', 31_536_000],
    ['month', 2_592_000],
    ['day', 86_400],
    ['hour', 3600],
    ['minute', 60],
];

/** "3 hours ago", in the language of the reader. */
export function ago(date: string, locale: string): string {
    const seconds = (new Date(date).getTime() - Date.now()) / 1000;
    const format = new Intl.RelativeTimeFormat(locale, { numeric: 'auto' });
    const [unit, size] = steps.find(([, size]) => Math.abs(seconds) >= size) ?? ['second', 0];
    return format.format(size ? Math.trunc(seconds / size) : 0, unit);
}

/** "10 Dec 2026": the American order can be read in two ways. */
const dates = (locale: string) => (locale.startsWith('en') ? 'en-GB' : locale);
export const day = (date: string, locale: string) => new Intl.DateTimeFormat(dates(locale), { day: 'numeric', month: 'short', year: 'numeric' }).format(new Date(date));
export const exactly = (date: string, locale: string) => new Intl.DateTimeFormat(dates(locale), { day: 'numeric', month: 'short', year: 'numeric', hour: 'numeric', minute: '2-digit' }).format(new Date(date));
/** "Paper, Purpur", with the comma of the language. */
export const listed = (all: string[], locale: string) => all.join(locale.startsWith('ar') ? '، ' : locale.startsWith('zh') ? '、' : ', ');
