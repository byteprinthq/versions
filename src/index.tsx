import './styles.css';
import { definePterodactylExtension } from '@pterodactyl/sdk';
import { EggSoftware } from './EggSoftware';
import { useOpen } from './plans';

export default definePterodactylExtension({
    setup({ screens, forms }) {
        screens.register('main', () => import('./Page'), {
            // Only where Java starts something. Other games do not see the entry.
            // And only where Plans leaves it open. The hook first: it is not to be skipped.
            visible: function useHere({ server }) {
                const open = useOpen('versions', server);
                return open && /(^|[\s/])java\s/.test(server?.attributes.invocation ?? '');
            },
        });
        forms.extend('admin.egg', EggSoftware);
    },
});
