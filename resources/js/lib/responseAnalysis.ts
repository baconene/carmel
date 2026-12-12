/**
 * Works out how to show an IWS response visually, without knowing the
 * service: which lists it holds (tables), which fields are dates (timeline),
 * which are categories (breakdowns), and which arrays are code lookups
 * (e.g. C1-CustomerActivityHistory's interactionTypes: "BL  " -> "Bill").
 */

export type Row = Record<string, unknown>;

export type Collection = {
    /** dotted path to the array, e.g. "interactions" or "output.billData" */
    path: string;
    rows: Row[];
    /** rows flattened to scalar columns ("navigationInfo.navigationType") */
    flat: Record<string, unknown>[];
    columns: string[];
    dateColumn: string | null;
    categoryColumns: string[];
    titleColumn: string | null;
    detailColumns: string[];
    badgeColumn: string | null;
};

export type SummaryField = { path: string; value: unknown };

const MAX_DEPTH = 8;

export function isPlainObject(v: unknown): v is Row {
    return typeof v === 'object' && v !== null && !Array.isArray(v);
}

export function isDateLike(v: unknown): boolean {
    return (
        typeof v === 'string' &&
        /^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}|$)/.test(v.trim())
    );
}

/** JSON first; XML (OUAF SOAP / XML REST) is turned into a plain object. */
export function parseBody(
    body: string | null | undefined,
    contentType = '',
): unknown {
    const text = (body ?? '').replace(/^﻿/, '').trim();

    if (text === '') {
        return null;
    }

    if (contentType.includes('json') || /^[[{]/.test(text)) {
        try {
            return JSON.parse(text);
        } catch {
            // fall through
        }
    }

    if (text.startsWith('<') && typeof DOMParser !== 'undefined') {
        const doc = new DOMParser().parseFromString(text, 'application/xml');

        if (!doc.querySelector('parsererror') && doc.documentElement) {
            return {
                [localName(doc.documentElement)]: xmlToValue(
                    doc.documentElement,
                ),
            };
        }
    }

    return null;
}

function localName(el: Element): string {
    return el.localName || el.nodeName.replace(/^.*:/, '');
}

function xmlToValue(el: Element): unknown {
    const children = Array.from(el.children);

    if (children.length === 0) {
        return el.textContent?.trim() ?? '';
    }

    const out: Row = {};

    for (const child of children) {
        const key = localName(child);
        const value = xmlToValue(child);

        if (key in out) {
            const existing = out[key];
            out[key] = Array.isArray(existing)
                ? [...existing, value]
                : [existing, value];
        } else {
            out[key] = value;
        }
    }

    return out;
}

/** Scalar values outside lists (accountId, hasMore, totalNumberOfRecords…). */
export function summaryFields(data: unknown): SummaryField[] {
    const out: SummaryField[] = [];

    const walk = (value: unknown, path: string, depth: number) => {
        if (!isPlainObject(value) || depth > 3) {
            return;
        }

        for (const [key, child] of Object.entries(value)) {
            const childPath = path ? `${path}.${key}` : key;

            if (isPlainObject(child)) {
                walk(child, childPath, depth + 1);
            } else if (!Array.isArray(child)) {
                out.push({ path: childPath, value: child });
            }
        }
    };

    walk(data, '', 0);

    return out;
}

/** Every array of objects in the response, largest first. */
export function findCollections(data: unknown): Collection[] {
    const found: { path: string; rows: Row[] }[] = [];

    const walk = (value: unknown, path: string, depth: number) => {
        if (depth > MAX_DEPTH) {
            return;
        }

        if (Array.isArray(value)) {
            const rows = value.filter(isPlainObject);

            if (rows.length > 0) {
                found.push({ path: path || '(root)', rows });
            }

            value.forEach((item) => walk(item, path, depth + 1));

            return;
        }

        if (isPlainObject(value)) {
            for (const [key, child] of Object.entries(value)) {
                walk(child, path ? `${path}.${key}` : key, depth + 1);
            }
        }
    };

    walk(data, '', 0);

    // the same path can repeat (an array inside each row): merge them
    const merged = new Map<string, Row[]>();

    for (const { path, rows } of found) {
        merged.set(path, [...(merged.get(path) ?? []), ...rows]);
    }

    return [...merged.entries()]
        .map(([path, rows]) => describe(path, rows))
        .sort((a, b) => b.rows.length - a.rows.length);
}

export function flattenRow(
    row: Row,
    prefix = '',
    depth = 0,
): Record<string, unknown> {
    const out: Record<string, unknown> = {};

    for (const [key, value] of Object.entries(row)) {
        const name = prefix ? `${prefix}.${key}` : key;

        if (isPlainObject(value) && depth < 2) {
            Object.assign(out, flattenRow(value, name, depth + 1));
        } else if (Array.isArray(value)) {
            out[name] = value.every(
                (v) => !isPlainObject(v) && !Array.isArray(v),
            )
                ? value.join(', ')
                : `[${value.length} item${value.length === 1 ? '' : 's'}]`;
        } else if (isPlainObject(value)) {
            out[name] = '{…}';
        } else {
            out[name] = value;
        }
    }

    return out;
}

function describe(path: string, rows: Row[]): Collection {
    const flat = rows.map((r) => flattenRow(r));
    const columns: string[] = [];

    for (const row of flat) {
        for (const key of Object.keys(row)) {
            if (!columns.includes(key)) {
                columns.push(key);
            }
        }
    }

    const filled = (col: string) =>
        flat
            .map((r) => r[col])
            .filter((v) => v !== null && v !== undefined && v !== '');

    const dateColumn =
        columns.find((col) => {
            const values = filled(col);

            return (
                values.length > 0 &&
                values.filter(isDateLike).length / values.length >= 0.8
            );
        }) ?? null;

    const categoryColumns = columns.filter((col) => {
        // ids and technical fields (icons, URLs, navigation) aren't worth charting
        if (
            col === dateColumn ||
            /(^|\.)id$/i.test(col) ||
            /icon|url|href|navigation|context/i.test(col)
        ) {
            return false;
        }

        const values = filled(col).filter(
            (v) => typeof v === 'string' || typeof v === 'boolean',
        );

        // dates and nested lists/objects ("[2 items]", "{…}") are not categories
        if (
            values.length < 2 ||
            values.some(
                (v) =>
                    isDateLike(v) ||
                    (typeof v === 'string' &&
                        /^\[\d+ items?\]$|^\{…\}$/.test(v)),
            )
        ) {
            return false;
        }

        const distinct = new Set(values.map((v) => String(v).trim())).size;

        return distinct >= 1 && distinct <= 20 && distinct < values.length;
    });

    const textColumns = columns.filter(
        (col) =>
            col !== dateColumn &&
            !categoryColumns.includes(col) &&
            filled(col).some((v) => typeof v === 'string' && !isDateLike(v)),
    );

    const titleColumn =
        textColumns.find((c) =>
            /primary|title|name|summary|description|text|message/i.test(c),
        ) ??
        textColumns.find(
            (c) =>
                !/(^|\.)id$/i.test(c) &&
                !/navigation|context|icon|url|href/i.test(c),
        ) ??
        null;

    const detailColumns = textColumns
        .filter(
            (c) =>
                c !== titleColumn &&
                !/navigation|context|icon|url|href/i.test(c) &&
                /secondary|tertiary|detail|note|comment|text|description/i.test(
                    c,
                ),
        )
        .slice(0, 3);

    const badgeColumn =
        categoryColumns.find((c) => /type|category|status|kind/i.test(c)) ??
        categoryColumns[0] ??
        null;

    return {
        path,
        rows,
        flat,
        columns,
        dateColumn,
        categoryColumns,
        titleColumn,
        detailColumns,
        badgeColumn,
    };
}

/**
 * Code lookups found in the response: arrays whose items carry a code
 * (type/code/value) and a description. Keys are trimmed: CCS pads codes.
 */
const CODE_KEYS = ['type', 'code', 'value', 'lookupValue', 'flag'];

function lookupCodeKey(c: Collection): string | null {
    if (!c.rows.every((r) => typeof r.description === 'string')) {
        return null;
    }

    return (
        CODE_KEYS.find((k) => c.rows.every((r) => typeof r[k] === 'string')) ??
        null
    );
}

/** A small code + description list (e.g. interactionTypes), not data. */
export function isLookup(c: Collection): boolean {
    return lookupCodeKey(c) !== null && c.columns.length <= 6;
}

export function findLookups(collections: Collection[]): Map<string, string> {
    const lookup = new Map<string, string>();

    for (const c of collections) {
        const codeKey = lookupCodeKey(c);

        if (!codeKey) {
            continue;
        }

        for (const r of c.rows) {
            lookup.set(String(r[codeKey]).trim(), String(r.description));
        }
    }

    return lookup;
}

/** Display text for a cell: trims padded codes, adds the lookup description. */
export function displayValue(
    value: unknown,
    lookups?: Map<string, string>,
): string {
    if (value === null || value === undefined) {
        return '';
    }

    if (typeof value === 'boolean') {
        return value ? 'Yes' : 'No';
    }

    const text = String(value).trim();
    const meaning = lookups?.get(text);

    if (meaning && meaning !== text) {
        return `${text} · ${meaning}`;
    }

    if (isDateLike(text)) {
        return formatDate(text);
    }

    return text;
}

/**
 * The date and time as CCS wrote them, ignoring the offset: an event at
 * 09:15-05:00 in Carmel shows as 9:15, not converted to the viewer's zone.
 */
export function wallClock(value: string): Date | null {
    const m = value
        .trim()
        .match(/^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2})(?::(\d{2}))?)?/);

    if (!m) {
        return null;
    }

    const [, y, mo, d, h = '0', mi = '0', sec = '0'] = m;

    return new Date(+y, +mo - 1, +d, +h, +mi, +sec);
}

