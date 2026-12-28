import { http, useCurrentServerRequired } from '@pterodactyl/sdk';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { answered } from './here';

export type Value = string | number | boolean;
export type Verdict = 'off' | 'unknown' | 'silent' | 'frozen' | 'slow' | 'sometimes' | 'fine';
export interface Reading {
    way: string;
    tps: number;
    tps5: number | null;
    mean: number | null;
    median: number | null;
    p95: number | null;
    max: number | null;
    rate: number;
    counted: boolean;
    players: number | null;
    most: number | null;
    at: number;
}
/** One moment of the small chart and of a measurement. */
export interface Point {
    at: number;
    tps: number;
    ms: number | null;
    p95: number | null;
    players: number | null;
    memory: number;
    cpu: number;
}
export interface Part {
    id: string;
    name: string | null;
    ms: number;
    of: { name: string; ms: number }[];
}
/** What filled the ticks, as spark saw it. */
export interface Picture {
    seconds: number;
    ticks: number;
    tps: number;
    ms: number;
    max: number;
    players: number;
    chunks: number;
    entities: number | null;
    creatures: { name: string; many: number }[];
    from: number;
    to: number;
    parts: Part[];
}
export interface Reason {
    id: string;
    weight: number;
    about: Record<string, string | number>;
    to: string | null;
}
export interface Now {
    state: string;
    verdict: Verdict;
    reading: Reading | null;
    usual: number | null;
    use: { up: number; memory: number; memory_limit: number; cpu: number; cpu_limit: number; disk: number; disk_limit: number };
    software: { id: string; version: string | null; more: string | null };
    heap: number | null;
    java: number | null;
    ring: Point[];
    causes: Reason[];
    ideas: Reason[];
    picture: { status: string; note: string | null; until: number; at: number; fresh: boolean; data: Picture | null };
    closer: { can: boolean; may: boolean; plan: boolean };
}
export interface Row {
    id: string;
    group: string;
    type: 'whole' | 'real' | 'switch' | 'choice';
    file: string;
    place: string;
    value: Value;
    usual: Value;
    advice: Value | null;
    min: number | null;
    max: number | null;
    choices: string[];
}
export interface Changed {
    id: number;
    by: string;
    kind: 'settings' | 'start';
    status: 'done' | 'back';
    at: string;
    values: Record<string, { was: Value; to: Value }>;
    set: string | null;
}
export interface Sheet {
    rows: Row[];
    marks: Record<string, string>;
    closed: Record<string, string>;
    verdict: Verdict;
    closer: boolean;
    sets: Record<string, Record<string, Value>>;
    writes: boolean;
    software: string;
    start: { way: 'variable' | 'file' | 'closed'; open: boolean; flags: string | null; collector: string | null; java: number | null; heap: number | null; memory: number; sets: Record<string, string> };
    changes: Changed[];
}
export interface Middle {
    tps: number | null;
    ms: number | null;
    p95: number | null;
    players: number | null;
    memory: number | null;
    cpu: number | null;
    count: number;
}
export interface Measured {
    id: number;
    at: number;
    minutes: number;
    status: 'running' | 'done' | 'failed';
    by: string;
    note: string | null;
    samples: Point[];
}
export interface Comparison {
    may: boolean;
    measures: Measured[];
    pair: { before: number; after: number; one: Middle; two: Middle; result: 'better' | 'worse' | 'same' | 'few'; by: string | null; crowd: boolean; changes: Pick<Changed, 'kind' | 'set' | 'status' | 'values'>[] } | null;
}
export interface Same {
    tag: string;
    slow: number;
    all: number;
    fine: number;
    others: number;
    more?: { now?: number; usual?: number; at?: number };
}
export interface Slow {
    id: number;
    at: number;
    until: number;
    times: number;
    tps: number | null;
    behind: number | null;
    picture: boolean;
}
export interface Watched {
    on: boolean;
    closer: boolean;
    asked: number;
    open: boolean;
    plan: boolean;
    may: boolean;
    days: number;
    every: number;
    now: number;
    line: { at: number; ms: number | null; tps: number }[];
    moments: Slow[];
    same: Same[];
}
export interface Moment {
    id: number;
    at: number;
    until: number;
    times: number;
    span: number;
    silent: boolean;
    behind: number | null;
    tps: number | null;
    ms: number | null;
    p95: number | null;
    max: number | null;
    players: number | null;
    memory: number;
    memory_limit: number;
    cpu: number;
    cpu_limit: number;
    tags: string[];
    lines: { at: number; text: string }[] | null;
    picture: Picture | null;
}

/** The word a refusal of ours carries. */
export const stopOf = (error: unknown) => (error as { response?: { data?: { stop?: string } } } | null)?.response?.data?.stop;
export const aboutOf = (error: unknown) => (error as { response?: { data?: { about?: Record<string, string | number> } } } | null)?.response?.data?.about ?? {};

export function useApi() {
    const server = useCurrentServerRequired();
    const uuid = server.attributes.uuid;
    const base = `/api/client/servers/${uuid}/extensions/lag`;
    const client = useQueryClient();
    const key = (...name: (string | number)[]) => ['lag', uuid, ...name];
    return {
        uuid,
        key,
        client,
        /** Everything on the page may be old after a change. Whether the page is shown at all is not, and a noted moment stays as it was noted. */
        renew: () => client.invalidateQueries({ queryKey: ['lag', uuid], predicate: (query) => !['here', 'moment'].includes(String(query.queryKey[2])) }),
        get: async <T>(path: string, params?: object) => answered<T>((await http.get<T>(`${base}/${path}`, { params, timeout: 60_000 })).data),
        send: async <T>(method: 'post' | 'put' | 'delete', path: string, data?: unknown) => answered<T>((await http.request<T>({ method, url: `${base}/${path}`, data, timeout: 120_000 })).data),
        power: (signal: 'start' | 'restart') => http.post(`/api/client/servers/${uuid}/power`, { signal }),
    };
}
export type Api = ReturnType<typeof useApi>;

/** A part of the page: asked once, again after a while or on request, and never while nobody looks at the tab. */
export function useRead<T>(name: string, path: string, options: { every?: number | false | ((data: T | undefined) => number | false); enabled?: boolean; params?: object } = {}) {
    const api = useApi();
    const { every } = options;
    return useQuery<T, Error, T>({
        queryKey: api.key(name, path, JSON.stringify(options.params ?? {})),
        queryFn: () => api.get<T>(path, options.params),
        staleTime: 8000,
        retry: false,
        refetchInterval: typeof every === 'function' ? (query) => every(query.state.data) : (every ?? false),
        enabled: options.enabled ?? true,
        // What was there stays until the new is.
        placeholderData: ((before: unknown) => before) as never,
    });
}

export function useChange<T, V = void>(run: (api: Api, value: V) => Promise<T>, done?: (data: T, value: V) => void) {
    const api = useApi();
    return useMutation({
        mutationFn: (value: V) => run(api, value),
        onSuccess: (data, value) => {
            void api.renew();
            done?.(data, value);
        },
    });
}
