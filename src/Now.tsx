import { Button, Card } from '@pterodactyl/sdk';
import { useEffect } from 'react';
import { useApi, useChange, useRead, type Now as Data, type Picture, type Reason } from './api';
import { Chart } from './Chart';
import type { Go } from './Page';
import { Tick, usePart } from './Tick';
import { Dot, Name, Pending, Quiet, Small } from './ui';
import { clock, gigabytes, listed, number, percent, useWords } from './words';

const TONE = { off: 'off', unknown: 'off', silent: 'bad', frozen: 'warn', slow: 'bad', sometimes: 'warn', fine: 'good' } as const;
const SOFTWARE: Record<string, string> = { paper: 'Paper', purpur: 'Purpur', folia: 'Folia', spigot: 'Spigot', forge: 'Forge', neoforge: 'NeoForge', fabric: 'Fabric', quilt: 'Quilt', vanilla: 'Minecraft' };
const PARTS = ['entities', 'creatures', 'blocks', 'blocks_named', 'chunks', 'redstone', 'spawning', 'players', 'saving', 'functions', 'plugin'];

export function Now({ go }: { go: Go }) {
    const { t, locale } = useWords();
    const query = useRead<Data>('now', 'now', { every: 30_000 });
    if (!query.data) return <Pending error={query.error} again={() => void query.refetch()} />;
    const data = query.data;
    const { reading, use } = data;
    const running = data.state === 'running';
    const ms = (value: number) => t('ms', { value: number(value, locale) });
    const limit = (now: string, most: string | null) => (most ? t('now.of', { now, most }) : now);

    return (
        <div className='lagx-stack'>
            <Card>
                <div className='lagx-verdict' role='status'>
                    <Dot tone={TONE[data.verdict]} />
                    <div className='lagx-grow'>
                        <h2>{t(`verdict.${data.verdict}.name`)}</h2>
                        <p>{t(`verdict.${data.verdict}.about`)}</p>
                    </div>
                </div>
                {running && (
                    <dl className='lagx-pairs'>
                        {reading && <div><dt>{t('now.tps')}</dt><dd>{t(reading.counted ? 'now.tps_counted' : 'now.tps_of', { now: number(reading.tps, locale), most: number(reading.rate, locale) })}</dd></div>}
                        {reading && data.usual !== null && <div><dt>{t(reading.median !== null ? 'now.usual' : 'now.mean')}</dt><dd>{ms(data.usual)}</dd></div>}
                        {reading && reading.p95 !== null && <div><dt>{t('now.p95')}</dt><dd>{ms(reading.p95)}</dd></div>}
                        {reading && reading.players !== null && <div><dt>{t('now.players')}</dt><dd>{limit(number(reading.players, locale), reading.most === null ? null : number(reading.most, locale))}</dd></div>}
                        <div><dt>{t('now.memory')}</dt><dd>{limit(gigabytes(use.memory, locale), use.memory_limit > 0 ? gigabytes(use.memory_limit, locale) : null)}</dd></div>
                        <div><dt>{t('now.cpu')}</dt><dd>{limit(percent(use.cpu / 100, locale), use.cpu_limit > 0 ? percent(use.cpu_limit / 100, locale) : null)}</dd></div>
                    </dl>
                )}
                {query.isError && <p role='alert' className='lagx-wrong'>{t('now.stale')}</p>}
            </Card>

            {running && data.verdict !== 'unknown' && <Card title={t('tick.title')}><Filled data={data} go={go} /></Card>}

            {running && data.causes.length > 0 && (
                <Card title={t('causes.title')}>
                    <Quiet>{t('causes.about')}</Quiet>
                    <Reasons all={data.causes} go={go} />
                </Card>
            )}
            {running && data.causes.length === 0 && ['slow', 'sometimes', 'silent'].includes(data.verdict) && <Card title={t('causes.title')}><p>{t(data.closer.can ? 'causes.none' : 'causes.none_plain')}</p></Card>}
            {data.verdict === 'fine' && (
                <Card title={t('fine.title')}>
                    <p>{t('fine.about')}</p>
                    <ul className='lagx-points'>{['connection', 'computer', 'moment'].map((one) => <li key={one}>{t(`fine.${one}`)}</li>)}</ul>
                </Card>
            )}
            {running && data.ideas.length > 0 && (
                <Card title={t('ideas.title')}>
                    <Quiet>{t('ideas.about')}</Quiet>
                    <Reasons all={data.ideas} go={go} />
                </Card>
            )}
            {running && reading && <Card title={t('chart.title')}><Chart points={data.ring} /></Card>}
            {data.software.id !== 'unknown' && <Quiet>{t('now.software', { name: SOFTWARE[data.software.id] ?? data.software.id, version: data.software.version ?? '' })}</Quiet>}
        </div>
    );
}

