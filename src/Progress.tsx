import { useMutation } from '@tanstack/react-query';
import { Button, Card, ProgressBar, Spinner, cn } from '@pterodactyl/sdk';
import { api, type Change } from './api';
import { about, useWords } from './words';

export function Progress({ change, server, canChange, onChange }: { change: Change; server: string; canChange: boolean; onChange: () => void }) {
    const { t, problem } = useWords();
    const cancel = useMutation({ mutationFn: () => api.cancel(server), onSettled: onChange });
    const place = change.steps.indexOf(change.step);
    const cancelling = change.cancelling || cancel.isPending;
    const title = cancelling ? t('progress.cancelling') : about(t, change.kind === 'back' ? 'progress.back' : 'progress.change', change.to);

    return (
        <Card className='versions-progress' title={title}>
            <ProgressBar tone='accent' value={change.percent} label={title} />
            <ol className='versions-steps versions:mt-4 versions:space-y-2'>
                {change.steps.map((step, index) => (
                    <li key={step} aria-current={index === place ? 'step' : undefined} className={cn('versions:flex versions:items-center versions:gap-3', index > place && 'versions:text-muted-foreground')}>
                        <span aria-hidden className={cn('versions-dot versions:size-2 versions:shrink-0 versions:rounded-full', index < place ? 'versions-dot-done' : index === place ? 'versions-dot-now' : 'versions-dot-later')} />
                        <span className={cn(index === place && 'versions:font-medium')}>{t(`steps.${step}`)}</span>
                    </li>
                ))}
            </ol>
            <div className='versions:mt-5 versions:flex versions:flex-wrap versions:items-center versions:justify-between versions:gap-3'>
                <p role='status' className='versions:flex versions:min-h-10 versions:items-center versions:gap-2 versions:text-sm versions:text-muted-foreground'>
                    {cancelling && <Spinner size='small' />}
                    {cancelling ? t('progress.cancelling_text') : t('progress.leave', { user: change.by })}
                </p>
                {canChange && change.cancel && !cancelling && (
                    <Button className='versions-cancel versions:min-h-10' isSecondary color='grey' onClick={() => cancel.mutate()}>
                        {t('progress.cancel')}
                    </Button>
                )}
            </div>
            {cancel.error && <p role='alert'>{problem(cancel.error)}</p>}
        </Card>
    );
}
