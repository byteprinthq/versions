import { Label, Select, type FormExtension } from '@pterodactyl/sdk';
import { useWords } from './words';

type Values = { software: string[] | null; target: string[] | null };

const names = { paper: 'Paper', purpur: 'Purpur', folia: 'Folia', vanilla: 'Vanilla', fabric: 'Fabric', quilt: 'Quilt', neoforge: 'NeoForge', forge: 'Forge', mohist: 'Mohist', velocity: 'Velocity', waterfall: 'Waterfall' };
const options = Object.entries(names).map(([value, label]) => ({ value, label }));

/** On the page of an egg: what its servers may choose, and what others may move here for. */
export const EggSoftware: FormExtension<Values, 'admin.egg'> = ({ field }) => {
    const { t, silent } = useWords();
    if (silent) return null;
    return (
        <div className='versions-egg versions:grid versions:gap-5 versions:md:grid-cols-2'>
            {(['software', 'target'] as const).map((key) => {
                const one = field(key);
                return (
                    <div key={key} className='versions:min-w-0'>
                        <Label htmlFor={one.id}>{t(`egg.${key}`)}</Label>
                        <Select id={one.id} multiple value={one.value ?? []} options={options} hasError={!!one.error} aria-describedby={`${one.id}-help`} onChange={(value) => one.setValue(value.map(String))} />
                        <p id={`${one.id}-help`} className={one.error ? 'input-help error' : 'input-help'}>
                            {one.error ?? t(`egg.${key}_help`)}
                        </p>
                    </div>
                );
            })}
        </div>
    );
};
