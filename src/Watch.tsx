import { Button, Card, cn, Switch, toast } from '@pterodactyl/sdk';
import { useMemo, useState } from 'react';
import { useAddress } from './address';
import { useChange, useRead, type Moment, type Same, type Slow, type Watched } from './api';
import { Tick } from './Tick';
import { Ask, Dot, Pending, Quiet, Small } from './ui';
import { clock, gigabytes, number, percent, useWords, weekday } from './words';

const DAY = 86_400;
const midnight = (seconds: number) => { const day = new Date(seconds * 1000); day.setHours(0, 0, 0, 0); return day.getTime() / 1000; };

/** What a moment had to do with: our own words, or the name of the plugin or schedule. */
function useTag() {
    const { t } = useWords();
    return (tag: string, key: 'tag' | 'same' = 'tag', about: Record<string, string | number> = {}) => {
        const at = tag.indexOf(':');
        return at < 0 ? t(`${key}.${tag}`, about) : t(`${key}.${tag.slice(0, at)}`, { name: tag.slice(at + 1), ...about });
    };
}

export function Watch() {
    const { t, locale, problem } = useWords();
    const query = useRead<Watched>('watch', 'watch', { every: 60_000 });
    const [chosen, open] = useAddress('moment');
    const [forget, setForget] = useState(false);
    const change = useChange<{ on: boolean }, { on: boolean; closer?: boolean }>((api, value) => api.send('put', 'watch', value));
    const clear = useChange((api) => api.send('delete', 'watch'), () => { setForget(false); open(''); toast.success(t('watch.forgotten')); });
    const tag = useTag();
    if (!query.data) return <Pending error={query.error} again={() => void query.refetch()} />;
    const data = query.data;
    const at = data.moments.findIndex((one) => String(one.id) === chosen);
    const step = (n: number) => { const next = data.moments[n]; if (next) open(String(next.id), true); };
    return (
        <div className='lagx-stack'>
            <Card title={t('watch.title')}>
                <Quiet>{t('watch.about', { days: data.days, count: data.every })}</Quiet>
                {!data.open ? <p>{t('watch.closed')}</p> : !data.plan ? <p>{t('watch.plan')}</p> : (
                    <div className='lagx-switches'>
                        <Switch checked={data.on} disabled={!data.may || change.isPending} onChange={(on) => change.mutate({ on, closer: data.closer })} label={t('watch.on')} />
                        {data.on && <Switch checked={data.closer} disabled={!data.may || change.isPending} onChange={(closer) => change.mutate({ on: true, closer })} label={t('watch.closer')} />}
                        {data.on && <Quiet>{t('watch.closer_about')}</Quiet>}
                        {!data.may && <Quiet>{t('watch.no_right')}</Quiet>}
                    </div>
                )}
                {!!change.error && <p role='alert' className='lagx-wrong'>{problem(change.error)}</p>}
            </Card>

            {(data.line.length > 0 || data.moments.length > 0) && (
                <Card title={t('line.title')}>
                    <Quiet>{t(data.moments.length > 0 ? 'line.about' : 'line.none')}</Quiet>
                    <Days data={data} chosen={at} open={(id) => open(id === chosen ? '' : id)} walk={step} />
                    {data.moments.length > 0 && (
                        <div className='lagx-row'>
                            <span className='lagx-grow'>{t('line.count', { count: data.moments.length })}</span>
                            <Small disabled={at === 0} onClick={() => step(at < 0 ? data.moments.length - 1 : at - 1)}>{t(at < 0 ? 'line.last' : 'line.before')}</Small>
                            {at >= 0 && <Small disabled={at === data.moments.length - 1} onClick={() => step(at + 1)}>{t('line.after')}</Small>}
                        </div>
                    )}
                </Card>
            )}
            {data.on && data.line.length === 0 && data.moments.length === 0 && <Quiet>{t('watch.soon')}</Quiet>}

            {at >= 0 && <Again key={chosen} id={chosen} same={data.same} />}

            {data.moments.length > 0 && (
                <Card title={t('same.title')}>
                    {data.moments.length < 3 ? <Quiet>{t('same.few')}</Quiet> : data.same.length === 0 ? <Quiet>{t('same.none')}</Quiet> : (
                        <ul className='lagx-rows'>
                            {data.same.map((one) => (
                                <li key={one.tag}>
                                    <div className='lagx-title'>{tag(one.tag, 'same', { now: number(one.more?.now ?? 0, locale), usual: number(one.more?.usual ?? 0, locale), time: one.more?.at ? clock(one.more.at, locale) : '' })}</div>
                                    <Quiet>{t('same.count', { slow: one.slow, all: one.all })}{!['clock', 'many'].includes(one.tag) && one.others > 0 && ` ${t('same.others', { fine: one.fine, others: one.others })}`}</Quiet>
                                    <Quiet>{tag(one.tag, 'same', {}) && t(`hint.${one.tag.split(':')[0]}`)}</Quiet>
                                </li>
                            ))}
                        </ul>
                    )}
                </Card>
            )}
            {data.may && (data.line.length > 0 || data.moments.length > 0) && <Small onClick={() => { clear.reset(); setForget(true); }}>{t('watch.forget')}</Small>}
            <Ask open={forget} danger title={t('watch.forget')} go={t('delete')} pending={clear.isPending} error={clear.error} onClose={() => setForget(false)} onGo={() => clear.mutate()}><p>{t('watch.forget_about')}</p></Ask>
        </div>
    );
}