/** The bar with its split where there is one, and what gives a split where there is none. */
function Filled({ data, go }: { data: Data; go: Go }) {
    const { t, locale, problem } = useWords();
    const api = useApi();
    const { picture, closer } = data;
    const begin = useChange<unknown>((one) => one.send('post', 'closer'));
    const looking = picture.status === 'running' || begin.isPending;
    const step = useRead<{ status: string }>('closer', 'closer', { every: 3000, enabled: picture.status === 'running' });
    const over = step.data && step.data.status !== 'running' && picture.status === 'running';
    useEffect(() => {
        if (over) void api.client.invalidateQueries({ queryKey: api.key('now') });
        // Only when the look ends.
    }, [over]);
    const shown: Picture | null = picture.fresh ? picture.data : null;
    const total = shown?.ms ?? data.usual;
    const may = closer.can && closer.may && closer.plan;
    const settings = () => go('settings');
    return (
        <>
            {total === null ? <Quiet>{t('tick.no_length')}</Quiet> : <Tick total={total} parts={shown?.parts ?? null} go={settings} />}
            {shown ? (
                <Quiet>
                    {t('tick.seen', { time: clock(picture.at, locale), seconds: shown.seconds, ticks: number(shown.ticks, locale), max: t('ms', { value: number(shown.max, locale, 0) }) })}
                    {shown.creatures.length > 0 && ` ${t('tick.creatures', { count: number(shown.entities ?? 0, locale), names: listed(shown.creatures.slice(0, 3).map((one) => `${one.name} ${number(one.many, locale)}`), locale) })}`}
                </Quiet>
            ) : (
                total !== null && <Quiet>{t(data.reading?.median !== null ? 'tick.total_usual' : 'tick.total_mean')}</Quiet>
            )}
            {!closer.can && data.software.more && <Quiet>{t(`tick.more_${data.software.more}`)}</Quiet>}
            {!closer.can && !data.software.more && data.software.id === 'folia' && <Quiet>{t('tick.more_none')}</Quiet>}
            {closer.can && !closer.may && !shown && <Quiet>{t('tick.no_right')}</Quiet>}
            {may && (
                <div className='lagx-row'>
                    <Button isSecondary={!!shown} color={shown ? 'grey' : 'primary'} className={shown ? 'lagx-text' : undefined} isLoading={looking} disabled={looking} onClick={() => begin.mutate()}>{t(shown ? 'tick.again' : 'tick.look')}</Button>
                    <Quiet className='lagx-grow'>{t(looking ? 'tick.looking' : 'tick.look_about')}</Quiet>
                </div>
            )}
            {picture.status === 'failed' && picture.note && !looking && <p role='alert' className='lagx-wrong'>{t(`stops.${picture.note}`)}</p>}
            {!!begin.error && <p role='alert' className='lagx-wrong'>{problem(begin.error)}</p>}
        </>
    );
}

function Reasons({ all, go }: { all: Reason[]; go: Go }) {
    const { t, locale } = useWords();
    const name = usePart();
    return (
        <ol className='lagx-rows'>
            {all.map((one) => {
                const part = PARTS.includes(one.id) ? one.id.replace('creatures', 'entities').replace('_named', '') : null;
                const about: Record<string, string | number> = Object.fromEntries(Object.entries(one.about).map(([key, value]) => [key,
                    ['heap', 'room'].includes(key) || (['disk', 'memory_full', 'heap_tight', 'heap_large'].includes(one.id) && ['now', 'most'].includes(key)) ? gigabytes(Number(value), locale)
                        : key === 'share' || (one.id.startsWith('cpu') || one.id === 'one_core') && ['now', 'most'].includes(key) ? percent(Number(value) / 100, locale)
                        : key === 'ms' ? t('ms', { value: number(Number(value), locale) })
                        : typeof value === 'number' && key !== 'count' && !['java'].includes(one.id) ? number(value, locale) : value]));
                const title = part ? name({ id: part, name: String(one.about.name ?? '') || null }) : t(`why.${one.id}.name`, about);
                const seen = part ? t(one.about.names ? 'why.part.seen_names' : 'why.part.seen', about) : t(`why.${one.id}.seen`, about);
                return (
                    <li key={one.id + (one.about.name ?? '')} className='lagx-reason'>
                        <h3 className='lagx-title'>{part === 'plugin' ? <Name>{title}</Name> : title}</h3>
                        <p>{seen}</p>
                        <p className='lagx-do'><strong>{t('causes.do')}</strong> {t(part ? `part.${part}.do` : `why.${one.id}.do`, about)}</p>
                        {one.to && <Small onClick={() => go(one.to === 'watch' ? 'watch' : 'settings')}>{t(one.to === 'watch' ? 'now.to_watch' : one.to === 'start' ? 'now.to_start' : 'now.to_settings')}</Small>}
                    </li>
                );
            })}
        </ol>
    );
}
