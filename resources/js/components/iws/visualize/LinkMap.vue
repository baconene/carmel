<script setup lang="ts">
import {
    ChevronDown,
    ExternalLink,
    Loader2,
    Maximize2,
    Minimize2,
    Minus,
    Network,
    Play,
    Plus,
    Scan,
    Timer,
    X,
} from '@lucide/vue';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    reactive,
    ref,
    watch,
} from 'vue';
import { Button } from '@/components/ui/button';
import { isCallable, linkLabel, useLinkTree } from '@/composables/useLinkTree';
import type { LinkNode } from '@/composables/useLinkTree';
import { formatBytes, formatMs, linkTreeStats } from '@/lib/linkTreeStats';
import {
    displayValue,
    findCollections,
    isLookup,
    parseBody,
    summaryFields,
} from '@/lib/responseAnalysis';

/**
 * Map of the link tree: the run on the left, each link to its right, each
 * called link's own links further right. Entity cards (ERD style) show the
 * link, its call status and a few attributes. Drag to pan, pinch or scroll
 * to zoom, Fit to see everything, Full screen to navigate a big tree.
 */
const props = defineProps<{ title: string }>();

const tree = useLinkTree();

// ---- layout (left to right tree) -----------------------------------------
const NODE_W = 232;
const COL_GAP = 84;
const ROW_GAP = 18;
const HEADER_H = 44;
const ROW_H = 18;

type Box = { x: number; y: number; h: number };

function statusOf(
    n: LinkNode,
): 'root' | 'idle' | 'loading' | 'ok' | 'warn' | 'bad' | 'blocked' {
    if (!n.link) {
        return 'root';
    }

    if (n.loading) {
        return 'loading';
    }

    if (n.error || n.run?.error) {
        return 'bad';
    }

    if (n.run) {
        const s = n.run.status_code ?? 0;

        return s >= 200 && s < 300
            ? 'ok'
            : s >= 400 && s < 500
              ? 'warn'
              : 'bad';
    }

    return isCallable(n.link) ? 'idle' : 'blocked';
}

function short(v: unknown, max = 26): string {
    const text = displayValue(v);

    return text.length > max ? `${text.slice(0, max - 1)}…` : text;
}

/** ERD-style attribute rows for a card. */
function attributes(n: LinkNode): string[] {
    if (n.error) {
        return [short(n.error, 34)];
    }

    if (n.run) {
        const data = parseBody(
            n.run.response_body,
            n.run.response_headers?.['content-type'] ?? '',
        );
        const rows = summaryFields(data)
            .slice(0, 3)
            .map((f) => `${f.path.split('.').pop()}: ${short(f.value, 18)}`);
        const lists = findCollections(data)
            .filter((c) => !isLookup(c))
            .slice(0, 2)
            .map((c) => `${c.path.split('.').pop()}: ${c.rows.length} rows`);
        const out = [...rows, ...lists];

        if (!out.length && n.run.error) {
            out.push(short(n.run.error, 34));
        }

        return out.slice(0, 5);
    }

    if (n.link) {
        const ids = Object.entries(n.link.fields)
            .filter(([, v]) => v !== '')
            .slice(0, 3)
            .map(([k, v]) => `${k}: ${short(v, 18)}`);

        return ids.length ? ids : [short(n.link.href.split('?')[0], 34)];
    }

    return [];
}

const cards = computed(() => {
    const out: Record<string, { node: LinkNode; attrs: string[] }> = {};

    for (const n of Object.values(tree.nodes)) {
        out[n.id] = { node: n, attrs: attributes(n) };
    }

    return out;
});

const layout = computed(() => {
    const boxes: Record<string, Box> = {};
    let cursor = 0;

    const place = (id: string): Box | null => {
        const card = cards.value[id];

        if (!card) {
            return null;
        }

        const h = HEADER_H + Math.max(card.attrs.length, 1) * ROW_H + 10;
        const x = card.node.depth * (NODE_W + COL_GAP);
        const kids = card.node.children
            .map(place)
            .filter((b): b is Box => b !== null);
        let y: number;

        if (kids.length) {
            const top = kids[0].y + kids[0].h / 2;
            const bottom =
                kids[kids.length - 1].y + kids[kids.length - 1].h / 2;
            y = (top + bottom) / 2 - h / 2;
            cursor = Math.max(cursor, y + h + ROW_GAP);
        } else {
            y = cursor;
            cursor += h + ROW_GAP;
        }

        boxes[id] = { x, y, h };

        return boxes[id];
    };

    place('root');

    // the root can sit above the first leaf: shift so nothing is negative
    const minY = Math.min(0, ...Object.values(boxes).map((b) => b.y));

    if (minY < 0) {
        Object.values(boxes).forEach((b) => (b.y -= minY));
    }

    const width = Math.max(
        ...Object.values(boxes).map((b) => b.x + NODE_W),
        NODE_W,
    );
    const height = Math.max(...Object.values(boxes).map((b) => b.y + b.h), 0);

    return { boxes, width, height };
});

