import { http } from '@pterodactyl/sdk';

export type Folder = 'plugins' | 'mods';
export type StepName = 'fetch' | 'check' | 'stop' | 'backup' | 'world' | 'swap' | 'install' | 'start' | 'watch';

/** A software in one version. Null where it is not known. */
export interface Thing {
    software: string | null;
    name: string | null;
    version: string | null;
    build: string | null;
}

export interface Change {
    id: number;
    kind: 'change' | 'back';
    status: 'running' | 'done' | 'failed' | 'cancelled';
    step: StepName;
    steps: StepName[];
    percent: number;
    note: string | null;
    from: Thing;
    to: Thing;
    by: string;
    /** The server had no file before. */
    first: boolean;
    at: string;
    finished: string | null;
    /** Where the world from before is kept, when the change moved it. */
    world: { action: 'carry' | 'keep' | 'fresh' | 'restore'; folder: string } | null;
    backup: boolean;
    cancel: boolean;
    cancelling: boolean;
}

export interface Offer {
    id: string;
    name: string;
    kind: 'game' | 'proxy';
    reachable: boolean;
}

export interface PageData {
    can_change: boolean;
    fits: boolean;
    software: Offer[];
    snapshots: boolean;
    /** Software the plan of this server does not allow. */
    barred: { id: string; name: string }[];
    /** False: the plan of this server allows finished versions and builds only. */
    experimental: boolean;
    backup: boolean;
    running: Change | null;
    back: Thing | null;
    history: Change[];
}

export interface Now extends Thing {
    state: 'known' | 'unknown' | 'none' | 'reading';
    jar: string | null;
    java: number | null;
}

export interface Versions {
    versions: { id: string; stable: boolean }[];
    suggest: string | null;
    old_since: string | null;
}

export interface Build {
    id: string;
    at: string | null;
    channel: 'stable' | 'beta' | 'alpha';
    changes: string[] | null;
}

export interface Plan {
    now: Now;
    to: Thing;
    running: boolean;
    worlds: 'fine' | 'newer' | 'older' | 'unknown';
    /** What happens to the world because the new software keeps it elsewhere. */
    world: 'carry' | 'keep' | 'apart' | 'restore' | null;
    /** Room for the copy of the world, in bytes. size null: too large to count now; free null: no limit. */
    space: { size: number | null; need: number | null; free: number | null; short: boolean } | null;
    addons: { folder: Folder; count: number; keep: 'same' | 'maybe' | 'lost' }[];
    backup: { possible: boolean; why: 'right' | 'off' | 'full' | 'soon' | null };
    stops: string[];
    rights: string[];
    /** Only for a change, not for the way back. */
    channel?: Build['channel'];
    java?: { needs: number; most: number | null; has: number | null; state: 'fine' | 'change' | 'missing' | 'new' | 'unknown'; label: string | null };
    egg?: { id: number; name: string; needed: boolean; move: boolean } | null;
    reinstall?: boolean;
    script?: string | null;
    size?: number | null;
}

/** A world that was put aside. needed: the way back brings it. */
export interface KeptWorld {
    name: string;
    why: 'before' | 'after';
    size: number | null;
    needed: boolean;
}

export interface Wish {
    software: string;
    version: string;
    build: string;
    egg?: boolean;
}

export interface Yes {
    backup: boolean;
    older: boolean;
    /** Start with a new world, where the old one cannot come along whole. */
    fresh?: boolean;
}

const at = (server: string, path = '') => `/api/client/servers/${server}/extensions/versions${path}`;
const part = encodeURIComponent;

export const api = {
    page: async (server: string) => (await http.get<PageData>(at(server))).data,
    now: async (server: string) => (await http.get<Now>(at(server, '/now'), { timeout: 60_000 })).data,
    versions: async (server: string, software: string) => (await http.get<Versions>(at(server, `/software/${software}`), { timeout: 60_000 })).data,
    builds: async (server: string, software: string, version: string) =>
        (await http.get<{ builds: Build[]; old_since: string | null }>(at(server, `/software/${software}/${part(version)}`), { timeout: 60_000 })).data,
    build: async (server: string, software: string, version: string, build: string) =>
        (await http.get<Build>(at(server, `/software/${software}/${part(version)}/${part(build)}`), { timeout: 60_000 })).data,
    plan: async (server: string, wish: Wish) => (await http.post<Plan>(at(server, '/plan'), wish, { timeout: 60_000 })).data,
    start: async (server: string, wish: Wish, yes: Yes) => (await http.post<{ running: Change }>(at(server, '/changes'), { ...wish, ...yes }, { timeout: 60_000 })).data,
    planBack: async (server: string) => (await http.get<Plan>(at(server, '/back'), { timeout: 60_000 })).data,
    back: async (server: string, yes: Yes) => (await http.post<{ running: Change }>(at(server, '/back'), yes, { timeout: 60_000 })).data,
    kept: async (server: string) => (await http.get<{ kept: KeptWorld[]; may: boolean }>(at(server, '/kept'), { timeout: 60_000 })).data,
    deleteKept: async (server: string, name: string) => (await http.delete(at(server, '/kept'), { data: { name }, timeout: 60_000 })).data,
    cancel: async (server: string) => (await http.post(at(server, '/cancel'))).data,
};

/** The word our own answers carry when something cannot be done; the languages have a sentence for each. */
export function stopOf(error: unknown): string | null {
    const stop = (error as { response?: { data?: { stop?: unknown } } } | null)?.response?.data?.stop;
    return typeof stop === 'string' ? stop : null;
}
