import { useState } from 'react';
import type { Point } from './api';
import { Quiet } from './ui';
import { clock, number, useWords } from './words';

/** The last two hours: how long a tick took, or where nobody says that, how many there were. Time runs from left to right in every language. */
export function Chart({ points }: { points: Point[] }) {
    const { t, locale } = useWords();
    const [at, setAt] = useState<number | null>(null);
    if (points.length < 3) return <Quiet>{t('chart.soon')}</Quiet>;
    const long = points.every((one) => one.ms !== null);
    const value = (one: Point) => (long ? one.ms! : one.tps);
    const line = long ? 50 : 20;
    const top = Math.max(line * 1.15, ...points.map(value));
    const [from, to] = [points[0]!.at, points.at(-1)!.at];
    const x = (one: Point) => ((one.at - from) / Math.max(1, to - from)) * 600;
    const y = (n: number) => 100 - (n / top) * 96;
    const shown = points[at ?? points.length - 1]!;
    const said = (one: Point) => (long ? t('ms', { value: number(value(one), locale) }) : t('chart.tps', { value: number(one.tps, locale) }));
    // A line is only drawn where somebody looked: a gap of ten minutes stays a gap.
    const path = points.map((one, n) => `${n > 0 && one.at - points[n - 1]!.at < 600 ? 'L' : 'M'}${x(one).toFixed(1)} ${y(value(one)).toFixed(1)}`).join('');
    return (
        <figure className='lagx-chart' dir='ltr'>
            <figcaption>
                <span>{t(long ? 'chart.ms' : 'chart.tps_name')}</span>
                <span aria-live='off'>{t('chart.at', { value: said(shown), time: clock(shown.at, locale) })}</span>
            </figcaption>
            <svg
                viewBox='0 0 600 100'
                preserveAspectRatio='none'
                role='img'
                aria-label={t('chart.label', { from: said(points.reduce((a, b) => (value(b) < value(a) ? b : a))), to: said(points.reduce((a, b) => (value(b) > value(a) ? b : a))) })}
                onPointerLeave={() => setAt(null)}
                onPointerMove={(event) => {
                    const box = event.currentTarget.getBoundingClientRect();
                    const want = ((event.clientX - box.left) / box.width) * 600;
                    setAt(points.reduce((best, one, n) => (Math.abs(x(one) - want) < Math.abs(x(points[best]!) - want) ? n : best), 0));
                }}
            >
                <line x1='0' x2='600' y1={y(line)} y2={y(line)} className='lagx-chart-line' />
                <path d={path} className='lagx-chart-path' />
                {at !== null && <line x1={x(shown)} x2={x(shown)} y1='0' y2='100' className='lagx-chart-at' />}
            </svg>
            <div className='lagx-chart-scale'><span>{clock(from, locale)}</span><span>{t(long ? 'chart.room' : 'chart.all')}</span><span>{clock(to, locale)}</span></div>
        </figure>
    );
}