const edges = computed(() =>
    Object.values(tree.nodes)
        .filter(
            (n) =>
                n.parentId &&
                layout.value.boxes[n.parentId] &&
                layout.value.boxes[n.id],
        )
        .map((n) => {
            const a = layout.value.boxes[n.parentId!];
            const b = layout.value.boxes[n.id];
            const x1 = a.x + NODE_W;
            const y1 = a.y + a.h / 2;
            const x2 = b.x;
            const y2 = b.y + b.h / 2;
            const c = COL_GAP / 2;

            return {
                id: n.id,
                d: `M ${x1} ${y1} C ${x1 + c} ${y1}, ${x2 - c} ${y2}, ${x2} ${y2}`,
                status: statusOf(n),
                // HTTP method, drawn just above the flat end of the line,
                // where sibling lines are a card apart
                method: (n.link?.method ?? '').toUpperCase(),
                labelX: x2 - c / 2,
                labelY: y2 - 6,
            };
        }),
);

const counts = computed(() => {
    const all = Object.values(tree.nodes).filter((n) => n.link);

    return {
        links: all.length,
        called: all.filter((n) => n.run).length,
    };
});

// ---- response statistics (top-left panel) ------------------------------------
const stats = computed(() =>
    linkTreeStats(tree.nodes, (n) => (n.link ? isCallable(n.link) : false)),
);
const showStats = ref(true);

// ---- pan & zoom ------------------------------------------------------------
const viewport = ref<HTMLElement | null>(null);
const view = reactive({ x: 16, y: 16, scale: 1 });
const userMoved = ref(false);
const pointers = new Map<number, { x: number; y: number }>();
let gesture: {
    startX: number;
    startY: number;
    viewX: number;
    viewY: number;
    scale: number;
    dist: number;
    midX: number;
    midY: number;
    moved: boolean;
} | null = null;

function clampScale(s: number): number {
    return Math.min(2.5, Math.max(0.15, s));
}

function zoomAt(px: number, py: number, next: number) {
    const s = clampScale(next);
    // keep the point under the finger/cursor still
    view.x = px - ((px - view.x) * s) / view.scale;
    view.y = py - ((py - view.y) * s) / view.scale;
    view.scale = s;
}

function local(e: { clientX: number; clientY: number }) {
    const r = viewport.value!.getBoundingClientRect();

    return { x: e.clientX - r.left, y: e.clientY - r.top };
}

function startGesture() {
    const pts = [...pointers.values()];
    const [a, b] = pts;

    gesture = {
        startX: a.x,
        startY: a.y,
        viewX: view.x,
        viewY: view.y,
        scale: view.scale,
        dist: b ? Math.hypot(a.x - b.x, a.y - b.y) : 0,
        midX: b ? (a.x + b.x) / 2 : a.x,
        midY: b ? (a.y + b.y) / 2 : a.y,
        moved: gesture?.moved ?? false,
    };
}

// the card a tap started on (pointer capture retargets later events to the viewport)
let tapNode: string | null = null;

function onPointerDown(e: PointerEvent) {
    if (pointers.size === 0) {
        tapNode =
            (e.target as HTMLElement | null)?.closest<HTMLElement>(
                '[data-node]',
            )?.dataset.node ?? null;
    }

    viewport.value?.setPointerCapture(e.pointerId);
    pointers.set(e.pointerId, local(e));
    startGesture();
}

function onPointerMove(e: PointerEvent) {
    if (!pointers.has(e.pointerId) || !gesture) {
        return;
    }

    pointers.set(e.pointerId, local(e));
    const pts = [...pointers.values()];

    if (pts.length >= 2 && gesture.dist > 0) {
        const [a, b] = pts;
        const dist = Math.hypot(a.x - b.x, a.y - b.y);
        const midX = (a.x + b.x) / 2;
        const midY = (a.y + b.y) / 2;
        const s = clampScale((gesture.scale * dist) / gesture.dist);
        // zoom around the pinch centre, and follow it as it moves
        view.scale = s;
        view.x = midX - ((gesture.midX - gesture.viewX) * s) / gesture.scale;
        view.y = midY - ((gesture.midY - gesture.viewY) * s) / gesture.scale;
        gesture.moved = true;
        userMoved.value = true;

        return;
    }

    const dx = pts[0].x - gesture.startX;
    const dy = pts[0].y - gesture.startY;

    if (gesture.moved || Math.hypot(dx, dy) > 6) {
        gesture.moved = true;
        userMoved.value = true;
        view.x = gesture.viewX + dx;
        view.y = gesture.viewY + dy;
    }
}

