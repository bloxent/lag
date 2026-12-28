import './styles.css';
import { definePterodactylExtension, http } from '@pterodactyl/sdk';
import { useSuspenseQuery } from '@tanstack/react-query';
import { answered, hereQuery } from './here';
import { useOpen, useSaid } from './plans';
import { named } from './named';

export default definePterodactylExtension({
    setup({ screens }) {
        screens.register('owner', named(() => import('./Owner')));
        screens.register('main', named(() => import('./Page')), {
            visible: function useVisible({ server }) {
                const open = useOpen('lag', server);
                const uuid = server?.attributes.uuid;
                const said = useSaid<{ fits: boolean }>('lag', uuid);
                // Only the panel knows which eggs the owner chose. Mostly it has said so with the server; if not it is asked, and this entry and page wait.
                const { data } = useSuspenseQuery(
                    hereQuery(open && !said ? uuid : undefined, async () => answered<{ fits: boolean }>((await http.get(`/api/client/servers/${uuid}/extensions/lag/here`)).data))
                );
                return open && (said ?? data).fits;
            },
        });
    },
});
