import { useMutation, useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import { Button, Card, Dialog, bytesToString } from '@pterodactyl/sdk';
import { api, type KeptWorld } from './api';
import { mark } from './mark';
import { useWords } from './words';

/** Worlds that changes have put aside, how much of the disk they take, and a way to delete them. Not there when there are none. */
export function Kept({ server, last }: { server: string; last: number }) {
    const { t } = useWords();
    const [asked, setAsked] = useState<KeptWorld | null>(null);
    const { data, refetch } = useQuery({ queryKey: ['versions', server, 'kept', last], queryFn: () => api.kept(server), retry: false });
    if (!data || data.kept.length === 0) return null;
    const total = data.kept.reduce((sum, one) => sum + (one.size ?? 0), 0);
    return (
        <Card className='versions-kept' title={t('kept.title')}>
            <p className='versions:text-sm versions:text-muted-foreground'>
                {t('kept.text')} {t(data.kept.some((one) => one.size === null) ? 'kept.total_least' : 'kept.total', { size: bytesToString(total) })}
            </p>
            <ul className='versions:mt-2 versions:divide-y versions:divide-border'>
                {data.kept.map((one) => (
                    <li key={one.name} className='versions:flex versions:flex-wrap versions:items-center versions:justify-between versions:gap-x-4 versions:gap-y-1 versions:py-2.5'>
                        <div className='versions:min-w-0'>
                            <p className='versions:break-all'>
                                <bdi>{one.name}</bdi>
                            </p>
                            <p className='versions:flex versions:flex-wrap versions:gap-x-3 versions:text-sm versions:text-muted-foreground'>
                                <span>{one.size === null ? t('kept.unknown') : bytesToString(one.size)}</span>
                                <span>{t(`kept.${one.why}`)}</span>
                            </p>
                        </div>
                        {data.may && (
                            <button type='button' className='versions-link' aria-label={`${t('kept.delete')} ${one.name}`} onClick={() => setAsked(one)}>
                                {t('kept.delete')}
                            </button>
                        )}
                    </li>
                ))}
            </ul>
            {asked && (
                <Ask
                    server={server}
                    one={asked}
                    onClose={(gone) => {
                        setAsked(null);
                        if (gone) void refetch();
                    }}
                />
            )}
        </Card>
    );
}

function Ask({ server, one, onClose }: { server: string; one: KeptWorld; onClose: (gone: boolean) => void }) {
    const { t, dir, problem } = useWords();
    const go = useMutation({ mutationFn: () => api.deleteKept(server, one.name), onSuccess: () => onClose(true) });
    return (
        <Dialog open onClose={go.isPending ? () => undefined : () => onClose(false)} title={t('kept.ask', { name: one.name })}>
            <div ref={mark} dir={dir} className='versions-dialog versions:flex versions:flex-col versions:gap-3'>
                <p>{one.size === null ? t('kept.ask_text') : t('kept.ask_size', { size: bytesToString(one.size) })}</p>
                {one.needed && <p className='versions:font-medium'>{t('kept.ask_needed')}</p>}
                {go.error && <p role='alert'>{problem(go.error)}</p>}
            </div>
            <Dialog.Footer>
                <Button isSecondary disabled={go.isPending} onClick={() => onClose(false)}>
                    {t('kept.cancel')}
                </Button>
                <Button isLoading={go.isPending} disabled={go.isPending} onClick={() => go.mutate()}>
                    {t('kept.delete')}
                </Button>
            </Dialog.Footer>
        </Dialog>
    );
}