/** One track of 24 hours for each day. How long ticks took is the quiet ground, every slow moment is a mark that can be pressed. */
function Days({ data, chosen, open, walk }: { data: Watched; chosen: number; open: (id: string) => void; walk: (n: number) => void }) {
    const { t, locale } = useWords();
    const days = useMemo(() => {
        const first = Math.min(data.line[0]?.at ?? data.now, data.moments[0]?.at ?? data.now);
        const all: { from: number; line: Watched['line']; moments: (Slow & { n: number })[] }[] = [];
        // Noon of each day, so that the hour of summer time does not make a day twice or not at all.
        for (let noon = midnight(data.now) + DAY / 2, n = 0; noon + DAY / 2 > first && n < 31; noon -= DAY, n++) {
            const from = midnight(noon);
            const to = midnight(noon + DAY);
            all.push({ from, line: data.line.filter((one) => one.at >= from && one.at < to), moments: data.moments.map((one, n) => ({ ...one, n })).filter((one) => one.at >= from && one.at < to) });
        }
        return all;
    }, [data]);
    const level = (one: Watched['line'][number]) => (one.ms ?? (one.tps < 19.5 ? 55 : 10)) > 50 ? 'high' : (one.ms ?? 10) > 25 ? 'some' : 'low';
    return (
        <div className='lagx-days'>
            {days.map((day) => (
                <div key={day.from} className='lagx-day'>
                    <span className='lagx-tag'>{weekday(day.from + DAY / 2, locale)}</span>
                    <div className='lagx-track'>
                        {day.line.map((one) => <span key={one.at} aria-hidden className={cn('lagx-piece', `lagx-piece-${level(one)}`)} style={{ insetInlineStart: `${((one.at - day.from) / DAY) * 100}%` }} />)}
                        {day.moments.map((one) => (
                            <button
                                key={one.id}
                                id={`lagx-moment-${one.id}`}
                                type='button'
                                tabIndex={one.n === (chosen < 0 ? data.moments.length - 1 : chosen) ? 0 : -1}
                                aria-pressed={one.n === chosen}
                                aria-label={t(one.tps === null ? 'line.silent' : 'line.moment', { day: weekday(one.at, locale), time: clock(one.at, locale), tps: number(one.tps ?? 0, locale) })}
                                title={clock(one.at, locale)}
                                className='lagx-mark'
                                style={{ insetInlineStart: `${((one.at - day.from) / DAY) * 100}%` }}
                                onClick={() => open(String(one.id))}
                                onKeyDown={(event) => {
                                    const forward = getComputedStyle(event.currentTarget).direction === 'rtl' ? 'ArrowLeft' : 'ArrowRight';
                                    const step = event.key === forward ? 1 : event.key === 'ArrowLeft' || event.key === 'ArrowRight' ? -1 : 0;
                                    const next = step && data.moments[one.n + step];
                                    if (!next) return;
                                    event.preventDefault();
                                    walk(one.n + step);
                                    document.getElementById(`lagx-moment-${next.id}`)?.focus();
                                }}
                            />
                        ))}
                    </div>
                </div>
            ))}
            <div className='lagx-day lagx-hours' aria-hidden>
                <span />
                <div>{[0, 6, 12, 18, 24].map((hour) => <span key={hour}>{clock(midnight(data.now) + hour * 3600, locale)}</span>)}</div>
            </div>
        </div>
    );
}

