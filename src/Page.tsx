import { useState } from 'react';
import { keepPreviousData, useQuery, useQueryClient } from '@tanstack/react-query';
import { Button, Card, PageHeading, PanelLink, ServerContentBlock, Spinner, cn, useCurrentServerRequired } from '@pterodactyl/sdk';
import { api, type Change, type PageData, type Wish } from './api';
import { Choose } from './Choose';
import { History } from './History';
import { Kept } from './Kept';
import { Progress } from './Progress';
import { Summary } from './Summary';
import { about, first, named, useWords } from './words';

export default function Page() {
    const { t, silent, dir, problem } = useWords();
    const server = useCurrentServerRequired().attributes;
    const client = useQueryClient();
    const [wish, setWish] = useState<Wish | 'back' | null>(null);
    const page = useQuery({
        queryKey: ['versions', server.uuid, 'page'],
        queryFn: () => api.page(server.uuid),
        // While a server installs, the panel answers with an error; the last picture stays until it is back.
        placeholderData: keepPreviousData,
        refetchInterval: (query) => (query.state.data?.running ? 1500 : false),
    });
    const { data } = page;
    const running = data?.running ?? null;
    const last = data?.history[0];
    const now = useQuery({
        queryKey: ['versions', server.uuid, 'now', last?.id ?? 0],
        queryFn: () => api.now(server.uuid),
        enabled: !!data && !running,
        // The queue reads the jar; until then the page asks again.
        refetchInterval: (query) => (query.state.data?.state === 'reading' ? 1500 : false),
        placeholderData: keepPreviousData,
    });
    const refresh = () => client.invalidateQueries({ queryKey: ['versions', server.uuid, 'page'] });

    if (silent) return <ServerContentBlock title=''><Spinner size='large' centered /></ServerContentBlock>;

    return (
        <ServerContentBlock title={t('title')}>
            <div dir={dir} className='versions-root'>
                <PageHeading title={t('title')} description={t('about')} />
                {!data ? (
                    page.error ? (
                        <Trouble text={problem(page.error)} again={() => void page.refetch()} />
                    ) : (
                        <Spinner size='large' centered />
                    )
                ) : (
                    <div className='versions-page versions:flex versions:flex-col versions:gap-6'>
                        {running ? <Progress change={running} server={server.uuid} canChange={data.can_change} onChange={() => void refresh()} /> : last && <Outcome key={last.id} change={last} id={server.identifier} />}
                        {!running && (
                            <Card className='versions-now'>
                                <div className='versions:flex versions:flex-wrap versions:items-center versions:justify-between versions:gap-x-6 versions:gap-y-4'>
                                    <div className='versions:min-w-0' aria-live='polite'>
                                        <p className='versions-label versions:text-sm versions:text-muted-foreground'>{t('now.title')}</p>
                                        {now.isPending || now.data?.state === 'reading' ? (
                                            <p className='versions:mt-1 versions:flex versions:items-center versions:gap-2'>
                                                <Spinner size='small' /> {t('now.reading')}
                                            </p>
                                        ) : now.error ? (
                                            <p className='versions:mt-1'>
                                                {problem(now.error)}{' '}
                                                <button type='button' className='versions-link' onClick={() => void now.refetch()}>
                                                    {t('again')}
                                                </button>
                                            </p>
                                        ) : (
                                            <>
                                                <p className='versions-now-name versions:mt-0.5 versions:text-2xl versions:font-semibold versions:break-words'>
                                                    {now.data.state === 'known' ? named(t, now.data) : t(`now.${now.data.state}`)}
                                                </p>
                                                {now.data.state === 'none' && data.can_change && data.fits && data.software.length > 0 && (
                                                    <p className='versions-next versions:flex versions:flex-wrap versions:items-center versions:gap-x-3'>
                                                        {t('now.none_next')}{' '}
                                                        <a
                                                            className='versions-link'
                                                            href='#versions-software'
                                                            onClick={(event) => {
                                                                event.preventDefault();
                                                                const choice = document.querySelector<HTMLElement>('#versions-software input:checked');
                                                                choice?.focus({ preventScroll: true });
                                                                document.getElementById('versions-software')?.scrollIntoView({ block: 'center' });
                                                            }}
                                                        >
                                                            {t('now.none_link')}
                                                        </a>
                                                    </p>
                                                )}
                                                <p className='versions:mt-1 versions:flex versions:flex-wrap versions:gap-x-4 versions:text-sm versions:text-muted-foreground versions:tabular-nums'>
                                                    {now.data.build && now.data.build !== now.data.version && <span>{t('now.build', { build: now.data.build })}</span>}
                                                    {now.data.java && <span>{t('now.java', { java: now.data.java })}</span>}
                                                    {now.data.jar && <span dir='ltr'>{now.data.jar}</span>}
                                                </p>
                                            </>
                                        )}
                                    </div>
                                    {data.back && data.can_change && (
                                        <Button className='versions-back versions:min-h-10' isSecondary onClick={() => setWish('back')}>
                                            {about(t, 'back.button', data.back)}
                                        </Button>
                                    )}
                                </div>
                            </Card>
                        )}
                        {!running && <Body data={data} server={server.uuid} current={now.data?.software ?? null} onWish={setWish} />}
                        {data.history.length > 0 && <History all={data.history} />}
                        {!running && data.history.length > 0 && <Kept server={server.uuid} last={last?.id ?? 0} />}
                    </div>
                )}
            </div>
            {data && wish && (
                <Summary
                    wish={wish}
                    server={server.uuid}
                    backup={data.backup}
                    onClose={() => setWish(null)}
                    onStarted={() => {
                        setWish(null);
                        void refresh();
                    }}
                />
            )}
        </ServerContentBlock>
    );
}