function onPointerUp(e: PointerEvent) {
    const wasTap = gesture && !gesture.moved && pointers.size === 1;
    pointers.delete(e.pointerId);

    if (wasTap) {
        selected.value = tapNode;
    }

    if (pointers.size) {
        startGesture();
    } else {
        gesture = null;
    }
}

function onWheel(e: WheelEvent) {
    const p = local(e);
    userMoved.value = true;
    zoomAt(p.x, p.y, view.scale * Math.exp(-e.deltaY * 0.0015));
}

function zoomBy(factor: number) {
    const r = viewport.value?.getBoundingClientRect();

    if (r) {
        userMoved.value = true;
        zoomAt(r.width / 2, r.height / 2, view.scale * factor);
    }
}

function fit() {
    const r = viewport.value?.getBoundingClientRect();

    if (!r || !r.width) {
        return;
    }

    const pad = 24;
    const { width, height } = layout.value;
    const s = clampScale(
        Math.min(
            (r.width - pad * 2) / width,
            (r.height - pad * 2) / Math.max(height, 1),
            1.1,
        ),
    );
    view.scale = s;
    view.x = (r.width - width * s) / 2;
    view.y = (r.height - height * s) / 2;
    userMoved.value = false;
}

// keep everything in view as the tree grows, until you pan or zoom yourself
watch(
    () => [layout.value.width, layout.value.height],
    () => nextTick(() => !userMoved.value && fit()),
);

// ---- full screen -----------------------------------------------------------
const container = ref<HTMLElement | null>(null);
const expanded = ref(false);

async function toggleFullscreen() {
    if (expanded.value) {
        expanded.value = false;

        if (document.fullscreenElement) {
            await document.exitFullscreen().catch(() => {});
        }
    } else {
        expanded.value = true;
        // the real Fullscreen API where there is one; the fixed overlay covers the rest (iPhone)
        await container.value?.requestFullscreen?.().catch(() => {});
    }

    await nextTick();
    fit();
}

function onFullscreenChange() {
    if (!document.fullscreenElement && expanded.value) {
        expanded.value = false;
        nextTick(fit);
    }
}

function onKey(e: KeyboardEvent) {
    if (e.key === 'Escape' && expanded.value && !document.fullscreenElement) {
        expanded.value = false;
        nextTick(fit);
    }
}

let resize: ResizeObserver | null = null;

onMounted(() => {
    document.addEventListener('fullscreenchange', onFullscreenChange);
    window.addEventListener('keydown', onKey);
    resize = new ResizeObserver(() => !userMoved.value && fit());

    if (viewport.value) {
        resize.observe(viewport.value);
    }

    nextTick(fit);
});

onBeforeUnmount(() => {
    document.removeEventListener('fullscreenchange', onFullscreenChange);
    window.removeEventListener('keydown', onKey);
    resize?.disconnect();
});

// ---- selection & actions ---------------------------------------------------
const selected = ref<string | null>(null);
const selectedNode = computed(() =>
    selected.value ? (tree.nodes[selected.value] ?? null) : null,
);
const selectedCallableKids = computed(
    () =>
        (selectedNode.value?.children ?? [])
            .map((id) => tree.nodes[id])
            .filter((n) => n?.link && isCallable(n.link) && !n.run).length,
);
const callingKids = ref(false);

async function callKids() {
    if (!selected.value) {
        return;
    }

    callingKids.value = true;

    try {
        await tree.callChildren(selected.value);
    } finally {
        callingKids.value = false;
    }
}

async function showInList() {
    const id = selected.value;

    if (expanded.value) {
        await toggleFullscreen();
    }

    document
        .getElementById(`link-${id}`)
        ?.scrollIntoView({ behavior: 'smooth', block: 'start' });
}

function name(n: LinkNode): string {
    return n.link ? linkLabel(n.link).name : props.title;
}

