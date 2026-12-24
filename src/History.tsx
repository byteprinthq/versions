import { useState } from 'react';
import { Card, cn } from '@pterodactyl/sdk';
import type { Change } from './api';
import { about, ago, exactly, named, useWords } from './words';

function line(t: ReturnType<typeof useWords>['t'], one: Change): string {
    const to = named(t, one.to, true);
    if (one.to.name === null || (one.kind === 'back' && one.from.name === null)) return about(t, 'back.button', one.to);
    if (one.kind === 'back') return t('history.back', { from: named(t, one.from), to });
    return one.first ? t('history.first', { to }) : one.from.name === null ? t('history.change_unknown', { to }) : t('history.change', { from: named(t, one.from), to });
}

export function History({ all }: { all: Change[] }) {
    const { t, locale } = useWords();
    const [open, setOpen] = useState(false);
    const shown = open ? all : all.slice(0, 5);
    return (
        <Card className='versions-history' title={t('history.title')}>
            <ul className='versions:divide-y versions:divide-border'>
                {shown.map((one) => (
                    <li key={one.id} className='versions-entry versions:flex versions:flex-wrap versions:items-baseline versions:justify-between versions:gap-x-4 versions:gap-y-0.5 versions:py-2.5'>
                        <div className='versions:min-w-0'>
                            <p className='versions:break-words'>{line(t, one)}</p>
                            <p className='versions:flex versions:items-center versions:gap-2 versions:text-sm versions:text-muted-foreground'>
                                <span aria-hidden className={cn('versions-dot versions:size-2 versions:shrink-0 versions:rounded-full', one.status === 'done' ? 'versions-dot-done' : one.status === 'failed' ? 'versions-dot-failed' : 'versions-dot-later')} />
                                {one.note === 'stuck' ? t('history.stuck', { folder: `.versions/${one.id}/old` }) : t(`history.${one.status}`)}
                            </p>
                        </div>
                        <p className='versions:flex versions:flex-wrap versions:gap-x-3 versions:text-sm versions:text-muted-foreground'>
                            <span className='versions:break-all'>{one.by}</span>
                            <time dateTime={one.at} title={exactly(one.at, locale)}>
                                {ago(one.at, locale)}
                            </time>
                        </p>
                    </li>
                ))}
            </ul>
            {all.length > 5 && (
                <button type='button' className='versions-link versions:mt-2' aria-expanded={open} onClick={() => setOpen(!open)}>
                    {t(open ? 'history.less' : 'history.more')}
                </button>
            )}
        </Card>
    );
}
