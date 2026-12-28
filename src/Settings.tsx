import { Alert, Button, Card, Input, Select, Switch, toast, useNavigationBlocker, useServerPermission } from '@pterodactyl/sdk';
import { useState, type ReactNode } from 'react';
import { sure } from './address';
import { stopOf, useApi, useChange, useRead, type Changed, type Row, type Sheet, type Value } from './api';
import { Ask, Dot, Name, Pending, Quiet, Small } from './ui';
import { exactly, gigabytes, listed, number, useWords } from './words';

const GROUPS = ['distance', 'creatures', 'spawning', 'things', 'chunks'];
const SETS = ['careful', 'balanced', 'fast'] as const;
const ENGINES: Record<string, string> = { VANILLA: 'Vanilla', EIGENCRAFT: 'Eigencraft', ALTERNATE_CURRENT: 'Alternate Current' };
const COLLECTORS = ['g1', 'g1_plain', 'zgc', 'serial', 'parallel', 'shenandoah'];

/** A value as people read it. */
export function useSaid() {
    const { t, locale } = useWords();
    return (id: string, value: Value): string =>
        typeof value === 'boolean' ? t(value ? 'on' : 'off') : typeof value === 'string' ? (ENGINES[value] ?? value) : id === 'generate' && value < 0 ? t('settings.no_limit') : number(value, locale, 2);
}
const wrong = (row: Row, value: Value) => typeof value === 'number' ? !Number.isFinite(value) || value < row.min! || value > row.max! || (row.type === 'whole' && !Number.isInteger(value)) : false;

/** What becomes different, line by line. The same in a question, in the history and between two measurements. */
export function Changes({ all, past = false }: { all: Record<string, { was: Value; to: Value }>; past?: boolean }) {
    const { t } = useWords();
    const said = useSaid();
    return (
        <ul className='lagx-list lagx-scroll'>
            {Object.entries(all).map(([id, one]) => (
                <li key={id}>
                    <span>{t(`dial.${id}.name`)}</span>
                    <span className='lagx-was'>{t(past ? 'compare.from_to' : 'settings.from_to', { was: said(id, one.was), to: said(id, one.to) })}</span>
                </li>
            ))}
        </ul>
    );
}

/** A change counts from the next start: that start is one press away, for whoever may do it. */
export function Restart({ open, onClose, children }: { open: boolean; onClose: () => void; children?: ReactNode }) {
    const { t } = useWords();
    const api = useApi();
    const can = useServerPermission('control.restart');
    const go = useChange(() => api.power('restart'), () => { toast.success(t('settings.restarting')); onClose(); });
    return (
        <Ask open={open} title={t('settings.done')} go={t('settings.restart')} pending={go.isPending} error={go.error} disabled={!can} onClose={onClose} onGo={() => go.mutate()}>
            {children}
            <p>{t(can ? 'settings.restart_about' : 'settings.restart_ask')}</p>
        </Ask>
    );
}