const BORDER: Record<string, string> = {
    root: 'border-primary',
    idle: 'border-dashed border-muted-foreground/50',
    loading: 'border-sky-500 animate-pulse',
    ok: 'border-emerald-500',
    warn: 'border-amber-500',
    bad: 'border-red-500',
    blocked: 'border-dotted border-muted-foreground/30 opacity-60',
};
const HEAD: Record<string, string> = {
    root: 'bg-primary/15',
    idle: 'bg-muted/40',
    loading: 'bg-sky-500/15',
    ok: 'bg-emerald-500/15',
    warn: 'bg-amber-500/15',
    bad: 'bg-red-500/15',
    blocked: 'bg-muted/20',
};
const STROKE: Record<string, string> = {
    root: 'stroke-primary',
    idle: 'stroke-muted-foreground/40',
    loading: 'stroke-sky-500',
    ok: 'stroke-emerald-500',
    warn: 'stroke-amber-500',
    bad: 'stroke-red-500',
    blocked: 'stroke-muted-foreground/25',
};
const FILL: Record<string, string> = {
    root: 'fill-primary',
    idle: 'fill-muted-foreground',
    loading: 'fill-sky-500',
    ok: 'fill-emerald-500',
    warn: 'fill-amber-500',
    bad: 'fill-red-500',
    blocked: 'fill-muted-foreground/60',
};
</script>

