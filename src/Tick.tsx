import { cn } from '@pterodactyl/sdk';
import { useState, type ReactNode } from 'react';
import type { Part } from './api';
import { Name, Quiet, Small } from './ui';
import { number, percent, useWords } from './words';

/** What one tick may take. */
export const ROOM = 50;
const COLOURS = ['entities', 'blocks', 'chunks', 'redstone', 'spawning', 'players', 'saving', 'functions', 'rest'];
const key = (part: Part) => `${part.id}:${part.name ?? ''}`;

/** What a part is called: a plugin or mod by its own name, everything else in words. */
export function usePart() {
    const { t } = useWords();
    return (part: Pick<Part, 'id' | 'name'>) => (part.id === 'plugin' && part.name ? part.name : t(`part.${part.id}.name`));
}

/**
 * One tick as a bar. The box is the 50 milliseconds it may take; what fills it stands in it in the order of size, and what does not fit any more
 * reaches out of the box. Without a split there is one filling: the total is true, a guess at its parts would not be.
 */
export function Tick({ total, parts, go, children }: { total: number; parts: Part[] | null; go?: (part: string) => void; children?: ReactNode }) {
    const { t, locale } = useWords();
    const name = usePart();
    const [chosen, setChosen] = useState<string | null>(null);
    const wide = Math.max(ROOM, total) * (total > ROOM ? 1.02 : 1);
    const end = (ROOM / wide) * 100;
    const ms = (value: number) => t('ms', { value: number(value, locale, value < 10 ? 1 : 0) });
    const open = parts?.find((one) => key(one) === chosen) ?? null;
    // More than one plugin: each gets a shade of its own.
    const shade = (part: Part) => (part.id === 'plugin' ? `plugin-${(parts ?? []).filter((one) => one.id === 'plugin').indexOf(part) % 3}` : COLOURS.includes(part.id) ? part.id : 'rest');
    // The line at 50 ms may cross a part near its start: then its name stands at the other side of the line.
    const crossed = (n: number) => {
        const before = (parts ?? []).slice(0, n).reduce((sum, one) => sum + one.ms, 0);
        return before < ROOM && ROOM < before + (parts?.[n]?.ms ?? 0) / 2;
    };
    const walk = (event: React.KeyboardEvent, n: number) => {
        const forward = getComputedStyle(event.currentTarget).direction === 'rtl' ? 'ArrowLeft' : 'ArrowRight';
        const step = event.key === forward ? 1 : event.key === 'ArrowLeft' || event.key === 'ArrowRight' ? -1 : 0;
        const next = step && parts?.[n + step];
        if (!next) return;
        event.preventDefault();
        setChosen(key(next));
        (event.currentTarget.parentElement?.children[n + step] as HTMLElement | undefined)?.focus();
    };

    return (
        <div className='lagx-tick'>
            <div className='lagx-tick-field'>
                <div className='lagx-tick-room' style={{ width: `${end}%` }} />
                <div className={cn('lagx-tick-fill', open && 'lagx-tick-chosen')} role={parts ? 'group' : 'img'} aria-label={t(total > ROOM ? 'tick.over_label' : 'tick.label', { ms: ms(total), over: ms(Math.max(0, total - ROOM)) })} style={{ width: `${(total / wide) * 100}%` }}>
                    {parts ? (
                        parts.map((part, n) => (
                            <button
                                key={key(part)}
                                type='button'
                                tabIndex={chosen === key(part) || (!open && n === 0) ? 0 : -1}
                                aria-pressed={chosen === key(part)}
                                aria-label={t('tick.part', { name: name(part), ms: ms(part.ms) })}
                                title={t('tick.part', { name: name(part), ms: ms(part.ms) })}
                                className={cn('lagx-tick-part', `lagx-is-${shade(part)}`)}
                                style={{ flexGrow: part.ms }}
                                onClick={() => setChosen(chosen === key(part) ? null : key(part))}
                                onKeyDown={(event) => walk(event, n)}
                            >
                                <span aria-hidden className={cn(crossed(n) && 'lagx-tick-after')}>{name(part)}</span>
                            </button>
                        ))
                    ) : (
                        <span className='lagx-tick-part lagx-is-total' />
                    )}
                </div>
                {total > ROOM && <div className='lagx-tick-over' aria-hidden style={{ insetInlineStart: `${end}%`, width: `${((total - ROOM) / wide) * 100}%` }} />}
                <div className='lagx-tick-end' aria-hidden style={{ insetInlineStart: `${end}%` }} />
            </div>
            <div className='lagx-tick-scale'>
                <span>{t('tick.uses', { ms: ms(total) })}</span>
                <span className={total > ROOM ? 'lagx-wrong' : undefined}>{total > ROOM ? t('tick.over', { ms: ms(total - ROOM) }) : t('tick.left', { ms: ms(ROOM - total) })}</span>
            </div>
            {parts && (
                <ul className='lagx-legend'>
                    {parts.map((part) => (
                        <li key={key(part)}>
                            <button type='button' aria-pressed={chosen === key(part)} onClick={() => setChosen(chosen === key(part) ? null : key(part))}>
                                <span aria-hidden className={cn('lagx-swatch', `lagx-is-${shade(part)}`)} />
                                <span className='lagx-legend-name'><Name>{name(part)}</Name></span>
                                <span>{ms(part.ms)}</span>
                                <span className='lagx-tag'>{percent(part.ms / Math.max(0.01, total), locale)}</span>
                            </button>
                        </li>
                    ))}
                </ul>
            )}
            {open && (
                <div className='lagx-tick-about' key={key(open)}>
                    <h4 className='lagx-title'><Name>{name(open)}</Name></h4>
                    <Quiet>{t(`part.${open.id}.what`)}</Quiet>
                    {open.of.length > 0 && (
                        <ul className='lagx-bars'>
                            {open.of.map((one) => (
                                <li key={one.name}>
                                    <span><bdi dir='ltr'>{one.name}</bdi></span>
                                    <span aria-hidden className='lagx-bar-line'><span className={`lagx-is-${shade(open)}`} style={{ width: `${Math.min(100, (one.ms / open.ms) * 100)}%` }} /></span>
                                    <span>{ms(one.ms)}</span>
                                </li>
                            ))}
                        </ul>
                    )}
                    <p>{t(`part.${open.id}.do`)}</p>
                    {go && !['plugin', 'rest', 'functions'].includes(open.id) && <Small onClick={() => go(open.id)}>{t('now.to_settings')}</Small>}
                </div>
            )}
            {children}
        </div>
    );
}