function Body({ data, server, current, onWish }: { data: PageData; server: string; current: string | null; onWish: (wish: Wish) => void }) {
    const { t } = useWords();
    if (data.software.length === 0 && data.barred.length === 0) return <Card className='versions-none'>{t('choose.nothing')}</Card>;
    if (data.software.length === 0) return <Choose data={data} server={server} current={current} onWish={onWish} />;
    if (!data.fits && !data.software.some((one) => one.reachable)) return <Card className='versions-none'>{t('choose.no_jar')}</Card>;
    if (!data.can_change) return <p className='versions-only-look'>{t('choose.only_look')}</p>;
    return <Choose data={data} server={server} current={current} onWish={onWish} />;
}

/** How the last change ended, as long as somebody may be waiting for it. */
function Outcome({ change, id }: { change: Change; id: string }) {
    const { t } = useWords();
    const [seen, setSeen] = useState(() => sessionStorage.getItem('versions-seen') === String(change.id));
    const fresh = change.finished !== null && Date.now() - new Date(change.finished).getTime() < (change.status === 'done' && !change.note ? 600_000 : 86_400_000);
    if (seen || !fresh || change.status === 'cancelled') return null;
    const good = change.status === 'done';
    const tone = !good || change.note === 'crashed' ? 'failed' : change.note ? 'now' : 'done';
    const name = named(t, change.to);
    return (
        <Card className='versions-outcome'>
            <div role='status' className='versions:flex versions:flex-wrap versions:items-center versions:justify-between versions:gap-x-6 versions:gap-y-3'>
                <div className='versions:min-w-0 versions:flex-1 versions:basis-64'>
                    <p className='versions:flex versions:items-baseline versions:gap-3 versions:font-medium'>
                        <span aria-hidden className={cn('versions-dot versions:size-2 versions:shrink-0 versions:rounded-full', `versions-dot-${tone}`)} />
                        {good ? first(t(`done.${change.note ?? 'good'}`, { name })) : about(t, change.note === 'stuck' ? 'failed.title_stuck' : 'failed.title', change.to)}
                    </p>
                    {!good && <p className='versions:mt-1 versions:ps-5'>{t(`failed.${change.note ?? 'other'}`, { folder: `.versions/${change.id}/old` })}</p>}
                    {good && change.kind === 'back' && change.note === null && change.backup === false && !change.world && <p className='versions:mt-1 versions:ps-5'>{t('done.worlds')}</p>}
                    {good && change.world && <p className='versions:mt-1 versions:ps-5'>{t(`done.world_${change.world.action}`, { folder: change.world.folder })}</p>}
                </div>
                <div className='versions:flex versions:gap-4'>
                    {(change.note === 'eula' || change.note === 'crashed' || change.note === 'slow') && (
                        <PanelLink className='versions-link' destination={{ to: '/server/$id', params: { id } }}>
                            {t('done.console')}
                        </PanelLink>
                    )}
                    <button
                        type='button'
                        className='versions-link'
                        onClick={() => {
                            sessionStorage.setItem('versions-seen', String(change.id));
                            setSeen(true);
                        }}
                    >
                        {t('hide')}
                    </button>
                </div>
            </div>
        </Card>
    );
}

export function Trouble({ text, again }: { text: string; again: () => void }) {
    const { t } = useWords();
    return (
        <div role='alert' className='versions-problem versions:flex versions:flex-wrap versions:items-center versions:justify-between versions:gap-4'>
            <p className='versions:min-w-0 versions:flex-1'>{text}</p>
            <Button className='versions:min-h-10' isSecondary onClick={again}>
                {t('again')}
            </Button>
        </div>
    );
}
