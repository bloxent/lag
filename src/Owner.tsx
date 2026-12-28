import { Card, http, PageContentBlock, PageHeading, Spinner } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import Credit from './Credit';
import { answered } from './here';
import { Dot, Name, Pending, Quiet } from './ui';
import { ago, gigabytes, listed, number, percent, useWords } from './words';

interface Overview {
    servers: { name: string; id: string; node: string; verdict: 'slow' | 'sometimes' | 'frozen'; at: number; tps?: number; ms?: number | null; players?: number | null; memory?: number; cpu?: number }[];
    counts: { slow: number; sometimes: number; fine: number };
    watched: number;
    watch: boolean;
    every: number;
    days: number;
    nodes: { id: number; name: string; slow: number; silent: boolean; running?: number; cpu?: number; threads?: number; memory?: number; memory_all?: number; full?: string[] }[];
}

export default function Owner() {
    const { t, locale, dir, silent } = useWords();
    const query = useQuery({ queryKey: ['lag', 'owner'], queryFn: async () => answered<Overview>((await http.get<Overview>('/api/admin/extensions/lag', { timeout: 60_000 })).data), refetchInterval: 60_000, retry: false });
    if (silent) return <div className='lagx-waiting'><Spinner /></div>;
    const data = query.data;
    return (
        <PageContentBlock title={t('title')}>
            <div dir={dir} className='lagx-page'>
                <PageHeading title={t('title')} description={t('owner.about')} />
                {!data ? <Pending error={query.error} again={() => void query.refetch()} /> : (
                    <div className='lagx-stack'>
                        <Card title={t('owner.servers')}>
                            <Quiet>{t('owner.counts', { slow: data.counts.slow, sometimes: data.counts.sometimes, fine: data.counts.fine })} {data.watch ? t('owner.watched', { count: data.watched }) : t('owner.off')}</Quiet>
                            {data.servers.length === 0 ? <p>{t('owner.none')}</p> : (
                                <ul className='lagx-rows'>
                                    {data.servers.map((one) => (
                                        <li key={one.id} className='lagx-row'>
                                            <Dot tone={one.verdict === 'slow' ? 'bad' : 'warn'} />
                                            <div className='lagx-grow'>
                                                <a className='lagx-title lagx-link' href={`/server/${one.id}/lag`}><Name>{one.name}</Name></a>
                                                <Quiet>{listed([t(`verdict.${one.verdict}.name`), one.tps !== undefined ? t('chart.tps', { value: number(one.tps, locale) }) : '', one.ms ? t('ms', { value: number(one.ms, locale) }) : '', typeof one.players === 'number' ? t('owner.players', { count: one.players }) : ''].filter(Boolean), locale)}</Quiet>
                                            </div>
                                            <span className='lagx-tag'><Name>{one.node}</Name></span>
                                            <span className='lagx-tag'>{ago(new Date(one.at * 1000).toISOString(), locale)}</span>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </Card>
                        <Card title={t('owner.nodes')}>
                            <Quiet>{t('owner.nodes_about')}</Quiet>
                            <ul className='lagx-rows'>
                                {data.nodes.map((one) => (
                                    <li key={one.id} className='lagx-row'>
                                        <Dot tone={one.silent ? 'off' : one.full?.length ? 'bad' : 'good'} />
                                        <div className='lagx-grow'>
                                            <div className='lagx-title'><Name>{one.name}</Name></div>
                                            <Quiet>{one.silent ? t('owner.silent') : t('owner.uses', { cpu: percent((one.cpu ?? 0) / Math.max(1, (one.threads ?? 1) * 100), locale), threads: number(one.threads ?? 0, locale), memory: gigabytes(one.memory ?? 0, locale), all: gigabytes(one.memory_all ?? 0, locale) })}</Quiet>
                                            {!!one.full?.length && <p className='lagx-wrong'>{listed(one.full.map((what) => t(`owner.full_${what}`)), locale)}</p>}
                                        </div>
                                        <span className='lagx-tag'>{one.slow > 0 ? t('owner.slow_here', { count: one.slow }) : t('owner.none_slow')}</span>
                                    </li>
                                ))}
                            </ul>
                        </Card>
                    </div>
                )}
            </div>
            <Credit />
        </PageContentBlock>
    );
}
