import { Button, Card } from '@pterodactyl/sdk';
import { useState } from 'react';
import { useChange, useRead, type Comparison, type Measured, type Middle } from './api';
import { Changes } from './Settings';
import { Ask, Dot, Name, Pending, Picks, Quiet, Small } from './ui';
import { exactly, gigabytes, number, percent, useWords } from './words';

const TONES = { better: 'good', worse: 'bad', same: 'off', few: 'off' } as const;

/** Some minutes before a change and some after it, side by side. */
export function Compare() {
    const { t, locale, problem } = useWords();
    const [pick, setPick] = useState<{ before?: number; after?: number }>({});
    const [minutes, setMinutes] = useState(5);
    const [gone, setGone] = useState<Measured | null>(null);
    const query = useRead<Comparison>('compare', 'compare', { params: pick, every: (data) => (data?.measures.some((one) => one.status === 'running') ? 10_000 : false) });
    const begin = useChange((api) => api.send('post', 'compare', { minutes }), () => setPick({}));
    const drop = useChange<unknown, number>((api, id) => api.send('delete', `compare/${id}`), () => { setGone(null); setPick({}); });
    if (!query.data) return <Pending error={query.error} again={() => void query.refetch()} />;
    const { may, measures, pair } = query.data;
    const running = measures.find((one) => one.status === 'running');
    const time = (seconds: number) => exactly(new Date(seconds * 1000).toISOString(), locale);
    const rows: [string, (one: Middle) => string | null][] = [
        ['tps', (one) => one.tps === null ? null : number(one.tps, locale)],
        ['ms', (one) => one.ms === null ? null : t('ms', { value: number(one.ms, locale) })],
        ['p95', (one) => one.p95 === null ? null : t('ms', { value: number(one.p95, locale) })],
        ['players', (one) => one.players === null ? null : number(one.players, locale)],
        ['memory', (one) => one.memory === null ? null : gigabytes(one.memory, locale)],
        ['cpu', (one) => one.cpu === null ? null : percent(one.cpu / 100, locale)],
    ];
    const ended = measures.filter((one) => one.status !== 'running');
    return (
        <div className='lagx-stack'>
            <Card title={t('compare.title')}>
                <Quiet>{t('compare.about')}</Quiet>
                {running ? (
                    <div className='lagx-moving' role='status'>
                        <p>{t('compare.running', { now: running.samples.length, all: running.minutes })}</p>
                        <progress max={running.minutes} value={running.samples.length} aria-label={t('compare.title')} />
                        <Quiet>{t('compare.leave')}</Quiet>
                        {may && <Small disabled={drop.isPending} onClick={() => drop.mutate(running.id)}>{t('compare.stop')}</Small>}
                    </div>
                ) : may ? (
                    <div className='lagx-bar'>
                        <Picks label={t('compare.how_long')} value={minutes} options={[3, 5, 10].map((value) => ({ value, label: t('compare.minutes', { count: value }) }))} onChange={setMinutes} />
                        <Button isLoading={begin.isPending} onClick={() => begin.mutate()}>{t('compare.begin')}</Button>
                    </div>
                ) : <Quiet>{t('compare.no_right')}</Quiet>}
                {!!begin.error && <p role='alert' className='lagx-wrong'>{problem(begin.error)}</p>}
                {!gone && !!drop.error && <p role='alert' className='lagx-wrong'>{problem(drop.error)}</p>}
            </Card>

            {pair && (
                <Card title={t('compare.pair')}>
                    <div className='lagx-verdict' role='status'>
                        <Dot tone={TONES[pair.result]} />
                        <div className='lagx-grow'>
                            <h2>{t(`compare.${pair.result}`)}</h2>
                            <p>{t(`compare.${pair.result}_about`)}</p>
                            {pair.crowd && <p className='lagx-wrong'>{t('compare.crowd')}</p>}
                        </div>
                    </div>
                    <table className='lagx-table'>
                        <thead><tr><th scope='col'><span className='lagx-hidden'>{t('compare.what')}</span></th><th scope='col'>{t('compare.before')}</th><th scope='col'>{t('compare.after')}</th></tr></thead>
                        <tbody>
                            {rows.map(([name, say]) => (say(pair.one) !== null || say(pair.two) !== null) && (
                                <tr key={name}><th scope='row'>{t(`compare.${name}`)}</th><td>{say(pair.one) ?? t('compare.nothing')}</td><td>{say(pair.two) ?? t('compare.nothing')}</td></tr>
                            ))}
                        </tbody>
                    </table>
                    <h3 className='lagx-title'>{t('compare.between')}</h3>
                    {pair.changes.length === 0 ? <Quiet>{t('compare.no_change')}</Quiet> : pair.changes.map((one, n) => one.kind === 'start' ? <p key={n}>{t('history.start', { name: t(`collector.${one.set}`) })}</p> : <Changes key={n} past all={one.values} />)}
                </Card>
            )}

            {(ended.length > 0 || !running) && <Card title={t('compare.all')}>
                {ended.length === 0 ? <Quiet>{t('compare.empty')}</Quiet> : (
                    <ul className='lagx-rows'>
                        {ended.map((one) => (
                            <li key={one.id} className='lagx-row'>
                                <div className='lagx-grow'>
                                    <div className='lagx-title'>{time(one.at)}</div>
                                    <Quiet>{one.status === 'failed' ? t(`compare.failed_${one.note ?? 'few'}`) : t('compare.minutes', { count: one.samples.length })}, <Name>{one.by}</Name></Quiet>
                                </div>
                                <div className='lagx-doing'>
                                    {one.status === 'done' && measures.filter((other) => other.status === 'done').length > 1 && (['before', 'after'] as const).map((side) => (
                                        <Small key={side} aria-pressed={pair?.[side] === one.id} disabled={pair?.[side === 'before' ? 'after' : 'before'] === one.id} onClick={() => setPick({ before: pair?.before, after: pair?.after, [side]: one.id })}>{t(`compare.${side}`)}</Small>
                                    ))}
                                    {may && <Small onClick={() => { drop.reset(); setGone(one); }}>{t('delete')}</Small>}
                                </div>
                            </li>
                        ))}
                    </ul>
                )}
            </Card>}
            <Ask open={!!gone} danger title={t('compare.delete')} go={t('delete')} pending={drop.isPending} error={drop.error} onClose={() => setGone(null)} onGo={() => gone && drop.mutate(gone.id)}>
                <p>{t('compare.delete_about', { time: gone ? time(gone.at) : '' })}</p>
            </Ask>
        </div>
    );
}
