/**
 * Timing and size figures for a link tree (see useLinkTree), for people
 * planning an integration: how long the first call takes, how long a client
 * waits to drill down to the deepest data, and what the rest would cost.
 * Pure: takes the tree's nodes, returns numbers. Only links already called
 * have real timings; estimates for the rest use the average of those.
 */

export type StatsNode = {
    id: string;
    parentId: string | null;
    depth: number;
    link: { rel?: string | null; href: string } | null;
    run: {
        duration_ms: number | null;
        status_code: number | null;
        error: string | null;
        response_body: string | null;
    } | null;
    error: string;
    loading?: boolean;
    children: string[];
};

export type LinkTreeStats = {
    rootMs: number | null;
    rootBytes: number;
    /** links found in all responses so far */
    links: number;
    called: number;
    failed: number;
    /** callable links not called yet */
    pending: number;
    /** root + every called link, one after another */
    sequentialMs: number;
    /** slowest root-to-leaf chain of calls: the wait for the deepest data */
    path: { ms: number; calls: number; names: string[] };
    slowest: { name: string; ms: number } | null;
    avgMs: number | null;
    p95Ms: number | null;
    /** pending links at the average time */
    pendingEstimateMs: number | null;
    totalBytes: number;
    largest: { name: string; bytes: number } | null;
    maxDepth: number;
};

function bytes(text: string | null | undefined): number {
    return text ? new TextEncoder().encode(text).length : 0;
}

function nameOf(n: StatsNode): string {
    if (!n.link) {
        return 'first call';
    }

    return (
        n.link.rel ||
        n.link.href.split('?')[0].split('/').filter(Boolean).pop() ||
        n.link.href
    );
}

function failed(n: StatsNode): boolean {
    if (n.error) {
        return true;
    }

    if (!n.run) {
        return false;
    }

    const s = n.run.status_code ?? 0;

    return Boolean(n.run.error) || s < 200 || s >= 300;
}

export function linkTreeStats<T extends StatsNode>(
    nodes: Record<string, T>,
    isCallable: (n: T) => boolean,
): LinkTreeStats {
    const root = nodes.root;
    const linkNodes = Object.values(nodes).filter((n) => n.link);
    const calledNodes = linkNodes.filter((n) => n.run);
    const times = calledNodes
        .map((n) => n.run!.duration_ms)
        .filter((ms): ms is number => typeof ms === 'number')
        .sort((a, b) => a - b);
    const rootMs = root?.run?.duration_ms ?? null;
    const sum = times.reduce((a, b) => a + b, 0);
    const avgMs = times.length ? Math.round(sum / times.length) : null;
    const p95Ms = times.length
        ? times[Math.min(times.length - 1, Math.ceil(times.length * 0.95) - 1)]
        : null;
    const pending = linkNodes.filter(
        (n) => !n.run && !n.loading && isCallable(n),
    ).length;

    // slowest chain: a client must wait for each call before it has the next link
    const walk = (id: string): { ms: number; names: string[] } => {
        const n = nodes[id];

        if (!n) {
            return { ms: 0, names: [] };
        }

        const own = n.run?.duration_ms ?? 0;
        let best = { ms: 0, names: [] as string[] };

        for (const child of n.children) {
            if (!nodes[child]?.run) {
                continue;
            }

            const sub = walk(child);

            if (sub.ms > best.ms) {
                best = sub;
            }
        }

        return { ms: own + best.ms, names: [nameOf(n), ...best.names] };
    };
    const chain = root ? walk('root') : { ms: 0, names: [] };

    let slowest: LinkTreeStats['slowest'] = null;
    let largest: LinkTreeStats['largest'] = null;
    let totalBytes = 0;

    for (const n of [root, ...calledNodes]) {
        if (!n?.run) {
            continue;
        }

        const size = bytes(n.run.response_body);
        totalBytes += size;

        if (n.link && (!largest || size > largest.bytes)) {
            largest = { name: nameOf(n), bytes: size };
        }

        const ms = n.run.duration_ms;

        if (n.link && typeof ms === 'number' && (!slowest || ms > slowest.ms)) {
            slowest = { name: nameOf(n), ms };
        }
    }

    return {
        rootMs,
        rootBytes: bytes(root?.run?.response_body),
        links: linkNodes.length,
        called: calledNodes.length,
        failed: [root, ...calledNodes].filter((n) => n && failed(n)).length,
        pending,
        sequentialMs: (rootMs ?? 0) + sum,
        path: {
            ms: chain.ms,
            calls: chain.names.length,
            names: chain.names,
        },
        slowest,
        avgMs,
        p95Ms,
        pendingEstimateMs: avgMs === null ? null : pending * avgMs,
        totalBytes,
        largest,
        maxDepth: Math.max(0, ...calledNodes.map((n) => n.depth)),
    };
}

export function formatMs(ms: number | null): string {
    if (ms === null) {
        return '—';
    }

    return ms < 1000
        ? `${Math.round(ms)} ms`
        : `${(ms / 1000).toFixed(ms < 10000 ? 2 : 1)} s`;
}

export function formatBytes(n: number): string {
    if (n < 1024) {
        return `${n} B`;
    }

    return n < 1024 * 1024
        ? `${(n / 1024).toFixed(1)} KB`
        : `${(n / 1024 / 1024).toFixed(2)} MB`;
}