/** That minute as it was. */
function Again({ id, same }: { id: string; same: Same[] }) {
    const { t, locale } = useWords();
    const tag = useTag();
    const query = useRead<Moment>('moment', `watch/${id}`);
    if (!query.data) return <Card><Pending error={query.error} again={() => void query.refetch()} /></Card>;
    const one = query.data;
    const ms = (value: number) => t('ms', { value: number(value, locale, value < 100 ? 1 : 0) });
    const of = (now: string, most: string | null) => (most ? t('now.of', { now, most }) : now);
    const shared = same.filter((other) => one.tags.includes(other.tag));
    return (
        <Card>
            <div className='lagx-verdict' role='status'>
                <Dot tone='bad' />
                <div className='lagx-grow'>
                    <h2>{t('moment.title', { day: weekday(one.at, locale), time: clock(one.at, locale) })}</h2>
                    <p>{one.silent ? t('moment.silent') : one.behind ? t('moment.behind', { ms: ms(one.behind) }) : t('moment.slow', { tps: number(one.tps ?? 0, locale) })}{one.until - one.at >= 90 && ` ${t('moment.long', { count: Math.round((one.until - one.at) / 60) })}`}</p>
                </div>
            </div>
            <dl className='lagx-pairs'>
                {one.tps !== null && <div><dt>{t('now.tps')}</dt><dd>{number(one.tps, locale)}</dd></div>}
                {one.ms !== null && <div><dt>{t('now.usual')}</dt><dd>{ms(one.ms)}</dd></div>}
                {one.max !== null && <div><dt>{t('moment.longest')}</dt><dd>{ms(one.max)}</dd></div>}
                {one.players !== null && <div><dt>{t('now.players')}</dt><dd>{number(one.players, locale)}</dd></div>}
                <div><dt>{t('now.memory')}</dt><dd>{of(gigabytes(one.memory, locale), one.memory_limit > 0 ? gigabytes(one.memory_limit, locale) : null)}</dd></div>
                <div><dt>{t('now.cpu')}</dt><dd>{of(percent(one.cpu / 100, locale), one.cpu_limit > 0 ? percent(one.cpu_limit / 100, locale) : null)}</dd></div>
            </dl>
            {one.span > 0 && <Quiet>{t('moment.span', { count: Math.round(one.span / 60) })}</Quiet>}
            {one.picture && (
                <>
                    <h3 className='lagx-title'>{t('moment.picture')}</h3>
                    <Tick total={one.picture.ms} parts={one.picture.parts} />
                </>
            )}
            <h3 className='lagx-title'>{t('moment.then')}</h3>
            {one.tags.length === 0 ? <Quiet>{t('moment.nothing')}</Quiet> : (
                <ul className='lagx-points'>
                    {one.tags.map((name) => {
                        const other = shared.find((some) => some.tag === name);
                        return <li key={name}>{tag(name)}{other && <Quiet>{t('moment.also', { count: other.slow, all: other.all })}</Quiet>}</li>;
                    })}
                </ul>
            )}
            <h3 className='lagx-title'>{t('moment.log')}</h3>
            {one.lines === null ? <Quiet>{t('moment.no_right')}</Quiet> : one.lines.length === 0 ? <Quiet>{t('moment.no_lines')}</Quiet> : (
                <ol className='lagx-lines' dir='ltr' tabIndex={0} aria-label={t('moment.log')}>
                    {one.lines.map((line, n) => <li key={n} className={Math.abs(line.at - one.at) <= 2 ? 'lagx-line-now' : undefined}><time>{clock(line.at, locale, true)}</time> <span>{line.text}</span></li>)}
                </ol>
            )}
        </Card>
    );
}