export function hasTime(value: string): boolean {
    return /^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/.test(value.trim());
}

export function formatDate(value: string, withTime = true): string {
    const trimmed = value.trim();
    const dateOnly = !hasTime(trimmed);
    const date = wallClock(trimmed);

    if (!date) {
        return trimmed;
    }

    return date.toLocaleString(undefined, {
        year: 'numeric',
        month: 'short',
        day: 'numeric',
        ...(withTime && !dateOnly
            ? { hour: 'numeric', minute: '2-digit' }
            : {}),
    });
}

const PALETTE = [
    'bg-sky-100 text-sky-800 dark:bg-sky-900/50 dark:text-sky-200',
    'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/50 dark:text-emerald-200',
    'bg-amber-100 text-amber-800 dark:bg-amber-900/50 dark:text-amber-200',
    'bg-violet-100 text-violet-800 dark:bg-violet-900/50 dark:text-violet-200',
    'bg-rose-100 text-rose-800 dark:bg-rose-900/50 dark:text-rose-200',
    'bg-teal-100 text-teal-800 dark:bg-teal-900/50 dark:text-teal-200',
    'bg-orange-100 text-orange-800 dark:bg-orange-900/50 dark:text-orange-200',
    'bg-indigo-100 text-indigo-800 dark:bg-indigo-900/50 dark:text-indigo-200',
];

const BAR = [
    'bg-sky-500',
    'bg-emerald-500',
    'bg-amber-500',
    'bg-violet-500',
    'bg-rose-500',
    'bg-teal-500',
    'bg-orange-500',
    'bg-indigo-500',
];

function hash(text: string): number {
    let h = 0;

    for (const ch of text) {
        h = (h * 31 + ch.charCodeAt(0)) >>> 0;
    }

    return h;
}

/** Same category -> same colour everywhere on the page. */
export function badgeClass(value: unknown): string {
    return PALETTE[hash(String(value ?? '').trim()) % PALETTE.length];
}

export function barClass(value: unknown): string {
    return BAR[hash(String(value ?? '').trim()) % BAR.length];
}

/** value -> count, most common first. */
export function countBy(
    rows: Record<string, unknown>[],
    column: string,
): [string, number][] {
    const counts = new Map<string, number>();

    for (const row of rows) {
        const raw = row[column];
        const key =
            raw === null || raw === undefined || raw === ''
                ? '(blank)'
                : String(raw).trim();
        counts.set(key, (counts.get(key) ?? 0) + 1);
    }

    return [...counts.entries()].sort((a, b) => b[1] - a[1]);
}