<template>
    <section
        v-if="counts.links"
        ref="container"
        class="flex flex-col overflow-hidden border bg-card"
        :class="
            expanded
                ? 'fixed inset-0 z-50 rounded-none bg-background'
                : 'rounded-lg'
        "
    >
        <div class="flex flex-wrap items-center gap-2 border-b px-3 py-2">
            <h2 class="flex items-center gap-1.5 text-sm font-medium">
                <Network class="size-4" /> Link map
            </h2>
            <span class="text-xs text-muted-foreground"
                >{{ counts.called }}/{{ counts.links }} links called</span
            >
            <div class="ml-auto flex items-center gap-1">
                <Button
                    variant="ghost"
                    size="icon"
                    class="size-8"
                    title="Zoom out"
                    @click="zoomBy(1 / 1.25)"
                    ><Minus
                /></Button>
                <Button
                    variant="ghost"
                    size="icon"
                    class="size-8"
                    title="Zoom in"
                    @click="zoomBy(1.25)"
                    ><Plus
                /></Button>
                <Button
                    variant="ghost"
                    size="sm"
                    class="h-8"
                    title="Fit the whole map"
                    @click="fit"
                    ><Scan /> Fit</Button
                >
                <Button
                    variant="outline"
                    size="sm"
                    class="h-8"
                    :title="expanded ? 'Exit full screen' : 'Full screen'"
                    @click="toggleFullscreen"
                >
                    <Minimize2 v-if="expanded" />
                    <Maximize2 v-else />
                    {{ expanded ? 'Exit' : 'Full screen' }}
                </Button>
            </div>
        </div>

        <div
            class="relative"
            :class="expanded ? 'min-h-0 flex-1' : 'h-[26rem]'"
        >
            <div
                ref="viewport"
                class="absolute inset-0 cursor-grab touch-none overflow-hidden select-none active:cursor-grabbing"
                style="
                    background-image: radial-gradient(
                        circle,
                        color-mix(in oklab, currentColor 12%, transparent) 1px,
                        transparent 1px
                    );
                    background-size: 20px 20px;
                "
                @pointerdown="onPointerDown"
                @pointermove="onPointerMove"
                @pointerup="onPointerUp"
                @pointercancel="onPointerUp"
                @wheel.prevent="onWheel"
            >
                <div
                    class="absolute top-0 left-0 origin-top-left"
                    :style="{
                        transform: `translate(${view.x}px, ${view.y}px) scale(${view.scale})`,
                        width: `${layout.width}px`,
                        height: `${layout.height}px`,
                    }"
                >
                    <svg
                        class="pointer-events-none absolute inset-0 overflow-visible"
                        :width="layout.width"
                        :height="layout.height"
                    >
                        <path
                            v-for="e in edges"
                            :key="e.id"
                            :d="e.d"
                            fill="none"
                            stroke-width="2"
                            :class="STROKE[e.status]"
                            :stroke-dasharray="
                                e.status === 'idle' || e.status === 'blocked'
                                    ? '5 5'
                                    : undefined
                            "
                        />
                        <template v-for="e in edges" :key="`m-${e.id}`">
                            <text
                                v-if="e.method"
                                :x="e.labelX"
                                :y="e.labelY"
                                text-anchor="middle"
                                class="stroke-card font-mono text-[10px] font-semibold"
                                :class="FILL[e.status]"
                                stroke-width="4"
                                paint-order="stroke"
                                stroke-linejoin="round"
                            >
                                {{ e.method }}
                            </text>
                        </template>
                    </svg>

                    <div
                        v-for="(box, id) in layout.boxes"
                        :key="id"
                        :data-node="id"
                        class="absolute overflow-hidden rounded-md border-2 bg-card text-left shadow-sm transition-shadow"
                        :class="[
                            BORDER[statusOf(cards[id].node)],
                            selected === id ? 'ring-4 ring-primary/40' : '',
                        ]"
                        :style="{
                            left: `${box.x}px`,
                            top: `${box.y}px`,
                            width: `${NODE_W}px`,
                            height: `${box.h}px`,
                        }"
                    >
                        <div
                            class="flex items-center gap-1.5 border-b px-2 py-1.5"
                            :class="HEAD[statusOf(cards[id].node)]"
                            :style="{ height: `${HEADER_H - 8}px` }"
                        >
                            <span class="truncate text-[13px] font-semibold">{{
                                name(cards[id].node)
                            }}</span>
                            <span
                                v-if="cards[id].node.link"
                                class="rounded border px-1 font-mono text-[9px] text-muted-foreground"
                                >{{ cards[id].node.link!.method }}</span
                            >
                            <span
                                class="ml-auto flex items-center gap-1 font-mono text-[10px]"
                            >
                                <Loader2
                                    v-if="cards[id].node.loading"
                                    class="size-3 animate-spin"
                                />
                                <template v-else-if="cards[id].node.run">
                                    {{ cards[id].node.run!.status_code ?? '—' }}
                                    <span class="text-muted-foreground"
                                        >{{
                                            cards[id].node.run!.duration_ms
                                        }}ms</span
                                    >
                                </template>
                                <span
                                    v-else-if="
                                        statusOf(cards[id].node) === 'blocked'
                                    "
                                    class="text-muted-foreground"
                                    >writes</span
                                >
                                <span v-else class="text-muted-foreground"
                                    >not called</span
                                >
                            </span>
                        </div>
                        <ul
                            class="px-2 pt-1 font-mono text-[11px] leading-[18px]"
                        >
                            <li
                                v-for="(a, i) in cards[id].attrs"
                                :key="i"
                                class="truncate"
                                :class="
                                    i === 0 && cards[id].node.error
                                        ? 'text-red-500'
                                        : 'text-muted-foreground'
                                "
                            >
                                {{ a }}
                            </li>
                        </ul>
                    </div>
                </div>
            </div>

            <!-- response statistics: what an integration waits for -->
            <div
                class="absolute top-2 left-2 z-10 w-[17.5rem] max-w-[calc(100%-1rem)] rounded-lg border bg-background/95 text-xs shadow-lg backdrop-blur"
            >
                <button
                    type="button"
                    class="flex w-full items-center gap-2 px-3 py-2 text-left"
                    :aria-expanded="showStats"
                    @click="showStats = !showStats"
                >
                    <Timer class="size-3.5 shrink-0 text-muted-foreground" />
                    <span class="font-medium">Response stats</span>
                    <span
                        class="ml-auto font-mono text-muted-foreground tabular-nums"
                        :title="'Slowest drill-down path'"
                        >{{ formatMs(stats.path.ms) }}</span
                    >
                    <ChevronDown
                        class="size-3.5 shrink-0 text-muted-foreground transition-transform"
                        :class="showStats ? 'rotate-180' : ''"
                    />
                </button>
                <dl
                    v-if="showStats"
                    class="grid grid-cols-[auto_minmax(0,1fr)] gap-x-3 gap-y-1.5 border-t px-3 py-2"
                >
                    <dt class="text-muted-foreground">First call</dt>
                    <dd class="text-right font-mono tabular-nums">
                        {{ formatMs(stats.rootMs) }}
                        <span class="text-muted-foreground"
                            >· {{ formatBytes(stats.rootBytes) }}</span
                        >
                    </dd>

                    <dt class="text-muted-foreground">Deepest drill-down</dt>
                    <dd class="text-right font-mono font-semibold tabular-nums">
                        {{ formatMs(stats.path.ms) }}
                        <span class="font-normal text-muted-foreground"
                            >· {{ stats.path.calls }} call{{
                                stats.path.calls === 1 ? '' : 's'
                            }}</span
                        >
                    </dd>
                    <dd
                        v-if="stats.path.calls > 1"
                        class="col-span-2 -mt-1 truncate text-[11px] text-muted-foreground"
                        :title="stats.path.names.join(' → ')"
                    >
                        {{ stats.path.names.join(' → ') }}
                    </dd>

                    <dt class="text-muted-foreground">All calls in a row</dt>
                    <dd class="text-right font-mono tabular-nums">
                        {{ formatMs(stats.sequentialMs) }}
                        <span class="text-muted-foreground"
                            >· {{ stats.called + 1 }}</span
                        >
                    </dd>

                    <template v-if="stats.called">
                        <dt class="text-muted-foreground">Link avg / p95</dt>
                        <dd class="text-right font-mono tabular-nums">
                            {{ formatMs(stats.avgMs) }} /
                            {{ formatMs(stats.p95Ms) }}
                        </dd>

                        <dt class="text-muted-foreground">Slowest link</dt>
                        <dd
                            class="truncate text-right font-mono tabular-nums"
                            :title="stats.slowest?.name"
                        >
                            {{ stats.slowest?.name }}
                            {{ formatMs(stats.slowest?.ms ?? null) }}
                        </dd>
                    </template>

                    <dt class="text-muted-foreground">Not called yet</dt>
                    <dd class="text-right font-mono tabular-nums">
                        {{ stats.pending }}
                        <span
                            v-if="
                                stats.pending &&
                                stats.pendingEstimateMs !== null
                            "
                            class="text-muted-foreground"
                            >· ~{{ formatMs(stats.pendingEstimateMs) }}</span
                        >
                    </dd>

                    <dt class="text-muted-foreground">Failed</dt>
                    <dd
                        class="text-right font-mono tabular-nums"
                        :class="stats.failed ? 'text-red-500' : ''"
                    >
                        {{ stats.failed }} of {{ stats.called + 1 }}
                    </dd>

                    <dt class="text-muted-foreground">Data received</dt>
                    <dd class="text-right font-mono tabular-nums">
                        {{ formatBytes(stats.totalBytes) }}
                    </dd>

                    <dt class="text-muted-foreground">Depth reached</dt>
                    <dd class="text-right font-mono tabular-nums">
                        {{ stats.maxDepth }}
                    </dd>

                    <dd
                        class="col-span-2 border-t pt-1.5 text-[11px] leading-snug text-muted-foreground"
                    >
                        Deepest drill-down is the slowest chain from the first
                        call: each call must finish before its links exist.
                        Times are this tool's round trips.
                    </dd>
                </dl>
            </div>

            <!-- what you can do with the tapped card -->
            <div
                v-if="selectedNode"
                class="absolute inset-x-2 bottom-2 flex flex-wrap items-center gap-2 rounded-lg border bg-background/95 p-2 shadow-lg backdrop-blur"
            >
                <span
                    class="min-w-0 basis-full truncate text-sm font-medium sm:flex-1 sm:basis-auto"
                    >{{ name(selectedNode) }}</span
                >
                <Button
                    v-if="selectedNode.link && isCallable(selectedNode.link)"
                    size="sm"
                    variant="outline"
                    :disabled="selectedNode.loading"
                    @click="tree.call(selectedNode.id)"
                >
                    <Loader2 v-if="selectedNode.loading" class="animate-spin" />
                    <Play v-else />
                    {{ selectedNode.run ? 'Call again' : 'Call' }}
                </Button>
                <Button
                    v-if="selectedCallableKids"
                    size="sm"
                    :disabled="callingKids"
                    @click="callKids"
                >
                    <Loader2 v-if="callingKids" class="animate-spin" />
                    <Play v-else />
                    Call {{ selectedCallableKids }} child link{{
                        selectedCallableKids === 1 ? '' : 's'
                    }}
                </Button>
                <Button
                    v-if="selectedNode.run && selectedNode.link"
                    as="a"
                    size="sm"
                    variant="ghost"
                    :href="`/tools/iws-tester/runs/${selectedNode.run.id}/visualize`"
                    target="_blank"
                    rel="noopener"
                    ><ExternalLink /> Open</Button
                >
                <Button
                    v-if="selectedNode.link"
                    size="sm"
                    variant="ghost"
                    @click="showInList"
                    >Show in list</Button
                >
                <Button
                    size="icon"
                    variant="ghost"
                    class="size-8"
                    aria-label="Close"
                    @click="selected = null"
                    ><X
                /></Button>
            </div>
        </div>
    </section>
</template>
