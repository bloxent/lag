import { PageHeading, ServerContentBlock, Spinner, useServerPermission } from '@pterodactyl/sdk';
import { useEffect, type ComponentType } from 'react';
import { useAddress } from './address';
import { Compare } from './Compare';
import Credit from './Credit';
import { Now } from './Now';
import { Settings } from './Settings';
import { Watch } from './Watch';
import { useWords } from './words';

export type Go = (part: string, instead?: boolean) => void;

const parts: Record<string, ComponentType<{ go: Go }>> = { now: Now, settings: Settings, compare: Compare, watch: Watch };

export default function Page() {
    const { t, silent, dir } = useWords();
    const list = useServerPermission('file.read');
    const content = useServerPermission('file.read-content');
    const reads = list && content;
    const settings = useServerPermission('ext.lag.settings');
    const open = ['now', reads && settings && 'settings', 'compare', 'watch'].filter((one) => typeof one === 'string');
    const [chosen, go] = useAddress();
    const part = open.includes(chosen) ? chosen : 'now';
    const Part = parts[part]!;
    // On a phone the tabs scroll sideways.
    useEffect(() => {
        document.getElementById(`lagx-tab-${part}`)?.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    }, [part, silent]);

    // On a slow panel the words take a while. The sign says that something comes.
    if (silent) return <div className='lagx-waiting'><Spinner /></div>;

    return (
        <ServerContentBlock title={t('title')}>
            <div dir={dir} className='lagx-page'>
                <PageHeading title={t('title')} description={t('about')} />
                <div role='tablist' data-game-parts aria-label={t('title')} className='lagx-tabs'>
                    {open.map((one, n) => (
                        <button
                            key={one}
                            type='button'
                            role='tab'
                            id={`lagx-tab-${one}`}
                            aria-selected={part === one}
                            aria-controls='lagx-part'
                            tabIndex={part === one ? 0 : -1}
                            className='lagx-tab'
                            onClick={() => go(one)}
                            onKeyDown={(event) => {
                                const right = getComputedStyle(event.currentTarget).direction === 'rtl' ? -1 : 1;
                                const step = event.key === 'ArrowRight' ? right : event.key === 'ArrowLeft' ? -right : 0;
                                if (!step) return;
                                const next = open[(n + step + open.length) % open.length]!;
                                go(next, true);
                                document.getElementById(`lagx-tab-${next}`)?.focus();
                            }}
                        >
                            {t(`tabs.${one}`)}
                        </button>
                    ))}
                </div>
                <div role='tabpanel' id='lagx-part' aria-labelledby={`lagx-tab-${part}`} key={part} className='lagx-part'>
                    <Part go={go} />
                </div>
            </div>
            <Credit />
        </ServerContentBlock>
    );
}