export function Settings() {
    const { t, locale } = useWords();
    const said = useSaid();
    const query = useRead<Sheet>('settings', 'settings');
    const [values, setValues] = useState<Record<string, Value>>({});
    const [review, setReview] = useState<{ set: string | null; values: Record<string, Value> } | null>(null);
    const [back, setBack] = useState<Changed | null>(null);
    const [start, setStart] = useState<string | null>(null);
    const [restart, setRestart] = useState<{ left: string[] } | null>(null);
    const [copied, setCopied] = useState(false);
    const data = query.data;
    const changed = Object.entries(values).filter(([id, value]) => { const row = data?.rows.find((one) => one.id === id); return row && row.value !== value; });
    useNavigationBlocker(() => changed.length > 0, { confirm: sure(t('settings.leave')) });
    const ended = (answer: { running: boolean; left?: string[] }) => {
        setReview(null);
        setBack(null);
        setStart(null);
        if (answer.running || answer.left?.length) setRestart({ left: answer.left ?? [] });
        else toast.success(t('settings.saved'));
    };
    const save = useChange<{ running: boolean }, Record<string, Value>>((api, all) => api.send('post', 'settings', { values: all, marks: data!.marks }), (answer) => { setValues({}); ended(answer); });
    const undo = useChange<{ running: boolean; left: string[] }, number>((api, id) => api.send('post', `changes/${id}/back`), ended);
    const flags = useChange<{ running: boolean }, string>((api, set) => api.send('post', 'start', { set, saw: data!.start.flags }), ended);
    if (!data) return <Pending error={query.error} again={() => void query.refetch()} />;

    const bad = changed.some(([id, value]) => wrong(data.rows.find((one) => one.id === id)!, value));
    const advised = Object.fromEntries(data.rows.filter((row) => row.advice !== null).map((row) => [row.id, row.advice!]));
    const show = (set: string | null, all: Record<string, Value>) => { save.reset(); setReview({ set, values: all }); };
    const was = (all: Record<string, Value>) => Object.fromEntries(Object.entries(all).map(([id, to]) => [id, { was: data.rows.find((row) => row.id === id)!.value, to }]));
    const { start: java } = data;

    return (
        <div className='lagx-stack'>
            {Object.entries(data.closed).map(([file, why]) => <Alert key={file} type='warning'>{t(`settings.closed_${why}`, { file })}</Alert>)}
            {data.rows.length === 0 ? (
                <Card title={t('settings.title')}><p>{t('settings.empty')}</p></Card>
            ) : (
                <Card title={t('settings.sets')}>
                    <Quiet>{t('settings.sets_about')}</Quiet>
                    <ul className='lagx-rows'>
                        {Object.keys(advised).length > 0 && (
                            <li className='lagx-row'>
                                <div className='lagx-grow'>
                                    <div className='lagx-title'>{t('settings.advice')}</div>
                                    <Quiet>{t(data.closer ? 'settings.advice_seen' : 'settings.advice_about')}</Quiet>
                                </div>
                                <Small onClick={() => show('advice', advised)}>{t('settings.look', { count: Object.keys(advised).length })}</Small>
                            </li>
                        )}
                        {SETS.map((set) => {
                            const many = Object.keys(data.sets[set] ?? {}).length;
                            return (
                                <li key={set} className='lagx-row'>
                                    <div className='lagx-grow'>
                                        <div className='lagx-title'>{t(`sets.${set}.name`)}</div>
                                        <Quiet>{t(`sets.${set}.about`)}</Quiet>
                                    </div>
                                    {many > 0 ? <Small onClick={() => show(set, data.sets[set]!)}>{t('settings.look', { count: many })}</Small> : <span className='lagx-tag'>{t('settings.set_there')}</span>}
                                </li>
                            );
                        })}
                    </ul>
                </Card>
            )}

            {!data.writes && data.rows.length > 0 && <Quiet>{t('settings.reads_only')}</Quiet>}
            {GROUPS.map((group) => {
                const rows = data.rows.filter((row) => row.group === group);
                return rows.length > 0 && (
                    <Card key={group} title={t(`groups.${group}`)}>
                        {rows.map((row) => {
                            const value = values[row.id] ?? row.value;
                            const set = (next: Value) => setValues((all) => ({ ...all, [row.id]: next }));
                            const id = `lagx-${row.id}`;
                            return (
                                <div key={row.id} className='lagx-field'>
                                    <div className='lagx-about'>
                                        <label htmlFor={id}>{t(`dial.${row.id}.name`)}</label>
                                        <Quiet>{t(`dial.${row.id}.about`)}</Quiet>
                                        <Quiet>{t('settings.costs')} {t(`dial.${row.id}.cost`)}</Quiet>
                                        <Quiet className='lagx-place'><bdi dir='ltr'>{row.file}</bdi> <bdi dir='ltr'>{row.place.split('.').at(-1)}</bdi></Quiet>
                                    </div>
                                    <div className='lagx-control'>
                                        {row.type === 'switch' ? <Switch checked={value === true} disabled={!data.writes} onChange={set} label={t(value ? 'on' : 'off')} />
                                            : row.type === 'choice' ? <Select id={id} disabled={!data.writes} value={String(value)} onChange={(next) => set(String(next))} options={row.choices.map((one) => ({ value: one, label: said(row.id, one) }))} />
                                            : <Input id={id} type='number' dir='ltr' inputMode='decimal' disabled={!data.writes} min={row.min!} max={row.max!} step={row.type === 'whole' ? 1 : 'any'} aria-invalid={wrong(row, value)} value={Number.isNaN(value) ? '' : String(value)} onChange={(event) => set(event.target.value === '' ? NaN : Number(event.target.value))} />}
                                        {wrong(row, value) && <p role='alert' className='lagx-wrong'>{t('settings.between', { from: number(row.min!, locale), to: number(row.max!, locale) })}</p>}
                                        <Quiet>{t('settings.usual', { value: said(row.id, row.usual) })}</Quiet>
                                        {row.advice !== null && row.advice !== value && (data.writes ? <Small onClick={() => set(row.advice!)}>{t('settings.take', { value: said(row.id, row.advice) })}</Small> : <Quiet>{t('settings.ours', { value: said(row.id, row.advice) })}</Quiet>)}
                                    </div>
                                </div>
                            );
                        })}
                    </Card>
                );
            })}

            <Card title={t('start.title')}>
                <Quiet>{t('start.about')}</Quiet>
                <dl className='lagx-pairs'>
                    <div><dt>{t('start.java')}</dt><dd>{java.java ?? t('start.unknown')}</dd></div>
                    <div><dt>{t('start.heap')}</dt><dd>{java.heap === null ? t('start.heap_open') : java.memory > 0 ? t('now.of', { now: gigabytes(java.heap, locale), most: gigabytes(java.memory, locale) }) : gigabytes(java.heap, locale)}</dd></div>
                    <div><dt>{t('start.collector')}</dt><dd>{t(java.collector && COLLECTORS.includes(java.collector) ? `collector.${java.collector}` : 'collector.none')}</dd></div>
                </dl>
                {Object.keys(java.sets).length > 0 && (
                    <ul className='lagx-rows'>
                        {Object.entries(java.sets).map(([set, line]) => (
                            <li key={set} className='lagx-row'>
                                <div className='lagx-grow'>
                                    <div className='lagx-title'>{t(`collector.${set}`)}</div>
                                    <Quiet>{t(`start.${set}`)}</Quiet>
                                </div>
                                {line === java.flags ? <span className='lagx-tag'>{t('settings.set_there')}</span> : <Small onClick={() => { flags.reset(); setCopied(false); setStart(set); }}>{t(java.open ? 'start.look' : 'start.show')}</Small>}
                            </li>
                        ))}
                    </ul>
                )}
                {!java.open && <Quiet>{t(java.way === 'closed' ? 'start.closed' : 'start.no_right')}</Quiet>}
            </Card>

            {data.changes.length > 0 && (
                <Card title={t('history.title')}>
                    <ul className='lagx-rows'>
                        {data.changes.map((one) => (
                            <li key={one.id} className='lagx-row'>
                                <div className='lagx-grow'>
                                    <div className='lagx-title'>{one.kind === 'start' ? t('history.start', { name: t(`collector.${one.set}`) }) : listed(Object.keys(one.values).slice(0, 4).map((id) => t(`dial.${id}.name`)), locale) + (Object.keys(one.values).length > 4 ? ` ${t('history.more', { count: Object.keys(one.values).length - 4 })}` : '')}</div>
                                    <Quiet>{exactly(one.at, locale)}, <Name>{one.by}</Name></Quiet>
                                </div>
                                {one.status === 'back' ? <span className='lagx-tag'>{t('history.is_back')}</span> : (one.kind === 'start' ? java.open : data.writes) && <Small onClick={() => { undo.reset(); setBack(one); }}>{t('history.back')}</Small>}
                            </li>
                        ))}
                    </ul>
                </Card>
            )}

            {changed.length > 0 && (
                <div className='lagx-save' role='region' aria-label={t('settings.unsaved')}>
                    <span>{t('settings.changed', { count: changed.length })}</span>
                    <Button isSecondary color='grey' className='lagx-text' onClick={() => setValues({})}>{t('settings.drop')}</Button>
                    <Button disabled={bad} onClick={() => show(null, Object.fromEntries(changed))}>{t('settings.review')}</Button>
                </div>
            )}

            <Ask open={!!review} title={review?.set ? t(review.set === 'advice' ? 'settings.advice' : `sets.${review.set}.name`) : t('settings.review')} go={t('settings.write')} pending={save.isPending} error={save.error} disabled={!data.writes || stopOf(save.error) === 'changed'} onClose={() => setReview(null)} onGo={() => review && save.mutate(review.values)}>
                {review && <Quiet>{t('settings.changed', { count: Object.keys(review.values).length })}</Quiet>}
                {review && <Changes all={was(review.values)} />}
                <Quiet>{t('settings.write_about')}</Quiet>
                {stopOf(save.error) === 'changed' && <Small onClick={() => { setReview(null); save.reset(); void query.refetch(); }}>{t('settings.read_again')}</Small>}
            </Ask>
            <Ask open={!!back} title={t('history.back_title')} go={t('history.back')} pending={undo.isPending} error={undo.error} onClose={() => setBack(null)} onGo={() => back && undo.mutate(back.id)}>
                {back?.kind === 'settings' && <Changes all={Object.fromEntries(Object.entries(back.values).map(([id, one]) => [id, { was: one.to, to: one.was }]))} />}
                <Quiet>{t(back?.kind === 'start' ? 'history.back_start' : 'history.back_about')}</Quiet>
            </Ask>
            <Ask open={!!start} title={start ? t(`collector.${start}`) : ''} go={t(java.open ? 'settings.write' : copied ? 'start.copied' : 'start.copy')} pending={flags.isPending} error={flags.error} onClose={() => setStart(null)}
                onGo={() => { if (java.open) return flags.mutate(start!); void navigator.clipboard?.writeText(java.sets[start!]!).then(() => setCopied(true)); }}>
                <p>{t(java.open ? 'start.will' : 'start.hand_over')}</p>
                <code className='lagx-answer' dir='ltr'>{start && java.sets[start]!.split(' ').map((flag, n) => <span key={n}>{flag} </span>)}</code>
                {java.open && <Quiet>{t('start.keeps')}</Quiet>}
            </Ask>
            <Restart open={!!restart} onClose={() => setRestart(null)}>
                {!!restart?.left.length && <p><Dot tone='warn' />{t('history.left', { names: listed(restart.left.map((id) => t(`dial.${id}.name`)), locale) })}</p>}
            </Restart>
        </div>
    );
}
